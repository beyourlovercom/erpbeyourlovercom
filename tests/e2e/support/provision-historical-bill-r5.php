<?php
declare(strict_types=1);
require __DIR__.'/../../../vendor/autoload.php';
$app=require __DIR__.'/../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
use App\Modules\Identity\Infrastructure\Models\Permission;
use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Orders\Infrastructure\Models\Order;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
$root=realpath((string)getenv('BYL_E2E_RUN_ROOT'));
$db=realpath((string)config('database.connections.sqlite.database'));
if(!$root||!$db||!str_starts_with($db,$root.'/database/')||!app()->environment('testing')||config('database.default')!=='sqlite'||getenv('BYL_E2E_DISPOSABLE')!=='true'||config('erp_local.admin_bypass.enabled'))throw new RuntimeException('disposable bill UAT required');
$actor=User::query()->where('name','E2E Logistics Operator')->firstOrFail();
if(in_array('--verify',$argv,true)){
    try{
    $orders=Order::query()->whereIn('internal_order_number',['C55001-007','C55002-007'])->get();
    if($orders->count()!==2||DB::table('order_cost_entries')->whereIn('order_id',$orders->pluck('id'))->where('provenance','provider_import')->count()!==2)throw new RuntimeException('historical bill browser posting mismatch');
    if(DB::table('warehouse_bill_import_batches')->where('provider','domestic-b007')->where('applied_by',$actor->id)->count()!==2)throw new RuntimeException('batch import actor mismatch');
    if(DB::table('audit_records')->where('action','finance.historical_warehouse_bill_materialization.applied')->count()!==2)throw new RuntimeException('historical bill audit mismatch');
    if(DB::table('shipment_carrier_billing')->where('data_source','warehouse_bill_bridge:domestic-b007')->count()!==1)throw new RuntimeException('exact shipment bridge mismatch');
    $monthly=Order::query()->where('internal_order_number','C55003-007')->firstOrFail();
    if(DB::table('order_cost_entries')->where('order_id',$monthly->id)->where('cost_type','last_mile_cost')->where('provenance','provider_import')->where('status','confirmed')->where('amount',10)->count()!==1)throw new RuntimeException('monthly shipment order cost mismatch');
    if(DB::table('audit_records')->where('action','finance.actual_last_mile_materialization.applied')->count()!==1)throw new RuntimeException('monthly cost audit missing');

    $before=json_decode(file_get_contents($root.'/shipment-before.json'),true,512,JSON_THROW_ON_ERROR);
    $after=DB::table('shipments')->orderBy('id')->get(['id','order_id','warehouse_id','tracking_number','shipment_status'])->map(fn($r)=>(array)$r)->all();
    if($before!==$after)throw new RuntimeException('shipment identities or state mutated');
    echo "R5_BROWSER_DB_READBACK_PASS\n";exit(0);
    }catch(Throwable $e){fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1);}
}
$role=Role::query()->where('key','e2e_logistics_operator')->firstOrFail();
foreach(['inventory.view','inventory.warehouses.manage','analysis.view','accounting.view','orders.view'] as $key)$role->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['key'=>$key],['label'=>$key])->id]);
$w=Warehouse::query()->where('code','FACTORY')->firstOrFail();
foreach([55001,55002,55003,55004] as $n){
    $kind=$n===55004?'kol_fulfillment':'customer';
    $order=Order::query()->create(['internal_order_number'=>'C'.$n.'-007','erp_order_id'=>'007-0901-c'.$n,'source_type'=>'manual','order_kind'=>$kind,'order_date'=>'2026-09-01','order_status'=>$n>=55003?'shipped':'pending_shipment','currency'=>'USD']);
    $order->financials()->create(['currency'=>'USD']);
    if($n>=55003)$order->shipment()->create(['warehouse_id'=>$w->id,'shipment_status'=>'shipped','tracking_number'=>'TRACKR5'.$n]);
}
app(\App\Modules\Finance\Application\FxReferenceSettingsService::class)->save(['USD'=>7.5],['USD'=>false],$actor->id);
foreach([9=>[55001,55003],10=>[55002,55004]] as $month=>$nums){
    $book=new Spreadsheet;$book->removeSheetByIndex(0);
    foreach(['万宇运通'=>'速达','纬狮'=>'纬狮'] as $name=>$carrier){
        $n=array_shift($nums);$sheet=$book->createSheet();$sheet->setTitle($name);
        $cells=['A1'=>$month.'月份账单','A2'=>'发货日期','C2'=>'订单号','E2'=>'部门','G2'=>'出货数量','H2'=>'货代名称','I2'=>'走货渠道','J2'=>'单据编号','K2'=>'追踪单号','L2'=>'计费重','M2'=>'金额','A3'=>sprintf('2026-%02d-01',$month),'C3'=>'C'.$n.'-007','E3'=>'B站007','G3'=>1,'H3'=>$carrier,'I3'=>'小包','J3'=>'DOC'.$n,'K3'=>'TRACKR5'.$n,'L3'=>1,'M3'=>75,'M4'=>75];
        foreach($cells as $cell=>$value)$sheet->setCellValue($cell,$value);
    }
    $book->createSheet()->setTitle('跨越')->setCellValue('A1',sprintf('纳入月份：2026-%02d',$month));
    (new Xlsx($book))->save($root.'/bill-'.$month.'.xlsx');$book->disconnectWorksheets();
}
file_put_contents($root.'/shipment-before.json',json_encode(DB::table('shipments')->orderBy('id')->get(['id','order_id','warehouse_id','tracking_number','shipment_status'])->map(fn($r)=>(array)$r)->all(),JSON_THROW_ON_ERROR));
echo "R5_BROWSER_FIXTURES_READY\n";
