<?php

namespace Tests\Feature\Orders;

use App\Models\Role;
use App\Models\User;
use App\Modules\Customers\Infrastructure\Models\Company;
use App\Modules\Inventory\Application\Contracts\InventoryAvailabilityReader;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Orders\Infrastructure\Models\OrderCollaborationPartner;
use App\Modules\Products\Infrastructure\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

final class MtznDealerWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    private function account(string $key, Product $p, string $price, array $warehouses): array
    {
        $u = User::factory()->create(['is_active' => true]);
        $u->roles()->attach(Role::where('key', 'dealer_external')->firstOrFail());
        $company = Company::create(['name' => $key === 'cy' ? '春意' : '墨瞳智能', 'owner_id' => $u->id, 'status' => 'prospect']);
        config(['chunyi_workspace.'.($key === 'cy' ? 'company_id' : 'mtzn_company_id') => $company->id]);
        $book = DB::table('b2b_price_books')->insertGetId(['kind' => 'dealer', 'identity_key' => 'dealer:'.$company->id, 'company_id' => $company->id, 'created_at' => now(), 'updated_at' => now()]);
        $revision = DB::table('b2b_price_revisions')->insertGetId(['book_id' => $book, 'state' => 'published', 'payload' => json_encode(['currency' => 'USD', 'warehouse_ids' => $warehouses, 'rows' => [['product_id' => $p->id, 'sku' => $p->sku, 'name' => $p->name, 'unit_price' => $price]]]), 'submitted_by' => $u->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('b2b_price_books')->where('id', $book)->update(['published_revision_id' => $revision]);
        DB::table('dealer_account_bindings')->insert(['user_id' => $u->id, 'company_id' => $company->id, 'landing_key' => $key.'.import', 'created_at' => now(), 'updated_at' => now()]);

        return [$u->fresh(), $company, $revision];
    }

    public function test_mtzn_guide_is_read_only_and_company_scoped(): void
    {
        $this->withoutVite();
        $p = Product::create(['sku' => 'GUIDE-FIX', 'name' => 'Guide Fixture', 'brand' => 'BYL', 'is_active' => true]);
        [$cy] = $this->account('cy', $p, '28.00', [1]);
        [$mt] = $this->account('mtzn', $p, '38.00', [1]);
        $url = '/orders/collaboration/mtzn/guide';
        $this->get($url)->assertRedirect();
        $this->actingAs($cy)->get($url)->assertForbidden();
        $this->actingAs($mt)->get($url)->assertOk()->assertInertia(fn (Assert $a) => $a->component('Orders/MtznDealerGuide')->where('workspace.key', 'mtzn')->where('external', true)->missing('wooConnection'));
        $this->post($url)->assertStatus(405);
        $this->get('/settings/users')->assertForbidden();
    }

    private function row(string $sku, string $number): array
    {
        return ['external_order_number' => $number, 'order_date' => '2026-12-01', 'sku' => $sku, 'quantity' => '1', 'recipient_name' => 'Fixture', 'phone' => '5550100', 'country' => 'US', 'province_state' => 'MA', 'city' => 'Boston', 'address_line_1' => '1 Test St', 'postal_code' => '02108', 'unit_price' => '0.01', 'currency' => 'EUR'];
    }

    public function test_two_dealers_share_ui_not_data_and_finance_remains_unconfirmed(): void
    {
        $this->withoutVite();
        $this->withoutMiddleware(ThrottleRequests::class);
        $cyProduct = Product::create(['sku' => 'CY-ONLY-FIX', 'name' => 'CY Fixture', 'brand' => 'BYL', 'is_active' => true]);
        $mtProduct = Product::create(['sku' => 'MT-ONLY-FIX', 'name' => 'MT Fixture', 'brand' => 'BYL', 'is_active' => true]);
        [$cy,$cc,$cr] = $this->account('cy', $cyProduct, '28.00', [1, 2]);
        [$mt,$mc,$mr] = $this->account('mtzn', $mtProduct, '38.00', [1, 2, 3]);
        $cyBase = '/orders/collaboration/cy';
        $mtBase = '/orders/collaboration/mtzn';
        $this->actingAs($cy)->get('/dashboard')->assertRedirect($cyBase.'/import');
        $this->get($mtBase.'/price')->assertForbidden();
        $cp = ['rows' => [$this->row($cyProduct->sku, '111-1234567-0123456')]];
        $ct = $this->postJson($cyBase.'/import/preview', $cp)->assertOk()->assertJsonPath('preview.0.unit_price', '28.00')->json('token');
        $this->postJson($cyBase.'/import/confirm', $cp + ['token' => $ct, 'confirmed' => true])->assertOk()->assertJsonPath('created', 1);
        $cyOrder = Order::where('erp_order_id', 'CY23456-007')->firstOrFail();

        $this->actingAs($mt)->get('/dashboard')->assertRedirect($mtBase.'/import');
        foreach (['import', 'price', 'order', 'inventory', 'accounting', 'order/export', 'accounting/export'] as $page) {
            $this->get($cyBase.'/'.$page)->assertForbidden();
        }
        $this->postJson($cyBase.'/import/confirm', $cp + ['token' => $ct, 'confirmed' => true])->assertForbidden();
        $this->get('/settings/users')->assertForbidden();
        $this->get($mtBase.'/import')->assertOk()->assertInertia(fn (Assert $a) => $a->where('workspace.key', 'mtzn')->where('quote.revision', $mr)->where('quote.rows.0.sku', $mtProduct->sku)->where('quote.rows.0.unit_price', '38.00'));
        $this->get($mtBase.'/price?company_id='.$cc->id)->assertOk()->assertInertia(fn (Assert $a) => $a->where('quote.revision', $mr)->has('quote.rows', 1));
        $this->postJson($mtBase.'/import/preview', $cp)->assertUnprocessable();
        $mp = ['rows' => [$this->row($mtProduct->sku, '111-1234567-0123457')]];
        $mtToken = $this->postJson($mtBase.'/import/preview', $mp)->assertOk()->assertJsonPath('preview.0.unit_price', '38.00')->json('token');
        $this->postJson($mtBase.'/import/confirm', $mp + ['token' => $ct, 'confirmed' => true])->assertUnprocessable();
        $this->postJson($mtBase.'/import/confirm', $mp + ['token' => $mtToken, 'confirmed' => true])->assertOk()->assertJsonPath('created', 1);
        $mtOrder = Order::where('erp_order_id', 'MTZN23457-007')->firstOrFail();
        $this->assertSame((int) OrderCollaborationPartner::where('code', 'MTZN')->value('id'), (int) $mtOrder->collaboration_partner_id);
        $this->assertSame('38.00', (string) $mtOrder->items()->first()->unit_price);
        $this->get($mtBase.'/order?partner_id='.$cyOrder->collaboration_partner_id)->assertOk()->assertInertia(fn (Assert $a) => $a->where('orders.total', 1)->where('orders.data.0.order_number', 'MTZN23457-007'));
        $this->get($mtBase.'/order/'.$cyOrder->id.'/edit')->assertNotFound();
        $csv = $this->get($mtBase.'/order/export')->assertOk()->assertDownload('MTZN-orders.csv')->streamedContent();
        $this->assertStringContainsString('MTZN23457-007', $csv);
        $this->assertStringNotContainsString('CY23456-007', $csv);

        $reader = \Mockery::mock(InventoryAvailabilityReader::class);
        $reader->shouldReceive('activeWarehouses')->andReturn([['id' => 1, 'code' => 'US-LA'], ['id' => 2, 'code' => 'US-NY'], ['id' => 3, 'code' => 'DE'], ['id' => 4, 'code' => 'CA']]);
        $reader->shouldReceive('forProductIds')->with([(int) $mtProduct->id])->andReturn([$mtProduct->id => [
            ['warehouse_id' => 1, 'quantity_available' => 7, 'can_auto_allocate' => true],
            ['warehouse_id' => 2, 'quantity_available' => 0, 'can_auto_allocate' => true],
            ['warehouse_id' => 3, 'quantity_available' => 3, 'can_auto_allocate' => true],
            ['warehouse_id' => 4, 'quantity_available' => 999, 'can_auto_allocate' => true],
        ]]);
        $this->app->instance(InventoryAvailabilityReader::class, $reader);
        $this->get($mtBase.'/inventory?warehouse=CA&product_id='.$cyProduct->id)->assertOk()->assertInertia(fn (Assert $a) => $a->has('stockReport.warehouses', 3)->has('stockReport.rows', 1)->where('stockReport.rows.0.stock.DE', 3)->where('stockReport.rows.0.total', 10)->missing('stockReport.rows.0.stock.CA'));

        $wh = Warehouse::where('code', 'US-LA')->firstOrFail();
        foreach ([$cyOrder, $mtOrder] as $o) {
            $o->update(['order_status' => 'shipped']);
            $o->shipment()->create(['warehouse_id' => $wh->id, 'shipment_status' => 'shipped', 'carrier' => 'USPS', 'tracking_number' => 'FIX-'.$o->id, 'shipped_at' => '2026-12-02 08:00:00'])->billingEvidence()->create(['actual_cost' => '9.52', 'currency' => 'USD', 'data_source' => 'warehouse_bill_bridge:test', 'billed_at' => now()]);
        }
        $this->get($mtBase.'/accounting?month=2026-12&estimate=1200&operation=100')->assertOk()->assertInertia(fn (Assert $a) => $a->where('report.partner', '墨瞳智能')->where('report.terms_pending', true)->where('report.totals.orders', 1)->where('report.totals.goods_cents', 3800)->where('report.totals.actual_cents', null)->where('report.totals.total_cents', null)->where('report.rows.0.erp_order_id', 'MTZN23457-007'));
        $bytes = $this->get($mtBase.'/accounting/export?month=2026-12')->assertOk()->assertDownload('MTZN-2026-12-settlement-review.xlsx')->streamedContent();
        $path = tempnam(sys_get_temp_dir(), 'mtzn-export');
        try {
            file_put_contents($path, $bytes);
            $w = IOFactory::createReader('Xlsx')->load($path);
            $this->assertSame('MTZN23457-007', $w->getSheet(0)->getCell('A5')->getValue());
            $this->assertSame('待确认', $w->getSheet(0)->getCell('I5')->getValue());
            $w->disconnectWorksheets();
        } finally {
            unlink($path);
        }
        $this->assertDatabaseCount('orders', 2);
        $this->assertDatabaseCount('b2b_wallet_entries', 0);
        $this->actingAs($cy)->get($mtBase.'/accounting/export?month=2026-12')->assertForbidden();
    }

    public function test_pending_binding_can_be_activated_by_admin_but_not_for_wrong_company(): void
    {
        $this->withoutVite();
        $p = Product::create(['sku' => 'MT-PENDING-FIX', 'name' => 'Fixture', 'brand' => 'BYL', 'is_active' => true]);
        [$mt,$mc] = $this->account('mtzn', $p, '38.00', [1, 2, 3]);
        DB::table('dealer_account_bindings')->where('user_id', $mt->id)->update(['landing_key' => 'pending']);
        $this->actingAs($mt)->get('/dashboard')->assertRedirect('/dealer/workspace');
        $this->get('/orders/collaboration/mtzn/import')->assertForbidden();
        $admin = User::factory()->create(['is_active' => true]);
        $admin->roles()->attach(Role::firstOrCreate(['key' => 'super_admin'], ['label' => 'Super Admin']));
        $this->actingAs($admin)->postJson('/settings/users/'.$mt->id.'/role', ['role' => 'dealer', 'dealer_company_id' => $mc->id, 'dealer_landing_key' => 'cy.import'])->assertUnprocessable();
        $this->post('/settings/users/'.$mt->id.'/role', ['role' => 'dealer', 'dealer_company_id' => $mc->id, 'dealer_landing_key' => 'mtzn.import'])->assertRedirect('/settings/users');
        $this->actingAs($mt->fresh())->get('/dashboard')->assertRedirect('/orders/collaboration/mtzn/import');
    }
}
