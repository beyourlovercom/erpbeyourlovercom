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
