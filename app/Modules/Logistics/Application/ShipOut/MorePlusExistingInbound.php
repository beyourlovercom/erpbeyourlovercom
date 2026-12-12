<?php

namespace App\Modules\Logistics\Application\ShipOut;

use App\Modules\Logistics\Infrastructure\ShipOut\ShipOutProductionReadOnlyGateway;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Existing inbound association only. No create/cancel or warehouse write. */
final class MorePlusExistingInbound
{
    public function __construct(private MorePlusRestockPreflight $preflight, private ShipOutProductionReadOnlyGateway $gateway, private MorePlusPdfVerifier $verifier) {}

    public static function readbackProof(array $body, array $r): array
    {
        $id = $r['inboundingId'] ?? null;
        $no = $r['inboundOrderNO'] ?? null;
        $short = $r['inboundingShortBizNO'] ?? null;
        if (($r['warehouseId'] ?? null) !== $body['warehouseId'] || ($r['inboundBizUniqueNO'] ?? null) !== $body['inboundBizUniqueNO']
            || ! is_string($id) || ! preg_match('/^[0-9]{1,30}$/D', $id) || ! is_string($no) || ! preg_match('/^[A-Za-z0-9-]{1,80}$/D', $no)
            || ! is_string($short) || ! preg_match('/^[A-Za-z0-9._-]{1,80}$/D', $short) || ! in_array((string) ($r['status'] ?? ''), ['2', '4', '6'], true)) {
            throw new RuntimeException('MP_RESTOCK_IDENTITY');
        }
        $totals = [];
        $actual = [];
        $codes = [];
        $boxes = [];
        $cases = [];
        foreach ($body['packages'] as $i => $p) {
            if ($p['packageCode'] !== 'BOX-'.($i + 1) || $p['quantity'] !== 1) {
                throw new RuntimeException('MP_RESTOCK_CARTON_SEQUENCE');
            }
            $skuQty = [];
            foreach ($p['items'] as $line) {
                $sku = $line['omsSku'];
                $key = $sku.'|'.$line['skuId'];
                $totals[$key] = ($totals[$key] ?? 0) + $line['quantity'];
                $skuQty[$sku] = $line['quantity'];
            }
            $boxes[] = ['sku_quantities' => $skuQty];
        }
        foreach ($r['inboundItemCount'] ?? [] as $line) {
            $sku = $line['omsSku'] ?? '';
            $key = $sku.'|'.($line['skuId'] ?? '');
            $q = $line['quantity'] ?? null;
            $code = $line['shortCode'] ?? null;
            if (! isset($totals[$key]) || ! is_int($q) || $q < 1 || ! is_string($code) || ! preg_match('/^[A-Za-z0-9._-]{1,60}$/D', $code) || (isset($codes[$sku]) && $codes[$sku] !== $code)) {
                throw new RuntimeException('MP_RESTOCK_READBACK');
            }
            $actual[$key] = ($actual[$key] ?? 0) + $q;
            $codes[$sku] = $code;
        }
        ksort($actual);
        ksort($totals);
        ksort($codes);
        if ($actual !== $totals || count(array_unique($codes)) !== count($codes)) {
            throw new RuntimeException('MP_RESTOCK_READBACK');
        }
        foreach ($r['receiveCount'] ?? [] as $row) {
            $name = $row['caseName'] ?? null;
            if (($row['totalCount'] ?? null) !== 1 || ! is_string($name) || ! preg_match('/^[A-Za-z0-9._-]{1,100}$/D', $name) || isset($cases[$name])) {
                throw new RuntimeException('MP_RESTOCK_CARTON_SEQUENCE');
            }
            $cases[$name] = true;
        }
        if (count($cases) !== count($boxes)) {
            throw new RuntimeException('MP_RESTOCK_READBACK');
        }
        // API provides case names; original PDF must independently confirm every printed
        // case name, ordinal, SKU and quantity. Never construct pack ID from the name.
        foreach (array_keys($cases) as $i => $name) {
            $boxes[$i]['case_name'] = $name;
        }

        return ['kind' => 'moreplus_carton', 'inbound_no' => $no, 'inbound_id' => $id, 'inbound_short' => $short, 'boxes' => $boxes,
            'sku_short_codes' => $codes, 'sku_totals' => $totals, 'warehouse_id' => $body['warehouseId'], 'reference' => $body['inboundBizUniqueNO']];
    }

    public function bind(int $id, string $snapshotHash, string $payloadHash, int $actor): array
    {
        $p = $this->preflight->preview($id);
        if (! $p['payload'] || ! hash_equals($p['snapshot_hash'], $snapshotHash) || ! hash_equals($p['payload_hash'], $payloadHash)) {
            throw new RuntimeException('MP_RESTOCK_PREVIEW_STALE');
        }
        if (count($p['existing']) !== 1) {
            throw new RuntimeException('MP_RESTOCK_EXISTING_REQUIRED');
        }
        $body = $p['payload'];
        $rows = $this->gateway->inboundByBusinessReference($body['inboundBizUniqueNO'])['records'];
        if (count($rows) !== 1) {
            throw new RuntimeException('MP_RESTOCK_EXISTING_REQUIRED');
        }
        $proof = self::readbackProof($body, $rows[0]);
        $old = DB::table('moreplus_restock_inbounds')->where('order_id', $id)->first();
        if ($old) {
            $this->bound($id);

            return $this->status($id);
        }
        $pdf = $this->gateway->cartonMarkByReference($proof['inbound_no'], $proof['inbound_id']);
        if (strlen($pdf) > 8 * 1024 * 1024) {
            throw new RuntimeException('MP_RESTOCK_PDF_SIZE');
        }
        $marks = $this->verifier->discoverCartons($pdf, $proof);
        $claim = DB::table('moreplus_restock_write_claims')->where('kind', 'inbound')->where('identity', $body['inboundBizUniqueNO'])->first();
        if ($claim) {
            if ((int) $claim->order_id !== $id || ! hash_equals($claim->snapshot_hash, $snapshotHash) || ! hash_equals($claim->payload_hash, $payloadHash)) {
                throw new RuntimeException('MP_RESTOCK_CLAIM_CONFLICT');
            }
            if ($claim->acknowledgement) {
                $ack = json_decode($claim->acknowledgement, true, 512, JSON_THROW_ON_ERROR);
                $created = MorePlusRestockContract::cartonProof($body, $ack, $rows[0]);
                foreach ($body['packages'] as $i => $p) {
                    if (($created['carton_marks'][$p['packageCode']] ?? null) !== $marks[$i]) {
                        throw new RuntimeException('MP_RESTOCK_CARTON_MARK_CONFLICT');
                    }
                }
            }
        }
        foreach ($proof['boxes'] as $i => &$box) {
            $box['pack_id'] = $marks[$i];
        }
        unset($box);
        DB::transaction(function () use ($id, $snapshotHash, $payloadHash, $body, $proof, $pdf, $actor) {
            $o = DB::table('independent_restock_orders')->where('id', $id)->lockForUpdate()->first();
            $v = DB::table('independent_restock_versions')->where('order_id', $id)->where('version', 2)->first();
            abort_unless($o && $o->status === 'final' && $v && hash_equals($snapshotHash, hash('sha256', $v->payload)), 409);
            abort_if(DB::table('moreplus_restock_inbounds')->where('order_id', $id)->orWhere('inbound_id', $proof['inbound_id'])->orWhere('reference', $o->reference)->exists(), 409);
            DB::table('moreplus_restock_inbounds')->insert(['order_id' => $id, 'warehouse_id' => $o->warehouse_id, 'reference' => $o->reference, 'inbound_id' => $proof['inbound_id'], 'inbound_no' => $proof['inbound_no'],
                'snapshot_hash' => $snapshotHash, 'payload_hash' => $payloadHash, 'request_payload' => json_encode($body, JSON_THROW_ON_ERROR), 'proof' => json_encode($proof, JSON_THROW_ON_ERROR),
                'label_sha256' => hash('sha256', $pdf), 'label_pdf_base64' => base64_encode($pdf), 'operator_id' => $actor, 'created_at' => now(), 'updated_at' => now()]);
        });

        return $this->status($id);
    }

    public function status(int $id): array
    {
        [, $v] = $this->preflight->context($id);
        $r = DB::table('moreplus_restock_inbounds')->where('order_id', $id)->first(['inbound_no', 'snapshot_hash', 'label_sha256']);
        if ($r && ! hash_equals($r->snapshot_hash, hash('sha256', $v->payload))) {
            throw new RuntimeException('MP_RESTOCK_PREVIEW_STALE');
        }

        return ['bound' => $r !== null, 'inbound_no' => $r?->inbound_no, 'label_ready' => $r !== null, 'create_enabled' => MorePlusRestockWriteClaim::allowed($id), 'carton_read_enabled' => (bool) config('shipout.production_carton_read_enabled', false)];
    }

    public function bound(int $id): array
    {
        [, $v,$snapshot] = $this->preflight->context($id);
        $r = DB::table('moreplus_restock_inbounds')->where('order_id', $id)->first();
        if (! $r || ! hash_equals($r->snapshot_hash, hash('sha256', $v->payload))) {
            throw new RuntimeException('MP_RESTOCK_NOT_BOUND');
        }
        $body = json_decode($r->request_payload, true, 512, JSON_THROW_ON_ERROR);
        if (! hash_equals($r->payload_hash, hash('sha256', json_encode($body, JSON_THROW_ON_ERROR)))) {
            throw new RuntimeException('MP_RESTOCK_BOUND_CORRUPT');
        }
        $proof = json_decode($r->proof, true, 512, JSON_THROW_ON_ERROR);
        $rows = $this->gateway->inboundByBusinessReference($r->reference)['records'];
        if (count($rows) !== 1) {
            throw new RuntimeException('MP_RESTOCK_EXISTING_REQUIRED');
        }
        $fresh = self::readbackProof($body, $rows[0]);
        $old = $proof;
        foreach ($old['boxes'] as &$box) {
            unset($box['pack_id']);
        }unset($box);
        if ($fresh !== $old) {
            throw new RuntimeException('MP_RESTOCK_BOUND_CHANGED');
        }
        $pdf = base64_decode($r->label_pdf_base64, true);
        if (! is_string($pdf) || ! hash_equals($r->label_sha256, hash('sha256', $pdf))) {
            throw new RuntimeException('MP_RESTOCK_BOUND_CORRUPT');
        }

        return [$r, $snapshot, $body, $proof, $pdf];
    }
}
