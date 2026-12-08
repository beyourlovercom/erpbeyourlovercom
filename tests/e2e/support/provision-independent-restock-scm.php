<?php

use App\Modules\Logistics\Application\Restock\TrackingSkuMatcher;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../../vendor/autoload.php';
$app=require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$root=realpath((string)getenv('BYL_E2E_RUN_ROOT'));
$db=realpath((string)getenv('DB_DATABASE'));
if (!$app->environment('testing') || DB::getDriverName()!=='sqlite' || !$root || !$db || !str_starts_with($db,$root.DIRECTORY_SEPARATOR) || realpath(DB::connection()->getDatabaseName())!==$db || getenv('BYL_E2E_DISPOSABLE')!=='true') throw new RuntimeException('Unsafe E2E fixture environment.');
$id='11111111-2222-4333-8444-555555555555';
$actor=DB::table('users')->where('email','admin@local.test')->value('id');
$items=[];
foreach (['UAT-RESTOCK-414A'=>204,'UAT-RESTOCK-PINK'=>120,'UAT-RESTOCK-GREEN'=>120] as $sku=>$qty) {
    $items[]=['row'=>count($items)+2,'name'=>$sku,'qty'=>$qty,'boxes'=>null];
}
$warehouse=DB::table('warehouses')->where('slug','uat-restock')->value('id');
foreach(['UAT-RESTOCK-414A'=>200,'UAT-RESTOCK-PINK'=>100,'UAT-RESTOCK-GREEN'=>150] as $sku=>$qty){
    $product=DB::table('products')->where('sku',$sku)->value('id');
    \App\Modules\Inventory\Infrastructure\Models\WarehouseInventory::create(['warehouse_id'=>$warehouse,'product_id'=>$product,'quantity_on_hand'=>0,'quantity_reserved'=>0,'expected_restock_qty'=>$qty]);
}
$raw=['row'=>2,'ship'=>now()->toDateString(),'warehouse'=>'UAT Restock Warehouse','channelRaw'=>'海运','tracking'=>'UAT-RESTOCK-TRACK-001','arrived'=>'','remark'=>'','items'=>$items,'qty'=>444,'boxes'=>27,'country'=>'US','site'=>'TEST','department'=>'TEST'];
$import=DB::table('scm_tracking_imports')->insertGetId(['sha256'=>hash('sha256',$id),'filename'=>'synthetic-fixture.xlsx','uploaded_by'=>$actor,'original_base64'=>'','snapshot'=>'[]','created_at'=>now(),'updated_at'=>now()]);
DB::table('scm_tracking_batches')->insert(['id'=>$id,'import_id'=>$import,'evidence'=>json_encode($raw,JSON_THROW_ON_ERROR),'created_at'=>now(),'updated_at'=>now()]);
app(TrackingSkuMatcher::class)->refresh();
