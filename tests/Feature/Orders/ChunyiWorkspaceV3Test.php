<?php

namespace Tests\Feature\Orders;

use App\Models\Role;
use App\Models\User;
use App\Modules\Customers\Infrastructure\Models\Company;
use App\Modules\Identity\Application\RolePreset;
use App\Modules\Inventory\Application\Contracts\InventoryAvailabilityReader;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Orders\Infrastructure\Models\OrderCollaborationPartner;
use App\Modules\Products\Infrastructure\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

final class ChunyiWorkspaceV3Test extends TestCase
{
    use RefreshDatabase;

    private function external(): User
    {
        $u = User::factory()->create(['is_active' => true]);
        $u->roles()->attach(Role::where('key', 'chunyi_external')->firstOrFail());

        return $u->fresh();
    }

    private function quote(int $partner, Product $p, User $actor, string $price = '28.00'): int
    {
        $now = now();
        $company = Company::create(['name' => '春意', 'owner_id' => $actor->id, 'status' => 'prospect']);
        config(['chunyi_workspace.company_id' => $company->id]);
        $id = DB::table('b2b_price_books')->insertGetId(['kind' => 'dealer', 'identity_key' => 'dealer:'.$company->id, 'company_id' => $company->id, 'created_at' => $now, 'updated_at' => $now]);
        $r = DB::table('b2b_price_revisions')->insertGetId(['book_id' => $id, 'state' => 'published', 'payload' => json_encode(['currency' => 'USD', 'rows' => [['product_id' => $p->id, 'sku' => $p->sku, 'name' => $p->name, 'unit_price' => $price]]]), 'submitted_by' => $actor->id, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('b2b_price_books')->where('id', $id)->update(['published_revision_id' => $r]);

        return $r;
    }

    private function row(string $number = '10376936035852901'): array
    {
        return ['external_order_number' => $number, 'order_date' => '2026-11-25', 'sku' => 'CY-V3-FIX', 'quantity' => '1', 'recipient_name' => 'Fixture', 'phone' => '5550000000', 'country' => 'US', 'province_state' => 'CA', 'city' => 'Los Angeles', 'address_line_1' => 'Fixture 1', 'postal_code' => '90001', 'currency' => 'EUR', 'unit_price' => '0.01', 'owner' => 'untrusted'];
    }

    public function test_external_scope_and_canonical_quote_intake(): void
    {
        $this->withoutVite();
        $u = $this->external();
        $cy = OrderCollaborationPartner::where('code', 'CHUNYI')->firstOrFail();
        $j = OrderCollaborationPartner::where('code', 'AMAZON_JENNY')->firstOrFail();
        $p = Product::create(['sku' => 'CY-V3-FIX', 'name' => 'Fixture', 'brand' => 'BYL', 'is_active' => true]);
        $base = '/orders/collaboration/cy';
        $this->actingAs($u)->get('/dashboard')->assertRedirect($base.'/import');
        $this->get('/orders/collaboration')->assertForbidden();
        $this->get('/orders/collaboration/pricing?partner_id='.$j->id)->assertForbidden();
        $this->get('/accounting')->assertForbidden();
        $this->get('/settings/users')->assertForbidden();
        $this->get($base.'/price')->assertOk()->assertInertia(fn (Assert $a) => $a->where('quote.revision', null));
        $this->postJson($base.'/import/preview', ['rows' => [$this->row()]])->assertUnprocessable();
        $this->assertDatabaseCount('orders', 0);
        $r = $this->quote($cy->id, $p, $u);
        $this->get($base.'/price?partner_id='.$j->id)->assertOk()->assertInertia(fn (Assert $a) => $a->where('quote.revision', $r)->where('quote.rows.0.unit_price', '28.00'));
        $payload = ['rows' => [$this->row()]];
        $preview = $this->postJson($base.'/import/preview', $payload)->assertOk()->assertJsonPath('preview.0.unit_price', '28.00')->assertJsonPath('valid_count', 1)->json();
        $this->assertNotEmpty($preview['token']);
        $this->assertDatabaseCount('orders', 0);
        $this->postJson($base.'/import/confirm', $payload + ['token' => $preview['token'], 'confirmed' => true])->assertOk()->assertJsonPath('created', 1);
        $o = Order::firstOrFail();
        $this->assertSame((int) $cy->id, (int) $o->collaboration_partner_id);
        $this->assertSame('USD', $o->currency);
        $this->assertSame('28.00', (string) $o->items()->first()->unit_price);
        $this->assertSame('CY52901-007', $o->erp_order_id);
        $this->postJson($base.'/import/confirm', $payload + ['token' => $preview['token'], 'confirmed' => true])->assertUnprocessable();
        $this->get($base.'/order?partner_id='.$j->id.'&view_state=pending')->assertOk()->assertInertia(fn (Assert $a) => $a->component('Orders/ChunyiWorkspace')->where('counts.pending', 1)->where('orders.total', 1)->where('orders.data.0.order_number', $o->erp_order_id)->missing('orders.data.0.owner_id'));
        $this->get($base.'/order?view_state=shipped')->assertOk()->assertInertia(fn (Assert $a) => $a->where('orders.total', 0));
        $this->get($base.'/accounting?month=2026-11&operation=999')->assertOk()->assertInertia(fn (Assert $a) => $a->where('report.operation_cents', 100));
        $this->postJson($base.'/accounting/operation-fee/'.$o->id, ['amount' => '9.00', 'reason' => 'forbidden', 'confirmed' => true])->assertForbidden();
        $this->get('/customers/orders/'.$o->id)->assertForbidden();
        $this->get($base.'/order/'.$o->id.'/edit')->assertOk()->assertJsonPath('address.recipient_name', 'Fixture');
        $this->patchJson($base.'/order/'.$o->id, [...$this->row(), 'recipient_name' => 'Corrected Fixture', 'reason' => 'Address correction', 'unit_price' => '1.00', 'collaboration_partner_id' => $j->id])->assertOk();
        $this->assertSame('Corrected Fixture', $o->address()->first()->recipient_name);
        $this->assertSame('28.00', (string) $o->items()->first()->unit_price);
        $wh = Warehouse::where('code', 'US-LA')->firstOrFail();
        $o->shipment()->create(['warehouse_id' => $wh->id, 'shipment_status' => 'pending']);
        $this->patchJson($base.'/order/'.$o->id, [...$this->row(), 'recipient_name' => 'Forbidden', 'reason' => 'After allocation'])->assertStatus(409);
        $this->assertSame('Corrected Fixture', $o->address()->first()->recipient_name);
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('b2b_wallet_entries', 0);
    }

    public function test_quote_change_and_csv_and_cross_partner_isolation(): void
    {
        $this->withoutVite();
        $u = $this->external();
        $cy = OrderCollaborationPartner::where('code', 'CHUNYI')->firstOrFail();
        $j = OrderCollaborationPartner::where('code', 'AMAZON_JENNY')->firstOrFail();
        $p = Product::create(['sku' => 'CY-V3-FIX', 'name' => 'Fixture', 'brand' => 'BYL', 'is_active' => true]);
        $r = $this->quote($cy->id, $p, $u);
        $other = Order::create(['internal_order_number' => 'JENNY-FIX', 'erp_order_id' => 'AJ12345-007', 'external_order_number' => 'JENNY-SECRET-0001', 'order_kind' => 'customer', 'source_type' => 'collaboration', 'collaboration_partner_id' => $j->id, 'order_date' => '2026-11-25', 'order_status' => 'shipped', 'currency' => 'USD']);
        // Defense in depth: accidental broad role does not broaden this external account.
        $role = Role::create(['key' => 'cy-test-broad', 'label' => 'Fixture broad']);
        foreach (['orders.view', 'accounting.view', 'analysis.view', 'b2b.partner.view', 'system.permissions.manage'] as $k) {
            $role->permissions()->firstOrCreate(['key' => $k], ['label' => $k]);
        }
        $u->roles()->attach($role);
        $this->actingAs($u->fresh());
        $base = '/orders/collaboration/cy';
        $this->get('/orders/collaboration')->assertForbidden();
        $this->get('/settings/users')->assertForbidden();
        $this->get($base.'/order/'.$other->id.'/edit')->assertNotFound();
        $this->get($base.'/order?partner_id='.$j->id)->assertOk()->assertInertia(fn (Assert $a) => $a->where('orders.total', 0)->where('shellNavigation', []));
        $row = $this->row('10376936035852902');
        $csv = implode(',', array_keys($row))."\n".implode(',', array_values($row))."\n";
        $file = fn () => UploadedFile::fake()->createWithContent('cy.csv', $csv);
        $preview = $this->post($base.'/import/preview', ['file' => $file(), 'format' => 'standard'], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('preview.0.unit_price', '28.00')->json();
        $old = DB::table('b2b_price_revisions')->where('id', $r)->first();
        $payload = json_decode($old->payload, true);
        $payload['rows'][0]['unit_price'] = '29.00';
        $new = DB::table('b2b_price_revisions')->insertGetId(['book_id' => $old->book_id, 'state' => 'published', 'payload' => json_encode($payload), 'submitted_by' => $u->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('b2b_price_books')->where('id', $old->book_id)->update(['published_revision_id' => $new]);
        $this->post($base.'/import/confirm', ['file' => $file(), 'format' => 'standard', 'token' => $preview['token'], 'confirmed' => '1'], ['Accept' => 'application/json'])->assertUnprocessable();
        $preview = $this->post($base.'/import/preview', ['file' => $file(), 'format' => 'standard'], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('preview.0.unit_price', '29.00')->json();
        $this->post($base.'/import/confirm', ['file' => $file(), 'format' => 'standard', 'token' => $preview['token'], 'confirmed' => '1'], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('created', 1);
        $export = $this->get($base.'/order/export?partner_id='.$j->id)->assertOk()->assertDownload('CY-orders.csv')->streamedContent();
        $this->assertStringNotContainsString('JENNY-SECRET', $export);
        $this->assertStringContainsString('10376936035852902', $export);
        $this->assertDatabaseCount('orders', 2);
    }

    public function test_chunyi_legacy_quote_entry_redirects_and_cannot_create_second_book(): void
    {
        $this->withoutVite();
        $cy = OrderCollaborationPartner::where('code', 'CHUNYI')->firstOrFail();
        $j = OrderCollaborationPartner::where('code', 'AMAZON_JENNY')->firstOrFail();
        $p = Product::create(['sku' => 'CY-V3-LEGACY-FIX', 'name' => 'Fixture', 'brand' => 'BYL', 'is_active' => true]);
        $admin = User::factory()->create(['is_active' => true]);
        $admin->roles()->attach(Role::firstOrCreate(['key' => 'super_admin'], ['label' => 'Super Admin']));
        $revision = $this->quote($cy->id, $p, $admin);
        $bookId = DB::table('b2b_price_revisions')->where('id', $revision)->value('book_id');

        $this->actingAs($admin)->get('/orders/collaboration/pricing?partner_id='.$cy->id)->assertRedirect('/b2b/dealers?book_id='.$bookId);
        $this->get('/b2b/dealers?book_id='.$bookId)->assertOk()->assertInertia(fn (Assert $a) => $a->where('dealerBookId', (int) $bookId));
        $this->getJson('/b2b/data/entities?kind=partner')->assertOk()->assertJsonMissing(['code' => 'CHUNYI']);
        $this->postJson('/b2b/data/books', ['kind' => 'partner', 'entity_id' => $cy->id])->assertUnprocessable();
        $this->postJson('/b2b/data/books', ['kind' => 'partner', 'entity_id' => $j->id])->assertCreated();
        $this->assertDatabaseMissing('b2b_price_books', ['kind' => 'partner', 'partner_id' => $cy->id]);
    }

    public function test_xlsx_and_amazon_files_use_dealer_price_and_preserve_item_identity(): void
    {
        $this->withoutVite();
        $u = $this->external();
        $cy = OrderCollaborationPartner::where('code', 'CHUNYI')->firstOrFail();
        $product = Product::create(['sku' => 'CY-V3-FIX', 'name' => 'Fixture', 'brand' => 'BYL', 'is_active' => true]);
        $this->quote($cy->id, $product, $u);
        $this->actingAs($u);
        $base = '/orders/collaboration/cy/import';
        $row = $this->row('10376936035852903');
        $w = new Spreadsheet;
        $s = $w->getActiveSheet();
        $s->fromArray(array_keys($row), null, 'A1');
        foreach (array_values($row) as $i => $value) {
            $s->setCellValueExplicit(Coordinate::stringFromColumnIndex($i + 1).'2', $value, DataType::TYPE_STRING);
        }
        $path = tempnam(sys_get_temp_dir(), 'cy-v3-xlsx');
        try {
            (new Xlsx($w))->save($path);
            $file = fn () => new UploadedFile($path, 'cy-fixture.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
            $preview = $this->post($base.'/preview', ['file' => $file(), 'format' => 'standard'], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('preview.0.unit_price', '28.00')->json();
            $this->post($base.'/confirm', ['file' => $file(), 'format' => 'standard', 'token' => $preview['token'], 'confirmed' => '1'], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('created', 1);
        } finally {
            $w->disconnectWorksheets();
            unlink($path);
        }
        $header = ['order-id', 'order-item-id', 'purchase-date', 'sku', 'quantity-to-ship', 'recipient-name', 'ship-address-1', 'ship-city', 'ship-country', 'ship-state', 'ship-postal-code', 'ship-phone-number', 'item-price'];
        $first = ['111-1234567-0123456', '00012345678901', '2026-12-01T12:00:00Z', 'CY-V3-FIX', '2', 'Fixture', '1 Test St', 'Boston', 'US', 'MA', '02108', '5550100', '99.00'];
        $second = $first;
        $second[1] = '00012345678902';
        $second[4] = '1';
        $txt = implode("\t", $header)."\n".implode("\t", $first)."\n".implode("\t", $second)."\n";
        $file = fn () => UploadedFile::fake()->createWithContent('amazon-fixture.txt', $txt);
        $preview = $this->post($base.'/preview', ['file' => $file(), 'format' => 'amazon_fbm'], ['Accept' => 'application/json'])->assertOk()->json();
        $this->assertSame([], $preview['errors']);
        $this->assertNotEmpty($preview['token']);
        $this->post($base.'/confirm', ['file' => $file(), 'format' => 'amazon_fbm', 'token' => $preview['token'], 'confirmed' => '1'], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('created', 1);
        $order = Order::where('external_order_number', '111-1234567-0123456')->firstOrFail();
        $this->assertSame('02108', $order->address->postal_code);
        $this->assertSame((int) $cy->id, (int) $order->collaboration_partner_id);
        $this->assertCount(2, $order->items);
        $this->assertSame(['00012345678901', '00012345678902'], $order->items->pluck('amazon_order_item_id')->all());
        $this->assertSame(['28.00', '28.00'], $order->items->pluck('unit_price')->all());
        $this->assertDatabaseHas('order_external_references', ['order_id' => $order->id, 'provider' => 'amazon_fbm']);
        $this->assertDatabaseCount('orders', 2);
    }

    public function test_inventory_only_projects_quoted_skus_and_authorized_warehouses(): void
    {
        $this->withoutVite();
        $user = $this->external();
        $cy = OrderCollaborationPartner::where('code', 'CHUNYI')->firstOrFail();
        $p = Product::create(['sku' => 'CY-STOCK-FIX', 'name' => 'Fixture stock', 'brand' => 'BYL', 'is_active' => true]);
        $other = Product::create(['sku' => 'OTHER-PRIVATE-SKU', 'name' => 'Unquoted', 'brand' => 'BYL', 'is_active' => true]);
        $revision = $this->quote($cy->id, $p, $user);
        $reader = \Mockery::mock(InventoryAvailabilityReader::class);
        $reader->shouldReceive('activeWarehouses')->andReturn([['id' => 1, 'code' => 'US-LA'], ['id' => 2, 'code' => 'US-NY'], ['id' => 3, 'code' => 'DE']]);
        $reader->shouldReceive('forProductIds')->with([(int) $p->id])->andReturn([$p->id => [
            ['warehouse_id' => 1, 'quantity_available' => 7, 'quantity_on_hand' => 20, 'quantity_reserved' => 13, 'can_auto_allocate' => true, 'stock_gate_reason' => null],
            ['warehouse_id' => 2, 'quantity_available' => 0, 'can_auto_allocate' => true, 'stock_gate_reason' => 'oms_sku_not_confirmed'],
            ['warehouse_id' => 3, 'quantity_available' => 999, 'can_auto_allocate' => true, 'stock_gate_reason' => null],
        ], $other->id => [['warehouse_id' => 1, 'quantity_available' => 999, 'can_auto_allocate' => true]]]);
        $this->app->instance(InventoryAvailabilityReader::class, $reader);
        $this->actingAs($user)->get('/orders/collaboration/cy/inventory?warehouse=DE&product_id='.$other->id)->assertOk()
            ->assertInertia(fn (Assert $a) => $a->component('Orders/ChunyiWorkspace')->where('tab', 'inventory')
                ->where('stockReport.quote_revision', $revision)->has('stockReport.rows', 1)
                ->has('stockReport.warehouses', 2)->where('stockReport.warehouses.0.code', 'US-NY')->where('stockReport.warehouses.1.code', 'US-LA')
                ->where('stockReport.rows.0.sku', $p->sku)->where('stockReport.rows.0.stock.US-NY', null)->where('stockReport.rows.0.stock.US-LA', 7)
                ->where('stockReport.rows.0.total', null)->missing('stockReport.rows.0.stock.DE')->missing('stockReport.rows.0.quantity_on_hand'));
        $this->get('/inventory')->assertForbidden();
        $this->actingAs(User::factory()->create(['is_active' => true]))->get('/orders/collaboration/cy/inventory')->assertForbidden();
    }

    public function test_owner_can_provision_cy_role_and_login_lands_on_intake(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['is_active' => true]);
        $admin->roles()->attach(Role::firstOrCreate(['key' => 'super_admin'], ['label' => 'Super Admin']));
        $this->actingAs($admin)->get('/settings/users/create')->assertOk()->assertInertia(fn (Assert $a) => $a->where('rolePresets.'.(count(RolePreset::cases()) - 1).'.value', 'chunyi_external'));
        $password = Str::random(24);
        $email = 'cy-fixture-'.Str::random(8).'@example.test';
        $this->post('/settings/users', ['name' => 'CY Fixture', 'email' => $email, 'password' => $password, 'password_confirmation' => $password, 'role' => 'chunyi_external'])->assertRedirect('/settings/users');
        $cy = User::where('email', $email)->firstOrFail();
        $this->assertSame(['chunyi_external'], $cy->roles()->pluck('key')->all());
        $this->assertFalse($cy->hasPermission('orders.view'));
        $this->assertTrue(Hash::check($password, $cy->password));
    }

    public function test_cy_login_lands_on_intake_even_with_other_intended_url(): void
    {
        $this->withoutVite();
        $cy = $this->external();
        $password = Str::random(24);
        $cy->update(['password' => Hash::make($password)]);
        $email = $cy->email;
        $response = $this->withSession(['url.intended' => '/settings/users'])->post('/login', ['email' => $email, 'password' => $password]);
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(url('/orders/collaboration/cy/import'), $response->headers->get('Location'));
        $this->get('/orders/collaboration/cy/import')->assertOk()->assertInertia(fn (Assert $a) => $a->where('tab', 'import')->where('external', true));
        $this->get('/orders/collaboration/cy')->assertRedirect('/orders/collaboration/cy/import');
        $this->get('/settings/users')->assertForbidden();
        $this->get('/inventory')->assertForbidden();
    }
}
