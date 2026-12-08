<?php

namespace App\Modules\Inventory\Application\IndependentRestock;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

final class RestockController
{
    public function index(Request $request)
    {
        $orders = DB::table('independent_restock_orders as r')
            ->join('warehouses as w', 'w.id', '=', 'r.warehouse_id')
            ->select('r.id', 'r.reference', 'r.status', 'r.current_revision', 'r.updated_at', 'w.name as warehouse_name')
            ->orderByDesc('r.id')->paginate(50);
        if ($request->expectsJson()) return response()->json($orders);
        return Inertia::render('Inventory/IndependentRestock', ['orders' => $orders, 'detail' => null, 'warehouses' => $this->warehouses(), 'canOperate' => Gate::allows('logistics.operate')]);
    }

    public function show(Request $request, int $id)
    {
        $order = DB::table('independent_restock_orders')->where('id', $id)->first();
        abort_unless($order, 404);
        $order->draft_payload = json_decode($order->draft_payload, true, 512, JSON_THROW_ON_ERROR);
        $versions = DB::table('independent_restock_versions')->where('order_id', $id)->orderBy('version')->get();
        foreach ($versions as $version) { $version->payload = json_decode($version->payload, true, 512, JSON_THROW_ON_ERROR); $version->pl_rows = PackingListRows::from($version->payload); }
        $detail = ['order' => $order, 'versions' => $versions];
        if ($order->status==='arranged') {
            $v1=$versions->firstWhere('version',1);
            $ids=array_unique(array_merge(array_column($order->draft_payload['lines']??[],'product_id'),array_column($v1?->payload['lines']??[],'product_id')));
            $detail['inventory_names']=DB::table('products')->whereIn('id',$ids)->get(['id','material_full_name','name'])
                ->mapWithKeys(fn($p)=>[$p->id=>DocumentSnapshot::inventoryName($p)])->all();
        }
        if ($request->expectsJson()) return response()->json($detail);
        return Inertia::render('Inventory/IndependentRestock', ['orders' => null, 'detail' => $detail, 'warehouses' => $this->warehouses(), 'canOperate' => Gate::allows('logistics.operate')]);
    }

    public function download(int $id, int $version, RestockWorkbook $workbook)
    {
        abort_unless(in_array($version, [1, 2], true), 404);
        $snapshot = DB::table('independent_restock_versions')->where('order_id', $id)->where('version', $version)->first();
        abort_unless($snapshot, 404);
        $payload = json_decode($snapshot->payload, true, 512, JSON_THROW_ON_ERROR);
        $payload=DocumentSnapshot::completeMissingAddress($payload,DB::table('independent_restock_orders')->find($id));
        $payload['document_date'] ??= substr((string) $snapshot->created_at, 0, 10);
        $reference = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) ($payload['reference'] ?? ''));
        $reference = trim($reference, '.-') ?: 'restock-'.$id;
        return response()->streamDownload(fn () => $workbook->output($payload, $version), $reference.'-V'.$version.($version===1&&($payload['v1_revision']??1)>1?'-R'.$payload['v1_revision']:'').'-PI-PL.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function previewActual(Request $request,int $id,ActualCartons $cartons)
    {
        $input=$request->validate(['revision'=>'required|integer|min:0','result'=>'required|string|max:2000000']);
        $order=DB::table('independent_restock_orders')->find($id);
        abort_unless($order,404);
        abort_unless($order->status==='arranged' && (int)$order->current_revision===(int)$input['revision'],409,'备货单已更新，请刷新。');
        $v1=DB::table('independent_restock_versions')->where('order_id',$id)->where('version',1)->first();
        abort_unless($v1,409);
        return response()->json($cartons->parse($input['result'],json_decode($v1->payload,true,512,JSON_THROW_ON_ERROR)));
    }

    public function downloadActualDraft(int $id,RestockWorkbook $workbook)
    {
        $order=DB::table('independent_restock_orders')->find($id);
        abort_unless($order && $order->status==='arranged',404);
        $payload=json_decode($order->draft_payload,true,512,JSON_THROW_ON_ERROR);
        abort_unless(($payload['v2_carton_first']??false)&&count($payload['cartons']??[])>0,409,'请先保存实际装箱草稿。');
        $payload=DocumentSnapshot::completeMissingAddress($payload,$order);
        $payload['v2_draft_export']=true;
        $reference=trim(preg_replace('/[^A-Za-z0-9._-]+/','-',$order->reference),'.-')?:'restock-'.$id;
        return response()->streamDownload(fn()=>$workbook->output($payload,2),$reference.'-V2-DRAFT-PI-PL.xlsx',[
            'Content-Type'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','Cache-Control'=>'private, no-store']);
    }

    public function scm(int $id, Supply $supply)
    {
        return response()->json($supply->detail($id));
    }

    public function bindScm(Request $request, int $id, Supply $supply)
    {
        $v=$request->validate(['batch_id'=>'required|uuid']);
        $supply->bind($id,$v['batch_id'],$request->user());
        return response()->json($supply->detail($id));
    }

    public function cancel(Request $request, int $id, Supply $supply)
    {
        $v=$request->validate(['revision'=>'required|integer|min:0','acknowledged'=>'accepted']);
        $supply->cancel($id,(int)$v['revision'],$request->user());
        return response()->json(['id'=>$id]);
    }

    public function suggestions(Request $request, \App\Modules\Inventory\Application\WarehouseRestockProjection $projection, DocumentSnapshot $documents)
    {
        $data = $request->validate(['warehouse_id' => 'required|integer|exists:warehouses,id']);
        $warehouse = \App\Modules\Inventory\Infrastructure\Models\Warehouse::findOrFail($data['warehouse_id']);
        $rows = collect($projection->forWarehouse($warehouse)['rows'])->filter(fn ($row) => $row['final_restock_qty'] > 0)->values();
        $facts=collect($documents->enrich(['warehouse_id'=>$warehouse->id,'cartons'=>[],'lines'=>$rows->map(fn($r)=>['product_id'=>$r['product_id'],'sku'=>$r['sku']])->all()])['lines'])->keyBy('product_id');
        return response()->json($rows->map(function($row)use($facts){
            $fact=$facts->get($row['product_id'],[]);
            $row['reference_parameters']=$fact['reference_parameters']??[];
            $row['units_per_carton']=$row['reference_parameters']['units_per_carton']??$row['units_per_carton'];
            foreach(['warehouse_sku','description','code'] as $key)$row[$key]=$fact[$key]??null;
            return $row;
        }));
    }

    public function products(Request $request, DocumentSnapshot $documents)
    {
        $input=$request->validate(['warehouse_id'=>'nullable|integer|exists:warehouses,id','ids'=>'nullable|array|max:500','ids.*'=>'integer|distinct']);
        $query = trim((string) $request->query('q', ''));
        if (mb_strlen($query) < 1 && empty($input['ids'])) return response()->json([]);
        $products = DB::table('products')->when(!empty($input['ids']),fn($q)=>$q->whereIn('id',$input['ids']),fn($q)=>$q->where(function ($q) use ($query) {
            $q->where('sku', 'like', '%'.$query.'%')->orWhere('name', 'like', '%'.$query.'%')->orWhere('material_full_name','like','%'.$query.'%');
        }))->orderBy('sku')->limit(!empty($input['ids'])?500:30)->get(['id', 'sku', 'name','material_full_name']);
        $facts=collect($documents->enrich(['warehouse_id'=>$input['warehouse_id']??null,'cartons'=>[],'lines'=>$products->map(fn($p)=>['product_id'=>$p->id,'sku'=>$p->sku])->all()])['lines'])->keyBy('product_id');
        foreach ($products as $product) {
            $fact=$facts->get($product->id,[]);
            $product->inventory_description=DocumentSnapshot::inventoryName($product);
            $product->reference_parameters=$fact['reference_parameters']??[];
            $product->units_per_carton=$product->reference_parameters['units_per_carton']??null;
            foreach(['warehouse_sku','description','code'] as $key)$product->$key=$fact[$key]??null;
        }
        return response()->json($products);
    }

    public function sharedParameters(int $product, \App\Modules\Products\Application\ProductRestockParameters $parameters)
    {
        return response()->json($parameters->shared($product));
    }

    public function saveSharedParameters(Request $request,int $product, \App\Modules\Products\Application\ProductRestockParameters $parameters)
    {
        $fields=\App\Modules\Products\Application\ProductRestockParameters::FIELDS;
        $rules=['parameters'=>['required','array:'.implode(',',$fields)]];
        foreach($fields as $field)$rules['parameters.'.$field]=['sometimes','nullable',$field==='units_per_carton'?'integer':'numeric','gt:0','max:1000000'];
        $input=$request->validate($rules)['parameters'];
        $current=$parameters->shared($product)['parameters'];
        foreach($input as $key=>$value){
            if($value===null || $current[$key]===null || (float)$value===(float)$current[$key])continue;
            if(($current['sources'][$key]??null)!=='restock_reference' || $key==='units_per_carton')throw \Illuminate\Validation\ValidationException::withMessages(['parameters.'.$key=>'现行标准参数请在产品详情页提交变更审核。']);
        }
        $input['units_per_carton']??=$current['units_per_carton'];
        if(!$input['units_per_carton'] && array_filter($input,fn($v,$k)=>str_starts_with($k,'carton_')&&$v!==null,ARRAY_FILTER_USE_BOTH))throw \Illuminate\Validation\ValidationException::withMessages(['parameters.units_per_carton'=>'请填写整箱对应的每箱数量。']);
        $parameters->remember($product,$input,'产品参数弹窗',$request->user(),true);
        return response()->json($parameters->shared($product));
    }

    private function warehouses()
    {
        return DB::table('warehouses')->orderBy('name')->get(['id', 'name']);
    }

    public function store(Request $request, RestockService $service)
    {
        return response()->json(['id' => $service->save($request->all(), $request->user())], 201);
    }

    public function update(Request $request, int $id, RestockService $service)
    {
        $action = $request->validate(['action' => 'required|in:save,arrange,revise_v1,finalize'])['action'];
        return response()->json(['id' => $service->save($request->all(), $request->user(), $id, $action)]);
    }
}
