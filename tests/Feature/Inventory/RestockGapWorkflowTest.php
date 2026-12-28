<?php

namespace Tests\Feature\Inventory;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\Permission;
use App\Modules\Inventory\Application\RestockGapCases;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Inventory\Infrastructure\Models\WarehouseInventory;
use App\Modules\Products\Infrastructure\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class RestockGapWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function employee(bool $write): User
    {
        $u=User::factory()->create(['is_active'=>true]);
        $r=Role::create(['key'=>Str::random(16),'label'=>'Gap fixture']);
        foreach($write?['inventory.view','inventory.operate','logistics.view','logistics.operate']:['inventory.view'] as $k)
            $r->permissions()->attach(Permission::firstOrCreate(['key'=>$k],['label'=>$k]));
        $u->roles()->attach($r);
        return $u;
    }

    public function test_real_supply_forecast_acknowledge_and_deduplicate_notifications(): void
    {
        self::assertSame('sqlite',DB::getDriverName());
        self::assertSame(':memory:',DB::connection()->getDatabaseName());
        config(['restock_gap.enabled'=>true,'inventory_sku_gate.enabled'=>false]);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-11 12:00:00','Asia/Shanghai'));
        $u=$this->employee(true);
        $this->actingAs($u);
        $w=Warehouse::query()->where('code','US-LA')->first()??Warehouse::create(['slug'=>'gap-la','code'=>'US-LA','name'=>'MOREPLUS','country_code'=>'US','is_active'=>true]);
        $w->update(['is_active'=>true,'replenishment_lead_time_days'=>50]);
        $p=Product::create(['sku'=>'RESTOCK-GAP-TEST','name'=>'Synthetic fixture','is_active'=>true]);
        $stock=WarehouseInventory::create(['warehouse_id'=>$w->id,'product_id'=>$p->id,'quantity_on_hand'=>60,'quantity_reserved'=>0,'provider_available_quantity'=>60,'provider_stock_synced_at'=>now()]);
        $o=DB::table('orders')->insertGetId(['internal_order_number'=>'GAP-DEMAND-1','source_type'=>'woocommerce','order_kind'=>'customer','order_date'=>now()->toDateString(),'order_status'=>'shipped']);
        DB::table('order_items')->insert(['order_id'=>$o,'product_id'=>$p->id,'product_summary'=>'Fixture','sku'=>$p->sku,'quantity'=>360,'unit_price'=>1,'line_revenue'=>360]);
        DB::table('shipments')->insert(['order_id'=>$o,'warehouse_id'=>$w->id,'shipment_status'=>'shipped','carrier'=>'TEST','tracking_number'=>'GAP-DEMAND-1','shipped_at'=>now()]);
        $input=['reference'=>'GAP-TEST-1','warehouse_id'=>$w->id,'lines'=>[['product_id'=>$p->id,'requested_qty'=>300,'units_per_carton'=>1,'rounding'=>'up']],'cartons'=>[]];
        $order=$this->postJson('/logistics/independent-restock',$input)->assertCreated()->json('id');
        $this->putJson('/logistics/independent-restock/'.$order,[...$input,'revision'=>0,'action'=>'arrange'])->assertOk();
        $cases=app(RestockGapCases::class);
        $cases->setEta($w,'order:'.$order,'2027-01-30',$u);
        $row=fn()=>DB::table('inventory_restock_gap_cases')->where('warehouse_id',$w->id)->where('product_id',$p->id)->first();
        $r=$row();self::assertNotNull($r);self::assertSame('needs_action',$r->state);
        $f=json_decode($r->current_snapshot,true);
        self::assertSame(30,$f['gap_days']);self::assertSame(90,$f['shortfall_qty']);
        $notices=fn()=>$u->notifications()->get()->filter(fn($n)=>($n->data['entity_type']??null)==='inventory_restock_gap_case' && (int)($n->data['entity_id']??0)===$r->id);
        self::assertCount(1,$notices());
        $cases->refresh($w);self::assertCount(1,$notices());
        $this->actingAs($this->employee(false))->post('/inventory/restock-gaps/'.$r->id.'/acknowledge',['revision'=>$r->revision,'plan'=>'wait','acknowledged'=>true])->assertForbidden();
        $this->actingAs($u)->post('/inventory/restock-gaps/'.$r->id.'/acknowledge',['revision'=>$r->revision,'plan'=>'wait','acknowledged'=>true])->assertRedirect();
        self::assertSame('following',$row()->state);
        self::assertCount(0,$notices()->whereNull('read_at'));
        $rev=$row()->revision;
        $cases->refresh($w);
        self::assertSame($rev,$row()->revision);
        $cases->setEta($w,'order:'.$order,'2027-02-01',$u);
        self::assertSame('following',$row()->state);
        $cases->setEta($w,'order:'.$order,'2027-02-02',$u);
        self::assertSame('needs_action',$row()->state);
        self::assertSame('eta_delayed',$row()->reason);
        $cases->refresh($w);self::assertCount(2,$notices());
        $this->get('/inventory/restock-gaps?warehouse_id='.$w->id)->assertOk();
        self::assertSame(60,(int)$stock->fresh()->quantity_on_hand);
        self::assertSame(0,(int)$stock->fresh()->quantity_reserved);
    }
    public function test_scope_preview_pause_resume_and_permissions(): void
    {
        config(['restock_gap.enabled'=>true,'inventory_sku_gate.enabled'=>false]);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-12 12:00:00','Asia/Shanghai'));
        $operator=$this->employee(true);$manager=$this->employee(true);
        $manager->roles()->first()->permissions()->attach(Permission::firstOrCreate(['key'=>'inventory.warehouses.manage'],['label'=>'manage']));
        $manager->unsetRelation('roles');
        $w=Warehouse::query()->where('code','US-LA')->first()??Warehouse::create(['slug'=>'gap-la','code'=>'US-LA','name'=>'MOREPLUS','country_code'=>'US','is_active'=>true]);
        $w->update(['is_active'=>true,'replenishment_lead_time_days'=>50]);
        $p=Product::create(['sku'=>'SCOPE-TEST','name'=>'Synthetic scope fixture','is_active'=>true]);
        $stock=WarehouseInventory::create(['warehouse_id'=>$w->id,'product_id'=>$p->id,'quantity_on_hand'=>60,'quantity_reserved'=>0,'provider_available_quantity'=>60,'provider_stock_synced_at'=>now()]);
        $o=DB::table('orders')->insertGetId(['internal_order_number'=>'SCOPE-DEMAND-1','source_type'=>'woocommerce','order_kind'=>'customer','order_date'=>now()->toDateString(),'order_status'=>'shipped']);
        DB::table('order_items')->insert(['order_id'=>$o,'product_id'=>$p->id,'product_summary'=>'Fixture','sku'=>$p->sku,'quantity'=>360,'unit_price'=>1,'line_revenue'=>360]);
        DB::table('shipments')->insert(['order_id'=>$o,'warehouse_id'=>$w->id,'shipment_status'=>'shipped','carrier'=>'TEST','tracking_number'=>'SCOPE-DEMAND-1','shipped_at'=>now()]);
        $cases=app(RestockGapCases::class);$cases->refresh($w);
        $row=fn()=>DB::table('inventory_restock_gap_cases')->where('warehouse_id',$w->id)->where('product_id',$p->id)->first();
        $r=$row();self::assertSame('needs_action',$r->state);
        $notices=fn()=>$operator->notifications()->get()->filter(fn($n)=>($n->data['entity_type']??null)==='inventory_restock_gap_case' && (int)($n->data['entity_id']??0)===$r->id);
        $url='/inventory/restock-gaps/settings';
        $default=['warehouse_ids'=>null,'mode'=>'all','product_ids'=>[],'exceptions'=>[]];
        $exclude=[...$default,'product_ids'=>[$p->id]];
        $this->actingAs($operator)->get($url)->assertForbidden();
        $this->postJson($url.'/preview',$exclude)->assertForbidden();
        $this->postJson($url,$exclude)->assertForbidden();
        $this->actingAs($manager)->get($url)->assertOk();
        $this->postJson($url.'/preview',[...$default,'warehouse_ids'=>[999999]])->assertUnprocessable();
        $this->postJson($url.'/preview',[...$default,'product_ids'=>[999999]])->assertUnprocessable();
        $preview=$this->postJson($url.'/preview',$exclude)->assertOk()->assertJsonPath('pause',1)->assertJsonPath('pending',1)->json();
        self::assertSame('needs_action',$row()->state);self::assertCount(1,$notices()->whereNull('read_at'));
        $this->postJson($url,[...$exclude,'revision'=>$preview['revision'],'token'=>$preview['token'],'confirmed'=>false])->assertUnprocessable();
        $this->postJson($url,[...$exclude,'revision'=>$preview['revision'],'token'=>$preview['token'],'confirmed'=>true])->assertOk()->assertJsonPath('paused',1);
        self::assertSame('paused',$row()->state);self::assertSame('needs_action',$row()->paused_from_state);self::assertSame($r->current_snapshot,$row()->current_snapshot);self::assertCount(0,$notices()->whereNull('read_at'));
        $cases->refresh($w);self::assertSame('paused',$row()->state);self::assertCount(1,$notices());
        $this->postJson($url,[...$exclude,'revision'=>$preview['revision'],'token'=>$preview['token'],'confirmed'=>true])->assertConflict();
        $this->get('/inventory/restock-gaps?state=paused')->assertOk();
        $preview=$this->postJson($url.'/preview',$default)->assertOk()->assertJsonPath('resume',1)->json();
        $this->postJson($url,[...$default,'revision'=>$preview['revision'],'token'=>$preview['token'],'confirmed'=>true])->assertOk();
        self::assertSame('needs_action',$row()->state);self::assertCount(2,$notices());
        $cases->acknowledge($r->id,$row()->revision,'wait','Preserve decision',null,$operator);$accepted=$row()->accepted_snapshot;
        $local=[...$default,'exceptions'=>[(string)$p->id=>[$w->id]]];
        $preview=$this->postJson($url.'/preview',$local)->assertOk()->assertJsonPath('pause',1)->json();
        $this->postJson($url,[...$local,'revision'=>$preview['revision'],'token'=>$preview['token'],'confirmed'=>true])->assertOk();
        self::assertSame('paused',$row()->state);self::assertSame($accepted,$row()->accepted_snapshot);self::assertSame('Preserve decision',$row()->note);
        $preview=$this->postJson($url.'/preview',$default)->assertOk()->json();
        $this->postJson($url,[...$default,'revision'=>$preview['revision'],'token'=>$preview['token'],'confirmed'=>true])->assertOk();
        self::assertSame('following',$row()->state);self::assertSame($accepted,$row()->accepted_snapshot);self::assertCount(2,$notices());
        $off=[...$default,'warehouse_ids'=>[]];$preview=$this->postJson($url.'/preview',$off)->assertOk()->json();
        $this->postJson($url,[...$off,'revision'=>$preview['revision'],'token'=>$preview['token'],'confirmed'=>true])->assertOk();self::assertSame('paused',$row()->state);
        $p2=Product::create(['sku'=>'SCOPE-NEW','name'=>'New synthetic product','is_active'=>true]);
        WarehouseInventory::create(['warehouse_id'=>$w->id,'product_id'=>$p2->id,'quantity_on_hand'=>0,'quantity_reserved'=>0,'provider_available_quantity'=>0,'provider_stock_synced_at'=>now()]);
        DB::table('order_items')->insert(['order_id'=>$o,'product_id'=>$p2->id,'product_summary'=>'New fixture','sku'=>$p2->sku,'quantity'=>360,'unit_price'=>1,'line_revenue'=>360]);
        $selected=[...$default,'warehouse_ids'=>[$w->id],'mode'=>'selected','product_ids'=>[$p->id]];
        $preview=$this->postJson($url.'/preview',$selected)->assertOk()->json();
        $this->postJson($url,[...$selected,'revision'=>$preview['revision'],'token'=>$preview['token'],'confirmed'=>true])->assertOk();
        self::assertSame('following',$row()->state);
        self::assertFalse(DB::table('inventory_restock_gap_cases')->where('product_id',$p2->id)->exists());
        $preview=$this->postJson($url.'/preview',$default)->assertOk()->json();
        $this->postJson($url,[...$default,'revision'=>$preview['revision'],'token'=>$preview['token'],'confirmed'=>true])->assertOk();
        self::assertSame('needs_action',DB::table('inventory_restock_gap_cases')->where('product_id',$p2->id)->where('warehouse_id',$w->id)->value('state'));
        self::assertSame(60,(int)$stock->fresh()->quantity_on_hand);self::assertSame(0,(int)$stock->fresh()->quantity_reserved);
    }

    public function test_multi_sku_cannot_restock_or_monitor_and_previous_case_is_paused(): void
    {
        config(['restock_gap.enabled'=>true,'inventory_sku_gate.enabled'=>false]);
        $u=$this->employee(true);$u->roles()->first()->permissions()->attach(Permission::firstOrCreate(['key'=>'inventory.warehouses.manage'],['label'=>'manage']));$u->unsetRelation('roles');
        $w=Warehouse::where('code','US-LA')->firstOrFail();$w->update(['is_active'=>true]);
        $p=Product::create(['sku'=>'SINGLE-1','name'=>'Fixture','is_active'=>true]);
        $b=Product::create(['sku'=>'SINGLE-1 & SINGLE-2','name'=>'Bundle','is_active'=>true]);
        foreach([$p,$b] as $product){WarehouseInventory::create(['warehouse_id'=>$w->id,'product_id'=>$product->id,'quantity_on_hand'=>0,'provider_available_quantity'=>0,'provider_stock_synced_at'=>now(),'expected_restock_qty'=>20]);}
        $o=DB::table('orders')->insertGetId(['internal_order_number'=>'MULTI-DEMAND-1','source_type'=>'woocommerce','order_kind'=>'customer','order_date'=>now()->toDateString(),'order_status'=>'shipped']);
        foreach([$p,$b] as $product)DB::table('order_items')->insert(['order_id'=>$o,'product_id'=>$product->id,'product_summary'=>'Fixture','sku'=>$product->sku,'quantity'=>360,'unit_price'=>1,'line_revenue'=>360]);
        DB::table('shipments')->insert(['order_id'=>$o,'warehouse_id'=>$w->id,'shipment_status'=>'shipped','carrier'=>'TEST','tracking_number'=>'MULTI-DEMAND-1','shipped_at'=>now()]);
        $projection=app(\App\Modules\Inventory\Application\WarehouseRestockProjection::class);$rows=collect($projection->forWarehouse($w)['rows'])->keyBy('product_id');self::assertGreaterThan(0,$rows[$p->id]['final_restock_qty']);self::assertSame(0,$rows[$b->id]['final_restock_qty']);self::assertSame(0,$rows[$b->id]['formula_restock_qty']);self::assertSame(20,$rows[$b->id]['manual_restock_qty']);
        $cases=app(RestockGapCases::class);$cases->refresh($w);$q=fn()=>DB::table('inventory_restock_gap_cases')->where('warehouse_id',$w->id)->where('product_id',$p->id)->first();self::assertSame('needs_action',$q()->state);$this->assertDatabaseMissing('inventory_restock_gap_cases',['product_id'=>$b->id]);
        $old=$q();$p->update(['sku'=>'SINGLE-1&SINGLE-3']);$cases->refresh($w);self::assertSame('paused',$q()->state);self::assertSame('multi_sku_excluded',$q()->reason);self::assertSame($old->current_snapshot,$q()->current_snapshot);
        $this->actingAs($u)->get('/inventory/restock-gaps/settings')->assertOk()->assertInertia(fn($page)=>$page->where('products',fn($items)=>collect($items)->whereIn('id',[$p->id,$b->id])->every(fn($r)=>!$r['eligible']&&$r['multi_sku'])));
        $scope=['warehouse_ids'=>null,'mode'=>'selected','product_ids'=>[$p->id,$b->id],'exceptions'=>[]];$preview=$this->postJson('/inventory/restock-gaps/settings/preview',$scope)->assertOk()->assertJsonPath('resume',0)->json();$this->postJson('/inventory/restock-gaps/settings',[...$scope,'revision'=>$preview['revision'],'token'=>$preview['token'],'confirmed'=>true])->assertOk()->assertJsonPath('scope.product_ids',[]);self::assertSame('paused',$q()->state);
    }

    public function test_product_inventory_alerts_view_reuses_protected_workbench(): void
    {
        $reader=$this->employee(false);
        config(['restock_gap.enabled'=>false]);
        $this->actingAs($reader)->get('/inventory/products?view=alerts')->assertNotFound();
        $this->get('/inventory/products?view=product')->assertOk()->assertInertia(fn($page)=>$page->where('restockGapEnabled',false));
        config(['restock_gap.enabled'=>true]);
        $this->get('/inventory/products?view=product')->assertOk()->assertInertia(fn($page)=>$page->where('restockGapEnabled',true)->where('restockGap',null));
        $this->get('/inventory/products?view=alerts&state=following&q=fixture&per_page=50')->assertOk()->assertInertia(fn($page)=>$page->component('Inventory/Products')->where('inventoryView','alerts')->where('restockGap.filters.state','following')->where('restockGap.filters.q','fixture')->where('restockGap.filters.per_page',50)->where('restockGap.canOperate',false)->where('restockGap.canConfigure',false)->where('canViewLogistics',false)->has('restockGap.page')->has('matrixRows',0));
        $this->get('/inventory/products?view=alerts&state=bad')->assertRedirect();
        $this->get('/inventory/restock-gaps?state=following')->assertOk()->assertInertia(fn($page)=>$page->component('Inventory/RestockGaps')->where('filters.state','following'));
        $this->get('/inventory/restock-gaps/settings')->assertForbidden();
        $this->get('/inventory/products?view=logistics')->assertForbidden();
    }

}

