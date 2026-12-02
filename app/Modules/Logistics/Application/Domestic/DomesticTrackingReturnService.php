<?php

namespace App\Modules\Logistics\Application\Domestic;

use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Logistics\Application\OverseaFiles\WarehouseOrderReference;
use App\Modules\Logistics\Application\ShipmentService;
use App\Modules\Logistics\Application\ShipmentWebsiteSyncHandoff;
use App\Modules\Logistics\Application\TrackingReturnRisk;
use App\Modules\Orders\Application\DomesticShippingHold;
use App\Modules\Orders\Infrastructure\Models\Order;
use DomainException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

final class DomesticTrackingReturnService
{
    public function __construct(
        private readonly DomesticTrackingReturnReader $reader,
        private readonly WarehouseOrderReference $references,
        private readonly ShipmentService $shipments,
        private readonly ShipmentWebsiteSyncHandoff $syncHandoff,
        private readonly TrackingReturnRisk $risks,
    ) {}

    /** @return array<string,mixed> */
    public function preview(string $provider, UploadedFile $file): array
    {
        $provider = $this->provider($provider);
        try {
            $normalized = $this->reader->read($provider, $file);
        } catch (InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        }
        abort_if($normalized === [], 422, '回传表没有可处理的数据行。');

        $plan = $this->plan($provider, $normalized);
        $token = hash('sha256', json_encode([$provider, $normalized], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return [...$plan, 'token' => $token, 'normalized_rows' => $normalized];
    }

    /** @param array<string,mixed> $stored @return array<string,mixed> */
    public function apply(string $provider, array $stored, string $token, Authenticatable $actor, ?string $confirmation = null): array
    {
        $provider = $this->provider($provider);
        abort_unless(isset($stored['token'], $stored['normalized_rows']) && hash_equals((string) $stored['token'], $token), 409, '上传预览已失效，请重新上传。');

        // Re-plan at apply time. Business continuity rule: blocked rows do NOT block safe rows.
        $plan = $this->plan($provider, (array) $stored['normalized_rows']);
        $priorRows = $stored['rows'] ?? [];
        $previous = collect($priorRows)->keyBy('row');
        $grants = $this->risks->confirm('domestic_tracking_return:'.$provider, $token, $plan['rows'], $priorRows, $actor, $confirmation);

        $results = [];
        $applied = 0;
        $noop = 0;
        $blocked = 0;
        $failed = 0;

        foreach ($plan['rows'] as $row) {
            if ($row['status'] === 'noop') {
                $noop++;
                $results[] = $row;

                continue;
            }
            if ($row['status'] === 'blocked') {
                $blocked++;
                $results[] = $row;

                continue;
            }

            if (! $this->risks->samePreview($row, $previous->get($row['row']))) {
                $blocked++;
                $results[] = [...$row, 'status' => 'blocked', 'message' => '订单或风险已变化，请重新预览该单。'];

                continue;
            }

            try {
                $order = DB::transaction(function () use ($row, $actor, $token, $grants): Order {
                    $order = Order::query()->eligibleForOperations()->whereKey($row['order_id'])->lockForUpdate()->firstOrFail();
                    $shipment = $order->shipment()->lockForUpdate()->firstOrFail();
                    abort_unless($row['shipment_facts'] === $this->shipmentFacts($order, $shipment), 409, '履约信息已变化，请重新预览该单。');
                    $grant = $this->risks->grant($order, $shipment, $row, $token, $grants);
                    $this->shipments->markShipped($order, [
                        'warehouse_id' => $shipment?->warehouse_id,
                        'carrier' => $row['carrier'],
                        'service' => $shipment?->service,
                        'tracking_number' => $row['tracking_number'],
                        'shipped_at' => now()->utc()->toIso8601String(),
                        'logistics_note' => $shipment?->logistics_note,
                    ], $actor, null, $grant);

                    return $order;
                });
                $applied++;

                $sync = $this->syncHandoff->afterShipmentSaved($order);
                $results[] = [...$row, 'status' => 'applied', 'sync' => $sync['status']];
            } catch (Throwable $e) {
                $failed++;
                $results[] = [...$row, 'status' => 'failed', 'message' => $e->getMessage()];
            }
        }

        return [
            'applied_count' => $applied,
            'noop_count' => $noop,
            'blocked_count' => $blocked,
            'failed_count' => $failed,
            'rows' => $results,
        ];
    }

    /** @param list<array<string,mixed>> $normalized @return array<string,mixed> */
    private function plan(string $provider, array $normalized): array
    {
        $warehouse = Warehouse::query()->whereRaw('UPPER(code) = ?', ['FACTORY'])->where('is_active', true)->firstOrFail();
        $identity = $this->identityMap((int) $warehouse->id);
        $seen = [];
        $rows = [];

        foreach ($normalized as $source) {
            $reference = trim((string) ($source['order_reference'] ?? ''));
            $tracking = trim((string) ($source['tracking_number'] ?? ''));
            $key = $this->identityKey($reference);
            $messages = [];

            if ($reference === '') {
                $messages[] = '订单号为空';
            }
            if (str_starts_with($tracking, '__CONFLICT__:')) {
                $messages[] = '纬狮运单号与服务商单号不一致，禁止自动选择';
            } elseif ($tracking === '' || preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:\/+\-]{0,127}\z/', $tracking) !== 1) {
                $messages[] = 'Tracking No. 无效';
            }
            if ($key !== '' && isset($seen[$key])) {
                $messages[] = '同一文件订单号重复，禁止自动合并';
            }
            if ($key !== '') {
                $seen[$key] = true;
            }

            $matches = $identity[$key] ?? [];
            $order = count($matches) === 1 ? $matches[0] : null;
            if (count($matches) > 1) {
                $messages[] = 'ERP 订单号匹配不唯一';
            } elseif (! $order) {
                $messages[] = 'ERP 找不到该订单号';
            }

            $shipment = $order?->shipment;
            if ($order && ! $shipment) {
                $messages[] = '订单没有 Shipment';
            } elseif ($shipment) {
                if ((int) $shipment->warehouse_id !== (int) $warehouse->id) {
                    $messages[] = '订单不属于中国工厂';
                }
                if ($shipment->shipment_status === 'pending'
                    && (! app(DomesticCarrierDefaults::class)->ready($order))) {
                    $messages[] = '请先配置有效的物流商和服务类型';
                }
                if (DomesticShippingHold::isHeld($order->workflow_status)) {
                    $messages[] = '冻结发货订单禁止由 Tracking 回传确认发货';
                }
                $expectedCarrier = $provider === 'generic'
                    ? trim((string) ($source['carrier'] ?? ''))
                    : ($provider === '4px' ? '4PX' : 'Weship');
                if ($expectedCarrier === '') {
                    $messages[] = '物流商为空';
                } elseif (strcasecmp(trim((string) $shipment->carrier), $expectedCarrier) !== 0) {
                    $messages[] = '订单物流商与回传文件不一致';
                }
                if ($shipment->shipment_status === 'pending' && filled($shipment->tracking_number) && strcasecmp((string) $shipment->tracking_number, $tracking) !== 0) {
                    $messages[] = 'ERP 已有不同 Tracking，禁止覆盖';
                }
            }

            $status = 'blocked';
            if ($messages === [] && $shipment) {
                if ($shipment->shipment_status === 'pending') {
                    $status = 'apply';
                } elseif ($shipment->shipment_status === 'shipped') {
                    $same = strcasecmp((string) $shipment->tracking_number, $tracking) === 0
                        && strcasecmp((string) $shipment->carrier, (string) $source['carrier']) === 0;
                    $status = $same ? 'noop' : 'blocked';
                    if (! $same) {
                        $messages[] = '订单已经发货且现有 Tracking / Carrier 与文件不一致';
                    }
                } else {
                    $messages[] = 'Shipment 当前状态不可由回传表发货';
                }
            }

            $risk = $status === 'apply' && $order && $shipment
                ? $this->risks->fingerprint($order, $shipment, $tracking, (string) ($source['carrier'] ?? '')) : null;
            $rows[] = [
                'row' => (int) ($source['row'] ?? 0),
                'order_id' => $order?->id,
                'order_number' => $reference,
                'erp_order_id' => $order?->erp_order_id,
                'tracking_number' => str_starts_with($tracking, '__CONFLICT__:') ? '' : $tracking,
                'carrier' => (string) ($source['carrier'] ?? ''),
                'provider_status' => $source['provider_status'] ?? null,
                'status' => $status,
                'shipment_facts' => $order && $shipment ? $this->shipmentFacts($order, $shipment) : null,
                'risk_fingerprint' => $risk,
                'message' => $risk ? '缺货记录：人工核实真实出库后确认风险。' : implode('；', $messages),
            ];
        }

        $counts = collect($rows)->filter(fn ($row) => $row['order_id'] !== null)->countBy('order_id');
        foreach ($rows as &$row) {
            if ($row['order_id'] !== null && $counts->get($row['order_id'], 0) > 1) {
                $row['status'] = 'blocked';
                $row['message'] = trim($row['message'].'；同一 ERP 订单有多行回传，请先核对唯一包裹。', '；');
            }
        }
        unset($row);

        return [
            'rows' => $rows,
            'apply_count' => collect($rows)->where('status', 'apply')->count(),
            'risk_count' => collect($rows)->where('status', 'apply')->whereNotNull('risk_fingerprint')->count(),
            'noop_count' => collect($rows)->where('status', 'noop')->count(),
            'blocked_count' => collect($rows)->where('status', 'blocked')->count(),
        ];
    }

    private function shipmentFacts(Order $order, $shipment): array
    {
        return ['order_status' => $order->order_status?->value, 'workflow_revision' => (int) $order->workflow_revision,
            'routing_revision' => (int) $order->routing_revision, 'shipment_id' => (int) $shipment->id,
            'warehouse_id' => (int) $shipment->warehouse_id, 'shipment_status' => $shipment->shipment_status,
            'tracking_number' => $shipment->tracking_number, 'carrier' => $shipment->carrier, 'service' => $shipment->service,
            'shipped_at' => $shipment->shipped_at?->toIso8601String()];
    }

    /** @return array<string,list<Order>> */
    private function identityMap(int $warehouseId): array
    {
        $orders = Order::query()
            ->with(['shipment', 'operationalMarkers'])
            ->whereHas('shipment', fn ($q) => $q->where('warehouse_id', $warehouseId)->whereIn('shipment_status', ['pending', 'shipped']))
            ->whereDoesntHave('externalReferences', fn ($q) => $q->where('provider', 'historical_logistics'))
            ->get();

        $map = [];
        foreach ($orders as $order) {
            $keys = [(string) $order->erp_order_id];
            try {
                $keys[] = $this->references->warehouse($order);
            } catch (DomainException) {
                // Exact ERP ID remains available even when legacy provider reference cannot be generated.
            }
            foreach (array_unique(array_filter($keys)) as $key) {
                $map[$this->identityKey($key)][] = $order;
            }
        }

        return $map;
    }

    private function provider(string $provider): string
    {
        $provider = strtolower(trim($provider));
        abort_unless(in_array($provider, ['4px', 'weship', 'generic'], true), 404);

        return $provider;
    }

    private function identityKey(string $value): string
    {
        return strtoupper(preg_replace('/\s+/', '', trim($value)) ?? '');
    }
}
