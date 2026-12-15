<?php
namespace App\Modules\Logistics\Application\Wlwy;

use App\Modules\Logistics\Infrastructure\Wlwy\CanadaReadGateway;
use App\Modules\Logistics\Infrastructure\Xlwms\WarehouseOpenApiConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class CanadaInboundService
{
    public function __construct(private readonly CanadaReadGateway $gateway,private readonly CanadaSkuRegistration $registration){}
    private function context(int $id):array
    {
        $order=DB::table('independent_restock_orders')->where('id',$id)->first();
        abort_unless($order,404);
        abort_unless($order->status==='final',409,'必须先确认 V2 PL');
        $version=DB::table('independent_restock_versions')->where('order_id',$id)->where('version',2)->first();
        abort_unless($version,409);
        $connection=WarehouseOpenApiConnection::query()->where('warehouse_id',$order->warehouse_id)->where('provider','wlwy')->where('oms_warehouse_code','CA02')->sole();
        $customer=trim((string)config('wlwy.ca_customer_code'));
        if(!preg_match('/^[A-Za-z0-9]{1,10}$/D',$customer))throw new RuntimeException('CA_CUSTOMER_UNVERIFIED');
        return [$order,$version,$connection,$customer];
    }
    public function preview(int $id,?string $transport=null,?string $existing=null):array
    {
        [$order,$version,$c,$customer]=$this->context($id);
        $snapshot=json_decode($version->payload,true,512,JSON_THROW_ON_ERROR);
        $reference=$order->reference;$proof=null;
        $claim=DB::table('ca_restock_inbounds')->where('order_id',$id)->first();
        $canonical=config('wlwy.ca_sku_registration_enabled')&&!$claim;
        if($canonical)$snapshot=$this->registration->canonical($snapshot);
        if($claim){
            $body=json_decode($claim->request_payload,true,512,JSON_THROW_ON_ERROR);
            if($existing!==null&&$claim->consignment_no!==$existing)throw new RuntimeException('CA_INBOUND_EXISTING_CLAIM_CONFLICT');
            if($transport!==null&&$body['transport_type']!==$transport)throw new RuntimeException('CA_INBOUND_TRANSPORT_CONFLICT');
            return ['sku_catalog'=>null,'snapshot_hash'=>hash('sha256',$version->payload),'payload_hash'=>self::hash($body),'payload'=>$body,'existing_consignment_no'=>$claim->consignment_no,'existing_proof'=>null];
        }
        if($existing!==null){
            $rows=$this->lookup($c,['consignment_no'=>$existing]);
            if(count($rows)!==1||($rows[0]['consignment_no']??null)!==$existing||!is_string($rows[0]['ref_no']??null))throw new RuntimeException('CA_INBOUND_EXISTING_NOT_FOUND');
            $reference=$rows[0]['ref_no'];
            $body=CanadaInboundContract::payload($snapshot,$reference,$transport);
            $proof=CanadaInboundContract::verify($rows[0],$body,$customer);
        }else $body=CanadaInboundContract::payload($snapshot,$reference,$transport);
        $catalog=$canonical&&!$existing?$this->registration->inspect($c,$snapshot,$customer):null;
        return ['sku_catalog'=>$catalog,'snapshot_hash'=>hash('sha256',$version->payload),'payload_hash'=>self::hash($body),'payload'=>$body,'existing_consignment_no'=>$proof['consignment_no']??null,'existing_proof'=>$proof];
    }
    /** Independent catalog preparation is safe even if an existing IC needs warehouse correction. */
    public function skuPreview(int $id):array
    {
        if(!config('wlwy.ca_sku_registration_enabled'))throw new RuntimeException('CA_SKU_CREATE_NOT_AUTHORIZED');
        [, $version,$c,$customer]=$this->context($id);
        $snapshot=$this->registration->canonical(json_decode($version->payload,true,512,JSON_THROW_ON_ERROR));
        return ['snapshot_hash'=>hash('sha256',$version->payload),'sku_catalog'=>$this->registration->inspect($c,$snapshot,$customer)];
    }
    public function skuRegister(int $id,string $snapshotHash,array $profiles,int $actor):array
    {
        if(!CanadaSkuRegistration::allowed($id))throw new RuntimeException('CA_SKU_CREATE_NOT_AUTHORIZED');
        [, $version,$c,$customer]=$this->context($id);
        if(!hash_equals(hash('sha256',$version->payload),$snapshotHash))throw new RuntimeException('CA_INBOUND_PREVIEW_STALE');
        $snapshot=$this->registration->canonical(json_decode($version->payload,true,512,JSON_THROW_ON_ERROR));
        $this->registration->ensure($c,$snapshot,$customer,$profiles,$actor,$id,$snapshotHash);
        return $this->skuPreview($id);
    }

    private static function hash(array $body):string{return hash('sha256',json_encode($body,JSON_THROW_ON_ERROR));}
    private function lookup(WarehouseOpenApiConnection $c,array $query):array
    {
        $data=$this->gateway->read($c,'fu.wms.inbound.getlist',$query+['page_no'=>1,'page_size'=>10]);
        $rows=$data['consignmentlist']??null;
        if(!is_array($rows)||!array_is_list($rows)||count($rows)>1||(isset($data['total'])&&(int)$data['total']!==count($rows)))throw new RuntimeException('CA_INBOUND_QUERY_AMBIGUOUS');
        return $rows;
    }
    /** Explicit single-order submission; existing exact reference can be recovered without creating again. */
    public function submit(int $id,string $snapshotHash,string $payloadHash,?string $transport,int $actor,?string $existing=null,array $profiles=[]):array
    {
        [$order,$version,$c,$customer]=$this->context($id);
        $p=$this->preview($id,$transport,$existing);$body=$p['payload'];
        if(!hash_equals($p['snapshot_hash'],$snapshotHash)||!hash_equals($p['payload_hash'],$payloadHash))throw new RuntimeException('CA_INBOUND_PREVIEW_STALE');
        $current=DB::table('ca_restock_inbounds')->where('order_id',$id)->first();
        if($current){
            if(!hash_equals($current->snapshot_hash,$snapshotHash)||!hash_equals($current->payload_hash,$payloadHash)||($existing!==null&&$current->consignment_no!==$existing))throw new RuntimeException('CA_INBOUND_EXISTING_CLAIM_CONFLICT');
            if($current->status==='verified')return $this->status($id);
            return $this->refresh($id);
        }
        // Query exact reference first. An ambiguous/error response never grants CREATE.
        $proof=$p['existing_proof'];
        if(!$proof){
            $rows=$this->lookup($c,['ref_no'=>$body['ref_no'],'warehouse_code'=>'CA02']);
            $proof=$rows?CanadaInboundContract::verify($rows[0],$body,$customer):null;
        }
        if(!$proof){
            if(!app()->environment('production')||!config('wlwy.ca_inbound_create_enabled')||(int)config('wlwy.ca_inbound_canary_order_id')!==$id)throw new RuntimeException('CA_INBOUND_CREATE_DISABLED');
            $snapshot=json_decode($version->payload,true,512,JSON_THROW_ON_ERROR);
            if(config('wlwy.ca_sku_registration_enabled')){
                $snapshot=$this->registration->canonical($snapshot);
                $this->registration->ensure($c,$snapshot,$customer,$profiles,$actor,$id,$snapshotHash);
            }else foreach($snapshot['lines'] as $line){
                if(($line['sku']??null)!==($line['warehouse_sku']??null))throw new RuntimeException('CA_SKU_CANONICAL_CONFLICT');
                $m=DB::table('product_warehouse_skus')->where('warehouse_id',$order->warehouse_id)->where('product_id',$line['product_id'])->where('is_active',true)->whereNotNull('verified_at')->pluck('sku')->all();
                if($m!==[$line['warehouse_sku']])throw new RuntimeException('CA_INBOUND_SKU_MAPPING_CHANGED');
            }
            $cSkus=array_values(array_unique(array_column($body['iconsignment_sku'],'sku_code')));
            $this->gateway->assertDispatchCatalog($c,$cSkus,$customer);
        }
        $token=(string)Str::uuid();
        DB::transaction(function()use($id,$order,$version,$p,$body,$actor,$proof,$token){
            $locked=DB::table('independent_restock_orders')->where('id',$id)->lockForUpdate()->first();
            $latest=DB::table('independent_restock_versions')->where('order_id',$id)->where('version',2)->first();
            abort_unless($locked&&$locked->status==='final'&&$latest&&hash_equals(hash('sha256',$latest->payload),$p['snapshot_hash']),409);
            abort_if(DB::table('ca_restock_inbounds')->where('order_id',$id)->exists(),409);
            DB::table('ca_restock_inbounds')->insert(['order_id'=>$id,'warehouse_id'=>$order->warehouse_id,'reference'=>$body['ref_no'],'consignment_no'=>$proof['consignment_no']??null,'status'=>$proof?'verified':'in_flight','snapshot_hash'=>$p['snapshot_hash'],'payload_hash'=>$p['payload_hash'],'claim_token'=>$token,'request_payload'=>json_encode($body,JSON_THROW_ON_ERROR),'verified_cartons'=>$proof?json_encode($proof,JSON_THROW_ON_ERROR):null,'remote_status'=>$proof['status']??null,'operator_id'=>$actor,'created_at'=>now(),'updated_at'=>now()]);
        });
        if($proof)return $this->status($id);
        // Any ambiguity leaves a durable claim. Never retry CREATE; only refresh by reference.
        $result=$this->gateway->createInbound($c,$body,$id,$token);
        $ic=$result['consignment_no']??null;
        if(!is_string($ic)||!preg_match('/^[A-Za-z0-9._-]{1,32}$/D',$ic))throw new RuntimeException('CA_INBOUND_CREATE_RESULT_UNCERTAIN');
        DB::table('ca_restock_inbounds')->where('order_id',$id)->where('status','uncertain')->update(['consignment_no'=>$ic,'updated_at'=>now()]);
        return $this->refresh($id);
    }
    public function refresh(int $id):array
    {
        [$order,$version,$c,$customer]=$this->context($id);
        $row=DB::table('ca_restock_inbounds')->where('order_id',$id)->first();
        abort_unless($row,404);
        if(!hash_equals($row->snapshot_hash,hash('sha256',$version->payload)))throw new RuntimeException('CA_INBOUND_PREVIEW_STALE');
        $body=json_decode($row->request_payload,true,512,JSON_THROW_ON_ERROR);
        $found=$this->lookup($c,$row->consignment_no?['consignment_no'=>$row->consignment_no]:['ref_no'=>$row->reference,'warehouse_code'=>'CA02']);
        if(!$found){if($row->status==='verified')throw new RuntimeException('CA_INBOUND_REMOTE_NOT_FOUND');return $this->status($id);}
        try{$proof=CanadaInboundContract::verify($found[0],$body,$customer);}
        catch(RuntimeException $e){
            if($row->status==='verified')DB::table('ca_restock_inbounds')->where('order_id',$id)->update(['status'=>'conflict','updated_at'=>now()]);
            throw $e;
        }
        if($row->consignment_no && $row->consignment_no!==$proof['consignment_no'])throw new RuntimeException('CA_INBOUND_IDENTITY_CONFLICT');
        if($row->verified_cartons){
            $old=json_decode($row->verified_cartons,true,512,JSON_THROW_ON_ERROR);
            $old['status']=$proof['status'];
            // Provider order can differ; canonicalize lines before equality.
            $normalize=function($p){foreach($p['boxes'] as &$b)usort($b['lines'],fn($a,$c)=>strcmp($a['sku'],$c['sku']));return $p;};
            if($normalize($old)!==$normalize($proof)){DB::table('ca_restock_inbounds')->where('order_id',$id)->update(['status'=>'conflict','updated_at'=>now()]);throw new RuntimeException('CA_INBOUND_CARTON_CHANGED');}
        }
        DB::table('ca_restock_inbounds')->where('order_id',$id)->update(['status'=>'verified','consignment_no'=>$proof['consignment_no'],'verified_cartons'=>json_encode($proof,JSON_THROW_ON_ERROR),'remote_status'=>$proof['status'],'updated_at'=>now()]);
        return $this->status($id);
    }
    public function status(int $id):array
    {
        [$order]=$this->context($id);
        $r=DB::table('ca_restock_inbounds')->where('order_id',$id)->first();
        return $r?['status'=>$r->status,'consignment_no'=>$r->consignment_no,'remote_status'=>$r->remote_status,'label_ready'=>filled($r->label_sha256),'sku_registration_enabled'=>(bool)config('wlwy.ca_sku_registration_enabled')]:['status'=>'not_created','label_ready'=>false,'sku_registration_enabled'=>(bool)config('wlwy.ca_sku_registration_enabled')];
    }
    /** Exact automatic document identity; not an inbound binding or stock operation. */
    public function automaticDocumentContext(int $id):array
    {
        [$order,$version,$c,$customer]=$this->context($id);
        $bound=DB::table('ca_restock_inbounds')->where('order_id',$id)->first();
        if($bound&&$bound->consignment_no)return $this->documentContext($id,$bound->consignment_no);
        $ref=$bound->reference??$order->reference;
        $legacy=config('wlwy.ca_document_legacy_references',[])[$order->reference]??null;
        if(!$bound&&is_array($legacy)&&hash_equals($legacy['snapshot_sha256'],hash('sha256',$version->payload)))$ref=$legacy['ref_no'];
        else $legacy=null;
        $rows=$this->lookup($c,['ref_no'=>$ref,'warehouse_code'=>'CA02']);
        $r=$rows[0]??[];
        if(!$rows)throw new RuntimeException('CA_DOCUMENT_REFERENCE_NOT_FOUND');
        if(($r['ref_no']??null)!==$ref||($r['customer_code']??null)!==$customer||($r['to_warehouse_code']??null)!=='CA02'
            ||!is_string($r['consignment_no']??null)||($legacy&&$r['consignment_no']!==$legacy['consignment_no']))
            throw new RuntimeException('CA_DOCUMENT_REFERENCE_CONFLICT');
        $ctx=$this->documentContext($id,$r['consignment_no']);
        if($ctx[0]['reference']!==$ref)throw new RuntimeException('CA_DOCUMENT_REFERENCE_CONFLICT');
        return $ctx;
    }
    /** Read-only document selection, never an inbound claim or stock operation. */
    public function documentContext(int $id,string $ic):array
    {
        [$order,$version,$c,$customer]=$this->context($id);
        if(DB::table('ca_restock_inbounds')->where('order_id','<>',$id)->where('consignment_no',$ic)->exists())
            throw new RuntimeException('CA_DOCUMENT_OTHER_ORDER');
        $bound=DB::table('ca_restock_inbounds')->where('order_id',$id)->first();
        if($bound&&$bound->consignment_no&&$bound->consignment_no!==$ic)throw new RuntimeException('CA_DOCUMENT_OTHER_ORDER');
        $rows=$this->lookup($c,['consignment_no'=>$ic]);
        $r=$rows[0]??[];
        if(count($rows)!==1||($r['consignment_no']??null)!==$ic||!is_string($r['ref_no']??null)
            ||!preg_match('/^[A-Za-z0-9._-]{1,50}$/D',$r['ref_no']))throw new RuntimeException('CA_INBOUND_EXISTING_NOT_FOUND');
        if(($bound&&!$bound->consignment_no&&strcasecmp($bound->reference,$r['ref_no'])!==0)
            ||DB::table('ca_restock_inbounds')->where('order_id','<>',$id)->where('reference',$r['ref_no'])->exists())
            throw new RuntimeException('CA_DOCUMENT_OTHER_ORDER');
        $items=[];foreach($r['lstsku']??[] as $x){
            if(!preg_match('/^[1-9][0-9]{0,3}$/D',(string)($x['box_no']??''))||!preg_match('/^[A-Za-z0-9._-]{1,40}$/D',(string)($x['sku_code']??''))||filter_var($x['plan_qty']??null,FILTER_VALIDATE_INT)===false||(int)$x['plan_qty']<1)throw new RuntimeException('CA_INBOUND_CARTON_MISMATCH');
            $items[]=['box_no'=>(string)$x['box_no'],'sku_code'=>$x['sku_code'],'plan_qty'=>(int)$x['plan_qty']];
        }
        if(count($items)>10000)throw new RuntimeException('CA_INBOUND_CARTONS_INVALID');
        $proof=CanadaInboundContract::verify($r,['ref_no'=>$r['ref_no'],'iconsignment_sku'=>$items],$customer);
        $snapshot=json_decode($version->payload,true,512,JSON_THROW_ON_ERROR);
        $map=[];$expected=[];$actual=[];$diff=[];$bad=[];
        foreach($snapshot['lines']??[] as $l)$map[$l['product_id']]=$l['sku'];
        foreach($snapshot['cartons']??[] as $b)foreach($b['lines']??[] as $l){
            $sku=$map[$l['product_id']]??null;if(!$sku)throw new RuntimeException('CA_INBOUND_SKU_UNVERIFIED');
            $expected[$b['carton_no']][$sku]=(int)$l['qty'];
        }
        foreach($proof['boxes'] as $b)foreach($b['lines'] as $l)$actual[$b['box_no']][$l['sku']]=$l['qty'];
        foreach(array_unique(array_merge(array_keys($expected),array_keys($actual))) as $no){
            $a=$expected[$no]??[];$b=$actual[$no]??[];ksort($a);ksort($b);
            if($a!==$b){$left=array_diff_assoc($a,$b);$right=array_diff_assoc($b,$a);$diff[]=['carton'=>$no,'erp'=>(object)$left,'warehouse'=>(object)$right];foreach(array_merge(array_keys($left),array_keys($right)) as $sku)$bad[$sku]=true;}
        }
        $approved=in_array($proof['status'],['A','IH','C'],true);
        $review=['consignment_no'=>$ic,'reference'=>$proof['reference'],'remote_status'=>$proof['status'],'cartons'=>count($proof['boxes']),'quantity'=>array_sum(array_column($items,'plan_qty')),'differences'=>$diff,'omitted_skus'=>array_keys($bad),'carton_ready'=>$approved];
        $review['review_hash']=self::hash(['snapshot'=>hash('sha256',$version->payload),'proof'=>$proof,'review'=>$review]);
        return [$review,$c,$proof];
    }
    /** Product-label preparation uses V2 quantities and the exact SKU catalog, not RO cartons. */
    public function catalogDocumentContext(int $id):array
    {
        [, $version,$c,$customer]=$this->context($id);
        $snapshot=json_decode($version->payload,true,512,JSON_THROW_ON_ERROR);
        $lines=$snapshot['lines']??[];
        if(!$lines||count($lines)>500)throw new RuntimeException('CA_SKU_LABEL_ITEMS_INVALID');
        $products=DB::table('products')->whereIn('id',array_column($lines,'product_id'))->get(['id','sku'])->keyBy('id');
        $requested=[];$missing=[];$productIds=[];
        foreach($lines as $l){
            $sku=$l['sku']??null;$p=$products->get($l['product_id']??null);
            if(!is_string($sku)||!preg_match('/^[A-Za-z0-9._-]{1,40}$/D',$sku)||isset($requested[$sku]))throw new RuntimeException('CA_SKU_LABEL_IDENTITY_CONFLICT');
            $qty=filter_var($l['actual_qty']??null,FILTER_VALIDATE_INT);
            if(!$p||$p->sku!==$sku||$qty===false||$qty<1){$missing[$sku]='ERP商品身份或数量待核对';continue;}
            $requested[$sku]=$qty;$productIds[$sku]=(int)$p->id;
        }
        $rows=$this->registration->documentCatalog($c,array_keys($requested),$customer);
        $claims=DB::table('ca_sku_registrations')->where('warehouse_id',$c->warehouse_id)->where('customer',$customer)->whereIn('sku',array_keys($requested))->get()->keyBy('sku');
        $verified=[];$labelLines=[];$barcodes=[];
        foreach($requested as $sku=>$qty){
            $r=$rows[$sku]??null;
            if(!$r||($r['status']??null)!=='C'||!is_string($r['product_code']??null)||$r['product_code']!==$r['sku_id']||!preg_match('/^[0-9]{6,20}$/D',$r['sku_id'])){
                $missing[$sku]='仓库未返回已审核的精确条码';continue;
            }
            $claim=$claims->get($sku);
            if($claim&&((int)$claim->product_id!==$productIds[$sku]||($claim->remote_sku_id&&$claim->remote_sku_id!==$r['sku_id']))){$missing[$sku]='仓库条码与既有已记录身份不一致';continue;}
            $line=['sku'=>$sku,'sku_id'=>$r['sku_id'],'product_code'=>$r['product_code'],'qty'=>$qty];
            try{CanadaSkuLabels::items(['boxes'=>[['lines'=>[$line]]]]);}catch(RuntimeException){$missing[$sku]='标签文件名或条码待核对';continue;}
            $labelLines[]=$line;$verified[]=['sku'=>$sku,'quantity'=>$qty];$barcodes[$sku]=$r['sku_id'];
        }
        $approved=!app()->environment('production')||(bool)config('wlwy.ca_sku_label_approved');
        $hash=hash('sha256',$version->payload);
        $review=['verified'=>$verified,'missing'=>(object)$missing,'print_approved'=>$approved,'sku_ready'=>$approved&&count($verified)>0,'blue_ready'=>$approved&&count($verified)===count($lines),'snapshot_hash'=>$hash];
        $review['review_hash']=self::hash(['review'=>$review,'barcodes'=>$barcodes]);
        // Adapter for the existing SKU renderer; no synthetic carton numbers or Pack IDs.
        return [$review,['boxes'=>[['lines'=>$labelLines]]],$barcodes];
    }
    public function labelContext(int $id):array
    {
        [, $version,$c]=$this->context($id);
        $r=DB::table('ca_restock_inbounds')->where('order_id',$id)->first();
        abort_unless($r&&$r->status==='verified'&&$r->verified_cartons&&hash_equals($r->snapshot_hash,hash('sha256',$version->payload)),409,'缺少仓库正式箱条码');
        return [$r,$c,json_decode($r->verified_cartons,true,512,JSON_THROW_ON_ERROR)];
    }
}
