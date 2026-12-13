<?php

namespace App\Modules\Products\Application;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductParameterSubmission;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Engineering reference snapshots; never a factory measurement or a master-data write. */
final class ProductDesignData
{
    public const DRAFT = 'design_draft';
    public const PUBLISHED = 'design_ref';

    public const MM_FIELDS = [
        'product_length_mm'=>'design_product_length_cm', 'product_width_mm'=>'design_product_width_cm', 'product_height_mm'=>'design_product_height_cm',
        'package_length_mm'=>'package_length_cm', 'package_width_mm'=>'package_width_cm', 'package_height_mm'=>'package_height_cm',
        'carton_length_mm'=>'carton_length_cm', 'carton_width_mm'=>'carton_width_cm', 'carton_height_mm'=>'carton_height_cm',
    ];
    public const DESIGN_NUMERIC_FIELDS = ['net_weight_kg', 'color_box_gross_kg', 'flat_card_length_mm', 'flat_card_width_mm', 'estimated_contents_kg', 'carton_auxiliary_kg'];
    public const INTEGERS = ['layout_length', 'layout_width', 'layout_height', 'flat_card_top', 'flat_card_bottom'];
    public const DESIGN_TEXT_FIELDS = ['flat_card_material', 'proposed_barcode_69', 'design_note'];

    public function __construct(private readonly AuditRecorder $audit) {}

    /** Read at most two snapshots per product regardless of revision history. */
    public function forProductIds(array $ids,bool $publishedOnly=false): array
    {
        if (!$ids) return [];
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $latest = ProductParameterSubmission::query()->whereIn('product_id', $ids)
            ->whereIn('status', $publishedOnly?[self::PUBLISHED]:[self::DRAFT, self::PUBLISHED])
            ->selectRaw('MAX(id) as id')->groupBy('product_id', 'status');
        $snapshots = ProductParameterSubmission::query()->whereIn('id', $latest)->orderByDesc('id')->get();
        $names = $publishedOnly?collect():DB::table('users')->whereIn('id',$snapshots->pluck('created_by')->unique())->pluck('name','id');
        $rows = $snapshots->groupBy('product_id');
        $out = [];
        foreach ($ids as $id) {
            $records = $rows->get($id, collect());
            $out[$id] = [
                'current'=>$this->serialize($records->first(), $names->get($records->first()?->created_by)),
                'published'=>$this->serialize($records->firstWhere('status', self::PUBLISHED), $names->get($records->firstWhere('status', self::PUBLISHED)?->created_by)),
            ];
        }
        return $out;
    }

    private function serialize(?ProductParameterSubmission $record, ?string $actorName = null): ?array
    {
        if (!$record) return null;
        $m = $record->measurements ?? [];
        $input = $m;
        foreach (self::MM_FIELDS as $ui => $stored) {
            if (isset($m[$stored])) $input[$ui] = round((float)$m[$stored]*10, 4);
            unset($input[$stored]);
        }
        $derived = self::derived($m);
        return ['revision'=>(int)$record->id, 'status'=>$record->status, 'input'=>$input,
            'derived'=>$derived, 'created_by'=>(int)$record->created_by, 'created_by_name'=>$actorName,
            'updated_at'=>$record->created_at?->toIso8601String()];
    }

    public static function derived(array $m): array
    {
        $num = fn(string $k): ?float => isset($m[$k]) ? (float)$m[$k] : null;
        $int = fn(string $k): ?int => isset($m[$k]) ? (int)$m[$k] : null;
        $result = [
            'units_per_carton'=>ProductDesignCalculations::unitsPerCarton($int('layout_length'), $int('layout_width'), $int('layout_height')),
            'carton_gross_weight_kg'=>ProductDesignCalculations::estimatedGrossKg($num('estimated_contents_kg'), $num('carton_auxiliary_kg')),
            'cbm'=>ProductDesignCalculations::cubicMetres($num('carton_length_cm'), $num('carton_width_cm'), $num('carton_height_cm')),
            'fit_warning'=>false,
        ];
        foreach (['length','width','height'] as $axis) {
            if (isset($m['package_'.$axis.'_cm'], $m['layout_'.$axis], $m['carton_'.$axis.'_cm'])
                && $m['package_'.$axis.'_cm']*$m['layout_'.$axis] > $m['carton_'.$axis.'_cm']+0.000001) {
                $result['fit_warning'] = true;
            }
        }
        return $result;
    }

    public function normalize(array $input, bool $publish): array
    {
        $allowed = array_merge(array_keys(self::MM_FIELDS), self::DESIGN_NUMERIC_FIELDS, self::INTEGERS, self::DESIGN_TEXT_FIELDS, ['not_applicable']);
        $rules = ['input'=>['array:'.implode(',', $allowed)]];
        foreach (array_keys(self::MM_FIELDS) as $key) $rules['input.'.$key] = ['nullable','numeric','min:0.001','max:100000'];
        foreach (self::DESIGN_NUMERIC_FIELDS as $key) $rules['input.'.$key] = ['nullable','numeric',in_array($key,['estimated_contents_kg','carton_auxiliary_kg'],true)?'min:0':'gt:0','max:100000'];
        foreach (self::INTEGERS as $key) $rules['input.'.$key] = ['nullable','integer',str_starts_with($key,'layout_')?'min:1':'min:0','max:1000'];
        $rules['input.flat_card_material'] = ['nullable','string','max:255'];
        $rules['input.design_note'] = ['nullable','string','max:2000'];
        $rules['input.proposed_barcode_69'] = ['nullable','string','regex:/^[0-9]{8,14}$/'];
        $rules['input.not_applicable'] = ['nullable','array','max:3'];
        $rules['input.not_applicable.*'] = ['string','distinct','in:flat_card,color_box,product_dimensions'];
        $valid = Validator::make(['input'=>$input], $rules)->validate()['input'] ?? [];
        $out = [];
        foreach (self::MM_FIELDS as $key=>$target) if (isset($valid[$key]) && $valid[$key]!=='') $out[$target] = round(ProductDesignCalculations::millimetresToCentimetres((float)$valid[$key]), 5);
        foreach (self::DESIGN_NUMERIC_FIELDS as $key) if (isset($valid[$key]) && $valid[$key]!=='') $out[$key] = (float)$valid[$key];
        foreach (self::INTEGERS as $key) if (isset($valid[$key]) && $valid[$key]!=='') $out[$key] = (int)$valid[$key];
        foreach (self::DESIGN_TEXT_FIELDS as $key) if (isset($valid[$key]) && trim($valid[$key])!=='') $out[$key] = trim($valid[$key]);
        $na = $valid['not_applicable'] ?? [];
        if ($na) { sort($na); $out['not_applicable'] = $na; }
        foreach (['flat_card'=>['flat_card_length_mm','flat_card_width_mm','flat_card_material','flat_card_top','flat_card_bottom'], 'color_box'=>['color_box_gross_kg'], 'product_dimensions'=>['design_product_length_cm','design_product_width_cm','design_product_height_cm']] as $group=>$fields) {
            if (in_array($group,$na,true) && array_intersect($fields,array_keys($out))) throw ValidationException::withMessages(['input.not_applicable'=>'不适用项目与已填写参数冲突，请先清除对应数值。']);
        }
        $derived = self::derived($out);
        if (($derived['units_per_carton'] ?? 0)>1000000) throw ValidationException::withMessages(['input.layout_length'=>'装箱数量超过允许范围。']);
        if ($publish) {
            $errors = [];
            foreach (['package','carton'] as $group) foreach (['length','width','height'] as $axis) {
                if (!isset($out[$group.'_'.$axis.'_cm'])) $errors['input.'.$group.'_'.$axis.'_mm']='提交设计参考前请填写完整尺寸。';
            }
            foreach (['length','width','height'] as $axis) if (!isset($out['layout_'.$axis])) $errors['input.layout_'.$axis]='提交前请填写装箱排列。';
            foreach (['estimated_contents_kg','carton_auxiliary_kg'] as $key) if (!isset($out[$key])) $errors['input.'.$key]='提交前请填写预估重量。';
            if (($derived['carton_gross_weight_kg'] ?? 0)<=0) $errors['input.estimated_contents_kg']='预估整箱毛重须大于零。';
            if ($errors) throw ValidationException::withMessages($errors);
        }
        ksort($out);
        return $out;
    }

    /** Serialize competing edits by canonical product ID and keep published revisions immutable. */
    public function save(int $productId, ?int $expectedRevision, array $input, bool $publish, Authenticatable $actor): array
    {
        $measurements = $this->normalize($input, $publish);
        $status = $publish ? self::PUBLISHED : self::DRAFT;
        return DB::transaction(function () use ($productId, $expectedRevision, $measurements, $status, $actor) {
            Product::query()->businessCatalog()->whereKey($productId)->lockForUpdate()->firstOrFail();
            $latest = ProductParameterSubmission::query()->where('product_id', $productId)->whereIn('status',[self::DRAFT,self::PUBLISHED])->latest('id')->first();
            $prior = $latest?->measurements ?? [];
            ksort($prior);
            if ($latest && $latest->status===$status && $prior==$measurements) return $this->serialize($latest,DB::table('users')->where('id',$latest->created_by)->value('name'));
            if (($latest ? (int)$latest->id : null)!==$expectedRevision) throw ValidationException::withMessages(['revision'=>'该 SKU 参数已被其他员工修改，请重新加载后核对。']);
            $record = ProductParameterSubmission::query()->create([
                'product_id'=>$productId, 'task_id'=>null, 'created_by'=>$actor->getAuthIdentifier(),
                'status'=>$status, 'measurements'=>$measurements, 'accessories'=>[],
                'notes'=>'设计参数参考（非实测）', 'submitted_at'=>$status===self::PUBLISHED ? now() : null,
            ]);
            $this->audit->record(AuditActor::user($actor,AuditSource::Web), 'product.design_data.'.$status,
                ProductParameterSubmission::class, $record->id, $latest?->measurements,
                ['product_id'=>$productId,'status'=>$status,'measurements'=>$measurements]);
            return $this->serialize($record, DB::table('users')->where('id',$record->created_by)->value('name'));
        });
    }
}
