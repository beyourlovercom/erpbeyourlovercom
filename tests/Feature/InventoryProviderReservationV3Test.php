<?php
namespace Tests\Feature;

use App\Modules\Inventory\Application\InventoryReservationService;
use App\Modules\Inventory\Application\Contracts\InventoryReservationRepository;
use App\Modules\Inventory\Application\Contracts\InventoryAvailabilityReader;
use App\Modules\Inventory\Infrastructure\ProviderStockAvailability as Calc;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Inventory\Infrastructure\Models\WarehouseInventory;
use App\Modules\Inventory\Infrastructure\UsNyStockClock;
use App\Modules\Logistics\Application\Xlwms\UsNyAllocationReservation;
use App\Modules\Logistics\Infrastructure\Xlwms\WarehouseOpenApiConnection;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductWarehouseSku;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class InventoryProviderReservationV3Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['wlwy.ca_inventory_apply_enabled'=>true,'xlwms.us_ny_inventory_physical_apply_enabled'=>true,'wlwy.ca_batch_read_enabled'=>true,'wlwy.ca_customer_code'=>'CA-FIXTURE','warehouse_final_sku.require_verified_mapping'=>true]);
    }

    public function test_numeric_limits_do_not_credit_unproven_claims_or_invent_stock(): void
    {
        self::assertSame(4, Calc::calculate(12,8,4,8));
        self::assertSame(9, Calc::calculate(36,27,27,27));
        self::assertSame(90, Calc::calculate(93,3,92,1));
        self::assertSame(20, Calc::calculate(21,1,20,1));
        self::assertSame(26, Calc::calculate(27,1,27,1));
        self::assertSame(0, Calc::calculate(12,8,4,0));
        self::assertSame(0, Calc::calculate(36,27,27,0));
        self::assertSame(0, Calc::calculate(10,1,0,100));
        self::assertSame(0, Calc::calculate(0,0,5,0));
        self::assertSame(2, Calc::calculate(12,8,4,8,2));
        self::assertSame(4, Calc::calculate(12,0,4,8,8));
        self::assertSame(9, Calc::calculate(36,0,27,27,27));
        self::assertSame(3, Calc::calculate(10,8,null,0,0,1));
    }

    private function order(Warehouse $w, Product $p, int $qty): Order
    {
        $o=Order::create(['internal_order_number'=>'V3-'.Str::uuid(),'source_type'=>'manual','order_kind'=>'customer','order_date'=>now()->toDateString(),'order_status'=>'pending_shipment']);
        $o->items()->create(['product_id'=>$p->id,'sku'=>$p->sku,'product_summary'=>'Synthetic','quantity'=>$qty,'unit_price'=>1,'line_revenue'=>$qty]);
        $o->shipment()->create(['warehouse_id'=>$w->id,'shipment_status'=>'pending','warehouse_selection_source'=>'manual']);
        return $o;
    }

    private function fixture(string $code, int $qoh, int $free, int $hold, int $status=2): array
    {
        $this->travelTo(now()->subHour());
        $w=Warehouse::where('code',$code)->firstOrFail();
        $p=Product::create(['sku'=>'V3-'.$code.'-'.Str::random(6),'name'=>'Synthetic']);
        ProductWarehouseSku::create(['product_id'=>$p->id,'warehouse_id'=>$w->id,'sku'=>$p->sku,'is_active'=>true,'verified_at'=>now()]);
        WarehouseOpenApiConnection::updateOrCreate(['warehouse_id'=>$w->id,'provider'=>$code==='CA'?'wlwy':'xlwms'],['oms_warehouse_code'=>$code==='CA'?'CA02':'US01','app_key_encrypted'=>'test','app_secret_encrypted'=>'test']);
        $stock=UsNyStockClock::utc(fn()=>WarehouseInventory::create(['warehouse_id'=>$w->id,'product_id'=>$p->id,'quantity_on_hand'=>$qoh,'quantity_reserved'=>0,'provider_available_quantity'=>$qoh,'provider_stock_synced_at'=>now()]));
        $o=$this->order($w,$p,$hold);
        $reservation=app(InventoryReservationService::class)->reserveAsSystem($o->id,$w->id,'old-'.Str::uuid());
        $this->travel(5)->minutes();
        if($code==='CA') {
            $batch=(string)Str::uuid();
            DB::table('wlwy_ca_batches')->insert(['id'=>$batch,'operator_user_id'=>User::factory()->create()->id,'status'=>'completed','dry_run'=>false,'created_at'=>now(),'updated_at'=>now()]);
            DB::table('wlwy_ca_batch_items')->insert(['batch_id'=>$batch,'order_id'=>$o->id,'shipment_id'=>$o->shipment->id,'order_no'=>'V3','reference'=>'V3-'.$o->id,'payload_hash'=>str_repeat('a',64),'status'=>'tracking_staged','result_code'=>'CA_TRACKING_STAGED','provider_order_id'=>'OMS-'.$o->id,'dry_run'=>false,'tracking_checked_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
        } else {
            DB::table('xlwms_dispatch_attempts')->insert(['order_id'=>$o->id,'warehouse_id'=>$w->id,'third_order_no'=>'BYL-ERP-'.$o->id,'state'=>'oms_create_confirmed','request_fingerprint'=>str_repeat('b',64),'oms_order_no'=>'OMS-'.$o->id,'oms_status_code'=>(string)$status,'oms_status_checked_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
        }
        $this->travel(10)->minutes();
        UsNyStockClock::utc(fn()=> $stock->forceFill(['provider_available_quantity'=>$free,'provider_stock_synced_at'=>now()])->save());
        return [$w,$p,$stock->fresh(),$o,$reservation];
    }

    public function test_ca_and_ny_same_reader_reserve_and_dispatch_contract_and_raw_commit(): void
    {
        foreach([['CA',12,4,8,4],['US-NY',36,27,27,9]] as [$code,$qoh,$free,$held,$usable]) {
            [$w,$p,$stock,$old,$reservation]=$this->fixture($code,$qoh,$free,$held);
            $read=app(InventoryAvailabilityReader::class);
            self::assertSame($usable,collect($read->forProductIds([$p->id])[$p->id])->firstWhere('warehouse_id',$w->id)['quantity_available']);
            $next=$this->order($w,$p,$usable);
            $gate=app(UsNyAllocationReservation::class);
            self::assertSame([], $gate->dispatchBlockers($next,$code));
            $new=app(InventoryReservationService::class)->reserveAsSystem($next->id,$w->id,'new-'.Str::uuid());
            self::assertSame([], $gate->dispatchBlockers($next,$code));
            $oneMore=$this->order($w,$p,1);
            self::assertNotEmpty($gate->dispatchBlockers($oneMore,$code));
            DB::transaction(fn()=>app(InventoryReservationRepository::class)->commit($new['id'],null));
            DB::transaction(fn()=>app(InventoryReservationRepository::class)->commit($new['id'],null));
            self::assertSame($qoh,$stock->fresh()->quantity_on_hand);
            self::assertSame($free,$stock->fresh()->provider_available_quantity);
            self::assertNotEmpty($gate->dispatchBlockers($oneMore,$code));
        }
        Http::assertNothingSent();
    }

    public function test_committing_older_provider_covered_reservation_does_not_reintroduce_false_stockout(): void
    {
        foreach([['CA',12,4,8,4],['US-NY',36,27,27,9]] as [$code,$qoh,$free,$held,$usable]) {
            [$w,$p,$stock,$old,$reservation]=$this->fixture($code,$qoh,$free,$held);
            DB::transaction(fn()=>app(InventoryReservationRepository::class)->commit($reservation['id'],null));
            self::assertSame(0,$stock->fresh()->quantity_reserved);
            self::assertSame($qoh,$stock->fresh()->quantity_on_hand);
            self::assertSame($free,$stock->fresh()->provider_available_quantity);
            self::assertSame($usable,app(Calc::class)->forRow($stock->fresh(),$code));
            $row=collect(app(InventoryAvailabilityReader::class)->forProductIds([$p->id])[$p->id])->firstWhere('warehouse_id',$w->id);
            self::assertSame($usable,$row['quantity_available']);
        }
    }

    public function test_actual_batch_preview_endpoints_accept_five_recovered_synthetic_orders_without_writes(): void
    {
        $actor=User::factory()->create(['is_active'=>true,'permission_mode'=>'role']);
        $role=\App\Models\Role::create(['key'=>'v3-preview','label'=>'Preview']);
        foreach(['logistics.view','logistics.operate'] as $key) $role->permissions()->firstOrCreate(['key'=>$key],['label'=>$key]);
        $actor->roles()->attach($role);
        foreach([['CA',12,4,8,1],['US-NY',36,27,27,4]] as [$code,$physical,$free,$held,$count]){
            [$w,$p]=$this->fixture($code,$physical,$free,$held);
            $ids=[];
            for($i=0;$i<$count;$i++){
                $next=$this->order($w,$p,1);
                $next->forceFill(['routing_warehouse_code'=>$code,'workflow_status'=>'sending','erp_order_id'=>'C999'.Str::random(6).'-007'])->save();
                $next->address()->create(['recipient_name'=>'Synthetic','phone'=>'10000000000','country'=>$code==='CA'?'CA':'US','province_state'=>$code==='CA'?'ON':'NY','city'=>$code==='CA'?'Toronto':'New York','address_line_1'=>'1 Test St','postal_code'=>$code==='CA'?'M5V 1A1':'10001']);
                $next->shipment->forceFill(['carrier'=>$code==='CA'?'Canada Post':'USPS','service'=>$code==='CA'?'CAPOST':'Priority'])->save();
                $next->shipment->overseaReview()->create(['status'=>'approved','reviewed_warehouse_id'=>$w->id,'reviewed_by'=>$actor->id,'reviewed_at'=>now()]);
                $ids[]=$next->id;
            }
            $before=DB::table('inventory_reservations')->count();
            $path=$code==='CA'?'/logistics/oversea/ca/wlwy/batch/preview':'/logistics/oversea/us-ny/xlwms/batch/preview';
            $response=$this->actingAs($actor)->getJson($path.'?scope=selected&order_ids='.implode(',',$ids))->assertOk();
            self::assertSame($count,$response->json('count'),json_encode($response->json('items')));
            self::assertSame($before,DB::table('inventory_reservations')->count());
        }
        Http::assertNothingSent();
    }

    public function test_unknown_changed_stale_and_cancelled_receipts_never_credit_stock(): void
    {
        [$w,$p,$stock,$old,$reservation]=$this->fixture('US-NY',36,27,27);
        $next=$this->order($w,$p,1);
        $gate=app(UsNyAllocationReservation::class);
        DB::table('xlwms_dispatch_attempts')->where('order_id',$old->id)->update(['state'=>'uncertain_manual_reconcile']);
        self::assertNotEmpty($gate->dispatchBlockers($next,'US-NY'));
        try { DB::transaction(fn()=>app(InventoryReservationRepository::class)->release($reservation['id'],null,'test')); self::fail('uncertain release'); }
        catch(\DomainException $e) { self::assertStringContainsString('verify provider cancellation',$e->getMessage()); }
        self::assertSame(27,$stock->fresh()->quantity_reserved);
        DB::table('xlwms_dispatch_attempts')->where('order_id',$old->id)->update(['state'=>'oms_create_confirmed']);
        $old->items()->update(['quantity'=>26,'updated_at'=>now()->addSecond()]);
        self::assertNotEmpty($gate->dispatchBlockers($next,'US-NY'));
        $old->items()->update(['quantity'=>27,'updated_at'=>now()->subHour()]);
        DB::table('xlwms_dispatch_attempts')->where('order_id',$old->id)->update(['oms_status_code'=>'4']);
        self::assertNotEmpty($gate->dispatchBlockers($next,'US-NY'));
        $this->travel(3)->hours();
        self::assertSame(['US_NY_OMS_SKU_NOT_FRESH'],$gate->dispatchBlockers($next,'US-NY'));
        Http::assertNothingSent();
    }
}
