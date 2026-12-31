<?php

declare(strict_types=1);

use App\Models\Permission;
use App\Models\User;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Logistics\Application\OverseaWarehouseQueueQuery;
use App\Modules\Logistics\Infrastructure\Models\Carrier;
use App\Modules\Logistics\Infrastructure\Models\OverseaWarehouseReview;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Products\Infrastructure\Models\Product;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

$repo = realpath(dirname(__DIR__, 3));
$root = realpath((string) getenv('BYL_E2E_RUN_ROOT'));
$db = realpath((string) getenv('DB_DATABASE'));
if (! $root || ! $db || ! $repo || ! str_starts_with(basename($root), 'byl-erp-e2e-')
    || $root === $repo || str_starts_with($root, $repo.DIRECTORY_SEPARATOR)
    || is_link((string) getenv('BYL_E2E_RUN_ROOT')) || is_link((string) getenv('DB_DATABASE'))
    || (fileperms($root) & 0077) !== 0
    || $db !== $root.'/database/e2e.sqlite' || getenv('APP_ENV') !== 'testing'
    || getenv('BYL_E2E_DISPOSABLE') !== 'true' || getenv('DB_CONNECTION') !== 'sqlite'
    || getenv('ERP_LOCAL_ADMIN_BYPASS') !== 'false') {
    throw new RuntimeException('Disposable database required');
}
require $repo.'/vendor/autoload.php';
$app = require $repo.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing') || config('database.default') !== 'sqlite'
    || realpath((string) config('database.connections.sqlite.database')) !== $db
    || $app->configurationIsCached() || $app->routesAreCached()
    || config('shipout.production_retry_enabled') || config('shipout.production_dispatch_enabled')) {
    throw new RuntimeException('Effective runtime not isolated');
}
$runId = preg_replace('/[^a-z0-9]/i', '', (string) getenv('BYL_E2E_RUN_ID'));
$actor = User::query()->where('email', 'logistics-operator-'.$runId.'@byl-e2e.invalid')->firstOrFail();
$actor->roles()->firstOrFail()->permissions()->syncWithoutDetaching([
    Permission::query()->firstOrCreate(['key' => 'orders.view'], ['label' => 'orders.view'])->id,
]);
if (!in_array('--verify',$argv,true)) {
$viewer = User::query()->where('email','unauthorized-'.$runId.'@byl-e2e.invalid')->firstOrFail();
$role = \App\Models\Role::query()->create(['key'=>'e2e_amazon_viewer','label'=>'E2E Amazon Viewer']);
foreach (['dashboard.view','logistics.view','orders.view'] as $key) $role->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['key'=>$key],['label'=>$key])->id]);
$viewer->roles()->syncWithoutDetaching([$role->id]);
}
if (in_array('--verify',$argv,true)) {
    $o=Order::query()->where('erp_order_id','E2E-AMZ-MANUAL')->sole();
    if ($o->shipment?->shipment_status !== 'pending' || $o->shipment?->tracking_number !== null
        || DB::table('inventory_reservations')->where('order_id',$o->id)->exists()
        || DB::table('shipout_dispatch_attempts')->where('order_id',$o->id)->exists()) throw new RuntimeException('Intercepted browser fixture unexpectedly changed');
    echo "AMAZON_BROWSER_DB_UNCHANGED_PASS\n"; exit;
}
$carrier=Carrier::query()->firstOrCreate(['name'=>'USPS'],['name_en'=>'USPS','is_active'=>true]);
$service=$carrier->services()->firstOrCreate(['service_key'=>'priority'],['service_value'=>'Priority','name_en'=>'Priority','is_active'=>true,'sort_order'=>1]);
$carrier->update(['default_service_id'=>$service->id]);
$warehouse=Warehouse::query()->where('code','US-AMZ')->firstOrFail();
$product=Product::query()->create(['sku'=>'E2E-AMZ-SKU','name'=>'Synthetic Amazon Item','source_type'=>'manual','product_type'=>'simple','is_active'=>true]);
$o=Order::query()->create(['internal_order_number'=>'E2E-AMZ-MANUAL','erp_order_id'=>'E2E-AMZ-MANUAL','source_type'=>'manual_other','order_kind'=>'customer','order_date'=>now()->toDateString(),'order_status'=>'pending_shipment','currency'=>'USD','owner_id'=>$actor->id]);
$o->address()->create(['recipient_name'=>'Synthetic Amazon','country'=>'US','province_state'=>'CA','city'=>'Test City','address_line_1'=>'100 Synthetic Road','postal_code'=>'90210','phone'=>'5550199']);
$o->items()->create(['product_id'=>$product->id,'sku'=>$product->sku,'product_summary'=>$product->name,'quantity'=>1,'unit_price'=>'1.00','line_revenue'=>'1.00']);
$o->shipment()->create(['warehouse_id'=>$warehouse->id,'shipment_status'=>'pending','warehouse_selection_source'=>'manual','carrier'=>'USPS','service'=>'Priority']);
OverseaWarehouseReview::query()->create(['order_id'=>$o->id,'submitted_warehouse_id'=>$warehouse->id,'reviewed_warehouse_id'=>$warehouse->id,'status'=>'approved','reviewed_by'=>$actor->id,'reviewed_at'=>now()]);
echo "AMAZON_BROWSER_FIXTURE_PASS\n";
