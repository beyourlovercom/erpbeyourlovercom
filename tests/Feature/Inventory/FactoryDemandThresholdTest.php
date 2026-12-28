<?php
namespace Tests\Feature\Inventory;

use App\Modules\Identity\Infrastructure\Models\{Permission,Role,User};
use App\Modules\Inventory\Application\FactoryDemandForecast;
use App\Modules\Inventory\Infrastructure\Models\{Warehouse,WarehouseInventory};
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Products\Infrastructure\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class FactoryDemandThresholdTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void { parent::setUp(); $this->withoutVite(); }

    public function test_threshold_calculation_and_zero_sales_with_manual_override(): void
    {
        $r=FactoryDemandForecast::calculate(339,12,null);
        $this->assertSame(113.0,$r['monthly_average']);
        $this->assertSame(226,$r['two_month_demand']);
        $this->assertSame(214,$r['shortage_quantity']);
        $this->assertSame('warning',$r['status']);
        $this->assertSame('no_sales',FactoryDemandForecast::calculate(0,1,null)['status']);
        $this->assertSame('warning',FactoryDemandForecast::calculate(0,1,20)['status']);
        $this->assertSame('normal',FactoryDemandForecast::calculate(339,12,10)['status']);
    }

    public function test_paid_original_customer_orders_drive_demand_and_override_can_reset(): void
    {
        $w=Warehouse::where('code','FACTORY')->firstOrFail();
        $p=Product::create(['sku'=>'FACT-PAID','name'=>'Test','source_type'=>'manual','product_type'=>'simple']);
        $stock=WarehouseInventory::create(['warehouse_id'=>$w->id,'product_id'=>$p->id,'quantity_on_hand'=>12,'quantity_reserved'=>2]);
        $this->order($p,300,true,'customer','pending_shipment','completed');
        $this->order($p,200,false,'customer','pending_shipment','pending');
        $this->order($p,60,true,'customer','cancelled','refunded');
        $this->order($p,99,true,'kol_fulfillment','shipped','completed');
        $user=$this->userWith(['inventory.view','inventory.operate']);
        $this->actingAs($user)->get('/inventory/factory')->assertOk()->assertInertia(fn($page)=>$page
            ->where('warehouse.inventories.0.factory_demand.sales_90d',300)
            ->where('warehouse.inventories.0.factory_demand.two_month_demand',200)
            ->where('warehouse.inventories.0.factory_demand.shortage_quantity',190)
            ->where('warehouse.inventories.0.factory_demand.status','warning'));
        $this->actingAs($user)->patch('/inventory/factory/stock/'.$stock->id.'/factory-demand',['manual_two_month_demand'=>9])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(9,$stock->fresh()->two_month_demand_override);
        $this->actingAs($user)->get('/inventory/factory')->assertOk()->assertInertia(fn($page)=>$page
            ->where('warehouse.inventories.0.factory_demand.two_month_demand',9)
            ->where('warehouse.inventories.0.factory_demand.status','normal')
            ->where('warehouse.inventories.0.factory_demand.is_manual',true));
        // Weekly stock snapshot must update quantity without erasing the manual demand override.
        $service=app(\App\Modules\Inventory\Application\InventoryBatchSyncService::class);
        $batch=$service->preview($w,[new \App\Modules\Inventory\Application\Sync\NormalizedRow(1,'FACT-PAID','sellable',null,null,3)],'paste','partial',null,null,$user);
        $service->confirm($batch,$user);
        $this->assertSame(3,$stock->fresh()->quantity_on_hand);
        $this->assertSame(9,$stock->fresh()->two_month_demand_override);
        $this->actingAs($user)->patch('/inventory/factory/stock/'.$stock->id.'/factory-demand',['manual_two_month_demand'=>null])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($stock->fresh()->two_month_demand_override);
        $this->assertDatabaseHas('audit_records',['action'=>'inventory.factory_demand_override_updated']);
    }

    public function test_security_invalid_values_and_other_warehouse_unchanged(): void
    {
        $w=Warehouse::where('code','FACTORY')->firstOrFail();
        $de=Warehouse::where('slug','de')->firstOrFail();
        $p=Product::create(['sku'=>'FACT-SEC','name'=>'Test','source_type'=>'manual','product_type'=>'simple']);
        $f=WarehouseInventory::create(['warehouse_id'=>$w->id,'product_id'=>$p->id,'quantity_on_hand'=>12,'quantity_reserved'=>0]);
        $o=WarehouseInventory::create(['warehouse_id'=>$de->id,'product_id'=>$p->id,'quantity_on_hand'=>2,'quantity_reserved'=>0,'provider_available_quantity'=>2,'provider_stock_synced_at'=>now()]);
        $this->actingAs($this->userWith(['inventory.view']))->patch('/inventory/factory/stock/'.$f->id.'/factory-demand',['manual_two_month_demand'=>80])->assertForbidden();
        $this->actingAs($this->userWith(['inventory.view','inventory.operate']))->patch('/inventory/de/stock/'.$o->id.'/factory-demand',['manual_two_month_demand'=>80])->assertNotFound();
        $this->patch('/inventory/factory/stock/'.$o->id.'/factory-demand',['manual_two_month_demand'=>80])->assertNotFound();
        $this->patch('/inventory/factory/stock/'.$f->id.'/factory-demand',['manual_two_month_demand'=>-1])->assertSessionHasErrors('manual_two_month_demand');
        $this->assertNull($f->fresh()->two_month_demand_override);
        $this->actingAs($this->userWith(['inventory.view']))->get('/inventory/de')->assertOk()->assertInertia(fn($page)=>$page
            ->where('warehouse.inventories.0.factory_demand',null)
            ->where('warehouse.inventories.0.stock_status','low_stock'));
    }

    public function test_factory_participates_in_restock_gap_scope_with_existing_demand_policy(): void
    {
        config(['restock_gap.enabled'=>true]);
        $w=Warehouse::where('code','FACTORY')->firstOrFail();$w->update(['is_active'=>true]);
        $p=Product::create(['sku'=>'FACT-GAP','name'=>'Fixture','is_active'=>true]);
        $stock=WarehouseInventory::create(['warehouse_id'=>$w->id,'product_id'=>$p->id,'quantity_on_hand'=>12,'quantity_reserved'=>2]);
        $this->order($p,300,true,'customer','pending_shipment','completed');
        $this->order($p,999,false,'customer','pending_shipment','pending');
        $held=Product::create(['sku'=>'FACT-GAP-HELD','name'=>'Held','is_active'=>true]);
        WarehouseInventory::create(['warehouse_id'=>$w->id,'product_id'=>$held->id,'quantity_on_hand'=>100,'two_month_demand_override'=>200])->forceFill(['factory_native_status'=>'held'])->save();
        $source=app(\App\Modules\Inventory\Application\RestockGapSource::class);
        $cases=app(\App\Modules\Inventory\Application\RestockGapCases::class);
        $u=$this->userWith(['inventory.view','inventory.operate','inventory.warehouses.manage']);
        $codes=collect($source->warehouses())->pluck('code');self::assertTrue($codes->contains('FACTORY'));self::assertFalse($codes->contains('007'));self::assertFalse($codes->contains('US-AMZ'));
        $bundle=Product::create(['sku'=>'FACT&A','name'=>'Bundle','is_active'=>true]);WarehouseInventory::create(['warehouse_id'=>$w->id,'product_id'=>$bundle->id,'quantity_on_hand'=>0,'two_month_demand_override'=>200]);
        $f=$source->forWarehouse($w);self::assertArrayNotHasKey($bundle->id,$f);self::assertSame(200,$f[$p->id]['factory_demand']);self::assertSame(300,$f[$p->id]['factory_sales_90d']);self::assertSame(190,$f[$p->id]['shortfall_qty']);self::assertSame(10,$f[$p->id]['available']);self::assertSame([], $f[$p->id]['batches']);self::assertFalse($f[$held->id]['data_valid']);self::assertNull($f[$held->id]['available']);
        $cases->refresh($w);$q=fn()=>\Illuminate\Support\Facades\DB::table('inventory_restock_gap_cases')->where('warehouse_id',$w->id)->where('product_id',$p->id)->first();
        self::assertSame('needs_action',$q()->state);$this->assertDatabaseMissing('inventory_restock_gap_cases',['warehouse_id'=>$w->id,'product_id'=>$held->id]);
        $this->actingAs($u)->get('/inventory/restock-gaps/settings')->assertOk()->assertInertia(fn($page)=>$page->where('warehouses',fn($warehouses)=>collect($warehouses)->contains(fn($item)=>$item['code']==='FACTORY')));
        $this->get('/inventory/factory')->assertOk()->assertInertia(fn($page)=>$page->where('restockGapEnabled',true));
        $r=$q();$cases->acknowledge($r->id,$r->revision,'wait','factory replenishment',null,$u);$cases->refresh($w);self::assertSame('following',$q()->state);
        $scope=['warehouse_ids'=>null,'mode'=>'all','product_ids'=>[],'exceptions'=>[(string)$p->id=>[$w->id]]];$url='/inventory/restock-gaps/settings';
        $preview=$this->postJson($url.'/preview',$scope)->assertOk()->assertJsonPath('pause',1)->json();
        $this->postJson($url,[...$scope,'revision'=>$preview['revision'],'token'=>$preview['token'],'confirmed'=>true])->assertOk();self::assertSame('paused',$q()->state);
        $scope['exceptions']=[];$preview=$this->postJson($url.'/preview',$scope)->assertOk()->assertJsonPath('resume',1)->json();
        $this->postJson($url,[...$scope,'revision'=>$preview['revision'],'token'=>$preview['token'],'confirmed'=>true])->assertOk();self::assertSame('following',$q()->state);
        $stock->update(['two_month_demand_override'=>9]);$cases->refresh($w);self::assertSame('resolved',$q()->state);self::assertSame(12,$stock->fresh()->quantity_on_hand);
    }

    private function order(Product $product,int $qty,bool $paid,string $kind,string $status,string $provider): void
    {
        static $seq=0;
        $o=Order::create(['internal_order_number'=>'FACT-TEST-'.(++$seq),'source_type'=>$kind==='customer'?'woocommerce':'manual_other','order_kind'=>$kind,'order_status'=>$status,'order_date'=>today()]);
        $o->items()->create(['product_id'=>$product->id,'sku'=>$product->sku,'product_summary'=>$product->name,'quantity'=>$qty,'unit_price'=>1,'line_revenue'=>$qty]);
        $o->financials()->create(['paid_at'=>$paid?now():null,'provider_order_status'=>$provider]);
    }
    private function userWith(array $perms): User
    {
        $user=User::factory()->create(['is_active'=>true]);$role=Role::create(['key'=>'factory-test-'.uniqid(),'label'=>'Factory Test']);
        foreach($perms as $key){$p=Permission::firstOrCreate(['key'=>$key],['label'=>$key]);$role->permissions()->syncWithoutDetaching([$p->id]);}
        $user->roles()->attach($role);return $user;
    }
}
