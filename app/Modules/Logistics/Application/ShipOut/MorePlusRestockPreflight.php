<?php

namespace App\Modules\Logistics\Application\ShipOut;

use App\Modules\Logistics\Infrastructure\ShipOut\ShipOutProductionReadOnlyGateway;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Final V2 only, exact master data and bounded catalog read. Never changes product mappings. */
final class MorePlusRestockPreflight
{
    public function __construct(private ShipOutProductionReadOnlyGateway $gateway) {}

    public function context(int $id): array
    {
        abort_unless(config('shipout.production_restock_workspace_enabled', false), 404);
        $order = DB::table('independent_restock_orders')->find($id);
        abort_unless($order, 404);
        abort_unless(DB::table('warehouses')->where('id', $order->warehouse_id)->where('code', 'US-LA')->exists(), 404);
        abort_unless($order->status === 'final', 409, '必须先确认 V2 PL');
        $v = DB::table('independent_restock_versions')->where('order_id', $id)->where('version', 2)->first();
        abort_unless($v, 409);
        $s = json_decode($v->payload, true, 512, JSON_THROW_ON_ERROR);
        if (($s['warehouse_id'] ?? null) !== (int) $order->warehouse_id || ($s['reference'] ?? null) !== $order->reference || empty($s['cartons'])) {
            throw new RuntimeException('MP_RESTOCK_SNAPSHOT');
        }

        return [$order, $v, $s];
    }

    public function preview(int $id): array
    {
        [$order,$v,$s] = $this->context($id);
        $warehouse = (string) config('shipout.production_warehouse_id');
        if ($warehouse !== '1265864414750314497' || ! config('shipout.production_client_org_id')) {
            throw new RuntimeException('MP_RESTOCK_WAREHOUSE');
        }
        $catalog = [];
        $total = null;
        for ($page = 1; $page <= 20; $page++) {
            $r = $this->gateway->products($page, 100, true);
            $total ??= $r['total'];
            if ($r['total'] !== $total || $total > 2000) {
                throw new RuntimeException('MP_RESTOCK_CATALOG_INCOMPLETE');
            }
            foreach ($r['records'] as $x) {
                if (isset($catalog[$x['omsSku']])) {
                    throw new RuntimeException('MP_RESTOCK_CATALOG_INCOMPLETE');
                }
                $catalog[$x['omsSku']] = $x;
            }
            if (count($catalog) === $total) {
                break;
            }
            if (count($r['records']) !== 100) {
                throw new RuntimeException('MP_RESTOCK_CATALOG_INCOMPLETE');
            }
        }
        if (count($catalog) !== $total) {
            throw new RuntimeException('MP_RESTOCK_CATALOG_INCOMPLETE');
        }
        $products = DB::table('products')->whereIn('id', array_column($s['lines'], 'product_id'))->get(['id', 'sku', 'name', 'shipping_weight_kg', 'length_cm', 'width_cm', 'height_cm', 'has_battery'])->keyBy('id');
        $rows = [];
        $ids = [];
        $seen = [];
        foreach ($s['lines'] as &$line) {
            $sku = $line['sku'] ?? null;
            $pid = $line['product_id'] ?? null;
            if (! is_string($sku) || ! preg_match('/^[A-Za-z0-9._-]{1,40}$/D', $sku) || ! $pid || ($products[$pid]->sku ?? null) !== $sku || isset($seen[strtoupper($sku)])) {
                throw new RuntimeException('MP_RESTOCK_MASTER_MISMATCH');
            }
            $seen[strtoupper($sku)] = true;
            $x = $catalog[$sku] ?? null;
            $state = $x === null ? 'missing' : ((string) $x['status'] !== '1' ? 'inactive' : 'catalog_active');
            if ($state === 'catalog_active' && in_array($warehouse, $x['warehouseIds'] ?? [], true)) {
                $state = 'warehouse_listed';
            }
            if ($x && $state !== 'inactive' && ($x['warehouse_approved'] ?? false) === true) {
                $state = 'warehouse_approved';
            }
            if (! $x && count(array_filter(array_keys($catalog), fn ($remote) => strcasecmp($remote, $sku) === 0))) {
                $state = 'case_conflict';
            }
            if (($line['warehouse_sku_verified'] ?? false) === true && ($line['warehouse_sku'] ?? null) !== $sku) {
                $state = 'alias_conflict';
            }
            $row = ['sku' => $sku, 'qty' => $line['actual_qty'], 'status' => $state, 'sku_id' => $x['skuId'] ?? null];
            if ($state === 'missing') {
                $row['registration_defaults'] = MorePlusSkuRegistrationPlan::defaults($products[$pid], $warehouse);
                $row['registration_missing'] = MorePlusSkuRegistrationPlan::missing($row['registration_defaults']);
                $row['registration_defaults_hash'] = hash('sha256', json_encode($row['registration_defaults'], JSON_THROW_ON_ERROR));
                $row['registration_claim'] = DB::table('moreplus_restock_write_claims')->where('kind', 'sku')->where('identity', $sku)->value('status');
            }
            $rows[] = $row;
            if (in_array($state, ['catalog_active', 'warehouse_listed', 'warehouse_approved'], true) && is_string($x['skuId']) && preg_match('/^[0-9]{1,30}$/D', $x['skuId'])) {
                $ids[$sku] = $x['skuId'];
                // Transient preflight only. Catalog existence is not warehouse approval.
                $line['warehouse_sku'] = $sku;
                $line['warehouse_sku_verified'] = true;
            }
        }
        unset($line);
        $body = count($ids) === count($rows) ? MorePlusRestockContract::payload($s, $warehouse, $ids) : null;
        $existing = $this->gateway->inboundByBusinessReference($order->reference)['records'];

        return ['snapshot_hash' => hash('sha256', $v->payload), 'sku_rows' => $rows, 'payload' => $body,
            'payload_hash' => $body ? hash('sha256', json_encode($body, JSON_THROW_ON_ERROR)) : null,
            'existing' => array_map(fn ($r) => ['inbound_no' => $r['inboundOrderNO'] ?? null, 'inbound_id' => $r['inboundingId'] ?? null, 'status' => $r['status'] ?? null], $existing),
            'create_enabled' => MorePlusRestockWriteClaim::allowed($id), 'inbound_claim' => DB::table('moreplus_restock_write_claims')->where('kind', 'inbound')->where('identity', $order->reference)->value('status'), 'reference' => $order->reference, 'carton_read_enabled' => (bool) config('shipout.production_carton_read_enabled', false)];
    }
}
