<?php
declare(strict_types=1);
use App\Models\User;
use App\Modules\Finance\Application\BillingManagerArchive;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\{Artisan,DB,Storage,Http};
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

$root=(string)getenv('BM_UAT_ROOT');
$socket=(string)getenv('DB_SOCKET');
$db=(string)getenv('DB_DATABASE');
if(getenv('APP_ENV')!=='testing'||getenv('DB_CONNECTION')!=='mysql'||getenv('DB_URL')!==''||getenv('ERP_LOCAL_ADMIN_BYPASS')!=='false'||!preg_match('~^/(?:private/)?tmp/byl-bm-mysql\.[a-zA-Z0-9]+$~D',$root)||$socket!==$root.'/mysql.sock'||!in_array($db,['bm_core_test','bm_core_restore'],true)||!is_dir($root)||is_link($root))exit(90);
require dirname(__DIR__,3).'/vendor/autoload.php';
$app=require dirname(__DIR__,3).'/bootstrap/app.php';
$app->useStoragePath($root.'/runtime');
$app->make(Kernel::class)->bootstrap();
if(!$app->environment('testing')||$app->configurationIsCached()||config('database.default')!=='mysql'||DB::selectOne('SELECT DATABASE() AS db')->db!==$db||DB::selectOne('SELECT @@port AS p')->p!=0||DB::selectOne('SELECT @@socket AS s')->s!==$socket)exit(91);
config(['billing_manager.enabled'=>true,'filesystems.disks.billing_originals.root'=>$root.($db==='bm_core_restore'?'/restored':'/originals')]);
Http::preventStrayRequests();
function must(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);}
function upload(Warehouse $w,User $u,int $gen,string $text,string $token):array{
    $p=tempnam(getenv('BM_UAT_ROOT'),'original-');file_put_contents($p,"fee,amount\nshipping,".$text."\n");
    try{return app(BillingManagerArchive::class)->upload($w,'2026-11',new UploadedFile($p,'invoice.csv','text/csv',null,true),['generation'=>$gen,'request_id'=>$token,'currency'=>'USD','declared_amount'=>$text],$u);}
    finally{unlink($p);}
}
function legacy():array{
    $out=[];foreach(['shipment_carrier_billing','warehouse_bill_import_batches','warehouse_cost_entries','logistics_cost_snapshots'] as $t)$out[$t]=DB::table($t)->orderBy('id')->get()->map(fn($r)=>(array)$r)->all();return $out;
}
function evidence():array{
    $slot=DB::table('warehouse_monthly_bills')->sole();$versions=DB::table('warehouse_monthly_bill_versions')->orderBy('id')->get();
    foreach($versions as $v)app(BillingManagerArchive::class)->verify($v);
    return ['slot'=>(array)$slot,'versions'=>$versions->map(fn($v)=>(array)$v)->all(),'legacy'=>legacy()];
}
if(($argv[1]??'')==='verify'){
    $actual=evidence();must($actual===json_decode(file_get_contents($root.'/expected.json'),true,512,JSON_THROW_ON_ERROR),'RESTORE_MISMATCH');
    echo "RESTORED_DATABASE_AND_ALL_ORIGINAL_SHA256=PASS\n";exit;
}
if(($argv[1]??'')==='worker'){
    [,$mode,$action,$barrier,$idx,$wid,$uid,$gen,$version,$token]=$argv;
    must(str_starts_with($barrier,$root.'/race-')&&is_dir($barrier),'BARRIER');
    $w=Warehouse::findOrFail((int)$wid);$u=User::findOrFail((int)$uid);
    file_put_contents($barrier.'/ready-'.$idx,'1');$deadline=microtime(true)+20;
    while(!file_exists($barrier.'/go')){must(microtime(true)<$deadline,'TIMEOUT');usleep(10000);}
    try{
        $result=$action==='approve'?(function()use($w,$u,$gen,$version){app(BillingManagerArchive::class)->approve($w,'2026-11',(int)$version,(int)$gen,$u);return ['approved'=>true];})():upload($w,$u,(int)$gen,$action==='same'?'30':(string)(40+(int)$idx+100*(int)$gen),$token);
        echo json_encode(['status'=>200,'data'=>$result],JSON_THROW_ON_ERROR);
    }catch(HttpExceptionInterface $e){echo json_encode(['status'=>$e->getStatusCode()],JSON_THROW_ON_ERROR);}
    exit;
}
must($db==='bm_core_test','FRESH_DB');
Artisan::call('migrate',['--force'=>true]);
must(DB::table('warehouse_monthly_bills')->count()===0,'FRESH_TABLE');
$w=Warehouse::firstOrCreate(['code'=>'FACTORY'],['name'=>'Synthetic Factory','slug'=>'factory','country_code'=>'CN','type'=>'overseas','is_active'=>true]);
$u=User::factory()->create(['is_active'=>true]);$f=User::factory()->create(['is_active'=>true]);
$bid=DB::table('warehouse_bill_import_batches')->insertGetId(['provider'=>'domestic-b007','warehouse_id'=>$w->id,'original_filename'=>'legacy-fixture.xlsx','source_checksum'=>str_repeat('a',64),'parser_version'=>'test','plan_checksum'=>str_repeat('b',64),'status'=>'applied','invoice_date'=>'2026-10-01','currency'=>'CNY','invoice_total'=>100,'shipping_total'=>100,'total_rows'=>1]);
DB::table('warehouse_cost_entries')->insert(['warehouse_id'=>$w->id,'cost_month'=>'2026-10-01','category'=>'shipping','amount'=>100,'currency'=>'CNY','source_type'=>'warehouse_bill_import','source_reference'=>'warehouse-bill:'.$bid.':2026-10:shipping']);
DB::table('logistics_cost_snapshots')->insert(['month'=>'2026-10','source'=>'bill','state'=>'published','checksum'=>str_repeat('c',64),'payload'=>'{}','actor_id'=>$f->id]);
$before=legacy();
function race(array $actions,Warehouse $w,User $u,User $f,int $gen,int $version=0,bool $same=false):array{
    $dir=getenv('BM_UAT_ROOT').'/race-'.bin2hex(random_bytes(6));mkdir($dir,0700);$jobs=[];$shared=(string)Str::uuid();
    try{
        foreach($actions as $i=>$action){
            $job=new Process([PHP_BINARY,__FILE__,'worker',$action,$dir,(string)$i,(string)$w->id,(string)($action==='approve'?$f->id:$u->id),(string)$gen,(string)$version,$same?$shared:(string)Str::uuid()]);
            $job->setTimeout(45);$job->start();$jobs[]=$job;
        }
        $deadline=microtime(true)+20;
        while(!file_exists($dir.'/ready-0')||!file_exists($dir.'/ready-1')){must(microtime(true)<$deadline,'WORKER_NOT_READY');foreach($jobs as $j)must($j->isRunning(),'EARLY_EXIT '.$j->getErrorOutput());usleep(10000);}
        file_put_contents($dir.'/go','1');$out=[];
        foreach($jobs as $j){$j->wait();must($j->isSuccessful(),'WORKER_FAILED '.$j->getErrorOutput().$j->getOutput());$out[]=json_decode($j->getOutput(),true,512,JSON_THROW_ON_ERROR);}
        return $out;
    }finally{foreach($jobs as $j)if($j->isRunning())$j->stop(1);}
}
$r=race(['upload','upload'],$w,$u,$f,0);$s=array_column($r,'status');sort($s);must($s===[200,409],'FIRST_UPLOAD_RACE');must(DB::table('warehouse_monthly_bills')->count()===1&&DB::table('warehouse_monthly_bill_versions')->count()===1,'UNIQUE_SLOT');
echo "CONCURRENT_FIRST_UPLOAD=PASS\n";
$r=race(['same','same'],$w,$u,$f,1,0,true);must(array_column($r,'status')===[200,200]&&$r[0]['data']['id']===$r[1]['data']['id']&&DB::table('warehouse_monthly_bill_versions')->count()===2,'REPLAY_RACE');$v=(int)$r[0]['data']['id'];
echo "CONCURRENT_IDEMPOTENT_REPLAY=PASS\n";
$r=race(['approve','approve'],$w,$u,$f,2,$v);must(array_column($r,'status')===[200,200]&&DB::table('warehouse_monthly_bill_versions')->whereNotNull('approved_at')->count()===1,'APPROVAL_RACE');
echo "CONCURRENT_APPROVAL=PASS\n";
// Use a new payload distinct from both possible first-upload variants.
$r=race(['approve','upload'],$w,$u,$f,2,$v);must($r[1]['status']===200&&in_array($r[0]['status'],[200,409],true),'APPROVE_REPLACE_RACE');
$slot=DB::table('warehouse_monthly_bills')->sole();$current=DB::table('warehouse_monthly_bill_versions')->where('id',$slot->current_version_id)->sole();
must((int)$slot->generation===3&&$current->approved_at===null&&DB::table('warehouse_monthly_bill_versions')->count()===3,'CURRENT_PENDING');
echo "CONCURRENT_APPROVE_REPLACE=PASS\n";
$e=evidence();must($e['legacy']===$before,'LEGACY_MUTATION');file_put_contents($root.'/expected.json',json_encode($e,JSON_THROW_ON_ERROR));
echo "LEDGER_ISOLATION=PASS\n";
