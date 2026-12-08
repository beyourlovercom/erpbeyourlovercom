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
        foreach ($versions as $version) $version->payload = json_decode($version->payload, true, 512, JSON_THROW_ON_ERROR);
        $detail = ['order' => $order, 'versions' => $versions];
        if ($request->expectsJson()) return response()->json($detail);
        return Inertia::render('Inventory/IndependentRestock', ['orders' => null, 'detail' => $detail, 'warehouses' => $this->warehouses(), 'canOperate' => Gate::allows('logistics.operate')]);
    }

    public function download(int $id, int $version, RestockWorkbook $workbook)
    {
        abort_unless(in_array($version, [1, 2], true), 404);
        $snapshot = DB::table('independent_restock_versions')->where('order_id', $id)->where('version', $version)->first();
        abort_unless($snapshot, 404);
        $payload = json_decode($snapshot->payload, true, 512, JSON_THROW_ON_ERROR);
        $payload['document_date'] ??= substr((string) $snapshot->created_at, 0, 10);
        return response()->streamDownload(fn () => $workbook->output($payload, $version), 'restock-'.$id.'-V'.$version.'-PI-PL.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store',
        ]);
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

    public function products(Request $request)
    {
        $query = trim((string) $request->query('q', ''));
        if (mb_strlen($query) < 1) return response()->json([]);
        $products = DB::table('products')->where(function ($q) use ($query) {
            $q->where('sku', 'like', '%'.$query.'%')->orWhere('name', 'like', '%'.$query.'%');
        })->orderBy('sku')->limit(30)->get(['id', 'sku', 'name']);
        $profiles = DB::table('product_packaging_profiles')->where('is_active', true)
            ->whereIn('product_id', $products->pluck('id'))->orderByDesc('id')
            ->get(['product_id', 'units_per_carton'])->unique('product_id')->keyBy('product_id');
        foreach ($products as $product) {
            $pack = $profiles->get($product->id)?->units_per_carton;
            $product->units_per_carton = $pack !== null && (int) $pack > 0 ? (int) $pack : null;
        }
        return response()->json($products);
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
        $action = $request->validate(['action' => 'required|in:save,arrange,finalize'])['action'];
        return response()->json(['id' => $service->save($request->all(), $request->user(), $id, $action)]);
    }
}
