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

    public function test_production_registry_requires_explicit_release_flag_and_preserves_field_permissions(): void
    {
        $actor = $this->userWith(['orders.view']);
        $order = $this->makeOrder($actor, 'release-gate');
        $order->address()->create(['recipient_name'=>'Synthetic Release', 'phone'=>'010-123456', 'email'=>'synthetic@example.invalid']);
        $prior = app()->environment();
        try {
            app()->detectEnvironment(fn (): string => 'production');
            config(['order_field_registry.pilot' => true, 'order_field_registry.production_enabled' => false]);
            $this->assertFalse(\App\Modules\Orders\Application\OrderFieldRegistry::enabled());
            $this->actingAs($actor)->get('/orders?order_fields=of__order_addresses__phone')->assertOk()->assertInertia(fn ($page) => $page->where('orderFields', null));
            config(['order_field_registry.production_enabled' => true]);
            $this->assertTrue(\App\Modules\Orders\Application\OrderFieldRegistry::enabled());
            $this->get('/orders?order_fields=of__order_addresses__phone,of__order_addresses__email,of__order_financials__amount_paid')->assertOk()->assertInertia(fn ($page) => $page
                ->has('orderFields.catalog',36)
                ->where('orderFields.selected',['of__order_addresses__phone'])
                ->where('orderFields.values.'.$order->id.'.of__order_addresses__phone','010-123456')
                ->missing('orderFields.values.'.$order->id.'.of__order_addresses__email')
                ->missing('orderFields.values.'.$order->id.'.of__order_financials__amount_paid'));
            $this->assertFalse(\App\Modules\Orders\Application\OrderOmsAvailability::grid($actor));
        } finally {
            app()->detectEnvironment(fn (): string => $prior);
        }
    }

    public function test_customer_detail_reuses_canonical_email_without_extending_other_order_scope(): void
    {
        $viewer = $this->userWith(['orders.view']);
        $linked = \App\Modules\Customers\Infrastructure\Models\Customer::query()->create([
            'name' => 'Synthetic linked customer', 'email' => 'linked@example.invalid', 'source_type' => 'manual',
        ]);
        $order = $this->makeOrder($viewer, 'detail-email');
        $order->update(['customer_id' => $linked->id]);
        $order->address()->create(['recipient_name' => 'Synthetic recipient', 'email' => 'snapshot@example.invalid']);
        $this->actingAs($viewer)->get('/customers/orders/'.$order->id)->assertOk()
            ->assertInertia(fn ($page) => $page->component('Orders/Show')->where('order.customer_email', 'snapshot@example.invalid'));
        $order->address()->update(['email' => null]);
        $this->get('/customers/orders/'.$order->id)->assertOk()
            ->assertInertia(fn ($page) => $page->where('order.customer_email', 'linked@example.invalid'));

        $child = $this->makeOrder($viewer, 'detail-email-child', 'fulfillment_derived');
        $child->update(['fulfillment_parent_id' => $order->id]);
        // A child without its own linked customer/email does not borrow the parent's address.
        $this->get('/customers/orders/'.$child->id)->assertOk()
            ->assertInertia(fn ($page) => $page->where('order.customer_email', null));
        $child->address()->create(['recipient_name' => 'Synthetic child', 'email' => 'child@example.invalid']);
        $this->get('/customers/orders/'.$child->id)->assertOk()
            ->assertInertia(fn ($page) => $page->where('order.customer_email', 'child@example.invalid'));
        $kol = $this->makeOrder($viewer, 'detail-email-kol', 'kol_fulfillment');
        $kol->address()->create(['recipient_name' => 'Synthetic creator', 'email' => 'creator@example.invalid']);
        $this->get('/kol/orders/'.$kol->id)->assertOk()
            ->assertInertia(fn ($page) => $page->where('order.customer_email', null));
        $this->actingAs($this->userWith(['products.view']))->get('/customers/orders/'.$order->id)->assertForbidden();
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
        $this->actingAs($specialist)->get('/orders?order_fields=of__orders__erp_order_id')->assertOk()
            ->assertInertia(fn ($page) => $page->where('counts.all',2)->where('orders.total',2)
                ->where('orderFields.values.'. $ownChild->id.'.of__orders__erp_order_id',$ownChild->erp_order_id)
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
        $fields=['zh'];
        $ids=array_map(fn($field)=>'of__derived__workflow_'.$field,$fields);
        $response=$this->actingAs($actor)->get('/orders?order_fields='.implode(',',$ids))->assertOk();
        $response->assertInertia(fn($page)=>$page->where('orders.total',4)->has('orderFields.selected',1));
        $page=$response->viewData('page')['props'];
        foreach($page['orders']['data'] as $row) {
            foreach($fields as $field) {
                $this->assertSame($row['workflow_status_projection'][$field],$page['orderFields']['values'][$row['id']]['of__derived__workflow_'.$field]);
            }
        }
        $this->assertSame('已归档',$page['orderFields']['values'][$archivedChild->id]['of__derived__workflow_zh']);
        $this->assertSame('信息缺失',$page['orderFields']['values'][$child->id]['of__derived__workflow_zh']);
    }

    public function test_master_twenty_row_query_budget_with_business_fields(): void
    {
        config(['order_field_registry.pilot'=>true,'observability.expose_diagnostics'=>true]);
        $actor=$this->userWith(['orders.view','orders.edit','logistics.view','logistics.operate']);
        for($i=0;$i<20;$i++) $this->makeOrder($actor,'perf-'.$i);
        $response=$this->actingAs($actor)->get('/orders?per_page=20&order_fields=of__derived__workflow_zh,of__orders__order_note')->assertOk();
        $response->assertInertia(fn($page)=>$page->where('orders.total',20)->has('orderFields.selected',2));
        $count=(int)$response->headers->get('X-ERP-Query-Count');
        $this->assertGreaterThan(0,$count);
        $this->assertLessThanOrEqual(100,$count,'Master query budget: '.$count);
        fwrite(STDERR,'MASTER_QUERY_COUNT='.$count.PHP_EOL);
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
        $target->forceFill(['currency'=>'EUR','erp_order_id'=>'000-REGISTRY-ONLY'])->save();
        for($i=0;$i<55;$i++) $this->makeOrder($reader,'registry-other-'.$i);
        $this->actingAs($reader)->get('/orders?per_page=20&sort=of__orders__erp_order_id&direction=asc')->assertOk()
            ->assertInertia(fn ($page)=>$page->where('orders.total',56)->where('orders.data.0.id',$target->id)->has('registryQueryColumns',13));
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
            ->assertInertia(fn($page)=>$page->where('orders.total',1)->where('orders.data.0.id',$target->id)->has('registryQueryColumns',15));
    }

    public function test_carrier_aliases_and_compound_filters_are_global_and_permission_scoped(): void
    {
        config(['order_field_registry.pilot'=>true]);
        $admin = $this->userWith(['orders.view', 'system.permissions.manage']);
        $reader = $this->userWith(['orders.view']);
        $older = $this->makeOrder($admin, 'carrier-older');
        $older->shipment()->create(['shipment_status'=>'pending','carrier'=>'4PX']);
        $legacy = $this->makeOrder($admin, 'carrier-legacy');
        $legacy->shipment()->create(['shipment_status'=>'pending','carrier'=>'速达']);
        $trash = $this->makeOrder($admin, 'carrier-trash');
        $trash->shipment()->create(['shipment_status'=>'pending','carrier'=>'4PX']);
        $trash->delete();
        for ($i=0; $i<23; $i++) {
            $order = $this->makeOrder($admin, 'carrier-usps-'.$i);
            $order->shipment()->create(['shipment_status'=>'pending','carrier'=>'USPS']);
        }
        $key = 'grid_of__shipments__carrier';
        $query = fn ($value, $extra=[]) => '/orders?'.http_build_query([$key=>$value,'per_page'=>20,...$extra]);
        $compound = fn ($op,$a,$b) => '@grid:'.json_encode(['op'=>$op,'terms'=>[$a,$b]]);
        $this->actingAs($reader);
        foreach (['4px','速','Speeda',$compound('or','速','4'),$compound('and','速','4px')] as $value) {
            $this->get($query($value))->assertOk()->assertInertia(fn ($page) => $page->where('orders.total',2)->where('counts.all',2)->where('orders.last_page',1)->has('orders.data',2));
        }
        $this->get($query($compound('or','USPS','4PX')))->assertOk()->assertInertia(fn ($page) => $page->where('orders.total',25)->where('orders.last_page',2)->has('orders.data',20));
        $this->get($query($compound('and','USPS','4PX')))->assertOk()->assertInertia(fn ($page) => $page->where('orders.total',0));
        $this->get($query($compound('or','USPS','4PX'), ['page'=>2]))->assertOk()->assertInertia(fn ($page) => $page->where('orders.total',25)->has('orders.data',5));
        $this->getJson($query('@grid:{"op":"xor","terms":["4PX","USPS"]}'))->assertUnprocessable();
        $this->actingAs($admin)->get($query('速达'))->assertOk()->assertInertia(fn ($page) => $page->where('orders.total',3)->where('counts.trash',1));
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
        Product::create([
            'source_type' => 'manual', 'product_type' => 'simple',
            'sku' => 'COMPACT-SECOND', 'name' => 'Second product',
            'material_full_name' => str_repeat('中', 21),
        ]);
        $order->items()->create([
            'sku' => 'COMPACT-SECOND', 'product_summary' => 'Second product',
            'quantity' => 1, 'unit_price' => '1.00', 'line_revenue' => '1.00',
        ]);
        $this->actingAs($viewer)->get('/orders?search=BV339A')->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('orders.total', 1)
                ->where('orders.data.0.skus', 'BV339A / COMPACT-SECOND')
                ->where('orders.data.0.sku_display', 'BV339A / COMPACT-SECOND')
                ->where('orders.data.0.material_full_name',
                    'BV339A胸部按摩仪成品紫色含润滑油版；'.str_repeat('中', 19).'…'));
    }

    public function test_old_master_url_redirects_and_preserves_filter_query(): void
    {
        $user = $this->userWith(['orders.view']);
        $this->actingAs($user)->get('/orders/master?search=EXAMPLE&view=normal')
            ->assertRedirect('/orders?search=EXAMPLE&view=normal');
    }

    public function test_import_entry_requires_explicit_import_or_full_order_module_grant(): void
    {
        foreach ([['orders.view'], ['orders.view', 'orders.create']] as $keys) {
            $this->actingAs($this->userWith($keys))->get('/orders')->assertOk()->assertInertia(
                fn ($page) => $page->where('canImportOmsOrders', false)->where('canConfirmOmsOrders', false)
            );
            $this->get('/orders/oms/import/template')->assertForbidden();
        }
        foreach ([['orders.view', 'orders.create', 'orders.import'], ['module.orders']] as $keys) {
            $this->actingAs($this->userWith($keys))->get('/orders')->assertOk()->assertInertia(
                fn ($page) => $page->where('canImportOmsOrders', true)->where('canConfirmOmsOrders', true)
            );
            $this->get('/orders/oms/import/template')->assertOk();
        }
    }

    public function test_migrated_operations_role_has_import_entry_without_personal_canary_or_system_admin(): void
    {
        $role = Role::create(['key' => \App\Modules\Identity\Application\RolePreset::Operations->roleKey(), 'label' => '运营']);
        foreach (['orders.view', 'orders.create', 'products.view', 'logistics.view', 'inventory.view', 'marketing.view', 'customers.view'] as $key) {
            $role->permissions()->attach(Permission::firstOrCreate(['key' => $key], ['label' => $key]));
        }
        $user = User::factory()->create(['is_active' => true, 'permission_mode' => 'role']);
        $user->roles()->attach($role);
        (require database_path('migrations/2026_12_01_010000_grant_order_import_permission_to_business_roles.php'))->up();
        (require database_path('migrations/2026_12_01_020000_grant_erp1_business_module_permissions.php'))->up();
        $prior = app()->environment();
        try {
            app()->detectEnvironment(fn (): string => 'production');
            config(['oms_grid.production_enabled' => true, 'oms_grid.production_import_enabled' => true, 'oms_grid.production_user_ids' => '999999999']);
            $this->actingAs($user)->get('/orders')->assertOk()->assertInertia(
                fn ($page) => $page->where('canImportOmsOrders', true)->where('canConfirmOmsOrders', true)->where('canSeeTrash', false)
            );
            $this->get('/orders/oms/import/template')->assertOk();
            $this->get('/settings/roles-permissions')->assertForbidden();
            $this->get('/orders/trash')->assertForbidden();
            foreach (['products.operate','inventory.operate','logistics.operate','marketing.operate','logistics.rates.import'] as $key) {
                $this->assertTrue($user->fresh()->can($key), $key);
            }
            config(['oms_grid.production_import_enabled' => false, 'oms_grid.production_import_preview_enabled' => false]);
            $this->get('/orders')->assertOk()->assertInertia(
                fn ($page) => $page->where('canImportOmsOrders', false)->where('canConfirmOmsOrders', false)
            );
        } finally {
            app()->detectEnvironment(fn (): string => $prior);
        }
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
        $request=\Illuminate\Http\Request::create('/orders','GET',['order_fields'=>'of__derived__domestic_business_date']);
        $request->setUserResolver(fn()=>$actor);
        $registry=app(\App\Modules\Orders\Application\OrderFieldRegistry::class);
        $rows=$registry->forPage($request,collect([$root,$child,$kol]),'grid.orders.master.v1')['values'];
        $this->assertNull($rows[$root->id]['of__derived__domestic_business_date']);
        $this->assertSame('11-16',$rows[$child->id]['of__derived__domestic_business_date']);
        $this->assertSame('11-16',$rows[$kol->id]['of__derived__domestic_business_date']);
    }

    public function test_order_field_registry_full_catalog_compact_selection_and_scoped_evidence(): void
    {
        config()->set('order_field_registry.pilot', true);
        $actor=$this->userWith(['orders.view','analysis.view','system.permissions.manage','logistics.view','inventory.view','products.view','procurement.view','sync.view']);
        $order=$this->makeOrder($actor,'registry-expanded');
        $other=$this->makeOrder($actor,'registry-other-evidence');
        $product=Product::create(['source_type'=>'manual','product_type'=>'simple','sku'=>'R53-W4','name'=>'Synthetic product','material_full_name'=>'R53-W4 库存名','weight_kg'=>'0.25']);
        $item=$order->items()->create(['product_id'=>$product->id,'sku'=>'R53-W4','product_summary'=>'Original snapshot','quantity'=>2,'unit_price'=>'2.00','line_revenue'=>'4.00']);
        $order->noteEntries()->create(['author_user_id'=>$actor->id,'author_name'=>'Synthetic Operator','body'=>'Note A']);
        $order->noteEntries()->create(['author_user_id'=>$actor->id,'author_name'=>'Synthetic Operator','body'=>'Note B']);
        $order->costEntries()->create(['cost_type'=>'product','amount'=>'2.00','currency'=>'USD','status'=>'confirmed']);
        $order->shipment()->create(['shipment_status'=>'pending','carrier'=>'USPS','tracking_number'=>'SYNTHETIC-TRACK']);
        $other->shipment()->create(['shipment_status'=>'pending']);
        $db=\Illuminate\Support\Facades\DB::class;
        $order->fulfillmentAllocation()->create([
            'status'=>'draft','decision_source'=>'manual','plan_snapshot'=>['plan_key'=>'synthetic-plan','segments'=>[
                ['source_code'=>'FACTORY','items'=>[['order_item_id'=>$item->id,'sku'=>'R53-W4','quantity'=>2]]],
                ['source_code'=>'US-NY','items'=>[['order_item_id'=>$item->id,'sku'=>'R53-W4','quantity'=>1]]],
            ],'cost'=>['amount'=>0,'currency'=>'USD'],'raw_token'=>'DO-NOT-PROJECT'],
            'manual_assignments'=>[['order_item_id'=>$item->id,'carrier'=>'USPS'],['order_item_id'=>$item->id,'carrier'=>null]],
        ]);
        $attempt=$order->shipmentAttempts()->create(['shipment_id'=>$order->shipment->id,'attempt_number'=>1,'shipment_status'=>'shipped','tracking_number'=>'HIST-ATTEMPT','snapshotted_at'=>now(),'evidence_snapshot'=>['packaging'=>[['packaged_weight_kg'=>'0.25'],['packaged_weight_kg'=>null]],'billing'=>['actual_cost'=>'3.50','raw_evidence'=>['secret'=>'PRIVATE-TEST-ONLY']]]]);
        $registry=app(\App\Modules\Orders\Application\OrderFieldRegistry::class);
        $request=\Illuminate\Http\Request::create('/orders','GET');
        $request->setUserResolver(fn ()=>$actor);
        $meta=$registry->forPage($request,collect([$order]),'grid.orders.master.v1');
        $this->assertCount(60,$meta['catalog']);
        $ids=array_column($meta['catalog'],'id');
        foreach (['of__product_provider_snapshots__provider_sku','of__product_parameter_submissions__id','of__product_cost_sources__unit_cost','of__customer_groups__name','of__product_media__id','of__audit_records__action','of__sync_outbox__operation','of__shipout_oms_readbacks__provider_order_id','of__oms_order_import_batches__id','of__orders__id','of__orders__workflow_revision','of__derived__workflow_color','of__structured__plan_snapshot_plan_key','of__order_note_entries__body','of__derived__latest_order_note'] as $removed) {
            $this->assertNotContains($removed,$ids);
        }
        $layout=['version'=>1,'compactColumns'=>array_map(fn($id)=>[$id,0,180,null],$ids),'pinnedLeft'=>1,'pinnedRight'=>1,'density'=>'compact','pageSize'=>50];
        $prefUrl='/ui/preferences/grid.orders.master.v1';
        // V2 requires the current account revision even when importing a V1 layout.
        $this->actingAs($actor)->putJson($prefUrl,['value'=>$layout])->assertConflict();
        $revision=$this->actingAs($actor)->getJson($prefUrl)->assertOk()->json('revision');
        $this->putJson($prefUrl,['value'=>$layout,'baseRevision'=>$revision])->assertOk();
        $layoutReadback=$this->actingAs($actor)->getJson($prefUrl)->assertOk()->json('value');
        $expected=$layout;ksort($expected);ksort($layoutReadback);$this->assertSame($expected,$layoutReadback);

        $this->assertSame(count($ids),count(array_unique($ids)));
        $bits=str_repeat('f', (int)ceil(count($ids)/4));
        $compact='b1.'.$meta['catalogRevision'].'.'.$bits;
        $this->assertLessThan(400,strlen($compact));
        $request=\Illuminate\Http\Request::create('/orders','GET',['order_fields'=>$compact]);
        $request->setUserResolver(fn ()=>$actor);
        $result=$registry->forPage($request,collect([$order]),'grid.orders.master.v1');
        $this->assertCount(60,$result['selected']);
        $row=$result['values'][$order->id];
        $this->assertCount(60,$row);
        $this->assertSame([['record_id'=>$item->id,'value'=>'R53-W4']],$row['of__derived__sku_display']);
        $this->assertSame('Note B',$row['of__orders__order_note']);
        $this->assertArrayNotHasKey($other->id,$result['values']);
        $this->assertSame('SYNTHETIC-TRACK',$row['of__shipments__tracking_number']);
        $this->assertStringNotContainsString('PRIVATE-TEST-ONLY',json_encode($row));

        $summary=app(\App\Modules\Finance\Application\OrderAnalysisService::class)->summary($order);
        $this->assertSame($summary['net_revenue'],$row['of__derived__finance_net_revenue']);
        $this->assertStringNotContainsString('DO-NOT-PROJECT',json_encode($row));
        \App\Modules\Shell\Infrastructure\Models\UserUiPreference::updateOrCreate(['user_id'=>$actor->id,'namespace'=>'grid.orders.master.v1'],[
            'user_id'=>$actor->id,'namespace'=>'grid.orders.master.v1','value'=>['compactColumns'=>[['of__orders__order_note',0,180,null],['of__orders__order_status',1,180,null]]],
        ]);
        $saved=\Illuminate\Http\Request::create('/orders','GET');
        $saved->setUserResolver(fn ()=>$actor);
        $this->assertSame(['of__orders__order_note'],$registry->forPage($saved,collect([$order]),'grid.orders.master.v1')['selected']);
        $removedId='of__product_provider_snapshots__provider_sku';
        $stale=\Illuminate\Http\Request::create('/orders','GET',['order_fields'=>$removedId.',of__orders__order_note']);
        $stale->setUserResolver(fn()=>$actor);
        $projection=$registry->forPage($stale,collect([$order]),'grid.orders.master.v1');
        $this->assertSame(['of__orders__order_note'],$projection['selected']);
        $this->assertArrayNotHasKey($removedId,$projection['values'][$order->id]);

        $this->assertArrayNotHasKey('of__shipout_dispatch_attempts__payload_hash',$row);
        $this->assertArrayNotHasKey('of__shipment_carrier_billing__raw_evidence',$row);
        $reader=$this->userWith(['orders.view']);
        $request->setUserResolver(fn ()=>$reader);
        $denied=$registry->forPage($request,collect([$order]),'grid.orders.master.v1');
        $this->assertSame([],$denied['selected']);
        $this->assertSame([],$denied['values']);
        $this->assertNotContains('of__derived__finance_net_revenue',array_column($denied['catalog'],'id'));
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

    public function test_tracking_progress_registry_is_scoped_and_excludes_cost_and_old_tracking(): void
    {
        config(['order_field_registry.pilot'=>true]);
        $actor=$this->userWith(['orders.view']);
        $order=$this->makeOrder($actor,'tracking-v2');
        $shipment=$order->shipment()->create(['shipment_status'=>'shipped','carrier'=>'4PX','tracking_number'=>'TEST00001','shipped_at'=>'2026-12-01 00:00:00']);
        $shipment->billingEvidence()->create(['delivery_status'=>'in_transit','actual_cost'=>'12.3400','raw_evidence'=>['delivery_evidence'=>[
            'source'=>'speeda_hualei_api','tracking_number'=>'TEST00001','tag'=>'OutForDelivery','subtag'=>'OutForDelivery','provider_updated_at'=>'2026-12-10 12:00:00','checkpoint'=>['description'=>'Out for delivery','events'=>[['time'=>'2026-12-10 12:00:00','description'=>'Out for delivery','location'=>'Synthetic hub']]],'private'=>'PRIVATE_ONLY'
        ]]]);
        $registry=app(\App\Modules\Orders\Application\OrderFieldRegistry::class);
        $req=\Illuminate\Http\Request::create('/orders','GET',['order_fields'=>'of__tracking__status,of__tracking__updated_at,of__tracking__description,of__tracking__days,of__shipment_carrier_billing__actual_cost']);
        $req->setUserResolver(fn()=>$actor);
        $row=$registry->forPage($req,collect([$order]),'grid.orders.master.v1')['values'][$order->id];
        $this->assertSame('派送中',$row['of__tracking__status']);
        $this->assertSame('Out for delivery',$row['of__tracking__description']);
        $this->assertSame('2026-12-10 12:00:00',$row['of__tracking__updated_at']);
        $this->assertArrayNotHasKey('of__shipment_carrier_billing__actual_cost',$row);
        $this->assertStringNotContainsString('PRIVATE_ONLY',json_encode($row));
        $shipment->update(['tracking_number'=>'TEST00002']);
        $row=$registry->forPage($req,collect([$order]),'grid.orders.master.v1')['values'][$order->id];
        $this->assertSame('未取得轨迹',$row['of__tracking__status']);
        $this->assertNull($row['of__tracking__description']);
    }

    public function test_tracking_progress_keeps_split_package_and_detail_identity(): void
    {
        config(['order_field_registry.pilot'=>true]);
        $actor=$this->userWith(['orders.view']);
        $root=$this->makeOrder($actor,'tracking-root');
        $a=$this->makeOrder($actor,'tracking-a','fulfillment_derived');
        $b=$this->makeOrder($actor,'tracking-b','fulfillment_derived');
        $a->forceFill(['fulfillment_parent_id'=>$root->id,'fulfillment_suffix'=>'A','fulfillment_role'=>'original'])->save();
        $b->forceFill(['fulfillment_parent_id'=>$root->id,'fulfillment_suffix'=>'B','fulfillment_role'=>'original'])->save();
        $sa=$a->shipment()->create(['shipment_status'=>'shipped','carrier'=>'4PX','tracking_number'=>'SYNTHA001','shipped_at'=>'2026-12-01 00:00:00']);
        $sb=$b->shipment()->create(['shipment_status'=>'shipped','carrier'=>'USPS','tracking_number'=>'SYNTHB001']);
        $sa->billingEvidence()->create(['delivery_status'=>'delivered','raw_evidence'=>['delivery_evidence'=>['source'=>'speeda_hualei_api','tracking_number'=>'SYNTHA001','tag'=>'Delivered','subtag'=>'Delivered','provider_updated_at'=>'2026-12-10 12:00:00','checkpoint'=>['description'=>'Delivered','events'=>[['time'=>'2026-12-10 12:00:00','description'=>'Delivered','location'=>'Synthetic hub']]]]]]);
        $req=\Illuminate\Http\Request::create('/orders','GET',['order_fields'=>'of__tracking__status']);
        $req->setUserResolver(fn()=>$actor);
        $registry=app(\App\Modules\Orders\Application\OrderFieldRegistry::class);
        $values=$registry->forPage($req,collect([$root,$a,$b]),'grid.orders.master.v1')['values'];
        $this->assertSame([['record_id'=>$sa->id,'value'=>'A：已签收'],['record_id'=>$sb->id,'value'=>'B：暂不支持']],$values[$root->id]['of__tracking__status']);
        $this->assertSame('已签收',$values[$a->id]['of__tracking__status']);
        $this->assertSame('暂不支持',$values[$b->id]['of__tracking__status']);
        $this->actingAs($actor)->get('/customers/orders/'.$root->id)->assertOk()->assertInertia(fn($page)=>$page
            ->has('deliveryTracking',2)
            ->where('deliveryTracking.0.tracking_number','SYNTHA001')
            ->where('deliveryTracking.0.status','已签收')
            ->where('deliveryTracking.0.events.0.description','Delivered')
            ->where('deliveryTracking.1.status','暂不支持')
            ->has('deliveryTracking.1.events',0));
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
