<?php
/** Standalone disposable MySQL regression. Never run on a live database. */
use App\Modules\Products\Application\SharedProductParameters;
use App\Modules\Products\Application\ProductService;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Identity\Infrastructure\Models\Role;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

require __DIR__.'/../../../vendor/autoload.php';
$app=require __DIR__.'/../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if(!app()->environment('testing')||DB::getDriverName()!=='mysql'||DB::connection()->getDatabaseName()!=='erp_parameter_v2_test'||!str_contains(DB::selectOne('SELECT @@datadir AS d')->d,'erp-parameter-v2-mysql.'))throw new RuntimeException('Unsafe database');
function ensure($ok,$msg){if(!$ok)throw new RuntimeException($msg);}
function row($id){return app(SharedProductParameters::class)->forProductIds([$id])[$id];}
function actor($id){$u=User::findOrFail($id);Auth::setUser($u);return $u;}
if(($argv[1]??'')==='worker'){
    $mode=$argv[2];$id=(int)$argv[3];$u=actor((int)$argv[4]);$token=$argv[5];$master=app(SharedProductParameters::class);
    if($mode==='import'){
        $file=$argv[6];
        $svc=app(ProductService::class);
        $candidates=$svc->preview($file)['candidates'];
        ensure(count($candidates)===1,'wrong preview count');
        echo "READY\n";flush();
        $svc->confirm($candidates);
        echo "IMPORT_FINISHED\n";
    }else{
        echo "READY\n";flush();
        try{$master->save($id,$token,['net_weight_kg'=>99],$u);throw new RuntimeException('Stale write accepted');}
        catch(ValidationException $e){ensure(isset($e->errors()['revision']),'unexpected error');echo "STALE_REJECTED\n";}
    }
    exit;
}
$tag=bin2hex(random_bytes(5));
$u=User::factory()->create(['is_active'=>true]);
$role=Role::create(['key'=>'locktest-'.$tag,'label'=>'Lock test']);
foreach(['products.view','products.operate','products.design.operate'] as $key)$role->permissions()->firstOrCreate(['key'=>$key],['label'=>$key]);
$u->roles()->attach($role);
$u=actor($u->id);
$p=Product::create(['sku'=>'MYSQL-LOCK-'.$tag,'name'=>'Lock fixture','source_type'=>'manual','weight_kg'=>1.0]);
$master=app(SharedProductParameters::class);
function compete($mode,$p,$u,$token,$write,$file=''){
    DB::beginTransaction();
    $proc=null;$pipes=[];
    try{
        Product::query()->whereKey($p->id)->lockForUpdate()->firstOrFail();
        $proc=proc_open([PHP_BINARY,__FILE__,'worker',$mode,(string)$p->id,(string)$u->id,$token,$file],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        ensure(is_resource($proc),'worker not started');fclose($pipes[0]);stream_set_timeout($pipes[1],15);
        ensure(trim((string)fgets($pipes[1]))==='READY','worker readiness failed');
        // Wait for the worker to reach a real InnoDB lock wait; not a timing-only assertion.
        $waiting=false;
        for($i=0;$i<100;$i++){
            $n=DB::selectOne('SELECT COUNT(*) AS n FROM performance_schema.data_lock_waits')->n;
            if($n>0){$waiting=true;break;}usleep(50000);
        }
        ensure($waiting,'worker did not wait for an InnoDB lock');
        // The performance_schema read is not a consistent read of product data.
        $write();
        DB::commit();
        $out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$code=proc_close($proc);$proc=null;
        ensure($code===0,'worker failed: '.$err.' '.$out);
        ensure(str_contains($out,$mode==='import'?'IMPORT_FINISHED':'STALE_REJECTED'),'unexpected worker result: '.$out);
        echo strtoupper($mode)."_REAL_INNODB_LOCK_WAIT_PASS\n";
    }finally{
        while(DB::transactionLevel()>0)DB::rollBack();
        if(is_resource($proc)){proc_terminate($proc);foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);proc_close($proc);}
    }
}
$old=row($p->id)['revision'];
compete('save',$p,$u,$old,fn()=>$master->save($p->id,$old,['net_weight_kg'=>2],$u));
ensure(row($p->id)['values']['net_weight_kg']===2.0,'winner overwritten');
ensure(DB::table('product_parameter_submissions')->where('product_id',$p->id)->where('status','parameter_master')->count()===1,'stale writer left revision');
$file=tempnam(sys_get_temp_dir(),'erp-v2-lock-csv-');
try{
    $f=fopen($file,'w');
    fputcsv($f,['ID','Type','SKU','GTIN, UPC, EAN, or ISBN','Name','Weight (kg)','Sale price','Regular price','Published']);
    fputcsv($f,[898989,'simple',$p->sku,'','CSV imported',3,10,12,1]);fclose($f);
    $old=row($p->id)['revision'];
    compete('import',$p,$u,$old,fn()=>$master->saveOperatorPatch($p->id,$old,['weight_kg'=>null],$u),$file);
    ensure($p->fresh()->weight_kg===null,'CSV restored cleared weight');
    ensure($p->fresh()->name==='CSV imported','CSV did not update non-parameter fields');
    ensure(row($p->id)['sources']['weight_kg']['source']==='shared_edit','clear provenance lost');
    echo "MYSQL_CONCURRENT_CLEAR_AND_IMPORT_PASS\n";
}finally{unlink($file);}
echo "ALL_MYSQL_LOCK_TESTS_PASS\n";
