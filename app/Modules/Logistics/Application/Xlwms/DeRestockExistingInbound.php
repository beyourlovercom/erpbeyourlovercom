<?php

namespace App\Modules\Logistics\Application\Xlwms;

use App\Modules\Logistics\Infrastructure\Xlwms\XlwmsInventoryReadOnlyGateway;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class DeRestockExistingInbound
{
    public function __construct(private DeRestockPreflight $preflight, private XlwmsInventoryReadOnlyGateway $gateway, private XlwmsInventoryPageParser $parser, private DeRestockPdfVerifier $verifier) {}

    private function proof($connection, string $inbound, array $body): array
    {
        $d = $this->gateway->inboundDetail($connection, $inbound);
        if (! $d || ! in_array($d['status'] ?? null, [1, 2, 3, 4], true)) {
            throw new RuntimeException('DE_RESTOCK_STATUS');
        }
        DeRestockContract::requireBinding($body, $d, $inbound);
        $rows = [];
        $total = null;
        for ($page = 1; $page <= 20; $page++) {
            $p = $this->parser->productPage($this->gateway->deRestockBoxPage($connection, $inbound, $page), $page, 100);
            $total ??= $p['total'];
            if ($p['total'] !== $total || $total !== count($body['boxTypeList'])) {
                throw new RuntimeException('DE_RESTOCK_BOX_COUNT');
            }
            array_push($rows, ...$p['rows']);
            if (count($rows) === $total) {
                break;
            }
            if (count($p['rows']) !== 100) {
                throw new RuntimeException('DE_RESTOCK_BOX_COUNT');
            }
        }
        if (count($rows) !== $total) {
            throw new RuntimeException('DE_RESTOCK_BOX_COUNT');
        }

        return DeRestockBoxProof::build($d, $rows, $inbound, $body);
    }

    public function bind(int $id, string $snapshotHash, string $payloadHash, int $actor): array
    {
        [$o,,$s,$c] = $this->preflight->context($id);
        $p = $this->preflight->preview($id);
        if (! $p['payload'] || count($p['existing']) !== 1 || ! hash_equals($p['snapshot_hash'], $snapshotHash) || ! hash_equals($p['payload_hash'], $payloadHash)) {
            throw new RuntimeException('DE_RESTOCK_PREVIEW_STALE_OR_NO_EXISTING');
        }
        if (DB::table('de_restock_inbounds')->where('order_id', $id)->exists()) {
            $this->bound($id);

            return $this->status($id);
        }
        $body = $p['payload'];
        $inbound = $p['existing'][0]['inbound_no'];
        $claim = DB::table('de_restock_write_claims')->where('kind', 'inbound')->where('identity', $o->reference)->first();
        if ($claim) {
            $sent = $body;
            $sent['isSubmit'] = 1;
            if ((int) $claim->order_id !== $id || ! hash_equals($claim->snapshot_hash, $snapshotHash) || ! hash_equals($claim->payload_hash, hash('sha256', json_encode($sent, JSON_THROW_ON_ERROR)))) {
                throw new RuntimeException('DE_RESTOCK_CLAIM_CONFLICT');
            }
            if ($claim->acknowledgement && (json_decode($claim->acknowledgement, true, 512, JSON_THROW_ON_ERROR)['inbound_no'] ?? null) !== $inbound) {
                throw new RuntimeException('DE_RESTOCK_CLAIM_CONFLICT');
            }
        }
        $proof = $this->proof($c, $inbound, $body);
        $carton = $this->gateway->deRestockCartonPdf($c, $inbound, count($proof['carton']['boxes']));
        $sku = $this->gateway->deRestockSkuPdf($c, $inbound);
        if (strlen($carton) + strlen($sku) > 16 * 1024 * 1024) {
            throw new RuntimeException('DE_RESTOCK_PDF_SIZE');
        }
        $this->verifier->verify($carton, $proof['carton']);
        $this->verifier->verify($sku, $proof['sku']);
        if ($this->proof($c, $inbound, $body) !== $proof) {
            throw new RuntimeException('DE_RESTOCK_READBACK_CHANGED');
        }
        DB::transaction(function () use ($id, $snapshotHash, $payloadHash, $body, $inbound, $proof, $carton, $sku, $actor) {
            $o = DB::table('independent_restock_orders')->where('id', $id)->lockForUpdate()->first();
            $v = DB::table('independent_restock_versions')->where('order_id', $id)->where('version', 2)->sole();
            abort_unless($o && $o->status === 'final' && hash_equals($snapshotHash, hash('sha256', $v->payload)), 409);
            abort_if(DB::table('de_restock_inbounds')->where('order_id', $id)->orWhere('reference', $o->reference)->orWhere('inbound_no', $inbound)->exists(), 409);
            DB::table('de_restock_inbounds')->insert(['order_id' => $id, 'warehouse_id' => $o->warehouse_id, 'reference' => $o->reference, 'inbound_no' => $inbound,
                'snapshot_hash' => $snapshotHash, 'payload_hash' => $payloadHash, 'request_payload' => json_encode($body, JSON_THROW_ON_ERROR), 'proof' => json_encode($proof, JSON_THROW_ON_ERROR),
                'carton_sha256' => hash('sha256', $carton), 'sku_sha256' => hash('sha256', $sku), 'carton_pdf_base64' => base64_encode($carton), 'sku_pdf_base64' => base64_encode($sku),
                'operator_id' => $actor, 'created_at' => now(), 'updated_at' => now()]);
        });

        return $this->status($id);
    }

    public function status(int $id): array
    {
        [,$v] = $this->preflight->context($id);
        $r = DB::table('de_restock_inbounds')->where('order_id', $id)->first(['inbound_no', 'snapshot_hash']);
        if ($r && ! hash_equals($r->snapshot_hash, hash('sha256', $v->payload))) {
            throw new RuntimeException('DE_RESTOCK_PREVIEW_STALE');
        }

        return ['bound' => $r !== null, 'inbound_no' => $r?->inbound_no, 'create_enabled' => DeRestockWriteClaim::allowed($id), 'documents_enabled' => (bool) config('xlwms.de_restock_documents_read_enabled', false)];
    }

    public function bound(int $id): array
    {
        [$o,$v,$s,$c] = $this->preflight->context($id);
        $r = DB::table('de_restock_inbounds')->where('order_id', $id)->first();
        if (! $r || ! hash_equals($r->snapshot_hash, hash('sha256', $v->payload)) || ! hash_equals($r->payload_hash, hash('sha256', $r->request_payload))) {
            throw new RuntimeException('DE_RESTOCK_NOT_BOUND');
        }
        $body = json_decode($r->request_payload, true, 512, JSON_THROW_ON_ERROR);
        $proof = json_decode($r->proof, true, 512, JSON_THROW_ON_ERROR);
        if ($this->proof($c, $r->inbound_no, $body) !== $proof) {
            throw new RuntimeException('DE_RESTOCK_READBACK_CHANGED');
        }
        $carton = base64_decode($r->carton_pdf_base64, true);
        $sku = base64_decode($r->sku_pdf_base64, true);
        if (! is_string($carton) || ! is_string($sku) || ! hash_equals($r->carton_sha256, hash('sha256', $carton)) || ! hash_equals($r->sku_sha256, hash('sha256', $sku))) {
            throw new RuntimeException('DE_RESTOCK_ORIGINAL_CHANGED');
        }

        return [$r, $s, $proof, $carton, $sku];
    }
}
