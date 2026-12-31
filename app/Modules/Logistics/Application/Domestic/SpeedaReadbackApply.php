<?php

namespace App\Modules\Logistics\Application\Domestic;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Logistics\Application\Email\ShippingEmailCenter;
use App\Modules\Logistics\Application\LogisticsExecutionAccess;
use App\Modules\Logistics\Application\OverseaFiles\WarehouseOrderReference;
use App\Modules\Logistics\Application\ShipmentService;
use App\Modules\Logistics\Application\ShipmentWebsiteSyncHandoff;
use App\Modules\Logistics\Infrastructure\Models\Shipment;
use App\Modules\Orders\Application\OrderProgressQuery;
use App\Modules\Orders\Infrastructure\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class SpeedaReadbackApply
{
    /** An operator must independently verify this order in their Speeda account. */
    public function apply(int $id, string $token, string $verifiedTracking, Authenticatable $actor): array
    {
        abort_unless(app(LogisticsExecutionAccess::class)->allows($actor), 403);
        abort_unless(config('speeda_outbound.readback_apply_enabled'), 409, '速达回填尚未启用');
        $preview = app(SpeedaReadbackPreview::class);
        $row = $preview->preview([$id])['rows'][0] ?? [];
        abort_unless(($row['status'] ?? '') === 'matched' && isset($row['review_token'])
            && hash_equals($row['review_token'], $token)
            && ($row['tracking_number'] ?? '') === $verifiedTracking, 409, '原单或速达单号发生变化，请重新查询并核对');

        return $this->persist($id, $token, $verifiedTracking, $row, $actor);
    }

    /**
     * Owner-approved exact-reference mode uses the already eligible local
     * fulfillment and a fresh exact provider match, without a second staff
     * review or per-order canary. This is not an account-ownership attestation.
     * The old tracking-only canary remains available when this policy is off.
     */
    public function applyAutomatic(int $id, ?string $expectedTrackingHash = null): array
    {
        if (! $this->autoScope($id)) {
            return ['status' => 'auto_not_authorized'];
        }
        $row = app(SpeedaReadbackPreview::class)->preview([$id])['rows'][0] ?? [];
        if (($row['status'] ?? '') !== 'matched' || empty($row['review_token'])
            || (! $this->referenceMatchPolicy() && ($row['provider_order_id'] ?? '') !== (string) config('speeda_outbound.readback_auto_canary_provider_id'))) {
            return ['status' => 'auto_identity_unverified'];
        }

        // Optional exact recovery guard for a predetermined receipt, not an ordinary polling requirement.
        if ($expectedTrackingHash !== null && ! hash_equals($expectedTrackingHash, hash('sha256', $row['tracking_number']))) {
            return ['status' => 'auto_receipt_changed'];
        }

        return $this->persist($id, $row['review_token'], $row['tracking_number'], $row, null);
    }

    public function referenceMatchPolicy(): bool
    {
        return (bool) config('speeda_outbound.tracking_confirmation_enabled');
    }

    public function autoScope(int $id): bool
    {
        if (! config('speeda_outbound.readback_auto_enabled')
            || ! config('speeda_outbound.readback_poll_enabled') || $id <= 0) {
            return false;
        }
        if ($this->referenceMatchPolicy()) {
            return true; // preview and locked persistence still restrict to eligible 4PX orders
        }

        return $id === (int) config('speeda_outbound.readback_auto_canary_order_id')
            && preg_match('/^[1-9][0-9]*$/D', (string) config('speeda_outbound.customer_id')) === 1
            && preg_match('/^[1-9][0-9]*$/D', (string) config('speeda_outbound.readback_auto_canary_provider_id')) === 1
            && preg_match('/^[a-f0-9]{64}$/D', (string) config('speeda_outbound.readback_auto_canary_identity')) === 1;
    }

    /** Bind independently account-verified provider identity to the local shipment facts. */
    public function identityFingerprint(Order $order, string $providerId): string
    {
        $order->loadMissing(['shipment', 'address', 'items']);
        $s = $order->shipment;

        return hash_hmac('sha256', json_encode([
            (string) config('speeda_outbound.customer_id'), $order->id,
            app(WarehouseOrderReference::class)->warehouse($order), $providerId,
            $order->workflow_revision, $order->routing_revision,
            $s?->id, $s?->warehouse_id, $s?->carrier, $s?->service, $s?->carrier_service_id,
            $s?->tracking_number, $s?->updated_at?->toIso8601String(),
            $order->address?->getAttributes(), $order->items->sortBy('id')->map(fn ($i) => $i->getAttributes())->values()->all(),
        ], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    /**
     * Resolve the original persisted ERP identifier through the existing
     * warehouse-reference contract. Include soft-deleted collision candidates.
     */
    public function hasUniqueWarehouseReference(Order $order, string $reference): bool
    {
        $resolver = app(WarehouseOrderReference::class);
        if ($resolver->warehouse($order) !== $reference) {
            return false;
        }
        $candidates = Order::withTrashed()->where(function ($q) use ($reference): void {
            $q->whereRaw('LOWER(TRIM(erp_order_id)) = ?', [strtolower($reference)]);
            if (preg_match('/^(C|KOL)([0-9]+)-007([A-Z](?:-(?:[2-9]|[1-9][0-9]))?)?$/D', $reference, $m)) {
                $legacy = ($m[1] === 'KOL' ? 'k' : 'c').$m[2].strtolower($m[3] ?? '');
                $q->orWhereRaw('LOWER(TRIM(erp_order_id)) LIKE ?', ['%-'.$legacy]);
            }
        })->get();
        $matches = $candidates->filter(function (Order $candidate) use ($resolver, $reference): bool {
            try {
                return $resolver->warehouse($candidate) === $reference;
            } catch (\DomainException) {
                return false;
            }
        });

        return $matches->count() === 1 && (int) $matches->first()->id === (int) $order->id;
    }

    /** Compare persisted instants, not MySQL's session-rendered wall clock. */
    private function unchangedShipmentFacts(Shipment $shipment): array
    {
        $facts = collect($shipment->getAttributes())->except(['tracking_number', 'updated_at'])->all();
        if ($shipment->getConnection()->getDriverName() === 'mysql') {
            $timestamps = $shipment->getConnection()->table($shipment->getTable())->where('id', $shipment->getKey())
                ->selectRaw('UNIX_TIMESTAMP(created_at) AS created_epoch, UNIX_TIMESTAMP(shipped_at) AS shipped_epoch')->first();
            abort_unless($timestamps !== null, 409, '回填前后时间戳无法核实');
            $facts['created_at'] = $timestamps->created_epoch === null ? null : (string) $timestamps->created_epoch;
            $facts['shipped_at'] = $timestamps->shipped_epoch === null ? null : (string) $timestamps->shipped_epoch;
        }

        return $facts;
    }

    private function persist(int $id, string $token, string $verifiedTracking, array $row, ?Authenticatable $actor): array
    {
        $preview = app(SpeedaReadbackPreview::class);

        $result = Cache::lock('speeda-readback-tracking:'.hash('sha256', strtoupper($verifiedTracking)), 30)->block(3,
            fn () => DB::transaction(function () use ($id, $token, $verifiedTracking, $actor, $preview, $row): array {
                $order = app(OrderProgressQuery::class)->domesticReady(Order::query()->eligibleForOperations())
                    ->whereKey($id)->lockForUpdate()->firstOrFail();
                $shipment = $order->shipment()->lockForUpdate()->firstOrFail();
                $shipment->load('warehouse');
                $order->setRelation('shipment', $shipment);
                abort_unless($shipment->carrier === '4PX' && $shipment->warehouse?->is_active
                    && app(DomesticDispatchEligibility::class)->blockers($order) === []
                    && app(DomesticCarrierDefaults::class)->ready($order)
                    && ! $order->activeFulfillmentChildren()->exists()
                    && ! $order->externalReferences()->where('provider', 'historical_logistics')->exists(), 409, '订单已不属于可回填的4PX待发货范围');
                $ref = app(WarehouseOrderReference::class)->warehouse($order);
                abort_unless($ref === $row['reference'] && $this->hasUniqueWarehouseReference($order, $ref)
                    && hash_equals($token, $preview->reviewToken($order, $ref, $row)), 409, '原单身份或履约信息已变化');
                abort_if(DB::table('warehouse_dispatch_states')->where('shipment_id', $shipment->id)->exists(),
                    409, '本单有独立仓库提交记录，请使用原核对流程');
                abort_if(filled($shipment->tracking_number) && $shipment->tracking_number !== $verifiedTracking,
                    409, '已有不同物流单号，不自动覆盖');
                abort_if(DB::table('shipments')->where('id', '!=', $shipment->id)->where('tracking_number', $verifiedTracking)->exists(),
                    409, '单号已关联其他订单');
                if ($actor === null) {
                    abort_unless($this->autoScope($id), 409, '速达自动回填未启用');
                    // A staff correction/clear must never be undone by an automatic replay.
                    if ($order->operationalMarkers()->where('marker', 'speeda_auto_readback_applied')->exists()
                        && (! $this->referenceMatchPolicy() || blank($shipment->tracking_number)
                            || $order->operationalMarkers()->where('marker', 'speeda_tracking_policy_confirmed')->exists())) {
                        return ['status' => 'auto_already_applied'];
                    }
                    if ($this->referenceMatchPolicy()) {
                        abort_unless($order->operationalMarkers()->where('marker', 'domestic_reviewed')->exists(), 409, '订单尚未通过国内发货审核');
                    } else {
                        abort_unless(($row['provider_order_id'] ?? '') === (string) config('speeda_outbound.readback_auto_canary_provider_id')
                            && hash_equals((string) config('speeda_outbound.readback_auto_canary_identity'),
                                $this->identityFingerprint($order, $row['provider_order_id'])), 409, '速达账户订单身份或待发货资料已变化');
                    }
                }
                if ($shipment->tracking_number === $verifiedTracking && ! $this->referenceMatchPolicy()) {
                    return ['status' => 'noop', 'tracking_number' => $verifiedTracking];
                }
                $route = $shipment->only(['warehouse_id', 'carrier', 'service', 'carrier_service_id']);
                $unchanged = $actor === null ? $this->unchangedShipmentFacts($shipment) : null;
                $service = app(ShipmentService::class);
                $saved = $actor === null
                    ? $service->saveVerifiedSpeedaTrackingDraft($order, $verifiedTracking)
                    : $service->saveDraft($order, ['tracking_number' => $verifiedTracking], $actor);
                if ($unchanged !== null) {
                    abort_unless($this->unchangedShipmentFacts($saved->shipment) === $unchanged,
                        409, '自动回填不得修改其他履约字段');
                }
                abort_unless($saved->shipment->only(array_keys($route)) === $route
                    && $saved->shipment->shipment_status === 'pending'
                    && $saved->shipment->shipped_at === null
                    && $saved->shipment->tracking_number === $verifiedTracking, 409, '回填结果不符合待发货契约');
                if ($actor === null) {
                    $order->operationalMarkers()->firstOrCreate(['marker' => 'speeda_auto_readback_applied'], ['marked_at' => now()]);
                }
                app(AuditRecorder::class)->record(
                    $actor ? AuditActor::user($actor, AuditSource::Web) : AuditActor::system(AuditSource::InternalSystem),
                    $actor ? 'speeda.manual_readback.applied' : 'speeda.auto_readback.applied',
                    get_class($shipment), $shipment->id,
                    before: ['tracking_number' => $shipment->tracking_number],
                    after: ['tracking_number' => $verifiedTracking, 'provider_order_id' => $row['provider_order_id'], 'reference' => $ref,
                        'transfer_number' => $row['transfer_number'] ?? null,
                        'account_verified' => $actor !== null || ! $this->referenceMatchPolicy(),
                        'match_basis' => $actor ? 'operator_account_review' : ($this->referenceMatchPolicy() ? 'owner_exact_reference_policy' : 'independent_canary'), ...(blank($shipment->tracking_number) ? app(ShippingEmailCenter::class)->auditMarker($saved->shipment, 'speeda_exact_tracking_readback') : [])],
                    reason: $actor ? 'operator_verified_speeda_account_order' : ($this->referenceMatchPolicy() ? 'owner_exact_reference_match' : 'independently_verified_speeda_canary_identity')
                );

                // Owner-approved Speeda-only administrative confirmation policy.
                // Keep identity, current route, payment, hold and stock checks.
                if (config('speeda_outbound.tracking_confirmation_enabled')) {
                    $confirmedAt = CarbonImmutable::now('UTC');
                    $confirmed = $service->markShipped($saved, [
                        'tracking_number' => $verifiedTracking,
                        'shipped_at' => $confirmedAt,
                        'logistics_note' => $saved->shipment->logistics_note,
                    ], $actor);
                    abort_unless($confirmed->shipment->only(array_keys($route)) === $route
                        && $confirmed->shipment->shipment_status === 'shipped'
                        && $confirmed->shipment->tracking_number === $verifiedTracking, 409, '速达规则确认结果不一致');
                    $order->operationalMarkers()->create(['marker' => 'speeda_tracking_policy_confirmed', 'marked_at' => $confirmedAt]);
                    app(AuditRecorder::class)->record(
                        $actor ? AuditActor::user($actor, AuditSource::Web) : AuditActor::system(AuditSource::InternalSystem),
                        'speeda.fulfillment.tracking_policy_confirmed', get_class($shipment), $shipment->id,
                        before: ['shipment_status' => 'pending'],
                        after: ['shipment_status' => 'shipped', 'tracking_number' => $verifiedTracking,
                            'provider_order_id' => $row['provider_order_id'], 'reference' => $ref,
                            'confirmation_time_utc' => $confirmedAt->toIso8601String(),
                            'physical_handoff_verified' => false, 'confirmation_basis' => 'owner_tracking_readback_policy'],
                        reason: 'owner_tracking_readback_policy_not_physical_scan'
                    );

                    return ['status' => 'tracking_confirmed', 'tracking_number' => $verifiedTracking];
                }

                return ['status' => 'saved', 'tracking_number' => $verifiedTracking];
            }));
        if ($result['status'] === 'tracking_confirmed') {
            // Existing durable Sync OS, after committing the local transaction.
            $result['website_sync'] = app(ShipmentWebsiteSyncHandoff::class)
                ->afterShipmentSaved(Order::query()->findOrFail($id))['status'];
        }

        return $result;
    }
}
