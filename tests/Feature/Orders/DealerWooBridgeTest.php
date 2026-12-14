<?php

namespace Tests\Feature\Orders;

use App\Models\Role;
use App\Models\User;
use App\Modules\Customers\Infrastructure\Models\Company;
use App\Modules\Logistics\Application\PendingAllocationEntryPolicy;
use App\Modules\Orders\Application\DealerWoo\DealerWooHttp;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Products\Infrastructure\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class DealerWooBridgeTest extends TestCase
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

    private function payload(int $id, string $sku): array
    {
        return ['id' => $id, 'number' => 'SHOP-'.$id, 'status' => 'processing', 'date_paid_gmt' => '2026-12-01T10:00:00', 'date_created_gmt' => '2026-12-01T09:00:00', 'date_modified_gmt' => '2026-12-01T10:00:00', 'currency' => 'EUR', 'refunds' => [],
            'shipping' => ['first_name' => 'Fixture', 'last_name' => 'Customer', 'address_1' => '1 Test St', 'city' => 'Boston', 'state' => 'MA', 'country' => 'US', 'postcode' => '02108'],
            'billing' => ['phone' => '5550100', 'email' => 'fixture@example.test'],
            'line_items' => [['id' => 123, 'sku' => $sku, 'quantity' => 2, 'price' => '99.99', 'product_id' => 345, 'name' => 'Fixture']]];
    }

    public function test_dealer_woo_read_only_connection_scope_proof_and_reference(): void
    {
        $this->withoutVite();
        $this->withoutMiddleware(ThrottleRequests::class);
        $p = Product::create(['sku' => 'WC-FIXTURE', 'name' => 'Fixture', 'brand' => 'BYL', 'is_active' => true]);
        [$cy,$cc] = $this->account('cy', $p, '28.00', [1, 2]);
        [$mt,$mc] = $this->account('mtzn', $p, '38.00', [1, 2, 3]);
        $admin = User::factory()->create(['is_active' => true]);
        $admin->roles()->attach(Role::firstOrCreate(['key' => 'super_admin'], ['label' => 'Super Admin']));
        $key = 'ck_'.str_repeat('a', 40);
        $secret = 'cs_'.str_repeat('b', 40);
        $base = '/orders/collaboration/mtzn/import/woo';
        $cyBase = '/orders/collaboration/cy/import/woo';
        $cfg = ['url' => 'https://mtzn.example.test', 'consumer_key' => $key, 'consumer_secret' => $secret, 'enabled' => true];
        $this->app->instance(DealerWooHttp::class, new class extends DealerWooHttp
        {
            protected function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        });
        Http::preventStrayRequests();
        $this->actingAs($cy)->postJson($base.'/configure', $cfg)->assertForbidden();
        $this->actingAs($mt);
        $this->postJson($base.'/sync')->assertUnprocessable();
        $this->actingAs($admin)->postJson($base.'/configure', array_replace($cfg, ['url' => 'http://mtzn.example.test']))->assertUnprocessable();
        $this->postJson($base.'/configure', array_replace($cfg, ['url' => 'https://beyourlover.com']))->assertUnprocessable();
        $res = $this->postJson($base.'/configure', $cfg)->assertOk()->assertExactJson(['configured' => true, 'enabled' => true, 'url' => $cfg['url']]);
        $connection = DB::table('dealer_woo_connections')->where('company_id', $mc->id)->firstOrFail();
        $this->assertNotSame($key, $connection->consumer_key_encrypted);
        $this->assertSame($secret, Crypt::decryptString($connection->consumer_secret_encrypted));
        $this->assertStringNotContainsString($secret, $res->getContent());
        $this->postJson($cyBase.'/configure', array_replace($cfg, ['url' => 'https://www.mtzn.example.test']))->assertUnprocessable();
        $this->postJson($cyBase.'/configure', array_replace($cfg, ['url' => 'https://cy.example.test']))->assertOk();
        $order = $this->payload(12345, $p->sku);
        $order['line_items'][] = ['id' => 124, 'sku' => 'UNRELATED-PRIVATE', 'quantity' => 5, 'price' => '12345.99', 'name' => 'Private other product'];
        $current = $order;
        Http::fake(function ($req) use (&$current, $order) {
            $this->assertSame('GET', $req->method());
            $this->assertContains(parse_url($req->url(), PHP_URL_HOST), ['mtzn.example.test', 'cy.example.test']);
            $this->assertStringContainsString('/wp-json/wc/v3/orders', $req->url());
            $this->assertTrue($req->hasHeader('Authorization'));
            if (str_contains($req->url(), 'include=')) {
                return Http::response([$current]);
            }

            return Http::response([$current, array_replace($order, ['id' => 12346, 'status' => 'cancelled']), array_replace($order, ['id' => 12347, 'date_paid_gmt' => null]), array_replace($order, ['id' => 12348, 'refunds' => [['id' => 1]]]), array_replace($order, ['id' => 12349, 'number' => 'PRIVATE-ORDER', 'line_items' => [['id' => 125, 'sku' => 'OTHER-PRIVATE', 'quantity' => 1]]])]);
        });
        $this->actingAs($cy)->getJson($base.'/list')->assertForbidden();
        $this->actingAs($mt)->getJson($cyBase.'/list')->assertForbidden();
        $this->get('/orders/collaboration/mtzn/import')->assertOk()->assertInertia(fn (Assert $a) => $a->where('wooConnection.configured', true)->where('canConfigureWoo', true)->missing('wooConnection.consumer_key_encrypted'));
        $this->getJson($base.'/list')->assertOk()->assertJsonCount(0, 'orders');
        $this->postJson($base.'/decision', ['id' => 12345, 'decision' => 'approve'])->assertNotFound();
        $this->postJson($base.'/sync')->assertOk()->assertJsonPath('matched', 1)->assertJsonPath('added', 1);
        $r = $this->getJson($base.'/list')->assertOk()->assertJsonCount(1, 'orders')->assertJsonPath('orders.0.status', 'pending')->assertJsonPath('orders.0.mixed', true)->assertJsonPath('orders.0.lines.0.sku', $p->sku)->assertJsonCount(1, 'orders.0.lines');
        $this->assertStringNotContainsString('PRIVATE', $r->getContent());
        $this->assertStringNotContainsString('UNRELATED', DB::table('dealer_woo_review_orders')->value('cooperation_lines'));
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_external_references', 0);
        $this->actingAs($cy)->postJson($base.'/decision', ['id' => 12345, 'decision' => 'approve'])->assertForbidden();
        $this->actingAs($admin)->postJson($base.'/decision', ['id' => 12345, 'decision' => 'approve'])->assertForbidden();
        $this->actingAs($mt)->postJson($base.'/decision', ['id' => 12345, 'decision' => 'reject'])->assertOk()->assertJsonPath('status', 'rejected');
        $this->postJson($base.'/sync')->assertOk()->assertJsonPath('added', 0);
        $this->getJson($base.'/list?status=rejected')->assertOk()->assertJsonPath('orders.0.status', 'rejected');
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseHas('dealer_woo_review_orders', ['connection_id' => $connection->id, 'remote_order_id' => 12345, 'status' => 'rejected', 'reviewed_by' => $mt->id]);
        $this->postJson('/orders/collaboration/mtzn/import/preview', ['rows' => [['external_order_number' => 'WC-MTZN-12345', 'sku' => $p->sku, 'quantity' => '1']]])->assertUnprocessable();
        $this->postJson($base.'/confirm', ['ids' => [12345], 'token' => 'old', 'confirmed' => true])->assertNotFound();
        $current['status'] = 'cancelled';
        $this->postJson($base.'/decision', ['id' => 12345, 'decision' => 'approve'])->assertUnprocessable();
        $current = $order;
        $current['line_items'][0]['sku'] = 'UNKNOWN';
        $this->postJson($base.'/decision', ['id' => 12345, 'decision' => 'approve'])->assertUnprocessable();
        $current = $order;
        $current['shipping']['country'] = 'BR';
        $this->postJson($base.'/decision', ['id' => 12345, 'decision' => 'approve'])->assertUnprocessable();
        $current = $order;
        $current['line_items'][0]['quantity'] = 3;
        $this->postJson($base.'/decision', ['id' => 12345, 'decision' => 'approve'])->assertUnprocessable();
        $current = $order;
        $book = DB::table('b2b_price_books')->where('company_id', $mc->id)->first();
        $revision = DB::table('b2b_price_revisions')->where('id', $book->published_revision_id)->first();
        $payload = json_decode($revision->payload, true, 512, JSON_THROW_ON_ERROR);
        $changed = $payload;
        $changed['rows'] = [];
        DB::table('b2b_price_revisions')->where('id', $revision->id)->update(['payload' => json_encode($changed)]);
        $this->postJson($base.'/decision', ['id' => 12345, 'decision' => 'approve'])->assertUnprocessable();
        $this->assertDatabaseCount('orders', 0);
        DB::table('b2b_price_revisions')->where('id', $revision->id)->update(['payload' => json_encode($payload)]);
        $this->postJson($base.'/decision', ['id' => 12345, 'decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
        $o = Order::where('erp_order_id', 'MTZN12345-007')->firstOrFail();
        $this->assertSame('WC-MTZN-12345', $o->external_order_number);
        $this->assertSame('38.00', (string) $o->items()->first()->unit_price);
        $this->assertSame(2, (int) $o->items()->first()->quantity);
        $this->assertDatabaseHas('order_external_references', ['order_id' => $o->id, 'provider' => 'dealer_woocommerce', 'connection_key' => 'dealer:'.$mc->id.':'.$connection->id, 'reference' => '12345']);
        $this->assertDatabaseMissing('order_external_references', ['order_id' => $o->id, 'provider' => 'woocommerce']);
        $this->assertSame(1, $o->items()->count());
        $this->assertSame('pending_allocation', $o->workflow_status);
        $this->assertTrue(app(PendingAllocationEntryPolicy::class)->allows($o));
        $this->getJson($base.'/list')->assertOk()->assertJsonPath('orders.0.status', 'approved');
        $this->postJson($base.'/decision', ['id' => 12345, 'decision' => 'approve'])->assertOk()->assertJsonPath('order_id', $o->id);
        $this->postJson($base.'/decision', ['id' => 12345, 'decision' => 'reject'])->assertConflict();
        $this->postJson($base.'/sync')->assertOk()->assertJsonPath('added', 0);
        $this->assertDatabaseCount('orders', 1);
        $this->actingAs($cy)->getJson($cyBase.'/list')->assertOk()->assertJsonCount(0, 'orders');
        $this->postJson($cyBase.'/sync')->assertOk()->assertJsonPath('added', 1);
        $this->postJson($cyBase.'/decision', ['id' => 12345, 'decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
        $cyOrder = Order::where('erp_order_id', 'CY12345-007')->firstOrFail();
        $this->assertSame('WC-CY-12345', $cyOrder->external_order_number);
        $this->assertSame('28.00', (string) $cyOrder->items()->first()->unit_price);
        $this->assertDatabaseCount('orders', 2);

    }

    public function test_private_dns_and_redirect_are_denied(): void
    {
        $this->withoutVite();
        $p = Product::create(['sku' => 'WOO-DNS-FIX', 'name' => 'Fixture', 'brand' => 'BYL', 'is_active' => true]);
        [$mt,$mc] = $this->account('mtzn', $p, '38.00', [1, 2, 3]);
        $admin = User::factory()->create(['is_active' => true]);
        $admin->roles()->attach(Role::firstOrCreate(['key' => 'super_admin'], ['label' => 'Super Admin']));
        $base = '/orders/collaboration/mtzn/import/woo';
        $this->actingAs($admin)->postJson($base.'/configure', ['url' => 'https://fixture.example.test', 'consumer_key' => 'ck_'.str_repeat('a', 40), 'consumer_secret' => 'cs_'.str_repeat('b', 40), 'enabled' => true])->assertOk();
        Http::fake();
        $this->app->instance(DealerWooHttp::class, new class extends DealerWooHttp
        {
            protected function resolve(string $host): array
            {
                return ['93.184.216.34', '127.0.0.1'];
            }
        });
        $this->actingAs($mt)->postJson($base.'/sync')->assertUnprocessable();
        Http::assertNothingSent();
        $this->app->instance(DealerWooHttp::class, new class extends DealerWooHttp
        {
            protected function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        });
        Http::fake(['*' => Http::response('', 302, ['Location' => 'https://127.0.0.1/'])]);
        $this->postJson($base.'/sync')->assertUnprocessable();
    }

    public function test_dealer_self_service_settings_and_minimal_connection_test(): void
    {
        $this->withoutVite();
        $this->withoutMiddleware(ThrottleRequests::class);
        $p = Product::create(['sku' => 'SETTINGS-FIXTURE', 'name' => 'Fixture', 'brand' => 'BYL', 'is_active' => true]);
        [$cy,$cc] = $this->account('cy', $p, '28.00', [1, 2]);
        [$mt,$mc] = $this->account('mtzn', $p, '38.00', [1, 2, 3]);
        $base = '/orders/collaboration/mtzn';
        $cyBase = '/orders/collaboration/cy';
        $cfg = ['url' => 'https://mtzn.example.test', 'consumer_key' => 'ck_'.str_repeat('a', 40), 'consumer_secret' => 'cs_'.str_repeat('b', 40), 'enabled' => false];
        $this->app->instance(DealerWooHttp::class, new class extends DealerWooHttp
        {
            protected function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        });
        Http::preventStrayRequests();
        $this->actingAs($cy)->get($base.'/settings')->assertForbidden();
        $this->postJson($base.'/settings/woo/test', $cfg)->assertForbidden();
        $this->postJson($base.'/import/woo/configure', $cfg)->assertForbidden();
        $this->actingAs($mt)->get($base.'/settings')->assertOk()->assertInertia(fn (Assert $a) => $a->component('Orders/DealerWooSettings')->where('workspace.key', 'mtzn')->where('wooConnection.configured', false));
        $this->postJson($base.'/settings/woo/test', array_replace($cfg, ['url' => 'https://erp.beyourlover.com']))->assertUnprocessable();
        $this->postJson($base.'/settings/woo/test', array_replace($cfg, ['consumer_secret' => null]))->assertUnprocessable();
        Http::assertNothingSent();
        $status = 200;
        Http::fake(function ($req) use (&$status) {
            $this->assertSame('GET', $req->method());
            $this->assertSame('mtzn.example.test', parse_url($req->url(), PHP_URL_HOST));
            parse_str(parse_url($req->url(), PHP_URL_QUERY), $query);
            $this->assertSame('id', $query['_fields']);
            $this->assertSame('1', (string) $query['per_page']);

            return $status === 200 ? Http::response([['id' => 1, 'billing' => ['email' => 'not-returned@example.test']]]) : Http::response(['message' => 'REMOTE_SECRET_SHOULD_NOT_APPEAR'], $status);
        });
        $r = $this->postJson($base.'/settings/woo/test', $cfg)->assertOk()->assertJsonPath('ok', true);
        $this->assertStringNotContainsString('not-returned', $r->getContent());
        $this->assertDatabaseCount('dealer_woo_connections', 0);
        $this->assertDatabaseCount('orders', 0);
        $this->postJson($base.'/import/woo/configure', $cfg)->assertOk()->assertJsonPath('enabled', false);
        $c = DB::table('dealer_woo_connections')->where('company_id', $mc->id)->firstOrFail();
        $this->assertNotSame($cfg['consumer_secret'], $c->consumer_secret_encrypted);
        $this->get($base.'/settings')->assertOk()->assertInertia(fn (Assert $a) => $a->where('wooConnection.configured', true)->where('wooConnection.enabled', false)->missing('wooConnection.consumer_key_encrypted'));
        $this->postJson($base.'/settings/woo/test', ['url' => $cfg['url']])->assertOk()->assertJsonPath('ok', true);
        $this->postJson($base.'/settings/woo/test', ['url' => 'https://another.example.test'])->assertUnprocessable();
        $this->postJson($base.'/import/woo/configure', array_replace($cfg, ['url' => 'https://another.example.test']))->assertUnprocessable();
        $this->actingAs($cy)->postJson($cyBase.'/settings/woo/test', array_replace($cfg, ['url' => 'https://www.mtzn.example.test']))->assertUnprocessable();
        $this->actingAs($mt)->postJson($base.'/import/woo/configure', ['url' => $cfg['url'], 'enabled' => true])->assertOk()->assertJsonPath('enabled', true);
        $this->assertSame($c->consumer_secret_encrypted, DB::table('dealer_woo_connections')->where('id', $c->id)->value('consumer_secret_encrypted'));
        $this->postJson($base.'/import/woo/configure', array_replace($cfg, ['consumer_key' => 'ck_'.str_repeat('c', 40), 'consumer_secret' => 'cs_'.str_repeat('d', 40)]))->assertOk()->assertJsonPath('enabled', false);
        $this->assertSame('cs_'.str_repeat('d', 40), Crypt::decryptString(DB::table('dealer_woo_connections')->where('id', $c->id)->value('consumer_secret_encrypted')));
        $status = 401;
        $r = $this->postJson($base.'/settings/woo/test', ['url' => $cfg['url']])->assertUnprocessable();
        $this->assertStringContainsString('API 认证', $r->json('errors.connection.0'));
        $this->assertStringNotContainsString('REMOTE_SECRET', $r->getContent());
        $this->assertDatabaseCount('dealer_woo_connections', 1);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_external_references', 0);
        $this->postJson($base.'/import/woo/sync')->assertUnprocessable();
        $this->get('/settings/users')->assertForbidden();
    }

    public function test_chunyi_lingxing_self_service_auth_and_isolation(): void
    {
        $this->withoutVite();
        $this->withoutMiddleware(ThrottleRequests::class);
        $p = Product::create(['sku' => 'LX-SETTINGS-FIXTURE', 'name' => 'Fixture', 'brand' => 'BYL', 'is_active' => true]);
        [$cy, $company] = $this->account('cy', $p, '38.00', [1, 2, 3]);
        [$mt] = $this->account('mtzn', $p, '38.00', [1, 2, 3]);
        $base = '/orders/collaboration/cy/settings';
        $configure = $base.'/lingxing/configure';
        $test = $base.'/lingxing/test';
        $cfg = ['app_id' => 'fixture-app-id', 'app_secret' => 'fixture-secret+&=', 'consent' => true];
        $status = true;
        Http::preventStrayRequests();
        Http::fake(function ($request) use (&$status, $cfg) {
            $this->assertSame('POST', $request->method());
            $this->assertSame($cfg['app_id'], $request['appId']);
            $this->assertStringNotContainsString($cfg['app_secret'], $request->url());
            if ($request->url() === 'https://openapi.lingxing.com/api/auth-server/oauth/access-token') {
                $this->assertSame($cfg['app_secret'], $request['appSecret']);
                return Http::response($status
                    ? ['code' => 200, 'data' => ['access_token' => 'fixture-token-1', 'refresh_token' => 'fixture-refresh-1', 'expires_in' => 7199]]
                    : ['code' => 2001002, 'msg' => 'DO_NOT_ECHO_REMOTE_SECRET']);
            }
            $this->assertSame('https://openapi.lingxing.com/api/auth-server/oauth/refresh', $request->url());
            $this->assertSame('fixture-refresh-1', $request['refreshToken']);

            return Http::response(['code' => '200', 'data' => ['access_token' => 'fixture-token-2', 'refresh_token' => 'fixture-refresh-2', 'expires_in' => '7199']]);
        });
        $this->actingAs($mt)->get($base)->assertForbidden();
        $this->postJson($configure, $cfg)->assertForbidden();
        $this->postJson($test)->assertForbidden();
        $this->get('/orders/collaboration/mtzn/settings')->assertOk()->assertInertia(fn (Assert $a) => $a->where('lingxingConnection', null));
        $this->actingAs($cy)->get($base)->assertOk()->assertInertia(fn (Assert $a) => $a->where('workspace.key', 'cy')->where('lingxingConnection.configured', false));
        $this->postJson($test)->assertUnprocessable();
        $this->postJson($configure, array_replace($cfg, ['consent' => false]))->assertUnprocessable();
        $this->postJson($configure, array_replace($cfg, ['app_secret' => '']))->assertUnprocessable();
        Http::assertNothingSent();
        $response = $this->postJson($configure, $cfg)->assertOk()->assertJsonPath('configured', true);
        $this->assertStringNotContainsString($cfg['app_secret'], $response->getContent());
        $this->assertStringNotContainsString('fixture-token', $response->getContent());
        $row = DB::table('dealer_lingxing_connections')->where('company_id', $company->id)->firstOrFail();
        $this->assertNotSame($cfg['app_id'], $row->app_id_encrypted);
        $this->assertSame($cfg['app_id'], Crypt::decryptString($row->app_id_encrypted));
        $this->assertSame($cfg['app_secret'], Crypt::decryptString($row->app_secret_encrypted));
        $this->assertSame('fixture-token-1', Crypt::decryptString($row->access_token_encrypted));
        $this->get($base)->assertOk()->assertInertia(fn (Assert $a) => $a->where('lingxingConnection.configured', true)->missing('lingxingConnection.app_secret_encrypted')->missing('lingxingConnection.access_token_encrypted'));
        $this->postJson($test)->assertOk();
        $row = DB::table('dealer_lingxing_connections')->where('company_id', $company->id)->firstOrFail();
        $this->assertSame('fixture-refresh-2', Crypt::decryptString($row->refresh_token_encrypted));
        $status = false;
        $failure = $this->postJson($configure, $cfg)->assertUnprocessable();
        $this->assertStringNotContainsString('DO_NOT_ECHO_REMOTE_SECRET', $failure->getContent());
        $this->assertSame($row->refresh_token_encrypted, DB::table('dealer_lingxing_connections')->where('id', $row->id)->value('refresh_token_encrypted'));
        $status = true;
        DB::table('dealer_lingxing_connections')->where('id', $row->id)->update(['expires_at' => now()->subSecond()]);
        $this->postJson($test)->assertOk();
        $this->assertDatabaseCount('dealer_lingxing_connections', 1);
        $this->assertDatabaseCount('dealer_woo_connections', 0);
        $this->assertDatabaseCount('orders', 0);
        Http::assertSentCount(4);
    }

}
