<?php
namespace App\Modules\Logistics\Application\Wlwy;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class CanadaInboundController
{
    private function safely(callable $fn):mixed
    {
        try{return $fn();}catch(RuntimeException $e){
            // Don't expose request URLs, provider credentials or arbitrary exception contents.
            $code=preg_match('/^CA_[A-Z_]+$/D',$e->getMessage())?$e->getMessage():'CA_INBOUND_OPERATION_FAILED';
            throw ValidationException::withMessages(['inbound'=>$code]);
        }
    }
    public function preview(Request $request,int $id,CanadaInboundService $svc)
    {
        $v=$request->validate(['transport'=>'nullable|in:S,A,E','existing_consignment_no'=>'nullable|regex:/^[A-Za-z0-9._-]{1,32}$/']);
        return $this->safely(fn()=>response()->json($svc->preview($id,$v['transport']??null,$v['existing_consignment_no']??null)));
    }
    public function submit(Request $request,int $id,CanadaInboundService $svc)
    {
        $v=$request->validate(['transport'=>'nullable|in:S,A,E','snapshot_hash'=>'required|regex:/^[a-f0-9]{64}$/','payload_hash'=>'required|regex:/^[a-f0-9]{64}$/','acknowledged'=>'accepted','sku_profiles'=>'nullable|array|max:1000','existing_consignment_no'=>'nullable|regex:/^[A-Za-z0-9._-]{1,32}$/']);
        return $this->safely(fn()=>response()->json($svc->submit($id,$v['snapshot_hash'],$v['payload_hash'],$v['transport']??null,(int)$request->user()->getAuthIdentifier(),$v['existing_consignment_no']??null,$v['sku_profiles']??[])));
    }
    public function skuPreview(int $id,CanadaInboundService $svc){return $this->safely(fn()=>response()->json($svc->skuPreview($id)));}
    public function skuRegister(Request $request,int $id,CanadaInboundService $svc){
        $v=$request->validate(['snapshot_hash'=>'required|regex:/^[a-f0-9]{64}$/','sku_profiles'=>'nullable|array|max:1000','acknowledged'=>'accepted']);
        return $this->safely(fn()=>response()->json($svc->skuRegister($id,$v['snapshot_hash'],$v['sku_profiles']??[],(int)$request->user()->getAuthIdentifier())));
    }
    public function status(int $id,CanadaInboundService $svc){return $this->safely(fn()=>response()->json($svc->status($id)));}
    public function refresh(int $id,CanadaInboundService $svc){return $this->safely(fn()=>response()->json($svc->refresh($id)));}
    public function label(int $id,CanadaLabelSelector $svc)
    {
        return $this->safely(function()use($id,$svc){
            $r=$svc->resolve($id);
            if($r['status']!=='ready')return response()->json($r,202)->header('Retry-After',(string)$r['retry_after']);
            return response($r['pdf'],200,['Content-Type'=>'application/pdf','Content-Disposition'=>'attachment; filename="restock-'.$id.'-carton-labels.pdf"','Cache-Control'=>'private, no-store']);
        });
    }
    public function testDownload(Request $request,int $id,string $kind,CanadaRestockPrintTest $svc){return $svc->download($request->user(),$id,$kind);}
    public function documents(int $id,CanadaRestockDocuments $svc){return $this->safely(fn()=>response()->json($svc->status($id)));}
    public function requestBlue(Request $request,int $id,CanadaRestockDocuments $svc){return $this->safely(fn()=>response()->json($svc->requestBlue($id,$request->user()),202));}
    public function downloadDocuments(Request $request,int $id,string $kind,CanadaRestockDocuments $svc){
        abort_unless(in_array($kind,['all','sku','blue'],true),404);
        return $this->safely(function()use($request,$id,$kind,$svc){
            $r=$svc->download($id,$kind,$request->user());
            if($r['status']!=='ready')return response()->json($r,202)->header('Retry-After',(string)$r['retry_after']);
            return response($r['zip'],200,['Content-Type'=>'application/zip','Content-Disposition'=>'attachment; filename="restock-'.$id.'-'.$kind.'.zip"','Cache-Control'=>'private, no-store']);
        });
    }
}
