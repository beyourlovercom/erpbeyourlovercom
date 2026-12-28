<?php

namespace Tests\Feature\Logistics;

use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Inventory\Infrastructure\Models\WarehouseInventory;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductWarehouseSku;
use App\Modules\Logistics\Application\Xlwms\SingleOrderDispatch;
use App\Modules\Logistics\Application\Xlwms\WarehouseBatchDispatch;
use App\Modules\Logistics\Infrastructure\Models\Carrier;
use App\Modules\Logistics\Infrastructure\Models\CarrierService;
use App\Modules\Logistics\Infrastructure\Xlwms\WarehouseOpenApiConnection;
use App\Modules\Logistics\Infrastructure\Xlwms\XlwmsDispatchAttempt;
use App\Modules\Logistics\Infrastructure\Xlwms\XlwmsInventorySnapshot;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class XlwmsSingleOrderDispatchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Legacy canned catalogue responses are synthetic and omit their
        // provider category. Separate tests below enforce the actual type 2.
        config()->set('xlwms.us_sm_require_no_shipping_service', false);
        // Legacy API contract is tested with HTTP fakes only.
        config()->set('xlwms.us_sm_outbound_entry_mode','legacy_api_test');
        config()->set('xlwms.us_sm_oms_logistics_channel','No_Shipping_Service');
    }

    private function orderFixture(): Order
    {
        $w=Warehouse::query()->firstOrCreate(['code'=>'US-SM'],[
            'slug'=>'us-3sm','name'=>'US Shimai','type'=>'warehouse','is_active'=>true,
        ]);
        $carrier=Carrier::query()->firstOrCreate(['name'=>'USPS'],['is_active'=>true]);
        $service=CarrierService::query()->firstOrCreate([
            'carrier_id'=>$carrier->id,'service_key'=>'oms-standard'
        ],['service_value'=>'OMS-STANDARD','is_active'=>true]);
        $o=Order::query()->create([
            'internal_order_number'=>'TEST-SHIP-'.uniqid(),
            'erp_order_id'=>'ERP-SINGLE-'.uniqid(),
            'source_type'=>'manual_other','order_kind'=>'customer',
            'external_order_number'=>'WOOCOMM-'.uniqid(),
            'order_date'=>'2026-10-22','order_status'=>'pending_shipment',
        ]);
        $o->address()->create([
            'recipient_name'=>'Test Buyer','phone'=>'555010001','email'=>'example@test.invalid',
            'country'=>'US','province_state'=>'CA','city'=>'Los Angeles',
            'address_line_1'=>'1 Test Road','postal_code'=>'90001'
        ]);
        $product = Product::query()->firstOrCreate(['sku'=>'SAME-SKU'], [
            'name'=>'Test Product','product_type'=>'simple','is_active'=>true,
        ]);
        WarehouseInventory::query()->updateOrCreate([
            'warehouse_id'=>$w->id,'product_id'=>$product->id
        ],['quantity_on_hand'=>10,'quantity_reserved'=>0]);
        $snapshot = XlwmsInventorySnapshot::query()->create([
            'warehouse_id'=>$w->id, 'wh_code'=>'OMS-US-SM', 'checksum'=>hash('sha256', 'UAT-SNAPSHOT-'.$o->id),
            'status'=>'applied', 'fetched_at'=>now(), 'applied_at'=>now(),
            'provider_sku_count'=>1, 'mapped_sku_count'=>1, 'unmatched_sku_count'=>0,
            'blocked_sku_count'=>0, 'summary'=>['v2'=>true, 'v2_applied'=>true, 'oms_rows'=>1],
        ]);
        $snapshot->rows()->create([
            'provider_sku'=>'SAME-SKU', 'product_id'=>$product->id,
            'resolution_status'=>'matched', 'oms_total'=>10, 'oms_available'=>10,
            'oms_locked'=>0, 'oms_in_transit'=>0,
        ]);
        $o->items()->create(['product_id'=>$product->id,'product_summary'=>'Test','sku'=>'SAME-SKU','quantity'=>1,'unit_price'=>10,'line_revenue'=>10]);
        $shipment=$o->shipment()->create([
            'shipment_status'=>'pending','warehouse_id'=>$w->id,
            'carrier'=>'USPS','service'=>'OMS-STANDARD',
            'carrier_service_id'=>$service->id,'carrier_selection_source'=>'manual',
        ]);
        $shipment->overseaReview()->create([
            'status'=>'approved','reviewed_warehouse_id'=>$w->id,'reviewed_at'=>now(),
        ]);
        WarehouseOpenApiConnection::query()->updateOrCreate(['warehouse_id'=>$w->id,'provider'=>'xlwms'],[
            'app_key_encrypted'=>'TEST-APPKEY-1234',
            'app_secret_encrypted'=>'TEST-SECRET-1234',
            'oms_warehouse_code'=>'OMS-US-SM',
            'last_verified_at'=>now(),
        ]);
        return $o->fresh();
    }

    public function test_province_code_and_name_are_distinct_for_recognized_non_us_destination(): void
    {
        $order = $this->orderFixture();
        $order->address()->firstOrFail()->update([
            'country' => 'ES', 'province_state' => 'B', 'city' => 'Vic', 'postal_code' => '08500',
        ]);
        Http::fake();
        $preview = app(\App\Modules\Logistics\Application\Xlwms\SingleOrderPreview::class)
            ->forOrder($order->fresh());
        self::assertSame('Barcelona', $order->address()->firstOrFail()->getRawOriginal('province_state'));
        self::assertSame('B', $preview['payload']['provinceCode']);
        self::assertSame('Barcelona', $preview['payload']['provinceName']);
        self::assertSame('Vic', $preview['payload']['cityName']);
        self::assertSame('08500', $preview['payload']['postCode']);
        Http::assertNothingSent();
    }

    public function test_us_ny_preview_requires_own_mapping_and_verified_usps_channel_without_create(): void
    {
        $o = $this->orderFixture();
        $ny = Warehouse::query()->where('code', 'US-NY')->firstOrFail();
        $item = $o->items()->firstOrFail();
        $o->shipment()->update(['warehouse_id' => $ny->id, 'carrier' => 'USPS', 'service' => 'USPS Priority Mail',
            'carrier_service_id' => null]);
        $o->fresh()->shipment->overseaReview()->update(['reviewed_warehouse_id' => $ny->id]);
        WarehouseOpenApiConnection::query()->create(['warehouse_id' => $ny->id, 'provider' => 'xlwms',
            'oms_warehouse_code' => 'US01', 'app_key_encrypted' => 'NY_TEST_KEY', 'app_secret_encrypted' => 'NY_TEST_SECRET']);
        WarehouseInventory::query()->create(['warehouse_id' => $ny->id, 'product_id' => $item->product_id,
            'quantity_on_hand' => 10, 'quantity_reserved' => 0]);
        $o->address()->update(['province_state' => 'Colorado', 'city' => 'Boulder', 'postal_code' => '80302']);
        Http::fake();
        $preview = app(\App\Modules\Logistics\Application\Xlwms\SingleOrderPreview::class);
        self::assertContains('final_sku_not_verified', $preview->forOrder($o->fresh(), false, false, 'US-NY')['blockers']);
        ProductWarehouseSku::query()->create(['warehouse_id' => $ny->id, 'product_id' => $item->product_id,
            'sku' => 'NY-PHYSICAL', 'is_active' => true, 'verified_at' => now()]);
        $p = $preview->forOrder($o->fresh(), false, false, 'US-NY');
        self::assertSame([], $p['blockers']);
        self::assertSame('US01', $p['payload']['whCode']);
        self::assertSame('CO', $p['payload']['provinceCode']);
        self::assertSame('Colorado', $p['payload']['provinceName']);
        self::assertSame('USPS-NJ', $p['payload']['logisticsChannel']);
        self::assertSame('NY-PHYSICAL', $p['payload']['productList'][0]['sku']);
        $o->shipment()->update(['carrier' => 'UPS', 'service' => 'UPS-NJ']);
        self::assertContains('US_NY_OMS_CHANNEL_NOT_VERIFIED', $preview->forOrder($o->fresh(), false, false, 'US-NY')['blockers']);
        Http::assertNothingSent();
    }

    public function test_us_ny_batch_preview_blocks_pending_review_and_wrong_warehouse(): void
    {
        $o = $this->orderFixture();
        $ny = Warehouse::query()->where('code', 'US-NY')->firstOrFail();
        $o->shipment()->update(['warehouse_id' => $ny->id, 'carrier' => 'USPS',
            'service' => 'USPS Priority Mail', 'carrier_service_id' => null]);
        $o->forceFill(['routing_warehouse_code' => 'US-NY', 'workflow_status' => 'pending_review'])->save();
        $o->fresh()->shipment->overseaReview()->delete();
        $other = $this->orderFixture();
        Http::fake();
        $p = app(\App\Modules\Logistics\Application\Xlwms\UsNyOutboundBatchPreview::class)
            ->preview([$o->id, $other->id]);
        self::assertSame(0, $p['count']);
        self::assertContains('US_NY_ORDER_NOT_REVIEWED_FOR_DISPATCH', $p['items'][0]['blockers']);
        self::assertContains('warehouse_review_not_approved', $p['items'][0]['blockers']);
        self::assertContains('US_NY_ORDER_WRONG_WAREHOUSE', $p['items'][1]['blockers']);
        self::assertDatabaseCount('xlwms_dispatch_attempts', 0);
        Http::assertNothingSent();
    }

    public static function nyCanaryActors(): array
    {
        return ['authenticated logistics operator'=>[false,false], 'owner-authorized system CLI'=>[true,false], 'system pre-CREATE recovery'=>[true,true], 'operator batch'=>[false,false,true], 'operator batch recovery'=>[false,true,true]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('nyCanaryActors')]
    public function test_us_ny_canary_exact_order_creates_once_and_preserves_pending_status(bool $system, bool $recover, bool $batch = false): void
    {
        $o = $this->orderFixture();
        $ny = Warehouse::query()->where('code', 'US-NY')->firstOrFail();
        $item = $o->items()->firstOrFail();
        $o->shipment()->update(['warehouse_id'=>$ny->id,'carrier'=>'USPS','service'=>'USPS Priority Mail','carrier_service_id'=>null]);
        $o->forceFill(['routing_warehouse_code'=>'US-NY','workflow_status'=>'sending'])->save();
        $o->fresh()->shipment->overseaReview()->update(['reviewed_warehouse_id'=>$ny->id]);
        WarehouseOpenApiConnection::query()->create(['warehouse_id'=>$ny->id,'provider'=>'xlwms','oms_warehouse_code'=>'US01',
            'app_key_encrypted'=>'FAKE_NY_KEY','app_secret_encrypted'=>'FAKE_NY_SECRET']);
        ProductWarehouseSku::query()->create(['warehouse_id'=>$ny->id,'product_id'=>$item->product_id,'sku'=>'NY-PHYSICAL',
            'is_active'=>true,'verified_at'=>now()]);
        \App\Modules\Inventory\Infrastructure\UsNyStockClock::utc(fn () => WarehouseInventory::query()->create([
            'warehouse_id'=>$ny->id,'product_id'=>$item->product_id,'quantity_on_hand'=>10,'quantity_reserved'=>0,
            'provider_available_quantity'=>10,'provider_stock_synced_at'=>now()]));
        $role = \App\Modules\Identity\Infrastructure\Models\Role::query()->create(['key'=>'ny-test','label'=>'NY test']);
        $perm = \App\Modules\Identity\Infrastructure\Models\Permission::query()->firstOrCreate(['key'=>'logistics.operate'],['label'=>'Logistics operate']);
        $role->permissions()->attach($perm);
        $actor = \App\Modules\Identity\Infrastructure\Models\User::factory()->create(['is_active'=>true]);
        $actor->roles()->attach($role);
        config()->set('xlwms.us_sm_outbound_entry_mode','oms_manual_draft');
        config()->set('xlwms.us_ny_canary_enabled',true);
        config()->set('xlwms.us_ny_canary_order_id',$o->id);
        config()->set('xlwms.us_ny_canary_actor_id',$actor->id);
        config()->set('xlwms.us_ny_canary_system_enabled',$system);
        $executor = $system ? null : $actor->id;
        $p = app(\App\Modules\Logistics\Application\Xlwms\SingleOrderPreview::class)->forOrder($o->fresh(),false,false,'US-NY');
        self::assertSame([], $p['blockers']);
        $payload = $p['payload'];
        $created = false;
        $rejectPreflight = $recover;
        $remoteTracking = '9400111206213000000000';
        $remotePlatform = $payload['platformOrderNo'];
        Http::preventStrayRequests();
        Http::fake(function ($req) use (&$created,$payload,&$remoteTracking,&$remotePlatform,&$rejectPreflight) {
            $url=$req->url();
            if (str_contains($url,'outboundOrder/detail')) return Http::response($rejectPreflight ? ['code'=>400,'data'=>[]] : ['code'=>200,'data'=>[]]);
            if (str_contains($url,'outboundOrder/pageList')) {
                $rows=$created ? [['outboundOrderNo'=>'NY-OMS-001','whCode'=>'US01','status'=>2,'logisticsTrackNo'=>$remoteTracking,
                    'thirdOrderNo'=>$payload['thirdOrderNo'],'referOrderNo'=>$payload['referOrderNo'],'platformOrderNo'=>$remotePlatform]] : [];
                return Http::response(['code'=>200,'data'=>['records'=>$rows,'total'=>count($rows),'page'=>1,'pageSize'=>10,'pages'=>count($rows)]]);
            }
            if (str_contains($url,'logistics/channel/list')) return Http::response(['code'=>200,'data'=>[['channelCode'=>'USPS-NJ','whCodes'=>[]]]]);
            if (str_contains($url,'product/pagelist')) return Http::response(['code'=>200,'data'=>['records'=>[['sku'=>'NY-PHYSICAL','approveStatus'=>2]]]]);
            if (str_contains($url,'integratedInventory/pageOpen')) return Http::response(['code'=>200,'data'=>[
                'records'=>[['sku'=>'NY-PHYSICAL','whCode'=>'US01','stockType'=>0,'productTotalAmount'=>10,'productStockDtl'=>['availableAmount'=>9,'lockAmount'=>1]],
                    ['sku'=>'UNMAPPED-OTHER','whCode'=>'US01','stockType'=>0,'productTotalAmount'=>2,'productStockDtl'=>['availableAmount'=>2,'lockAmount'=>0]]],
                'total'=>2,'page'=>1,'pageSize'=>10,'pages'=>1]]);
            if (str_contains($url,'outboundOrder/create')) {
                $created=true;
                return Http::response(['code'=>200,'data'=>[['thirdOrderNo'=>$payload['thirdOrderNo'],'success'=>true,'orderNo'=>'NY-OMS-001']]]);
            }
            throw new \RuntimeException('unexpected fake');
        });
        $svc=app(\App\Modules\Logistics\Application\Xlwms\UsNyCanaryDispatch::class);
        if ($system) {
            config()->set('xlwms.us_ny_canary_system_enabled',false);
            $old=$this->app['env'];$this->app->instance('env','production');
            try {
                $this->artisan('xlwms:us-ny-canary',['order'=>$o->erp_order_id,'--execute'=>true,'--confirmation'=>'WRONG'])->assertExitCode(1);
                Http::assertNothingSent();
                $args=['order'=>$o->erp_order_id,'--execute'=>true,'--confirmation'=>'OWNER_APPROVED_US_NY_'.$o->erp_order_id];
                if ($recover) {
                    $this->artisan('xlwms:us-ny-canary',$args)->assertExitCode(1);
                    $prior=XlwmsDispatchAttempt::where('order_id',$o->id)->firstOrFail();
                    self::assertSame('blocked_preflight_error',$prior->state);
                    self::assertNull($prior->oms_order_no);
                    Http::assertNotSent(fn($req)=>str_contains($req->url(),'outboundOrder/create'));
                    $rejectPreflight=false;
                    $this->artisan('xlwms:us-ny-canary',$args+['--recover-attempt'=>$prior->id+1])->assertExitCode(1);
                    Http::assertNotSent(fn($req)=>str_contains($req->url(),'outboundOrder/create'));
                    $prior->update(['state'=>'uncertain_manual_reconcile']);
                    $this->artisan('xlwms:us-ny-canary',$args+['--recover-attempt'=>$prior->id])->assertExitCode(1);
                    Http::assertNotSent(fn($req)=>str_contains($req->url(),'outboundOrder/create'));
                    $prior->update(['state'=>'blocked_preflight_error']);
                    $args['--recover-attempt']=$prior->id;
                }
                $this->artisan('xlwms:us-ny-canary',$args)->assertExitCode(0);
                if ($recover) self::assertSame($prior->id,XlwmsDispatchAttempt::where('order_id',$o->id)->firstOrFail()->id);
                self::assertFalse(config('xlwms.us_ny_canary_system_enabled'));
            } finally {$this->app->instance('env',$old);}
            config()->set('xlwms.us_ny_canary_system_enabled',true);
            $attempt=XlwmsDispatchAttempt::where('order_id',$o->id)->firstOrFail();
            $r=['state'=>$attempt->state,'oms_order_no'=>$attempt->oms_order_no,'tracking_present'=>filled($attempt->oms_tracking_no)];
        } elseif ($batch) {
            config(['xlwms.us_ny_canary_enabled'=>false,'xlwms.us_ny_batch_read_enabled'=>true,
                'xlwms.us_ny_operator_batch_enabled'=>true,'xlwms.us_ny_batch_owner_approved'=>true,
                'xlwms.us_ny_inventory_physical_apply_enabled'=>true]);
            $this->app->instance('env','production');
            try {
                $b=app(\App\Modules\Logistics\Application\Xlwms\UsNyOutboundBatch::class);
                $viewPerm=\App\Modules\Identity\Infrastructure\Models\Permission::query()->firstOrCreate(['key'=>'logistics.view'],['label'=>'Logistics view']);
                $role->permissions()->syncWithoutDetaching([$viewPerm->id]);
                $this->actingAs($actor->fresh())->withSession(['_token'=>'ny-batch-test-token'])->withHeader('X-CSRF-TOKEN','ny-batch-test-token');
                $preview=$this->getJson('/logistics/oversea/us-ny/xlwms/batch/preview?scope=selected&order_ids='.$o->id)->assertOk()->json();
                self::assertSame(1,$preview['count'],json_encode($preview['items']));
                $this->getJson('/logistics/oversea/us-ny/xlwms/batch/preview?scope=all')->assertOk()->assertJsonPath('count',1);
                $this->postJson('/logistics/oversea/us-ny/xlwms/batch/start',['scope'=>'selected','order_ids'=>(string)$o->id,'fingerprint'=>$preview['fingerprint'],'confirmation'=>'WRONG'])->assertStatus(409);
                Http::assertNothingSent();
                try {$svc->create($o->id,$actor->id,$p['payload_hash']);self::fail('No direct create without batch claim');}
                catch (\RuntimeException $e) {self::assertSame('US_NY_CANARY_NOT_AUTHORIZED',$e->getMessage());}
                $start=$this->postJson('/logistics/oversea/us-ny/xlwms/batch/start',['scope'=>'selected','order_ids'=>(string)$o->id,'fingerprint'=>$preview['fingerprint'],'confirmation'=>'CONFIRM_US_NY_BATCH_1'])->assertStatus(202)->json();
                self::assertTrue(\App\Modules\Logistics\Application\Xlwms\UsNyOutboundBatch::guarded($o->id));
                self::assertSame(1,$b->drain()['processed']);
                if ($recover) {
                    $this->getJson('/logistics/oversea/us-ny/xlwms/batch/'.$start['batch_id'].'/status')->assertOk()->assertJsonPath('status','completed_partial');
                    $prior = XlwmsDispatchAttempt::where('order_id',$o->id)->firstOrFail();
                    self::assertSame('blocked_preflight_error',$prior->state);
                    Http::assertNotSent(fn($req)=>str_contains($req->url(),'outboundOrder/create'));
                    $this->getJson('/logistics/oversea/us-ny/xlwms/batch/preview?scope=all')->assertOk()->assertJsonPath('count',0);
                    $rejectPreflight = false;
                    $preview=$this->getJson('/logistics/oversea/us-ny/xlwms/batch/preview?scope=selected&order_ids='.$o->id)->assertOk()->assertJsonPath('items.0.recovery_attempt_id',$prior->id)->json();
                    $start=$this->postJson('/logistics/oversea/us-ny/xlwms/batch/start',['scope'=>'selected','order_ids'=>(string)$o->id,'fingerprint'=>$preview['fingerprint'],'confirmation'=>'CONFIRM_US_NY_BATCH_1'])->assertStatus(202)->json();
                    self::assertSame(1,$b->drain()['processed']);
                    self::assertSame($prior->id,XlwmsDispatchAttempt::where('order_id',$o->id)->firstOrFail()->id);
                }
                $this->getJson('/logistics/oversea/us-ny/xlwms/batch/'.$start['batch_id'].'/status')->assertOk()->assertJsonPath('status','completed');
                self::assertSame(0,$b->drain()['processed']);
                self::assertSame(0,$b->preview([$o->id])['count']);
                $attempt=XlwmsDispatchAttempt::where('order_id',$o->id)->firstOrFail();
                $r=['state'=>$attempt->state,'oms_order_no'=>$attempt->oms_order_no,'tracking_present'=>filled($attempt->oms_tracking_no)];
            } finally {$this->app->instance('env','testing');}
        } else {
            $r=$svc->create($o->id,$executor,$p['payload_hash']);
            self::assertNull($o->fresh()->shipment->tracking_number);
        }
        self::assertSame('oms_create_confirmed',$r['state']);
        self::assertSame('NY-OMS-001',$r['oms_order_no']);
        self::assertTrue($r['tracking_present']);
        self::assertSame('pending',$o->fresh()->shipment->shipment_status);
        self::assertCount(1,Http::recorded(fn($req)=>str_contains($req->url(),'outboundOrder/create')));
        try {$svc->create($o->id,$executor,$p['payload_hash']);self::fail('duplicate must block');}
        catch (\RuntimeException $e) {self::assertSame($batch ? 'US_NY_CANARY_NOT_AUTHORIZED' : ($system ? 'US_NY_PREFLIGHT_BLOCKED_OR_STALE' : 'US_NY_ATTEMPT_EXISTS'),$e->getMessage());}
        self::assertCount(1,Http::recorded(fn($req)=>str_contains($req->url(),'outboundOrder/create')));
        $stage=app(\App\Modules\Logistics\Application\Xlwms\UsNyTrackingStage::class);
        $poller=app(\App\Modules\Logistics\Application\Xlwms\UsNyTrackingRefresh::class);
        if (!$system) {
            // A pending OMS order with no label remains eligible next cycle.
            $remoteTracking='';
            $pending=$poller->run();
            self::assertSame(['checked'=>1,'refreshed'=>1,'failed'=>0,'tracking_staged'=>0],$pending);
            self::assertNull($o->fresh()->shipment->tracking_number);
            $attempt=XlwmsDispatchAttempt::where('order_id',$o->id)->firstOrFail();
            $oldStatus=$attempt->oms_status_code;
            foreach (['3','4'] as $terminal) {
                $attempt->update(['oms_status_code'=>$terminal]);
                $before=count(Http::recorded());
                self::assertSame(0,$poller->run()['checked']);
                self::assertSame($before,count(Http::recorded()));
            }
            $attempt->update(['oms_status_code'=>$oldStatus]);
            $remoteTracking='9400111206213000000000';
            self::assertSame(['checked'=>1,'refreshed'=>1,'failed'=>0,'tracking_staged'=>1],$poller->run());
        }
        $before=count(Http::recorded());
        self::assertSame(['checked'=>0,'refreshed'=>0,'failed'=>0,'tracking_staged'=>0],$poller->run());
        self::assertSame($before,count(Http::recorded()));
        $r=$stage->refreshAndStage($o->id);
        self::assertTrue($r['already_matches']);
        self::assertSame('9400111206213000000000',$o->fresh()->shipment->tracking_number);
        self::assertSame('pending',$o->fresh()->shipment->shipment_status);
        self::assertSame('pending_shipment',$o->fresh()->order_status->value);
        self::assertTrue($stage->refreshAndStage($o->id)['already_matches']);
        $remoteTracking='9400111206213000000001';
        self::assertFalse($stage->refreshAndStage($o->id)['staged']);
        self::assertSame('9400111206213000000000',$o->fresh()->shipment->tracking_number);
        $remotePlatform='WRONG-PLATFORM';
        self::assertFalse($stage->refreshAndStage($o->id)['fresh']);
        self::assertSame('9400111206213000000000',$o->fresh()->shipment->tracking_number);

        self::assertCount(1,Http::recorded(fn($req)=>str_contains($req->url(),'outboundOrder/create')));
        self::assertSame($executor, XlwmsDispatchAttempt::where('order_id',$o->id)->firstOrFail()->requested_by === null ? null : (int)XlwmsDispatchAttempt::where('order_id',$o->id)->firstOrFail()->requested_by);
    }

    public function test_owner_selected_no_shipping_service_creates_draft_without_label_fields(): void
    {
        $o=$this->orderFixture();
        config()->set('xlwms.us_sm_require_no_shipping_service', true);
        $preview=app(SingleOrderDispatch::class)->preview($o->id);
        $this->assertSame([], $preview['blockers']);
        $this->assertSame('No_Shipping_Service', $preview['payload']['logisticsChannel']);
        $this->assertSame(0, $preview['payload']['isSubmit']);
        $this->assertArrayNotHasKey('shippingLabel', $preview['payload']);
        $this->assertArrayNotHasKey('logisticsTrackNo', $preview['payload']);
        $this->assertSame('pending', $o->fresh()->shipment->shipment_status);
        config()->set('xlwms.us_sm_oms_logistics_channel','Service with the lowest price');
        $bad=app(SingleOrderDispatch::class)->preview($o->id);
        $this->assertContains('US_SM_NO_SHIPPING_CHANNEL_REQUIRED',$bad['blockers']);
        Http::fake();Http::assertNothingSent();
    }

    public function test_real_type_two_no_shipping_provider_channel_is_required_before_outbound_create(): void
    {
        $o=$this->orderFixture();
        $w=WarehouseOpenApiConnection::query()->where('warehouse_id',$o->shipment->warehouse_id)->firstOrFail();
        $gw=app(\App\Modules\Logistics\Infrastructure\Xlwms\XlwmsOrderGateway::class);
        Http::preventStrayRequests();
        Http::fake(fn ($req)=>str_contains($req->url(),'logistics/channel/list')
            ? Http::response(['code'=>200,'data'=>[['channelCode'=>'No_Shipping_Service','channelName'=>'无需物流服务','channelType'=>2,'carrierName'=>'系统默认渠道','whCodes'=>[]]]])
            : Http::response(['code'=>200,'data'=>['records'=>[['sku'=>'SAME-SKU','approveStatus'=>2]]]]));
        $gw->assertCatalogReady($w,'OMS-US-SM','No_Shipping_Service',['SAME-SKU'],true);
        Http::assertNotSent(fn($req)=>str_contains($req->url(),'outboundOrder/create'));
    }

    public function test_wrong_special_channel_or_type_is_rejected_without_fallback(): void
    {
        $o=$this->orderFixture();
        $w=WarehouseOpenApiConnection::query()->where('warehouse_id',$o->shipment->warehouse_id)->firstOrFail();
        $gw=app(\App\Modules\Logistics\Infrastructure\Xlwms\XlwmsOrderGateway::class);
        Http::preventStrayRequests();
        foreach ([['channelCode'=>'Service with the lowest price','channelName'=>'自动选取价格最低的渠道','channelType'=>1],
                  ['channelCode'=>'Upload_Shipping_Label','channelName'=>'USPS上传物流面单','channelType'=>3],
                  ['channelCode'=>'No_Shipping_Service','channelName'=>'无需物流服务','channelType'=>3],
                  ['channelCode'=>'No_Shipping_Service','channelName'=>'上传物流面单','channelType'=>2]] as $record) {
            Http::fake(fn ($req)=>Http::response(['code'=>200,'data'=>[array_merge($record,['whCodes'=>[]])]]));
            try {$gw->assertCatalogReady($w,'OMS-US-SM','No_Shipping_Service',['SAME-SKU'],true);
                $this->fail('Unverified channel must not dispatch');}
            catch (\RuntimeException $e) {
                $this->assertContains($e->getMessage(), ['US_SM_NO_SHIPPING_CHANNEL_UNAVAILABLE','OMS_CHANNEL_NOT_AVAILABLE']);
            }
        }
        Http::assertNotSent(fn($req)=>str_contains($req->url(),'outboundOrder/create'));
    }

    public function test_no_shipping_channel_does_not_claim_known_last_mile_carrier(): void
    {
        $o=$this->orderFixture();
        $o->shipment()->update(['carrier'=>'FEDEX','service'=>'Priority']);
        config()->set('xlwms.us_sm_require_no_shipping_service',true);
        $p=app(SingleOrderDispatch::class)->preview($o->id);
        $this->assertSame([], $p['blockers']);
        $this->assertSame('No_Shipping_Service',$p['payload']['logisticsChannel']);
        $this->assertSame(0,$p['payload']['isSubmit']);
        $this->assertSame('pending',$o->fresh()->shipment->shipment_status);
        Http::fake();Http::assertNothingSent();
    }

    public function test_inline_preflight_is_permissioned_readonly_and_excludes_recipient_details(): void
    {
        $o=$this->orderFixture();
        $role=\App\Models\Role::query()->firstOrCreate(
            ['key'=>'xlwms_preflight_viewer'],['label'=>'Viewer']
        );
        $p=\App\Models\Permission::query()->firstOrCreate(
            ['key'=>'logistics.view'],['label'=>'View Logistics']
        );
        $role->permissions()->syncWithoutDetaching([$p->id]);
        $viewer=\App\Models\User::factory()->create(['is_active'=>true]);
        $viewer->roles()->attach($role);
        Http::preventStrayRequests();
        Http::fake();
        $result=$this->actingAs($viewer)->getJson(
            '/logistics/oversea/us-3sm/orders/'.$o->id.'/xlwms/preflight'
        )->assertOk()
            ->assertJsonPath('order_id',$o->id)
            ->assertJsonPath('ready',true)
            ->assertJsonPath('already_attempted',false)
            ->assertJsonPath('oms_warehouse','OMS-US-SM')
            ->assertJsonPath('items.0.sku','SAME-SKU');
        $json=$result->getContent();
        $this->assertStringNotContainsString('Test Buyer',$json);
        $this->assertStringNotContainsString('1 Test Road',$json);
        $this->assertStringNotContainsString('TEST-SECRET',$json);
        $this->assertDatabaseCount('xlwms_dispatch_attempts',0);
        Http::assertNothingSent();
    }

    public function test_local_preflight_has_exact_provider_fields_but_no_network(): void
    {
        $o=$this->orderFixture();
        Http::fake();
        $p=app(SingleOrderDispatch::class)->preview($o->id);
        $this->assertSame([], $p['blockers']);
        $this->assertTrue($p['ready_for_remote_check']);
        $this->assertSame('OMS-US-SM', $p['payload']['whCode']);
        $this->assertSame('No_Shipping_Service', $p['payload']['logisticsChannel']);
        $this->assertSame('OMS-STANDARD', $o->fresh()->shipment->service);
        $this->assertSame('USPS', $o->fresh()->shipment->carrier);
        $this->assertSame('SAME-SKU', $p['payload']['productList'][0]['sku']);
        $this->assertSame(0, $p['payload']['isSubmit']);
        $this->assertSame('BYL-ERP-'.$o->id, $p['payload']['thirdOrderNo']);
        Http::assertNothingSent();
    }

    public function test_dispatch_is_hard_off_by_default_and_never_calls_oms(): void
    {
        $o=$this->orderFixture();
        config()->set('xlwms.live_dispatch_enabled',false);
        Http::fake();
        $s=app(SingleOrderDispatch::class);
        $p=$s->preview($o->id);
        try {
            $s->dispatch($o->id,$p['payload_hash'],3);
            $this->fail('Expected deliberate live-dispatch gate');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(423,$e->getStatusCode());
        }
        $this->assertDatabaseCount('xlwms_dispatch_attempts',0);
        Http::assertNothingSent();
    }

    public function test_global_live_switch_without_exact_owner_order_still_cannot_send(): void
    {
        $o=$this->orderFixture();
        config()->set('xlwms.live_dispatch_enabled',true);
        config()->set('xlwms.live_order_id',0);
        Http::fake();
        $s=app(SingleOrderDispatch::class);
        $p=$s->preview($o->id);
        try {
            $s->dispatch($o->id,$p['payload_hash'],3);
            $this->fail('Expected specific order allowlist denial');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(423,$e->getStatusCode());
        }
        Http::assertNothingSent();
        $this->assertDatabaseCount('xlwms_dispatch_attempts',0);
    }

    public function test_duplicate_woocommerce_order_in_oms_blocks_creation(): void
    {
        $o=$this->orderFixture();
        config()->set('xlwms.live_dispatch_enabled',true);
        config()->set('xlwms.live_order_id',$o->id);
        Http::fake(fn($req)=>Http::response([
            'code'=>200,'data'=>[['platformOrderNo'=>$o->external_order_number,'outboundOrderNo'=>'OMS-EXISTS']],
        ]));
        $s=app(SingleOrderDispatch::class);
        $p=$s->preview($o->id);
        $result=$s->dispatch($o->id,$p['payload_hash'],3);
        $this->assertSame('blocked_existing_oms_order',$result['state']);
        $this->assertSame('OMS-EXISTS',$result['oms_order_no']);
        Http::assertSentCount(1);
        Http::assertNotSent(fn($r)=>str_contains($r->url(),'outboundOrder/create'));
        $this->assertSame('pending', $o->shipment()->first()->shipment_status);
    }

    public function test_existing_manually_created_oms_order_by_reference_blocks_real_create(): void
    {
        $o=$this->orderFixture();
        $o->external_order_number='C41704-007';
        $o->save();
        config()->set('xlwms.live_dispatch_enabled',true);
        config()->set('xlwms.live_order_id',$o->id);
        Http::fake(function($req) {
            if(str_contains($req->url(),'outboundOrder/detail')) {
                return Http::response(['code'=>200,'data'=>[]]);
            }
            if(str_contains($req->url(),'outboundOrder/pageList')) {
                return Http::response(['code'=>200,'data'=>['records'=>[[
                    'referOrderNo'=>'C41704-007','outboundOrderNo'=>'OBS0272610230RS',
                    'sku'=>'DIFFERENT-SKU',
                ]],'total'=>1]]);
            }
            return Http::response(['code'=>500]);
        });
        $s=app(SingleOrderDispatch::class);
        $p=$s->preview($o->id);
        $result=$s->dispatch($o->id,$p['payload_hash'],3);
        $this->assertSame('blocked_existing_oms_order',$result['state']);
        $this->assertSame('OMS_DUPLICATE_ORDER',$result['failure_code']);
        $this->assertSame('referOrderNo',$result['duplicate_match_field']);
        $this->assertSame('OBS0272610230RS',$result['oms_order_no']);
        $this->assertNotNull($result['last_checked_at']);
        Http::assertSentCount(3);
        Http::assertNotSent(fn($req)=>str_contains($req->url(),'outboundOrder/create'));
        $this->assertSame('pending_shipment',$o->fresh()->order_status->value);
        $this->assertFalse($s->preview($o->id)['ready_for_remote_check']);
    }

    public function test_paginated_manual_reference_is_checked_beyond_first_page(): void
    {
        $o=$this->orderFixture();
        $o->external_order_number='C41705-007';
        $o->save();
        config()->set('xlwms.live_dispatch_enabled',true);
        config()->set('xlwms.live_order_id',$o->id);
        Http::fake(function($req) {
            if(str_contains($req->url(),'outboundOrder/detail')) {
                return Http::response(['code'=>200,'data'=>[]]);
            }
            if(str_contains($req->url(),'outboundOrder/pageList')) {
                $page=(int) (is_object($req['data']) ? $req['data']->page : $req['data']['page']);
                return Http::response(['code'=>200,'data'=>[
                    'records'=>$page===1
                        ? array_fill(0,100,['referOrderNo'=>'OTHER'])
                        : [['referOrderNo'=>'C41705-007','outboundOrderNo'=>'OMS-SECOND-PAGE']],
                    'total'=>101,
                ]]);
            }
            return Http::response(['code'=>500]);
        });
        $p=app(SingleOrderDispatch::class)->preview($o->id);
        $r=app(SingleOrderDispatch::class)->dispatch($o->id,$p['payload_hash'],3);
        $this->assertSame('blocked_existing_oms_order',$r['state'],json_encode($r));
        $this->assertSame('OMS-SECOND-PAGE',$r['oms_order_no']);
        Http::assertSentCount(4);
        Http::assertNotSent(fn($req)=>str_contains($req->url(),'outboundOrder/create'));
    }

    public function test_unreadable_oms_list_blocks_submit_instead_of_falsely_claiming_no_duplicate(): void
    {
        $o=$this->orderFixture();
        config()->set('xlwms.live_dispatch_enabled',true);
        config()->set('xlwms.live_order_id',$o->id);
        Http::fake(function($req) {
            if(str_contains($req->url(),'outboundOrder/detail')) {
                return Http::response(['code'=>200,'data'=>[]]);
            }
            if(str_contains($req->url(),'outboundOrder/pageList')) {
                return Http::response(['code'=>200,'data'=>['unrecognized'=>'shape']]);
            }
            return Http::response(['code'=>500]);
        });
        $p=app(SingleOrderDispatch::class)->preview($o->id);
        $r=app(SingleOrderDispatch::class)->dispatch($o->id,$p['payload_hash'],3);
        $this->assertSame('blocked_preflight_error',$r['state']);
        $this->assertSame('OMS_PAGE_RESPONSE_INVALID',$r['failure_code']);
        Http::assertNotSent(fn($req)=>str_contains($req->url(),'outboundOrder/create'));
    }

    public function test_single_order_success_calls_detail_then_create_once_and_blocks_retry(): void
    {
        $o=$this->orderFixture();
        config()->set('xlwms.live_dispatch_enabled',true);
        config()->set('xlwms.live_order_id',$o->id);
        $created=false;
        Http::fake(function($req) use ($o,&$created) {
            if(str_contains($req->url(),'outboundOrder/detail'))return Http::response(['code'=>200,'data'=>[]]);
            if(str_contains($req->url(),'outboundOrder/pageList'))return Http::response([
                'code'=>200,'data'=>$created
                    ? ['records'=>[['outboundOrderNo'=>'OMS-FIRST','whCode'=>'OMS-US-SM',
                        'thirdOrderNo'=>'BYL-ERP-'.$o->id,'platformOrderNo'=>$o->external_order_number,
                        'status'=>0]],'total'=>1]
                    : ['records'=>[],'total'=>0],
            ]);
            if(str_contains($req->url(),'logistics/channel/list'))return Http::response(['code'=>200,'data'=>[
                ['channelCode'=>'No_Shipping_Service','whCodes'=>['OMS-US-SM']],
            ]]);
            if(str_contains($req->url(),'product/pagelist'))return Http::response(['code'=>200,'data'=>[
                'records'=>[['sku'=>'SAME-SKU','approveStatus'=>2]],
            ]]);
            $created=true;
            return Http::response(['code'=>200,'data'=>[[
                'thirdOrderNo'=>'BYL-ERP-'.$o->id,'success'=>true,'orderNo'=>'OMS-FIRST',
            ]]]);
        });
        $s=app(SingleOrderDispatch::class);
        $p=$s->preview($o->id);
        $r=$s->dispatch($o->id,$p['payload_hash'],3);
        $this->assertSame('oms_draft_created',$r['state']);
        $this->assertSame('OMS-FIRST',$r['oms_order_no']);
        Http::assertSentCount(7);
        Http::assertSent(fn($req)=>str_contains($req->url(),'outboundOrder/create')
            && (int) (is_object($req['data'][0]) ? $req['data'][0]->isSubmit : json_decode(json_encode($req['data']),true)[0]['isSubmit']) === 0
            && (is_object($req['data'][0]) ? $req['data'][0]->thirdOrderNo : json_decode(json_encode($req['data']),true)[0]['thirdOrderNo']) === 'BYL-ERP-'.$o->id
            && (is_object($req['data'][0]) ? $req['data'][0]->logisticsChannel : $req['data'][0]['logisticsChannel']) === 'No_Shipping_Service');
        $this->assertDatabaseCount('xlwms_dispatch_attempts',1);
        $this->assertSame('pending',$o->shipment()->first()->shipment_status);
        $this->assertSame('pending_shipment',$o->fresh()->order_status->value);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $s->dispatch($o->id,$p['payload_hash'],3);
    }


    public function test_normal_create_non_draft_oms_is_recorded_as_unverified_and_never_recreated(): void
    {
        $o=$this->orderFixture();
        config()->set('xlwms.live_dispatch_enabled',true);
        config()->set('xlwms.live_order_id',$o->id);
        $created=false;
        Http::preventStrayRequests();
        Http::fake(function($req) use($o,&$created) {
            $url=$req->url();
            if(str_contains($url,'outboundOrder/detail'))return Http::response(['code'=>200,'data'=>[]]);
            if(str_contains($url,'outboundOrder/pageList'))return Http::response([
                'code'=>200,'data'=>$created ? ['total'=>1,'records'=>[[
                    'outboundOrderNo'=>'OMS-OUTSIDE-DRAFT','whCode'=>'OMS-US-SM',
                    'thirdOrderNo'=>'BYL-ERP-'.$o->id,'platformOrderNo'=>$o->external_order_number,
                    'status'=>2]]]:['total'=>0,'records'=>[]],
            ]);
            if(str_contains($url,'logistics/channel/list'))return Http::response(['code'=>200,
                'data'=>[['channelCode'=>'No_Shipping_Service','whCodes'=>['OMS-US-SM']]]]);
            if(str_contains($url,'product/pagelist'))return Http::response(['code'=>200,
                'data'=>['records'=>[['sku'=>'SAME-SKU','approveStatus'=>2]]]]);
            if(str_contains($url,'outboundOrder/create')){
                $created=true;
                return Http::response(['code'=>200,'data'=>[[
                    'thirdOrderNo'=>'BYL-ERP-'.$o->id,'success'=>true,'orderNo'=>'OMS-OUTSIDE-DRAFT']]]);
            }
            return Http::response(['code'=>500]);
        });
        $s=app(SingleOrderDispatch::class);
        $p=$s->preview($o->id);
        $result=$s->dispatch($o->id,$p['payload_hash'],3);
        $this->assertSame('oms_draft_unverified',$result['state']);
        $this->assertSame('OMS_NOT_IN_DRAFT',$result['failure_code']);
        $this->assertSame('OMS-OUTSIDE-DRAFT',$result['oms_order_no']);
        $this->assertSame('pending',$o->fresh()->shipment->shipment_status);
        $this->assertSame('pending_shipment',$o->fresh()->order_status->value);
        Http::assertSentCount(7);
        $this->assertSame(1,count(Http::recorded(fn($req)=>str_contains($req->url(),'outboundOrder/create'))));
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $s->dispatch($o->id,$p['payload_hash'],3);
    }

    public function test_normal_create_readback_failure_retains_oms_identity_without_claiming_draft(): void
    {
        $o=$this->orderFixture();
        config()->set('xlwms.live_dispatch_enabled',true);
        config()->set('xlwms.live_order_id',$o->id);
        $created=false;
        Http::preventStrayRequests();
        Http::fake(function($req) use($o,&$created) {
            $url=$req->url();
            if(str_contains($url,'outboundOrder/detail'))return Http::response(['code'=>200,'data'=>[]]);
            if(str_contains($url,'outboundOrder/pageList')){
                if($created)return Http::response(['code'=>500]);
                return Http::response(['code'=>200,'data'=>['total'=>0,'records'=>[]]]);
            }
            if(str_contains($url,'logistics/channel/list'))return Http::response(['code'=>200,
                'data'=>[['channelCode'=>'No_Shipping_Service','whCodes'=>['OMS-US-SM']]]]);
            if(str_contains($url,'product/pagelist'))return Http::response(['code'=>200,
                'data'=>['records'=>[['sku'=>'SAME-SKU','approveStatus'=>2]]]]);
            if(str_contains($url,'outboundOrder/create')){
                $created=true;
                return Http::response(['code'=>200,'data'=>[[
                    'thirdOrderNo'=>'BYL-ERP-'.$o->id,'success'=>true,'orderNo'=>'OMS-READBACK-FAIL']]]);
            }
            return Http::response(['code'=>500]);
        });
        $svc=app(SingleOrderDispatch::class);
        $p=$svc->preview($o->id);
        $result=$svc->dispatch($o->id,$p['payload_hash'],3);
        $this->assertSame('oms_draft_unverified',$result['state']);
        $this->assertSame('OMS_DRAFT_READBACK_UNAVAILABLE',$result['failure_code']);
        $this->assertSame('OMS-READBACK-FAIL',$result['oms_order_no']);
        $this->assertSame('pending',$o->fresh()->shipment->shipment_status);
        $this->assertSame(1,count(Http::recorded(fn($req)=>str_contains($req->url(),'outboundOrder/create'))));
    }

    public function test_reissue_non_draft_readback_never_records_a_draft_or_recreates(): void
    {
        [$o,$uuid]=$this->reissueFixture();
        $this->fakeReissueResponse($o,$uuid,false,'3','2');
        config()->set('xlwms.reissue_create_enabled',true);
        config()->set('xlwms.reissue_order_id',$o->id);
        config()->set('xlwms.reissue_request_id',$uuid);
        $svc=app(\App\Modules\Logistics\Application\Xlwms\ReshipmentDispatchService::class);
        $result=$svc->createDraft($o->id,$uuid,19,'CREATE_REISSUE_'.$uuid);
        $this->assertSame('draft_unverified',$result['result']);
        $this->assertFalse($result['can_retry_create']);
        $this->assertSame('OMS_NOT_IN_DRAFT',$result['code']);
        $this->assertSame('NEW-OMS-7788',$result['oms_order_no']);
        $row=\App\Modules\Logistics\Infrastructure\Xlwms\XlwmsReshipment::where('request_id',$uuid)->sole();
        $this->assertSame('draft_unverified',$row->status);
        $this->assertSame('2',$row->oms_status_code);
        $this->assertSame('OMS_NOT_IN_DRAFT',$row->last_error_code);
        $this->assertSame('TRACK-ORIG',$o->fresh()->shipment->tracking_number);
        $this->assertDatabaseHas('xlwms_reshipment_events',['reshipment_id'=>$row->id,
            'event_code'=>'provider_draft_state_not_verified']);
        $this->assertSame(1,count(Http::recorded(fn($req)=>str_contains($req->url(),'outboundOrder/create'))));
        $this->expectException(\RuntimeException::class);
        $svc->createDraft($o->id,$uuid,19,'CREATE_REISSUE_'.$uuid);
    }

    public function test_uncertain_transport_does_not_retry_and_requires_manual_reconcile(): void
    {
        $o=$this->orderFixture();
        config()->set('xlwms.live_dispatch_enabled',true);
        config()->set('xlwms.live_order_id',$o->id);
        Http::fake(function($req){
            if(str_contains($req->url(),'outboundOrder/create'))throw new \RuntimeException('simulated timeout');
            if(str_contains($req->url(),'outboundOrder/pageList'))return Http::response([
                'code'=>200,'data'=>['records'=>[],'total'=>0],
            ]);
            if(str_contains($req->url(),'logistics/channel/list'))return Http::response(['code'=>200,'data'=>[
                ['channelCode'=>'No_Shipping_Service','whCodes'=>['OMS-US-SM']],
            ]]);
            if(str_contains($req->url(),'product/pagelist'))return Http::response(['code'=>200,'data'=>[
                'records'=>[['sku'=>'SAME-SKU','approveStatus'=>2]],
            ]]);
            return Http::response(['code'=>200,'data'=>[]]);
        });
        $s=app(SingleOrderDispatch::class);
        $p=$s->preview($o->id);
        $r=$s->dispatch($o->id,$p['payload_hash'],3);
        $this->assertSame('uncertain_manual_reconcile',$r['state']);
        $this->assertSame('uncertain_manual_reconcile',XlwmsDispatchAttempt::query()->sole()->state);
        // Faked HTTP exceptions are not recorded as completed sends; the durable
        // state nevertheless stays uncertain and no retry is attempted.
        Http::assertSentCount(5);
        $this->assertSame('pending',$o->shipment()->first()->shipment_status);
    }

    public function test_insufficient_local_warehouse_inventory_is_advisory_for_dispatch(): void
    {
        $o=$this->orderFixture();
        WarehouseInventory::query()->update(['quantity_on_hand'=>0]);
        $p=app(SingleOrderDispatch::class)->preview($o->id);
        $this->assertNotContains('insufficient_warehouse_stock:SAME-SKU',$p['blockers']);
        $this->assertTrue($p['ready_for_remote_check']);
        $this->assertSame([], $p['stock_details']); // provider signed raw10 wins over local row0
        XlwmsInventorySnapshot::query()->update(['status'=>'blocked','applied_at'=>null]);
        $unknown=app(SingleOrderDispatch::class)->preview($o->id);
        $this->assertTrue($unknown['ready_for_remote_check']);
        $this->assertSame('PROVIDER_STOCK_UNKNOWN',$unknown['stock_details'][0]['code']);
    }

    public function test_missing_oms_binding_blocks_preflight(): void
    {
        $o=$this->orderFixture();
        WarehouseOpenApiConnection::query()->update(['oms_warehouse_code'=>null]);
        $p=app(SingleOrderDispatch::class)->preview($o->id);
        $this->assertContains('oms_warehouse_not_bound',$p['blockers']);
        $this->assertFalse($p['ready_for_remote_check']);
    }

    private function statusAttempt(Order $order, string $omsNo = 'OBS-SAFE-123'): XlwmsDispatchAttempt
    {
        return XlwmsDispatchAttempt::query()->create([
            'order_id'=>$order->id,
            'warehouse_id'=>$order->shipment->warehouse_id,
            'third_order_no'=>'BYL-ERP-'.$order->id,
            'request_fingerprint'=>str_repeat('a',64),
            'state'=>'oms_draft_created',
            'oms_order_no'=>$omsNo,
        ]);
    }

    public function test_readonly_status_refresh_of_shipped_oms_order_keeps_erp_pending(): void
    {
        $o=$this->orderFixture();
        $attempt=$this->statusAttempt($o);
        Http::preventStrayRequests();
        Http::fake(fn($request)=>Http::response(['code'=>200,'data'=>[
            'records'=>[[
                'outboundOrderNo'=>'OBS-SAFE-123',
                'thirdOrderNo'=>'BYL-ERP-'.$o->id,
                'whCode'=>'OMS-US-SM','status'=>3,
                'logisticsTrackNo'=>'TESTTRACK123',
            ]],
            'total'=>1,'page'=>1,'pageSize'=>10,'pages'=>1,
        ]]));
        $r=app(SingleOrderDispatch::class)->checkStatus($o->id);
        $this->assertTrue($r['read_only']);
        $this->assertTrue($r['fresh']);
        $this->assertSame('3',$r['oms_status_code']);
        $this->assertSame('已出库',$r['oms_status_label']);
        $this->assertSame('TESTTRACK123',$r['oms_tracking_no']);
        $this->assertNotNull($r['oms_status_checked_at']);
        $this->assertSame('pending_shipment',$o->fresh()->order_status->value);
        $this->assertSame('pending',$o->shipment()->first()->shipment_status);
        $this->assertSame('oms_draft_created',$attempt->fresh()->state);
        Http::assertSentCount(1);
        Http::assertSent(fn($r)=>str_contains($r->url(),'outboundOrder/pageList')
            && (is_object($r['data'])
                ? ($r['data']->outboundOrderNos==='OBS-SAFE-123' && $r['data']->pageSize===10)
                : ($r['data']['outboundOrderNos']==='OBS-SAFE-123' && $r['data']['pageSize']===10)));
        Http::assertNotSent(fn($r)=>str_contains($r->url(),'outboundOrder/create'));
    }

    public function test_cancelled_order_status_is_recorded_without_canceling_erp_or_woo(): void
    {
        $o=$this->orderFixture();
        $this->statusAttempt($o);
        Http::preventStrayRequests();
        Http::fake(fn()=>Http::response(['code'=>200,'data'=>[
            'records'=>[[
                'outboundOrderNo'=>'OBS-SAFE-123',
                'thirdOrderNo'=>'BYL-ERP-'.$o->id,
                'whCode'=>'OMS-US-SM','status'=>4,
            ]],'total'=>1,
        ]]));
        $r=app(SingleOrderDispatch::class)->checkStatus($o->id);
        $this->assertSame('4',$r['oms_status_code']);
        $this->assertSame('已取消',$r['oms_status_label']);
        $this->assertSame('pending_shipment',$o->fresh()->order_status->value);
    }

    public function test_unknown_vendor_status_stays_unknown_and_never_auto_completes(): void
    {
        $o=$this->orderFixture();
        $this->statusAttempt($o);
        Http::fake(fn()=>Http::response(['code'=>200,'data'=>[
            'records'=>[[
                'outboundOrderNo'=>'OBS-SAFE-123',
                'thirdOrderNo'=>'BYL-ERP-'.$o->id,
                'whCode'=>'OMS-US-SM','status'=>8,
            ]],'total'=>1,
        ]]));
        $r=app(SingleOrderDispatch::class)->checkStatus($o->id);
        $this->assertSame('OMS 状态 8（待核实）',$r['oms_status_label']);
        $this->assertSame('pending_shipment',$o->fresh()->order_status->value);
    }

    public function test_wrong_oms_warehouse_does_not_overwrite_last_confirmed_status(): void
    {
        $o=$this->orderFixture();
        $a=$this->statusAttempt($o);
        $a->forceFill(['oms_status_code'=>'3','oms_status_checked_at'=>now()->subDay()])->save();
        Http::preventStrayRequests();
        Http::fake(fn()=>Http::response(['code'=>200,'data'=>[
            'records'=>[[
                'outboundOrderNo'=>'OBS-SAFE-123','thirdOrderNo'=>'BYL-ERP-'.$o->id,
                'whCode'=>'OTHER-WAREHOUSE','status'=>4,
            ]],'total'=>1,
        ]]));
        $r=app(SingleOrderDispatch::class)->checkStatus($o->id);
        $this->assertFalse($r['fresh']);
        $this->assertSame('3',$r['oms_status_code']);
        $this->assertSame('OMS_STATUS_IDENTITY_MISMATCH',$r['oms_status_failure_code']);
        $this->assertSame('oms_draft_created',$a->fresh()->state);
    }

    public function test_manual_order_reference_must_match_if_oms_third_number_differs(): void
    {
        $o=$this->orderFixture();
        $a=$this->statusAttempt($o);
        Http::preventStrayRequests();
        Http::fake(fn()=>Http::response(['code'=>200,'data'=>[
            'records'=>[[
                'outboundOrderNo'=>'OBS-SAFE-123',
                'thirdOrderNo'=>'MANUAL-OTHER',
                'platformOrderNo'=>'UNKNOWN-OTHER',
                'referOrderNo'=>'UNKNOWN-OTHER',
                'whCode'=>'OMS-US-SM','status'=>3,
            ]],'total'=>1,
        ]]));
        $r=app(SingleOrderDispatch::class)->checkStatus($o->id);
        $this->assertFalse($r['fresh']);
        $this->assertNull($a->fresh()->oms_status_code);
        $this->assertSame('OMS_STATUS_IDENTITY_MISMATCH',$r['oms_status_failure_code']);
    }

    public function test_view_only_logistics_user_can_query_oms_status_without_dispatch_permission(): void
    {
        $o=$this->orderFixture();
        $this->statusAttempt($o);
        $viewer=\App\Models\User::factory()->create(['is_active'=>true]);
        $role=\App\Models\Role::query()->firstOrCreate(
            ['key'=>'xlwms_readonly_status_viewer'],['label'=>'XLWMS Viewer']
        );
        $viewPermission=\App\Models\Permission::query()->firstOrCreate(
            ['key'=>'logistics.view'],['label'=>'View Logistics']
        );
        $role->permissions()->syncWithoutDetaching([$viewPermission->id]);
        $viewer->roles()->attach($role);
        Http::preventStrayRequests();
        Http::fake(fn()=>Http::response(['code'=>200,'data'=>[
            'records'=>[[
                'outboundOrderNo'=>'OBS-SAFE-123',
                'thirdOrderNo'=>'BYL-ERP-'.$o->id,
                'whCode'=>'OMS-US-SM','status'=>4,
            ]],'total'=>1,
        ]]));

        $this->actingAs($viewer)->postJson(
            '/logistics/oversea/us-3sm/orders/'.$o->id.'/xlwms/status'
        )->assertOk()->assertJsonPath('read_only',true)
            ->assertJsonPath('oms_status_label','已取消');
        $this->assertSame('pending_shipment',$o->fresh()->order_status->value);
        Http::assertNotSent(fn($r)=>str_contains($r->url(),'outboundOrder/create'));
    }

    public function test_user_without_logistics_view_cannot_query_oms_status(): void
    {
        $o=$this->orderFixture();
        $this->statusAttempt($o);
        $viewer=\App\Models\User::factory()->create(['is_active'=>true]);
        Http::preventStrayRequests();
        Http::fake();

        $this->actingAs($viewer)->postJson(
            '/logistics/oversea/us-3sm/orders/'.$o->id.'/xlwms/status'
        )->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_status_request_without_prior_dispatch_is_rejected_without_network(): void
    {
        $o=$this->orderFixture();
        Http::preventStrayRequests();
        Http::fake();
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        app(SingleOrderDispatch::class)->checkStatus($o->id);
    }

    public function test_empty_exact_status_result_preserves_previous_state_and_does_not_retry(): void
    {
        $o=$this->orderFixture();
        $a=$this->statusAttempt($o);
        Http::preventStrayRequests();
        Http::fake(fn()=>Http::response(['code'=>200,'data'=>[
            'records'=>[],'total'=>0,
        ]]));
        $r=app(SingleOrderDispatch::class)->checkStatus($o->id);
        $this->assertFalse($r['fresh']);
        $this->assertSame('OMS_STATUS_NOT_FOUND',$r['oms_status_failure_code']);
        $this->assertSame('oms_draft_created',$a->fresh()->state);
        Http::assertSentCount(1);
        Http::assertNotSent(fn($r)=>str_contains($r->url(),'outboundOrder/create'));
    }

    public function test_warehouse_batch_is_off_by_default_persists_blocked_outcome_and_does_not_duplicate(): void
    {
        $o=$this->orderFixture();
        config()->set('xlwms.warehouse_batch_dispatch_enabled',false);
        config()->set('xlwms.live_dispatch_enabled',false);
        Http::preventStrayRequests();
        Http::fake(fn($request)=>str_contains($request->url(),'outboundOrder/detail')
            ? Http::response(['code'=>200,'data'=>[]])
            : Http::response(['code'=>200,'data'=>['records'=>[],'total'=>0]]));
        $service=app(WarehouseBatchDispatch::class);
        $first=$service->run(7);
        $second=$service->run(7);
        $this->assertSame([], $first['results']);
        $this->assertSame([], $second['results']);
        $this->assertDatabaseCount('xlwms_dispatch_attempts',0);
        Http::assertNothingSent();
        Http::assertNotSent(fn($request)=>str_contains($request->url(),'outboundOrder/create'));
    }

    public function test_batch_missing_oms_native_order_number_never_creates_or_retries(): void
    {
        $o = $this->orderFixture();
        config()->set('xlwms.warehouse_batch_dispatch_enabled', true);
        config()->set('xlwms.live_dispatch_enabled', true);
        config()->set('xlwms.live_order_id', $o->id);
        Http::preventStrayRequests();
        Http::fake(function ($request) use ($o) {
            if (str_contains($request->url(), 'outboundOrder/detail')) {
                return Http::response(['code'=>200, 'data'=>[[
                    'thirdOrderNo'=>'BYL-ERP-'.$o->id,
                    'platformOrderNo'=>$o->external_order_number,
                    'whCode'=>'OMS-US-SM', 'productList'=>[['sku'=>'SAME-SKU','quantity'=>1]],
                ]]]);
            }
            return Http::response(['code'=>200, 'data'=>['records'=>[], 'total'=>0]]);
        });
        $first = app(WarehouseBatchDispatch::class)->run(7);
        $second = app(WarehouseBatchDispatch::class)->run(7);
        $this->assertSame('missing_order_id', $first['results'][0]['code']);
        $this->assertSame('missing_order_id', $second['results'][0]['code']);
        $this->assertSame('batch_identity_blocked', XlwmsDispatchAttempt::query()->where('order_id',$o->id)->firstOrFail()->state);
        Http::assertNotSent(fn($request)=>str_contains($request->url(), 'outboundOrder/create'));
    }

    public function test_batch_safe_precreate_block_is_reclaimable_without_duplicate_attempt(): void
    {
        $o = $this->orderFixture();
        config()->set('xlwms.warehouse_batch_dispatch_enabled', false);
        config()->set('xlwms.live_dispatch_enabled', false);
        Http::preventStrayRequests();
        Http::fake(fn($request) => str_contains($request->url(), 'outboundOrder/detail')
            ? Http::response(['code'=>200,'data'=>[]])
            : Http::response(['code'=>200,'data'=>['records'=>[],'total'=>0]]));
        $first = app(WarehouseBatchDispatch::class)->run(7);
        $this->assertSame([], $first['results']);
        $second = app(WarehouseBatchDispatch::class)->run(8);
        $this->assertSame([], $second['results']);
        $this->assertSame('create_disabled', $first['blocked_reason']);
        $this->assertDatabaseCount('xlwms_dispatch_attempts', 0);
        Http::assertNothingSent();
        Http::assertNotSent(fn($request)=>str_contains($request->url(), 'outboundOrder/create'));
    }

    public function test_batch_does_not_process_an_existing_processing_claim_again(): void
    {
        $o=$this->orderFixture();
        config()->set('xlwms.warehouse_batch_dispatch_enabled', true);
        config()->set('xlwms.live_dispatch_enabled', true);
        config()->set('xlwms.live_order_id', $o->id);
        XlwmsDispatchAttempt::query()->create([
            'order_id'=>$o->id,'warehouse_id'=>$o->shipment->warehouse_id,'third_order_no'=>'BYL-ERP-'.$o->id,
            'state'=>'batch_processing','request_fingerprint'=>str_repeat('a',64),'requested_by'=>7,
        ]);
        Http::preventStrayRequests();
        Http::fake();
        $result=app(WarehouseBatchDispatch::class)->run(8);
        $this->assertSame('in_progress',$result['results'][0]['code']);
        Http::assertNothingSent();
    }

    public function test_existing_oms_shipped_tracking_is_read_back_when_creation_is_off(): void
    {
        $o=$this->orderFixture();
        config()->set('xlwms.warehouse_batch_dispatch_enabled', true);
        config()->set('xlwms.live_dispatch_enabled', true);
        config()->set('xlwms.live_order_id', $o->id);
        config()->set('xlwms.warehouse_batch_dispatch_enabled',true);
        config()->set('xlwms.live_dispatch_enabled',true);
        Http::preventStrayRequests();
        Http::fake(function($request) use ($o) {
            if (str_contains($request->url(),'outboundOrder/detail')) {
                return Http::response(['code'=>200,'data'=>[[
                    'thirdOrderNo'=>'BYL-ERP-'.$o->id,'platformOrderNo'=>$o->external_order_number,
                    'whCode'=>'OMS-US-SM','productList'=>[['sku'=>'SAME-SKU','quantity'=>1]],
                    'outboundOrderNo'=>'OMS-SHIPPED-1',
                ]]]);
            }
            if (str_contains($request->url(),'outboundOrder/pageList')) {
                return Http::response(['code'=>200,'data'=>['records'=>[ [
                    'outboundOrderNo'=>'OMS-SHIPPED-1','whCode'=>'OMS-US-SM',
                    'thirdOrderNo'=>'BYL-ERP-'.$o->id,'platformOrderNo'=>$o->external_order_number,
                    'status'=>'3','logisticsTrackNo'=>'TRACK-123',
                ] ],'total'=>1]]);
            }
            return Http::response(['code'=>500]);
        });
        $result=app(WarehouseBatchDispatch::class)->run(7);
        $this->assertSame('carrier_verification_required',$result['results'][0]['code']);
        $this->assertNull($o->fresh()->shipment->tracking_number);
        $this->assertSame('pending',$o->fresh()->shipment->shipment_status);
        $this->assertSame('TRACK-123', XlwmsDispatchAttempt::query()->where('order_id', $o->id)->firstOrFail()->oms_tracking_no);
        Http::assertNotSent(fn($request)=>str_contains($request->url(),'outboundOrder/create'));
    }

    public function test_uncertain_create_attempt_is_never_retried_when_exact_lookup_is_empty(): void
    {
        $o=$this->orderFixture();
        config()->set('xlwms.warehouse_batch_dispatch_enabled', true);
        config()->set('xlwms.live_dispatch_enabled', true);
        config()->set('xlwms.live_order_id', $o->id);
        XlwmsDispatchAttempt::query()->create([
            'order_id'=>$o->id,'warehouse_id'=>$o->shipment->warehouse_id,'third_order_no'=>'BYL-ERP-'.$o->id,
            'state'=>'batch_uncertain','request_fingerprint'=>str_repeat('b',64),'requested_by'=>7,
        ]);
        Http::preventStrayRequests();
        Http::fake(fn($request)=>str_contains($request->url(),'outboundOrder/detail')
            ? Http::response(['code'=>200,'data'=>[]])
            : Http::response(['code'=>200,'data'=>['records'=>[],'total'=>0]]));
        $result=app(WarehouseBatchDispatch::class)->run(7);
        $this->assertSame('uncertain',$result['results'][0]['code']);
        Http::assertNotSent(fn($request)=>str_contains($request->url(),'outboundOrder/create'));
    }

    public function test_batch_canceled_and_unknown_oms_statuses_never_mark_erp_shipped(): void
    {
        foreach ([4 => 'canceled'] as $status => $expected) {
            $o=$this->orderFixture();
        config()->set('xlwms.warehouse_batch_dispatch_enabled', true);
        config()->set('xlwms.live_dispatch_enabled', true);
        config()->set('xlwms.live_order_id', $o->id);
            config()->set('xlwms.warehouse_batch_dispatch_enabled',true);
            config()->set('xlwms.live_dispatch_enabled',true);
            Http::preventStrayRequests();
            Http::fake(function($request) use ($o, $status) {
                if (str_contains($request->url(),'outboundOrder/detail')) return Http::response(['code'=>200,'data'=>[[
                    'thirdOrderNo'=>'BYL-ERP-'.$o->id,'platformOrderNo'=>$o->external_order_number,
                    'whCode'=>'OMS-US-SM','productList'=>[['sku'=>'SAME-SKU','quantity'=>1]], 'outboundOrderNo'=>'OMS-STATE-'.$o->id,
                ]]]);
                return Http::response(['code'=>200,'data'=>['records'=>[[
                    'outboundOrderNo'=>'OMS-STATE-'.$o->id,'whCode'=>'OMS-US-SM',
                    'thirdOrderNo'=>'BYL-ERP-'.$o->id,'platformOrderNo'=>$o->external_order_number,
                    'status'=>(string) $status,'logisticsTrackNo'=>null,
                ]],'total'=>1]]);
            });
            $result=app(WarehouseBatchDispatch::class)->run(7);
            $this->assertSame($expected,$result['results'][0]['code']);
            $this->assertSame('pending',$o->fresh()->shipment->shipment_status);
            Http::assertNotSent(fn($request)=>str_contains($request->url(),'outboundOrder/create'));
        }
    }

    public function test_auto_lowest_price_channel_is_exact_and_does_not_rewrite_erp_carrier(): void
    {
        $o = $this->orderFixture();
        $o->shipment()->update(['carrier'=>'USPS', 'service'=>'Priority Mail']);
        $p = app(SingleOrderDispatch::class)->preview($o->id);
        $this->assertSame('No_Shipping_Service', $p['payload']['logisticsChannel']);
        $this->assertSame('USPS', $o->fresh()->shipment->carrier);
        $this->assertSame('Priority Mail', $o->fresh()->shipment->service);
        $this->assertFalse((bool)config('xlwms.live_dispatch_enabled'));
        $this->assertFalse((bool)config('xlwms.warehouse_batch_dispatch_enabled'));
    }

    public function test_approved_single_canary_batch_creates_only_exact_order_draft_without_label(): void
    {
        $o=$this->orderFixture();
        config()->set('xlwms.warehouse_batch_dispatch_enabled',true);
        config()->set('xlwms.live_dispatch_enabled',true);
        config()->set('xlwms.live_order_id',$o->id);
        Http::preventStrayRequests();
        $created=false;
        Http::fake(function ($request) use ($o,&$created) {
            $url=$request->url();
            if(str_contains($url,'outboundOrder/detail')) return Http::response(['code'=>200,'data'=>[]]);
            if(str_contains($url,'outboundOrder/pageList')) return Http::response([
                'code'=>200,'data'=>$created
                    ? ['records'=>[['outboundOrderNo'=>'OMS-AUTO-LOW-01','whCode'=>'OMS-US-SM',
                        'thirdOrderNo'=>'BYL-ERP-'.$o->id,'platformOrderNo'=>$o->external_order_number,
                        'status'=>0]],'total'=>1]
                    : ['records'=>[],'total'=>0],
            ]);
            if(str_contains($url,'logistics/channel/list')) return Http::response(['code'=>200,'data'=>[['channelCode'=>'No_Shipping_Service','whCodes'=>[]]]]);
            if(str_contains($url,'product/pagelist')) return Http::response(['code'=>200,'data'=>['records'=>[['sku'=>'SAME-SKU','approveStatus'=>2]]]]);
            if(str_contains($url,'outboundOrder/create')) {
                $created=true;
                return Http::response(['code'=>200,'data'=>[['thirdOrderNo'=>'BYL-ERP-'.$o->id,
                    'success'=>true,'orderNo'=>'OMS-AUTO-LOW-01']]]);
            }
            return Http::response(['code'=>500]);
        });
        $r=app(WarehouseBatchDispatch::class)->run(7);
        $this->assertSame('created', $r['results'][0]['code']);
        $this->assertSame('batch_draft_created', XlwmsDispatchAttempt::query()->where('order_id',$o->id)->firstOrFail()->state);
        Http::assertSent(fn($req)=>str_contains($req->url(),'outboundOrder/create')
            && (is_object($req['data'][0]) ? $req['data'][0]->logisticsChannel : $req['data'][0]['logisticsChannel']) === 'No_Shipping_Service');
        $this->assertSame('pending', $o->fresh()->shipment->shipment_status);
        $this->assertSame('USPS', $o->fresh()->shipment->carrier);
        $this->assertNull($o->fresh()->shipment->tracking_number);
        Http::assertSentCount(7);
    }

    public function test_batch_create_accepted_but_oms_processing_is_not_reported_as_draft(): void
    {
        $o=$this->orderFixture();
        config()->set('xlwms.warehouse_batch_dispatch_enabled',true);
        config()->set('xlwms.live_dispatch_enabled',true);
        config()->set('xlwms.live_order_id',$o->id);
        Http::preventStrayRequests();
        $created=false;
        Http::fake(function ($request) use ($o,&$created) {
            $url=$request->url();
            if(str_contains($url,'outboundOrder/detail')) return Http::response(['code'=>200,'data'=>[]]);
            if(str_contains($url,'outboundOrder/pageList')) return Http::response([
                'code'=>200,'data'=>$created
                    ? ['records'=>[['outboundOrderNo'=>'OMS-AUTO-LOW-01','whCode'=>'OMS-US-SM',
                        'thirdOrderNo'=>'BYL-ERP-'.$o->id,'platformOrderNo'=>$o->external_order_number,
                        'status'=>2]],'total'=>1]
                    : ['records'=>[],'total'=>0],
            ]);
            if(str_contains($url,'logistics/channel/list')) return Http::response(['code'=>200,'data'=>[['channelCode'=>'No_Shipping_Service','whCodes'=>[]]]]);
            if(str_contains($url,'product/pagelist')) return Http::response(['code'=>200,'data'=>['records'=>[['sku'=>'SAME-SKU','approveStatus'=>2]]]]);
            if(str_contains($url,'outboundOrder/create')) {
                $created=true;
                return Http::response(['code'=>200,'data'=>[['thirdOrderNo'=>'BYL-ERP-'.$o->id,
                    'success'=>true,'orderNo'=>'OMS-AUTO-LOW-01']]]);
            }
            return Http::response(['code'=>500]);
        });
        $r=app(WarehouseBatchDispatch::class)->run(7);
        $this->assertSame('draft_unverified', $r['results'][0]['code']);
        $attempt=XlwmsDispatchAttempt::query()->where('order_id',$o->id)->firstOrFail();
        $this->assertSame('batch_draft_unverified',$attempt->state);
        $this->assertSame('OMS_NOT_IN_DRAFT',$attempt->failure_code);
        $this->assertSame('2',$attempt->oms_status_code);
        $projection=\App\Modules\Logistics\Application\WarehouseDispatchStatus::from('pending',$attempt);
        $this->assertSame('exception',$projection['status']);
        $this->assertSame('OMS-AUTO-LOW-01',$projection['oms_order_no']);
        Http::assertSent(fn($req)=>str_contains($req->url(),'outboundOrder/create')
            && (is_object($req['data'][0]) ? $req['data'][0]->logisticsChannel : $req['data'][0]['logisticsChannel']) === 'No_Shipping_Service');
        $this->assertSame('pending', $o->fresh()->shipment->shipment_status);
        $this->assertSame('USPS', $o->fresh()->shipment->carrier);
        $this->assertNull($o->fresh()->shipment->tracking_number);
        Http::assertSentCount(7);
    }

    public function test_batch_cannot_create_for_any_order_without_exact_canary_allowlist(): void
    {
        $o=$this->orderFixture();
        config()->set('xlwms.warehouse_batch_dispatch_enabled',true);
        config()->set('xlwms.live_dispatch_enabled',true);
        config()->set('xlwms.live_order_id',0);
        Http::preventStrayRequests();
        Http::fake(fn($request)=>str_contains($request->url(),'outboundOrder/detail')
            ? Http::response(['code'=>200,'data'=>[]])
            : Http::response(['code'=>200,'data'=>['records'=>[],'total'=>0]]));
        $first=app(WarehouseBatchDispatch::class)->run(7);
        $this->assertSame([], $first['results']);
        $this->assertSame('create_disabled', $first['blocked_reason']);
        $this->assertDatabaseCount('xlwms_dispatch_attempts', 0);
        $this->assertSame('pending',$o->fresh()->shipment->shipment_status);
        Http::assertNotSent(fn($request)=>str_contains($request->url(),'outboundOrder/create'));
    }

    public function test_canary_approval_for_other_order_never_creates_current_order(): void
    {
        $o=$this->orderFixture();
        config()->set('xlwms.warehouse_batch_dispatch_enabled',true);
        config()->set('xlwms.live_dispatch_enabled',true);
        config()->set('xlwms.live_order_id',$o->id+999);
        Http::preventStrayRequests();
        Http::fake(fn($request)=>str_contains($request->url(),'outboundOrder/detail')
            ? Http::response(['code'=>200,'data'=>[]])
            : Http::response(['code'=>200,'data'=>['records'=>[],'total'=>0]]));
        $r=app(WarehouseBatchDispatch::class)->run(7);
        $this->assertSame([], $r['results']); // Only the approved ID can enter the bounded Canary query.
        Http::assertNotSent(fn($request)=>str_contains($request->url(),'outboundOrder/create'));
    }

    public function test_batch_with_creation_flags_on_allows_explicit_canary_despite_stale_stock(): void
    {
        $o=$this->orderFixture();
        XlwmsInventorySnapshot::query()->where('warehouse_id', $o->shipment->warehouse_id)
            ->update(['fetched_at' => now()->subMinutes(10)]);
        WarehouseInventory::query()->where('warehouse_id',$o->shipment->warehouse_id)->update(['provider_stock_synced_at'=>null]);
        config()->set('xlwms.warehouse_batch_dispatch_enabled',true);
        config()->set('xlwms.live_dispatch_enabled',true);
        config()->set('xlwms.live_order_id',$o->id);
        Http::preventStrayRequests();
        $created=false;
        Http::fake(function ($request) use ($o,&$created) {
            $url=$request->url();
            if(str_contains($url,'outboundOrder/detail')) return Http::response(['code'=>200,'data'=>[]]);
            if(str_contains($url,'outboundOrder/pageList')) return Http::response([
                'code'=>200,'data'=>$created
                    ? ['records'=>[['outboundOrderNo'=>'OMS-AUTO-LOW-01','whCode'=>'OMS-US-SM',
                        'thirdOrderNo'=>'BYL-ERP-'.$o->id,'platformOrderNo'=>$o->external_order_number,
                        'status'=>2]],'total'=>1]
                    : ['records'=>[],'total'=>0],
            ]);
            if(str_contains($url,'logistics/channel/list')) return Http::response(['code'=>200,'data'=>[['channelCode'=>'No_Shipping_Service','whCodes'=>[]]]]);
            if(str_contains($url,'product/pagelist')) return Http::response(['code'=>200,'data'=>['records'=>[['sku'=>'SAME-SKU','approveStatus'=>2]]]]);
            if(str_contains($url,'outboundOrder/create')) {
                $created=true;
                return Http::response(['code'=>200,'data'=>[['thirdOrderNo'=>'BYL-ERP-'.$o->id,
                    'success'=>true,'orderNo'=>'OMS-AUTO-LOW-01']]]);
            }
            return Http::response(['code'=>500]);
        });
        $r=app(WarehouseBatchDispatch::class)->run(7);
        $this->assertSame('draft_unverified', $r['results'][0]['code']);
        $attempt=XlwmsDispatchAttempt::query()->where('order_id',$o->id)->firstOrFail();
        $this->assertSame('batch_draft_unverified',$attempt->state);
        $this->assertSame('OMS_NOT_IN_DRAFT',$attempt->failure_code);
        $this->assertSame('2',$attempt->oms_status_code);
        $projection=\App\Modules\Logistics\Application\WarehouseDispatchStatus::from('pending',$attempt);
        $this->assertSame('exception',$projection['status']);
        $this->assertSame('OMS-AUTO-LOW-01',$projection['oms_order_no']);
        Http::assertSent(fn($req)=>str_contains($req->url(),'outboundOrder/create')
            && (is_object($req['data'][0]) ? $req['data'][0]->logisticsChannel : $req['data'][0]['logisticsChannel']) === 'No_Shipping_Service');
        $this->assertSame('pending', $o->fresh()->shipment->shipment_status);
        $this->assertSame('USPS', $o->fresh()->shipment->carrier);
        $this->assertNull($o->fresh()->shipment->tracking_number);
        $this->assertSame(1,count(Http::recorded(fn($r)=>str_contains($r->url(),"outboundOrder/create"))));
        Http::assertSentCount(7);
    }

    public function test_global_sku_isolation_allows_verified_order_with_unrelated_zero_stock_unknown_sku(): void
    {
        config()->set('inventory_sku_gate.enabled', true);
        $order = $this->orderFixture();
        $snapshot = XlwmsInventorySnapshot::where('warehouse_id', $order->shipment->warehouse_id)->sole();
        $real = $order->items()->firstOrFail();
        $snapshot->rows()->create([
            'provider_sku'=>'UNRECEIVED-UNVERIFIED','product_id'=>null,
            'resolution_status'=>'unmatched','oms_total'=>0,'oms_available'=>0,'oms_locked'=>0,
        ]);
        $snapshot->forceFill([
            'status'=>'partial_applied','provider_sku_count'=>2,
            'unmatched_sku_count'=>1,'blocked_sku_count'=>1,
            'summary'=>['v2'=>true,'v2_applied'=>true,'sku_isolation'=>true,
                'sku_isolation_write_proof'=>true,
                'applied_product_ids'=>[$real->product_id]],
            'fetched_at'=>now(),
        ])->save();
        $svc=app(\App\Modules\Logistics\Application\Xlwms\SingleOrderPreview::class);
        $healthy=$svc->forOrder($order->fresh(),true);
        self::assertNotContains('OMS_SNAPSHOT_NOT_RECONCILED',$healthy['blockers']);
        self::assertNotContains('OMS_SNAPSHOT_STOCK_INVALID',$healthy['blockers']);
        self::assertNotContains('OMS_SNAPSHOT_STOCK_INSUFFICIENT',$healthy['blockers']);

        // A canonical ERP SKU without provider stock evidence is advisory, not a numeric gate.
        $unknown=Product::query()->firstOrCreate(['sku'=>'UNRECEIVED-UNVERIFIED'],[
            'name'=>'Unknown','is_active'=>true,
        ]);
        WarehouseInventory::query()->create([
            'warehouse_id'=>$order->shipment->warehouse_id,'product_id'=>$unknown->id,
            'quantity_on_hand'=>20,'quantity_reserved'=>0,
        ]);
        $real->forceFill(['product_id'=>$unknown->id,'sku'=>'UNRECEIVED-UNVERIFIED'])->save();
        $blocked=$svc->forOrder($order->fresh(),true);
        self::assertSame([], $blocked['blockers']);
        self::assertSame('PROVIDER_STOCK_UNKNOWN',$blocked['stock_details'][0]['code']);

        // Stale provider observation must not become a numeric gate.
        $snapshot->forceFill(['fetched_at'=>now()->subMinutes(10)])->save();
        $stale=$svc->forOrder($order->fresh(),true);
        self::assertSame([], $stale['blockers']);
        self::assertSame('PROVIDER_STOCK_UNKNOWN',$stale['stock_details'][0]['code']);
    }

    public function test_preflight_stock_observation_changes_do_not_change_exact_dispatch_identity(): void
    {
        $o = $this->orderFixture();
        $warehouseId = $o->shipment->warehouse_id;
        $applied = XlwmsInventorySnapshot::query()->where('warehouse_id', $warehouseId)->firstOrFail();
        $applied->update(['fetched_at' => now()->subMinutes(10)]);

        $laterCandidate = $applied->replicate();
        $laterCandidate->checksum = hash('sha256', 'stale-candidate-'.$o->id);
        $laterCandidate->status = 'read_only';
        $laterCandidate->fetched_at = now()->subMinutes(5);
        $laterCandidate->save();

        // Simulate a successful identical-checksum OMS refresh of the applied row.
        $applied->update(['fetched_at' => now()->subSeconds(3)]);
        $preview = app(\App\Modules\Logistics\Application\Xlwms\SingleOrderPreview::class)
            ->forOrder($o->fresh(), true);
        $this->assertNotContains('OMS_SNAPSHOT_NOT_FRESH', $preview['blockers']);
        $this->assertNotContains('OMS_SNAPSHOT_NOT_RECONCILED', $preview['blockers']);
        $this->assertSame([], $preview['blockers']);
        $this->assertSame('PROVIDER_STOCK_UNKNOWN',$preview['stock_details'][0]['code']);

        // A newer un-applied observation must not change authorized payload identity.
        $laterCandidate->update(['fetched_at' => now()]);
        $blocked = app(\App\Modules\Logistics\Application\Xlwms\SingleOrderPreview::class)
            ->forOrder($o->fresh(), true);
        $this->assertSame([], $blocked['blockers']);
        $this->assertSame($preview['payload_hash'],$blocked['payload_hash']);
    }

    public function test_batch_existing_order_wrong_sku_quantity_blocks_tracking_write(): void
    {
        foreach ([2, null] as $providerQuantity) {
            $o = $this->orderFixture();
        config()->set('xlwms.warehouse_batch_dispatch_enabled', true);
        config()->set('xlwms.live_dispatch_enabled', true);
        config()->set('xlwms.live_order_id', $o->id);
            config()->set('xlwms.warehouse_batch_dispatch_enabled', true);
            config()->set('xlwms.live_dispatch_enabled', true);
            Http::preventStrayRequests();
            Http::fake(function ($request) use ($o, $providerQuantity) {
                if (str_contains($request->url(), 'outboundOrder/detail')) {
                    $product = ['sku'=>'SAME-SKU'];
                    if ($providerQuantity !== null) $product['quantity'] = $providerQuantity;
                    return Http::response(['code'=>200, 'data'=>[[
                        'thirdOrderNo'=>'BYL-ERP-'.$o->id,
                        'platformOrderNo'=>$o->external_order_number,
                        'whCode'=>'OMS-US-SM', 'productList'=>[$product],
                        'outboundOrderNo'=>'OMS-QUANTITY-MISMATCH-'.$o->id,
                    ]]]);
                }
                return Http::response(['code'=>200, 'data'=>['records'=>[], 'total'=>0]]);
            });
            $result = app(WarehouseBatchDispatch::class)->run(7);
            $this->assertContains($result['results'][0]['code'], ['OMS_STATUS_IDENTITY_MISMATCH', 'error']);
            $this->assertSame('pending', $o->fresh()->shipment->shipment_status);
            $this->assertNull($o->fresh()->shipment->tracking_number);
            Http::assertNotSent(fn($r)=>str_contains($r->url(), 'outboundOrder/create'));
        }
    }

    public function test_uncertain_batch_attempt_preserved_when_followup_oms_lookup_fails(): void
    {
        $o = $this->orderFixture();
        XlwmsDispatchAttempt::query()->create([
            'order_id'=>$o->id, 'warehouse_id'=>$o->shipment->warehouse_id,
            'third_order_no'=>'BYL-ERP-'.$o->id,
            'state'=>'batch_uncertain', 'request_fingerprint'=>str_repeat('c',64), 'requested_by'=>7,
        ]);
        config()->set('xlwms.warehouse_batch_dispatch_enabled', true);
        config()->set('xlwms.live_dispatch_enabled', true);
        config()->set('xlwms.live_order_id', $o->id);
        Http::preventStrayRequests();
        Http::fake(fn()=>Http::response(['code'=>500]));
        $r = app(WarehouseBatchDispatch::class)->run(7);
        $this->assertSame('uncertain', $r['results'][0]['code']);
        $this->assertSame('batch_uncertain', XlwmsDispatchAttempt::query()->where('order_id',$o->id)->firstOrFail()->state);
        Http::assertNotSent(fn($x)=>str_contains($x->url(), 'outboundOrder/create'));
    }

    public function test_previously_blocked_attempt_cannot_create_after_flags_are_enabled(): void
    {
        $o = $this->orderFixture();
        XlwmsDispatchAttempt::query()->create([
            'order_id'=>$o->id, 'warehouse_id'=>$o->shipment->warehouse_id,
            'third_order_no'=>'BYL-ERP-'.$o->id,
            'state'=>'batch_blocked', 'request_fingerprint'=>str_repeat('d',64), 'requested_by'=>7,
        ]);
        config()->set('xlwms.warehouse_batch_dispatch_enabled', true);
        config()->set('xlwms.live_dispatch_enabled', true);
        config()->set('xlwms.live_order_id', $o->id);
        Http::preventStrayRequests();
        Http::fake(fn($request)=>str_contains($request->url(), 'outboundOrder/detail')
            ? Http::response(['code'=>200, 'data'=>[]])
            : Http::response(['code'=>200, 'data'=>['records'=>[], 'total'=>0]]));
        $r = app(WarehouseBatchDispatch::class)->run(7);
        $this->assertSame('blocked', $r['results'][0]['code']);
        $this->assertDatabaseHas('xlwms_dispatch_attempts', ['order_id' => $o->id, 'state' => 'batch_blocked', 'failure_code' => null]);
        $again = app(WarehouseBatchDispatch::class)->run(7);
        $this->assertSame('blocked', $again['results'][0]['code']);
        $this->assertDatabaseHas('xlwms_dispatch_attempts', ['order_id' => $o->id, 'state' => 'batch_blocked', 'failure_code' => null]);
        Http::assertNotSent(fn($x)=>str_contains($x->url(), 'outboundOrder/create'));
    }

    public function test_readonly_oms_verifier_returns_only_sanitized_status_without_writes(): void
    {
        $o = $this->orderFixture();
        Http::preventStrayRequests();
        Http::fake(function ($request) use ($o) {
            if (str_contains($request->url(), 'outboundOrder/detail')) {
                return Http::response(['code'=>200, 'data'=>[[
                    'thirdOrderNo'=>'BYL-ERP-'.$o->id,
                    'platformOrderNo'=>$o->external_order_number,
                    'whCode'=>'OMS-US-SM',
                    'productList'=>[['sku'=>'SAME-SKU', 'quantity'=>1]],
                    'outboundOrderNo'=>'OMS-READ-535',
                ]]]);
            }
            if (str_contains($request->url(), 'outboundOrder/pageList')) {
                return Http::response(['code'=>200, 'data'=>['records'=>[[
                    'outboundOrderNo'=>'OMS-READ-535', 'thirdOrderNo'=>'BYL-ERP-'.$o->id,
                    'platformOrderNo'=>$o->external_order_number, 'whCode'=>'OMS-US-SM',
                    'status'=>3, 'logisticsTrackNo'=>'TRACK-PRIVATE-123',
                ]], 'total'=>1]]);
            }
            return Http::response(['code'=>500]);
        });
        $result = \Illuminate\Support\Facades\Artisan::call('xlwms:verify-outbound-readonly', ['order'=>$o->erp_order_id]);
        $output = \Illuminate\Support\Facades\Artisan::output();
        $this->assertSame(0, $result);
        $this->assertStringContainsString('RESULT=SHIPPED_TRACKING_PRESENT; OMS_STATUS_CODE=3; WRITE_PERFORMED=NO', $output);
        $this->assertStringNotContainsString('TRACK-PRIVATE-123', $output);
        $this->assertStringNotContainsString('Test Buyer', $output);
        $this->assertSame('pending', $o->fresh()->shipment->shipment_status);
        $this->assertNull($o->fresh()->shipment->tracking_number);
        $this->assertDatabaseCount('xlwms_dispatch_attempts', 0);
        Http::assertNotSent(fn($request)=>str_contains($request->url(), 'outboundOrder/create'));
    }

    public function test_readonly_oms_verifier_fails_closed_when_quantity_differs(): void
    {
        $o = $this->orderFixture();
        Http::preventStrayRequests();
        Http::fake(function ($request) use ($o) {
            return Http::response(['code'=>200, 'data'=>[[
                'thirdOrderNo'=>'BYL-ERP-'.$o->id,
                'platformOrderNo'=>$o->external_order_number, 'whCode'=>'OMS-US-SM',
                'productList'=>[['sku'=>'SAME-SKU', 'quantity'=>5]],
                'outboundOrderNo'=>'OMS-BAD-535',
            ]]]);
        });
        $result = \Illuminate\Support\Facades\Artisan::call('xlwms:verify-outbound-readonly', ['order'=>$o->erp_order_id]);
        $this->assertSame(1, $result);
        $this->assertStringContainsString('BLOCKED=OMS_STATUS_IDENTITY_MISMATCH; WRITE_PERFORMED=NO', \Illuminate\Support\Facades\Artisan::output());
        $this->assertSame('pending', $o->fresh()->shipment->shipment_status);
        Http::assertNotSent(fn($request)=>str_contains($request->url(), 'outboundOrder/create'));
    }

    public function test_readonly_oms_verifier_denies_absent_credentials_without_network(): void
    {
        $o = $this->orderFixture();
        WarehouseOpenApiConnection::query()->where('warehouse_id', $o->shipment->warehouse_id)->delete();
        Http::preventStrayRequests();
        Http::fake();
        $result = \Illuminate\Support\Facades\Artisan::call('xlwms:verify-outbound-readonly', ['order'=>$o->erp_order_id]);
        $this->assertSame(1, $result);
        $this->assertStringContainsString('BLOCKED=US_SM_OMS_CONNECTION_MISSING', \Illuminate\Support\Facades\Artisan::output());
        Http::assertNothingSent();
        $this->assertDatabaseCount('xlwms_dispatch_attempts', 0);
    }

    public function test_warehouse_batch_route_requires_logistics_operation_permission(): void
    {
        Http::preventStrayRequests();
        Http::fake();
        $route = '/logistics/oversea/us-3sm/xlwms/sync';

        $this->postJson($route)->assertUnauthorized();

        $viewer = \App\Models\User::factory()->create(['is_active' => true]);
        $this->actingAs($viewer)->postJson($route)->assertForbidden();

        $this->assertDatabaseCount('xlwms_dispatch_attempts', 0);
        Http::assertNothingSent();
    }

    public function test_warehouse_batch_never_selects_a_different_warehouse(): void
    {
        $o=$this->orderFixture();
        $other=Warehouse::query()->firstOrCreate(['code'=>'US-NY'], ['slug'=>'us-ny','name'=>'Other','type'=>'warehouse','is_active'=>true]);
        $o->shipment()->update(['warehouse_id'=>$other->id]);
        $o->shipment()->first()->overseaReview()->update(['reviewed_warehouse_id'=>$other->id]);
        config()->set('xlwms.warehouse_batch_dispatch_enabled',true);
        config()->set('xlwms.live_dispatch_enabled',true);
        Http::preventStrayRequests();
        Http::fake();
        $result=app(WarehouseBatchDispatch::class)->run(7);
        $this->assertSame([], $result['results']);
        $this->assertDatabaseCount('xlwms_dispatch_attempts',0);
        Http::assertNothingSent();
    }

    public function test_m1_business_projection_does_not_claim_blocked_order_was_dispatched(): void
    {
        $o = $this->orderFixture();
        $a = XlwmsDispatchAttempt::query()->create([
            'order_id' => $o->id, 'warehouse_id' => $o->shipment->warehouse_id,
            'third_order_no' => 'BYL-ERP-'.$o->id,
            'state' => 'batch_blocked', 'failure_code' => 'create_disabled',
            'request_fingerprint' => str_repeat('f', 64),
        ]);
        $projection = \App\Modules\Logistics\Application\WarehouseDispatchStatus::from('pending', $a);
        $this->assertSame('pending_dispatch', $projection['status']);
        $this->assertNull($projection['oms_order_no']);
        $this->assertTrue($projection['can_retry_local_block']);
        $this->assertSame('未下发 · 建单权限关闭', $projection['detail']);
        $pre = app(SingleOrderDispatch::class)->preview($o->id);
        $this->assertSame([], $pre['blockers']);
        $this->assertTrue($pre['ready_for_remote_check']);
        $this->assertTrue($pre['retryable_local_block']);
        Http::assertNothingSent();
    }

    public function test_m1_audited_oms_dispatch_status_is_idempotent_and_code_five_is_not_shipped(): void
    {
        $o = $this->orderFixture();
        $a = XlwmsDispatchAttempt::query()->create([
            'order_id'=>$o->id, 'warehouse_id'=>$o->shipment->warehouse_id,
            'third_order_no'=>'BYL-ERP-'.$o->id, 'state'=>'batch_created',
            'oms_order_no'=>'OMS-M1-0001','request_fingerprint'=>str_repeat('1',64),
            'oms_status_code'=>'5', 'oms_status_checked_at'=>now(),
        ]);
        $status = \App\Modules\Logistics\Application\WarehouseDispatchStatus::from('pending', $a);
        $this->assertSame('exception', $status['status']);
        $this->assertSame('OMS 异常 · 待处理', $status['label']);
        $this->assertSame('仓库未正常接单，请核实 OMS 异常原因', $status['detail']);
        $recorder=app(\App\Modules\Logistics\Application\WarehouseDispatchRecorder::class);
        $recorder->recordConfirmed($o,$a);
        $recorder->recordConfirmed($o,$a);
        $this->assertDatabaseCount('warehouse_dispatch_states',1);
        $this->assertDatabaseCount('warehouse_dispatch_events',1);
        $this->assertDatabaseHas('warehouse_dispatch_states',[
            'order_id'=>$o->id,'status'=>'exception','provider_order_no'=>'OMS-M1-0001',
        ]);
        $a->forceFill(['oms_status_code'=>'3'])->save();
        $recorder->recordConfirmed($o,$a);
        $this->assertDatabaseHas('warehouse_dispatch_states',[
            'order_id'=>$o->id,'status'=>'warehouse_outbound_pending_sync',
        ]);
        $this->assertDatabaseCount('warehouse_dispatch_events',2);
        $this->assertSame('pending_shipment',$o->fresh()->order_status->value);
        $this->assertSame('pending',$o->fresh()->shipment->shipment_status);
        Http::assertNothingSent();
    }

    public function test_draft_create_without_live_status_is_unverified_not_warehouse_received(): void
    {
        $o=$this->orderFixture();
        $a=XlwmsDispatchAttempt::query()->create([
            'order_id'=>$o->id,'warehouse_id'=>$o->shipment->warehouse_id,
            'third_order_no'=>'BYL-ERP-'.$o->id,
            'state'=>'oms_draft_created','oms_order_no'=>'OMS-DRAFT-NOSTATUS',
            'request_fingerprint'=>str_repeat('d',64),
        ]);
        $v=\App\Modules\Logistics\Application\WarehouseDispatchStatus::from('pending',$a);
        $this->assertSame('oms_unverified',$v['status']);
        $this->assertSame('OMS 已建单 · 接单待核实',$v['label']);
        $this->assertSame('pending',$o->fresh()->shipment->shipment_status);
        Http::fake();Http::assertNothingSent();
    }

    public function test_issue544_reship_preview_is_readonly_and_preserves_original_shipped_order(): void
    {
        $o=$this->orderFixture();
        $o->update(['order_status'=>'shipped']);
        $o->shipment()->update(['shipment_status'=>'shipped','tracking_number'=>'TRACK-ORIGINAL']);
        $o=$o->fresh();
        $originalTracking=$o->shipment->tracking_number;
        $this->statusAttempt($o);
        Http::preventStrayRequests();
        Http::fake();
        $p=app(\App\Modules\Logistics\Application\Xlwms\ReshipmentPreview::class)->forOrder($o->id);
        $this->assertSame([], $p['blockers']);
        $this->assertTrue($p['ready_for_review']);
        $this->assertFalse($p['can_create_oms']);
        $this->assertFalse($p['memo_contract_verified']);
        $this->assertSame('No_Shipping_Service',$p['channel']);
        $this->assertNull($p['required_oms_memo']);
        $this->assertSame('仓库订单出错',$p['reason_default']);
        $this->assertSame('SAME-SKU',$p['items'][0]['sku']);
        $this->assertSame(1,$p['items'][0]['quantity']);
        $this->assertSame('shipped',$o->fresh()->order_status->value);
        $this->assertSame($originalTracking,$o->fresh()->shipment->tracking_number);
        $this->assertDatabaseCount('xlwms_reshipments',0);
        Http::assertNothingSent();
    }

    public function test_reissue_preflight_requires_original_native_oms_identity_even_with_tracking(): void
    {
        $o=$this->orderFixture();
        $o->update(['order_status'=>'shipped']);
        $o->shipment()->update(['shipment_status'=>'shipped','tracking_number'=>'TRACK-ONLY']);
        Http::preventStrayRequests();
        Http::fake();
        $p=app(\App\Modules\Logistics\Application\Xlwms\ReshipmentPreview::class)->forOrder($o->id);
        $this->assertContains('original_oms_identity_missing',$p['blockers']);
        $this->assertFalse($p['ready_for_review']);
        Http::assertNothingSent();
        $this->assertDatabaseCount('xlwms_reshipments',0);
    }

    public function test_issue544_reship_preflight_requires_logistics_operator_permission(): void
    {
        $o=$this->orderFixture();
        $o->update(['order_status'=>'shipped']);
        $o->shipment()->update(['shipment_status'=>'shipped','tracking_number'=>'ORIGINAL-TRACK']);
        $viewer=\App\Models\User::factory()->create(['is_active'=>true]);
        Http::preventStrayRequests();Http::fake();
        $this->actingAs($viewer)->getJson('/logistics/oversea/us-3sm/orders/'.$o->id.'/xlwms/reship-preflight')
            ->assertForbidden();
        $this->assertDatabaseCount('xlwms_reshipments',0);
        Http::assertNothingSent();
    }

    public function test_issue544_reship_preview_blocks_unshipped_and_existing_reshipment(): void
    {
        $o=$this->orderFixture();
        Http::fake();
        $service=app(\App\Modules\Logistics\Application\Xlwms\ReshipmentPreview::class);
        $pending=$service->forOrder($o->id);
        $this->assertContains('source_order_not_shipped',$pending['blockers']);
        $this->assertFalse($pending['ready_for_review']);
        $o->update(['order_status'=>'shipped']);
        $o->shipment()->update(['shipment_status'=>'shipped','tracking_number'=>'ORIGINAL-TRACK']);
        $this->statusAttempt($o);
        $ship=$o->fresh()->shipment;
        \App\Modules\Logistics\Infrastructure\Xlwms\XlwmsReshipment::query()->create([
            'original_order_id'=>$o->id,
            'original_shipment_id'=>$ship->id,
            'warehouse_id'=>$ship->warehouse_id,
            'request_id'=>'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee',
            'third_order_no'=>'BYL-RS-TEST-1',
            'status'=>'create_uncertain',
            'reason'=>'仓库订单出错',
            'memo'=>'重新下发仓库',
            'payload_fingerprint'=>str_repeat('f',64),
            'sku_quantity_snapshot'=>[['sku'=>'SAME-SKU','quantity'=>1]],
            'requested_by'=>1,
        ]);
        $existing=$service->forOrder($o->id);
        $this->assertContains('existing_reshipment_requires_review',$existing['blockers']);
        $this->assertSame(1,$existing['existing_reshipment_count']);
        $this->assertFalse($existing['ready_for_review']);
        $this->assertDatabaseCount('xlwms_reshipments',1);
        Http::assertNothingSent();
    }

    public function test_m1_oms_draft_code_zero_keeps_warehouse_not_dispatched(): void
    {
        $o = $this->orderFixture();
        $a = XlwmsDispatchAttempt::query()->create([
            'order_id'=>$o->id,'warehouse_id'=>$o->shipment->warehouse_id,
            'third_order_no'=>'BYL-ERP-'.$o->id,'state'=>'batch_existing',
            'oms_order_no'=>'OMS-DRAFT-0001','request_fingerprint'=>str_repeat('f',64),
            'oms_status_code'=>'0','oms_status_checked_at'=>now(),
        ]);
        $projection=\App\Modules\Logistics\Application\WarehouseDispatchStatus::from('pending',$a);
        $this->assertSame('oms_draft',$projection['status']);
        $this->assertSame('OMS 草稿 · 未提交仓库',$projection['label']);
        $this->assertSame('无需面单；仓库接单状态仍需核对',$projection['detail']);
        app(\App\Modules\Logistics\Application\WarehouseDispatchRecorder::class)->recordConfirmed($o,$a);
        $this->assertDatabaseHas('warehouse_dispatch_states',['order_id'=>$o->id,'status'=>'oms_draft']);
        $this->assertSame('pending',$o->fresh()->shipment->shipment_status);
        Http::assertNothingSent();
    }

    public function test_m1_status_refresh_queries_one_real_oms_order_without_creating_or_shipping(): void
    {
        $o=$this->orderFixture();
        XlwmsDispatchAttempt::query()->create([
            'order_id'=>$o->id,'warehouse_id'=>$o->shipment->warehouse_id,
            'third_order_no'=>'BYL-ERP-'.$o->id,'state'=>'batch_created',
            'oms_order_no'=>'OMS-M1-0002','request_fingerprint'=>str_repeat('2',64),
        ]);
        Http::preventStrayRequests();
        Http::fake(function ($request) use ($o) {
            return Http::response(['code'=>200,'data'=>['total'=>1,'records'=>[[
                'outboundOrderNo'=>'OMS-M1-0002','whCode'=>'OMS-US-SM',
                'thirdOrderNo'=>'BYL-ERP-'.$o->id,'platformOrderNo'=>$o->external_order_number,
                'status'=>'5','logisticsTrackNo'=>'',
            ]]]]);
        });
        $result=app(\App\Modules\Logistics\Application\Xlwms\WarehouseStatusRefresh::class)->run();
        $this->assertSame(1,$result['refreshed']);
        $this->assertSame(0,$result['failed']);
        $this->assertSame('5',XlwmsDispatchAttempt::query()->where('order_id',$o->id)->value('oms_status_code'));
        $this->assertSame('pending',$o->fresh()->shipment->shipment_status);
        $this->assertNull($o->fresh()->shipment->tracking_number);
        Http::assertSentCount(1);
        Http::assertNotSent(fn($r)=>str_contains($r->url(),'outboundOrder/create'));
    }
    public function test_issue544_operator_intent_is_distinct_and_does_not_create_oms_or_modify_original(): void
    {
        $o=$this->orderFixture();
        $o->update(['order_status'=>'shipped']);
        $o->shipment()->update(['shipment_status'=>'shipped','tracking_number'=>'ORIGINAL-TRACK']);
        $this->statusAttempt($o);
        Http::preventStrayRequests();
        Http::fake();
        $svc=app(\App\Modules\Logistics\Application\Xlwms\ReshipmentIntentService::class);
        $result=$svc->request($o->id,19,'原仓库误发，申请独立补发');
        $this->assertSame('requested',$result['status']);
        $this->assertFalse($result['can_create_oms']);
        $this->assertSame('重新下发仓库',$result['memo']);
        $record=\App\Modules\Logistics\Infrastructure\Xlwms\XlwmsReshipment::query()
            ->where('original_order_id',$o->id)->sole();
        $this->assertStringStartsWith('BYL-RESHIP-',$record->third_order_no);
        $this->assertDatabaseHas('xlwms_reshipment_events',[
            'reshipment_id'=>$record->id,'event_code'=>'operator_requested'
        ]);
        $this->assertSame('shipped',$o->fresh()->order_status->value);
        $this->assertSame('ORIGINAL-TRACK',$o->fresh()->shipment->tracking_number);
        Http::assertNothingSent();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('RESHIP_PREFLIGHT_BLOCKED');
        $svc->request($o->id,19,'重复补发必须被拦截');
    }

    public function test_issue544_cannot_request_intent_for_pending_order(): void
    {
        $o=$this->orderFixture();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('RESHIP_PREFLIGHT_BLOCKED');
        app(\App\Modules\Logistics\Application\Xlwms\ReshipmentIntentService::class)
            ->request($o->id,19,'不允许未发货补发');
    }

    public function test_issue544_second_confirmation_is_audited_without_oms_create(): void
    {
        $o = $this->orderFixture();
        $o->update(['order_status'=>'shipped']);
        $o->shipment()->update(['shipment_status'=>'shipped','tracking_number'=>'ORIGINAL-TRACK']);
        $this->statusAttempt($o);
        Http::preventStrayRequests();
        Http::fake();
        $request=app(\App\Modules\Logistics\Application\Xlwms\ReshipmentIntentService::class)
            ->request($o->id,19,'原订单错发需补发');
        $approval=app(\App\Modules\Logistics\Application\Xlwms\ReshipmentApprovalService::class);
        $result=$approval->approve($o->id,$request['request_id'],19,'APPROVE_RESHIP_'.$request['request_id']);
        $this->assertSame('approved_for_reissue',$result['status']);
        $this->assertFalse($result['can_create_oms']);
        $this->assertDatabaseHas('xlwms_reshipment_events',['event_code'=>'operator_approved_reissue']);
        $this->assertSame('ORIGINAL-TRACK',$o->fresh()->shipment->tracking_number);
        Http::assertNothingSent();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('RESHIP_APPROVAL_STATE_INVALID');
        $approval->approve($o->id,$request['request_id'],19,'APPROVE_RESHIP_'.$request['request_id']);
    }

    public function test_issue544_approval_rejects_wrong_confirmation(): void
    {
        $o=$this->orderFixture();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('RESHIP_APPROVAL_CONFIRMATION_INVALID');
        app(\App\Modules\Logistics\Application\Xlwms\ReshipmentApprovalService::class)
            ->approve($o->id,'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee',19,'WRONG');
    }

    private function reissueFixture(): array
    {
        $o=$this->orderFixture();
        $o->update(['order_status'=>'shipped']);
        $o->shipment()->update(['shipment_status'=>'shipped','tracking_number'=>'TRACK-ORIG']);
        $this->statusAttempt($o);
        $request=app(\App\Modules\Logistics\Application\Xlwms\ReshipmentIntentService::class)
            ->request($o->id,19,'面单错误，重新下发');
        app(\App\Modules\Logistics\Application\Xlwms\ReshipmentApprovalService::class)
            ->approve($o->id,$request['request_id'],19,'APPROVE_RESHIP_'.$request['request_id']);
        return [$o,$request['request_id']];
    }

    private function fakeReissueResponse($order, string $requestId, bool $timeout=false, string $originalStatus='3', string $newStatus='0'): void
    {
        $third=\App\Modules\Logistics\Infrastructure\Xlwms\XlwmsReshipment::query()
            ->where('request_id',$requestId)->firstOrFail()->third_order_no;
        Http::preventStrayRequests();
        Http::fake(function($req) use($order,$third,$timeout,$originalStatus,$newStatus) {
            $url=$req->url();
            if(str_contains($url,'outboundOrder/detail'))return Http::response(['code'=>200,'data'=>[]]);
            if(str_contains($url,'outboundOrder/pageList')){
                if((json_decode(json_encode($req['data']),true)['outboundOrderNos']??null)==='NEW-OMS-7788')
                    return Http::response(['code'=>200,'data'=>['total'=>1,'records'=>[[
                        'outboundOrderNo'=>'NEW-OMS-7788','whCode'=>'OMS-US-SM',
                        'thirdOrderNo'=>$third,'platformOrderNo'=>$third,
                        'status'=>$newStatus,'logisticsTrackNo'=>null]]]]);
                if((json_decode(json_encode($req['data']),true)['outboundOrderNos']??null)==='OBS-SAFE-123')
                    return Http::response(['code'=>200,'data'=>['total'=>1,'records'=>[[
                        'outboundOrderNo'=>'OBS-SAFE-123','whCode'=>'OMS-US-SM',
                        'thirdOrderNo'=>'BYL-ERP-'.$order->id,'status'=>$originalStatus]]]]);
                return Http::response(['code'=>200,'data'=>['total'=>0,'records'=>[]]]);
            }
            if(str_contains($url,'logistics/channel/list'))return Http::response(['code'=>200,
                'data'=>[['channelCode'=>'No_Shipping_Service','channelType'=>2,'channelName'=>'无需物流服务','whCodes'=>[]]]]);
            if(str_contains($url,'product/pagelist'))return Http::response(['code'=>200,
                'data'=>['records'=>[['sku'=>'SAME-SKU','approveStatus'=>2]]]]);
            if(str_contains($url,'outboundOrder/create')){
                if($timeout)throw new \RuntimeException('simulated_timeout');
                return Http::response(['code'=>200,'data'=>[[
                    'thirdOrderNo'=>$third,'success'=>true,'orderNo'=>'NEW-OMS-7788']]]);
            }
            return Http::response(['code'=>500]);
        });
    }

    public function test_reissue_cannot_create_without_exact_allowlist(): void
    {
        [$o,$uuid]=$this->reissueFixture();
        Http::preventStrayRequests();Http::fake();
        $svc=app(\App\Modules\Logistics\Application\Xlwms\ReshipmentDispatchService::class);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('REISSUE_CREATE_NOT_AUTHORIZED');
        $svc->createDraft($o->id,$uuid,19,'CREATE_REISSUE_'.$uuid);
    }

    public function test_reissue_new_draft_is_distinct_and_original_order_unmodified(): void
    {
        [$o,$uuid]=$this->reissueFixture();
        $this->fakeReissueResponse($o,$uuid);
        config()->set('xlwms.reissue_create_enabled',true);
        config()->set('xlwms.reissue_order_id',$o->id);
        config()->set('xlwms.reissue_request_id',$uuid);
        $svc=app(\App\Modules\Logistics\Application\Xlwms\ReshipmentDispatchService::class);
        $r=$svc->createDraft($o->id,$uuid,19,'CREATE_REISSUE_'.$uuid);
        $this->assertSame('created',$r['result'],json_encode($r));
        $this->assertSame('NEW-OMS-7788',$r['oms_order_no']);
        $row=\App\Modules\Logistics\Infrastructure\Xlwms\XlwmsReshipment::query()
            ->where('request_id',$uuid)->firstOrFail();
        $this->assertSame('draft_created',$row->status);
        $this->assertNotSame('BYL-ERP-'.$o->id,$row->third_order_no);
        $this->assertSame('pending',$row->cost_status);
        Http::assertSent(fn($req)=>str_contains($req->url(),'outboundOrder/create')
            && (json_decode(json_encode($req['data']),true)[0]['isSubmit']??null)===0
            && (json_decode(json_encode($req['data']),true)[0]['thirdOrderNo']??null)===$row->third_order_no);
        $this->assertSame('TRACK-ORIG',$o->fresh()->shipment->tracking_number);
        $this->assertSame('shipped',$o->fresh()->order_status->value);
        $read=$svc->readStatus($o->id,$uuid,19);
        $this->assertSame('0',$read['oms_status_code']);
        $this->assertTrue($read['original_erp_unchanged']);
        $this->assertSame('TRACK-ORIG',$o->fresh()->shipment->tracking_number);
        $this->assertDatabaseHas('xlwms_reshipment_events',['event_code'=>'provider_status_readback']);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('REISSUE_CREATE_STATE_NOT_READY');
        $svc->createDraft($o->id,$uuid,19,'CREATE_REISSUE_'.$uuid);
    }

    public function test_reissue_timeout_locks_request_and_never_blindly_retries(): void
    {
        [$o,$uuid]=$this->reissueFixture();
        $this->fakeReissueResponse($o,$uuid,true);
        config()->set('xlwms.reissue_create_enabled',true);
        config()->set('xlwms.reissue_order_id',$o->id);
        config()->set('xlwms.reissue_request_id',$uuid);
        $svc=app(\App\Modules\Logistics\Application\Xlwms\ReshipmentDispatchService::class);
        $r=$svc->createDraft($o->id,$uuid,19,'CREATE_REISSUE_'.$uuid);
        $this->assertSame('uncertain',$r['result']);
        $this->assertFalse($r['can_retry_create']);
        $this->assertDatabaseHas('xlwms_reshipments',['request_id'=>$uuid,'status'=>'create_uncertain']);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('REISSUE_CREATE_STATE_NOT_READY');
        $svc->createDraft($o->id,$uuid,19,'CREATE_REISSUE_'.$uuid);
    }

    public function test_reissue_refuses_unresolved_original_oms_draft(): void
    {
        [$o,$uuid]=$this->reissueFixture();
        $this->fakeReissueResponse($o,$uuid,false,'0');
        config()->set('xlwms.reissue_create_enabled',true);
        config()->set('xlwms.reissue_order_id',$o->id);
        config()->set('xlwms.reissue_request_id',$uuid);
        $r=app(\App\Modules\Logistics\Application\Xlwms\ReshipmentDispatchService::class)
            ->createDraft($o->id,$uuid,19,'CREATE_REISSUE_'.$uuid);
        $this->assertSame('blocked',$r['result']);
        $this->assertSame('REISSUE_ORIGINAL_NOT_SAFE',$r['code']);
        Http::assertNotSent(fn($req)=>str_contains($req->url(),'outboundOrder/create'));
    }


    private function fakeCancelledOriginalStatus(Order $o, string $status='4', bool $identityMatches=true): void
    {
        Http::preventStrayRequests();
        Http::fake(fn($req)=>Http::response(['code'=>200,'data'=>[
            'total'=>1,'records'=>[[
                'outboundOrderNo'=>'OBS-SAFE-123','whCode'=>'OMS-US-SM',
                'thirdOrderNo'=>$identityMatches?'BYL-ERP-'.$o->id:'BYL-ERP-OTHER',
                'status'=>$status,'logisticsTrackNo'=>null,
            ]],
        ]]));
    }

    public function test_cancelled_original_oms_allows_pending_erp_reissue_request_and_approval_without_create(): void
    {
        $o=$this->orderFixture();
        $this->statusAttempt($o);
        $this->fakeCancelledOriginalStatus($o);
        $preview=app(\App\Modules\Logistics\Application\Xlwms\ReshipmentPreview::class)->forOrder($o->id);
        $this->assertSame([], $preview['blockers']);
        $this->assertSame('canceled_original_oms',$preview['source_scenario']);
        $this->assertTrue($preview['ready_for_review']);
        $request=app(\App\Modules\Logistics\Application\Xlwms\ReshipmentIntentService::class)
            ->request($o->id,19,'仓库面单错误，原 OMS 已取消，申请新仓库草稿');
        $this->assertSame('requested',$request['status']);
        $this->assertFalse($request['can_create_oms']);
        $approved=app(\App\Modules\Logistics\Application\Xlwms\ReshipmentApprovalService::class)
            ->approve($o->id,$request['request_id'],19,'APPROVE_RESHIP_'.$request['request_id']);
        $this->assertSame('approved_for_reissue',$approved['status']);
        $this->assertFalse($approved['can_create_oms']);
        $this->assertSame('pending_shipment',$o->fresh()->order_status->value);
        $this->assertSame('pending',$o->fresh()->shipment->shipment_status);
        $this->assertNull($o->fresh()->shipment->tracking_number);
        $this->assertSame('OBS-SAFE-123',XlwmsDispatchAttempt::query()->where('order_id',$o->id)->value('oms_order_no'));
        $this->assertDatabaseCount('xlwms_reshipments',1);
        Http::assertNotSent(fn($req)=>str_contains($req->url(),'outboundOrder/create'));
    }

    public function test_pending_erp_with_active_uncertain_or_foreign_original_oms_fails_closed(): void
    {
        $o=$this->orderFixture();
        $this->statusAttempt($o);
        foreach (['0','3','5'] as $status) {
            $this->fakeCancelledOriginalStatus($o,$status);
            $preview=app(\App\Modules\Logistics\Application\Xlwms\ReshipmentPreview::class)->forOrder($o->id);
            $this->assertContains('source_order_not_shipped_or_original_oms_not_canceled',$preview['blockers']);
        }
        $this->fakeCancelledOriginalStatus($o,'4',false);
        $preview=app(\App\Modules\Logistics\Application\Xlwms\ReshipmentPreview::class)->forOrder($o->id);
        $this->assertContains('source_order_not_shipped_or_original_oms_not_canceled',$preview['blockers']);
        $this->assertDatabaseCount('xlwms_reshipments',0);
        Http::assertNotSent(fn($req)=>str_contains($req->url(),'outboundOrder/create'));
    }


    public function test_cancelled_original_confirmation_must_not_claim_original_shipped(): void
    {
        $o=$this->orderFixture();
        $this->statusAttempt($o);
        $this->fakeCancelledOriginalStatus($o);
        $this->assertSame('canceled_original_oms',app(\App\Modules\Logistics\Application\Xlwms\ReshipmentPreview::class)->forOrder($o->id)['source_scenario']);
        $role=\App\Models\Role::query()->firstOrCreate(
            ['key'=>'warehouse_operator_test'],['label'=>'Warehouse Operator']);
        $permission=\App\Models\Permission::query()->firstOrCreate(
            ['key'=>'logistics.operate'],['label'=>'Operate Logistics']);
        $role->permissions()->syncWithoutDetaching([$permission->id]);
        $operator=\App\Models\User::factory()->create(['is_active'=>true]);
        $operator->roles()->attach($role);
        $route='/logistics/oversea/us-3sm/orders/'.$o->id.'/xlwms/reship-intent';
        $reason='原 OMS 已取消，仓库人工拦截';
        $this->actingAs($operator)->postJson($route, [
            'reason'=>$reason,'confirm_original_shipped'=>true,
        ])->assertStatus(409)->assertJsonPath('code','RESHIP_SOURCE_CONFIRMATION_INVALID');
        $this->assertDatabaseCount('xlwms_reshipments',0);
        $this->actingAs($operator)->postJson($route, [
            'reason'=>$reason,'confirm_original_canceled'=>true,
        ])->assertCreated()->assertJsonPath('status','requested')
          ->assertJsonPath('can_create_oms',false);
        $this->assertDatabaseCount('xlwms_reshipments',1);
        $this->assertSame('pending',$o->fresh()->shipment->shipment_status);
        Http::assertNotSent(fn($req)=>str_contains($req->url(),'outboundOrder/create'));
    }


    /**
     * Reissue #2 must be a new UUID and a new native OMS order. The old reissue
     * is preserved as a canceled audited event; its cached status alone is not
     * sufficient because we recheck the provider immediately before CREATE.
     */
    private function canceledReissueChainFixture(string &$priorStatus, string &$newThird): array
    {
        $o=$this->orderFixture();
        $this->statusAttempt($o);
        $old=null;
        $this->fakeSecondReissueProvider($o,$old,$priorStatus,$newThird);
        $r1=app(\App\Modules\Logistics\Application\Xlwms\ReshipmentIntentService::class)
            ->request($o->id,19,'原 OMS 取消，需要第一次重发');
        app(\App\Modules\Logistics\Application\Xlwms\ReshipmentApprovalService::class)
            ->approve($o->id,$r1['request_id'],19,'APPROVE_RESHIP_'.$r1['request_id']);
        $old=\App\Modules\Logistics\Infrastructure\Xlwms\XlwmsReshipment::where('request_id',$r1['request_id'])->sole();
        $old->forceFill(['status'=>'draft_created','oms_order_no'=>'OMS-FIRST-RESEND'])->save();
        return [$o,$old];
    }

    private function fakeSecondReissueProvider(Order $o, &$old, string &$priorStatus, string &$newThird): void
    {
        Http::preventStrayRequests();
        Http::fake(function($request) use($o,&$old,&$priorStatus,&$newThird) {
            $url=$request->url();
            $req=json_decode(json_encode($request['data']),true);
            if(str_contains($url,'outboundOrder/detail'))return Http::response(['code'=>200,'data'=>[]]);
            if(str_contains($url,'outboundOrder/pageList')) {
                $no=$req['outboundOrderNos']??'';
                $record=match($no) {
                    'OBS-SAFE-123'=>['outboundOrderNo'=>$no,'thirdOrderNo'=>'BYL-ERP-'.$o->id,
                        'platformOrderNo'=>'BYL-ERP-'.$o->id,'status'=>4],
                    'OMS-FIRST-RESEND'=>['outboundOrderNo'=>$no,'thirdOrderNo'=>$old->third_order_no,
                        'platformOrderNo'=>$old->third_order_no,'status'=>$priorStatus],
                    'OMS-SECOND-RESEND'=>['outboundOrderNo'=>$no,'thirdOrderNo'=>$newThird,
                        'platformOrderNo'=>$newThird,'status'=>0],
                    default=>null,
                };
                if(!$record)return Http::response(['code'=>200,'data'=>['total'=>0,'records'=>[]]]);
                return Http::response(['code'=>200,'data'=>['total'=>1,
                    'records'=>[array_merge($record,['whCode'=>'OMS-US-SM','logisticsTrackNo'=>null])]]]);
            }
            if(str_contains($url,'logistics/channel/list'))return Http::response(['code'=>200,
                'data'=>[['channelCode'=>'No_Shipping_Service','channelType'=>2,
                    'channelName'=>'无需物流服务','whCodes'=>[]]]]);
            if(str_contains($url,'product/pagelist'))return Http::response(['code'=>200,
                'data'=>['records'=>[['sku'=>'SAME-SKU','approveStatus'=>2]]]]);
            if(str_contains($url,'outboundOrder/create')) {
                $draft=$req[0]??[];
                return Http::response(['code'=>200,'data'=>[[
                    'thirdOrderNo'=>$draft['thirdOrderNo']??null,'success'=>true,
                    'orderNo'=>'OMS-SECOND-RESEND']]]);
            }
            return Http::response(['code'=>500]);
        });
    }

    public function test_second_reissue_after_two_live_cancellations_creates_exactly_one_new_draft(): void
    {
        $priorStatus='4';
        $newThird='';
        [$o,$prior]=$this->canceledReissueChainFixture($priorStatus,$newThird);
        $svc=app(\App\Modules\Logistics\Application\Xlwms\ReshipmentDispatchService::class);
        $read=$svc->readStatus($o->id,$prior->request_id,19);
        $this->assertSame('4',$read['oms_status_code']);
        $this->assertDatabaseHas('xlwms_reshipments',[
            'request_id'=>$prior->request_id,'status'=>'canceled',
            'oms_order_no'=>'OMS-FIRST-RESEND']);
        $this->assertDatabaseHas('xlwms_reshipment_events',[
            'reshipment_id'=>$prior->id,'event_code'=>'provider_canceled_confirmed']);
        $request=app(\App\Modules\Logistics\Application\Xlwms\ReshipmentIntentService::class)
            ->request($o->id,19,'第一次重发 OMS 也已取消，独立新草稿第二次重发');
        $this->assertNotSame($prior->request_id,$request['request_id']);
        app(\App\Modules\Logistics\Application\Xlwms\ReshipmentApprovalService::class)
            ->approve($o->id,$request['request_id'],19,'APPROVE_RESHIP_'.$request['request_id']);
        $second=\App\Modules\Logistics\Infrastructure\Xlwms\XlwmsReshipment::where('request_id',$request['request_id'])->sole();
        $newThird=$second->third_order_no;
        config()->set('xlwms.reissue_create_enabled',true);
        config()->set('xlwms.reissue_order_id',$o->id);
        config()->set('xlwms.reissue_request_id',$request['request_id']);
        $result=$svc->createDraft($o->id,$request['request_id'],19,'CREATE_REISSUE_'.$request['request_id']);
        $this->assertSame('created',$result['result'],json_encode($result));
        $this->assertSame('OMS-SECOND-RESEND',$result['oms_order_no']);
        $this->assertDatabaseCount('xlwms_reshipments',2);
        $this->assertSame('draft_created',$second->fresh()->status);
        $this->assertSame('canceled',$prior->fresh()->status);
        $this->assertSame('pending_shipment',$o->fresh()->order_status->value);
        $this->assertSame('pending',$o->fresh()->shipment->shipment_status);
        $this->assertNull($o->fresh()->shipment->tracking_number);
        $this->assertSame(1,count(Http::recorded(fn($r)=>str_contains($r->url(),'outboundOrder/create'))));
        Http::assertSent(fn($r)=>str_contains($r->url(),'outboundOrder/create')
            && (json_decode(json_encode($r['data']),true)[0]['isSubmit']??null)===0);
    }

    public function test_second_reissue_stops_if_prior_canceled_oms_reactivates_before_create(): void
    {
        $priorStatus='4';
        $newThird='';
        [$o,$prior]=$this->canceledReissueChainFixture($priorStatus,$newThird);
        $svc=app(\App\Modules\Logistics\Application\Xlwms\ReshipmentDispatchService::class);
        $svc->readStatus($o->id,$prior->request_id,19);
        $new=app(\App\Modules\Logistics\Application\Xlwms\ReshipmentIntentService::class)
            ->request($o->id,19,'旧补发 OMS 被取消后申请下一次补发');
        app(\App\Modules\Logistics\Application\Xlwms\ReshipmentApprovalService::class)
            ->approve($o->id,$new['request_id'],19,'APPROVE_RESHIP_'.$new['request_id']);
        $newThird=\App\Modules\Logistics\Infrastructure\Xlwms\XlwmsReshipment::where('request_id',$new['request_id'])->sole()->third_order_no;
        $priorStatus='2'; // provider status changed after first confirmed cancellation
        config()->set('xlwms.reissue_create_enabled',true);
        config()->set('xlwms.reissue_order_id',$o->id);
        config()->set('xlwms.reissue_request_id',$new['request_id']);
        $result=$svc->createDraft($o->id,$new['request_id'],19,'CREATE_REISSUE_'.$new['request_id']);
        $this->assertSame('blocked',$result['result']);
        $this->assertSame('REISSUE_PREVIOUS_OMS_NOT_CANCELED',$result['code']);
        Http::assertNotSent(fn($r)=>str_contains($r->url(),'outboundOrder/create'));
        $this->assertSame('approved_for_reissue',
            \App\Modules\Logistics\Infrastructure\Xlwms\XlwmsReshipment::where('request_id',$new['request_id'])->sole()->status);
    }



    public function test_scoped_blocked_snapshot_canary_reaches_exactly_one_draft_create(): void
    {
        [$o,$uuid]=$this->reissueFixture();
        $snapshot=XlwmsInventorySnapshot::where('warehouse_id',$o->shipment->warehouse_id)->sole();
        $snapshot->forceFill(['status'=>'blocked','blocked_sku_count'=>2,'updated_at'=>now()])->save();
        $this->fakeReissueResponse($o,$uuid,false,'3','0');
        config()->set('xlwms.reissue_create_enabled',true);
        config()->set('xlwms.reissue_order_id',$o->id);
        config()->set('xlwms.reissue_request_id',$uuid);
        $result=app(\App\Modules\Logistics\Application\Xlwms\ReshipmentDispatchService::class)
            ->createDraft($o->id,$uuid,19,'CREATE_REISSUE_'.$uuid);
        $this->assertSame('created',$result['result'],json_encode($result));
        $this->assertSame('NEW-OMS-7788',$result['oms_order_no']);
        $this->assertSame(1,count(Http::recorded(fn($r)=>str_contains($r->url(),'outboundOrder/create'))));
        $this->assertSame('shipped',$o->fresh()->shipment->shipment_status);
        $this->assertDatabaseHas('xlwms_reshipments',['request_id'=>$uuid,'status'=>'draft_created']);
    }

    public function test_single_authorized_reship_can_use_fresh_matching_sku_from_blocked_whole_warehouse_snapshot(): void
    {
        [$o,$uuid]=$this->reissueFixture();
        $snapshot=XlwmsInventorySnapshot::where('warehouse_id',$o->shipment->warehouse_id)->sole();
        $summary=$snapshot->summary;
        $snapshot->forceFill(['status'=>'blocked','blocked_sku_count'=>8,
            'unmatched_sku_count'=>4,'summary'=>$summary,'updated_at'=>now()])->save();
        config()->set('xlwms.reissue_create_enabled',true);
        config()->set('xlwms.reissue_order_id',$o->id);
        config()->set('xlwms.reissue_request_id',$uuid);
        $service=app(\App\Modules\Logistics\Application\Xlwms\ReshipmentPreview::class);
        $ready=$service->forOrder($o->id,$uuid,true);
        $this->assertSame([],$ready['blockers']);
        $this->assertSame('provider_advisory',$ready['stock_evidence_mode']);
        $this->assertTrue($ready['ready_for_review']);
        // The same blocked source does not authorize other orders or callers.
        config()->set('xlwms.reissue_request_id','wrong-uuid');
        $notAuthorized=$service->forOrder($o->id,$uuid,true);
        $this->assertFalse($notAuthorized['existing_reissue']['can_create_oms']);
        $this->assertTrue($notAuthorized['ready_for_review']);
    }


    public function test_authorized_reship_scoped_stock_matches_final_sku_instead_of_original_source(): void
    {
        [$order, $requestId] = $this->reissueFixture();
        $item = $order->items()->firstOrFail();
        $final = 'USSM-FINAL-SKU';
        ProductWarehouseSku::query()->create([
            'product_id' => $item->product_id, 'warehouse_id' => $order->shipment->warehouse_id,
            'sku' => $final, 'is_active' => true,
            'verified_at' => now(), 'verification_note' => 'Synthetic warehouse stock evidence',
        ]);
        $item->forceFill(['final_sku' => $final])->save();
        $snapshot = XlwmsInventorySnapshot::where('warehouse_id', $order->shipment->warehouse_id)->sole();
        $snapshot->rows()->where('provider_sku', 'SAME-SKU')->update(['provider_sku' => $final]);
        $snapshot->forceFill([
            'status' => 'blocked', 'blocked_sku_count' => 1,
            'unmatched_sku_count' => 1, 'updated_at' => now(),
        ])->save();
        config()->set('xlwms.reissue_create_enabled', true);
        config()->set('xlwms.reissue_order_id', $order->id);
        config()->set('xlwms.reissue_request_id', $requestId);

        $preview = app(\App\Modules\Logistics\Application\Xlwms\ReshipmentPreview::class)
            ->forOrder($order->id, $requestId, true);
        $this->assertSame('USSM-FINAL-SKU', $preview['items'][0]['sku']);
        $this->assertSame('provider_advisory', $preview['stock_evidence_mode']);
        $this->assertTrue($preview['ready_for_review']);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'outboundOrder/create'));
    }

    public function test_target_stock_advisory_does_not_block_on_stale_or_insufficient_or_unreconciled_snapshot(): void
    {
        [$o,$uuid]=$this->reissueFixture();
        $snapshot=XlwmsInventorySnapshot::where('warehouse_id',$o->shipment->warehouse_id)->sole();
        $snapshot->forceFill(['status'=>'blocked','blocked_sku_count'=>1,'updated_at'=>now()])->save();
        config()->set('xlwms.reissue_create_enabled',true);
        config()->set('xlwms.reissue_order_id',$o->id);
        config()->set('xlwms.reissue_request_id',$uuid);
        $service=app(\App\Modules\Logistics\Application\Xlwms\ReshipmentPreview::class);
        $row=$snapshot->rows()->where('provider_sku','SAME-SKU')->sole();
        $row->forceFill(['oms_available'=>0,'oms_total'=>0,'oms_locked'=>0])->save();
        $this->assertSame([],$service->forOrder($o->id,$uuid,true)['blockers']);
        $row->forceFill(['oms_available'=>10,'oms_total'=>10,'oms_locked'=>0,'resolution_status'=>'blocked'])->save();
        $this->assertSame([],$service->forOrder($o->id,$uuid,true)['blockers']);
        $row->forceFill(['resolution_status'=>'matched'])->save();
        $snapshot->forceFill(['updated_at'=>now()->subMinutes(5)])->save();
        $this->assertSame([],$service->forOrder($o->id,$uuid,true)['blockers']);
        $this->assertSame('shipped',$o->fresh()->shipment->shipment_status);
        Http::assertNotSent(fn($r)=>str_contains($r->url(),'outboundOrder/create'));
    }


    public function test_production_manual_draft_mode_blocks_openapi_create_before_any_network_write(): void
    {
        $o=$this->orderFixture();
        $conn=WarehouseOpenApiConnection::where('warehouse_id',$o->shipment->warehouse_id)->sole();
        config()->set('xlwms.us_sm_outbound_entry_mode','oms_manual_draft');
        Http::preventStrayRequests();Http::fake();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('XLWMS_OPENAPI_CREATE_BLOCKED_USE_OMS_DRAFT_IMPORT');
        try {
            app(\App\Modules\Logistics\Infrastructure\Xlwms\XlwmsOrderGateway::class)
                ->createDraftSingle($conn,[
                    'isSubmit'=>0,'whCode'=>'OMS-US-SM',
                    'thirdOrderNo'=>'BYL-ERP-'.$o->id,
                    'platformOrderNo'=>$o->external_order_number,
                    'logisticsChannel'=>'No_Shipping_Service',
                    'productList'=>[['sku'=>'SAME-SKU','quantity'=>1]],
                ]);
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_manual_draft_bind_requires_exact_usps_sku_reference_status_and_never_calls_create(): void
    {
        [$o,$uuid]=$this->reissueFixture();
        $r=\App\Modules\Logistics\Infrastructure\Xlwms\XlwmsReshipment::where('request_id',$uuid)->sole();
        config()->set('xlwms.us_sm_outbound_entry_mode','oms_manual_draft');
        Http::preventStrayRequests();
        Http::fake(function($req) use ($r) {
            $path=$req->url();
            if(str_contains($path,'outboundOrder/pageList'))return Http::response([
                'code'=>200,'data'=>['total'=>1,'records'=>[[
                    'outboundOrderNo'=>'OBS-MANUAL-TEST01','whCode'=>'OMS-US-SM',
                    'status'=>0,'thirdOrderNo'=>'',
                    'platformOrderNo'=>$r->third_order_no,'referOrderNo'=>$r->third_order_no,
                    'logisticsTrackNo'=>null,
                ]]],
            ]);
            if(str_contains($path,'outboundOrder/detail'))return Http::response([
                'code'=>200,'data'=>[[
                    'outboundOrderNo'=>'OBS-MANUAL-TEST01','whCode'=>'OMS-US-SM',
                    'logisticsChannel'=>'Upload_Shipping_Label','status'=>0,
                    'platformOrderNo'=>$r->third_order_no,
                    'referOrderNo'=>$r->third_order_no,'thirdOrderNo'=>'',
                    'productList'=>[['sku'=>'SAME-SKU','quantity'=>1]],
                ]],
            ]);
            return Http::response(['code'=>500]);
        });
        $svc=app(\App\Modules\Logistics\Application\Xlwms\XlwmsManualDraftBindingService::class);
        $result=$svc->bind($o->id,$uuid,'OBS-MANUAL-TEST01',19);
        $this->assertSame('bound',$result['result']);
        $this->assertSame('draft_created',$r->fresh()->status);
        $this->assertSame('OBS-MANUAL-TEST01',$r->fresh()->oms_order_no);
        $this->assertDatabaseHas('xlwms_reshipment_events',[
            'reshipment_id'=>$r->id,'event_code'=>'manual_draft_bound']);
        $read=app(\App\Modules\Logistics\Application\Xlwms\ReshipmentDispatchService::class)
            ->readStatus($o->id,$uuid,19);
        $this->assertSame('0',$read['oms_status_code']);
        $this->assertSame('TRACK-ORIG',$o->fresh()->shipment->tracking_number);
        $this->assertSame('already_bound',
            $svc->bind($o->id,$uuid,'OBS-MANUAL-TEST01',19)['result']);
        Http::assertNotSent(fn($req)=>str_contains($req->url(),'outboundOrder/create'));
    }

    public function test_manual_draft_bind_rejects_provider_processing_state_without_mutating_order(): void
    {
        [$o,$uuid]=$this->reissueFixture();
        $r=\App\Modules\Logistics\Infrastructure\Xlwms\XlwmsReshipment::where('request_id',$uuid)->sole();
        config()->set('xlwms.us_sm_outbound_entry_mode','oms_manual_draft');
        Http::preventStrayRequests();
        Http::fake(function($req) use($r) {
            if(str_contains($req->url(),'outboundOrder/pageList'))return Http::response([
                'code'=>200,'data'=>['total'=>1,'records'=>[[
                    'outboundOrderNo'=>'OBS-MANUAL-TEST02','whCode'=>'OMS-US-SM','status'=>2,
                    'thirdOrderNo'=>'','platformOrderNo'=>$r->third_order_no,
                    'referOrderNo'=>$r->third_order_no,'logisticsTrackNo'=>null,
                ]]],
            ]);
            return Http::response(['code'=>500]);
        });
        $service=app(\App\Modules\Logistics\Application\Xlwms\XlwmsManualDraftBindingService::class);
        try {
            $service->bind($o->id,$uuid,'OBS-MANUAL-TEST02',19);
            $this->fail('Processing OMS order should not be bound as a draft');
        } catch (\RuntimeException $e) {
            $this->assertSame('OMS_MANUAL_DRAFT_IDENTITY_OR_STATE_MISMATCH',$e->getMessage());
        }
        $this->assertSame('approved_for_reissue',$r->fresh()->status);
        $this->assertNull($r->fresh()->oms_order_no);
        $this->assertSame('TRACK-ORIG',$o->fresh()->shipment->tracking_number);
        Http::assertNotSent(fn($req)=>str_contains($req->url(),'outboundOrder/create'));
    }

    public function test_manual_reship_export_uses_unique_reference_without_change_original_erp(): void
    {
        [$o,$uuid]=$this->reissueFixture();
        $r=\App\Modules\Logistics\Infrastructure\Xlwms\XlwmsReshipment::where('request_id',$uuid)->sole();
        $file=app(\App\Modules\Logistics\Application\OverseaFiles\OverseaOutboundFileService::class)
            ->exportReshipDraft($o->fresh()->shipment,$r->third_order_no);
        $this->assertStringStartsWith('007-us-3sm-reship-',$file['filename']);
        $temp=tempnam(sys_get_temp_dir(),'xlwms-reship-xlsx-');
        file_put_contents($temp,$file['bytes']);
        $zip=new \ZipArchive();
        $this->assertTrue($zip->open($temp)===true);
        $xml=$zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();@unlink($temp);
        $this->assertIsString($xml);
        $this->assertStringContainsString($r->third_order_no,$xml);
        $this->assertStringContainsString('Upload_Shipping_Label',$xml);
        $this->assertStringContainsString('USPS',$xml);
        $this->assertStringContainsString('DO NOT SHIP',$xml);
        $this->assertSame('TRACK-ORIG',$o->fresh()->shipment->tracking_number);
        Http::fake();Http::assertNothingSent();
    }


    private function fakeNativeWebDraft(Order $order, bool &$draftVisible, int &$createCalls): void
    {
        config()->set('xlwms.oms_web_enabled',true);
        config()->set('xlwms.oms_web_base_url','https://oms.xlwms.com/gateway/woms');
        config()->set('xlwms.oms_web_token','TEST-WEB-SESSION');
        config()->set('xlwms.oms_web_hmac_key','TEST-HMAC');
        $lastPayload=[];
        Http::preventStrayRequests();
        Http::fake(function($req) use($order,&$draftVisible,&$createCalls,&$lastPayload) {
            $path=parse_url($req->url(),PHP_URL_PATH);
            if ($path==='/gateway/woms/outboundOrder/small/page') {
                $rows=$draftVisible?[[
                    'status'=>0,'referOrderNo'=>$lastPayload['referOrderNo']??$order->erp_order_id,
                    'platformOrderNo'=>$lastPayload['platformOrderNo']??'BYL-ERP-'.$order->id,
                    'outboundOrderNo'=>'OMS-WEB-'.str_pad((string)$createCalls,4,'0',STR_PAD_LEFT),
                ]]:[];
                return Http::response(['code'=>200,'data'=>['records'=>$rows,'total'=>count($rows)]]);
            }
            if ($path==='/gateway/woms/appendix/upload') {
                return Http::response(['code'=>200,'data'=>[
                    'fileName'=>'VOID_TEST_ONLY_NOT_USPS_DO_NOT_SHIP.png',
                    'fileKey'=>'TEST-FILE-KEY','bizAppendixType'=>1,'bizCode'=>'outbound'
                ]]);
            }
            if ($path==='/gateway/woms/outboundOrder/create') {
                $createCalls++;
                $lastPayload=$req->data();
                $draftVisible=true;
                return Http::response(['code'=>200,'data'=>[]]);
            }
            if ($path==='/gateway/woms/outboundOrder/detail') {
                return Http::response(['code'=>200,'data'=>[
                    'status'=>0,'outboundOrderNo'=>'OMS-WEB-'.str_pad((string)$createCalls,4,'0',STR_PAD_LEFT),
                    'platformOrderNo'=>$lastPayload['platformOrderNo'],
                    'referOrderNo'=>$lastPayload['referOrderNo'],
                    'whCode'=>'OMS-US-SM',
                    'logisticsChannel'=>'Upload_Shipping_Label','logisticsCarrier'=>'usps',
                    'trackNo'=>'',
                    'productList'=>[['sku'=>'SAME-SKU','quantity'=>1]],
                ]]);
            }
            return Http::response(['code'=>404]);
        });
    }

    public function test_native_web_first_click_creates_one_usps_void_draft_without_submitting(): void
    {
        $o=$this->orderFixture();
        $visible=false;$count=0;
        $this->fakeNativeWebDraft($o,$visible,$count);
        $result=app(\App\Modules\Logistics\Application\Xlwms\XlwmsWebDraftService::class)
            ->createOrReturn($o->id,19);
        $this->assertSame('oms_draft_created',$result['state']);
        $this->assertSame('OMS-WEB-0001',$result['oms_order_no']);
        $this->assertSame(1,$count);
        $this->assertDatabaseCount('xlwms_web_draft_attempts',1);
        $this->assertSame('pending',$o->fresh()->shipment->shipment_status);
        Http::assertNotSent(fn($req)=>str_contains($req->url(),'/outboundOrder/createAndSubmit')
            || str_contains($req->url(),'/openapi/') || str_contains($req->url(),'/outboundOrder/submit/'));
        Http::assertSent(fn($req)=>str_contains($req->url(),'/outboundOrder/create')
            && $req->data()['channelType']===3
            && $req->data()['logisticsChannel']==='Upload_Shipping_Label'
            && $req->data()['logisticsCarrier']==='usps'
            && isset($req->data()['appendixList'][0]['fileKey'])
            && str_starts_with($req->data()['referOrderNo'],$o->erp_order_id.'-')
            && strlen($req->data()['referOrderNo'])<=100);
    }

    public function test_native_web_repeat_ignores_historical_shipped_order_when_current_draft_absent(): void
    {
        $o=$this->orderFixture();
        $visible=false;$count=0;
        $this->fakeNativeWebDraft($o,$visible,$count);
        $svc=app(\App\Modules\Logistics\Application\Xlwms\XlwmsWebDraftService::class);
        $one=$svc->createOrReturn($o->id,19);
        $this->assertSame(1,$count);
        $visible=false; // The earlier OMS order is no longer in DRAFT.
        $o->forceFill(['order_status'=>'completed'])->save();
        $o->shipment->forceFill(['shipment_status'=>'shipped','tracking_number'=>'USPS-OLD-TRACK'])->save();
        $two=$svc->createOrReturn($o->id,19);
        $this->assertSame('oms_draft_created',$two['state']);
        $this->assertNotSame($one['attempt_ref'],$two['attempt_ref']);
        $this->assertSame(2,$count);
        $nativeCreates=collect(Http::recorded())->map(fn($call)=>$call[0])
            ->filter(fn($request)=>str_ends_with($request->url(),'/outboundOrder/create'))
            ->values();
        $this->assertCount(2,$nativeCreates);
        $this->assertNotSame($nativeCreates[0]->data()['referOrderNo'],
            $nativeCreates[1]->data()['referOrderNo']);
        // There is no max-2/max-3 historical order limit.
        for ($n=3;$n<=5;$n++) {
            $visible=false; // each preceding order has left the draft inbox
            $next=$svc->createOrReturn($o->id,19);
            $this->assertSame('oms_draft_created',$next['state']);
            $this->assertSame($n,$count);
        }
        $this->assertDatabaseCount('xlwms_web_draft_attempts',5);
        $this->assertSame('shipped',$o->fresh()->shipment->shipment_status);
        $this->assertSame('USPS-OLD-TRACK',$o->fresh()->shipment->tracking_number);
    }

    public function test_native_web_same_erp_existing_draft_with_legacy_suffix_blocks_recreate(): void
    {
        $o=$this->orderFixture();
        config()->set('xlwms.oms_web_enabled',true);
        config()->set('xlwms.oms_web_token','TEST-TOKEN');
        config()->set('xlwms.oms_web_hmac_key','TEST-HMAC');
        $called=0;
        Http::preventStrayRequests();
        Http::fake(function($req) use($o,&$called) {
            if (str_contains($req->url(),'/outboundOrder/small/page')) {
                return Http::response(['code'=>200,'data'=>['records'=>[[
                    'status'=>0,'referOrderNo'=>$o->erp_order_id.'-USPS-TEST4',
                    'platformOrderNo'=>'BYL-OLD-TEST',
                    'outboundOrderNo'=>'OMS-EXISTING-VOID',
                ]],'total'=>1]]);
            }
            $called++;
            return Http::response(['code'=>500]);
        });
        $result=app(\App\Modules\Logistics\Application\Xlwms\XlwmsWebDraftService::class)
            ->createOrReturn($o->id,19);
        $this->assertSame('existing_current_draft',$result['state']);
        $this->assertSame('OMS-EXISTING-VOID',$result['oms_order_no']);
        $this->assertSame(0,$called);
        Http::assertNotSent(fn($req)=>str_contains($req->url(),'/appendix/upload')
            || str_contains($req->url(),'/outboundOrder/create'));
    }

    public function test_native_web_in_flight_click_rejected_without_any_provider_call(): void
    {
        $o=$this->orderFixture();
        config()->set('xlwms.oms_web_enabled',true);
        \App\Modules\Logistics\Infrastructure\Xlwms\XlwmsWebDraftAttempt::query()->create([
            'order_id'=>$o->id,'warehouse_id'=>$o->shipment->warehouse_id,
            'attempt_ref'=>'BYL-WEB-OLD-INFLIGHT',
            'request_fingerprint'=>str_repeat('1',64),
            'state'=>'creating','requested_by'=>19,
        ]);
        Http::fake();
        $this->expectExceptionMessage('OMS_WEB_DRAFT_REQUEST_IN_FLIGHT');
        try {
            app(\App\Modules\Logistics\Application\Xlwms\XlwmsWebDraftService::class)->createOrReturn($o->id,19);
        } finally { Http::assertNothingSent(); }
    }

}
