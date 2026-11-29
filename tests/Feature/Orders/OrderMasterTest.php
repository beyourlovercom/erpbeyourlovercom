<?php

namespace Tests\Feature\Orders;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Products\Infrastructure\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class OrderMasterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_master_exception_view_and_recovery_share_current_operational_state(): void
    {
        $actor = $this->userWith(['orders.view', 'orders.edit', 'logistics.view', 'logistics.operate']);
        $order = $this->makeOrder($actor, 'exception');
        $order->forceFill(['workflow_status' => 'exception'])->save();
        $this->actingAs($actor)->get('/orders?view=exception')->assertOk()
            ->assertInertia(fn ($page) => $page->where('counts.exception', 1)->where('orders.data.0.id', $order->id)->where('canResolveException', true));
        $this->postJson('/logistics/orders/'.$order->id.'/resolve-workbench-exception', ['expected_workflow_revision' => (int) $order->workflow_revision])->assertOk();
        $this->get('/orders?view=exception')->assertOk()->assertInertia(fn ($page) => $page->where('counts.exception', 0)->where('orders.total', 0));
    }

    public function test_master_includes_all_kinds_direct_and_inherited_archives_and_admin_trash(): void
    {
        $admin = $this->userWith(['orders.view', 'system.permissions.manage']);
        $normal = $this->makeOrder($admin, 'normal');
        $kol = $this->makeOrder($admin, 'kol', 'kol_fulfillment');
        $archived = $this->makeOrder($admin, 'archived');
        $archived->forceFill(['erp_order_id' => '007-1110-c42262', 'operational_archived_at' => now()])->save();
        $child = $this->makeOrder($admin, 'derived', 'fulfillment_derived');
        $child->forceFill(['fulfillment_parent_id' => $archived->id])->save();
        $trash = $this->makeOrder($admin, 'trashed');
        $trash->delete();

        $this->actingAs($admin)->get('/orders')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Orders/Master')
                ->where('counts.all', 5)->where('counts.operational', 2)
                ->where('counts.normal', 2)->where('counts.trash', 1)
                ->where('canSeeTrash', true)->has('orders.data', 5));
        $this->actingAs($admin)->get('/orders?view=operational')->assertOk()
            ->assertInertia(fn ($page) => $page->where('orders.total', 2));
        $this->actingAs($admin)->get('/orders?view=trash')->assertOk()
            ->assertInertia(fn ($page) => $page->where('orders.total', 1)
                ->where('orders.data.0.id', $trash->id)->where('orders.data.0.detail_url', '/orders/trash'));
        $this->actingAs($admin)->get('/orders?search=007-1110-c42262')->assertOk()
            ->assertInertia(fn ($page) => $page->where('orders.total', 1)
                ->where('orders.data.0.id', $archived->id));
        $this->actingAs($admin)->get('/orders?kind=kol_fulfillment')->assertOk()
            ->assertInertia(fn ($page) => $page->where('orders.total', 1)->where('orders.data.0.id', $kol->id));
        $this->assertDatabaseHas('orders', ['id' => $normal->id, 'deleted_at' => null]);
    }

    public function test_employee_does_not_discover_trash_and_kol_specialist_cannot_discover_others_orders(): void
    {
        $admin = $this->userWith(['orders.view', 'system.permissions.manage']);
        $employee = $this->userWith(['orders.view']);
        $specialist = $this->userWith(['orders.view', 'kol.view']);
        $normal = $this->makeOrder($admin, 'customer');
        $hiddenTrash = $this->makeOrder($admin, 'deleted');
        $hiddenTrash->delete();
        $otherKol = $this->makeOrder($admin, 'other-kol', 'kol_fulfillment');
        $ownedKol = $this->makeOrder($specialist, 'owned-kol', 'kol_fulfillment');

        $this->actingAs($employee)->get('/orders')->assertOk()
            ->assertInertia(fn ($page) => $page->where('counts.all', 3)
                ->where('counts.trash', 0)->where('canSeeTrash', false));
        $this->actingAs($employee)->get('/orders?view=trash')->assertOk()
            ->assertInertia(fn ($page) => $page->where('orders.total', 0));
        $this->actingAs($specialist)->get('/orders')->assertOk()
            ->assertInertia(fn ($page) => $page->where('orders.total', 1)
                ->where('orders.data.0.id', $ownedKol->id));
        $this->actingAs($specialist)->get('/orders?search='.$otherKol->erp_order_id)->assertOk()
            ->assertInertia(fn ($page) => $page->where('orders.total', 0));
        $this->actingAs($specialist)->get('/orders?search='.$normal->erp_order_id)->assertOk()
            ->assertInertia(fn ($page) => $page->where('orders.total', 0));
    }

    public function test_master_derived_kol_rows_follow_root_authority_for_list_counts_and_registry(): void
    {
        config(['order_field_registry.pilot' => true]);
        $specialist = $this->userWith(['orders.view', 'kol.view']);
        $other = $this->userWith(['orders.view', 'kol.view']);
        $manager = $this->userWith(['orders.view', 'kol.view', 'kol.views.manage']);
        $ownRoot = $this->makeOrder($specialist, 'scope-own-root', 'kol_fulfillment');
        $otherRoot = $this->makeOrder($other, 'scope-other-root', 'kol_fulfillment');
        $customer = $this->makeOrder($specialist, 'scope-customer');
        $ownChild = $this->makeOrder($other, 'scope-own-child', 'fulfillment_derived');
        $ownChild->forceFill(['fulfillment_parent_id'=>$ownRoot->id])->save();
        $otherChild = $this->makeOrder($specialist, 'scope-other-child', 'fulfillment_derived');
        $otherChild->forceFill(['fulfillment_parent_id'=>$otherRoot->id])->save();
        $customerChild = $this->makeOrder($specialist, 'scope-customer-child', 'fulfillment_derived');
        $customerChild->forceFill(['fulfillment_parent_id'=>$customer->id])->save();
        $this->actingAs($specialist)->get('/orders?order_fields=of__orders__id')->assertOk()
            ->assertInertia(fn ($page) => $page->where('counts.all',2)->where('orders.total',2)
                ->where('orderFields.values.'. $ownChild->id.'.of__orders__id',$ownChild->id)
                ->missing('orderFields.values.'.$otherChild->id)->missing('orderFields.values.'.$customerChild->id));
        $this->get('/orders?search=dbid:'.$otherChild->id)->assertOk()->assertInertia(fn ($page)=>$page->where('orders.total',0));
        $this->get('/orders?search=dbid:'.$ownChild->id)->assertOk()->assertInertia(fn ($page)=>$page->where('orders.total',1));
        $this->get('/orders/'.$otherChild->id)->assertForbidden();
        $this->get('/orders/'.$ownChild->id)->assertRedirect('/kol/orders/'.$ownChild->id);
        $this->actingAs($manager)->get('/orders')->assertOk()->assertInertia(fn ($page)=>$page->where('orders.total',4));
    }

    public function test_order_field_registry_workflow_matches_canonical_list_projection_for_parent_child_and_archived(): void
    {
        config(['order_field_registry.pilot'=>true]);
        $actor=$this->userWith(['orders.view','system.permissions.manage']);
        $root=$this->makeOrder($actor,'workflow-root');
        $root->forceFill(['workflow_status'=>'missing_info'])->save();
        $child=$this->makeOrder($actor,'workflow-child','fulfillment_derived');
        $child->forceFill(['fulfillment_parent_id'=>$root->id,'fulfillment_role'=>'original','workflow_status'=>null])->save();
        $archivedRoot=$this->makeOrder($actor,'workflow-archived-root');
        $archivedRoot->forceFill(['operational_archived_at'=>now()])->save();
        $archivedChild=$this->makeOrder($actor,'workflow-archived-child','fulfillment_derived');
        $archivedChild->forceFill(['fulfillment_parent_id'=>$archivedRoot->id,'fulfillment_role'=>'original'])->save();
        $fields=['code','sequence','zh','en','color','source'];
        $ids=array_map(fn($field)=>'of__derived__workflow_'.$field,$fields);
        $response=$this->actingAs($actor)->get('/orders?order_fields='.implode(',',$ids))->assertOk();
        $response->assertInertia(fn($page)=>$page->where('orders.total',4)->has('orderFields.selected',6));
        $page=$response->viewData('page')['props'];
        foreach($page['orders']['data'] as $row) {
            foreach($fields as $field) {
                $this->assertSame($row['workflow_status_projection'][$field],$page['orderFields']['values'][$row['id']]['of__derived__workflow_'.$field]);
            }
        }
        $this->assertSame('archived',$page['orderFields']['values'][$archivedChild->id]['of__derived__workflow_code']);
        $this->assertSame('missing_info',$page['orderFields']['values'][$child->id]['of__derived__workflow_code']);
    }

    public function test_master_server_search_reaches_older_pages_and_validates_all_filters(): void
    {
        $reader = $this->userWith(['orders.view']);
        $target = $this->makeOrder($reader, 'target');
        $target->forceFill(['external_order_number' => '42262-TL278A-Green'])->save();
        for ($index = 0; $index < 55; $index++) {
            $this->makeOrder($reader, 'newer-'.$index);
        }

        $this->actingAs($reader)->get('/orders')->assertOk()
            ->assertInertia(fn ($page) => $page->where('orders.total', 56)->has('orders.data', 50));
        $this->actingAs($reader)->get('/orders?search=42262-TL278A-Green')->assertOk()
            ->assertInertia(fn ($page) => $page->where('orders.total', 1)
                ->where('orders.data.0.id', $target->id));
        $this->actingAs($reader)->get('/orders?grid_external_number=TL278A')->assertOk()
            ->assertInertia(fn ($page) => $page->where('orders.total', 1));
        $this->actingAs($reader)->getJson('/orders?sort=orders.id')->assertUnprocessable();
        $this->actingAs($reader)->getJson('/orders?per_page=1000')->assertUnprocessable();
    }

    public function test_master_registry_query_columns_are_global_and_fail_closed(): void
    {
        config(['order_field_registry.pilot'=>true]);
        $reader=$this->userWith(['orders.view']);
        $target=$this->makeOrder($reader,'registry-first');
        $target->forceFill(['currency'=>'EUR','internal_order_number'=>'AAA-REGISTRY-ONLY'])->save();
        for($i=0;$i<55;$i++) $this->makeOrder($reader,'registry-other-'.$i);
        $this->actingAs($reader)->get('/orders?per_page=20&sort=of__orders__internal_order_number&direction=asc')->assertOk()
            ->assertInertia(fn ($page)=>$page->where('orders.total',56)->where('orders.data.0.id',$target->id)->has('registryQueryColumns',22));
        $this->get('/orders?grid_of__orders__currency=EUR&per_page=20')->assertOk()
            ->assertInertia(fn ($page)=>$page->where('orders.total',1)->where('counts.all',1)->where('orders.data.0.id',$target->id)->where('filters.grid_of__orders__currency','EUR'));
        $this->getJson('/orders?sort=of__products__name')->assertUnprocessable();
        $this->getJson('/orders?grid_of__products__name=private')->assertUnprocessable();
        config(['order_field_registry.pilot'=>false]);
        $this->getJson('/orders?grid_of__orders__currency=EUR')->assertUnprocessable();
        $this->getJson('/orders?sort=of__orders__currency')->assertUnprocessable();
    }

    public function test_master_registry_relation_queries_keep_row_scope_and_finance_permissions(): void
    {
        config(['order_field_registry.pilot'=>true]);
        $reader=$this->userWith(['orders.view']);
        $finance=$this->userWith(['orders.view','analysis.view']);
        $target=$this->makeOrder($reader,'relation-older');
        $target->address()->create(['recipient_name'=>'Synthetic','country'=>'US','city'=>'AAA-CITY']);
        $target->shipment()->create(['shipment_status'=>'pending','carrier'=>'USPS','tracking_number'=>'TARGET-TRACK']);
        $target->financials()->create(['currency'=>'USD','payment_method'=>'test-pay','reconciliation_status'=>'unreconciled']);
        $derived=$this->makeOrder($reader,'relation-derived','fulfillment_derived');
        $derived->forceFill(['fulfillment_parent_id'=>$target->id])->save();
        $derived->financials()->create(['currency'=>'USD','payment_method'=>'test-pay']);
        for($i=0;$i<51;$i++){
            $o=$this->makeOrder($reader,'relation-other-'.$i);
            $o->address()->create(['recipient_name'=>'Other','country'=>'DE','city'=>'ZZZ-CITY']);
        }
        $this->actingAs($reader)->get('/orders?per_page=20&grid_of__order_addresses__city=AAA-CITY')->assertOk()
            ->assertInertia(fn($page)=>$page->where('orders.total',1)->where('orders.data.0.id',$target->id)->where('counts.all',1));
        $this->get('/orders?sort=of__order_addresses__city&direction=desc&per_page=20')->assertOk()
            ->assertInertia(fn($page)=>$page->where('orders.total',53)->where('orders.data.0.id',$o->id));
        $this->get('/orders?grid_of__shipments__tracking_number=TARGET-TRACK')->assertOk()
            ->assertInertia(fn($page)=>$page->where('orders.total',1)->where('orders.data.0.id',$target->id));
        $target->address()->update(['city'=>'literal%_!city']);
        $o->address()->update(['city'=>'literalXX!city']);
        $this->get('/orders?'.http_build_query(['grid_of__order_addresses__city'=>'%_!']))->assertOk()
            ->assertInertia(fn($page)=>$page->where('orders.total',1)->where('orders.data.0.id',$target->id));
        $this->getJson('/orders?grid_of__order_financials__payment_method=test-pay')->assertUnprocessable();
        $this->getJson('/orders?sort=of__order_financials__payment_method')->assertUnprocessable();
        $this->actingAs($finance)->get('/orders?grid_of__order_financials__payment_method=test-pay')->assertOk()
            ->assertInertia(fn($page)=>$page->where('orders.total',1)->where('orders.data.0.id',$target->id)->has('registryQueryColumns',25));
    }

    public function test_master_projects_optional_full_material_name_by_order_sku(): void
    {
        $viewer = $this->userWith(['orders.view']);
        $order = $this->makeOrder($viewer, 'material-name');
        Product::create([
            'source_type' => 'manual', 'product_type' => 'simple',
            'sku' => 'BV339A', 'name' => 'Massager',
            'material_full_name' => 'BV339A胸部按摩仪成品紫色含润滑油版',
        ]);
        $order->items()->create([
            'sku' => 'BV339A', 'product_summary' => 'Massager',
            'quantity' => 1, 'unit_price' => '1.00', 'line_revenue' => '1.00',
        ]);
        $this->actingAs($viewer)->get('/orders?search=BV339A')->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('orders.total', 1)
                ->where('orders.data.0.skus', 'BV339A')
                ->where('orders.data.0.sku_display', 'BV339A胸部按摩仪成品紫色含润滑油版')
                ->where('orders.data.0.material_full_name',
                    'BV339A：BV339A胸部按摩仪成品紫色含润滑油版'));
    }

    public function test_old_master_url_redirects_and_preserves_filter_query(): void
    {
        $user = $this->userWith(['orders.view']);
        $this->actingAs($user)->get('/orders/master?search=EXAMPLE&view=normal')
            ->assertRedirect('/orders?search=EXAMPLE&view=normal');
    }

    public function test_import_entry_respects_existing_order_creation_permissions(): void
    {
        $viewer = $this->userWith(['orders.view']);
        $this->actingAs($viewer)->get('/orders')->assertOk()->assertInertia(
            fn ($page) => $page->where('canImportOmsOrders', false)->where('canConfirmOmsOrders', false)
        );
        $creator = $this->userWith(['orders.view', 'orders.create']);
        $this->actingAs($creator)->get('/orders')->assertOk()->assertInertia(
            fn ($page) => $page->where('canImportOmsOrders', true)->where('canConfirmOmsOrders', true)
        );
    }

    public function test_order_field_registry_projects_only_selected_authorized_fields_for_current_rows(): void
    {
        config()->set('order_field_registry.pilot', true);
        $viewer = $this->userWith(['orders.view']);
        $finance = $this->userWith(['orders.view','analysis.view']);
        $order = $this->makeOrder($viewer,'registry-test');
        $order->address()->create(['recipient_name'=>'Synthetic Recipient','phone'=>'010-123456','country'=>'US','city'=>'Test City','postal_code'=>'00000']);
        $one = $order->items()->create(['sku'=>'A','product_summary'=>'A','quantity'=>1,'unit_price'=>'2.00','line_revenue'=>'2.00']);
        $two = $order->items()->create(['sku'=>'B','product_summary'=>'B','quantity'=>3,'unit_price'=>'4.00','line_revenue'=>'12.00']);
        $order->financials()->create(['currency'=>'USD','amount_paid'=>'14.00']);
        $other = $this->makeOrder($viewer,'registry-other');
        $fields = 'of__order_addresses__phone,of__order_items__quantity,of__order_financials__amount_paid,of__users__password';
        $this->actingAs($viewer)->get('/orders?search='.$order->erp_order_id.'&order_fields='.$fields)->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('orders.total',1)
                ->where('orderFields.catalog',fn ($catalog)=>collect($catalog)->pluck('id')->contains('of__order_addresses__phone')
                    && !collect($catalog)->pluck('id')->contains('of__order_financials__amount_paid'))
                ->where('orderFields.selected',['of__order_addresses__phone','of__order_items__quantity'])
                ->where('orderFields.values.'.$order->id.'.of__order_addresses__phone','010-123456')
                ->where('orderFields.values.'.$order->id.'.of__order_items__quantity',[['record_id'=>$one->id,'value'=>1],['record_id'=>$two->id,'value'=>3]])
                ->missing('orderFields.values.'.$order->id.'.of__order_financials__amount_paid')
                ->missing('orderFields.values.'.$order->id.'.of__order_addresses__city')
                ->missing('orderFields.values.'.$order->id.'.of__users__password')
                ->missing('orderFields.values.'.$other->id));
        $this->actingAs($finance)->get('/orders?search='.$order->erp_order_id.'&order_fields=of__order_financials__amount_paid')->assertOk()
            ->assertInertia(fn ($page) => $page->where('orderFields.values.'.$order->id.'.of__order_financials__amount_paid','14.00'));
        $this->actingAs($viewer)->get('/orders?search='.$order->erp_order_id.'&order_fields=')->assertOk()
            ->assertInertia(fn ($page) => $page->where('orderFields.selected',[])->where('orderFields.values',[]));
        config()->set('order_field_registry.pilot', false);
        $this->get('/orders?order_fields=of__order_addresses__phone')->assertOk()
            ->assertInertia(fn ($page) => $page->where('orderFields',null));
    }

    public function test_order_field_registry_uses_account_preferences_and_preserves_kol_scope(): void
    {
        config()->set('order_field_registry.pilot', true);
        $actor = $this->userWith(['orders.view','kol.view']);
        $other = $this->userWith(['orders.view','kol.view']);
        $owned = $this->makeOrder($actor,'registry-owned','kol_fulfillment');
        $hidden = $this->makeOrder($other,'registry-hidden','kol_fulfillment');
        $owned->forceFill(['order_note'=>'Owned note'])->save();
        $hidden->forceFill(['order_note'=>'Hidden note'])->save();
        \App\Modules\Shell\Infrastructure\Models\UserUiPreference::create([
            'user_id'=>$actor->id,'namespace'=>'grid.orders.master.v1',
            'value'=>['columns'=>[['colId'=>'of__orders__order_note','hide'=>false]]],
        ]);
        $this->actingAs($actor)->get('/orders')->assertOk()->assertInertia(fn ($page) => $page
            ->where('orderFields.selected',['of__orders__order_note'])
            ->where('orderFields.values.'.$owned->id.'.of__orders__order_note','Owned note')
            ->missing('orderFields.values.'.$hidden->id));
        $this->actingAs($other)->get('/orders')->assertOk()->assertInertia(fn ($page) => $page
            ->where('orderFields.selected',[])->where('orderFields.values',[]));
    }

    public function test_order_field_registry_customer_and_tracking_and_trash_keep_row_scope(): void
    {
        config()->set('order_field_registry.pilot',true);
        $actor=$this->userWith(['orders.view','logistics.view','customers.view','system.permissions.manage']);
        $order=$this->makeOrder($actor,'registry-transit');
        $order->forceFill(['order_note'=>'Transit note','order_status'=>'shipped'])->save();
        $order->shipment()->create(['shipment_status'=>'shipped','tracking_number'=>'REGISTRY-TRACK','shipped_at'=>now()]);
        $trash=$this->makeOrder($actor,'registry-trash');
        $trash->forceFill(['order_note'=>'Trash note'])->save();
        $trash->delete();
        $this->actingAs($actor)->get('/customers/orders?search='.$order->erp_order_id.'&order_fields=of__orders__order_note')->assertOk()
            ->assertInertia(fn ($page)=>$page->where('orderFields.values.'.$order->id.'.of__orders__order_note','Transit note')->missing('orderFields.values.'.$trash->id));
        $this->get('/logistics/in-transit?global_grid=1&order_fields=of__orders__order_note')->assertOk()
            ->assertInertia(fn ($page)=>$page->where('orderFields.values.'.$order->id.'.of__orders__order_note','Transit note')->missing('orderFields.values.'.$trash->id));
        $this->get('/orders/trash?order_fields=of__orders__order_note')->assertOk()
            ->assertInertia(fn ($page)=>$page->where('orderFields.values.'.$trash->id.'.of__orders__order_note','Trash note')->missing('orderFields.values.'.$order->id));
    }

    public function test_order_field_registry_business_date_keeps_root_source_and_null_semantics(): void
    {
        config(['order_field_registry.pilot'=>true]);
        $actor=$this->userWith(['orders.view']);
        $root=$this->makeOrder($actor,'date-root');
        $child=$this->makeOrder($actor,'date-child','fulfillment_derived');
        $child->forceFill(['fulfillment_parent_id'=>$root->id,'order_date'=>'2026-11-28'])->save();
        $kol=$this->makeOrder($actor,'date-kol','kol_fulfillment');
        $request=\Illuminate\Http\Request::create('/orders','GET',['order_fields'=>'of__derived__domestic_business_date,of__derived__domestic_business_date_source']);
        $request->setUserResolver(fn()=>$actor);
        $registry=app(\App\Modules\Orders\Application\OrderFieldRegistry::class);
        $rows=$registry->forPage($request,collect([$root,$child,$kol]),'grid.orders.master.v1')['values'];
        $this->assertNull($rows[$root->id]['of__derived__domestic_business_date']);
        $this->assertSame('11-16',$rows[$child->id]['of__derived__domestic_business_date']);
        $this->assertSame('母订单日期',$rows[$child->id]['of__derived__domestic_business_date_source']);
        $this->assertSame('11-16',$rows[$kol->id]['of__derived__domestic_business_date']);
        $this->assertSame('网红订单日期',$rows[$kol->id]['of__derived__domestic_business_date_source']);
    }

    public function test_order_field_registry_customer_group_and_kol_collaboration_exact_scope(): void
    {
        config(['order_field_registry.pilot'=>true]);
        $actor=$this->userWith(['orders.view','system.permissions.manage','customers.view']);
        $reader=$this->userWith(['orders.view','kol.view']);
        $customer=$this->makeOrder($actor,'group-scope');
        $kolOrder=$this->makeOrder($actor,'collaboration-scope','kol_fulfillment');
        $other=$this->makeOrder($actor,'other-collaboration','kol_fulfillment');
        $db=\Illuminate\Support\Facades\DB::class;
        $customerId=$db::table('customers')->insertGetId(['name'=>'Group customer','source_type'=>'manual']);
        $group=$db::table('customer_groups')->insertGetId(['name'=>'Exact group','description'=>'Group description']);
        $otherGroup=$db::table('customer_groups')->insertGetId(['name'=>'Other group']);
        $membership=$db::table('customer_group_memberships')->insertGetId(['customer_id'=>$customerId,'customer_group_id'=>$group,'added_by'=>$actor->id]);
        $customer->forceFill(['customer_id'=>$customerId])->save();
        $kol=$db::table('kols')->insertGetId(['display_name'=>'Exact KOL','status'=>'active','relationship_stage'=>'prospect']);
        $otherKol=$db::table('kols')->insertGetId(['display_name'=>'Other KOL','status'=>'active','relationship_stage'=>'prospect']);
        $kolOrder->forceFill(['kol_id'=>$kol])->save();
        $other->forceFill(['kol_id'=>$otherKol])->save();
        $c=$db::table('kol_collaborations')->insertGetId(['kol_id'=>$kol,'order_id'=>$kolOrder->id,'status'=>'draft']);
        $otherC=$db::table('kol_collaborations')->insertGetId(['kol_id'=>$otherKol,'order_id'=>$other->id,'status'=>'draft']);
        $db::table('kol_collaboration_products')->insert(['collaboration_id'=>$c,'sku_snapshot'=>'EXACT-SKU','quantity'=>2]);
        $db::table('kol_collaboration_products')->insert(['collaboration_id'=>$otherC,'sku_snapshot'=>'OTHER-SKU','quantity'=>99]);
        $db::table('kol_collaboration_approval_decisions')->insert(['collaboration_id'=>$c,'outcome'=>'approved','source'=>'manual','agreement_amount'=>0,'currency'=>'USD','decided_at'=>now()]);
        $registry=app(\App\Modules\Orders\Application\OrderFieldRegistry::class);
        $fields=['of__customer_groups__name','of__customer_group_memberships__customer_group_id','of__kols__display_name','of__kol_collaboration_products__sku_snapshot','of__kol_collaboration_approval_decisions__agreement_amount'];
        $request=\Illuminate\Http\Request::create('/orders','GET',['order_fields'=>implode(',',$fields)]);
        $request->setUserResolver(fn()=>$actor);
        $rows=$registry->forPage($request,collect([$customer,$kolOrder]),'grid.orders.master.v1')['values'];
        $this->assertSame([['record_id'=>$group,'value'=>'Exact group']],$rows[$customer->id]['of__customer_groups__name']);
        $this->assertSame([['record_id'=>$membership,'value'=>$group]],$rows[$customer->id]['of__customer_group_memberships__customer_group_id']);
        $this->assertSame('Exact KOL',$rows[$kolOrder->id]['of__kols__display_name']);
        $this->assertSame(['EXACT-SKU'],array_column($rows[$kolOrder->id]['of__kol_collaboration_products__sku_snapshot'],'value'));
        $this->assertEquals([0],array_column($rows[$kolOrder->id]['of__kol_collaboration_approval_decisions__agreement_amount'],'value'));
        $this->assertArrayNotHasKey($other->id,$rows);
        $request->setUserResolver(fn()=>$reader);
        $denied=$registry->forPage($request,collect([$customer,$kolOrder]),'grid.orders.master.v1');
        $this->assertSame([],$denied['selected']);
        foreach($fields as $field) $this->assertNotContains($field,array_column($denied['catalog'],'id'));
        $this->assertNotContains('of__kols__payout_account',array_column($denied['catalog'],'id'));
    }

    public function test_order_field_registry_related_product_evidence_uses_exact_fk_and_cost_authority(): void
    {
        config(['order_field_registry.pilot'=>true]);
        $actor=$this->userWith(['orders.view','products.view','products.operate','analysis.view']);
        $reader=$this->userWith(['orders.view','products.view','analysis.view']);
        $order=$this->makeOrder($actor,'related-product-evidence');
        $p=Product::create(['source_type'=>'manual','product_type'=>'simple','sku'=>'R53-W7H','name'=>'Synthetic']);
        $other=Product::create(['source_type'=>'manual','product_type'=>'simple','sku'=>'R53-W7H-OTHER','name'=>'Other']);
        $order->items()->create(['product_id'=>$p->id,'sku'=>$p->sku,'product_summary'=>'Synthetic','quantity'=>1,'unit_price'=>1,'line_revenue'=>1]);
        $db=\Illuminate\Support\Facades\DB::class;
        $candidateData=['suggested_weight_kg'=>0.5,'algorithm_version'=>'test','workflow_status'=>'adopted','confidence_status'=>'high_confidence','raw_sample_count'=>2,'eligible_sample_count'=>1,'gross_outlier_count'=>1,'policy_json'=>'{}'];
        $candidate=$db::table('product_shipping_weight_standard_candidates')->insertGetId([...$candidateData,'product_id'=>$p->id,'fingerprint'=>str_repeat('a',64)]);
        $db::table('product_shipping_weight_standard_candidates')->insert([...$candidateData,'product_id'=>$other->id,'fingerprint'=>str_repeat('b',64)]);
        $ev=$db::table('product_weight_evidences')->insertGetId(['product_id'=>$p->id,'weight_kind'=>'shipping_reference_weight','observed_weight_kg'=>0.5,'source_type'=>'manual_measurement']);
        $wrong=$db::table('product_weight_evidences')->insertGetId(['product_id'=>$other->id,'weight_kind'=>'shipping_reference_weight','observed_weight_kg'=>5,'source_type'=>'manual_measurement']);
        $db::table('product_shipping_weight_standard_candidate_evidences')->insert([['candidate_id'=>$candidate,'product_weight_evidence_id'=>$ev,'is_eligible'=>true,'is_gross_outlier'=>false,'deviation_ratio'=>0],['candidate_id'=>$candidate,'product_weight_evidence_id'=>$wrong,'is_eligible'=>false,'is_gross_outlier'=>true,'deviation_ratio'=>10]]);
        $costData=['source_key'=>'synthetic','source_reference'=>'synthetic-reference','currency'=>'CNY','provenance'=>'confirmed_manual','source_type'=>'inventory_cost_book','effective_from'=>'2026-11-01','status'=>'confirmed'];
        $db::table('product_cost_sources')->insert([...$costData,'product_id'=>$p->id,'unit_cost'=>0,'source_fingerprint'=>str_repeat('c',64)]);
        $db::table('product_cost_sources')->insert([...$costData,'product_id'=>$other->id,'unit_cost'=>99,'source_fingerprint'=>str_repeat('d',64)]);
        $db::table('product_sku_reconciliations')->insert(['raw_sku'=>'EXACT-SKU','match_key'=>'exact-sku','status'=>'resolved','resolved_product_id'=>$p->id,'occurrence_count'=>3]);
        $db::table('product_sku_reconciliations')->insert(['raw_sku'=>'OTHER-SKU','match_key'=>'other-sku','status'=>'resolved','resolved_product_id'=>$other->id,'occurrence_count'=>99]);
        $fields=['of__product_shipping_weight_standard_candidates__suggested_weight_kg','of__product_shipping_weight_standard_candidate_evidences__product_weight_evidence_id','of__product_cost_sources__unit_cost','of__product_sku_reconciliations__raw_sku'];
        $request=\Illuminate\Http\Request::create('/orders','GET',['order_fields'=>implode(',',$fields)]);
        $request->setUserResolver(fn()=>$actor);
        $registry=app(\App\Modules\Orders\Application\OrderFieldRegistry::class);
        $row=$registry->forPage($request,collect([$order]),'grid.orders.master.v1')['values'][$order->id];
        $this->assertEquals([0.5],array_column($row[$fields[0]],'value'));
        $this->assertSame([['record_id'=>$candidate.':'.$ev,'value'=>$ev]],$row[$fields[1]]);
        $this->assertEquals([0],array_column($row[$fields[2]],'value'));
        $this->assertSame(['EXACT-SKU'],array_column($row[$fields[3]],'value'));
        $request->setUserResolver(fn()=>$reader);
        $denied=$registry->forPage($request,collect([$order]),'grid.orders.master.v1');
        $this->assertSame([$fields[3]],$denied['selected']);
        foreach(array_slice($fields,0,3) as $id) $this->assertNotContains($id,array_column($denied['catalog'],'id'));
        $this->assertNotContains('of__product_shipping_weight_standard_candidates__fingerprint',array_column($denied['catalog'],'id'));
    }

    public function test_registry_factory_parameter_exact_lineage_and_operator_scope(): void
    {
        config(['order_field_registry.pilot'=>true]);
        $actor=$this->userWith(['orders.view','products.view','products.operate']);
        $reader=$this->userWith(['orders.view','products.view','products.parameters.submit']);
        $order=$this->makeOrder($actor,'factory-parameter-scope');
        $p=Product::create(['source_type'=>'manual','product_type'=>'simple','sku'=>'R53-W7I','name'=>'Synthetic']);
        $other=Product::create(['source_type'=>'manual','product_type'=>'simple','sku'=>'R53-W7I-OTHER','name'=>'Other']);
        $order->items()->create(['product_id'=>$p->id,'sku'=>$p->sku,'product_summary'=>'Synthetic','quantity'=>1,'unit_price'=>1,'line_revenue'=>1]);
        $db=\Illuminate\Support\Facades\DB::class;
        $task=$db::table('product_parameter_tasks')->insertGetId(['product_id'=>$p->id,'assigned_user_id'=>$reader->id,'required_fields'=>'["net_weight_kg","not_allowed"]','enabled'=>true]);
        $wrongTask=$db::table('product_parameter_tasks')->insertGetId(['product_id'=>$other->id]);
        $submission=$db::table('product_parameter_submissions')->insertGetId(['product_id'=>$p->id,'task_id'=>$task,'created_by'=>$reader->id,'status'=>'approved','measurements'=>'{"net_weight_kg":0.75,"not_allowed":"secret"}','accessories'=>'[{"name":"Cable","quantity":2,"unit":"pcs"}]']);
        $wrong=$db::table('product_parameter_submissions')->insertGetId(['product_id'=>$p->id,'task_id'=>$wrongTask,'created_by'=>$reader->id,'status'=>'approved','measurements'=>'{"net_weight_kg":999}']);
        $standalone=$db::table('product_parameter_submissions')->insertGetId(['product_id'=>$p->id,'task_id'=>null,'created_by'=>$actor->id,'status'=>'approved','measurements'=>'{"net_weight_kg":1.25}','accessories'=>'[{"name":"Standalone cable","quantity":1,"unit":"pcs"}]']);
        $db::table('product_parameter_accessories')->insert(['product_id'=>$p->id,'approved_submission_id'=>$standalone,'name'=>'Standalone cable','quantity'=>1,'unit'=>'pcs']);
        $db::table('product_parameter_media')->insert(['submission_id'=>$standalone,'disk'=>'local','path'=>'private/standalone.png','original_name'=>'standalone.png','mime_type'=>'image/png','size_bytes'=>12]);

        $db::table('product_parameter_accessories')->insert(['product_id'=>$p->id,'approved_submission_id'=>$submission,'name'=>'Cable','quantity'=>2,'unit'=>'pcs']);
        $db::table('product_parameter_accessories')->insert(['product_id'=>$p->id,'approved_submission_id'=>$wrong,'name'=>'WRONG','quantity'=>99,'unit'=>'pcs']);
        $db::table('product_parameter_media')->insert(['submission_id'=>$submission,'disk'=>'local','path'=>'private/fixture.png','original_name'=>'fixture.png','mime_type'=>'image/png','size_bytes'=>123]);
        $fields=['of__structured__product_parameter_tasks_required_fields','of__structured__product_parameter_submissions_measurements_net_weight_kg','of__structured__product_parameter_submissions_accessories_name','of__product_parameter_accessories__name','of__product_parameter_media__original_name'];
        $request=\Illuminate\Http\Request::create('/orders','GET',['order_fields'=>implode(',',$fields)]);
        $request->setUserResolver(fn()=>$actor);
        $registry=app(\App\Modules\Orders\Application\OrderFieldRegistry::class);
        $projection=$registry->forPage($request,collect([$order]),'grid.orders.master.v1');
        $row=$projection['values'][$order->id];
        $this->assertSame(['net_weight_kg'],array_column($row[$fields[0]],'value'));
        $this->assertEquals([0.75,1.25],array_column($row[$fields[1]],'value'));
        $this->assertSame(['Cable','Standalone cable'],array_column($row[$fields[2]],'value'));
        $this->assertSame(['Standalone cable','Cable'],array_column($row[$fields[3]],'value'));
        $this->assertSame(['standalone.png','fixture.png'],array_column($row[$fields[4]],'value'));
        $this->assertStringNotContainsString('private/fixture.png',json_encode($projection));
        $this->assertStringNotContainsString('not_allowed',json_encode($projection));
        $request->setUserResolver(fn()=>$reader);
        $denied=$registry->forPage($request,collect([$order]),'grid.orders.master.v1');
        $this->assertSame([],$denied['selected']);
        foreach($fields as $id)$this->assertNotContains($id,array_column($denied['catalog'],'id'));
        $operateOnly=$this->userWith(['orders.view','products.operate']);
        $request->setUserResolver(fn()=>$operateOnly);
        $this->assertSame([],$registry->forPage($request,collect([$order]),'grid.orders.master.v1')['selected']);

    }

    public function test_registry_product_snapshot_and_media_follow_configured_connection_and_role(): void
    {
        config(['order_field_registry.pilot'=>true,'services.woocommerce.connection_key'=>'synthetic-local']);
        $actor=$this->userWith(['orders.view','products.view']);
        $reader=$this->userWith(['orders.view']);
        $order=$this->makeOrder($actor,'provider-snapshot-scope');
        $p=Product::create(['source_type'=>'manual','product_type'=>'simple','sku'=>'R53-W7J','name'=>'Synthetic']);
        $other=Product::create(['source_type'=>'manual','product_type'=>'simple','sku'=>'R53-W7J-OTHER','name'=>'Other']);
        $order->items()->create(['product_id'=>$p->id,'sku'=>$p->sku,'product_summary'=>'Synthetic','quantity'=>1,'unit_price'=>1,'line_revenue'=>1]);
        $db=\Illuminate\Support\Facades\DB::class;
        $db::table('product_provider_snapshots')->insert([
            ['product_id'=>$p->id,'provider'=>'woocommerce','connection_key'=>'synthetic-local','remote_product_id'=>'100','provider_sku'=>'EXACT','category_names'=>'["Exact category"]','payload_hash'=>str_repeat('a',64)],
            ['product_id'=>$p->id,'provider'=>'woocommerce','connection_key'=>'other-connection','remote_product_id'=>'100','provider_sku'=>'WRONG-CONNECTION','category_names'=>'["Wrong"]','payload_hash'=>str_repeat('b',64)],
            ['product_id'=>$other->id,'provider'=>'woocommerce','connection_key'=>'synthetic-local','remote_product_id'=>'101','provider_sku'=>'WRONG-PRODUCT','category_names'=>'["Wrong"]','payload_hash'=>str_repeat('c',64)],
        ]);
        $media=['provider_media_key'=>'m1','source_url'=>'https://example.invalid/private','storage_path'=>'private/fixture.png','mime_type'=>'image/png','size_bytes'=>50,'sha256'=>str_repeat('d',64)];
        $db::table('product_media')->insert([
            [...$media,'product_id'=>$p->id,'provider'=>'woocommerce','connection_key'=>'synthetic-local','alt_text'=>'Exact image'],
            [...$media,'product_id'=>$p->id,'provider'=>'erp_manual','connection_key'=>'local','alt_text'=>'Local image'],
            [...$media,'product_id'=>$p->id,'provider'=>'woocommerce','connection_key'=>'other-connection','alt_text'=>'Wrong connection'],
            [...$media,'product_id'=>$other->id,'provider'=>'woocommerce','connection_key'=>'synthetic-local','alt_text'=>'Wrong product'],
        ]);
        $fields=['of__product_provider_snapshots__provider_sku','of__structured__product_provider_snapshots_category_names','of__product_media__alt_text'];
        $request=\Illuminate\Http\Request::create('/orders','GET',['order_fields'=>implode(',',$fields)]);
        $request->setUserResolver(fn()=>$actor);
        $registry=app(\App\Modules\Orders\Application\OrderFieldRegistry::class);
        $projection=$registry->forPage($request,collect([$order]),'grid.orders.master.v1');
        $row=$projection['values'][$order->id];
        $this->assertSame(['EXACT'],array_column($row[$fields[0]],'value'));
        $this->assertSame(['Exact category'],array_column($row[$fields[1]],'value'));
        $this->assertSame(['Exact image','Local image'],array_column($row[$fields[2]],'value'));
        $this->assertNotContains('of__product_media__storage_path',array_column($projection['catalog'],'id'));
        $this->assertNotContains('of__product_provider_snapshots__payload_hash',array_column($projection['catalog'],'id'));
        $request->setUserResolver(fn()=>$reader);
        $this->assertSame([],$registry->forPage($request,collect([$order]),'grid.orders.master.v1')['selected']);
    }

    public function test_order_field_registry_full_catalog_compact_selection_and_scoped_evidence(): void
    {
        config()->set('order_field_registry.pilot', true);
        $actor=$this->userWith(['orders.view','analysis.view','system.permissions.manage','logistics.view','inventory.view','products.view','procurement.view','sync.view','customers.view','products.operate']);
        $order=$this->makeOrder($actor,'registry-expanded');
        $other=$this->makeOrder($actor,'registry-other-evidence');
        $product=Product::create(['source_type'=>'manual','product_type'=>'simple','sku'=>'R53-W4','name'=>'Synthetic product','material_full_name'=>'R53-W4 库存名','weight_kg'=>'0.25']);
        $item=$order->items()->create(['product_id'=>$product->id,'sku'=>'R53-W4','product_summary'=>'Original snapshot','quantity'=>2,'unit_price'=>'2.00','line_revenue'=>'4.00']);
        $unrelatedProduct=Product::create(['source_type'=>'manual','product_type'=>'simple','sku'=>'R53-UNRELATED','name'=>'OTHER-PRODUCT']);
        $other->items()->create(['product_id'=>$unrelatedProduct->id,'sku'=>'R53-UNRELATED','product_summary'=>'Other product snapshot','quantity'=>1,'unit_price'=>1,'line_revenue'=>1]);
        $db=\Illuminate\Support\Facades\DB::class;
        $db::table('product_material_versions')->insert(['product_id'=>$product->id,'material_code'=>'R53-MATERIAL','code_key'=>'R53-MATERIAL','material_name'=>'Synthetic material']);
        $product->forceFill(['selected_material_code_key'=>'R53-MATERIAL'])->save();
        $warehouse=\App\Modules\Inventory\Infrastructure\Models\Warehouse::query()->firstOrFail();
        $db::table('product_warehouse_skus')->insert(['product_id'=>$product->id,'warehouse_id'=>$warehouse->id,'sku'=>'R53-WH-SKU']);
        $db::table('product_sku_aliases')->insert(['product_id'=>$product->id,'alias_sku'=>'R53-ALIAS','match_key'=>'R53-ALIAS']);
        $db::table('product_weight_evidences')->insert(['product_id'=>$product->id,'weight_kind'=>'product_weight','observed_weight_kg'=>0.25,'source_type'=>'manual']);
        $db::table('product_external_references')->insert(['product_id'=>$product->id,'provider'=>'woocommerce','connection_key'=>'synthetic','reference'=>'R53-EXT','reference_type'=>'product']);

        $db::table('product_material_versions')->insert(['product_id'=>$unrelatedProduct->id,'material_code'=>'OTHER-MATERIAL','code_key'=>'OTHER-MATERIAL','material_name'=>'OTHER-MATERIAL']);
        $customer=$db::table('customers')->insertGetId(['name'=>'Synthetic customer master','email'=>'synthetic-customer@example.test','source_type'=>'manual']);
        $otherCustomer=$db::table('customers')->insertGetId(['name'=>'OTHER-CUSTOMER','email'=>'other-customer@example.test','source_type'=>'manual']);
        $order->update(['customer_id'=>$customer]);
        $other->update(['customer_id'=>$otherCustomer]);
        $db::table('customer_addresses')->insert(['customer_id'=>$customer,'address_type'=>'shipping','name'=>'Synthetic current customer address','country_code'=>'US']);
        $db::table('customer_addresses')->insert(['customer_id'=>$otherCustomer,'address_type'=>'shipping','name'=>'OTHER-CUSTOMER-ADDRESS','country_code'=>'US']);
        $order->noteEntries()->create(['author_user_id'=>$actor->id,'author_name'=>'Synthetic Operator','body'=>'Note A']);
        $order->noteEntries()->create(['author_user_id'=>$actor->id,'author_name'=>'Synthetic Operator','body'=>'Note B']);
        $order->costEntries()->create(['cost_type'=>'product','amount'=>'2.00','currency'=>'USD','status'=>'confirmed']);
        $order->shipment()->create(['shipment_status'=>'pending','carrier'=>'USPS','tracking_number'=>'SYNTHETIC-TRACK']);
        $other->shipment()->create(['shipment_status'=>'pending']);
        $db=\Illuminate\Support\Facades\DB::class;
        $readback=$db::table('shipout_oms_readbacks')->insertGetId(['order_id'=>$order->id,'provider_order_id'=>'SYNTHETIC-OMS-1','provider_status'=>3,'state'=>'confirmed','checked_at'=>now(),'created_at'=>now()]);
        $db::table('shipout_oms_readbacks')->insert(['order_id'=>$other->id,'provider_order_id'=>'OTHER-ORDER','provider_status'=>3,'state'=>'confirmed','checked_at'=>now(),'created_at'=>now()]);
        $order->fulfillmentAllocation()->create([
            'status'=>'draft','decision_source'=>'manual','plan_snapshot'=>['plan_key'=>'synthetic-plan','segments'=>[
                ['source_code'=>'FACTORY','items'=>[['order_item_id'=>$item->id,'sku'=>'R53-W4','quantity'=>2]]],
                ['source_code'=>'US-NY','items'=>[['order_item_id'=>$item->id,'sku'=>'R53-W4','quantity'=>1]]],
            ],'cost'=>['amount'=>0,'currency'=>'USD'],'raw_token'=>'DO-NOT-PROJECT'],
            'manual_assignments'=>[['order_item_id'=>$item->id,'carrier'=>'USPS'],['order_item_id'=>$item->id,'carrier'=>null]],
        ]);
        $audit=$db::table('audit_records')->insertGetId(['actor_id'=>$actor->id,'action'=>'order.test.synthetic','entity_type'=>Order::class,'entity_id'=>(string)$order->id,'source'=>'human','created_at'=>now()]);
        $db::table('audit_records')->insert(['actor_id'=>$actor->id,'action'=>'product.test.synthetic','entity_type'=>'product','entity_id'=>(string)$order->id,'source'=>'human','created_at'=>now()]);
        $import=$db::table('logistics_historical_import_batches')->insertGetId(['original_filename'=>'synthetic.xlsx','source_checksum'=>str_repeat('a',64),'status'=>'committed']);
        $batch=$db::table('logistics_historical_order_materialization_batches')->insertGetId(['historical_import_batch_id'=>$import,'source_checksum'=>str_repeat('a',64),'status'=>'applied']);
        $kol=$db::table('kols')->insertGetId(['display_name'=>'Synthetic history KOL','status'=>'active','relationship_stage'=>'prospect']);
        foreach ([$order,$other] as $index=>$target) {
            $line=$index+10;
            $source=$db::table('logistics_historical_import_rows')->insertGetId(['batch_id'=>$import,'source_row_number'=>$line,'source_order_no'=>'SYNTHETIC-HIST-'.$line,'kol_id'=>$kol,'source_tracking_raw'=>'HIST-'.$line,'normalized_tracking_candidate'=>'HIST-'.$line,'classification'=>'ready','classification_reason'=>'fixture','evidence_hash'=>hash('sha256','source'.$line)]);
            $ev=$db::table('logistics_historical_evidences')->insertGetId(['batch_id'=>$import,'historical_row_id'=>$source,'source_row_number'=>$line,'kol_id'=>$kol,'source_checksum'=>str_repeat('a',64),'normalized_tracking_candidate'=>'HIST-'.$line,'evidence_hash'=>hash('sha256','evidence'.$line),'evidence_snapshot'=>json_encode(['source_order_no'=>'SYNTHETIC-HIST-'.$line,'source_tracking_raw'=>'HIST-'.$line,'raw_secret'=>'PRIVATE-TEST-ONLY'])]);
            $db::table('logistics_historical_order_materialization_rows')->insert(['materialization_batch_id'=>$batch,'historical_evidence_id'=>$ev,'source_row_number'=>$line,'source_order_no'=>'SYNTHETIC-HIST-'.$line,'decision'=>'applied','decision_reason'=>'fixture','materialization_manifest'=>json_encode(['order_date'=>'2026-01-01','items'=>[['sku'=>'HIST-'.$line,'quantity'=>0],['sku'=>'SECOND-'.$line,'quantity'=>null]],'secret'=>'PRIVATE-TEST-ONLY']),'order_id'=>$target->id]);
        }
        $db::table('shipment_carrier_billing')->insert(['shipment_id'=>$order->shipment->id,'raw_evidence'=>json_encode(['import_batch_id'=>10,'provider'=>'synthetic','source_row_numbers'=>[2,3],'charge_descriptions'=>['shipping','fuel'],'delivery_evidence'=>['tag'=>'Delivered','normalized_delivery_status'=>'delivered','checkpoint'=>['secret'=>'PRIVATE-TEST-ONLY']],'secret'=>'PRIVATE-TEST-ONLY'])]);
        $db::table('shipment_carrier_billing')->insert(['shipment_id'=>$other->shipment->id,'raw_evidence'=>json_encode(['provider'=>'OTHER-BILL'])]);
        $db::table('shipment_overseas_handling_billing')->insert(['shipment_id'=>$order->shipment->id,'actual_cost'=>0,'currency'=>'USD','data_source'=>'synthetic','raw_evidence'=>json_encode(['warehouse_bill_batch_id'=>20,'warehouse_bill_row_ids'=>[10,11],'category'=>'parcel_outbound'])]);
        $db::table('sync_outbox')->insert(['idempotency_key'=>'fixture-tracking','operation'=>'woocommerce.tracking_outbound','aggregate_type'=>'shipment','aggregate_id'=>(string)$order->shipment->id,'payload'=>json_encode(['provider_order_id'=>42,'line_items'=>[['id'=>11,'quantity'=>2],['id'=>12,'quantity'=>1]],'secret'=>'PRIVATE-TEST-ONLY'])]);
        $db::table('sync_outbox')->insert(['idempotency_key'=>'fixture-other-tracking','operation'=>'woocommerce.tracking_outbound','aggregate_type'=>'shipment','aggregate_id'=>(string)$other->shipment->id,'payload'=>json_encode(['provider_order_id'=>43,'tracking_number'=>'OTHER-TRACK'])]);
        $db::table('sync_outbox')->insert(['idempotency_key'=>'fixture-unknown-operation','operation'=>'unknown.operation','aggregate_type'=>'order','aggregate_id'=>(string)$order->id,'payload'=>json_encode(['provider_order_id'=>'UNREVIEWED-PAYLOAD'])]);
        $syncRun=$db::table('sync_runs')->insertGetId(['run_type'=>'fixture','status'=>'completed','context'=>json_encode(['secret'=>'PRIVATE-TEST-ONLY'])]);
        $otherRun=$db::table('sync_runs')->insertGetId(['run_type'=>'OTHER-RUN']);
        $db::table('sync_run_items')->insert([
            ['sync_run_id'=>$syncRun,'sequence'=>1,'operation'=>'fixture','order_id'=>$order->id,'shipment_id'=>$order->shipment->id],
            ['sync_run_id'=>$syncRun,'sequence'=>2,'operation'=>'fixture','order_id'=>$order->id,'shipment_id'=>null],
            ['sync_run_id'=>$otherRun,'sequence'=>1,'operation'=>'fixture','order_id'=>$order->id,'shipment_id'=>$other->shipment->id],
        ]);
        $carrierBatch=$db::table('carrier_billing_import_batches')->insertGetId(['provider'=>'SYNTHETIC-BATCH','original_filename'=>'fixture.xlsx','source_checksum'=>str_repeat('b',64),'parser_version'=>'v1','plan_checksum'=>str_repeat('c',64)]);
        $db::table('carrier_billing_import_rows')->insert(['batch_id'=>$carrierBatch,'source_row_number'=>1,'shipment_id'=>$order->shipment->id,'decision'=>'ready','row_hash'=>str_repeat('d',64),'raw_data'=>'{}','normalized_data'=>'{}']);
        $mpBatch='00000000-0000-4000-8000-000000000001';
        $db::table('shipout_production_batches')->insert(['id'=>$mpBatch,'operator_user_id'=>$actor->id,'status'=>'completed','dry_run'=>true,'total'=>1]);
        $db::table('shipout_production_batch_items')->insert(['batch_id'=>$mpBatch,'order_id'=>$order->id,'order_no'=>'SYNTHETIC','status'=>'completed']);
        $warehouse=\App\Modules\Inventory\Infrastructure\Models\Warehouse::query()->firstOrFail();
        $storageBatch=$db::table('warehouse_storage_cost_import_batches')->insertGetId(['provider'=>'fixture','warehouse_id'=>$warehouse->id,'billing_period_start'=>'2026-01-01','billing_period_end'=>'2026-01-31','original_filename'=>'fixture.xlsx','source_checksum'=>str_repeat('a',64),'parser_version'=>'v1','plan_checksum'=>str_repeat('b',64),'storage_pool_amount'=>0,'currency'=>'USD','allocation_rate_per_unit'=>0,'total_rows'=>1,'ready_count'=>1,'excluded_count'=>0,'review_count'=>0,'total_outbound_units'=>1,'ready_customer_units'=>1,'excluded_units'=>0,'review_units'=>0]);
        $db::table('warehouse_storage_cost_import_rows')->insert(['batch_id'=>$storageBatch,'source_row_number'=>1,'order_id'=>$order->id,'shipment_id'=>$order->shipment->id,'outbound_units'=>1,'decision'=>'ready','row_hash'=>str_repeat('c',64),'raw_data'=>'{}','normalized_data'=>'{}']);
        foreach (['de','ny'] as $index=>$region) {
            $dispatchId='00000000-0000-4000-8000-00000000000'.($index+2);
            $db::table('xlwms_'.$region.'_dispatch_batches')->insert(['id'=>$dispatchId,'operator_user_id'=>$actor->id,'status'=>'queued','dry_run'=>false,'total'=>1]);
            $db::table('xlwms_'.$region.'_dispatch_batch_items')->insert(['batch_id'=>$dispatchId,'order_id'=>$order->id,'order_no'=>'SYNTHETIC','status'=>'queued','payload_hash'=>str_repeat('a',64)]);
        }
        $caId='00000000-0000-4000-8000-000000000004';
        $db::table('wlwy_ca_batches')->insert(['id'=>$caId,'operator_user_id'=>$actor->id,'status'=>'queued','dry_run'=>false]);
        $db::table('wlwy_ca_batch_items')->insert(['batch_id'=>$caId,'order_id'=>$order->id,'shipment_id'=>$order->shipment->id,'order_no'=>'SYNTHETIC','reference'=>'SYNTHETIC','payload_hash'=>str_repeat('a',64),'status'=>'queued','dry_run'=>false]);
        $caOther='00000000-0000-4000-8000-000000000005';
        $db::table('wlwy_ca_batches')->insert(['id'=>$caOther,'operator_user_id'=>$actor->id,'status'=>'OTHER-CA','dry_run'=>false]);
        $db::table('wlwy_ca_batch_items')->insert(['batch_id'=>$caOther,'order_id'=>$order->id,'shipment_id'=>$other->shipment->id,'order_no'=>'SYNTHETIC','reference'=>'OTHER','payload_hash'=>str_repeat('a',64),'status'=>'queued','dry_run'=>false]);
        $attempt=$order->shipmentAttempts()->create(['shipment_id'=>$order->shipment->id,'attempt_number'=>1,'shipment_status'=>'shipped','tracking_number'=>'HIST-ATTEMPT','snapshotted_at'=>now(),'evidence_snapshot'=>['packaging'=>[['packaged_weight_kg'=>'0.25'],['packaged_weight_kg'=>null]],'billing'=>['actual_cost'=>'3.50','raw_evidence'=>['secret'=>'PRIVATE-TEST-ONLY']]]]);
        $measurement=$db::table('packaging_measurement_records')->insertGetId(['product_id'=>$product->id,'created_by'=>$actor->id,'status'=>'approved','packaged_weight_kg'=>0.25]);
        $profile=$db::table('product_packaging_profiles')->insertGetId(['product_id'=>$product->id,'current_measurement_record_id'=>$measurement,'units_per_carton'=>12]);
        $db::table('packaging_measurement_media')->insert(['record_id'=>$measurement,'kind'=>'weight','path'=>'PRIVATE-TEST-ONLY','mime_type'=>'image/png','size_bytes'=>42]);
        $db::table('product_packaging_profile_media')->insert(['product_packaging_profile_id'=>$profile,'kind'=>'weight','path'=>'PRIVATE-TEST-ONLY','mime_type'=>'image/png','size_bytes'=>43]);
        $db::table('shipment_item_packaging_snapshots')->insert(['shipment_id'=>$order->shipment->id,'order_item_id'=>$item->id,'product_id'=>$product->id,'product_packaging_profile_id'=>$profile,'packaging_measurement_record_id'=>$measurement,'packaging_length_cm'=>1,'packaging_width_cm'=>2,'packaging_height_cm'=>3,'packaged_weight_kg'=>0.25,'captured_at'=>now()]);
        $otherMeasurement=$db::table('packaging_measurement_records')->insertGetId(['product_id'=>$product->id,'created_by'=>$actor->id,'status'=>'draft','packaged_weight_kg'=>999]);
        $service=$db::table('logistics_carrier_services')->first();
        if ($service) $order->shipment()->update(['carrier_service_id'=>$service->id]);
        foreach ([[$order->shipment->id,'R53-EVENT'],[$other->shipment->id,'OTHER-EVENT']] as $index=>[$shipmentId,$event]) {
            $reship=$db::table('xlwms_reshipments')->insertGetId(['original_order_id'=>$order->id,'original_shipment_id'=>$shipmentId,'warehouse_id'=>$warehouse->id,'request_id'=>'r53-fixture-'.$index,'third_order_no'=>'R53-RES-'. $index,'status'=>'queued','reason'=>'fixture','memo'=>'fixture','payload_fingerprint'=>str_repeat('a',64),'sku_quantity_snapshot'=>'[]','requested_by'=>$actor->id]);
            $db::table('xlwms_reshipment_events')->insert(['reshipment_id'=>$reship,'status'=>'queued','event_code'=>$event,'actor_id'=>$actor->id]);
        }
        $mat=$db::table('logistics_historical_order_materialization_rows')->where('order_id',$order->id)->first();
        $otherMat=$db::table('logistics_historical_order_materialization_rows')->where('order_id',$other->id)->first();
        $correction=$db::table('logistics_historical_order_date_correction_batches')->insertGetId(['materialization_batch_id'=>$batch,'source_checksum'=>str_repeat('a',64),'correction_version'=>'fixture','as_of_date'=>'2026-01-01','status'=>'preview']);
        $badCorrection=$db::table('logistics_historical_order_date_correction_batches')->insertGetId(['materialization_batch_id'=>$batch,'source_checksum'=>str_repeat('a',64),'correction_version'=>'wrong-order','as_of_date'=>'2026-01-01','status'=>'preview']);
        foreach ([[$correction,$mat],[$badCorrection,$otherMat]] as [$correctionId,$m]) {
            $db::table('logistics_historical_order_date_correction_rows')->insert(['correction_batch_id'=>$correctionId,'materialization_row_id'=>$m->id,'order_id'=>$order->id,'historical_evidence_id'=>$m->historical_evidence_id,'source_row_number'=>$m->source_row_number,'decision'=>'ready','decision_reason'=>'fixture','current_order_date'=>'2026-01-01','correction_manifest'=>'{}']);
        }
        $projection=$db::table('logistics_historical_shipment_attempt_projection_batches')->insertGetId(['materialization_batch_id'=>$batch,'source_checksum'=>str_repeat('a',64),'status'=>'preview']);
        $db::table('logistics_historical_shipment_attempt_projection_rows')->insert(['projection_batch_id'=>$projection,'materialization_row_id'=>$mat->id,'historical_evidence_id'=>$mat->historical_evidence_id,'source_row_number'=>$mat->source_row_number,'decision'=>'ready','decision_reason'=>'fixture','shipment_attempt_id'=>$attempt->id,'projection_manifest'=>'{}']);
        $rescueBatch=$db::table('logistics_historical_rescue_order_projection_batches')->insertGetId(['historical_import_batch_id'=>$import,'source_checksum'=>str_repeat('a',64),'projection_version'=>'fixture','status'=>'preview']);
        $rescueRow=$db::table('logistics_historical_rescue_order_projection_rows')->insertGetId(['projection_batch_id'=>$rescueBatch,'source_row_number'=>$mat->source_row_number,'decision'=>'ready','decision_reason'=>'fixture','order_id'=>$order->id,'projection_manifest'=>'{}']);
        $rescueAttempt=$db::table('logistics_historical_rescue_attempt_projection_batches')->insertGetId(['rescue_order_projection_batch_id'=>$rescueBatch,'source_checksum'=>str_repeat('a',64),'projection_version'=>'fixture','status'=>'preview']);
        $db::table('logistics_historical_rescue_attempt_projection_rows')->insert(['projection_batch_id'=>$rescueAttempt,'rescue_order_projection_row_id'=>$rescueRow,'historical_evidence_id'=>$mat->historical_evidence_id,'order_id'=>$order->id,'source_row_number'=>$mat->source_row_number,'attempt_number'=>1,'decision'=>'ready','decision_reason'=>'fixture','shipment_attempt_id'=>$attempt->id,'projection_manifest'=>'{}']);
        $registry=app(\App\Modules\Orders\Application\OrderFieldRegistry::class);
        $request=\Illuminate\Http\Request::create('/orders','GET');
        $request->setUserResolver(fn ()=>$actor);
        $meta=$registry->forPage($request,collect([$order]),'grid.orders.master.v1');
        $this->assertCount(1435,$meta['catalog']);
        $ids=array_column($meta['catalog'],'id');
        $this->assertSame(count($ids),count(array_unique($ids)));
        // Actual authenticated preference endpoint + DB round-trip, not only a payload estimate.
        $layout=['version'=>1,'compactColumns'=>array_map(fn ($id)=>[$id,0,180,null],$ids),'pinnedLeft'=>1,'pinnedRight'=>1,'density'=>'compact','pageSize'=>50];
        $this->assertLessThanOrEqual(262144,strlen(json_encode($layout,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)));
        $prefUrl='/ui/preferences/grid.orders.master.v1';
        $this->actingAs($actor)->putJson($prefUrl,['value'=>$layout])->assertOk()->assertJsonPath('value.compactColumns.0.0',$ids[0]);
        $layoutReadback=$this->actingAs($actor)->getJson($prefUrl)->assertOk()->json('value');
        // JSON objects are unordered in MySQL; column tuples and order remain strict.
        $expected=$layout; ksort($expected); ksort($layoutReadback);
        $this->assertSame($expected,$layoutReadback);
        $savedRequest=\Illuminate\Http\Request::create('/orders','GET');
        $savedRequest->setUserResolver(fn ()=>$actor);
        $this->assertCount(1435,$registry->forPage($savedRequest,collect([$order]),'grid.orders.master.v1')['selected']);
        \App\Modules\Shell\Infrastructure\Models\UserUiPreference::where('user_id',$actor->id)->where('namespace','grid.orders.master.v1')->delete();

        $bits=str_repeat('f', (int)ceil(count($ids)/4));
        $compact='b1.'.$meta['catalogRevision'].'.'.$bits;
        // b1 + SHA-256 + dot + one hex character per four fields.
        $this->assertSame(68+(int)ceil(count($ids)/4),strlen($compact));
        $this->assertLessThan(1024,strlen($compact));
        $request=\Illuminate\Http\Request::create('/orders','GET',['order_fields'=>$compact]);
        $request->setUserResolver(fn ()=>$actor);
        $result=$registry->forPage($request,collect([$order]),'grid.orders.master.v1');
        $this->assertCount(1435,$result['selected']);
        $row=$result['values'][$order->id];
        $this->assertCount(1435,$row);
        $this->assertSame([['record_id'=>$item->id,'value'=>'R53-W4 库存名']],$row['of__derived__sku_display']);
        $this->assertSame(['Note A','Note B'],array_column($row['of__order_note_entries__body'],'value'));
        $this->assertSame('Note B',$row['of__derived__latest_order_note']);
        $this->assertSame((int)$order->routing_revision,$row['of__derived__effective_route_revision']);
        $other->forceFill(['order_note'=>'Legacy note fallback'])->save();
        $noteRequest=\Illuminate\Http\Request::create('/orders','GET',['order_fields'=>'of__derived__latest_order_note']);
        $noteRequest->setUserResolver(fn()=>$actor);
        $this->assertSame('Legacy note fallback',$registry->forPage($noteRequest,collect([$other]),'grid.orders.master.v1')['values'][$other->id]['of__derived__latest_order_note']);

        $this->assertSame([['record_id'=>$product->id,'value'=>'R53-W4']],$row['of__products__sku']);
        $this->assertSame(['R53-MATERIAL'],array_column($row['of__product_material_versions__material_code'],'value'));
        $this->assertSame([['record_id'=>$measurement,'value'=>'approved']],$row['of__packaging_measurement_records__status']);
        $this->assertEquals([0.25],array_column($row['of__packaging_measurement_records__packaged_weight_kg'],'value'));
        $this->assertSame([42],array_column($row['of__packaging_measurement_media__size_bytes'],'value'));
        $this->assertSame([12],array_column($row['of__product_packaging_profiles__units_per_carton'],'value'));
        $this->assertSame([43],array_column($row['of__product_packaging_profile_media__size_bytes'],'value'));
        $this->assertSame(['R53-EVENT'],array_column($row['of__xlwms_reshipment_events__event_code'],'value'));
        if ($service) $this->assertSame($service->carrier_id,$row['of__logistics_carriers__id']);

        $this->assertSame(['R53-MATERIAL'],array_column($row['of__products__selected_material_code_key'],'value'));
        $this->assertSame(['R53-WH-SKU'],array_column($row['of__product_warehouse_skus__sku'],'value'));
        $this->assertSame(['R53-ALIAS'],array_column($row['of__product_sku_aliases__alias_sku'],'value'));
        $this->assertEquals([0.25],array_column($row['of__product_weight_evidences__observed_weight_kg'],'value'));
        $this->assertSame(['R53-EXT'],array_column($row['of__product_external_references__reference'],'value'));

        $this->assertSame('Synthetic customer master',$row['of__customers__name']);
        $this->assertSame(['Synthetic current customer address'],array_column($row['of__customer_addresses__name'],'value'));
        $this->assertStringNotContainsString('OTHER-PRODUCT',json_encode($row));
        $this->assertStringNotContainsString('OTHER-MATERIAL',json_encode($row));
        $this->assertStringNotContainsString('OTHER-CUSTOMER',json_encode($row));

        $this->assertSame([['record_id'=>$readback,'value'=>'SYNTHETIC-OMS-1']],$row['of__shipout_oms_readbacks__provider_order_id']);
        $this->assertArrayNotHasKey($other->id,$result['values']);
        $this->assertSame('SYNTHETIC-TRACK',$row['of__shipments__tracking_number']);
        $this->assertSame('synthetic-plan',$row['of__structured__plan_snapshot_plan_key']);
        $this->assertSame(['HIST-10'],array_column($row['of__logistics_historical_import_rows__source_tracking_raw'],'value'));
        $this->assertSame([['record_id'=>$import,'value'=>'committed']],$row['of__logistics_historical_import_batches__status']);
        $this->assertSame([['record_id'=>$batch,'value'=>'applied']],$row['of__logistics_historical_order_materialization_batches__status']);
        $this->assertSame([['record_id'=>$correction,'value'=>'fixture']],$row['of__logistics_historical_order_date_correction_batches__correction_version']);
        $this->assertSame([['record_id'=>$projection,'value'=>'preview']],$row['of__logistics_historical_shipment_attempt_projection_batches__status']);
        $this->assertSame([['record_id'=>$rescueBatch,'value'=>'fixture']],$row['of__logistics_historical_rescue_order_projection_batches__projection_version']);
        $this->assertSame([['record_id'=>$rescueAttempt,'value'=>'fixture']],$row['of__logistics_historical_rescue_attempt_projection_batches__projection_version']);

        $this->assertSame(['HIST-10'],array_column($row['of__logistics_historical_evidences__normalized_tracking_candidate'],'value'));
        $this->assertSame(['SYNTHETIC-HIST-10'],array_column($row['of__structured__logistics_historical_evidences_evidence_snapshot_source_order_no'],'value'));
        $this->assertSame(['0.25',null],array_column($row['of__structured__shipment_attempts_evidence_snapshot_packaging_list_packaged_weight_kg'],'value'));
        $this->assertSame(['3.50'],array_column($row['of__structured__shipment_attempts_evidence_snapshot_billing_actual_cost'],'value'));
        $this->assertSame(['HIST-10','SECOND-10'],array_column($row['of__structured__logistics_historical_order_materialization_rows_materialization_manifest_items_list_sku'],'value'));
        $this->assertSame([0,null],array_column($row['of__structured__logistics_historical_order_materialization_rows_materialization_manifest_items_list_quantity'],'value'));
        $this->assertSame(['synthetic'],array_column($row['of__structured__shipment_carrier_billing_raw_evidence_provider'],'value'));
        $this->assertSame(['Delivered'],array_column($row['of__structured__shipment_carrier_billing_raw_evidence_delivery_evidence_tag'],'value'));
        $this->assertSame([['record_id'=>$syncRun,'value'=>'fixture']],$row['of__sync_runs__run_type']);
        $this->assertSame([['record_id'=>$carrierBatch,'value'=>'SYNTHETIC-BATCH']],$row['of__carrier_billing_import_batches__provider']);
        $this->assertSame([['record_id'=>$mpBatch,'value'=>'completed']],$row['of__shipout_production_batches__status']);
        $this->assertStringNotContainsString('OTHER-RUN',json_encode($row));
        $this->assertSame([['record_id'=>$storageBatch,'value'=>'USD']],$row['of__warehouse_storage_cost_import_batches__currency']);
        $this->assertEquals([0],array_column($row['of__warehouse_storage_cost_import_batches__allocation_rate_per_unit'],'value'));
        $this->assertSame(['queued'],array_column($row['of__xlwms_de_dispatch_batches__status'],'value'));
        $this->assertSame(['queued'],array_column($row['of__xlwms_ny_dispatch_batches__status'],'value'));
        $this->assertSame([['record_id'=>$caId,'value'=>'queued']],$row['of__wlwy_ca_batches__status']);
        $this->assertStringNotContainsString('OTHER-CA',json_encode($row));
        $this->assertArrayNotHasKey('of__sync_runs__context',$row);
        $this->assertArrayNotHasKey('of__carrier_billing_import_batches__source_checksum',$row);


        $this->assertSame([42],array_column($row['of__structured__sync_outbox_payload_provider_order_id'],'value'));
        $this->assertSame([2,1],array_column($row['of__structured__sync_outbox_payload_line_items_list_quantity'],'value'));
        $this->assertStringNotContainsString('OTHER-TRACK',json_encode($row));
        $this->assertStringNotContainsString('UNREVIEWED-PAYLOAD',json_encode($row));
        $this->assertSame([2,3],array_column($row['of__structured__shipment_carrier_billing_raw_evidence_source_row_numbers_list'],'value'));
        $this->assertSame([10,11],array_column($row['of__structured__shipment_overseas_handling_billing_raw_evidence_warehouse_bill_row_ids_list'],'value'));
        $this->assertStringNotContainsString('OTHER-BILL',json_encode($row));
        $this->assertStringNotContainsString('PRIVATE-TEST-ONLY',json_encode($row));

        $summary=app(\App\Modules\Finance\Application\OrderAnalysisService::class)->summary($order);
        $this->assertSame($summary['finance_status'],$row['of__derived__finance_finance_status']);
        $this->assertSame($summary['net_revenue'],$row['of__derived__finance_net_revenue']);
        $this->assertSame([2,1],array_column($row['of__structured__plan_snapshot_segments_list_items_list_quantity'],'value'));
        $this->assertSame(['USPS',null],array_column($row['of__structured__manual_assignments_list_carrier'],'value'));
        $this->assertSame(0,$row['of__structured__plan_snapshot_cost_amount']);
        $this->assertSame([['record_id'=>$audit,'value'=>'order.test.synthetic']],$row['of__audit_records__action']);
        $this->assertStringNotContainsString('DO-NOT-PROJECT',json_encode($row));
        \App\Modules\Shell\Infrastructure\Models\UserUiPreference::create([
            'user_id'=>$actor->id,'namespace'=>'grid.orders.master.v1','value'=>['compactColumns'=>[['of__orders__order_note',0,180,null],['of__orders__order_status',1,180,null]]],
        ]);
        $saved=\Illuminate\Http\Request::create('/orders','GET');
        $saved->setUserResolver(fn ()=>$actor);
        $this->assertSame(['of__orders__order_note'],$registry->forPage($saved,collect([$order]),'grid.orders.master.v1')['selected']);

        $this->assertArrayNotHasKey('of__shipout_dispatch_attempts__payload_hash',$row);
        $this->assertArrayNotHasKey('of__shipment_carrier_billing__raw_evidence',$row);
        $reader=$this->userWith(['orders.view']);
        $request->setUserResolver(fn ()=>$reader);
        $denied=$registry->forPage($request,collect([$order]),'grid.orders.master.v1');
        $this->assertSame([],$denied['selected']);
        $this->assertSame([],$denied['values']);
        $this->assertNotContains('of__order_cost_entries__amount',array_column($denied['catalog'],'id'));
        $this->assertNotContains('of__products__selected_material_code_key',array_column($denied['catalog'],'id'));
        $this->assertNotContains('of__customers__email',array_column($denied['catalog'],'id'));
        $this->assertNotContains('of__customer_addresses__address_line_1',array_column($denied['catalog'],'id'));

        $this->assertNotContains('of__structured__shipment_carrier_billing_raw_evidence_provider',array_column($denied['catalog'],'id'));
        $this->assertNotContains('of__structured__logistics_historical_order_materialization_rows_materialization_manifest_items_list_sku',array_column($denied['catalog'],'id'));
        $this->assertNotContains('of__shipout_oms_readbacks__provider_order_id',array_column($denied['catalog'],'id'));
    }

    public function test_order_field_registry_expanded_native_surfaces_keep_queue_boundaries(): void
    {
        config()->set('order_field_registry.pilot',true);
        $actor=$this->userWith(['orders.view','logistics.view','system.permissions.manage']);
        $archived=$this->makeOrder($actor,'registry-archived');
        $archived->forceFill(['operational_archived_at'=>now(),'order_note'=>'Archive only'])->save();
        $cancelled=$this->makeOrder($actor,'registry-cancelled');
        $cancelled->forceFill(['order_status'=>'cancelled','order_note'=>'Cancelled only'])->save();
        $completed=$this->makeOrder($actor,'registry-completed');
        $completed->forceFill(['order_status'=>'completed','order_note'=>'Completed only'])->save();
        $completed->shipment()->create(['shipment_status'=>'completed','shipped_at'=>now()]);
        $this->actingAs($actor);
        foreach ([
            ['/orders/archive',$archived,'Archive only'],
            ['/logistics/cancelled',$cancelled,'Cancelled only'],
            ['/logistics/completed',$completed,'Completed only'],
        ] as [$path,$expected,$note]) {
            $this->get($path.'?order_fields=of__orders__order_note')->assertOk()
                ->assertInertia(fn ($page)=>$page->where('orderFields.values.'.$expected->id.'.of__orders__order_note',$note)
                    ->where('orderFields.values',fn ($values)=>count($values)===1));
        }
    }

    public function test_order_field_registry_kol_grid_keeps_owner_boundary_and_legacy_fallback(): void
    {
        config()->set('order_field_registry.pilot',true);
        $actor=$this->userWith(['orders.view','kol.view']);
        $other=$this->userWith(['orders.view','kol.view']);
        $owned=$this->makeOrder($actor,'registry-kol','kol_fulfillment');
        $hidden=$this->makeOrder($other,'registry-kol-hidden','kol_fulfillment');
        $owned->forceFill(['order_note'=>'Own KOL note'])->save();
        $hidden->forceFill(['order_note'=>'Other KOL note'])->save();
        $this->actingAs($actor)->get('/kol/orders?order_fields=of__orders__order_note')->assertOk()
            ->assertInertia(fn ($page)=>$page->where('customerGlobalGridEnabled',true)->where('orders.total',1)
                ->where('orderFields.values.'.$owned->id.'.of__orders__order_note','Own KOL note')
                ->missing('orderFields.values.'.$hidden->id));
        $this->get('/kol/orders?legacy_grid=1&order_fields=of__orders__order_note')->assertOk()
            ->assertInertia(fn ($page)=>$page->where('customerGlobalGridEnabled',false)->where('orderFields',null));
        $this->get('/kol/logistics?order_fields=of__order_addresses__recipient_name')->assertOk()
            ->assertInertia(fn ($page)=>$page->where('orderFields.selected',[])->where('orderFields.values',[])
                ->where('orderFields.catalog',fn ($catalog)=>!collect($catalog)->pluck('id')->contains('of__order_addresses__recipient_name')));
    }

    private function userWith(array $keys): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $role = Role::create(['key' => 'master_'.uniqid(), 'label' => 'Master Grid UAT']);
        foreach ($keys as $key) {
            $role->permissions()->attach(Permission::firstOrCreate(['key' => $key], ['label' => $key]));
        }
        $user->roles()->attach($role);

        return $user;
    }

    private function makeOrder(User $owner, string $suffix, string $kind = 'customer'): Order
    {
        return Order::create([
            'internal_order_number' => 'MASTER-'.strtoupper($suffix),
            'erp_order_id' => '007-1116-'.strtoupper($suffix),
            'source_type' => 'manual',
            'order_kind' => $kind,
            'external_order_number' => 'MASTER-'.strtoupper($suffix),
            'order_date' => '2026-11-16',
            'order_status' => 'pending_shipment',
            'currency' => 'USD',
            'owner_id' => $owner->id,
        ]);
    }
}
