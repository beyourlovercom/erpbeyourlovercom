<?php

namespace App\Modules\Inventory\Application\IndependentRestock;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class RestockService
{
    public function __construct(private readonly AuditRecorder $audit, private readonly DocumentSnapshot $documents, private readonly \App\Modules\Products\Application\ProductRestockParameters $parameters) {}

    public function newReference(): string
    {
        do {
            $reference = '007-BH-'.now('Asia/Shanghai')->format('Ymd').'-'.strtoupper(bin2hex(random_bytes(5)));
        } while (DB::table('independent_restock_orders')->where('reference', $reference)->exists());
        return $reference;
    }

    public function save(array $input, Authenticatable $actor, ?int $id = null, string $action = 'save'): int
    {
        return DB::transaction(function () use ($input, $actor, $id, $action): int {
            $order = $id ? DB::table('independent_restock_orders')->where('id', $id)->lockForUpdate()->first() : null;
            if ($id && ! $order) abort(404);
            if ($order && ((int) ($input['revision'] ?? -1) !== (int) $order->current_revision || in_array($order->status, ['final', 'cancelled'], true))) {
                abort(409, '订单已更新或已完成，请刷新后重试。');
            }
            if (! in_array($action, ['save', 'arrange', 'finalize'], true) || ($action === 'arrange' && (! $order || $order->status !== 'draft')) || ($action === 'finalize' && (! $order || $order->status !== 'arranged'))) {
                abort(409, '当前状态不允许此操作。');
            }
            // The ERP reference is not the carrier tracking number. Empty input never forces manual numbering.
            if (!isset($input['reference']) || (is_string($input['reference']) && trim($input['reference']) === '')) {
                $input['reference'] = $order->reference ?? $this->newReference();
            }
            $data = Validator::make($input, [
                'reference' => ['required', 'string', 'max:96', 'unique:independent_restock_orders,reference'.($id ? ','.$id : '')],
                'warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
                'transport_mode' => ['nullable', 'in:sea,air,other'],
                'lines' => ['required', 'array', 'min:1', 'max:500'],
                'lines.*.product_id' => ['required', 'integer', 'distinct', 'exists:products,id'],
                'lines.*.requested_qty' => ['required', 'integer', 'min:0', 'max:1000000'],
                'lines.*.units_per_carton' => ['nullable', 'integer', 'min:1', 'max:1000000'],
                'lines.*.rounding' => ['required', 'in:up,down,exact'],
                'lines.*.actual_qty' => [$order && $order->status === 'arranged' ? 'required' : 'nullable', 'integer', 'min:0', 'max:1000000'],
                'lines.*.reference_parameters' => ['nullable','array:units_per_carton,unit_length_cm,unit_width_cm,unit_height_cm,unit_weight_kg,carton_length_cm,carton_width_cm,carton_height_cm,carton_gross_weight_kg'],
                'lines.*.reference_parameters.*' => ['nullable','numeric','gt:0','max:1000000'],
                'lines.*.suggested_qty' => ['nullable','integer','min:0','max:1000000'],
                'lines.*.code' => ['nullable', 'string', 'max:191'],
                'cartons' => ['present', 'array', 'max:10000'],
                'cartons.*.carton_no' => ['required', 'integer', 'min:1', 'distinct'],
                'cartons.*.lines' => ['required', 'array', 'min:1'],
                'cartons.*.lines.*.product_id' => ['required', 'integer'],
                'cartons.*.lines.*.qty' => ['required', 'integer', 'min:1', 'max:1000000'],
                'cartons.*.weight_kg' => ['nullable', 'numeric', 'gt:0'],
                'cartons.*.length_cm' => ['nullable', 'numeric', 'gt:0'],
                'cartons.*.width_cm' => ['nullable', 'numeric', 'gt:0'],
                'cartons.*.height_cm' => ['nullable', 'numeric', 'gt:0'],
            ])->validate();
            if ($order && $order->status === 'arranged' && ((int)$order->warehouse_id !== (int)$data['warehouse_id'] || $order->reference !== $data['reference'])) {
                throw ValidationException::withMessages(['warehouse_id'=>'V1 已冻结，不能修改备货单号或目标仓库。']);
            }
            $products = DB::table('products')->whereIn('id', array_column($data['lines'], 'product_id'))->pluck('sku', 'id');
            $known=$this->parameters->forProductIds(array_column($data['lines'],'product_id'));
            $lines = [];
            foreach ($data['lines'] as $line) {
                $productId = (int) $line['product_id'];
                $pack = isset($line['units_per_carton']) ? (int) $line['units_per_carton'] : ($known[$productId]['units_per_carton']??null);
                $lines[] = ['product_id' => $productId, 'sku' => $products[$productId], 'requested_qty' => (int) $line['requested_qty'], 'units_per_carton' => $pack, 'rounding' => $line['rounding'], 'actual_qty' => $order && $order->status === 'arranged' ? (int) $line['actual_qty'] : Packing::actual((int) $line['requested_qty'], $pack, $line['rounding']), 'code' => $line['code'] ?? null, 'reference_parameters'=>$line['reference_parameters']??[], 'suggested_qty'=>$line['suggested_qty']??null];
            }
            $cartons = $data['cartons'];
            if ($action === 'arrange' && $cartons === []) {
                $count = array_sum(array_map(fn ($line) => $line['units_per_carton'] ? (int) ceil($line['actual_qty'] / $line['units_per_carton']) : 0, $lines));
                if ($count > 10000) throw ValidationException::withMessages(['cartons' => '自动装箱超过10000箱，请拆分备货单。']);
                $cartons = Packing::generate($lines);
            }
            foreach ($cartons as $index => &$carton) {
                if ((int) $carton['carton_no'] !== $index + 1) throw ValidationException::withMessages(['cartons' => '箱号必须从 1 开始连续排列。']);
                $carton['carton_no'] = (int) $carton['carton_no'];
                foreach ($carton['lines'] as &$item) { $item['product_id'] = (int) $item['product_id']; $item['qty'] = (int) $item['qty']; }
                unset($item);
            }
            unset($carton);
            try { $mismatches = Packing::mismatches($lines, $cartons); } catch (\InvalidArgumentException $e) { throw ValidationException::withMessages(['cartons' => $e->getMessage()]); }
            if ($action === 'finalize' && $mismatches) throw ValidationException::withMessages(['cartons' => '箱内数量与商品实际数量不一致，请核对。']);
            $payload = ['lines' => $lines, 'cartons' => $cartons, 'reference' => $data['reference'], 'warehouse_id' => (int) $data['warehouse_id'], 'transport_mode' => $data['transport_mode'] ?? null];
            $payload = $this->documents->enrich($payload);
            if ($action === 'finalize') {
                foreach ($payload['lines'] as $line) {
                    $candidate=$line['reference_parameters'];
                    // Only use unanimously recorded full, single-SKU carton values as standard references.
                    $full=array_filter($payload['cartons'],fn($b)=>count($b['lines'])===1 && (int)$b['lines'][0]['product_id']===$line['product_id'] && $line['units_per_carton']!==null && (int)$b['lines'][0]['qty']===$line['units_per_carton']);
                    foreach(['weight_kg'=>'carton_gross_weight_kg','length_cm'=>'carton_length_cm','width_cm'=>'carton_width_cm','height_cm'=>'carton_height_cm'] as $field=>$key){
                        if(!empty($candidate[$key]))continue;
                        $values=array_unique(array_map('strval',array_filter(array_column($full,$field),fn($v)=>is_numeric($v)&&(float)$v>0)));
                        if(count($values)===1)$candidate[$key]=(float)reset($values);
                    }
                    $this->parameters->remember($line['product_id'],$candidate,$data['reference'].'-V2',$actor);
                }
            }
            $status = $action === 'arrange' ? 'arranged' : ($action === 'finalize' ? 'final' : ($order->status ?? 'draft'));
            $values = ['reference' => $data['reference'], 'warehouse_id' => $data['warehouse_id'], 'transport_mode' => $data['transport_mode'] ?? null, 'status' => $status, 'draft_payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'updated_by' => $actor->getAuthIdentifier(), 'updated_at' => now()];
            if ($order) {
                $values['current_revision'] = $order->current_revision + 1;
                $updated = DB::table('independent_restock_orders')->where('id', $id)->where('current_revision', $order->current_revision)->update($values);
                if ($updated !== 1) abort(409, '订单已更新，请刷新后重试。');
            } else {
                $values += ['current_revision' => 0, 'created_by' => $actor->getAuthIdentifier(), 'created_at' => now()];
                $id = DB::table('independent_restock_orders')->insertGetId($values);
            }
            if ($action !== 'save') DB::table('independent_restock_versions')->insert(['order_id' => $id, 'version' => $action === 'arrange' ? 1 : 2, 'payload' => $values['draft_payload'], 'actor_id' => $actor->getAuthIdentifier(), 'created_at' => now()]);
            $this->audit->record(AuditActor::user($actor, AuditSource::Web), 'inventory.independent_restock.'.$action, 'independent_restock_order', $id, $order ? (array) $order : null, $values);
            return $id;
        });
    }
}
