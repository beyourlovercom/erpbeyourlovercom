<?php
use App\Modules\Inventory\Application\RestockGapCases;
use App\Modules\Inventory\Application\IndependentRestock\RestockService;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Inventory\Infrastructure\Models\WarehouseInventory;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\Permission;
use Illuminate\Support\Facades\DB;
use Illuminate\Contracts\Console\Kernel;
require __DIR__.'/../../../vendor/autoload.php';
$app=require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$root=realpath((string)getenv('BYL_E2E_RUN_ROOT'));
$db=realpath((string)getenv('DB_DATABASE'));
if (!$app->environment('testing') || DB::getDriverName()!=='sqlite' || !$root || !$db || !str_starts_with($db,$root.DIRECTORY_SEPARATOR) || realpath(DB::connection()->getDatabaseName())!==$db || getenv('BYL_E2E_DISPOSABLE')!=='true') throw new RuntimeException('Unsafe E2E fixture environment.');
$w=Warehouse::query()->where('code','US-LA')->first()??Warehouse::create(['slug'=>'gap-la','code'=>'US-LA','name'=>'UAT MorePlus','country_code'=>'US','is_active'=>true]);
$w->update(['is_active'=>true,'replenishment_lead_time_days'=>50]);
$u=User::where('email','admin@local.test')->firstOrFail();
$mode=$argv[1]??'seed';
if($mode==='resolve'){
    $p=Product::where('sku','UAT-GAP-RESOLVED')->firstOrFail();
    WarehouseInventory::where('warehouse_id',$w->id)->where('product_id',$p->id)->update(['quantity_on_hand'=>600]);
    app(RestockGapCases::class)->refresh($w);
    exit;
}
if($mode==='report'){
    $rows=DB::table('inventory_restock_gap_cases')->join('products','products.id','=','inventory_restock_gap_cases.product_id')->where('products.sku','like','UAT-GAP-%')->get(['products.sku','state','reason','inventory_restock_gap_cases.id']);
    $notices=$u->notifications()->get()->filter(fn($n)=>($n->data['entity_type']??null)==='inventory_restock_gap_case');
    echo json_encode(['rows'=>$rows,'notifications'=>$notices->count(),'unread'=>$notices->whereNull('read_at')->count(),'stock'=>WarehouseInventory::query()->join('products','products.id','=','warehouse_inventory.product_id')->where('products.sku','like','UAT-GAP-%')->pluck('quantity_on_hand','sku')],JSON_THROW_ON_ERROR);
    exit;
}
$scopeManager=Role::create(['key'=>'uat_gap_scope_manager','label'=>'UAT Scope Manager']);
$scopeManager->permissions()->attach(Permission::firstOrCreate(['key'=>'inventory.warehouses.manage'],['label'=>'Manage warehouse'])->id);
$u->roles()->attach($scopeManager);
$view=Role::create(['key'=>'uat_gap_reader','label'=>'UAT Gap Reader']);
$view->permissions()->attach(Permission::where('key','inventory.view')->firstOrFail()->id);
User::where('email','restricted@example.test')->firstOrFail()->roles()->attach($view);
foreach(['RISK'=>60,'HEALTHY'=>600,'RESOLVED'=>60] as $suffix=>$qty){
    $p=Product::create(['sku'=>'UAT-GAP-'.$suffix,'name'=>'UAT Gap '.$suffix,'is_active'=>true]);
    if($suffix==='RISK'){$tag=\App\Modules\Products\Infrastructure\Models\ProductTag::firstOrCreate(['name'=>'UAT 爆款'],['color'=>'#267976','sequence'=>1,'is_active'=>true]);$p->tags()->attach($tag->id);}
    WarehouseInventory::create(['warehouse_id'=>$w->id,'product_id'=>$p->id,'quantity_on_hand'=>$qty,'quantity_reserved'=>0]);
    $o=DB::table('orders')->insertGetId(['internal_order_number'=>'UAT-GAP-ORDER-'.$suffix,'source_type'=>'woocommerce','order_kind'=>'customer','order_date'=>now()->toDateString(),'order_status'=>'shipped']);
    DB::table('order_items')->insert(['order_id'=>$o,'product_id'=>$p->id,'product_summary'=>'Fixture','sku'=>$p->sku,'quantity'=>360,'unit_price'=>1,'line_revenue'=>360]);
    DB::table('shipments')->insert(['order_id'=>$o,'warehouse_id'=>$w->id,'shipment_status'=>'shipped','carrier'=>'TEST','tracking_number'=>'UAT-GAP-'.$suffix,'shipped_at'=>now()]);
    if($suffix==='RESOLVED')continue;
    $input=['reference'=>'UAT-GAP-RESTOCK-'.$suffix,'warehouse_id'=>$w->id,'lines'=>[['product_id'=>$p->id,'requested_qty'=>300,'units_per_carton'=>1,'rounding'=>'up']],'cartons'=>[]];
    $svc=app(RestockService::class);
    $id=$svc->save($input,$u);
    $svc->save([...$input,'revision'=>0],$u,$id,'arrange');
    app(RestockGapCases::class)->setEta($w,'order:'.$id,now('Asia/Shanghai')->addDays(50)->toDateString(),$u);
}
app(RestockGapCases::class)->refresh($w);


if($mode==='seed-scope'){
    $factory=Warehouse::where('code','FACTORY')->firstOrFail();$factory->update(['is_active'=>true]);
    $fp=Product::create(['sku'=>'UAT-FACTORY-SCOPE','name'=>'Factory scope fixture','is_active'=>true]);
    WarehouseInventory::create(['warehouse_id'=>$factory->id,'product_id'=>$fp->id,'quantity_on_hand'=>10,'two_month_demand_override'=>60]);
    $multi=Product::create(['sku'=>'UAT-MULTI&SKU','name'=>'Composite SKU fixture','is_active'=>true]);
    WarehouseInventory::create(['warehouse_id'=>$factory->id,'product_id'=>$multi->id,'quantity_on_hand'=>0,'two_month_demand_override'=>60]);
    app(RestockGapCases::class)->refresh($factory);
}
