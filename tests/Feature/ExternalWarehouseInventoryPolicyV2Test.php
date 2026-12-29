<?php

namespace Tests\Feature;

use App\Modules\Inventory\Application\ExternalWarehouseInventoryPolicy as Policy;
use App\Modules\Inventory\Application\InventoryReservationService;
use App\Modules\Inventory\Application\Contracts\InventoryAvailabilityReader;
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

final class ExternalWarehouseInventoryPolicyV2Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp():void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        if(DB::connection()->getDriverName()==='mysql') DB::statement("SET time_zone = '+00:00'");
        config(['wlwy.ca_inventory_apply_enabled'=>true,'wlwy.ca_batch_read_enabled'=>true,'wlwy.ca_customer_code'=>'CA-FIXTURE',
            'xlwms.us_ny_inventory_physical_apply_enabled'=>true,'warehouse_final_sku.require_verified_mapping'=>true]);
    }

    private function order(Warehouse $w, Product $p, User $actor, int $qty=1):Order
    {
        $code=$w->code;
        $o=Order::create(['internal_order_number'=>'V2-'.Str::uuid(),'erp_order_id'=>'C999'.Str::random(6).'-007','source_type'=>'manual','order_kind'=>'customer','order_date'=>now()->toDateString(),'order_status'=>'pending_shipment','routing_warehouse_code'=>$code,'workflow_status'=>'sending']);
        $o->items()->create(['product_id'=>$p->id,'sku'=>$p->sku,'product_summary'=>'Synthetic','quantity'=>$qty,'unit_price'=>1,'line_revenue'=>$qty]);
        $o->address()->create(['recipient_name'=>'Synthetic','phone'=>'10000000000','country'=>$code==='CA'?'CA':($code==='DE'?'DE':'US'),'province_state'=>$code==='CA'?'ON':($code==='DE'?'NI':'NY'),'city'=>$code==='CA'?'Toronto':($code==='DE'?'Hannover':'New York'),'address_line_1'=>'1 Test St','postal_code'=>$code==='CA'?'M5V 1A1':($code==='DE'?'30159':'10001')]);
        $ship=$o->shipment()->create(['warehouse_id'=>$w->id,'shipment_status'=>'pending','warehouse_selection_source'=>'manual','carrier'=>$code==='CA'?'Canada Post':($code==='DE'?'DHL':'USPS'),'service'=>$code==='DE'?'DHL PAKET International':($code==='US-SM'?'No_Shipping_Service':'Priority')]);
        $ship->overseaReview()->create(['status'=>'approved','reviewed_warehouse_id'=>$w->id,'reviewed_by'=>$actor->id,'reviewed_at'=>now()]);
        return $o->fresh();
    }

    private function actor():User
    {
        $u=User::factory()->create(['is_active'=>true,'permission_mode'=>'role']);
        $r=\App\Models\Role::create(['key'=>'v2-'.Str::random(6),'label'=>'V2']);
        foreach(['logistics.view','logistics.operate','inventory.operate'] as $key) $r->permissions()->firstOrCreate(['key'=>$key],['label'=>$key]);
        $u->roles()->attach($r);
        return $u;
    }

    private function fixture(string $code, ?int $available, int $physical=20, int $reserved=9):array
    {
        $w=Warehouse::where('code',$code)->firstOrFail();
        $p=Product::create(['sku'=>'EXT-'.$code.'-'.Str::random(6),'name'=>'Synthetic']);
        ProductWarehouseSku::create(['product_id'=>$p->id,'warehouse_id'=>$w->id,'sku'=>$p->sku,'is_active'=>true,'verified_at'=>now()]);
        if(in_array($code,['CA','US-NY','DE','US-SM'])) WarehouseOpenApiConnection::updateOrCreate(['warehouse_id'=>$w->id,'provider'=>$code==='CA'?'wlwy':'xlwms'],['oms_warehouse_code'=>match($code){'CA'=>'CA02','US-NY'=>'US01','DE'=>'Hannover',default=>'Yangfan'},'app_key_encrypted'=>'synthetic','app_secret_encrypted'=>'synthetic']);
        $stock=UsNyStockClock::utc(fn()=>WarehouseInventory::create(['warehouse_id'=>$w->id,'product_id'=>$p->id,'quantity_on_hand'=>$physical,'quantity_reserved'=>$reserved,'provider_available_quantity'=>$available,'provider_stock_synced_at'=>$available===null?null:now()]));
        return [$w,$p,$stock];
    }

    public function test_all_five_external_warehouses_read_provider_only_and_never_create_or_deduct_holds():void
    {
        $actor=$this->actor();
        foreach(Policy::CODES as $code){
            [$w,$p,$stock]=$this->fixture($code,4,12,8);
            $o=$this->order($w,$p,$actor,5);
            $svc=app(InventoryReservationService::class);
            $r=$svc->reserve($o->id,$w->id,'provider-v2-'.$o->id,null,$actor);
            self::assertSame('provider_managed',$r['status']);
            self::assertNull($r['id']);
            self::assertNull($svc->activeForOrder($o->id));
            $row=collect(app(InventoryAvailabilityReader::class)->forProductIds([$p->id])[$p->id])->firstWhere('warehouse_id',$w->id);
            self::assertSame(4,$row['quantity_available']);
            self::assertSame(0,$row['quantity_reserved']);
            self::assertSame([['code'=>'PROVIDER_STOCK_LOW','sku'=>$p->sku,'required'=>5,'available'=>4]],Policy::advisory($o));
            app(UsNyAllocationReservation::class)->sync($o,$w->id,$actor,$code);
            app(UsNyAllocationReservation::class)->commit($o,$w->id,$actor,$code);
            self::assertSame(12,$stock->fresh()->quantity_on_hand);
            self::assertSame(4,$stock->fresh()->provider_available_quantity);
            self::assertSame(8,$stock->fresh()->quantity_reserved);
        }
        self::assertSame(0,DB::table('inventory_reservations')->count());
        Http::assertNothingSent();
    }

    public function test_all_five_warehouses_decouple_known_numbers_from_every_timestamp(): void
    {
        config(['inventory_sku_gate.enabled'=>true]);
        $actor=$this->actor();
        foreach(Policy::CODES as $code) {
            [$w,$p,$stock]=$this->fixture($code,7,8,0);
            $o=$this->order($w,$p,$actor);
            $read=fn()=>collect(app(InventoryAvailabilityReader::class)->forProductIds([$p->id])[$p->id])->firstWhere('warehouse_id',$w->id);
            foreach([now()->subDays(90),now()->addHours(8),null] as $clock) {
                $stock->forceFill(['provider_stock_synced_at'=>$clock,'provider_stock_state'=>'verified'])->save();
                $row=$read();
                self::assertSame(7,$row['quantity_available'],$code);
                self::assertTrue($row['can_auto_allocate'],$code);
                self::assertNotNull($row['provider_stock_warning'],$code);
                self::assertSame([],Policy::advisory($o),$code);
                self::assertSame([],app(UsNyAllocationReservation::class)->dispatchBlockers($o,$code),$code);
            }
            // A failed refresh retains the last actual quantity; explicit identity invalidation does not.
            Policy::markReadFailure($w->id);
            self::assertSame(7,$read()['quantity_available'],$code);
            self::assertTrue($read()['can_auto_allocate'],$code);
            self::assertStringContainsString('同步失败',$read()['provider_stock_warning']);
            $stock->refresh()->forceFill(['provider_stock_state'=>'identity_invalidated'])->save();
            self::assertNull($read()['quantity_available'],$code);
            self::assertSame(7,$read()['provider_raw_available'],$code);
            self::assertFalse($read()['can_auto_allocate'],$code);
            self::assertSame('PROVIDER_STOCK_UNKNOWN',Policy::advisory($o)[0]['code'],$code);
            self::assertSame([],app(UsNyAllocationReservation::class)->dispatchBlockers($o,$code),$code);
            $stock->refresh()->forceFill(['provider_stock_state'=>'verified','provider_available_quantity'=>0])->save();
            self::assertSame(0,$read()['quantity_available'],$code);
            self::assertSame('PROVIDER_STOCK_LOW',Policy::advisory($o)[0]['code'],$code);
            self::assertSame([],app(UsNyAllocationReservation::class)->dispatchBlockers($o,$code),$code);
            $stock->refresh()->forceFill(['provider_stock_state'=>null,'provider_available_quantity'=>null])->save();
            self::assertNull($read()['quantity_available'],$code);
            self::assertSame('PROVIDER_STOCK_UNKNOWN',Policy::advisory($o)[0]['code'],$code);
            self::assertSame([],app(UsNyAllocationReservation::class)->dispatchBlockers($o,$code),$code);
            self::assertSame(8,$stock->fresh()->quantity_on_hand);
            self::assertSame(0,$stock->fresh()->quantity_reserved);
        }
        Http::assertNothingSent();
    }

    public function test_retirement_migration_keeps_original_holds_raw_stock_and_domestic_history():void
    {
        $actor=$this->actor();
        $external=[];
        foreach(Policy::CODES as $code){
            [$w,$p,$stock]=$this->fixture($code,4,12,8);
            $o=$this->order($w,$p,$actor);
            $id=DB::table('inventory_reservations')->insertGetId(['reservation_key'=>'legacy-'.$o->id,'payload_hash'=>str_repeat('a',64),'order_id'=>$o->id,'warehouse_id'=>$w->id,'status'=>'reserved','created_at'=>now(),'updated_at'=>now()]);
            DB::table('inventory_reservation_items')->insert(['inventory_reservation_id'=>$id,'warehouse_inventory_id'=>$stock->id,'product_id'=>$p->id,'quantity'=>8,'created_at'=>now(),'updated_at'=>now()]);
            $external[$id]=$stock;
        }
        $factory=Warehouse::where('code','FACTORY')->firstOrFail();
        $p=Product::create(['sku'=>'LOCAL-RETIRE','name'=>'Synthetic']);
        $local=WarehouseInventory::create(['warehouse_id'=>$factory->id,'product_id'=>$p->id,'quantity_on_hand'=>20,'quantity_reserved'=>3]);
        $migration=require database_path('migrations/2026_12_28_081500_retire_external_warehouse_reservations.php');
        $migration->up();$migration->up();
        foreach($external as $id=>$stock){
            self::assertSame('released',DB::table('inventory_reservations')->where('id',$id)->value('status'));
            self::assertSame('provider_managed_inventory_v2',DB::table('inventory_reservations')->where('id',$id)->value('release_reason'));
            self::assertSame(8,(int)DB::table('inventory_reservation_items')->where('inventory_reservation_id',$id)->value('quantity'));
            self::assertSame(12,$stock->fresh()->quantity_on_hand);
            self::assertSame(4,$stock->fresh()->provider_available_quantity);
            self::assertSame(0,$stock->fresh()->quantity_reserved);
        }
        self::assertSame(5,DB::table('inventory_adjustments')->where('reason','provider_managed_inventory_v2')->count());
        self::assertSame(3,$local->fresh()->quantity_reserved);
        self::assertSame(20,$local->fresh()->quantity_on_hand);
        try {
            $migration->down();
            self::fail('unsafe rollback must not reactivate historical provider holds');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Cannot reactivate',$e->getMessage());
        }
        self::assertSame(5,DB::table('inventory_reservations')->where('release_reason','provider_managed_inventory_v2')->count());
        Http::assertNothingSent();
    }

    public function test_de_moreplus_and_us_sm_real_preview_export_paths_are_advisory():void
    {
        $actor=$this->actor();
        config(['xlwms.de_verified_channel_codes'=>['DHL PAKET International N'],'xlwms.us_sm_oms_logistics_channel'=>'No_Shipping_Service']);
        foreach([['DE','/logistics/oversea/de-tianyun/xlwms/batch','CONFIRM_DE_TIANYUN_BATCH_'],['US-LA','/logistics/oversea/us-moreplus/shipout/batch','CONFIRM_MOREPLUS_BATCH_']] as [$code,$path,$confirm]){
            [$w,$p,$stock]=$this->fixture($code,0);
            $o=$this->order($w,$p,$actor);
            $this->actingAs($actor)->withSession(['_token'=>'v2-token'])->withHeader('X-CSRF-TOKEN','v2-token');
            $query='?scope=selected&order_ids='.$o->id;
            $preview=$this->getJson($path.'/preview'.$query)->assertOk()->json();
            self::assertSame(1,$preview['count'],json_encode($preview));
            self::assertSame(0,$preview['items'][0]['stock_details'][0]['available']);
            \Illuminate\Support\Facades\Queue::fake();
            $body=['scope'=>'selected','order_ids'=>(string)$o->id,'fingerprint'=>$preview['fingerprint'],'confirmation'=>'wrong'];
            $this->postJson($path.'/start',$body)->assertStatus(422);
            $body['confirmation']=$confirm.'1';
            $this->postJson($path.'/start',$body)->assertStatus(202);
            self::assertSame(0,DB::table('inventory_reservations')->count());
            self::assertSame(0,$stock->fresh()->provider_available_quantity);
        }
        [$w,$p,$stock]=$this->fixture('US-SM',null);
        $o=$this->order($w,$p,$actor);
        $preview=app(\App\Modules\Logistics\Application\Xlwms\SingleOrderPreview::class)->forOrder($o,true,false,'US-SM');
        self::assertSame([],$preview['blockers']);
        self::assertSame('PROVIDER_STOCK_UNKNOWN',$preview['stock_details'][0]['code']);
        $this->get('/logistics/oversea/us-3sm/orders/'.$o->id.'/manual-export')->assertOk();
        self::assertSame(0,DB::table('inventory_reservations')->count());
        self::assertNull($stock->fresh()->provider_available_quantity);
        Http::assertNothingSent();
    }

    public function test_ca_and_ny_actual_routes_accept_zero_or_unknown_with_explicit_operator_confirmation():void
    {
        $actor=$this->actor();
        foreach([['CA',0,1],['US-NY',null,4]] as [$code,$free,$count]){
            [$w,$p,$stock]=$this->fixture($code,$free);
            $ids=[];
            for($i=0;$i<$count;$i++) $ids[]=$this->order($w,$p,$actor)->id;
            $path=$code==='CA'?'/logistics/oversea/ca/wlwy/batch':'/logistics/oversea/us-ny/xlwms/batch';
            $this->actingAs($actor)->withSession(['_token'=>'v2-token'])->withHeader('X-CSRF-TOKEN','v2-token');
            $preview=$this->getJson($path.'/preview?scope=selected&order_ids='.implode(',',$ids))->assertOk()->json();
            self::assertSame($count,$preview['count'],json_encode($preview['items']));
            foreach($preview['items'] as $row) {
                self::assertTrue($row['ready']);
                self::assertSame($free,$row['stock_details'][0]['available']);
            }
            \Illuminate\Support\Facades\Queue::fake();
            $body=['scope'=>'selected','order_ids'=>implode(',',$ids),'fingerprint'=>$preview['fingerprint'],'confirmation'=>'wrong'];
            $this->postJson($path.'/start',$body)->assertStatus(409);
            $body['confirmation']=($code==='CA'?'CONFIRM_CA_BATCH_':'CONFIRM_US_NY_BATCH_').$count;
            $this->postJson($path.'/start',$body)->assertStatus(202);
            $this->postJson($path.'/start',$body)->assertStatus(409);
            self::assertSame(0,DB::table('inventory_reservations')->count());
            self::assertSame(9,$stock->fresh()->quantity_reserved);
            self::assertSame(20,$stock->fresh()->quantity_on_hand);
        }
        Http::assertNothingSent();
    }
}
