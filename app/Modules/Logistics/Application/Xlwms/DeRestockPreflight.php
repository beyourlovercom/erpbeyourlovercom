<?php

namespace App\Modules\Logistics\Application\Xlwms;

use App\Modules\Logistics\Infrastructure\Xlwms\WarehouseOpenApiConnection;
use App\Modules\Logistics\Infrastructure\Xlwms\XlwmsInventoryReadOnlyGateway;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class DeRestockPreflight
{
    public function __construct(private XlwmsInventoryReadOnlyGateway $gateway, private XlwmsInventoryPageParser $parser) {}

    public function context(int $id): array
    {
        abort_unless(config('xlwms.de_restock_workspace_enabled', false), 404);
        $o = DB::table('independent_restock_orders')->find($id);
        abort_unless($o && DB::table('warehouses')->where('id', $o->warehouse_id)->where('code', 'DE')->exists(), 404);
        abort_unless($o->status === 'final', 409, '必须先确认 V2 PL');
        $v = DB::table('independent_restock_versions')->where('order_id', $id)->where('version', 2)->sole();
        $s = json_decode($v->payload, true, 512, JSON_THROW_ON_ERROR);
        if (($s['warehouse_id'] ?? null) !== (int) $o->warehouse_id || ($s['reference'] ?? null) !== $o->reference || empty($s['cartons'])) {
            throw new RuntimeException('DE_RESTOCK_SNAPSHOT');
        }
        $c = WarehouseOpenApiConnection::query()->where('warehouse_id', $o->warehouse_id)->where('provider', 'xlwms')->where('oms_warehouse_code', 'Hannover')->sole();

        return [$o, $v, $s, $c];
    }

    public function preview(int $id): array
    {
        [$o,$v,$s,$c] = $this->context($id);
        $catalog = [];
        $total = null;
        for ($page = 1; $page <= 20; $page++) {
            $p = $this->parser->productPage($this->gateway->productPage($c, ['page' => $page, 'pageSize' => 100]), $page, 100);
            $total ??= $p['total'];
            if ($p['total'] !== $total || $total > 2000) {
                throw new RuntimeException('DE_RESTOCK_CATALOG_INCOMPLETE');
            }
            foreach ($p['rows'] as $r) {
                $sku = $r['sku'] ?? null;
                if (! is_string($sku) || $sku === '' || isset($catalog[$sku])) {
                    throw new RuntimeException('DE_RESTOCK_CATALOG_INCOMPLETE');
                }
                $catalog[$sku] = $r;
            }
            if (count($catalog) === $total) {
                break;
            }
            if (count($p['rows']) !== 100) {
                throw new RuntimeException('DE_RESTOCK_CATALOG_INCOMPLETE');
            }
        }
        if (count($catalog) !== $total) {
            throw new RuntimeException('DE_RESTOCK_CATALOG_INCOMPLETE');
        }
        $master = DB::table('products')->whereIn('id', array_column($s['lines'], 'product_id'))->get(['id', 'sku', 'name', 'shipping_weight_kg', 'length_cm', 'width_cm', 'height_cm', 'has_battery'])->keyBy('id');
        $rows = [];
        $approved = [];
        $seen = [];
        foreach ($s['lines'] as &$line) {
            $sku = $line['sku'] ?? null;
            $m = $master[$line['product_id'] ?? 0] ?? null;
            if (! is_string($sku) || ! preg_match('/^[A-Za-z0-9._-]{1,100}$/D', $sku) || ! $m || $m->sku !== $sku || isset($seen[strtoupper($sku)])) {
                throw new RuntimeException('DE_RESTOCK_MASTER_MISMATCH');
            }
            $seen[strtoupper($sku)] = true;
            $r = $catalog[$sku] ?? null;
            $state = $r ? (((string) ($r['approveStatus'] ?? '') === '2' && ($r['type'] ?? null) === 0) ? 'approved' : 'not_approved') : 'missing';
            if (count(array_filter(array_keys($catalog), fn ($x) => strcasecmp($x, $sku) === 0)) > ($r ? 1 : 0)) {
                $state = 'case_conflict';
            }
            if (in_array(strtolower($sku), array_map('strtolower', (array) config('xlwms.de_excluded_inventory_skus', [])), true)) {
                $state = 'excluded';
            }
            if (($line['warehouse_sku_verified'] ?? false) === true && ($line['warehouse_sku'] ?? null) !== $sku) {
                $state = 'alias_conflict';
            }
            $row = ['sku' => $sku, 'qty' => $line['actual_qty'], 'status' => $state];
            if ($state === 'missing') {
                $row['registration_defaults'] = DeRestockSkuPlan::defaults($m);
                $row['registration_missing'] = DeRestockSkuPlan::missing($row['registration_defaults']);
                $row['registration_defaults_hash'] = hash('sha256', json_encode($row['registration_defaults'], JSON_THROW_ON_ERROR));
                $row['registration_claim'] = DB::table('de_restock_write_claims')->where('kind', 'sku')->where('identity', $sku)->value('status');
            }
            if ($state === 'approved') {
                $approved[] = $sku;
                $line['warehouse_sku'] = $sku;
                $line['warehouse_sku_verified'] = true;
            }
            $rows[] = $row;
        }
        unset($line);
        $body = count($approved) === count($rows) ? DeRestockContract::payload($s, (int) $o->warehouse_id, $approved) : null;
        $list = $this->parser->productPage($this->gateway->inboundByReference($c, $o->reference), 1, 10);
        if ($list['total'] !== count($list['rows']) || $list['total'] > 1) {
            throw new RuntimeException('DE_RESTOCK_DUPLICATE_OR_AMBIGUOUS');
        }
        $existing = [];
        foreach ($list['rows'] as $r) {
            if (($r['referOrderNo'] ?? null) !== $o->reference || ($r['whCode'] ?? null) !== 'Hannover' || ! is_string($r['inboundOrderNo'] ?? null)) {
                throw new RuntimeException('DE_RESTOCK_REFERENCE_MISMATCH');
            }
            $existing[] = ['inbound_no' => $r['inboundOrderNo'], 'status' => $r['status'] ?? null];
        }

        return ['snapshot_hash' => hash('sha256', $v->payload), 'payload' => $body, 'payload_hash' => $body ? hash('sha256', json_encode($body, JSON_THROW_ON_ERROR)) : null,
            'sku_rows' => $rows, 'existing' => $existing, 'create_enabled' => DeRestockWriteClaim::allowed($id), 'inbound_claim' => DB::table('de_restock_write_claims')->where('kind', 'inbound')->where('identity', $o->reference)->value('status'), 'reference' => $o->reference, 'documents_enabled' => (bool) config('xlwms.de_restock_documents_read_enabled', false)];
    }
}
