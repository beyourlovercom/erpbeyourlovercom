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
    public function documentPreview(Request $request,int $id,CanadaInboundService $svc)
    {
        $v=$request->validate(['consignment_no'=>'required|regex:/^[A-Za-z0-9._-]{1,32}$/']);
        return $this->safely(fn()=>response()->json($svc->documentContext($id,$v['consignment_no'])[0]));
    }
    public function catalogDocumentPreview(int $id,CanadaInboundService $svc)
    {
        return $this->safely(fn()=>response()->json($svc->catalogDocumentContext($id)[0]));
    }
    public function independentDocument(Request $request,int $id,string $kind,CanadaInboundService $svc,CanadaLabelSelector $labels,CanadaRestockDocuments $documents,\App\Modules\Audit\Application\Contracts\AuditRecorder $audit)
    {
        $v=$request->validate(['consignment_no'=>($kind==='carton'?'required':'nullable').'|regex:/^[A-Za-z0-9._-]{1,32}$/','review_hash'=>'required|regex:/^[a-f0-9]{64}$/','acknowledged'=>'accepted']);
        return $this->safely(function()use($request,$id,$kind,$svc,$labels,$documents,$audit,$v){
            if($kind==='carton'){
                [$review,$c,$proof]=$svc->documentContext($id,$v['consignment_no']);
                if(!hash_equals($review['review_hash'],$v['review_hash']))throw new RuntimeException('CA_DOCUMENT_REVIEW_STALE');
                if(!$review['carton_ready'])throw new RuntimeException('CA_DOCUMENT_NOT_APPROVED');
                $bytes=$labels->independent($c,$proof);
                if($bytes===null)return response()->json(['status'=>'pending'],202)->header('Retry-After','30');
                $mime='application/pdf';$filename='official-'.$proof['consignment_no'].'-carton.pdf';
            }else{
                [$review,$proof,$barcodes]=$svc->catalogDocumentContext($id);
                if(!hash_equals($review['review_hash'],$v['review_hash']))throw new RuntimeException('CA_DOCUMENT_REVIEW_STALE');
                if(!$review['print_approved'])throw new RuntimeException('CA_SKU_LABEL_APPROVAL_REQUIRED');
                if(!$review[$kind.'_ready'])throw new RuntimeException('CA_LABEL_WAREHOUSE_BARCODE_UNCONFIRMED');
                $result=$kind==='sku'?$documents->independentSku($proof,$review):$documents->independentBlue($id,$barcodes,$request->user());
                if($result['status']!=='ready')return response()->json($result,202)->header('Retry-After',(string)$result['retry_after']);
                $bytes=$result['zip'];$mime='application/zip';$filename='restock-'.$id.'-verified-'.$kind.'.zip';
            }
            $audit->record(\App\Modules\Audit\Application\AuditActor::user($request->user(),\App\Modules\Audit\Application\AuditSource::Web),'logistics.ca_independent_document.downloaded','independent_restock_order',$id,after:['consignment_no'=>$review['consignment_no']??null,'kind'=>$kind,'review_hash'=>$review['review_hash'],'differences'=>$review['differences']??[],'missing_skus'=>array_keys((array)($review['missing']??[])),'sha256'=>hash('sha256',$bytes)]);
            return response($bytes,200,['Content-Type'=>$mime,'Content-Disposition'=>'attachment; filename="'.$filename.'"','Cache-Control'=>'private, no-store']);
        });
    }
    public function oneClickDocument(Request $request,int $id,string $kind,CanadaRestockDocuments $documents,\App\Modules\Audit\Application\Contracts\AuditRecorder $audit)
    {
        return $this->safely(function()use($request,$id,$kind,$documents,$audit){
            $r=$documents->oneClick($id,$kind,$request->user());
            if($r['status']==='pending')return response()->json($r,202)->header('Retry-After',(string)$r['retry_after']);
            if($r['status']==='unavailable')return response()->json($r,422);
            $bytes=$r['bytes'];$mime=$kind==='carton'?'application/pdf':'application/zip';
            $name='restock-'.$id.'-'.$kind.(!empty($r['partial'])?'-partial':'').($kind==='carton'?'.pdf':'.zip');
            $audit->record(\App\Modules\Audit\Application\AuditActor::user($request->user(),\App\Modules\Audit\Application\AuditSource::Web),'logistics.ca_one_click_document.downloaded','independent_restock_order',$id,after:['kind'=>$kind,'review'=>$r['review'],'sha256'=>hash('sha256',$bytes)]);
            // Keep headers bounded; complete discrepancies are retained in the audit and ZIP manifest.
            $warning=rawurlencode(implode('；',array_slice($r['warnings'],0,5)));
            return response($bytes,200,['Content-Type'=>$mime,'Content-Disposition'=>'attachment; filename="'.$name.'"','Cache-Control'=>'private, no-store','X-CA-Document-Warnings'=>$warning,'X-CA-Document-Partial'=>!empty($r['partial'])?'1':'0']);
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
