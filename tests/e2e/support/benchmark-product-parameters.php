<?php
/** Disposable MySQL controller/JSON benchmark; no production data, no network listener. */
use App\Modules\Products\Application\SharedProductParameters;
use App\Modules\Products\Experience\Controllers\SharedProductParameterController;
use App\Modules\Products\Experience\Controllers\ProductParameterCenterController;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Identity\Infrastructure\Models\Role;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Http\Request;
require __DIR__.'/../../../vendor/autoload.php';
$app=require __DIR__.'/../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if(!app()->environment('testing')||DB::getDriverName()!=='mysql'||DB::connection()->getDatabaseName()!=='erp_parameter_v2_bench'||!str_contains(DB::selectOne('SELECT @@datadir AS d')->d,'erp-parameter-v2-mysql.'))throw new RuntimeException('Unsafe database');
function ensure($ok,$msg){if(!$ok)throw new RuntimeException($msg);}
$u=User::where('email','bench-params@example.test')->first();
if(!$u){
 $u=User::factory()->create(['email'=>'bench-params@example.test','is_active'=>true]);
 $role=Role::create(['key'=>'params-benchmark','label'=>'Benchmark']);
 foreach(['products.view','products.operate','products.design.operate'] as $key)$role->permissions()->firstOrCreate(['key'=>$key],['label'=>$key]);
 $u->roles()->attach($role);
}
Auth::setUser($u);
$master=app(SharedProductParameters::class);$controller=app(SharedProductParameterController::class);
function req($path,$params=[],$method='GET'){
 global $u;
 $r=Request::create('http://localhost'.$path,$method,$params,[],[],['HTTP_ACCEPT'=>'application/json','HTTP_X_INERTIA'=>'true']);
 $r->setUserResolver(fn()=>$u);app()->instance('request',$r);return $r;
}
function listing($args=[]){
 global $master,$controller;
 $r=req('/products/parameter-master',$args+['per_page'=>50]);
 $result=json_decode($controller->index($r,$master)->getContent(),true,512,JSON_THROW_ON_ERROR);
 return $result;
}
function overview(){
 global $master;
 $r=req('/products/parameter-center');
 $response=app(ProductParameterCenterController::class)->index($r,$master);
 $out=json_decode($response->toResponse($r)->getContent(),true,512,JSON_THROW_ON_ERROR);
 return $out['props']['summary'];
}
function stats(){
 $r=DB::selectOne("SELECT COALESCE(SUM(SUM_ROWS_EXAMINED),0) AS examined, COALESCE(SUM(SUM_ROWS_SENT),0) AS sent FROM performance_schema.events_statements_summary_by_thread_by_event_name WHERE THREAD_ID=PS_CURRENT_THREAD_ID()");
 return [(int)$r->examined,(int)$r->sent];
}
function sample($label,$fn,$n){
 $fn();$times=[];$queries=[];$rows=[];$sent=[];$mem=[];
 for($i=0;$i<$n;$i++){
  gc_collect_cycles();DB::flushQueryLog();DB::disableQueryLog();$a=stats();DB::enableQueryLog();
  if(function_exists('memory_reset_peak_usage'))memory_reset_peak_usage();$m=memory_get_usage(false);
  $t=hrtime(true);$fn();$times[]=(hrtime(true)-$t)/1e6;
  $mem[]=max(0,memory_get_peak_usage(false)-$m)/1048576;$queries[]=count(DB::getQueryLog());DB::disableQueryLog();DB::flushQueryLog();
  $b=stats();$rows[]=$b[0]-$a[0];$sent[]=$b[1]-$a[1];
 }
 sort($times);echo json_encode(['op'=>$label,'n'=>$n,'p95_ms'=>round($times[(int)ceil(.95*$n)-1],1),'median_ms'=>round($times[(int)floor($n/2)],1),'sql_max'=>max($queries),'rows_examined_max'=>max($rows),'rows_sent_max'=>max($sent),'peak_extra_mib'=>round(max($mem),2)]),PHP_EOL;flush();
}
$n=max(5,(int)($argv[1]??10));$run=$argv[2]??'baseline';
$densities=in_array(($argv[3]??''),['dense','sparse'],true)?[$argv[3]]:['sparse','dense'];
$counts=isset($argv[4])?[(int)$argv[4]]:[195,1000,5000];
$reuse=($argv[5]??'')==='reuse';
foreach($densities as $density)foreach($counts as $count){
 // This database was created solely for this benchmark. Refuse any unexpected SKU.
 ensure(Product::query()->where('sku','not like','BENCH-%')->doesntExist(),'Non-fixture product present');
 if($reuse){
  ensure(count($counts)===1&&count($densities)===1,'reuse requires a single dataset');
  ensure(Product::count()===$count,'wrong reused catalog count');
  DB::table('audit_records')->delete();
  DB::table('product_parameter_submissions')->where('status','parameter_master')->where('created_at','>','2026-01-31 23:59:59')->delete();
 }else{
 DB::table('audit_records')->delete();DB::table('product_parameter_submissions')->delete();DB::table('products')->delete();
 $now='2026-01-01 00:00:00';$products=[];
 for($i=1;$i<=$count;$i++)$products[]=['sku'=>sprintf('BENCH-%05d',$i),'name'=>'Synthetic '.$i,'brand'=>'Brand '.($i%8),'source_type'=>'manual','product_type'=>'simple','is_active'=>true,'weight_kg'=>1.2,'created_at'=>$now,'updated_at'=>$now];
 foreach(array_chunk($products,500) as $chunk)DB::table('products')->insert($chunk);
 $ids=Product::orderBy('sku')->pluck('id')->all();$records=[];$expected=[];
 $add=function($id,$status,$measure,$date)use(&$records,$u){
  $records[]=['product_id'=>$id,'created_by'=>$u->id,'status'=>$status,'measurements'=>json_encode($measure,JSON_THROW_ON_ERROR),'accessories'=>'[]','created_at'=>$date,'updated_at'=>$date,'reviewed_at'=>$status==='approved'?$date:null,'submitted_at'=>$date];
 };
 foreach($ids as $i=>$id){
  $type=$i%4;
  if($type===0){$expected[$id]=false;continue;}
  if($type===1||$type===2){
   $cycles=$density==='dense'?20:1;
   for($k=0;$k<$cycles;$k++){
    $date=sprintf('2026-01-%02d 00:00:00',$k+1);
    $add($id,'approved',['net_weight_kg'=>1.5+$k/100,'package_length_cm'=>20,'package_width_cm'=>12,'units_per_carton'=>4,'carton_length_cm'=>45,'carton_width_cm'=>30,'carton_height_cm'=>30,'carton_gross_weight_kg'=>8],$date);
    if($density==='dense')$add($id,'restock_ref',['units_per_carton'=>4,'carton_length_cm'=>45,'carton_width_cm'=>30,'carton_height_cm'=>30],$date);
   }
  }
  if($type===1||$type===3){
   $cycles=$density==='dense'?10:1;
   for($k=0;$k<$cycles;$k++)$add($id,'parameter_master',['values'=>['net_weight_kg'=>2+$k/100],'sources'=>['net_weight_kg'=>['source'=>'shared_edit','actor_id'=>$u->id,'updated_at'=>$now]]],$now);
  }
  $expected[$id]=true;
  if(count($records)>1000){DB::table('product_parameter_submissions')->insert($records);$records=[];}
 }
 if($records)DB::table('product_parameter_submissions')->insert($records);
 }
 $ids=Product::orderBy('sku')->pluck('id')->all();
 $expected=[];foreach($ids as $i=>$id)$expected[$id]=$i%4!==0;
 $expectedHistory=$density==='dense'?array_sum(array_map(fn($i)=>match($i%4){0=>0,1=>50,2=>40,3=>10},range(0,$count-1))):array_sum(array_map(fn($i)=>match($i%4){0=>0,1=>2,2=>1,3=>1},range(0,$count-1)));
 ensure(DB::table('product_parameter_submissions')->count()===$expectedHistory,'wrong fixture history count');

 $filled=count(array_filter($expected));$missing=$count-$filled;
 if($run==='optimized'){
  $exact=[];$fast=[];
  foreach(array_chunk($ids,100) as $chunk)foreach($master->forProductIds($chunk) as $id=>$row)$exact[$id]=$master->isFilled($row);
  foreach(array_chunk($ids,1000) as $chunk)$fast+=$master->filledForProductIds($chunk);
  ksort($expected);ksort($exact);ksort($fast);ensure($exact===$expected&&$fast===$exact,'per-SKU status mismatch');
  echo json_encode(['equivalence'=>'PASS','density'=>$density,'sku'=>$count,'checked'=>count($exact)]),PHP_EOL;
 }

 $history=DB::table('product_parameter_submissions')->count();
 echo json_encode(['phase'=>$run,'density'=>$density,'sku'=>$count,'history'=>$history,'expected_filled'=>$filled]),PHP_EOL;flush();
 $un=listing(['status'=>'unfilled']);ensure($un['page']['total']===$missing,'unfilled mismatch');
 $fi=listing(['status'=>'filled']);ensure($fi['page']['total']===$filled,'filled mismatch');
 $target=$ids[1];$last=0;
 sample('default',fn()=>ensure(listing()['page']['total']===$count,'default mismatch'),$n);
 sample('filled',fn()=>ensure(listing(['status'=>'filled'])['page']['total']===$filled,'filled mismatch'),$n);
 sample('unfilled',fn()=>ensure(listing(['status'=>'unfilled'])['page']['total']===$missing,'unfilled mismatch'),$n);
 sample('filtered_page2',fn()=>ensure(listing(['status'=>'filled','page'=>2])['page']['current_page']===2,'page mismatch'),$n);
 sample('save_refresh',function()use($target,$master,$controller,&$last,$filled){
  $row=$master->forProductIds([$target])[$target];
  $request=req('/products/parameter-master/'.$target,['revision'=>$row['revision'],'patch'=>['net_weight_kg'=>3+(++$last)/100]],'POST');
  ensure($controller->store($request,$target,$master)->getStatusCode()===200,'save failed');
  ensure(listing(['status'=>'filled'])['page']['total']===$filled,'refresh mismatch');
 },$n);
 sample('overview',fn()=>ensure(overview()['design_missing']===$missing,'overview mismatch'),$n);
}
