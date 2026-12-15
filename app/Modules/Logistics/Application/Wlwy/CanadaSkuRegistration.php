<?php
namespace App\Modules\Logistics\Application\Wlwy;

use App\Modules\Logistics\Infrastructure\Wlwy\CanadaReadGateway;
use App\Modules\Logistics\Infrastructure\Xlwms\WarehouseOpenApiConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/** CA02 exact ERP SKU registration. No alias, inventory mutation or automatic retry of uncertain CREATE. */
final class CanadaSkuRegistration
{
    public function __construct(private readonly CanadaReadGateway $gateway){}

    public function canonical(array $snapshot):array
    {
        $products=DB::table('products')->whereIn('id',array_column($snapshot['lines'],'product_id'))->get(['id','sku'])->keyBy('id');
        foreach($snapshot['lines'] as &$line){
            $sku=$line['sku']??null;
            $p=$products->get($line['product_id']);
            if(!$p||!is_string($sku)||$sku!==$p->sku||!preg_match('/^[A-Z0-9._-]{1,40}$/D',$sku))throw new RuntimeException('CA_SKU_CANONICAL_CONFLICT');
            $line['warehouse_sku']=$sku;$line['warehouse_sku_verified']=true;
        }
        unset($line);
        return $snapshot;
    }

    private function catalog(WarehouseOpenApiConnection $c,array $skus,string $customer,bool $isolate=false):array
    {
        $found=[];$ids=[];$invalid=[];
        foreach(array_chunk($skus,50) as $chunk){
            $rows=$this->gateway->read($c,'fu.wms.sku.getlist',['lstsku'=>$chunk])['skulist']??null;
            if(!is_array($rows)||!array_is_list($rows))throw new RuntimeException('CA_SKU_CATALOG_INCOMPLETE');
            foreach($rows as $r){
                $sku=$r['sku_code']??null;$id=$r['sku_id']??null;
                if(!is_string($sku)||!in_array($sku,$chunk,true))throw new RuntimeException('CA_SKU_CATALOG_IDENTITY_CONFLICT');
                if(($r['customer_code']??null)!==$customer||!is_string($id)||!preg_match('/^[A-Za-z0-9._-]{1,40}$/D',$id)
                    ||($r['include_batch']??null)!=='N'||($r['expired_date']??null)!=='N'||filled($r['sn_rule_code']??null)){
                    if(!$isolate)throw new RuntimeException('CA_SKU_CATALOG_IDENTITY_CONFLICT');
                    $invalid[$sku]=true;continue;
                }
                if(isset($found[$sku])||isset($ids[$id])){
                    if(!$isolate)throw new RuntimeException('CA_SKU_CATALOG_IDENTITY_CONFLICT');
                    $invalid[$sku]=true;
                    if(isset($ids[$id]))$invalid[$ids[$id]]=true;
                }
                $found[$sku]=$r;$ids[$id]=$sku;
            }
        }
        foreach($invalid as $sku=>$_)unset($found[$sku]);
        return $found;
    }

    /** Same exact, customer-scoped catalog reader; never registers a SKU. */
    public function documentCatalog(WarehouseOpenApiConnection $c,array $skus,string $customer):array
    {
        return $this->catalog($c,$skus,$customer,true);
    }

    public function inspect(WarehouseOpenApiConnection $c,array $snapshot,string $customer):array
    {
        $lines=$snapshot['lines'];$found=$this->catalog($c,array_column($lines,'sku'),$customer);
        $products=DB::table('products')->whereIn('id',array_column($lines,'product_id'))->get()->keyBy('id');
        $out=[];
        foreach($lines as $line){
            $sku=$line['sku'];$p=$products->get($line['product_id']);$remote=$found[$sku]??null;
            $claim=DB::table('ca_sku_registrations')->where('warehouse_id',$c->warehouse_id)->where('customer',$customer)->where('sku',$sku)->first();
            if($claim&&((int)$claim->product_id!==(int)$p->id||($claim->remote_sku_id&&$remote&&$claim->remote_sku_id!==$remote['sku_id'])))throw new RuntimeException('CA_SKU_CATALOG_IDENTITY_CONFLICT');
            $out[]=['sku'=>$sku,'product_id'=>(int)$p->id,'status'=>$remote?(($remote['status']??null)==='C'?'ready':'pending_review'):($claim?'uncertain':'missing'),
                'defaults'=>self::erpDefaults($p)];
        }
        return $out;
    }

    /** Only map actual compatible ERP master fields; packaging method and battery specifications
     * have no verified equivalent in the current master schema. Never infer them from an alias. */
    private static function erpDefaults(object $p):array
    {
        $name=trim((string)$p->name);
        $positive=static fn($v,$max)=>is_numeric($v)&&(float)$v>0&&(float)$v<=$max;
        $g=$positive($p->shipping_weight_kg,99999.999)?(int)round((float)$p->shipping_weight_kg*1000):null;
        $out=['sku_name'=>preg_match('/^[A-Za-z0-9 ]{1,120}$/D',$name)?$name:null,
            'weight'=>$g>0?$g:null,'include_battery'=>$p->has_battery===null?null:((bool)$p->has_battery?'Y':'N')];
        foreach(['length','width','height'] as $k){
            $v=$p->{$k.'_cm'};
            $out[$k]=$positive($v,99999.999)&&round((float)$v,3)>=0.001?(float)$v:null;
        }
        return $out;
    }

    public static function payload(string $sku,string $customer,array $input):array
    {
        if(!preg_match('/^[A-Z0-9._-]{4,40}$/D',$sku))throw new RuntimeException('CA_SKU_CREATE_CODE_UNSUPPORTED');
        $v=validator($input,[
            'sku_name'=>['required','string','max:120','regex:/^[A-Za-z0-9 ]+$/D'],
            'weight'=>'required|integer|min:1|max:99999999','length'=>'required|numeric|min:0.001|max:99999.999','width'=>'required|numeric|min:0.001|max:99999.999','height'=>'required|numeric|min:0.001|max:99999.999',
            'wrapping'=>'required|in:H,S','appearance'=>'required_if:wrapping,H|nullable|in:SS,RS,CS,TS,LS,OS,DS',
            'logistics_package'=>'required|in:Y,N','package_material'=>'required|in:WO,PA,PL,ME,OT',
            'include_battery'=>'required|in:Y,N','battery_config'=>'required_if:include_battery,Y|nullable|in:EB,PB,IB,NB',
            'battery_type'=>'required_if:include_battery,Y|nullable|in:LI,NI,DR,BU,OT',
            'battery_power'=>'required_if:include_battery,Y|nullable|string|max:30','battery_number'=>'required_if:include_battery,Y|nullable|integer|min:1|max:9999',
            'battery_resource'=>'required_if:include_battery,Y|nullable|url:https|max:500|regex:/\.(?:zip|rar)(?:\?.*)?$/i',
            'declare_product_code'=>'nullable|string|max:32','acknowledged'=>'accepted',
        ])->validate();
        $body=['sku_code'=>$sku,'customer_code'=>$customer,'sku_name'=>$v['sku_name'],'uom'=>'EA','weight'=>(int)$v['weight'],'length'=>round((float)$v['length'],3),'width'=>round((float)$v['width'],3),'height'=>round((float)$v['height'],3),
            'wrapping'=>$v['wrapping'],'logistics_package'=>$v['logistics_package'],'package_material'=>$v['package_material'],'include_battery'=>$v['include_battery'],'include_batch'=>'N','expired_date'=>'N'];
        if($v['wrapping']==='H')$body['appearance']=$v['appearance'];
        if($v['include_battery']==='Y')foreach(['battery_config','battery_type','battery_power','battery_number','battery_resource'] as $k)$body[$k]=$v[$k];
        if(filled($v['declare_product_code']??null))$body['declare_product_code']=$v['declare_product_code'];
        return $body;
    }

    public static function allowed(int $orderId):bool
    {
        return app()->environment('production')&&config('wlwy.ca_sku_registration_enabled')
            &&(int)config('wlwy.ca_sku_registration_canary_order_id')===$orderId;
    }

    public function ensure(WarehouseOpenApiConnection $c,array $snapshot,string $customer,array $profiles,int $actor,int $orderId,string $snapshotHash):void
    {
        $rows=$this->inspect($c,$snapshot,$customer);
        $plans=[];
        // Validate ALL missing profiles before the first write.
        foreach($rows as $row){
            if($row['status']==='ready')continue;
            if($row['status']!=='missing')throw new RuntimeException('CA_SKU_REGISTRATION_PENDING');
            $profile=$profiles[$row['sku']]??[];
            if(!is_array($profile))throw new RuntimeException('CA_SKU_PRODUCT_DATA_REQUIRED');
            // ERP master values are authoritative even if a stale or tampered browser sends other values.
            // A conflicting battery declaration is explicitly rejected; never downgrade a battery product.
            $defaults=array_filter($row['defaults'],static fn($v)=>$v!==null);
            if(isset($defaults['include_battery'],$profile['include_battery'])&&$profile['include_battery']!==$defaults['include_battery'])throw new RuntimeException('CA_SKU_PRODUCT_DATA_REQUIRED');
            $profile=array_replace($profile,$defaults);
            if(!self::allowed($orderId))throw new RuntimeException('CA_SKU_CREATE_NOT_AUTHORIZED');
            $plans[]=[$row,self::payload($row['sku'],$customer,$profile)];
        }
        foreach($plans as [$row,$body]){
            // Fresh exact catalog check before durable claim, and no retry on ambiguity.
            $found=$this->catalog($c,[$row['sku']],$customer);
            if(isset($found[$row['sku']])){
                if(($found[$row['sku']]['status']??null)!=='C')throw new RuntimeException('CA_SKU_REGISTRATION_PENDING');
                continue;
            }
            $token=(string)Str::uuid();
            $hash=hash('sha256',json_encode($body,JSON_THROW_ON_ERROR));
            $id=DB::transaction(function()use($c,$customer,$row,$token,$hash,$body,$actor,$orderId,$snapshotHash){
                $order=DB::table('independent_restock_orders')->where('id',$orderId)->lockForUpdate()->first();
                $version=DB::table('independent_restock_versions')->where('order_id',$orderId)->where('version',2)->first();
                if(!$order||$order->status!=='final'||(int)$order->warehouse_id!==(int)$c->warehouse_id||!$version||!hash_equals($snapshotHash,hash('sha256',$version->payload)))throw new RuntimeException('CA_INBOUND_PREVIEW_STALE');
                DB::table('warehouses')->where('id',$c->warehouse_id)->lockForUpdate()->first();
                if(DB::table('ca_sku_registrations')->where('warehouse_id',$c->warehouse_id)->where('customer',$customer)->where('sku',$row['sku'])->exists())throw new RuntimeException('CA_SKU_REGISTRATION_PENDING');
                return DB::table('ca_sku_registrations')->insertGetId(['warehouse_id'=>$c->warehouse_id,'order_id'=>$orderId,'snapshot_hash'=>$snapshotHash,'product_id'=>$row['product_id'],'customer'=>$customer,'sku'=>$row['sku'],'status'=>'in_flight','claim_token'=>$token,'payload_hash'=>$hash,'request_payload'=>json_encode($body,JSON_THROW_ON_ERROR),'operator_id'=>$actor,'created_at'=>now(),'updated_at'=>now()]);
            });
            $result=$this->gateway->createSku($c,$body,$id,$token,$orderId);
            if(($result['sku_code']??null)!==$row['sku']||!is_string($result['sku_id']??null)||!preg_match('/^[A-Za-z0-9._-]{1,40}$/D',$result['sku_id']))
                throw new RuntimeException('CA_SKU_CREATE_RESPONSE_UNCERTAIN');
            DB::table('ca_sku_registrations')->where('id',$id)->update(['remote_sku_id'=>$result['sku_id'],'updated_at'=>now()]);
            $found=$this->catalog($c,[$row['sku']],$customer);
            if(!isset($found[$row['sku']])||($found[$row['sku']]['status']??null)!=='C'||$found[$row['sku']]['sku_id']!==$result['sku_id'])throw new RuntimeException('CA_SKU_REGISTRATION_PENDING');
            DB::table('ca_sku_registrations')->where('id',$id)->update(['status'=>'verified','remote_sku_id'=>$found[$row['sku']]['sku_id'],'updated_at'=>now()]);
        }
        // Reconcile claims from an earlier uncertain response by exact readback only.
        $found=$this->catalog($c,array_column($rows,'sku'),$customer);
        foreach($rows as $row){
            $remote=$found[$row['sku']]??null;
            $claim=DB::table('ca_sku_registrations')->where('warehouse_id',$c->warehouse_id)->where('customer',$customer)->where('sku',$row['sku'])->first();
            if($claim&&$claim->remote_sku_id&&$remote&&$claim->remote_sku_id!==$remote['sku_id'])throw new RuntimeException('CA_SKU_CATALOG_IDENTITY_CONFLICT');
            if(!$remote||($remote['status']??null)!=='C')throw new RuntimeException('CA_SKU_REGISTRATION_PENDING');
            DB::table('ca_sku_registrations')->where('warehouse_id',$c->warehouse_id)->where('customer',$customer)->where('sku',$row['sku'])->where('product_id',$row['product_id'])->where(function($q)use($remote){$q->whereNull('remote_sku_id')->orWhere('remote_sku_id',$remote['sku_id']);})->update(['status'=>'verified','remote_sku_id'=>$remote['sku_id'],'updated_at'=>now()]);
        }
    }
}
