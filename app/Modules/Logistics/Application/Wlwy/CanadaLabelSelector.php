<?php
namespace App\Modules\Logistics\Application\Wlwy;

use App\Modules\Logistics\Infrastructure\Wlwy\CanadaReadGateway;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use RuntimeException;

/** Single automatic source selection; no manual switch or unverified warehouse identifiers. */
final class CanadaLabelSelector
{
    public function __construct(private readonly CanadaInboundService $inbounds,private readonly CanadaReadGateway $gateway,private readonly CanadaCartonPdf $renderer,private readonly CanadaLabelDownload $downloader,private readonly CanadaPdfVerifier $verifier){}
    public function resolve(int $id):array
    {
        return Cache::lock('ca-carton-label:'.$id,180)->block(2,function()use($id){
            // Frozen cached bytes remain available without a second provider call.
            [$r,$c,$proof]=$this->inbounds->labelContext($id);
            if($r->label_sha256){
                $bytes=base64_decode((string)$r->label_pdf_base64,true);
                if(!$bytes||!hash_equals($r->label_sha256,hash('sha256',$bytes)))throw new RuntimeException('CA_LABEL_CACHE_CORRUPT');
                return ['status'=>'ready','source'=>$r->label_source,'pdf'=>$bytes];
            }
            $this->inbounds->refresh($id);
            [$r,$c,$proof]=$this->inbounds->labelContext($id);
            if(!in_array($proof['status'],['A','IH','C'],true))return ['status'=>'pending','retry_after'=>30];
            $started=$r->label_requested_at?strtotime($r->label_requested_at):time();
            if(!$r->label_requested_at)DB::table('ca_restock_inbounds')->where('id',$r->id)->update(['label_requested_at'=>now(),'updated_at'=>now()]);
            $reason='official_unavailable';$pdf=null;
            try{
                $url=$r->label_url_encrypted?Crypt::decryptString($r->label_url_encrypted):null;
                if(!$url){
                    // GRL A0010007: exact live-verified method and underscore enum.
                    $d=$this->gateway->read($c,'fu.wms.inbound.getLabel',['consignment_no'=>$proof['consignment_no'],'type'=>'LABEL_BOX_L1']);
                    $url=$d['label_url']??($d['inboundconsignmentlabel']['label_url']??null);
                    $remoteId=$d['consignment_no']??($d['inboundconsignmentlabel']['consignment_no']??null);
                    if($remoteId!==$proof['consignment_no'])throw new RuntimeException('CA_LABEL_IDENTITY_CONFLICT');
                }
                if(is_string($url)&&$url!==''){
                    $pdf=$this->downloader->fetch($url);
                    if($pdf===null && time()-$started<330){
                        DB::table('ca_restock_inbounds')->where('id',$r->id)->update(['label_url_encrypted'=>Crypt::encryptString($url),'updated_at'=>now()]);
                        return ['status'=>'pending','retry_after'=>30];
                    }
                    if($pdf!==null){
                        $this->verifier->verify($pdf,$proof);
                        return $this->save($r,'official',$pdf,null);
                    }
                    $reason='official_file_unavailable';
                }
            }catch(RuntimeException $e){
                $reason=preg_match('/^[A-Z_]{1,78}$/D',$e->getMessage())?$e->getMessage():'official_download_failed';
                if($reason==='CA_LABEL_VERIFIER_UNAVAILABLE'||$reason==='CA_LABEL_IDENTITY_CONFLICT')throw $e;
                if($reason==='CA_TRANSPORT_UNCERTAIN'&&time()-$started<330)return ['status'=>'pending','retry_after'=>30];
            }
            if(!config('wlwy.ca_inbound_fallback_approved'))throw new RuntimeException('CA_LABEL_FALLBACK_APPROVAL_REQUIRED');
            $pdf=$this->renderer->render($proof);
            $this->verifier->verify($pdf,$proof);
            return $this->save($r,'erp',$pdf,$reason);
        });
    }
    /** Official bytes only, no fallback, cache mutation or inbound binding. */
    public function independent($c,array $proof):?string
    {
        $d=$this->gateway->read($c,'fu.wms.inbound.getLabel',['consignment_no'=>$proof['consignment_no'],'type'=>'LABEL_BOX_L1']);
        $url=$d['label_url']??($d['inboundconsignmentlabel']['label_url']??null);
        $remoteId=$d['consignment_no']??($d['inboundconsignmentlabel']['consignment_no']??null);
        if($remoteId!==$proof['consignment_no'])throw new RuntimeException('CA_LABEL_IDENTITY_CONFLICT');
        if(!is_string($url)||$url==='')return null;
        $pdf=$this->downloader->fetch($url);
        if($pdf!==null)$this->verifier->verify($pdf,$proof);
        return $pdf;
    }
    private function save(object $r,string $source,string $pdf,?string $reason):array
    {
        if(strlen($pdf)>8*1024*1024)throw new RuntimeException('CA_LABEL_TOO_LARGE');
        DB::table('ca_restock_inbounds')->where('id',$r->id)->whereNull('label_sha256')->update(['label_source'=>$source,'label_sha256'=>hash('sha256',$pdf),'label_reason'=>$reason,'label_pdf_base64'=>base64_encode($pdf),'label_url_encrypted'=>null,'updated_at'=>now()]);
        return ['status'=>'ready','source'=>$source,'pdf'=>$pdf];
    }
}
