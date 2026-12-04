<?php
// Isolated US Mac UAT worker; no incoming socket, shell execution or provider writes.
// The sole HTTP client destination is the existing private SCM Dev instance.
if(PHP_SAPI!=='cli')exit(1);
$root=$argv[1]??'';$tokenPath=$argv[2]??'';
if(!is_dir($root)||!is_file($tokenPath)||!is_file($root.'/bootstrap/app.php'))exit(2);
$token=trim(file_get_contents($tokenPath));
if(!preg_match('/^[a-f0-9]{64}$/D',$token))exit(2);
$dev='http://100.102.15.40:18763';
require $root.'/vendor/autoload.php';
// Load the reviewed read-only extensions from the same isolated bundle.
require __DIR__.'/ShipOutProductionReadOnlyGateway.php';
require __DIR__.'/XlwmsInventoryReadOnlyGateway.php';
$app=require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if(!app()->environment('production'))exit(3);
use Illuminate\Support\Facades\Http;
use App\Modules\Logistics\Infrastructure\ShipOut\ShipOutProductionReadOnlyGateway;
use App\Modules\Logistics\Infrastructure\Xlwms\XlwmsInventoryReadOnlyGateway;
use App\Modules\Logistics\Infrastructure\Xlwms\WarehouseOpenApiConnection;
function requestDev(string $path,array $payload): array {
 global $token,$dev;
 if(!in_array($path,['claim','finish'],true))throw new RuntimeException('DEV_SCOPE');
 $r=Http::acceptJson()->asJson()->withToken($token)->withOptions(['allow_redirects'=>false])->connectTimeout(3)->timeout(10)->post($dev.'/_scm-read-worker/'.$path,$payload);
 if(!$r->successful())throw new RuntimeException('DEV_HTTP_'.$r->status());
 $j=$r->json();if(!is_array($j))throw new RuntimeException('DEV_JSON');return $j;
}
$wh=['US-SM'=>[7,'Yangfan'],'DE'=>[3,'Hannover'],'US-NY'=>[2,'US01']];
$once=in_array('--once',$argv,true);
do {
 try{
  $j=requestDev('claim',[]);$job=$j['job']??null;
  if(!$job){if($once)break;sleep(2);continue;}
  $id=$job['id']??'';$claim=$job['claim']??'';$code=$job['warehouse']??'';$ref=$job['reference']??'';
  if(!preg_match('/^[a-f0-9-]{36}$/D',$id)||!preg_match('/^[a-f0-9]{48}$/D',$claim))throw new RuntimeException('INVALID_JOB');
  $row=null;$ok=false;
  try {
   if(!preg_match('/^[A-Za-z0-9-]{1,80}$/D',$ref))throw new RuntimeException('INVALID_REF');
   if($code==='US-LA'){
    if(config('shipout.production_warehouse_id')!=='1265864414750314497')throw new RuntimeException('SHIPOUT_SCOPE');
    $r=app(ShipOutProductionReadOnlyGateway::class)->inboundByReference($ref);$row=$r['records'][0]??null;
    if($row!==null){
     $row=array_intersect_key($row,array_flip(['inboundingId','inboundOrderNO','inboundingType','warehouseId','status','putStatus','lastReceiveTime','receiveCount','inboundItemCount']));
     $row['receiveCount']=array_map(fn($v)=>array_intersect_key($v,array_flip(['totalCount','receivedCount'])),$row['receiveCount']??[]);
     $row['inboundItemCount']=array_map(fn($v)=>array_intersect_key($v,array_flip(['inboundingId','omsSku','quantity','receivedQuantity','receivedStandardQty','receivedBrokenQty'])),$row['inboundItemCount']??[]);
    }
   }elseif(isset($wh[$code])){
    [$wid,$providerCode]=$wh[$code];$connection=WarehouseOpenApiConnection::where('warehouse_id',$wid)->where('provider','xlwms')->where('oms_warehouse_code',$providerCode)->firstOrFail();
    $row=app(XlwmsInventoryReadOnlyGateway::class)->inboundDetail($connection,$ref);
    if($row!==null){
     $row=array_intersect_key($row,array_flip(['whCode','inboundOrderNo','status','inboundType','receivedEndTime','shelfEndTime','inboundSkuVOList']));
     $row['inboundSkuVOList']=array_map(fn($v)=>array_intersect_key($v,array_flip(['sku','quantity','receivedQuantity','goodQuantity','badQuantity','offQuantity'])),$row['inboundSkuVOList']??[]);
    }
   }else throw new RuntimeException('WAREHOUSE_SCOPE');
   $ok=true;
  }catch(Throwable $e){fwrite(STDERR,gmdate('c').' provider read failed '.get_class($e).PHP_EOL);}
  requestDev('finish',['id'=>$id,'claim'=>$claim,'ok'=>$ok,'row'=>$row]);
  echo gmdate('c').' completed '.$code.' '.$ref.' '.($ok?'READ_OK':'READ_FAILED').PHP_EOL;
 }catch(Throwable $e){fwrite(STDERR,gmdate('c').' worker '.get_class($e).PHP_EOL);if($once)exit(4);sleep(5);}
}while(!$once);
