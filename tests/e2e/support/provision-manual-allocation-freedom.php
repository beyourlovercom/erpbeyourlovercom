<?php

declare(strict_types=1);

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Inventory\Infrastructure\Models\WarehouseInventory;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Products\Infrastructure\Models\Product;
use Illuminate\Contracts\Console\Kernel;

$repo = realpath(dirname(__DIR__, 3));
$root = realpath((string) getenv('BYL_E2E_RUN_ROOT'));
$db = realpath((string) getenv('DB_DATABASE'));
if (! $root || ! $db || ! str_starts_with($root, realpath(sys_get_temp_dir()).DIRECTORY_SEPARATOR.'byl-erp-e2e-')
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
    || $app->configurationIsCached() || $app->routesAreCached()) {
    throw new RuntimeException('Effective runtime not isolated');
}
$runId = preg_replace('/[^a-z0-9]/i', '', (string) getenv('BYL_E2E_RUN_ID'));
$actor = User::query()->where('email', 'logistics-operator-'.$runId.'@byl-e2e.invalid')->firstOrFail();
$role = $actor->roles()->firstOrFail();
foreach (['orders.view','orders.edit','products.view'] as $key) {
    $role->permissions()->syncWithoutDetaching([\App\Models\Permission::query()->firstOrCreate(['key'=>$key], ['label'=>$key])->id]);
}
$code = getenv('BYL_E2E_FREEDOM_WAREHOUSE') ?: 'US-NY';
if (! in_array($code, ['US-NY', 'CA'], true)) { throw new RuntimeException('Unsupported synthetic warehouse'); }
$warehouse = Warehouse::query()->where('code', $code)->firstOrFail();
if (in_array('--verify', $argv, true)) {
    $order = Order::query()->where('erp_order_id','E2E-FREEDOM-01')->firstOrFail();
    $items=$order->items()->get();
    $stock=WarehouseInventory::query()->where('warehouse_id',$warehouse->id)->firstOrFail();
    if ($order->fulfillmentAllocation?->status !== 'submitted'
        || $order->shipment?->warehouse_id !== $warehouse->id
        || $order->shipment?->shipment_status !== 'pending'
        || $items->pluck('sku')->sort()->values()->all() !== ['E2E-FREEDOM-GIFT','E2E-FREEDOM-REGULAR']
        || $items->whereNotNull('final_sku')->isNotEmpty()
        || $stock->quantity_on_hand !== 8 || $stock->quantity_reserved !== 0
        || $stock->provider_stock_synced_at !== null
        || $stock->provider_stock_state !== 'identity_invalidated'
        || \Illuminate\Support\Facades\DB::table('inventory_reservations')->where('order_id',$order->id)->exists()) {
        throw new RuntimeException('Manual freedom DB readback mismatch');
    }
    echo "FREEDOM_DB_READBACK_PASS\n"; exit;
}
$gift = Product::query()->create(['sku'=>'E2E-FREEDOM-GIFT','name'=>'Synthetic Gift','source_type'=>'manual','product_type'=>'simple','is_active'=>true]);
$regular = Product::query()->create(['sku'=>'E2E-FREEDOM-REGULAR','name'=>'Synthetic Regular','source_type'=>'manual','product_type'=>'simple','is_active'=>false]);
$placeholder = Product::query()->create(['sku'=>'gift','name'=>'Gift Placeholder','source_type'=>'manual','product_type'=>'simple','is_active'=>true]);
\App\Modules\Logistics\Infrastructure\Models\WarehouseGiftSkuMapping::query()->create(['warehouse_id'=>$warehouse->id,'source_sku'=>'gift','fulfillment_product_id'=>$gift->id,'priority'=>1,'is_active'=>true]);
WarehouseInventory::query()->create(['warehouse_id'=>$warehouse->id,'product_id'=>$gift->id,'quantity_on_hand'=>8,'quantity_reserved'=>0,'provider_available_quantity'=>8,'provider_stock_synced_at'=>null,'provider_stock_state'=>'identity_invalidated']);
$order=Order::query()->create(['internal_order_number'=>'E2E-FREEDOM-01','erp_order_id'=>'E2E-FREEDOM-01','external_order_number'=>'E2E-FREEDOM-01','source_type'=>'manual','order_kind'=>'customer','order_date'=>now()->toDateString(),'order_status'=>'pending_shipment','currency'=>'USD','owner_id'=>$actor->id]);
$order->address()->create(['recipient_name'=>'Synthetic Freedom','country'=>$code === 'CA' ? 'CA' : 'US','province_state'=>$code === 'CA' ? 'ON' : 'NY','city'=>$code === 'CA' ? 'Toronto' : 'New York','address_line_1'=>'123 Synthetic Road','postal_code'=>$code === 'CA' ? 'M5V 1A1' : '10001','phone'=>'10000000000']);
foreach ([$placeholder,$regular] as $product) {
    $order->items()->create(['product_id'=>$product->id,'sku'=>$product->sku,'product_summary'=>$product->name,'quantity'=>1,'unit_price'=>'0.00','line_revenue'=>'0.00']);
}
echo "FREEDOM_FIXTURE_PASS\n";
