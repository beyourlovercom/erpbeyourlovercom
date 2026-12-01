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
if (in_array('--verify-manual', $argv, true)) {
    $o = Order::query()->where('erp_order_id', 'E2E-SHIPOUT-RETRY')->sole();
    if ($o->shipment?->shipment_status !== 'shipped'
        || $o->shipment?->tracking_number !== 'UAT-R6-TRACK-001'
        || ! str_contains((string) $o->shipment?->logistics_note, 'UAT-R6-OUT-001')
        || ! $o->operationalMarkers()->where('marker', 'warehouse_manual_takeover')->exists()
        || $o->originalFulfillmentChildren()->exists()
        || DB::table('shipout_dispatch_attempts')->where('order_id', $o->id)->count() !== 1
        || ! DB::table('shipout_dispatch_attempts')->where('order_id', $o->id)->where('provider_order_id', 'SYNTHETIC-OLD-OMS')->exists()
        || DB::table('shipout_oms_readbacks')->where('order_id', $o->id)->where('state', 'cancelled')->count() !== 1
        || DB::table('shipout_retry_preparations')->where('order_id', $o->id)->exists()
        || app(OverseaWarehouseQueueQuery::class)->destination($o->id) !== 'shipped') {
        throw new RuntimeException('Independent manual release evidence mismatch');
    }
    echo "R6_MANUAL_DB_PASS\n";
    exit;
}
if (in_array('--verify', $argv, true)) {
    $o = Order::query()->where('erp_order_id', 'E2E-SHIPOUT-RETRY')->firstOrFail();
    if ($o->shipment?->shipment_status !== 'pending'
        || ! $o->operationalMarkers()->where('marker', 'warehouse_manual_takeover')->exists()
        || DB::table('shipout_dispatch_attempts')->where('order_id', $o->id)->count() !== 1
        || DB::table('shipout_retry_preparations')->where('order_id', $o->id)->exists()) {
        throw new RuntimeException('Browser fixture must remain unchanged by mocked retry');
    }
    echo "R2_BROWSER_DB_UNCHANGED_PASS\n";
    exit;
}
$carrier = Carrier::query()->firstOrCreate(['name' => 'USPS'], ['name_en' => 'USPS', 'is_active' => true]);
$service = $carrier->services()->firstOrCreate(['service_key' => 'priority'], ['service_value' => 'Priority',
    'name_en' => 'Priority', 'is_active' => true, 'sort_order' => 1]);
$carrier->update(['default_service_id' => $service->id]);
$warehouse = Warehouse::query()->firstOrCreate(['code' => 'US-LA'], [
    'slug' => 'us-la', 'name' => 'MorePlus', 'type' => 'warehouse', 'is_active' => true, 'priority' => 10,
]);
$product = Product::query()->create(['sku' => 'E2E-RETRY-SKU', 'name' => 'Synthetic Retry Item',
    'source_type' => 'manual', 'product_type' => 'simple', 'is_active' => true]);
$o = Order::query()->create(['internal_order_number' => 'E2E-SHIPOUT-RETRY', 'erp_order_id' => 'E2E-SHIPOUT-RETRY',
    'external_order_number' => 'E2E-SHIPOUT-RETRY', 'source_type' => 'manual_other', 'order_kind' => 'customer',
    'order_date' => now()->toDateString(), 'order_status' => 'pending_shipment', 'currency' => 'USD', 'owner_id' => $actor->id]);
$o->address()->create(['recipient_name' => 'Synthetic Retry', 'country' => 'US', 'province_state' => 'CA',
    'city' => 'Test City', 'address_line_1' => '100 Synthetic Road', 'postal_code' => '90210', 'phone' => '5550199']);
$o->items()->create(['product_id' => $product->id, 'sku' => $product->sku, 'product_summary' => $product->name,
    'quantity' => 1, 'unit_price' => '1.00', 'line_revenue' => '1.00']);
$o->shipment()->create(['warehouse_id' => $warehouse->id, 'shipment_status' => 'pending',
    'warehouse_selection_source' => 'manual', 'carrier' => 'USPS', 'service' => 'Priority']);
OverseaWarehouseReview::query()->create(['order_id' => $o->id, 'submitted_warehouse_id' => $warehouse->id,
    'reviewed_warehouse_id' => $warehouse->id, 'status' => 'approved', 'reviewed_by' => $actor->id, 'reviewed_at' => now()]);
if (getenv('BYL_E2E_MANUAL_RELEASE') !== '1') {
    $o->operationalMarkers()->create(['marker' => 'warehouse_manual_takeover', 'marked_by' => $actor->id, 'marked_at' => now()]);
}
$attempt = DB::table('shipout_dispatch_attempts')->insertGetId(['order_id' => $o->id, 'order_no' => 'E2E-SHIPOUT-RETRY',
    'provider_warehouse_id' => '1265864414750314497', 'payload_hash' => str_repeat('a', 64), 'status' => 'acknowledged',
    'provider_order_id' => 'SYNTHETIC-OLD-OMS', 'created_at' => now(), 'updated_at' => now()]);
DB::table('shipout_oms_readbacks')->insert(['order_id' => $o->id, 'dispatch_attempt_id' => $attempt,
    'provider_order_id' => 'SYNTHETIC-OLD-OMS', 'provider_status' => 6, 'state' => 'cancelled',
    'reason_code' => 'PROVIDER_EZEESHIP_SHIPPING_ERROR', 'checked_at' => now(), 'created_at' => now()]);
echo "R2_BROWSER_FIXTURE_PASS\n";
