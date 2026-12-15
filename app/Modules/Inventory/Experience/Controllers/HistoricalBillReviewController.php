<?php

namespace App\Modules\Inventory\Experience\Controllers;

use App\Modules\Inventory\Application\InventoryService;
use App\Modules\Inventory\Infrastructure\WarehouseCost\HistoricalBillBatchReviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

final class HistoricalBillReviewController
{
    public function __construct(private readonly InventoryService $inventory,private readonly HistoricalBillBatchReviewService $review){}

    public function index(string $warehouse): JsonResponse
    {
        abort_if(config('billing_manager.enabled')&&!request()->user()->can('billing.review'),403);
        return response()->json($this->review->queue($this->inventory->warehouse($warehouse)));
    }

    public function preview(Request $request,string $warehouse): JsonResponse
    {
        abort_if(config('billing_manager.enabled')&&!request()->user()->can('billing.review'),403);
        $data=$request->validate($this->rules(false));
        try{return response()->json($this->review->preview($this->inventory->warehouse($warehouse),$data['selected']));}
        catch(RuntimeException $e){return $this->error($e);}
    }

    public function apply(Request $request,string $warehouse): JsonResponse
    {
        abort_if(config('billing_manager.enabled'),409,'历史正式账务调整须独立授权。');
        $data=$request->validate($this->rules(true));
        try{return response()->json($this->review->apply($this->inventory->warehouse($warehouse),$data['selected'],$request->user()));}
        catch(RuntimeException $e){return $this->error($e);}
    }

    public function shipmentPreview(Request $request,string $warehouse): JsonResponse
    {
        abort_if(config('billing_manager.enabled')&&!request()->user()->can('billing.review'),403);
        $data=$request->validate($this->shipmentRules(false));
        try{return response()->json($this->review->previewShipments($this->inventory->warehouse($warehouse),$data['selected']));}
        catch(RuntimeException $e){return $this->error($e);}
    }

    public function shipmentApply(Request $request,string $warehouse): JsonResponse
    {
        abort_if(config('billing_manager.enabled'),409,'历史正式账务调整须独立授权。');
        $data=$request->validate($this->shipmentRules(true));
        try{return response()->json($this->review->applyShipments($this->inventory->warehouse($warehouse),$data['selected'],$request->user()));}
        catch(RuntimeException $e){return $this->error($e);}
    }

    private function shipmentRules(bool $apply):array
    {
        $rules=['selected'=>'required|array|min:1|max:100','selected.*.shipment_id'=>'required|integer|distinct|min:1',
            'selected.*.evidence_key'=>'required|string|regex:/^[a-f0-9]{64}$/D'];
        if($apply)$rules+=['selected.*.plan_checksum'=>'required|string|regex:/^[a-f0-9]{64}$/D','confirm_complete_fee_scope'=>'required|accepted'];
        return $rules;
    }

    private function rules(bool $apply): array
    {
        $rules=['selected'=>'required|array|min:1|max:100','selected.*.order_id'=>'required|integer|distinct|min:1','selected.*.evidence_key'=>'required|string|regex:/^[a-f0-9]{64}$/D'];
        if($apply)$rules+=['selected.*.plan_checksum'=>'required|string|regex:/^[a-f0-9]{64}$/D','confirm_complete_fee_scope'=>'required|accepted'];
        return $rules;
    }
    private function error(RuntimeException $e): JsonResponse
    {
        $code=$e->getMessage();
        return response()->json(['message'=>'账单核销未执行，请重新核对费用范围、权限及预览。','code'=>preg_match('/^historical_bill_[a-z_]+$/D',$code)?$code:'historical_bill_review_failed'],409);
    }
}
