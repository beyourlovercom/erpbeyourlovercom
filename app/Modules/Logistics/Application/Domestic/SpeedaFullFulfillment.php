<?php

namespace App\Modules\Logistics\Application\Domestic;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Logistics\Application\ShipmentService;
use App\Modules\Logistics\Application\ShipmentWebsiteSyncHandoff;
use App\Modules\Logistics\Infrastructure\SpeedaDeliveryEvidenceGateway;
use App\Modules\Orders\Application\OrderProgressQuery;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Sync\Application\ShipmentUtcTimestamp;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class SpeedaFullFulfillment
{
    /** F3/F4 exact canary only. Account evidence must be verified outside the public query. */
    public function enabledFor(int $id): bool
    {
        return (bool) config('speeda_outbound.full_fulfillment_enabled')
            && ! config('speeda_outbound.tracking_confirmation_enabled')
            && (bool) config('speeda_outbound.readback_poll_enabled')
            && preg_match('/^[1-9][0-9]*$/D', (string) config('speeda_outbound.customer_id')) === 1
            && $id > 0 && $id === (int) config('speeda_outbound.readback_auto_canary_order_id')
            && preg_match('/^[1-9][0-9]*$/D', (string) config('speeda_outbound.readback_auto_canary_provider_id')) === 1
            && preg_match('/^[a-f0-9]{64}$/D', (string) config('speeda_outbound.full_fulfillment_canary_identity')) === 1;
    }

    /** The independent account approval binds the actual number, not a mutable draft timestamp. */
    public function handoffIdentity(Order $order, string $providerId, string $tracking): string
    {
        $order->loadMissing(['shipment', 'address', 'items']);
        $s = $order->shipment;

        return hash_hmac('sha256', json_encode([
            'speeda-handoff-v1', (string) config('speeda_outbound.customer_id'), $order->id,
            $order->erp_order_id, $providerId, $tracking, $order->order_date?->toDateString(),
            $order->workflow_revision, $order->routing_revision,
            $s?->id, $s?->warehouse_id, $s?->carrier, $s?->service, $s?->carrier_service_id,
            $order->address?->getAttributes(), $order->items->sortBy('id')->map(fn ($i) => $i->getAttributes())->values()->all(),
        ], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    /** Read-only. Neither tracking assignment nor a generic transit tag proves handoff. */
    public function preview(int $id): array
    {
        $row = app(SpeedaReadbackPreview::class)->preview([$id])['rows'][0] ?? [];
        if (($row['status'] ?? '') !== 'matched') {
            return ['status' => 'tracking_unverified'];
        }
        $order = Order::query()->eligibleForOperations()->with(['shipment.warehouse', 'address', 'items'])->findOrFail($id);
        $tracking = $row['tracking_number'];
        if (filled($order->shipment?->tracking_number) && $order->shipment->tracking_number !== $tracking) {
            return ['status' => 'tracking_conflict'];
        }
        $remote = app(SpeedaDeliveryEvidenceGateway::class)->inspect('4px', $tracking);
        if (! ($remote['found'] ?? false)) {
            return ['status' => 'awaiting_handoff'];
        }
        if (($remote['provider_reference'] ?? '') !== $row['reference']
            || ($remote['tracking_number'] ?? '') !== $tracking) {
            return ['status' => 'handoff_identity_conflict'];
        }
        if (! in_array($remote['tag'] ?? '', ['InTransit', 'OutForDelivery', 'Delivered'], true)) {
            return ['status' => 'awaiting_handoff'];
        }
        // Only carrier-confirmed exact acceptance messages and its verified timezone.
        // Empty defaults deliberately make a generic scan insufficient.
        $messages = config('speeda_outbound.handoff_checkpoint_messages', []);
        $timezone = (string) config('speeda_outbound.handoff_timezone');
        if (! is_array($messages) || $messages === [] || ! in_array($timezone, timezone_identifiers_list(), true)) {
            return ['status' => 'handoff_contract_unverified'];
        }
        $events = $remote['checkpoint']['events'] ?? [];
        $events[] = ['description' => $remote['checkpoint']['description'] ?? '', 'time' => $remote['provider_updated_at'] ?? ''];
        $accepted = [];
        foreach ($events as $event) {
            if (! in_array($event['description'] ?? '', $messages, true)) {
                continue;
            }
            $raw = $event['time'] ?? '';
            if (! is_string($raw)) {
                continue;
            }
            $t = CarbonImmutable::createFromFormat('!Y-m-d H:i:s', $raw, $timezone);
            if (! $t || $t->format('Y-m-d H:i:s') !== $raw || $t->isFuture()
                || $t->toDateString() < $order->order_date->toDateString()) {
                continue;
            }
            $accepted[] = $t->utc();
        }
        if ($accepted === []) {
            return ['status' => 'awaiting_handoff'];
        }
        usort($accepted, fn ($a, $b) => $a->getTimestamp() <=> $b->getTimestamp());

        return ['status' => filled($order->shipment?->tracking_number) ? 'handoff_verified' : 'tracking_not_saved',
            'reference' => $row['reference'], 'provider_order_id' => $row['provider_order_id'],
            'tracking_number' => $tracking, 'shipped_at_utc' => $accepted[0]->toIso8601String(),
            'identity' => $this->handoffIdentity($order, $row['provider_order_id'], $tracking)];
    }

    /** System-only exact canary. Do not send an immediate WWW request. */
    public function apply(int $id): array
    {
        if (! $this->enabledFor($id)) {
            return ['status' => 'fulfillment_disabled'];
        }

        return Cache::lock('speeda-full-fulfillment:'.$id, 120)->block(3, function () use ($id): array {
            $p = $this->preview($id);
            if ($p['status'] !== 'handoff_verified') {
                return ['status' => $p['status']];
            }
            if ($p['provider_order_id'] !== (string) config('speeda_outbound.readback_auto_canary_provider_id')
                || ! hash_equals((string) config('speeda_outbound.full_fulfillment_canary_identity'), $p['identity'])) {
                return ['status' => 'handoff_account_unverified'];
            }
            $saved = DB::transaction(function () use ($id, $p): Order {
                $order = app(OrderProgressQuery::class)->domesticReady(Order::query()->eligibleForOperations())
                    ->whereKey($id)->lockForUpdate()->firstOrFail();
                $shipment = $order->shipment()->lockForUpdate()->firstOrFail();
                $shipment->load('warehouse');
                $order->setRelation('shipment', $shipment);
                abort_unless($this->enabledFor($id)
                    && $shipment->carrier === '4PX' && $shipment->warehouse?->code === 'FACTORY'
                    && $shipment->warehouse?->is_active
                    && $shipment->tracking_number === $p['tracking_number']
                    && $order->erp_order_id === $p['reference']
                    && Order::withTrashed()->where('erp_order_id', $p['reference'])->count() === 1
                    && app(DomesticDispatchEligibility::class)->blockers($order) === []
                    && app(DomesticCarrierDefaults::class)->ready($order)
                    && ! $order->activeFulfillmentChildren()->exists()
                    && ! $order->externalReferences()->where('provider', 'historical_logistics')->exists()
                    && ! DB::table('warehouse_dispatch_states')->where('shipment_id', $shipment->id)->exists()
                    && hash_equals($p['identity'], $this->handoffIdentity($order, $p['provider_order_id'], $p['tracking_number'])),
                    409, '速达交运订单身份或履约资料变化');
                abort_if(DB::table('shipments')->where('tracking_number', $p['tracking_number'])->where('id', '!=', $shipment->id)->exists(), 409, '物流单号冲突');
                $route = $shipment->only(['warehouse_id', 'carrier', 'service', 'carrier_service_id']);
                $saved = app(ShipmentService::class)->markShipped($order, [
                    'tracking_number' => $p['tracking_number'],
                    'shipped_at' => CarbonImmutable::parse($p['shipped_at_utc'])->utc(),
                    'logistics_note' => $shipment->logistics_note,
                ], null);
                abort_unless($saved->shipment->only(array_keys($route)) === $route
                    && $saved->shipment->tracking_number === $p['tracking_number']
                    && $saved->shipment->shipment_status === 'shipped'
                    && ShipmentUtcTimestamp::forShipment($saved->shipment)->toIso8601String() === $p['shipped_at_utc'],
                    409, '实际发货回执不一致');
                app(AuditRecorder::class)->record(AuditActor::system(AuditSource::InternalSystem),
                    'speeda.fulfillment.handoff_verified', get_class($shipment), $shipment->id,
                    before: ['shipment_status' => 'pending'],
                    after: ['shipment_status' => 'shipped', 'reference' => $p['reference'], 'provider_order_id' => $p['provider_order_id'],
                        'tracking_number' => $p['tracking_number'], 'shipped_at_utc' => $p['shipped_at_utc']],
                    reason: 'independent_account_and_carrier_acceptance_verified');

                return $saved;
            });
            // A WWW failure cannot undo an actual shipment. Reuse durable existing Sync OS.
            $handoff = app(ShipmentWebsiteSyncHandoff::class)->afterShipmentSaved($saved);

            return ['status' => 'shipped', 'website_sync' => $handoff['status']];
        });
    }
}
