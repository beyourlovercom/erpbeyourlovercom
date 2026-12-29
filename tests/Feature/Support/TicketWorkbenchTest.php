<?php

namespace Tests\Feature\Support;

use App\Modules\Customers\Infrastructure\Models\Customer;
use App\Modules\Identity\Infrastructure\Models\Permission;
use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Shell\Application\ErpShellNavigation;
use App\Modules\Support\Infrastructure\Models\SupportTicket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class TicketWorkbenchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['ticket_os.enabled' => true]);
    }

    private function user(array $keys): User
    {
        $role = Role::query()->create(['key' => 'ticket-ui-'.uniqid(), 'label' => 'Synthetic']);
        foreach ($keys as $key) $role->permissions()->attach(Permission::query()->firstOrCreate(['key' => $key], ['label' => $key]));
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);
        return $user;
    }

    private function order(?Customer $customer, array $extra = []): Order
    {
        return Order::query()->create(array_merge([
            'customer_id' => $customer?->id, 'internal_order_number' => 'WB-'.uniqid(), 'erp_order_id' => 'WB-'.uniqid(),
            'source_type' => 'manual', 'order_kind' => 'customer', 'order_date' => '2026-12-14', 'order_status' => 'shipped', 'currency' => 'USD',
        ], $extra));
    }

    public function test_legacy_and_workbench_share_ticket_identity_without_duplicate_or_rewrite(): void
    {
        $reader = $this->user(['customers.view', 'orders.view']);
        $customer = Customer::query()->create(['name' => 'Legacy fixture']);
        $other = Customer::query()->create(['name' => 'Other fixture']);
        $ticket = SupportTicket::query()->create(['customer_id' => $customer->id,
            'subject' => 'Original subject', 'status' => 'waiting_customer',
            'priority' => 'normal', 'source_type' => 'manual']);
        $before = $ticket->fresh()->getRawOriginal();
        config(['ticket_os.enabled' => false]);
        $legacy = route('customers.support-tickets.show', [$customer, $ticket]);
        $this->actingAs($reader)->get($legacy)->assertOk()->assertInertia(fn ($page) => $page->where('ticket.id', $ticket->id));
        $this->get(route('customers.support-tickets.show', [$other, $ticket]))->assertNotFound();
        config(['ticket_os.enabled' => true]);
        $this->get(route('ticket-os.show', $ticket))->assertOk()->assertInertia(fn ($page) => $page->where('ticket.id', $ticket->id));
        $this->get($legacy)->assertOk()->assertInertia(fn ($page) => $page->where('ticket.id', $ticket->id));
        $operator = $this->user(['customers.view','orders.view','customers.operate']);
        $this->actingAs($operator)->get(route('customers.support-tickets.create',$customer))->assertRedirect(route('ticket-os.index'));
        $this->post(route('customers.support-tickets.store',$customer),['subject'=>'Legacy bypass','priority'=>'normal'])
            ->assertRedirect(route('ticket-os.index'));
        $this->assertDatabaseCount('support_tickets', 1);
        self::assertSame($before, $ticket->fresh()->getRawOriginal());
    }

    public function test_default_off_and_permission_scope(): void
    {
        $reader = $this->user(['customers.view', 'orders.view']);
        config(['ticket_os.enabled' => false]);
        $this->actingAs($reader)->get('/ticket-os')->assertNotFound();
        self::assertFalse(collect(app(ErpShellNavigation::class)->for($reader))->contains('key', 'ticket-os'));
        config(['ticket_os.enabled' => true]);
        $this->actingAs($reader)->get('/ticket-os')->assertOk()->assertInertia(fn ($p) => $p->component('Customers/Support/Workbench')->where('canOperate', false));
        $this->actingAs($reader)->post('/ticket-os', ['subject' => 'Denied', 'priority' => 'normal'])->assertForbidden();
        $ticketNav = collect(app(ErpShellNavigation::class)->for($reader))->firstWhere('key', 'ticket-os');
        self::assertNotNull($ticketNav);
        self::assertSame('工单', $ticketNav['label']);
        self::assertSame('/ticket-os', $ticketNav['path']);
        $limited = $this->user(['customers.view']);
        $this->actingAs($limited)->get('/ticket-os')->assertForbidden();
        $this->actingAs($limited)->get('/ticket-os/quality')->assertForbidden();
        self::assertFalse(collect(app(ErpShellNavigation::class)->for($limited))->contains('key', 'ticket-os'));
    }

    public function test_core_pilot_hides_extended_features_without_disabling_legacy_tickets(): void
    {
        $actor = $this->user(['customers.view', 'customers.operate', 'orders.view', 'analysis.view']);
        $customer = Customer::query()->create(['name' => 'Synthetic customer', 'source_type' => 'manual']);
        $ticket = SupportTicket::query()->create(['customer_id' => $customer->id, 'subject' => 'Legacy ticket',
            'status' => 'open', 'priority' => 'normal', 'source_type' => 'manual']);
        $this->actingAs($actor)->get('/ticket-os')->assertOk();
        foreach (['/ticket-os?view=mail', '/ticket-os?view=settings', '/ticket-os/claims',
            '/ticket-os/reports', '/ticket-os/reports/export'] as $path) {
            $this->get($path)->assertNotFound();
        }
        $this->post('/ticket-os/reports/freeze')->assertNotFound();
        $this->post('/ticket-os/'.$ticket->id.'/claims')->assertNotFound();
        $this->get('/ticket-os/'.$ticket->id)->assertOk()
            ->assertInertia(fn ($p) => $p->missing('claimLinks'));
        $keys = collect(collect(app(ErpShellNavigation::class)->for($actor))->firstWhere('key', 'ticket-os')['children'])->pluck('key')->all();
        self::assertSame(['ticket-os-quality'], $keys);
        config(['ticket_os.enabled' => false]);
        $this->get(route('customers.support-tickets.show', [$customer, $ticket]))->assertOk()
            ->assertInertia(fn ($p) => $p->where('ticket.id', $ticket->id));
    }

    public function test_frozen_workspace_filters_and_preview_reuse_existing_authorized_projection():void
    {
        $actor=$this->user(['customers.view','customers.operate','orders.view']);
        $customer=Customer::query()->create(['name'=>'Synthetic customer','source_type'=>'manual']);
        $root=$this->order($customer,['external_order_number'=>'SHOP-105']);
        $this->actingAs($actor)->post('/ticket-os',['subject'=>'Bound synthetic','priority'=>'high','order_id'=>$root->id,'assigned_user_id'=>$actor->id])->assertRedirect();
        $bound=SupportTicket::query()->latest('id')->firstOrFail();
        $this->post('/ticket-os/'.$bound->id.'/diagnoses',['category'=>'function','symptom'=>'Synthetic issue','responsibility'=>'unconfirmed'])->assertRedirect();
        SupportTicket::query()->create(['subject'=>'Unbound synthetic','priority'=>'normal','status'=>'open','source_type'=>'manual']);
        $unbound=SupportTicket::query()->latest('id')->firstOrFail();
        $this->get('/ticket-os?assignee='.$actor->id.'&priority=high&category=function')->assertOk()->assertInertia(fn($p)=>$p->has('tickets.data',1)->where('preview.ticket.id',$bound->id)->where('tickets.data.0.order_numbers.0','SHOP-105')->where('tickets.data.0.order_previews.0.id',$root->id)->where('tickets.data.0.order_previews.0.number','SHOP-105')->has('preview.orders',1)->has('preview.diagnoses',1));
        $this->get('/ticket-os?unbound=1')->assertOk()->assertInertia(fn($p)=>$p->has('tickets.data',1)->where('preview.ticket.id',$unbound->id));
        $this->get('/ticket-os?unbound=1&preview='.$bound->id)->assertOk()->assertInertia(fn($p)=>$p->where('preview',null));
        foreach (['mail','settings'] as $view) $this->get('/ticket-os?view='.$view)->assertNotFound();
        self::assertSame(2,SupportTicket::query()->count());
        $this->getJson('/orders/'.$root->id.'?preview=1')->assertOk()->assertHeader('Cache-Control','no-store, private')->assertJsonPath('number','SHOP-105')->assertJsonStructure(['items']);
        $limited=$this->user(['customers.view']);
        $this->actingAs($limited)->getJson('/orders/'.$root->id.'?preview=1')->assertForbidden();
        self::assertSame(2,SupportTicket::query()->count());
    }

    public function test_shared_order_preview_projects_only_authorized_source_facts(): void
    {
        $operator = $this->user(['customers.view','customers.operate','orders.view','analysis.view']);
        $reader = $this->user(['orders.view']);
        $customer = Customer::query()->create(['name'=>'Quick-view synthetic customer','email'=>'fixture@example.invalid']);
        $order = $this->order($customer,['external_order_number'=>'QV-100','source_type'=>'woocommerce']);
        $order->address()->create(['recipient_name'=>'Synthetic recipient','country'=>'US','province_state'=>'CA','city'=>'Fixture city','address_line_1'=>'Fixture address','phone'=>'555-0100','email'=>'fixture@example.invalid']);
        $order->items()->create(['product_summary'=>'Fixture SKU','sku'=>'QV-SKU','quantity'=>2,'unit_price'=>'12.00','line_revenue'=>'24.00']);
        $order->financials()->create(['currency'=>'USD','merchandise_list_amount'=>'24.00','discount_amount'=>'4.00','shipping_revenue'=>'5.00','tax_collected'=>'0.00','amount_paid'=>'25.00','paid_at'=>'2026-12-17 12:00:00','payment_transaction_id'=>'DO-NOT-PROJECT']);
        $warehouse=\App\Modules\Inventory\Infrastructure\Models\Warehouse::query()->create(['slug'=>'qv-fixture','code'=>'QV-WH','name'=>'Quick-view fixture warehouse','country_code'=>'US','is_active'=>true]);
        $order->shipment()->create(['warehouse_id'=>$warehouse->id,'shipment_status'=>'shipped','carrier'=>'4PX','service'=>'普通','tracking_number'=>'WY 123456','shipped_at'=>'2026-12-17 05:00:00']);
        $this->actingAs($operator)->post('/ticket-os',['subject'=>'Quick-view fixture ticket','priority'=>'normal','order_id'=>$order->id])->assertRedirect();
        $ticket=SupportTicket::query()->latest('id')->firstOrFail();
        $path='/orders/'.$order->id.'?preview=1';
        $this->getJson($path)->assertOk()->assertHeader('Cache-Control','no-store, private')
            ->assertJsonPath('number','QV-100')->assertJsonPath('warehouse','Quick-view fixture warehouse')->assertJsonPath('tracking','WY 123456')
            ->assertJsonPath('items.0.subtotal','24.00')->assertJsonPath('amounts.paid','25.00')->assertJsonPath('amounts.tax','0.00')
            ->assertJsonPath('payment','paid')->assertJsonPath('contact.email','fixture@example.invalid')->assertJsonPath('contact.phone','555-0100')
            ->assertJsonPath('tickets.0.id',$ticket->id)->assertJsonMissingPath('payment_transaction_id')->assertDontSee('DO-NOT-PROJECT');
        $this->actingAs($reader)->getJson($path)->assertOk()->assertJsonPath('number','QV-100')->assertJsonPath('tracking','WY 123456')
            ->assertJsonPath('amounts',null)->assertJsonPath('payment',null)->assertJsonPath('contact',null)
            ->assertJsonCount(0,'tickets')->assertJsonMissingPath('items.0.subtotal')->assertDontSee('fixture@example.invalid')->assertDontSee('555-0100');
        $missing=$this->order(null,['external_order_number'=>'QV-MISSING','order_total'=>'99.00']);
        $this->actingAs($operator)->getJson('/orders/'.$missing->id.'?preview=1')->assertOk()
            ->assertJsonPath('amounts.paid',null)->assertJsonPath('payment',null);
        $this->assertDatabaseCount('support_tickets',1);
        $this->assertDatabaseCount('support_ticket_order_links',1);
    }

    public function test_derived_quick_preview_keeps_child_identity_and_root_permissions(): void
    {
        $operator=$this->user(['customers.view','orders.view','analysis.view']);
        $reader=$this->user(['orders.view']);
        $kolReader=$this->user(['orders.view','kol.view']);
        $customer=Customer::query()->create(['name'=>'Synthetic child customer']);
        $root=$this->order($customer,['external_order_number'=>'ROOT-WEB']);
        $child=$this->order($customer,['external_order_number'=>'ROOT-WEB','erp_order_id'=>'CHILD-A','order_kind'=>'fulfillment_derived','fulfillment_parent_id'=>$root->id,'fulfillment_role'=>'replacement','fulfillment_reason'=>'lost']);
        $root->items()->create(['product_summary'=>'Root item','sku'=>'ROOT-SKU','quantity'=>1,'unit_price'=>'1.00','line_revenue'=>'1.00']);
        $child->items()->create(['product_summary'=>'Child item','sku'=>'CHILD-SKU','quantity'=>1,'unit_price'=>'1.00','line_revenue'=>'1.00']);
        $child->address()->create(['recipient_name'=>'Child recipient','country'=>'US','phone'=>'555-0199','email'=>'child@example.invalid']);
        $path='/orders/'.$child->id.'?preview=1';
        $this->actingAs($operator)->getJson($path)->assertOk()->assertJsonPath('number','CHILD-A')->assertJsonPath('items.0.sku','CHILD-SKU')
            ->assertJsonPath('contact.phone','555-0199')->assertJsonPath('amounts',null)->assertDontSee('ROOT-SKU');
        $this->actingAs($reader)->getJson($path)->assertOk()->assertJsonPath('contact',null)->assertJsonPath('amounts',null)->assertDontSee('555-0199');
        $this->actingAs($kolReader)->getJson($path)->assertForbidden();
        $this->actingAs($this->user(['customers.view']))->getJson($path)->assertForbidden();
        $root->forceFill(['archived_at'=>now()])->save();
        $this->actingAs($operator)->getJson($path)->assertNotFound();
    }

    public function test_create_update_order_link_notes_and_diagnosis(): void
    {
        $operator = $this->user(['customers.view', 'customers.operate', 'orders.view']);
        $customer = Customer::query()->create(['name' => 'Synthetic customer', 'source_type' => 'manual']);
        $root = $this->order($customer);
        $replacement = $this->order($customer, ['order_kind' => 'fulfillment_derived', 'fulfillment_parent_id' => $root->id, 'fulfillment_role' => 'replacement', 'fulfillment_reason' => 'lost']);
        $product = Product::query()->create(['sku' => 'WB-SKU', 'name' => 'Synthetic product', 'product_type' => 'simple']);
        $item = $root->items()->create(['product_id' => $product->id, 'product_summary' => 'Synthetic product', 'sku' => 'WB-SKU', 'quantity' => 1, 'unit_price' => '20.00', 'line_revenue' => '20.00']);

        $this->actingAs($operator)->post('/ticket-os', ['subject' => 'Lost parcel', 'priority' => 'high', 'order_id' => $root->id])->assertRedirect();
        $ticket = SupportTicket::query()->firstOrFail();
        $url = '/ticket-os/'.$ticket->id;
        self::assertSame($customer->id, $ticket->customer_id);
        $this->assertDatabaseHas('support_ticket_order_links', ['support_ticket_id' => $ticket->id, 'order_id' => $root->id]);
        $this->get('/ticket-os?order='.$root->id)->assertOk()->assertInertia(fn ($p) => $p->has('tickets.data', 1)->where('orderContext.id', $root->id));
        $this->get('/customers/orders/'.$root->id)->assertOk()->assertInertia(fn ($p) => $p->where('ticketWorkbenchUrl', route('ticket-os.index', ['order' => $root->id])));
        $this->post($url.'/orders', ['order_number' => $replacement->erp_order_id])->assertRedirect();
        $this->post($url.'/orders', ['order_number' => $replacement->erp_order_id])->assertRedirect();
        self::assertSame(2, DB::table('support_ticket_order_links')->count());
        $this->post($url.'/notes', ['body'=>'Synthetic note','workbench_context'=>['q'=>'Lost','page'=>1,'next'=>'https://invalid.test']])
            ->assertRedirect(route('ticket-os.index',['q'=>'Lost','page'=>1,'preview'=>$ticket->id]));
        $this->post($url.'/diagnoses', ['category' => 'lost', 'symptom' => 'not received', 'responsibility' => 'unconfirmed', 'order_item_id' => $item->id])->assertRedirect();
        $this->post($url.'/diagnoses', ['category' => 'lost', 'symptom' => 'not received', 'root_cause' => 'carrier confirms loss', 'responsibility' => 'carrier', 'evidence_reference' => 'synthetic-proof', 'order_item_id' => $item->id])->assertRedirect();
        $this->patch($url, ['subject' => 'Lost parcel', 'status' => 'resolved', 'priority' => 'high'])->assertRedirect();
        self::assertSame('resolved', $ticket->fresh()->status);
        $this->get($url)->assertOk()->assertInertia(fn ($p) => $p->has('orders', 2)->has('notes', 1)->has('diagnoses', 2)->where('ticket.status', 'resolved'));
        $this->get('/ticket-os/quality')->assertOk()->assertInertia(fn ($p) => $p->has('productRows', 2)->where('productRows.0.sku', 'WB-SKU'));
    }

    public function test_defect_quantity_cannot_double_count_same_item_across_tickets(): void
    {
        $operator = $this->user(['customers.view','customers.operate','orders.view']);
        $order = $this->order(null);
        $item = $order->items()->create(['product_summary'=>'Widget','sku'=>'TEST-ITEM','quantity'=>3,'unit_price'=>'1.00','line_revenue'=>'3.00']);
        $this->actingAs($operator);
        $urls = [];
        foreach (['Case A','Case B'] as $title) {
            $this->post('/ticket-os',['subject'=>$title,'priority'=>'normal','order_id'=>$order->id])->assertRedirect();
            $urls[]='/ticket-os/'.SupportTicket::query()->latest('id')->value('id').'/diagnoses';
        }
        $payload = ['category'=>'function','symptom'=>'Broken','root_cause'=>'Verified','responsibility'=>'factory',
            'evidence_reference'=>'fixture','order_item_id'=>$item->id];
        $this->post($urls[0],$payload+['verified_defective_units'=>2])->assertRedirect();
        $this->postJson($urls[1],$payload+['verified_defective_units'=>2])->assertUnprocessable();
        $this->post($urls[1],$payload+['verified_defective_units'=>1])->assertRedirect();
        $this->postJson($urls[0],$payload+['verified_defective_units'=>1])->assertUnprocessable();
        $this->post($urls[0],$payload)->assertRedirect();
        self::assertSame(3, (int) DB::table('support_ticket_diagnoses')->where('order_item_id',$item->id)->sum('verified_defective_units'));
    }

    public function test_order_number_search_is_independent_of_subject_and_preserves_scope(): void
    {
        $actor=$this->user(['customers.view','customers.operate','orders.view']);
        $customer=Customer::query()->create(['name'=>'Sample buyer','email'=>'buyer@example.invalid']);
        $root=$this->order($customer,['external_order_number'=>'WEB-42821','erp_order_id'=>'ERP-007-42821']);
        $child=$this->order($customer,['external_order_number'=>'WEB-42821B','fulfillment_parent_id'=>$root->id,'fulfillment_role'=>'replacement','fulfillment_reason'=>'lost','order_kind'=>'fulfillment_derived']);
        $hidden=$this->order(null,['external_order_number'=>'HIDDEN-42821','order_kind'=>'kol_fulfillment']);
        $this->actingAs($actor)->post('/ticket-os',['subject'=>'Renamed issue','priority'=>'normal','order_id'=>$root->id])->assertRedirect();
        $ticket=SupportTicket::query()->firstOrFail();
        $this->patch('/ticket-os/'.$ticket->id,['subject'=>'Unrelated title','status'=>'open','priority'=>'normal'])->assertRedirect();
        foreach(['42821','#WEB-42821','ERP-007','WEB-42821B'] as $term){
            $this->get('/ticket-os?q='.rawurlencode($term))->assertOk()->assertInertia(fn($p)=>$p->has('tickets.data',1)->where('tickets.data.0.id',$ticket->id));
        }
        $this->get('/ticket-os?order='.$child->id)->assertOk()->assertInertia(fn($p)=>$p->has('tickets.data',1));
        $this->get('/ticket-os?q=HIDDEN')->assertOk()->assertInertia(fn($p)=>$p->has('tickets.data',0));
        $this->postJson('/ticket-os/orders/search',['q'=>'42821'])->assertOk()->assertJsonCount(1,'orders')->assertJsonPath('orders.0.id',$root->id);
        $this->postJson('/ticket-os/orders/search',['q'=>'42821','include_children'=>true])->assertOk()->assertJsonCount(2,'orders');
        $this->postJson('/ticket-os/orders/search',['q'=>'buyer@example.invalid'])->assertOk()->assertJsonPath('orders.0.id',$root->id);
        $this->postJson('/ticket-os/orders/search',['q'=>'%%%'])->assertOk()->assertJsonCount(0,'orders');
        $this->post('/ticket-os',['subject'=>'No order','priority'=>'normal'])->assertRedirect();
        $unbound=SupportTicket::query()->latest('id')->firstOrFail();
        $this->post('/ticket-os/'.$unbound->id.'/orders',['order_id'=>$root->id])->assertRedirect();
        $this->get('/ticket-os?q=WEB-42821')->assertOk()->assertInertia(fn($p)=>$p->has('tickets.data',2));
        $this->assertDatabaseCount('support_ticket_order_links',2);
        $reader=$this->user(['customers.view','orders.view']);
        $this->actingAs($reader)->postJson('/ticket-os/orders/search',['q'=>'42821'])->assertForbidden();
    }

    public function test_order_optional_and_guest_order_preserves_null_customer_without_fake_profile(): void
    {
        $actor=$this->user(['customers.view','customers.operate','orders.view']);
        $order=$this->order(null,['external_order_number'=>'GUEST-12345']);
        $derived=$this->order(null,['fulfillment_parent_id'=>$order->id,'fulfillment_role'=>'replacement','fulfillment_reason'=>'lost','order_kind'=>'fulfillment_derived']);
        $other=$this->order(null,['external_order_number'=>'OTHER-12345']);
        $initialCustomers=Customer::query()->count();

        $this->actingAs($actor)->post('/ticket-os',['subject'=>'No order','priority'=>'normal'])->assertRedirect();
        $unbound=SupportTicket::query()->firstOrFail();
        $this->assertNull($unbound->customer_id);
        $this->assertDatabaseCount('support_ticket_order_links',0);
        $this->get('/ticket-os?unbound=1')->assertOk()->assertInertia(fn($p)=>$p->where('tickets.data.0.id',$unbound->id));
        $this->postJson('/ticket-os',['subject'=>'Unsupported partial','priority'=>'normal','order_number'=>'GUEST'])->assertUnprocessable();
        $this->postJson('/ticket-os',['subject'=>'Mismatched identity','priority'=>'normal','order_id'=>$order->id,'order_number'=>'OTHER-12345'])->assertUnprocessable();
        $this->assertDatabaseCount('support_tickets',1);

        $this->post('/ticket-os',['subject'=>'Guest order issue','priority'=>'normal','order_number'=>'#GUEST-12345'])->assertRedirect();
        $ticket=SupportTicket::query()->latest('id')->firstOrFail(); $url='/ticket-os/'.$ticket->id;
        $this->assertNull($ticket->customer_id);
        $this->get($url)->assertOk()->assertInertia(fn ($p) => $p->where('ticket.customer_id',null)->where('orders.0.number','GUEST-12345'));
        $this->get('/ticket-os?order='.$order->id)->assertOk()->assertInertia(fn($p)=>$p->where('tickets.data.0.id',$ticket->id));
        $this->postJson($url.'/orders',['order_number'=>$other->erp_order_id])->assertUnprocessable();
        $this->post($url.'/orders',['order_number'=>$derived->erp_order_id])->assertRedirect();
        $this->assertDatabaseCount('support_ticket_order_links',2);
        $this->assertSame($initialCustomers,Customer::query()->count());
        $this->assertNull($order->fresh()->customer_id);
        $this->assertNull($ticket->fresh()->customer_id);
    }

    public function test_cross_customer_and_unlinked_sku_and_unverified_responsibility_rejected(): void
    {
        $operator = $this->user(['customers.view', 'customers.operate', 'orders.view']);
        $customer = Customer::query()->create(['name' => 'Synthetic A', 'source_type' => 'manual']);
        $other = Customer::query()->create(['name' => 'Synthetic B', 'source_type' => 'manual']);
        $root = $this->order($other);
        $product = Product::query()->create(['sku' => 'WB-OTHER', 'name' => 'Other product', 'product_type' => 'simple']);
        $item = $root->items()->create(['product_id' => $product->id, 'product_summary' => 'Other', 'sku' => 'WB-OTHER', 'quantity' => 1, 'unit_price' => '20.00', 'line_revenue' => '20.00']);
        $this->actingAs($operator);
        $ticket = SupportTicket::query()->create(['customer_id'=>$customer->id,'subject'=>'Cross','priority'=>'normal','status'=>'open','source_type'=>'manual']);
        $url = '/ticket-os/'.$ticket->id;
        $this->postJson($url.'/orders', ['order_number' => $root->erp_order_id])->assertStatus(422);
        $this->postJson($url.'/diagnoses', ['category' => 'function', 'symptom' => 'failed', 'responsibility' => 'factory'])->assertStatus(422);
        $this->postJson($url.'/diagnoses', ['category' => 'function', 'symptom' => 'failed', 'responsibility' => 'unconfirmed', 'order_item_id' => $item->id])->assertStatus(422);
        self::assertSame(0, DB::table('support_ticket_order_links')->count());
        self::assertSame(0, DB::table('support_ticket_diagnoses')->count());
        $reader = $this->user(['customers.view', 'orders.view']);
        $this->actingAs($reader)->postJson($url.'/notes', ['body' => 'Denied'])->assertForbidden();
    }

    public function test_kol_order_excluded_from_customer_workbench(): void
    {
        $operator = $this->user(['customers.view', 'customers.operate', 'orders.view']);
        $customer = Customer::query()->create(['name' => 'Synthetic KOL', 'source_type' => 'manual']);
        $order = $this->order($customer, ['order_kind' => 'kol_fulfillment']);
        $this->actingAs($operator)->get('/ticket-os?order='.$order->id)->assertNotFound();
        $this->actingAs($operator)->postJson('/ticket-os', ['subject' => 'Denied', 'priority' => 'normal', 'order_id' => $order->id])->assertNotFound();
        self::assertSame(0, SupportTicket::query()->count());
    }
}
