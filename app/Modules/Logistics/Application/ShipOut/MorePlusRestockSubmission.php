<?php

namespace App\Modules\Logistics\Application\ShipOut;

use App\Modules\Logistics\Infrastructure\ShipOut\MorePlusRestockWriteTransport;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Explicit canary-only submission. Existing warehouse records are never recreated. */
final class MorePlusRestockSubmission
{
    public function __construct(private MorePlusRestockPreflight $preflight, private MorePlusRestockWriteClaim $claims, private MorePlusRestockWriteTransport $transport) {}

    public function sku(int $id, string $snapshotHash, string $sku, string $defaultsHash, array $profile, int $actor): array
    {
        if (! MorePlusRestockWriteClaim::allowed($id)) {
            throw new RuntimeException('MP_RESTOCK_WRITE_DISABLED');
        }
        $p = $this->preflight->preview($id);
        if (! hash_equals($p['snapshot_hash'], $snapshotHash)) {
            throw new RuntimeException('MP_RESTOCK_PREVIEW_STALE');
        }
        if ($p['existing'] || $p['inbound_claim'] || DB::table('moreplus_restock_inbounds')->where('order_id', $id)->exists()) {
            throw new RuntimeException('MP_RESTOCK_EXISTING_REQUIRED');
        }
        $r = collect($p['sku_rows'])->firstWhere('sku', $sku);
        if (! $r || $r['status'] !== 'missing' || $r['sku'] !== $sku) {
            throw new RuntimeException('MP_SKU_ALREADY_EXISTS_OR_CONFLICT');
        }
        if (! hash_equals($r['registration_defaults_hash'], $defaultsHash)) {
            throw new RuntimeException('MP_RESTOCK_PREVIEW_STALE');
        }
        $payload = MorePlusSkuRegistrationPlan::payload($r['registration_defaults'], $profile);
        $c = $this->claims->claim($id, $snapshotHash, 'sku', $sku, $payload, $actor);
        $result = $this->transport->send($c['id'], $c['token']);

        return ['state' => $result['state'], 'sku' => $sku, 'provider_sku_id' => $result['receipt']['skuId'], 'review_required' => true];
    }

    public function inbound(int $id, string $snapshotHash, string $payloadHash, int $actor): array
    {
        if (! MorePlusRestockWriteClaim::allowed($id)) {
            throw new RuntimeException('MP_RESTOCK_WRITE_DISABLED');
        }
        $p = $this->preflight->preview($id);
        if (! $p['payload'] || ! hash_equals($p['snapshot_hash'], $snapshotHash) || ! hash_equals($p['payload_hash'], $payloadHash)) {
            throw new RuntimeException('MP_RESTOCK_PREVIEW_STALE');
        }
        if ($p['existing'] || DB::table('moreplus_restock_inbounds')->where('order_id', $id)->exists()) {
            throw new RuntimeException('MP_RESTOCK_EXISTING_REQUIRED');
        }
        if (! collect($p['sku_rows'])->every(fn ($r) => $r['status'] === 'warehouse_approved')) {
            throw new RuntimeException('MP_RESTOCK_WAREHOUSE_SKU_APPROVAL_REQUIRED');
        }
        foreach ($p['sku_rows'] as $r) {
            $claim = DB::table('moreplus_restock_write_claims')->where('kind', 'sku')->where('identity', $r['sku'])->first();
            if ($claim && $claim->acknowledgement) {
                $ack = json_decode($claim->acknowledgement, true, 512, JSON_THROW_ON_ERROR);
                if (($ack['omsSku'] ?? null) !== $r['sku'] || ($ack['skuId'] ?? null) !== $r['sku_id']) {
                    throw new RuntimeException('MP_RESTOCK_SKU_IDENTITY_CONFLICT');
                }
            }
        }
        $b = $p['payload'];
        $c = $this->claims->claim($id, $snapshotHash, 'inbound', $b['inboundBizUniqueNO'], $b, $actor);
        $result = $this->transport->send($c['id'], $c['token']);

        // ACK is not verification. Separate exact GET / official-PDF binding is mandatory.
        return ['state' => $result['state'], 'inbound_no' => $result['receipt']['inboundOrderNO'], 'verified' => false];
    }
}
