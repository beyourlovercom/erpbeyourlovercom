<?php

namespace App\Modules\Logistics\Application\Wlwy;

use App\Models\User;
use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Inventory\Application\Contracts\InventoryReservationRepository;
use App\Modules\Logistics\Application\AllocationDispatchFence;
use App\Modules\Logistics\Application\FulfillmentPaymentGate;
use App\Modules\Logistics\Application\FulfillmentOriginalIdentity;
use App\Modules\Logistics\Application\LogisticsExecutionAccess;
use App\Modules\Logistics\Application\OverseaFiles\WarehouseOrderReference;
use App\Modules\Logistics\Application\OverseaWarehouseQueueQuery;
use App\Modules\Logistics\Application\WarehouseFinalSkuResolver;
use App\Modules\Logistics\Application\Xlwms\UsNyAllocationReservation;
use App\Modules\Logistics\Infrastructure\Models\Shipment;
use App\Modules\Logistics\Infrastructure\Wlwy\CanadaReadGateway;
use App\Modules\Logistics\Infrastructure\Xlwms\WarehouseOpenApiConnection;
use App\Modules\Orders\Application\OrderProgressQuery;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Support\Countries\ProvinceStandard;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

/** Durable per-order claims. CREATE is never replayed, even after worker crash. */
final class CanadaOutboundBatch
{
    public const MAX = 200;

    // These codes are assigned only before CREATE is claimed. Keep the
    // historical generic code compatible with the exception/reallocation flow.
    private const PRECREATE_CODES = [
        'CA_PRECHECK_FAILED', 'CA_ORDER_NOT_AUTHORIZED', 'CA_ORDER_NOT_READY', 'CA_ORDER_CHANGED',
        'CA_SPLIT_IDENTITY_INVALID', 'CA_SPLIT_PARENT_ALREADY_SUBMITTED',
        'CA_OPERATOR_REVOKED', 'CA_REVIEW_CHANGED', 'CA_CREATE_DISABLED', 'CA_STOCK_OR_HOLD_NOT_VERIFIED',
        'CA_HOLD_MISSING', 'CA_HOLD_MISMATCH', 'CA_OMS_SKU_NOT_FRESH', 'CA_STOCK_RESERVED_OR_INSUFFICIENT',
        'CA_CUSTOMER_NOT_CONFIGURED', 'CA_ADDRESS_INCOMPLETE', 'CA_FINAL_SKU_INVALID',
        'CA_ITEMS_INVALID', 'CA_ADDRESS_FIELD_TOO_LONG', 'CA_TRANSPORT_UNCERTAIN',
        'CA_HTTP_REJECTED', 'CA_BUSINESS_OR_RESPONSE_REJECTED', 'CA_CREDENTIAL_NOT_CONFIGURED',
        'CA_REFERENCE_INVALID', 'CA_STATUS_IDENTITY_CONFLICT', 'CA_STATUS_INCOMPLETE',
        'CA_SKU_CATALOG_INCOMPLETE', 'CA_SKU_BATCH_OR_IDENTITY_UNVERIFIED', 'CA_DUPLICATE_REFERENCE',
    ];

    public static function isPreCreateFailureCode(?string $code): bool
    {
        return in_array($code, self::PRECREATE_CODES, true);
    }

    public function __construct(private readonly CanadaReadGateway $gateway,
        private readonly WarehouseOrderReference $refs, private readonly WarehouseFinalSkuResolver $skus,
        private readonly UsNyAllocationReservation $stock, private readonly FulfillmentPaymentGate $payment,
        private readonly InventoryReservationRepository $reservations) {}

    public static function liveAllowed(int $orderId): bool
    {
        $canary = (int) config('wlwy.ca_canary_order_id');

        return app()->environment('production') && config('wlwy.ca_dispatch_enabled')
            && config('wlwy.ca_dispatch_owner_approved') && config('wlwy.ca_inventory_apply_enabled')
            && config('wlwy.ca_duplicate_contract_verified') && config('wlwy.ca_batch_contract_verified')
            && ($canary > 0 ? $orderId === $canary : config('wlwy.ca_operator_batch_enabled'));
    }

    public static function guarded(int $orderId): bool
    {
        if (! Schema::hasTable('wlwy_ca_batch_items')) {
            return false;
        }

        return DB::table('wlwy_ca_batch_items')->where('order_id', $orderId)->where('dry_run', false)
            ->whereIn('status', ['queued', 'in_flight', 'uncertain', 'accepted', 'confirmed', 'existing', 'tracking_staged', 'exception'])->exists();
    }

    /** Called with the current order/Shipment locked by the exception resolver. */
    public static function releasePreCreateFailure(Order $order, int $actorId): bool
    {
        if (! self::liveAllowed((int) $order->id)) {
            return false;
        }
        $items = DB::table('wlwy_ca_batch_items')->where('order_id', $order->id)->where('dry_run', false)
            ->lockForUpdate()->get();
        $failed = $items->where('status', 'blocked');
        if ($failed->isEmpty() || $items->contains(fn ($i) => ! in_array($i->status, ['blocked', 'retry_released'], true)
            || filled($i->provider_order_id) || (int) $i->shipment_id !== (int) $order->shipment?->id)) {
            return false;
        }
        foreach ($failed as $item) {
            if (! self::isPreCreateFailureCode($item->result_code)
                || ! DB::table('wlwy_ca_batches')->where('id', $item->batch_id)->where('status', 'completed_partial')->exists()) {
                return false;
            }
        }
        foreach ($failed as $item) {
            DB::table('wlwy_ca_batch_items')->where('id', $item->id)->where('status', 'blocked')
                ->update(['status' => 'retry_released', 'updated_at' => now()]);
            app(AuditRecorder::class)->record(
                AuditActor::user(User::findOrFail($actorId), AuditSource::Web),
                'logistics.ca_precreate_failure_released', 'wlwy_ca_batch_item', $item->id,
                ['status' => 'blocked', 'result_code' => $item->result_code], ['status' => 'retry_released'],
                'operator_confirmed_pre_create_failure');
        }

        return true;
    }

    public static function projection(object $item, string $shipmentStatus): array
    {
        [$status, $label] = match (true) {
            $shipmentStatus === 'shipped' => ['shipped', '已发货'],
            $item->status === 'tracking_staged' => ['warehouse_outbound_pending_sync', '单号已回填 · 待确认发货'],
            $item->status === 'confirmed' => ['oms_processing', '仓库已接单 · 等待物流单号'],
            $item->status === 'retry_released' => ['pending', '异常已解除 · 待人工再次推送'],
            $item->status === 'queued' => ['exception', '批次排队中'],
            $item->status === 'in_flight' => ['exception', '推送处理中 · 禁止重复提交'],
            $item->status === 'accepted' => ['oms_unverified', 'API 已受理 · 等待仓库回读'],
            default => ['exception', '待核实 · 禁止重复推送'],
        };

        return ['status' => $status, 'label' => $label, 'detail' => $item->result_code ?? '',
            'oms_order_no' => $item->provider_order_id, 'last_checked_at' => $item->tracking_checked_at,
            'failure_code' => $item->result_code, 'can_retry_local_block' => false];
    }

    public function connection(int $warehouseId): WarehouseOpenApiConnection
    {
        return WarehouseOpenApiConnection::query()->where('warehouse_id', $warehouseId)->where('provider', 'wlwy')
            ->where('oms_warehouse_code', 'CA02')->firstOrFail();
    }

    private function candidates(?array $ids): array
    {
        $q = Shipment::query()->whereHas('warehouse', fn ($w) => $w->where('code', 'CA'))
            ->whereHas('order', fn ($o) => $o->eligibleForOperations())
            ->where(fn ($s) => $s->whereNull('tracking_number')->orWhere('tracking_number', ''))
            ->whereNotIn('order_id', DB::table('wlwy_ca_batch_items')->where('dry_run', false)
                ->when($ids !== null, fn ($prior) => $prior->where('status', '!=', 'retry_released'))
                ->select('order_id'));
        app(OverseaWarehouseQueueQuery::class)->applyView($q, 'pending');
        if ($ids !== null) {
            $q->whereIn('order_id', $ids);
        }

        return $q->orderBy('order_id')->limit(self::MAX + 1)->pluck('order_id')->map(fn ($id) => (int) $id)->all();
    }

    /** Only independent original fulfillment packages are supported, never a parent or replacement. */
    private function assertSplitIdentity(Order $order): void
    {
        if ($order->fulfillment_parent_id === null) {
            return;
        }
        $parent = $order->fulfillmentParent;
        $suffix = (string) $order->fulfillment_suffix;
        if (! $parent || $parent->isOperationallyArchived() || $parent->archived_at !== null
            || $parent->order_status?->value !== 'pending_shipment'
            || $parent->fulfillment_parent_id !== null
            || $parent->shipment()->where(fn ($q) => $q->where('shipment_status', '!=', 'pending')
                ->orWhereNotNull('shipped_at')->orWhere(fn ($t) => $t->whereNotNull('tracking_number')->where('tracking_number', '!=', '')))->exists()
            || $parent->shipmentAttempts()->exists()
            || $order->fulfillment_role !== 'original' || $order->order_kind?->value !== 'fulfillment_derived'
            || FulfillmentOriginalIdentity::generation($suffix) === null
            || strcasecmp((string) $order->erp_order_id, (string) $parent->erp_order_id.$suffix) !== 0
            || $parent->originalFulfillmentChildren()->where('fulfillment_suffix', $suffix)->count() !== 1) {
            throw new RuntimeException('CA_SPLIT_IDENTITY_INVALID');
        }
        if (DB::table('wlwy_ca_batch_items')->where('order_id', $parent->id)->where('dry_run', false)
            ->where('status', '!=', 'retry_released')->exists()) {
            throw new RuntimeException('CA_SPLIT_PARENT_ALREADY_SUBMITTED');
        }
    }

    private function payload(Order $order, bool $allowMissingHold = false): array
    {
        $order->loadMissing(['shipment.warehouse', 'shipment.overseaReview', 'address', 'items']);
        $s = $order->shipment;
        $a = $order->address;
        if (! $s || $s->warehouse?->code !== 'CA' || $s->shipment_status !== 'pending'
            || $s->shipped_at || filled($s->tracking_number) || $order->order_status?->value !== 'pending_shipment'
            || ! in_array($order->routing_warehouse_code, [null, 'CA'], true)
            || $s->overseaReview?->status !== 'approved' || (int) $s->overseaReview?->reviewed_warehouse_id !== (int) $s->warehouse_id
            || strcasecmp((string) $s->carrier, 'Canada Post') !== 0 || ! $a || strtoupper((string) $a->country) !== 'CA'
            || $order->originalFulfillmentChildren()->exists()
            || $order->shipmentAttempts()->exists()) {
            throw new RuntimeException('CA_ORDER_NOT_READY');
        }
        $this->assertSplitIdentity($order);
        $this->payment->assertDispatchAllowed($order);
        $required = $order->items->groupBy('product_id')->map(fn ($rows) => (int) $rows->sum('quantity'))->sortKeys()->all();
        $hold = $this->reservations->activeForOrder((int) $order->id);
        if ($hold && ((int) $hold['warehouse_id'] !== (int) $s->warehouse_id
            || collect($hold['items'])->pluck('quantity', 'product_id')->sortKeys()->all() !== $required)) {
            throw new RuntimeException('CA_HOLD_MISMATCH');
        }
        $stockBlockers = $this->stock->dispatchBlockers($order, 'CA');
        if ($stockBlockers !== []) {
            throw new RuntimeException($stockBlockers[0]);
        }
        if (! $hold && ! $allowMissingHold) {
            throw new RuntimeException('CA_HOLD_MISSING');
        }
        $customer = trim((string) config('wlwy.ca_customer_code'));
        if ($customer === '') {
            throw new RuntimeException('CA_CUSTOMER_NOT_CONFIGURED');
        }
        foreach (['recipient_name', 'phone', 'province_state', 'city', 'postal_code', 'address_line_1'] as $field) {
            if (blank($a->$field)) {
                throw new RuntimeException('CA_ADDRESS_INCOMPLETE');
            }
        }
        $items = [];
        foreach ($order->items as $item) {
            $sku = $this->skus->expected((int) $item->product_id, (int) $s->warehouse_id);
            if (! $sku || strlen($sku) > 40 || (int) $item->quantity <= 0) {
                throw new RuntimeException('CA_FINAL_SKU_INVALID');
            }
            // No guessed batch identifier. A batch-managed SKU requires an explicitly verified batch contract.
            $items[$sku] = ($items[$sku] ?? 0) + (int) $item->quantity;
        }
        ksort($items);
        if ($items === [] || count($items) > 100 || max($items) > 99999) {
            throw new RuntimeException('CA_ITEMS_INVALID');
        }
        $street = trim($a->address_line_1.' '.($a->address_line_2 ?? ''));
        $desc = ['country' => 'CA', 'state' => ProvinceStandard::code('CA', $a->province_state) ?? $a->province_state, 'city' => $a->city,
            'post_code' => $a->postal_code, 'street' => $street, 'first_name' => $a->recipient_name, 'phone' => $a->phone];
        foreach (['state' => 64, 'city' => 64, 'post_code' => 64, 'street' => 256, 'first_name' => 128, 'phone' => 64] as $k => $max) {
            if (mb_strlen((string) $desc[$k]) > $max) {
                throw new RuntimeException('CA_ADDRESS_FIELD_TOO_LONG');
            }
        }

        return ['customer_code' => $customer, 'ref_no' => $this->canadaReference($order),
            'from_warehouse_code' => 'CA02', 'consignment_type' => 'S',
            'logistics_service_info' => ['logistics_product_code' => 'CAPOST'],
            'oconsignment_desc' => $desc, 'oconsignment_sku' => array_map(
                fn ($sku, $qty) => ['sku_code' => (string) $sku, 'qty' => $qty, 'stock_quality' => 'G'],
                array_keys($items), array_values($items))];
    }

    private function stockDetails(?Order $order, string $code): array
    {
        if (! $order || ! in_array($code, ['CA_OMS_SKU_NOT_FRESH', 'CA_STOCK_RESERVED_OR_INSUFFICIENT'], true)) {
            return [];
        }
        try {
            return $this->stock->dispatchBlockerDetails($order, 'CA');
        } catch (\Throwable $error) {
            // Supplemental diagnostics may not interrupt independent batch processing.
            report($error);
            return [];
        }
    }

    private function canadaReference(Order $order): string
    {
        try {
            return $this->refs->canada($order);
        } catch (\DomainException $e) {
            throw new RuntimeException('CA_REFERENCE_INVALID', 0, $e);
        }
    }

    private function snapshot(?array $ids): array
    {
        $candidates = $this->candidates($ids);
        $rows = [];
        $claims = [];
        foreach (array_slice($candidates, 0, self::MAX) as $id) {
            $o = null;
            try {
                $o = Order::query()->eligibleForOperations()->findOrFail($id);
                if (app()->environment('production') && ! self::liveAllowed($id)) {
                    throw new RuntimeException('CA_ORDER_NOT_AUTHORIZED');
                }
                $payload = $this->payload($o, true);
                $hash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
                $willRestoreHold = $this->reservations->activeForOrder($id) === null;
                $claims[] = ['order_id' => $id, 'shipment_id' => $o->shipment->id, 'order_no' => $o->erp_order_id, 'reference' => $payload['ref_no'], 'payload_hash' => $hash,
                    'allocation_revision' => AllocationDispatchFence::revision($o)];
                $rows[] = ['order_id' => $id, 'order_no' => $o->erp_order_id, 'ready' => true, 'blockers' => [],
                    'will_restore_hold' => $willRestoreHold];
            } catch (\Throwable $error) {
                $code = $error instanceof RuntimeException && in_array($error->getMessage(), [
                    'CA_ORDER_NOT_AUTHORIZED', 'CA_ORDER_NOT_READY', 'CA_SPLIT_IDENTITY_INVALID', 'CA_SPLIT_PARENT_ALREADY_SUBMITTED', 'CA_STOCK_OR_HOLD_NOT_VERIFIED',
                    'CA_HOLD_MISSING', 'CA_HOLD_MISMATCH', 'CA_OMS_SKU_NOT_FRESH', 'CA_STOCK_RESERVED_OR_INSUFFICIENT',
                    'CA_CUSTOMER_NOT_CONFIGURED', 'CA_ADDRESS_INCOMPLETE', 'CA_FINAL_SKU_INVALID',
                    'CA_ITEMS_INVALID', 'CA_ADDRESS_FIELD_TOO_LONG', 'CA_REFERENCE_INVALID',
                ], true) ? $error->getMessage() : 'CA_PRECHECK_FAILED';
                $rows[] = ['order_id' => $id, 'order_no' => $o?->erp_order_id ?? (string) $id, 'ready' => false, 'blockers' => [$code],
                    'stock_details' => $this->stockDetails($o, $code)];
            }
        }
        if ($ids !== null) {
            foreach (array_diff($ids, $candidates) as $id) {
                $number = Shipment::query()->where('order_id', $id)
                    ->whereHas('warehouse', fn ($w) => $w->where('code', 'CA'))
                    ->whereHas('order', fn ($o) => $o->eligibleForOperations())
                    ->first()?->order?->erp_order_id;
                $rows[] = ['order_id' => $id, 'order_no' => $number ?? (string) $id, 'ready' => false,
                    'blockers' => ['CA_ORDER_NOT_ELIGIBLE']];
            }
        }
        $fingerprint = hash('sha256', json_encode([$ids, $claims, $rows], JSON_THROW_ON_ERROR));

        return [$claims, ['count' => count($claims), 'overflow' => count($candidates) > self::MAX, 'fingerprint' => $fingerprint,
            'dry_run' => ! app()->environment('production'), 'scope' => $ids === null ? 'all' : 'selected', 'scan_count' => $ids === null ? count($candidates) : count($ids),
            'excluded_count' => count($rows) - count($claims), 'items' => $rows]];
    }

    private function previewKey(int $actor, string $fingerprint): string
    {
        return 'wlwy:ca:preview:'.$actor.':'.$fingerprint;
    }

    /** Only the authenticated web preview authorizes a set of exact, ready claims. */
    public function preview(?array $ids, ?int $actor = null): array
    {
        [$claims, $preview] = $this->snapshot($ids);
        if ($actor !== null && ! $preview['overflow'] && $claims !== []) {
            Cache::put($this->previewKey($actor, $preview['fingerprint']),
                ['ids' => $ids, 'claims' => $claims, 'rows' => $preview['items'], 'dry_run' => $preview['dry_run']], now()->addMinutes(10));
        }

        return $preview;
    }

    public function start(int $actor, string $fingerprint, ?array $ids, string $confirmation): array
    {
        $lock = Cache::lock('wlwy:ca:batch:start', 120);
        if (! $lock->get()) {
            throw new RuntimeException('CA_BATCH_LOCKED');
        }
        try {
            $key = $this->previewKey($actor, $fingerprint);
            $original = Cache::get($key);
            if (! is_array($original) || $original['ids'] !== $ids || ! $original['claims']
                || $original['dry_run'] !== ! app()->environment('production')
                || $confirmation !== 'CONFIRM_CA_BATCH_'.count($original['claims'])) {
                throw new RuntimeException('CA_BATCH_STALE');
            }

            $result = DB::transaction(function () use ($actor, $original) {
                $id = (string) Str::uuid();
                $dry = $original['dry_run'];
                $excluded = array_values(array_filter($original['rows'], fn ($row) => ! $row['ready']));
                $total = 0;
                // One bounded query over the originally confirmed IDs, never
                // rescan/authorize the whole live queue during confirmation.
                [$current, $currentPreview] = $this->snapshot(array_column($original['claims'], 'order_id'));
                $currentById = array_column($current, null, 'order_id');
                $currentRows = array_column($currentPreview['items'], null, 'order_id');
                DB::table('wlwy_ca_batches')->insert(['id' => $id, 'operator_user_id' => $actor, 'status' => 'queued', 'dry_run' => $dry, 'created_at' => now(), 'updated_at' => now()]);
                foreach ($original['claims'] as $claim) {
                    // Keep each recheck and claim atomic, but roll back only this
                    // order on expected state/identity conflicts. Never add a
                    // newly eligible order that was not in the confirmed preview.
                    try {
                        DB::transaction(function () use ($claim, $id, $dry, $currentById, $currentRows, $actor) {
                            $orderId = (int) $claim['order_id'];
                            if (! isset($currentById[$orderId])) {
                                throw new RuntimeException($currentRows[$orderId]['blockers'][0] ?? 'CA_ORDER_NOT_ELIGIBLE');
                            }
                            if ($currentById[$orderId] !== $claim) {
                                throw new RuntimeException('CA_ORDER_CHANGED');
                            }
                            $locked = AllocationDispatchFence::lock((int) $claim['order_id'], $claim['allocation_revision']);
                            $row = $claim;
                            unset($row['allocation_revision']);
                            if (! $dry && DB::table('wlwy_ca_batch_items')->where('dry_run', false)
                                ->where(fn ($q) => $q->where('order_id', $row['order_id'])->orWhere('reference', $row['reference']))
                                ->where(fn ($q) => $q->where('status', '!=', 'retry_released')
                                    ->orWhere('order_id', '!=', $row['order_id'])->orWhere('reference', '!=', $row['reference']))->exists()) {
                                throw new RuntimeException('CA_REFERENCE_ALREADY_CLAIMED');
                            }
                            // Preview is read-only. Reserve under the same order lock as the
                            // durable claim; an insufficient SKU excludes only this order.
                            $body = $this->payload($locked, true);
                            if (! hash_equals($claim['payload_hash'], hash('sha256', json_encode($body, JSON_THROW_ON_ERROR)))) {
                                throw new RuntimeException('CA_ORDER_CHANGED');
                            }
                            if (! $dry) {
                                try {
                                    $this->refs->reserveCanada($locked, $row['reference']);
                                } catch (\DomainException $e) {
                                    throw new RuntimeException('CA_REFERENCE_INVALID', 0, $e);
                                }
                            }
                            if (! $dry && ! $this->reservations->activeForOrder($orderId)) {
                                $operator = User::findOrFail($actor);
                                $this->stock->sync($locked, (int) $locked->shipment->warehouse_id, $operator, 'CA', true);
                                $this->payload($locked);
                            }
                            DB::table('wlwy_ca_batch_items')->insert($row + ['batch_id' => $id, 'status' => 'queued', 'dry_run' => $dry, 'created_at' => now(), 'updated_at' => now()]);
                        });
                        $total++;
                    } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $error) {
                        if ($error->getStatusCode() !== 409) {
                            throw $error;
                        }
                        $excluded[] = ['order_id' => $claim['order_id'], 'order_no' => $claim['order_no'],
                            'ready' => false, 'blockers' => ['CA_ORDER_CHANGED']];
                    } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
                        $excluded[] = ['order_id' => $claim['order_id'], 'order_no' => $claim['order_no'],
                            'ready' => false, 'blockers' => ['CA_ORDER_NOT_ELIGIBLE']];
                    } catch (RuntimeException $error) {
                        $code = $error->getMessage();
                        if (! in_array($code, ['CA_ORDER_NOT_ELIGIBLE', 'CA_ORDER_CHANGED', 'CA_REFERENCE_ALREADY_CLAIMED',
                            'CA_ORDER_NOT_AUTHORIZED', 'CA_ORDER_NOT_READY', 'CA_SPLIT_IDENTITY_INVALID', 'CA_SPLIT_PARENT_ALREADY_SUBMITTED', 'CA_HOLD_MISSING', 'CA_HOLD_MISMATCH',
                            'CA_OMS_SKU_NOT_FRESH', 'CA_STOCK_RESERVED_OR_INSUFFICIENT', 'CA_STOCK_OR_HOLD_NOT_VERIFIED',
                            'CA_CUSTOMER_NOT_CONFIGURED', 'CA_ADDRESS_INCOMPLETE', 'CA_FINAL_SKU_INVALID',
                            'CA_ITEMS_INVALID', 'CA_ADDRESS_FIELD_TOO_LONG', 'CA_REFERENCE_INVALID', 'CA_PRECHECK_FAILED'], true)) {
                            throw $error;
                        }
                        $excluded[] = ['order_id' => $claim['order_id'], 'order_no' => $claim['order_no'],
                            'ready' => false, 'blockers' => [$code],
                            'stock_details' => $this->stockDetails(Order::find($claim['order_id']), $code)];
                    }
                }
                $status = $total > 0 ? 'queued' : 'completed_partial';
                if ($total === 0) {
                    DB::table('wlwy_ca_batches')->where('id', $id)->update(['status' => $status, 'updated_at' => now()]);
                }

                // No claim is created for excluded rows (so they remain
                // independently retryable). Keep the display result available
                // across page refreshes without treating it as an OMS attempt.
                Cache::put('wlwy:ca:batch:excluded:'.$id, $excluded, now()->addDay());
                if ($excluded !== []) {
                    app(AuditRecorder::class)->record(
                        AuditActor::user(User::findOrFail($actor), AuditSource::Web),
                        'logistics.ca_batch_exclusions', 'wlwy_ca_batch', $id,
                        after: ['queued_count' => $total, 'excluded' => $excluded, 'dry_run' => $dry],
                        reason: 'operator_confirmed_exact_preview');
                }

                return ['batch_id' => $id, 'status' => $status, 'dry_run' => $dry, 'total' => $total,
                    'excluded_count' => count($excluded), 'excluded_items' => $excluded];
            });
            Cache::forget($key);

            return $result;
        } finally {
            $lock->release();
        }
    }

    public function status(string $id): array
    {
        $batch = DB::table('wlwy_ca_batches')->where('id', $id)->first();
        if (! $batch) {
            throw new RuntimeException('CA_BATCH_NOT_FOUND');
        }
        $items = DB::table('wlwy_ca_batch_items')->where('batch_id', $id)->orderBy('id')->get(['order_id', 'order_no', 'status', 'result_code', 'provider_order_id']);
        foreach ($items as $item) {
            if ($item->status === 'blocked' && in_array($item->result_code, ['CA_OMS_SKU_NOT_FRESH', 'CA_STOCK_RESERVED_OR_INSUFFICIENT'], true)) {
                $item->stock_details = $this->stockDetails(Order::find($item->order_id), $item->result_code);
            }
        }

        return ['batch_id' => $id, 'status' => $batch->status, 'dry_run' => (bool) $batch->dry_run, 'total' => $items->count(),
            'processed' => $items->whereNotIn('status', ['queued', 'in_flight'])->count(), 'items' => $items,
            'excluded_items' => Cache::get('wlwy:ca:batch:excluded:'.$id, [])];
    }

    public function drain(int $limit = 5, ?string $devBatchId = null): array
    {
        $lock = Cache::lock('wlwy:ca:batch:drain', 600);
        if (! $lock->get()) {
            return ['busy' => true];
        }
        try {
            $query = DB::table('wlwy_ca_batches')->whereIn('status', ['queued', 'running']);
            if ($devBatchId !== null) {
                if (! app()->environment('local', 'testing')) {
                    return ['processed' => 0];
                }
                $query->where('id', $devBatchId)->where('dry_run', true);
            }
            $batch = $query->orderBy('created_at')->first();
            if (! $batch) {
                return ['processed' => 0];
            }
            DB::table('wlwy_ca_batches')->where('id', $batch->id)->update(['status' => 'running', 'updated_at' => now()]);
            // A previous process died after claiming. Never resend.
            DB::table('wlwy_ca_batch_items')->where('batch_id', $batch->id)->where('status', 'in_flight')
                ->update(['status' => 'uncertain', 'result_code' => 'CA_PREVIOUS_ATTEMPT_UNCERTAIN', 'updated_at' => now()]);
            $items = DB::table('wlwy_ca_batch_items')->where('batch_id', $batch->id)->where('status', 'queued')->orderBy('id')->limit($limit)->get();
            foreach ($items as $item) {
                $this->process($item, $batch);
            }
            if (! DB::table('wlwy_ca_batch_items')->where('batch_id', $batch->id)->whereIn('status', ['queued', 'in_flight'])->exists()) {
                $bad = DB::table('wlwy_ca_batch_items')->where('batch_id', $batch->id)->whereNotIn('status', ['accepted', 'confirmed', 'existing', 'simulated', 'tracking_staged'])->exists();
                DB::table('wlwy_ca_batches')->where('id', $batch->id)->update(['status' => $bad ? 'completed_partial' : 'completed', 'updated_at' => now()]);
            }

            return ['processed' => $items->count()];
        } finally {
            $lock->release();
        }
    }

    private function process(object $item, object $batch): void
    {
        $status = 'blocked';
        $code = 'CA_PRECHECK_FAILED';
        $oms = null;
        $claimed = false;
        try {
            $actor = User::query()->find($batch->operator_user_id);
            if (! $actor || ! $actor->is_active || ! $actor->can('logistics.operate') || ! app(LogisticsExecutionAccess::class)->allows($actor)) {
                throw new RuntimeException('CA_OPERATOR_REVOKED');
            }
            $order = Order::query()->eligibleForOperations()->findOrFail($item->order_id);
            $q = Shipment::query()->whereKey($item->shipment_id);
            app(OrderProgressQuery::class)->overseasReady($q);
            if (! $q->exists()) {
                throw new RuntimeException('CA_REVIEW_CHANGED');
            }
            $payload = $this->payload($order, (bool) $batch->dry_run);
            if ($order->shipment->id !== (int) $item->shipment_id || ! hash_equals($item->payload_hash, hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR)))) {
                throw new RuntimeException('CA_ORDER_CHANGED');
            }
            if ($batch->dry_run) {
                $status = 'simulated';
                $code = 'CA_SIMULATED_NO_IO';
            } else {
                if (! self::liveAllowed((int) $order->id)) {
                    throw new RuntimeException('CA_CREATE_DISABLED');
                }
                $connection = $this->connection((int) $order->shipment->warehouse_id);
                // For a split, never turn an already submitted whole parent into a
                // second physical shipment. A shipped sibling is independent.
                if ($order->fulfillment_parent_id !== null) {
                    $parent = $order->fulfillmentParent;
                    $parentReferences = array_values(array_unique([$this->refs->canada($parent), (string) $parent->erp_order_id]));
                    foreach ($this->gateway->exactStatuses($connection, $parentReferences) as $parentMatches) {
                        if ($parentMatches !== []) {
                            throw new RuntimeException('CA_SPLIT_PARENT_ALREADY_SUBMITTED');
                        }
                    }
                }
                $matches = $this->gateway->exactStatus($connection, $item->reference);
                if ($matches === [] && $order->erp_order_id !== $item->reference) {
                    $matches = $this->gateway->exactStatus($connection, (string) $order->erp_order_id);
                }
                if (count($matches) > 1) {
                    throw new RuntimeException('CA_DUPLICATE_REFERENCE');
                }
                if ($matches !== []) {
                    $status = 'exception';
                    $code = 'CA_EXISTING_NO_CREATE';
                    $oms = (string) $matches[0]['consignment_no'];
                } else {
                    $this->gateway->assertDispatchCatalog($connection, array_column($payload['oconsignment_sku'], 'sku_code'), $payload['customer_code']);
                    $claimed = DB::table('wlwy_ca_batch_items')->where('id', $item->id)->where('status', 'queued')
                        ->update(['status' => 'in_flight', 'updated_at' => now()]) === 1;
                    if (! $claimed) {
                        return;
                    }
                    $reply = DB::transaction(function () use ($order, $item, $connection) {
                        $locked = Order::query()->eligibleForOperations()->whereKey($order->id)->lockForUpdate()->firstOrFail();
                        AllocationDispatchFence::assertAutomaticAllowed($locked);
                        $q = Shipment::query()->whereKey($item->shipment_id);
                        app(OrderProgressQuery::class)->overseasReady($q);
                        if (! $q->exists()) {
                            throw new RuntimeException('CA_REVIEW_CHANGED');
                        }
                        $body = $this->payload($locked);
                        if (! hash_equals($item->payload_hash, hash('sha256', json_encode($body, JSON_THROW_ON_ERROR)))) {
                            throw new RuntimeException('CA_ORDER_CHANGED');
                        }

                        return $this->gateway->create($connection, $body, (int) $item->id);
                    }, 1);
                    $oms = trim((string) ($reply['consignment_no'] ?? ''));
                    if ($oms === '' || strlen($oms) > 100) {
                        throw new RuntimeException('CA_ACK_ID_MISSING');
                    }
                    $status = 'accepted';
                    $code = 'CA_ACK_PENDING_READBACK';
                }
            }
        } catch (\Throwable $error) {
            $status = $claimed ? 'uncertain' : 'blocked';
            $code = $claimed ? 'CA_CREATE_UNCERTAIN'
                : ($error instanceof RuntimeException && self::isPreCreateFailureCode($error->getMessage())
                    ? $error->getMessage() : 'CA_PRECHECK_FAILED');
        }
        DB::table('wlwy_ca_batch_items')->where('id', $item->id)->update(['status' => $status, 'result_code' => $code, 'provider_order_id' => $oms, 'updated_at' => now()]);
    }
}
