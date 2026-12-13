<?php

namespace App\Modules\Inventory\Application\IndependentRestock;

use App\Modules\Products\Application\ProductRestockParameters;
use Illuminate\Support\Facades\DB;

/** Resolve optional document facts once when a version is frozen, never during download. */
final class DocumentSnapshot
{
    public function __construct(private readonly ProductRestockParameters $packaging) {}

    public function enrich(array $payload,bool $actual=false,bool $includeRevision=false): array
    {
        $ids = array_column($payload['lines'], 'product_id');
        $warehouse = DB::table('warehouses')->where('id', $payload['warehouse_id'])->first();
        $payload['document_date'] = now()->toDateString();
        $payload['warehouse'] = self::warehouseFacts($warehouse);
        $products = DB::table('products')->whereIn('id', $ids)->get()->keyBy('id');
        $mappings = DB::table('product_warehouse_skus')->where('warehouse_id', $payload['warehouse_id'])
            ->whereIn('product_id', $ids)->where('is_active', true)->whereNotNull('verified_at')
            ->get(['product_id', 'sku'])->keyBy('product_id');
        $materials = DB::table('product_material_versions')->whereIn('product_id', $ids)
            ->where('factory_stock_approved', true)->whereNotNull('verified_at')
            ->get(['product_id', 'material_code', 'material_name'])->groupBy('product_id');
        $standards = $this->packaging->forProductIds($ids,$includeRevision);
        foreach ($payload['lines'] as &$line) {
            $id = $line['product_id'];
            $product = $products->get($id);
            $material = $materials->get($id);
            $unique = $material && $material->count() === 1 ? $material->first() : null;
            $line['code'] = filled($line['code'] ?? null) ? $line['code'] : ($standards[$id]['code'] ?? $unique?->material_code ?? null);
            // V2 actual PL uses exactly the inventory matrix display name, never a handwritten alias.
            $line['description'] = ($payload['v2_carton_first']??false)
                ? self::inventoryName($product)
                : (($unique?->material_name ?? ($product->material_full_name ?? null)) ?: ($product->name ?? null));
            $line['warehouse_sku'] = $mappings->get($id)?->sku ?: ($line['sku'] ?? null);
            $line['warehouse_sku_verified'] = filled($mappings->get($id)?->sku);
            $standard = $standards[$id] ?? [];
            $params = array_intersect_key($line['reference_parameters'] ?? [], array_flip(ProductRestockParameters::FIELDS));
            foreach (ProductRestockParameters::FIELDS as $key) {
                $params[$key] = $this->positive($params[$key] ?? null) ?? ($standard[$key] ?? null);
            }
            $params['units_per_carton'] = $line['units_per_carton'] ?? $params['units_per_carton'];
            // Carton facts belong to the case quantity that produced them, not a later edit.
            foreach (['carton_length_cm','carton_width_cm','carton_height_cm','carton_gross_weight_kg'] as $key) {
                $sameLinePack=(int)($line['reference_parameters']['units_per_carton']??0)===(int)$params['units_per_carton'];
                $sameStandardPack=(int)($standard['units_per_carton']??0)===(int)$params['units_per_carton'];
                $params[$key]=($sameLinePack?$this->positive($line['reference_parameters'][$key]??null):null)??($sameStandardPack?($standard[$key]??null):null);
            }
            $line['reference_parameters'] = $params;
            $line['parameter_sources']=$standard['sources']??[];
            if($includeRevision)$line['parameter_revision']=$standard['parameter_revision']??null;
            $dims = array_map(fn ($key) => $this->positive($params[$key] ?? null), ['unit_length_cm','unit_width_cm','unit_height_cm']);
            $line['unit_dimensions_cm'] = in_array(null, $dims, true) ? null : implode(' × ', $dims);
            $line['unit_gross_kg'] = $this->positive($params['unit_weight_kg'] ?? null);
        }
        unset($line);
        $byProduct = array_column($payload['lines'], null, 'product_id');
        foreach ($payload['cartons'] as &$box) {
            if (($payload['v2_carton_first']??false) || count($box['lines']) !== 1) continue;
            $entry = $box['lines'][0];
            $params = $byProduct[$entry['product_id']]['reference_parameters'] ?? [];
            if (empty($params['units_per_carton']) || (int)$params['units_per_carton'] !== (int)$entry['qty']) continue;
            foreach (['weight_kg'=>'carton_gross_weight_kg','length_cm'=>'carton_length_cm','width_cm'=>'carton_width_cm','height_cm'=>'carton_height_cm'] as $field=>$key) {
                $source=$byProduct[$entry['product_id']]['parameter_sources'][$key]??null;
                $unverified=in_array($source,['shared_edit','legacy_design_estimate','calculated_layout','calculated_estimate'],true);
                // Current collaboration values are planning references, not proof of actual shipment measurements.
                $box[$field] = $this->positive($box[$field] ?? null) ?? ($actual&&$unverified?null:($params[$key] ?? null));
            }
        }
        unset($box);

        return $payload;
    }

    public static function warehouseFacts(?object $warehouse): array
    {
        $street = $warehouse->address_line1 ?? null;
        $city = implode(', ', array_filter([$warehouse->city??null,$warehouse->state_region??null,$warehouse->postal_code??null],fn($v)=>filled($v)));
        $address=implode("\n",array_filter([$street,$warehouse->address_line2??null,$city,$warehouse->country_code??null],fn($v)=>filled($v)));
        return ['name'=>$warehouse->name??null,'code'=>$warehouse->code??null,'country_code'=>$warehouse->country_code??null,
            'address'=>$address?:null,'address_complete'=>filled($street)];
    }

    /** Active orders created before the address was configured may fill only the missing address for export. */
    public static function completeMissingAddress(array $payload, ?object $order): array
    {
        if (!$order || $order->status!=='arranged') return $payload;
        $old=$payload['warehouse']??[];
        $address=trim((string)($old['address']??''));
        if (($old['address_complete']??null)!==false && $address!=='' && $address!==trim((string)($old['country_code']??''))) return $payload;
        $facts=self::warehouseFacts(DB::table('warehouses')->find($order->warehouse_id));
        if ($facts['address_complete']) $payload['warehouse']=$facts;
        return $payload;
    }

    public static function inventoryName(?object $product): ?string
    {
        return ($product->material_full_name ?? null) ?: ($product->name ?? null);
    }

    private function positive(mixed $value): ?float
    {
        return is_numeric($value) && (float) $value > 0 ? (float) $value : null;
    }
}
