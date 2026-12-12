<?php

namespace App\Modules\Logistics\Application\Xlwms;

use App\Modules\Logistics\Infrastructure\Xlwms\DeRestockWriteTransport;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class DeRestockSubmission
{
    public function __construct(private DeRestockPreflight $preflight, private DeRestockWriteClaim $claims, private DeRestockWriteTransport $transport) {}

    public function sku(int $id, string $snapshotHash, string $sku, string $defaultsHash, array $profile, int $actor): array
    {
        if (! DeRestockWriteClaim::allowed($id)) {
            throw new RuntimeException('DE_RESTOCK_WRITE_DISABLED');
        }
        $p = $this->preflight->preview($id);
        if (! hash_equals($p['snapshot_hash'], $snapshotHash) || $p['existing'] || $p['inbound_claim'] || DB::table('de_restock_inbounds')->where('order_id', $id)->exists()) {
            throw new RuntimeException('DE_RESTOCK_PREVIEW_STALE_OR_EXISTING');
        }
        $r = collect($p['sku_rows'])->firstWhere('sku', $sku);
        if (! $r || $r['sku'] !== $sku || $r['status'] !== 'missing' || $r['registration_claim'] || ! hash_equals($r['registration_defaults_hash'], $defaultsHash)) {
            throw new RuntimeException('DE_RESTOCK_SKU_PREVIEW_STALE');
        }
        $payload = DeRestockSkuPlan::payload($r['registration_defaults'], $profile);
        $c = $this->claims->claim($id, $snapshotHash, 'sku', $sku, $payload, $actor);

        return $this->transport->send($c['id'], $c['token']);
    }

    public function inbound(int $id, string $snapshotHash, string $payloadHash, int $actor): array
    {
        if (! DeRestockWriteClaim::allowed($id)) {
            throw new RuntimeException('DE_RESTOCK_WRITE_DISABLED');
        }
        $p = $this->preflight->preview($id);
        if (! $p['payload'] || ! hash_equals($p['snapshot_hash'], $snapshotHash) || ! hash_equals($p['payload_hash'], $payloadHash) || $p['existing'] || $p['inbound_claim'] || DB::table('de_restock_inbounds')->where('order_id', $id)->exists()) {
            throw new RuntimeException('DE_RESTOCK_PREVIEW_STALE_OR_EXISTING');
        }
        if (! collect($p['sku_rows'])->every(fn ($r) => $r['status'] === 'approved')) {
            throw new RuntimeException('DE_RESTOCK_SKU_NOT_APPROVED');
        }
        $body = $p['payload'];
        $body['isSubmit'] = 1;
        $c = $this->claims->claim($id, $snapshotHash, 'inbound', $body['referOrderNo'], $body, $actor);

        return $this->transport->send($c['id'],$c['token']);
    }
}
