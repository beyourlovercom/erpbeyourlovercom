<?php
declare(strict_types=1);
require __DIR__.'/../../../vendor/autoload.php';
$app=require __DIR__.'/../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Modules\Finance\Application\{BillingManagerArchive,HistoricalBillManagementObservation};
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
$root=realpath((string)getenv('BYL_E2E_RUN_ROOT'));
$db=realpath((string)config('database.connections.sqlite.database'));
if(!$root||!$db||!str_starts_with($db,$root.'/database/')||!app()->environment('testing')
 ||config('database.default')!=='sqlite'||getenv('BYL_E2E_DISPOSABLE')!=='true'||config('erp_local.admin_bypass.enabled'))throw new RuntimeException('disposable bill UAT required');
config(['filesystems.disks.billing_originals.root'=>$root.'/historical-observation-fixtures']);
$archive=app(BillingManagerArchive::class);
$w=Warehouse::query()->where('code','US-NY')->sole();
$operator=User::query()->where('name','E2E Logistics Operator')->firstOrFail();
$rows=[];
foreach(range(2,10) as $i){
 $month=sprintf('2026-%02d',$i);
 $f=$root.'/historic-observation-'.$i.'.csv';
 file_put_contents($f,"fee,amount\nshipping,$i\n");
 $r=$archive->upload($w,$month,new UploadedFile($f,'fixture.csv','text/csv',null,true),['request_id'=>(string)Str::uuid(),'generation'=>0,'currency'=>'USD'],$operator);
 $v=$archive->current($w->id,$month);
 $rows[$month]=['version_id'=>(int)$v->id,'sha256'=>$v->sha256,'period_from'=>$i===2?'2026-01-01':$month.'-01','period_to'=>$month.'-28',
 'customer_shipping'=>320000+$i*10000,'customer_operation'=>11000,'kol_shipping'=>65000,'kol_operation'=>11000,'storage'=>25000,
 'other'=>3000,'invoice_total'=>435000+$i*10000,'default_rows'=>1,'default_usd'=>2500];
}
app(HistoricalBillManagementObservation::class)->recordOwnerApprovedBatch($w,2026,$rows,'BROWSER-OBS-FIXTURE-001');
echo $w->id;
