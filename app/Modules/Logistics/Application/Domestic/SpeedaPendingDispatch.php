<?php

namespace App\Modules\Logistics\Application\Domestic;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Logistics\Application\LogisticsExecutionAccess;
use App\Modules\Logistics\Experience\Jobs\ProcessSpeedaPendingOrder;
use App\Modules\Logistics\Infrastructure\Models\WarehouseDispatchState;
use App\Modules\Logistics\Infrastructure\Speeda\HualeiGateway;
use App\Modules\Orders\Application\DomesticShippingHold;
use App\Modules\Orders\Application\OrderProgressQuery;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use RuntimeException;

final class SpeedaPendingDispatch
{
    // R5.4 owns real-order authorization, carrier contract and secure transport.
    public function enabled(): bool
    {
        return app()->environment('testing') && config('speeda_outbound.create_enabled')
            && config('speeda_outbound.pending_enabled');
    }

    private function pending(): Builder
    {
        return app(OrderProgressQuery::class)->domesticReady(Order::query()->eligibleForOperations()
            ->whereDoesntHave('activeFulfillmentChildren')
            ->whereDoesntHave('externalReferences', fn ($q) => $q->where('provider', 'historical_logistics'))
            ->where(fn ($q) => $q->whereNull('workflow_status')->orWhereNotIn('workflow_status', DomesticShippingHold::STORED_CODES))
            ->where(fn ($q) => $q->whereNull('routing_warehouse_code')->orWhere('routing_warehouse_code', 'FACTORY')));
    }

    /** Local eligibility only. No provider requests and no automatic carrier changes. */
    public function plan(int $id): array
    {
        $o = Order::query()->with(['shipment.warehouse', 'items.product', 'address'])->find($id);
        $s = $o?->shipment;
        if (! $s || $s->carrier !== '4PX') {
            return ['order_id' => $id, 'status' => 'skipped', 'reason' => '非4PX订单，不调用速达API'];
        }
        if (! $this->pending()->whereKey($id)->exists() || ! $s->warehouse?->is_active
            || ! app(DomesticCarrierDefaults::class)->ready($o)) {
            return ['order_id' => $id, 'status' => 'blocked', 'reason' => '未满足当前国内待发货及物流商确认条件'];
        }
        if (filled($s->tracking_number) || WarehouseDispatchState::query()->where('shipment_id', $s->id)->exists()) {
            return ['order_id' => $id, 'status' => 'blocked', 'reason' => '已有物流单号或提交记录，请核对原单，不重复提交'];
        }
        try {
            $service = app(SpeedaApiPayloadFactory::class)->verifiedService($o);
            $this->declarationFacts($o, $service);
        } catch (RuntimeException $e) {
            return ['order_id' => $id, 'status' => 'blocked', 'reason' => $e->getMessage()];
        }

        return ['order_id' => $id, 'status' => 'ready', 'reason' => '符合本地候选条件，仍需正式接口预检',
            'fingerprint' => $this->fingerprint($o)];
    }

    public function submit(array $ids, ?int $actorId, bool $preview = true): array
    {
        $results = [];
        foreach (array_slice(array_unique(array_map('intval', $ids)), 0, 100) as $id) {
            $row = $this->plan($id);
            if ($row['status'] === 'ready' && ! $preview && $this->enabled()) {
                ProcessSpeedaPendingOrder::dispatch($id, $row['fingerprint'], $actorId)->afterCommit();
                $row['status'] = 'queued';
                $row['reason'] = '已登记候选队列，尚未确认物流商接单';
            }
            unset($row['fingerprint']);
            $results[] = $row;
        }

        return $results;
    }

    public function scan(): array
    {
        if (! $this->enabled() || ! config('speeda_outbound.auto_enabled')
            || ! is_numeric(config('speeda_outbound.auto_min_shipment_id'))) {
            return [];
        }
        // Explicit cutover only: do not drain the historical pending backlog.
        $min = (int) config('speeda_outbound.auto_min_shipment_id');
        if ($min < 1) {
            return [];
        }
        $ids = $this->pending()->whereHas('shipment', fn ($q) => $q->where('carrier', '4PX')
            ->where('id', '>=', $min)->where(fn ($x) => $x->whereNull('tracking_number')->orWhere('tracking_number', '')))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('warehouse_dispatch_states as d')
                ->join('shipments as s', 's.id', '=', 'd.shipment_id')->whereColumn('s.order_id', 'orders.id'))
            ->orderBy('id')->limit(25)->pluck('id')->all();

        return $this->submit($ids, null, false);
    }

    public function process(int $id, string $fingerprint, ?int $actorId): array
    {
        if (! $this->enabled()) {
            return ['status' => 'disabled'];
        }
        if ($actorId !== null) {
            $actor = User::find($actorId);
            if (! $actor?->is_active || ! app(LogisticsExecutionAccess::class)->allows($actor)) {
                return ['status' => 'blocked', 'reason' => '操作权限已失效'];
            }
        } elseif (! config('speeda_outbound.auto_enabled')) {
            return ['status' => 'disabled'];
        }
        $plan = $this->plan($id);
        if ($plan['status'] !== 'ready' || ! hash_equals($plan['fingerprint'], $fingerprint)) {
            return ['status' => 'blocked', 'reason' => '订单物流商、渠道或业务数据已变化；原任务取消'];
        }
        $order = Order::query()->with(['shipment.warehouse', 'items.product', 'address'])->findOrFail($id);
        $facts = $this->declarationFacts($order, $order->shipment->service);
        // Existing transport retains durable claim and testing-only fence.
        $gateway = app(HualeiGateway::class);
        $result = $gateway->createCandidate($id, $facts['declarations'], $facts['duty_type'], $facts['pieces'], $fingerprint);
        try {
            $readback = $gateway->reconcileCandidate($id);
        } catch (\Throwable) {
            // ACK is durable. A failed readback is not permission to create again.
            $readback = 'waiting_readback';
        }

        return ['status' => 'accepted', 'provider_order_id' => $result['order_id'], 'readback' => $readback];
    }

    /** Reconcile persisted ACKs only; does not create, ship or contact other carriers. */
    public function refreshAccepted(): array
    {
        if (! $this->enabled()) {
            return [];
        }
        $ids = WarehouseDispatchState::query()->where('provider', 'speeda')->where('status', 'oms_unverified')
            ->whereNotNull('provider_order_no')->orderBy('last_checked_at')->orderBy('id')->limit(25)->get();
        $result = [];
        foreach ($ids as $state) {
            try {
                $status = app(HualeiGateway::class)->reconcileCandidate((int) $state->order_id);
            } catch (\Throwable) {
                $status = 'waiting_readback';
            }
            // Rotate deferred orders, so a failed readback cannot starve the next batch.
            WarehouseDispatchState::query()->whereKey($state->id)->where('status', 'oms_unverified')
                ->update(['last_checked_at' => now()]);
            $result[] = ['order_id' => $state->order_id, 'status' => $status];
        }

        return $result;
    }

    public function fingerprint(Order $order): string
    {
        $s = $order->shipment;

        return hash('sha256', json_encode([
            $order->id, $order->workflow_revision, $order->routing_revision, $s?->id, $s?->warehouse_id,
            $s?->carrier, $s?->service, $s?->carrier_service_id, $s?->carrier_selection_source,
            $order->address?->getAttributes(), $order->items->sortBy('id')->map(fn ($i) => $i->getAttributes())->values()->all(),
            config('speeda_outbound.declarations'), config('speeda_outbound.parcel_policies'),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    private function declarationFacts(Order $order, string $service): array
    {
        // No guessed customs values. Server-owned approved policies only, empty until supplied.
        $policies = config('speeda_outbound.parcel_policies', []);
        $policy = $policies[$service] ?? null;
        if (! is_array($policy) || ! in_array($policy['duty_type'] ?? '', ['DDP', 'DDU'], true)
            || ! is_int($policy['pieces'] ?? null) || $policy['pieces'] < 1 || $policy['pieces'] > 100) {
            throw new RuntimeException('缺少已批准的税费及包裹件数规则');
        }
        $catalog = config('speeda_outbound.declarations', []);
        $declarations = [];
        foreach ($order->items as $item) {
            $d = $catalog[$item->product?->sku ?? ''] ?? null;
            if (! is_array($d) || blank($d['title'] ?? null) || ! is_int($d['unit_cents'] ?? null)
                || $d['unit_cents'] <= 0 || ! preg_match('/^[A-Z]{3}$/D', (string) ($d['currency'] ?? ''))
                || $item->quantity < 1) {
                throw new RuntimeException('缺少已批准的商品申报规则');
            }
            $declarations[$item->id] = ['title' => $d['title'], 'currency' => $d['currency'],
                'total_amount' => number_format($d['unit_cents'] * $item->quantity / 100, 2, '.', '')];
        }
        if ($declarations === []) {
            throw new RuntimeException('缺少已批准的商品申报规则');
        }

        return ['declarations' => $declarations, 'duty_type' => $policy['duty_type'], 'pieces' => $policy['pieces']];
    }
}
