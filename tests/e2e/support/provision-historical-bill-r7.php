<?php
declare(strict_types=1);
require __DIR__.'/../../../vendor/autoload.php';
$app=require __DIR__.'/../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
use App\Modules\Identity\Infrastructure\Models\{User,Role,Permission};
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Orders\Infrastructure\Models\Order;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
$root=realpath((string)getenv('BYL_E2E_RUN_ROOT'));
$db=realpath((string)config('database.connections.sqlite.database'));
if(!$root||!$db||!str_starts_with($db,$root.'/database/')||!app()->environment('testing')||config('database.default')!=='sqlite'||getenv('BYL_E2E_DISPOSABLE')!=='true'||config('erp_local.admin_bypass.enabled'))throw new RuntimeException('disposable R7 only');
$actor=User::query()->where('name','E2E Logistics Operator')->firstOrFail();
if(in_array('--verify',$argv,true)){
    $parent=Order::query()->where('internal_order_number','C77001-007')->firstOrFail();
    if($parent->costEntries()->where('cost_type','last_mile_cost')->where('amount',30)->where('provenance','provider_import')->count()!==1)throw new RuntimeException('root actual cost mismatch');
    if(DB::table('order_cost_entries')->count()!==1)throw new RuntimeException('duplicate or extra order cost');
    if(DB::table('shipment_carrier_billing')->where('data_source','warehouse_bill_bridge:domestic-b007')->count()!==2)throw new RuntimeException('child evidence mismatch');
    if(DB::table('audit_records')->where('action','finance.monthly_shipment_actual.applied')->where('actor_id',$actor->id)->count()!==1)throw new RuntimeException('finance employee audit mismatch');
    $before=json_decode(file_get_contents($root.'/shipment-before.json'),true,512,JSON_THROW_ON_ERROR);
    $after=DB::table('shipments')->orderBy('id')->get(['id','order_id','warehouse_id','tracking_number','shipment_status'])->map(fn($r)=>(array)$r)->all();
    if($before!==$after)throw new RuntimeException('shipment state changed');
    echo "R7_BROWSER_DB_READBACK_PASS\n";exit;
}
$role=Role::query()->where('key','e2e_logistics_operator')->firstOrFail();
foreach(['inventory.view','inventory.warehouses.manage','analysis.view','accounting.view','orders.view'] as $key)$role->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['key'=>$key],['label'=>$key])->id]);
$w=Warehouse::query()->where('code','FACTORY')->firstOrFail();
$parent=Order::query()->create(['internal_order_number'=>'C77001-007','erp_order_id'=>'007-0901-c77001','source_type'=>'manual','order_kind'=>'customer','order_date'=>'2026-09-01','order_status'=>'shipped','currency'=>'USD']);
$parent->financials()->create(['currency'=>'USD']);
$childIds=[];
foreach(['A','B'] as $suffix){
 $child=Order::query()->create(['internal_order_number'=>'FULF-R7-'.$suffix,'erp_order_id'=>$parent->erp_order_id.$suffix,'fulfillment_parent_id'=>$parent->id,'fulfillment_suffix'=>$suffix,'fulfillment_role'=>'original','source_type'=>'manual_other','order_kind'=>'fulfillment_derived','order_date'=>'2026-09-01','order_status'=>'shipped','currency'=>'USD']);
 $child->shipment()->create(['warehouse_id'=>$w->id,'shipment_status'=>'shipped','tracking_number'=>'R7-TRACK-'.$suffix,'shipped_at'=>'2026-09-02']);
 $child->items()->create(['product_summary'=>'R7 fixture','sku'=>'R7-'.$suffix,'quantity'=>1,'unit_price'=>10,'line_revenue'=>10]);
 $childIds[]=$child->id;
}
app(\App\Modules\Finance\Application\FxReferenceSettingsService::class)->save(['USD'=>7.5],['USD'=>false],$actor->id);
$book=new Spreadsheet;$book->removeSheetByIndex(0);
foreach(['万宇运通'=>['速达','A',75],'纬狮'=>['纬狮','B',150]] as $name=>[$carrier,$suffix,$fee]){
 $sheet=$book->createSheet();$sheet->setTitle($name);
 $cells=['A1'=>'9月份账单','A2'=>'发货日期','C2'=>'订单号','E2'=>'部门','G2'=>'出货数量','H2'=>'货代名称','I2'=>'走货渠道','J2'=>'单据编号','K2'=>'追踪单号','L2'=>'计费重','M2'=>'金额','A3'=>'2026-09-02','C3'=>'C77001-007','E3'=>'B站007','G3'=>1,'H3'=>$carrier,'I3'=>'小包','J3'=>'R7-DOC-'.$suffix,'K3'=>'R7-TRACK-'.$suffix,'L3'=>1,'M3'=>$fee,'M4'=>$fee];
 foreach($cells as $k=>$v)$sheet->setCellValue($k,$v);
}
$book->createSheet()->setTitle('跨越')->setCellValue('A1','纳入月份：2026-09');
$file=$root.'/r7.xlsx';(new Xlsx($book))->save($file);$book->disconnectWorksheets();
app(\App\Modules\Inventory\Infrastructure\WarehouseCost\WarehouseBillImportService::class)->apply($file,$w,$actor,'domestic-b007');
file_put_contents($root.'/shipment-before.json',json_encode(DB::table('shipments')->orderBy('id')->get(['id','order_id','warehouse_id','tracking_number','shipment_status'])->map(fn($r)=>(array)$r)->all(),JSON_THROW_ON_ERROR));
file_put_contents($root.'/r7-ids.json',json_encode(['root'=>$parent->id,'children'=>$childIds],JSON_THROW_ON_ERROR));
echo "R7_BROWSER_FIXTURES_READY\n";
