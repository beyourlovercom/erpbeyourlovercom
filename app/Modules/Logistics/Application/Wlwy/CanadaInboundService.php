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
    public function labelContext(int $id):array
    {
        [, $version,$c]=$this->context($id);
        $r=DB::table('ca_restock_inbounds')->where('order_id',$id)->first();
        abort_unless($r&&$r->status==='verified'&&$r->verified_cartons&&hash_equals($r->snapshot_hash,hash('sha256',$version->payload)),409,'缺少仓库正式箱条码');
        return [$r,$c,json_decode($r->verified_cartons,true,512,JSON_THROW_ON_ERROR)];
    }
}
