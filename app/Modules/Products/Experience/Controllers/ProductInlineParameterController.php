<?php

namespace App\Modules\Products\Experience\Controllers;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Products\Application\ProductService;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductParameterSubmission;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ProductInlineParameterController
{
    private const MASTER_FIELDS = [
        'weight_kg', 'shipping_weight_kg', 'length_cm', 'width_cm', 'height_cm',
    ];

    private const REVIEW_FIELDS = [
        'material', 'weight_composition', 'net_weight_kg', 'color_box_gross_kg',
        'courier_gross_kg', 'package_length_cm', 'package_width_cm',
        'package_height_cm', 'carton_length_cm', 'carton_width_cm',
        'carton_height_cm', 'units_per_carton', 'carton_gross_weight_kg',
    ];

    public function __construct(
        private readonly ProductService $products,
        private readonly AuditRecorder $audit,
    ) {}

    /**
     * Only creates a pending factory measurement submission.
     * Previously approved parameters remain immutable until a reviewer approves it.
     */
    public function submitMeasurements(Request $request, Product $product): RedirectResponse
    {
        $rules = ['measurements' => ['required', 'array:'.implode(',', self::REVIEW_FIELDS), 'min:1']];
        foreach (self::REVIEW_FIELDS as $field) {
            $rules['measurements.'.$field] = in_array($field, ['material', 'weight_composition'], true)
                ? ['sometimes', 'required', 'string', 'max:1000']
                : ($field === 'units_per_carton'
                    ? ['sometimes', 'required', 'integer', 'min:1', 'max:1000000']
                    : ['sometimes', 'required', 'numeric', 'gt:0', 'max:1000000']);
        }
        $data = $request->validate($rules);
        $measurements = $data['measurements'];

        DB::transaction(function () use ($request, $product, $measurements): void {
            Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            $row=app(\App\Modules\Products\Application\SharedProductParameters::class)->forProductIds([$product->id])[$product->id]??null;
            abort_unless($row,404);
            $submission = ProductParameterSubmission::query()->create([
                'product_id' => $product->id,
                'task_id' => null,
                'created_by' => $request->user()->id,
                'status' => 'submitted',
                'measurements' => $measurements+['_shared_revision'=>$row['revision']],
                'accessories' => [],
                'notes' => '产品编辑页提交变更，等待审核',
                'submitted_at' => now(),
            ]);
            $this->audit->record(
                AuditActor::user($request->user(), AuditSource::Web),
                'product.parameter_submission.submitted', ProductParameterSubmission::class, $submission->id,
                after: ['product_id' => $product->id, 'fields' => array_keys($measurements)],
                reason: 'product_editor_v3_review_submission'
            );
        });

        return back()->with('success', '新产品参数已提交审核，原值保持不变');
    }

    public function update(Request $request, Product $product): RedirectResponse
    {
        // Only allow the exact fields displayed in the Product360 inline editor.
        // Approved factory measurements are never edited in place.
        $rules = [
            'barcode_69' => ['present', 'nullable', 'string', 'regex:/^[0-9]{8,14}$/'],
            'has_battery' => ['sometimes', 'required', 'boolean'],
            'has_liquid' => ['sometimes', 'required', 'boolean'],
            'material_full_name' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'measurements' => ['sometimes', 'array:'.implode(',', self::REVIEW_FIELDS)],
            'shared_revision'=>['required','string','size:64'],
            ...\App\Modules\Products\Application\ProductCustomsProfile::rules(),
        ];
        foreach (self::MASTER_FIELDS as $field) {
            $rules[$field] = ['present', 'nullable', 'numeric', 'gt:0', 'max:1000000'];
        }
        foreach (self::REVIEW_FIELDS as $field) {
            $rules['measurements.'.$field] = in_array($field, ['material', 'weight_composition'], true)
                ? ['sometimes', $request->has('shared_revision')?'nullable':'required', 'string', 'max:1000']
                : ['sometimes', $request->has('shared_revision')?'nullable':'required', 'numeric', 'gt:0', 'max:1000000'];
        }
        $data = $request->validate($rules);
        $measurements = $data['measurements'] ?? [];
        $masterChanges = [];
        foreach (self::MASTER_FIELDS as $field) {
            $incoming = $data[$field] === null || $data[$field] === '' ? null : (float) $data[$field];
            $current = $product->getAttribute($field);
            if ($incoming !== ($current === null ? null : (float) $current)) {
                $masterChanges[$field] = $incoming;
            }
        }
        if (array_key_exists('has_battery', $data) && (bool) $data['has_battery'] !== (bool) $product->has_battery) {
            $masterChanges['has_battery'] = (bool) $data['has_battery'];
        }
        if (array_key_exists('has_liquid', $data) && (bool) $data['has_liquid'] !== (bool) $product->has_liquid) {
            $masterChanges['has_liquid'] = (bool) $data['has_liquid'];
        }
        if (array_key_exists('material_full_name', $data) && $data['material_full_name'] !== $product->material_full_name) {
            $masterChanges['material_full_name'] = $data['material_full_name'];
        }
        foreach (\App\Modules\Products\Application\ProductCustomsProfile::fields() as $field) {
            if (array_key_exists($field, $data) && (string) $data[$field] !== (string) $product->getAttribute($field)) {
                $masterChanges[$field] = $data[$field];
            }
        }
        $barcode = $data['barcode_69'] ?: null;
        $barcodeChanged = $barcode !== $product->barcode_69;
            return DB::transaction(function () use ($request,$product,$data,$masterChanges,$barcode,$barcodeChanged,$measurements): RedirectResponse {
                $product=Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
                $shared=app(\App\Modules\Products\Application\SharedProductParameters::class);
                $row=$shared->forProductIds([$product->id])[$product->id]??null;
                abort_unless($row,404);
                if (!hash_equals($row['revision'],$data['shared_revision'])) throw \Illuminate\Validation\ValidationException::withMessages(['shared_revision'=>'参数已被其他员工修改，请重新加载。']);
                $patch=$measurements;
                $other=$masterChanges;
                foreach (\App\Modules\Products\Application\SharedProductParameters::NATIVE_FIELDS as $key=>$column) {
                    if ($column==='barcode_69') {
                        if ($barcodeChanged) $patch[$key]=$barcode;
                    } elseif (array_key_exists($column,$masterChanges)) {
                        $patch[$key]=$masterChanges[$column]; unset($other[$column]);
                    }
                }
                if ($patch) $shared->saveOperatorPatch($product->id,$data['shared_revision'],$patch,$request->user());
                if ($other) {
                    $product->refresh();
                    $before=$product->only(array_keys($other));
                    $this->products->updateProduct($product,$other);
                    $this->audit->record(AuditActor::user($request->user(),AuditSource::Web),'product.inline_parameters.updated',Product::class,$product->id,
                        before:$before,after:$product->fresh()->only(array_keys($other)),reason:'product360_inline_shared_edit');
                }
                return back()->with('success','共享产品参数已保存');
            });
    }
}
