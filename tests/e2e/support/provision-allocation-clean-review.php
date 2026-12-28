<?php

declare(strict_types=1);

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Inventory\Infrastructure\Models\WarehouseInventory;
use App\Modules\Logistics\Application\AllocationPlanCostConfirmation;
use App\Modules\Logistics\Application\AllocationCostReviewSettings;
use App\Modules\Finance\Application\FxReferenceSettingsService;
use Illuminate\Support\Facades\DB;
use App\Modules\Logistics\Application\FulfillmentAllocationSubmissionService;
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
$actor = User::where('email','logistics-operator-'.$runId.'@byl-e2e.invalid')->firstOrFail();
$admin = User::where('email','authorized-'.$runId.'@byl-e2e.invalid')->firstOrFail();
if (in_array('--verify-batch',$argv,true)) {
    $order=Order::where('erp_order_id','E2E-CLEAN-REVIEW')->firstOrFail();
    if ($order->fulfillmentAllocation?->status!=='submitted' || $order->shipment?->shipment_status!=='pending'
        || DB::table('allocation_review_batches')->count()!==1
        || DB::table('allocation_review_batch_items')->where('order_id',$order->id)->where('state','succeeded')->count()!==1
        || DB::table('audit_records')->where('entity_id',$order->id)->where('action','order.allocation_cost_review_approved')->count()!==1) {
        throw new RuntimeException('Batch receipt and workflow mismatch');
    }
    echo "BATCH_REVIEW_DB_EXACTLY_ONCE_PASS\n";exit;
}
if (in_array('--verify',$argv,true)) {
    $o=Order::where('erp_order_id','E2E-CLEAN-REVIEW')->firstOrFail();
    if ($o->fulfillmentAllocation?->status!=='cost_review_pending'||$o->shipment()->exists()) throw new RuntimeException('Unexpected business mutation');
    echo "CLEAN_REVIEW_READONLY_DB_PASS\n";exit;
}
config(['allocation_cost_review.integration_ready'=>true]);
app(AllocationCostReviewSettings::class)->update($admin,true,20,0);
app(FxReferenceSettingsService::class)->save(['USD'=>7.5,'EUR'=>8],['USD'=>false,'EUR'=>false],null);
$p=Product::create(['sku'=>'E2E-CLEAN-SKU','name'=>'Synthetic Review Product','source_type'=>'manual','product_type'=>'simple','is_active'=>true,'weight_kg'=>0.561]);
$o=Order::create(['internal_order_number'=>'E2E-CLEAN-REVIEW','erp_order_id'=>'E2E-CLEAN-REVIEW','source_type'=>'website','workflow_status'=>'pending_allocation','order_kind'=>'customer','order_date'=>now()->toDateString(),'order_status'=>'pending_shipment','currency'=>'USD','owner_id'=>$actor->id]);
$o->address()->create(['recipient_name'=>'Synthetic Review','country'=>'US','province_state'=>'NY','city'=>'New York','postal_code'=>'10001','address_line_1'=>'Synthetic Road','phone'=>'10000000000']);
$i=$o->items()->create(['product_id'=>$p->id,'sku'=>$p->sku,'product_summary'=>$p->name,'quantity'=>1,'unit_price'=>50,'line_revenue'=>50]);
$book=DB::table('logistics_rate_books')->insertGetId(['key'=>'synthetic-clean-review','supplier_name'=>'Synthetic','display_name'=>'Synthetic']);
$file=DB::table('logistics_rate_source_files')->insertGetId(['sha256'=>hash('sha256','synthetic-clean'),'original_filename'=>'synthetic.xlsx','private_storage_path'=>'synthetic.xlsx','mime_type'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','byte_size'=>1]);
$v=DB::table('logistics_rate_versions')->insertGetId(['book_id'=>$book,'source_file_id'=>$file,'version_number'=>1,'status'=>'draft','effective_from'=>'2025-01-01']);
foreach (['FACTORY'=>['SPEEDA','sd_standard_battery','CNY',139.43],'US-NY'=>['GOFO','express','USD',5.08]] as $warehouse=>[$carrier,$service,$currency,$amount]) {
 $id=DB::table('logistics_rate_components')->insertGetId(['version_id'=>$v,'component_key'=>$warehouse.'.transport','warehouse_code'=>$warehouse,'destination_country'=>'US','carrier'=>$carrier,'service'=>$service,'component_type'=>'transport','currency'=>$currency,'weight_unit'=>'kg','pricing_mode'=>'fixed_band','rule_spec'=>json_encode(['basis'=>'max','dim_divisor'=>6000,'volume_unit'=>'cm3_kg','coverage_complete'=>false,'handling_included'=>$warehouse==='FACTORY']),'source_sheet'=>'Synthetic','source_cells'=>'A1:D1','review_status'=>'needs_review']);
 DB::table('logistics_rate_bands')->insert(['component_id'=>$id,'sequence'=>1,'min_weight'=>0,'max_weight'=>100,'min_inclusive'=>false,'max_inclusive'=>true,'fixed_amount'=>$amount,'source_cells'=>'A1:D1']);
}
$assign=[['order_item_id'=>$i->id,'source_code'=>'FACTORY']];
$service=app(FulfillmentAllocationSubmissionService::class);
$plan=$service->previewManualPlan($o,$assign,$actor);
$q=app(AllocationPlanCostConfirmation::class)->quote($o,$plan,$actor);
$a=$service->submitManual($o,$assign,null,$actor,false,null,$q['confirmation_token']);
if($a->status!=='cost_review_pending') throw new RuntimeException('Fixture must be pending');
echo "CLEAN_REVIEW_FIXTURE_PASS\n";
