<?php

namespace Tests\Feature;

use App\Modules\Identity\Application\RolePreset;
use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Logistics\Application\FulfillmentPlanPreviewService;
use App\Modules\Orders\Application\Inbound\WooCommerceOrderNormalizer;
use App\Modules\Orders\Application\OrderManualFieldProtection;
use App\Modules\Orders\Application\OrderService;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Orders\Infrastructure\Models\OrderExternalReference;
use App\Modules\Products\Application\SkuAliasService;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductSkuReconciliation;
use App\Modules\Sync\Application\WooCompositeTrackingBindings;
use App\Modules\Sync\Infrastructure\Models\SyncRun;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class WooCommerceInboundTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.woocommerce.url' => 'https://shop.test',
            'services.woocommerce.consumer_key' => 'ck_test',
            'services.woocommerce.consumer_secret' => 'cs_test',
            'services.woocommerce.connection_key' => 'shop-a',
            'services.woocommerce.timeout' => 5,
        ]);
    }

    public function test_single_import_creates_canonical_order_and_reimport_is_idempotent(): void
    {
        $user = $this->userWith(['sync.view', 'sync.operate']);
        $product = Product::create([
            'woocommerce_product_id' => 5001, 'sku' => 'WOO-5001', 'name' => 'Canonical Widget', 'product_type' => 'simple',
        ]);
        Http::fakeSequence('https://shop.test/wp-json/wc/v3/orders/101')
            ->push($this->wooOrder(101, 'WC-101', 'processing', '19.95', 5001, 'WOO-5001'), 200)
            ->push($this->wooOrder(101, 'WC-101', 'processing', '21.50', 5001, 'WOO-5001', note: 'Updated'), 200);

        $this->actingAs($user)->post('/sync/woocommerce/single', ['woo_order_id' => 101])->assertSessionHasNoErrors();

        $order = Order::with(['address', 'items', 'externalReferences'])->firstOrFail();
        $this->assertSame('woocommerce', $order->source_type->value);
        $this->assertSame('customer', $order->order_kind->value);
        $this->assertSame('WC-101', $order->external_order_number);
        $this->assertSame('C101-007', $order->erp_order_id);
        $firstErpOrderId = $order->erp_order_id;
        $this->assertSame('EUR', $order->currency);
        $this->assertSame('DE', $order->address->country);
        $this->assertSame($product->id, $order->items->first()->product_id);
        $this->assertSame(100101, $order->items->first()->woocommerce_line_item_id);
        $this->assertSame('19.95', $order->items->first()->unit_price);
        $this->assertDatabaseHas('order_external_references', [
            'order_id' => $order->id, 'provider' => 'woocommerce', 'connection_key' => 'shop-a', 'reference' => '101', 'provider_modified_at' => '2026-08-27 01:05:03',
        ]);
        $this->assertDatabaseHas('audit_records', ['action' => 'order.inbound_created']);

        $this->actingAs($user)->post('/sync/woocommerce/single', ['woo_order_id' => 101])->assertSessionHasNoErrors();
        $this->assertSame(1, Order::count());
        $this->assertSame(1, OrderExternalReference::count());
        $order->refresh()->load('items');
        $this->assertSame('Updated', $order->order_note);
        $this->assertSame($firstErpOrderId, $order->erp_order_id);
        $this->assertSame(100101, $order->items->first()->woocommerce_line_item_id);
        $this->assertSame('21.50', $order->items->first()->unit_price);
        $this->assertDatabaseHas('audit_records', ['action' => 'order.inbound_updated']);
    }

    public function test_automatic_inbound_records_business_deltas_without_repeating_full_snapshots(): void
    {
        Product::create(['woocommerce_product_id' => 5001, 'sku' => 'WOO-5001', 'name' => 'Widget', 'product_type' => 'simple']);
        $normalizer = app(WooCommerceOrderNormalizer::class);
        $service = app(OrderService::class);
        $payload = $this->wooOrder(101, 'WC-101', 'processing', '19.95', 5001, 'WOO-5001');
        $service->upsertInbound($normalizer->normalize($payload, 'shop-a'), null);
        $service->upsertInbound($normalizer->normalize($payload, 'shop-a'), null);
        self::assertSame(0, DB::table('audit_records')->where('action', 'order.inbound_updated')->count());
        $changed = $this->wooOrder(101, 'WC-101', 'processing', '21.50', 5001, 'WOO-5001', note: 'Changed');
        $service->upsertInbound($normalizer->normalize($changed, 'shop-a'), null);
        $record = DB::table('audit_records')->where('action', 'order.inbound_updated')->sole();
        $after = json_decode($record->after, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('Changed', $after['order_note']);
        self::assertSame('21.50', $after['items'][0]['unit_price']);
        self::assertArrayNotHasKey('address', $after);
        $service->upsertInbound($normalizer->normalize($changed, 'shop-a'), null);
        self::assertSame(1, DB::table('audit_records')->where('action', 'order.inbound_updated')->count());
        $service->upsertInbound($normalizer->normalize($changed, 'shop-a'), $this->userWith(['sync.operate']));
        self::assertSame(2, DB::table('audit_records')->where('action', 'order.inbound_updated')->count());
    }

    public function test_reimport_preserves_legacy_identity_without_creating_a_duplicate(): void
    {
        $user = $this->userWith(['sync.operate']);
        Http::fakeSequence('https://shop.test/wp-json/wc/v3/orders/40618')
            ->push($this->wooOrder(40618, '40618'), 200)
            ->push($this->wooOrder(40618, '40618'), 200);
        $this->actingAs($user)->post('/sync/woocommerce/single', ['woo_order_id' => 40618])->assertSessionHasNoErrors();
        $order = Order::firstOrFail();
        $this->assertSame('C40618-007', $order->erp_order_id);
        $order->forceFill(['erp_order_id' => '007-0827-c40618'])->save();
        $this->actingAs($user)->post('/sync/woocommerce/single', ['woo_order_id' => 40618])->assertSessionHasNoErrors();
        $this->assertSame(1, Order::count());
        $this->assertSame('007-0827-c40618', $order->fresh()->erp_order_id);
    }

    public function test_empty_shipping_phone_falls_back_to_billing_phone(): void
    {
        $user = $this->userWith(['sync.operate']);
        $product = Product::create([
            'woocommerce_product_id' => 5003, 'sku' => 'WOO-5003', 'name' => 'Phone Fallback Widget', 'product_type' => 'simple',
        ]);
        $payload = $this->wooOrder(103, 'WC-103', 'processing', '19.95', 5003, 'WOO-5003');
        $payload['shipping']['phone'] = '';
        $payload['shipping']['email'] = '';
        $payload['shipping']['company'] = '';
        $payload['billing']['phone'] = '+49123456';
        $payload['billing']['email'] = 'ada.billing@example.test';
        $payload['billing']['company'] = 'Analytical Engines Ltd';
        Http::fake(['https://shop.test/wp-json/wc/v3/orders/103' => Http::response($payload, 200)]);

        $this->actingAs($user)->post('/sync/woocommerce/single', ['woo_order_id' => 103])->assertSessionHasNoErrors();

        $order = Order::with('address')->firstOrFail();
        $this->assertSame($product->id, $order->items()->firstOrFail()->product_id);
        $this->assertSame('+49123456', $order->address->phone);
        $this->assertSame('ada.billing@example.test', $order->address->email);
        $this->assertSame('Analytical Engines Ltd', $order->address->company);
    }

    public function test_verified_woo_recipient_tax_fields_fill_new_and_pending_domestic_orders_without_overwrite(): void
    {
        $user = $this->userWith(['sync.operate', 'logistics.view']);
        $this->withoutVite();
        $payload = $this->wooOrder(7101, '7101');
        $payload['shipping']['country'] = 'MX';
        $payload['billing'] = ['country' => 'MX', 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'billing_tax' => '001-SYNTHETIC-MX'];
        $payload['meta_data'] = [['key' => '_billing_tax', 'value' => '001-SYNTHETIC-MX']];
        $normalizer = app(WooCommerceOrderNormalizer::class);
        $this->assertSame('001-SYNTHETIC-MX', $normalizer->normalize($payload, 'shop-a')->address['recipient_customs_id']);
        $metaOnly = $payload;
        unset($metaOnly['billing']['billing_tax']);
        $this->assertSame('001-SYNTHETIC-MX', $normalizer->normalize($metaOnly, 'shop-a')->address['recipient_customs_id']);
        $conflict = $payload;
        $conflict['meta_data'][0]['value'] = 'DIFFERENT';
        $this->assertArrayNotHasKey('recipient_customs_id', $normalizer->normalize($conflict, 'shop-a')->address);
        $different = $payload;
        $different['billing']['country'] = 'US';
        $this->assertArrayNotHasKey('recipient_customs_id', $normalizer->normalize($different, 'shop-a')->address);
        $different = $payload;
        $different['billing']['first_name'] = 'Other';
        $this->assertArrayNotHasKey('recipient_customs_id', $normalizer->normalize($different, 'shop-a')->address);
        $empty = $payload;
        $empty['billing']['billing_tax'] = '';
        $empty['meta_data'] = [];
        Http::fakeSequence('https://shop.test/wp-json/wc/v3/orders/7101')->push($empty)->push($payload)->push($empty)->push($conflict);
        $this->actingAs($user)->post('/sync/woocommerce/single', ['woo_order_id' => 7101])->assertSessionHasNoErrors();
        $order = Order::firstOrFail();
        $this->assertNull($order->address->recipient_customs_id);
        $factory = Warehouse::query()->where('code', 'FACTORY')->firstOrFail();
        $order->shipment()->create(['warehouse_id' => $factory->id, 'shipment_status' => 'pending', 'warehouse_selection_source' => 'manual', 'carrier' => '4PX', 'service' => 'SD经济挂号-带电', 'carrier_selection_source' => 'manual']);
        $this->actingAs($user)->post('/sync/woocommerce/single', ['woo_order_id' => 7101])->assertSessionHasNoErrors();
        $this->assertSame('001-SYNTHETIC-MX', $order->fresh()->address->recipient_customs_id);
        $this->assertNotSame('001-SYNTHETIC-MX', $order->fresh()->address->getRawOriginal('recipient_customs_id'));
        $this->get('/logistics/china?view=review')->assertOk()->assertInertia(fn ($page) => $page->where('rows.data.0.recipient_customs_id', '001-SYNTHETIC-MX'));
        $this->actingAs($user)->post('/sync/woocommerce/single', ['woo_order_id' => 7101])->assertSessionHasNoErrors();
        $this->actingAs($user)->post('/sync/woocommerce/single', ['woo_order_id' => 7101])->assertSessionHasNoErrors();
        $this->assertSame('001-SYNTHETIC-MX', $order->fresh()->address->recipient_customs_id);
        $new = $payload;
        $new['id'] = 7102;
        $new['number'] = '7102';
        $created = app(OrderService::class)->upsertInbound($normalizer->normalize($new, 'shop-a'), $user)['order'];
        $this->assertSame('001-SYNTHETIC-MX', $created->address->recipient_customs_id);
    }

    public function test_single_import_preserves_long_woo_address_line_2_snapshot(): void
    {
        $user = $this->userWith(['sync.operate']);
        $product = Product::create([
            'woocommerce_product_id' => 5002, 'sku' => 'WOO-5002', 'name' => 'Long Address Widget', 'product_type' => 'simple',
        ]);
        $addressLine2 = str_repeat('A', 300);
        $payload = $this->wooOrder(102, 'WC-102', 'processing', '19.95', 5002, 'WOO-5002');
        $payload['shipping']['address_2'] = $addressLine2;
        Http::fake(['https://shop.test/wp-json/wc/v3/orders/102' => Http::response($payload, 200)]);

        $this->actingAs($user)->post('/sync/woocommerce/single', ['woo_order_id' => 102])->assertSessionHasNoErrors();

        $order = Order::with('address')->firstOrFail();
        $this->assertSame($product->id, $order->items()->firstOrFail()->product_id);
        $this->assertSame(300, strlen((string) $order->address->address_line_2));
        $this->assertSame($addressLine2, $order->address->address_line_2);
    }

    public function test_unmatched_woo_product_does_not_create_product_master_record(): void
    {
        $user = $this->userWith(['sync.operate']);
        Http::fake(['https://shop.test/wp-json/wc/v3/orders/202' => Http::response(
            $this->wooOrder(202, 'WC-202', 'processing', '9.00', 999999, 'UNKNOWN-SKU'), 200
        )]);

        $this->actingAs($user)->post('/sync/woocommerce/single', ['woo_order_id' => 202])->assertSessionHasNoErrors();
        $this->assertSame(0, Product::count());
        $item = Order::firstOrFail()->items()->firstOrFail();
        $this->assertNull($item->product_id);
        $this->assertSame('UNKNOWN-SKU', $item->sku);
    }

    public function test_same_provider_reference_can_exist_on_two_connection_keys(): void
    {
        $user = $this->userWith(['sync.operate']);
        Http::fakeSequence('https://shop.test/wp-json/wc/v3/orders/303')
            ->push($this->wooOrder(303, '303'), 200)
            ->push($this->wooOrder(303, '1303'), 200);
        $this->actingAs($user)->post('/sync/woocommerce/single', ['woo_order_id' => 303])->assertSessionHasNoErrors();

        config(['services.woocommerce.connection_key' => 'shop-b']);
        $this->actingAs($user)->post('/sync/woocommerce/single', ['woo_order_id' => 303])->assertSessionHasNoErrors();

        $this->assertSame(2, Order::count());
        $this->assertSame(2, OrderExternalReference::where('reference', '303')->count());
        $erpIds = Order::query()->orderBy('id')->pluck('erp_order_id')->all();
        $this->assertSame(['C303-007', 'C1303-007'], $erpIds);
        $this->assertCount(2, array_unique($erpIds));
        $this->assertDatabaseHas('order_external_references', ['provider' => 'woocommerce', 'connection_key' => 'shop-a', 'reference' => '303']);
        $this->assertDatabaseHas('order_external_references', ['provider' => 'woocommerce', 'connection_key' => 'shop-b', 'reference' => '303']);
    }

    public function test_manual_sync_imports_only_today_from_midnight_without_cursor(): void
    {
        CarbonImmutable::setTestNow('2026-08-27T15:30:00+00:00');
        try {
            $user = $this->userWith(['sync.operate']);
            Http::fake(function (Request $request) {
                if (str_contains($request->url(), '/orders?')) {
                    $valid = $this->wooOrder(405, 'WC-405');
                    $shell = $this->wooOrder(406, 'WC-406');
                    $shell['created_via'] = 'admin';
                    $shell['line_items'] = [];

                    return Http::response([$valid, $shell], 200, ['X-WP-TotalPages' => '1']);
                }

                return Http::response([], 404);
            });

            $response = $this->actingAs($user)->post('/sync/woocommerce/incremental');
            $response->assertSessionHasNoErrors();
            $response->assertSessionHas('woocommerce_import_summary', fn (array $summary): bool => $summary['seen'] === 2
                && $summary['created'] === 1
                && $summary['updated'] === 0
                && $summary['skipped'] === 1
                && $summary['failed'] === 0
            );
            $this->assertSame(1, Order::count());
            $this->assertTrue(OrderExternalReference::where('reference', '405')->exists());
            $this->assertFalse(OrderExternalReference::where('reference', '406')->exists());

            $run = SyncRun::query()->where('run_type', 'woocommerce_order_manual_today')->firstOrFail();
            $this->assertSame($user->id, $run->initiated_by);
            $this->assertSame('partial', $run->status->value);
            $this->assertSame(2, $run->requested_items);
            $this->assertSame(1, $run->succeeded_items);
            $this->assertSame(1, $run->skipped_items);
            $this->assertSame(0, $run->failed_items);
            $this->assertSame('orders', $run->context['domain']);
            $this->assertSame('manual_today', $run->context['mode']);
            $this->assertCount(2, $run->items()->get());

            Http::assertSent(function (Request $request): bool {
                if (! str_contains($request->url(), '/orders?')) {
                    return false;
                }
                $query = [];
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

                return ($query['after'] ?? null) === '2026-08-27T00:00:00+00:00'
                    && ($query['before'] ?? null) === '2026-08-27T15:30:00+00:00'
                    && ($query['status'] ?? null) === 'any'
                    && ($query['orderby'] ?? null) === 'date'
                    && ($query['order'] ?? null) === 'asc'
                    && ($query['per_page'] ?? null) === '100'
                    && ! array_key_exists('modified_after', $query);
            });
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_historical_import_paginates_explicit_date_range(): void
    {
        $user = $this->userWith(['sync.operate']);
        Http::fake(function (Request $request) {
            $query = [];
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $page = (int) ($query['page'] ?? 1);

            return Http::response(
                [$this->wooOrder($page === 1 ? 501 : 502, $page === 1 ? 'WC-501' : 'WC-502')],
                200,
                ['X-WP-TotalPages' => '2'],
            );
        });

        $this->actingAs($user)->post('/sync/woocommerce/historical', ['from' => '2026-08-01', 'to' => '2026-08-27'])->assertSessionHasNoErrors();
        $this->assertSame(2, Order::count());
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'after=') && str_contains($request->url(), 'before=') && str_contains($request->url(), 'page=2'));
    }

    // ── Finding 4: Woo inbound M1.2 SKU resolver integration ─────────────────

    public function test_woo_inbound_alias_sku_stores_canonical_product_id_and_sku(): void
    {
        $user = $this->userWith(['sync.operate']);

        $product = Product::create([
            'source_type' => 'manual', 'woocommerce_product_id' => null,
            'sku' => 'VM467A', 'name' => 'Canonical Product', 'product_type' => 'simple',
        ]);
        $aliasService = app(SkuAliasService::class);
        $aliasService->createAlias($product->id, 'VM467A DARK GREEN');

        // Woo order with no woocommerce_product_id (=0) but SKU = alias
        Http::fake(['https://shop.test/wp-json/wc/v3/orders/601' => Http::response(
            $this->wooOrder(601, 'WC-601', 'processing', '19.00', 0, 'VM467A DARK GREEN'), 200
        )]);

        $this->actingAs($user)->post('/sync/woocommerce/single', ['woo_order_id' => 601])->assertSessionHasNoErrors();

        $item = Order::firstOrFail()->items()->firstOrFail();
        $this->assertSame($product->id, $item->product_id, 'must store canonical product_id');
        $this->assertSame('VM467A', $item->sku, 'must store canonical sku, not alias');
    }

    public function test_woo_inbound_unknown_sku_stays_unresolved_and_creates_reconciliation_with_reference(): void
    {
        $user = $this->userWith(['sync.operate']);

        Http::fake(['https://shop.test/wp-json/wc/v3/orders/602' => Http::response(
            $this->wooOrder(602, 'WC-602', 'processing', '9.00', 0, 'BRAND-NEW-UNKNOWN'), 200
        )]);

        $this->actingAs($user)->post('/sync/woocommerce/single', ['woo_order_id' => 602])->assertSessionHasNoErrors();

        $item = Order::firstOrFail()->items()->firstOrFail();
        $this->assertNull($item->product_id, 'product_id must remain null for unresolved');
        $this->assertSame('BRAND-NEW-UNKNOWN', $item->sku, 'raw sku preserved');

        $reconciliation = ProductSkuReconciliation::where('raw_sku', 'BRAND-NEW-UNKNOWN')->first();
        $this->assertNotNull($reconciliation, 'reconciliation observation must be created');
        $this->assertSame('open', $reconciliation->status);
        $this->assertSame('woocommerce_order', $reconciliation->last_source_type);
        $this->assertStringContainsString('602', (string) $reconciliation->last_source_reference);
    }

    public function test_woo_inbound_strong_product_id_takes_precedence_over_alias_sku(): void
    {
        $user = $this->userWith(['sync.operate']);

        // Product with Woo Product ID 5001 and canonical SKU CANON-5001
        $product = Product::create([
            'source_type' => 'woocommerce', 'woocommerce_product_id' => 5001,
            'sku' => 'CANON-5001', 'name' => 'Strong Identity Product', 'product_type' => 'simple',
        ]);

        // Another product that has 'ALIAS-SKU' as an alias
        $otherProduct = Product::create([
            'source_type' => 'manual', 'woocommerce_product_id' => null,
            'sku' => 'OTHER-PRODUCT', 'name' => 'Other Product', 'product_type' => 'simple',
        ]);
        $aliasService = app(SkuAliasService::class);
        $aliasService->createAlias($otherProduct->id, 'ALIAS-SKU');

        // Woo order with strong product_id=5001 but line item SKU = ALIAS-SKU (an alias for other product)
        Http::fake(['https://shop.test/wp-json/wc/v3/orders/603' => Http::response(
            $this->wooOrder(603, 'WC-603', 'processing', '15.00', 5001, 'ALIAS-SKU'), 200
        )]);

        $this->actingAs($user)->post('/sync/woocommerce/single', ['woo_order_id' => 603])->assertSessionHasNoErrors();

        $item = Order::firstOrFail()->items()->firstOrFail();
        $this->assertSame($product->id, $item->product_id, 'strong Woo product_id must win');
        $this->assertSame('CANON-5001', $item->sku, 'canonical sku of strong-identity product must be used');
    }

    public function test_inbound_page_and_connection_probe_are_operator_accessible(): void
    {
        $user = $this->userWith(['sync.view', 'sync.operate']);
        $this->actingAs($user)->get('/sync/woocommerce')->assertOk()->assertInertia(fn ($page) => $page
            ->component('Sync/WooCommerceInbound')
            ->where('connection.configured', true)
            ->where('connection.connection_key', 'shop-a'));

        Http::fake(['https://shop.test/wp-json/wc/v3/orders*' => Http::response([], 200)]);
        $this->actingAs($user)->post('/sync/woocommerce/probe')->assertSessionHas('success');
        Http::assertSent(fn (Request $request) => str_starts_with((string) $request->header('User-Agent')[0], 'Mozilla/5.0')
            && str_contains((string) $request->header('User-Agent')[0], 'BYL-ERP-WooCommerce-Inbound/1.0'));
    }

    private function wooOrder(
        int $id,
        string $number,
        string $status = 'processing',
        string $price = '12.34',
        int $productId = 0,
        string $sku = '',
        ?string $note = null,
    ): array {
        return [
            'id' => $id,
            'number' => $number,
            'status' => $status,
            'currency' => 'EUR',
            'date_created_gmt' => '2026-08-27T01:02:03',
            'date_modified_gmt' => '2026-08-27T01:05:03',
            'customer_note' => $note ?? '',
            'shipping' => [
                'first_name' => 'Ada', 'last_name' => 'Lovelace', 'company' => '',
                'address_1' => '1 Test Str', 'address_2' => '', 'city' => 'Berlin', 'state' => 'BE', 'postcode' => '10115', 'country' => 'DE',
            ],
            'billing' => ['phone' => '+49123456'],
            'line_items' => [[
                'id' => 100000 + $id,
                'name' => 'Imported Product', 'product_id' => $productId, 'variation_id' => 0,
                'sku' => $sku, 'quantity' => 1, 'price' => $price, 'total' => $price,
            ]],
        ];
    }

    public function test_operations_preset_can_import_today_but_cannot_probe_or_import_historical_orders(): void
    {
        $role = Role::create(['key' => RolePreset::Operations->roleKey(), 'label' => '运营']);
        foreach (['sync.view', 'orders.view'] as $key) {
            $role->permissions()->firstOrCreate(['key' => $key], ['label' => $key]);
        }
        $user = User::factory()->create(['permission_mode' => 'role']);
        $user->roles()->attach($role);
        Http::fake(['https://shop.test/wp-json/wc/v3/orders*' => Http::response([], 200, ['X-WP-TotalPages' => '1'])]);

        $this->actingAs($user)->get('/sync/woocommerce')->assertOk()->assertInertia(fn ($page) => $page
            ->component('Sync/WooCommerceInbound')
            ->where('canImportToday', true)->etc()
        );
        $this->actingAs($user)->post('/sync/woocommerce/incremental')->assertSessionHas('success');
        $this->assertDatabaseHas('sync_runs', ['run_type' => 'woocommerce_order_manual_today', 'initiated_by' => $user->id]);
        $this->actingAs($user)->post('/sync/woocommerce/probe')->assertForbidden();
        $this->actingAs($user)->post('/sync/woocommerce/historical', ['from' => '2026-10-01', 'to' => '2026-10-02'])->assertForbidden();
        $this->assertFalse($user->can('sync.operate'));
    }

    public function test_view_only_and_custom_permission_users_cannot_import_today_or_reconcile(): void
    {
        $viewer = $this->userWith(['sync.view', 'orders.view']);
        $this->actingAs($viewer)->post('/sync/woocommerce/incremental')->assertForbidden();
        $this->actingAs($viewer)->getJson('/sync/woocommerce/reconcile-today')->assertForbidden();
        $role = Role::create(['key' => RolePreset::Operations->roleKey(), 'label' => '运营']);
        foreach (['sync.view', 'orders.view'] as $key) {
            $role->permissions()->firstOrCreate(['key' => $key], ['label' => $key]);
        }
        $custom = User::factory()->create(['permission_mode' => 'custom']);
        $custom->roles()->attach($role);
        $this->actingAs($custom)->post('/sync/woocommerce/incremental')->assertForbidden();
    }

    public function test_reconcile_today_reads_woo_source_without_writing_orders_or_checkpoints(): void
    {
        $user = $this->userWith(['sync.view', 'sync.operate']);
        $start = now('UTC')->startOfDay()->toIso8601String();
        $source = [
            ['id' => 98211, 'created_via' => 'checkout', 'line_items' => [['id' => 1]]],
            ['id' => 98212, 'created_via' => 'checkout', 'line_items' => [['id' => 2]]],
            ['id' => 98213, 'created_via' => 'admin', 'line_items' => []],
        ];
        Http::fake(function (Request $request) use ($source, $start) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $this->assertSame($start, $query['after']);
            $this->assertArrayNotHasKey('modified_after', $query);

            return Http::response($source, 200, ['X-WP-TotalPages' => '1']);
        });

        $this->actingAs($user)->getJson('/sync/woocommerce/reconcile-today')->assertOk()
            ->assertJsonPath('status', 'complete')
            ->assertJsonPath('source_count', 2)
            ->assertJsonPath('excluded_count', 1)
            ->assertJsonPath('unimported_count', 2);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('sync_runs', 0);
    }

    public function test_spanish_state_code_is_expanded_but_city_and_postcode_are_preserved(): void
    {
        $user = $this->userWith(['sync.operate']);
        Product::create(['woocommerce_product_id' => 7093, 'sku' => 'ES-ADDRESS', 'name' => 'Widget', 'product_type' => 'simple']);
        $payload = $this->wooOrder(7093, 'WC-7093', 'processing', '19.95', 7093, 'ES-ADDRESS');
        $payload['shipping'] = array_replace($payload['shipping'], [
            'country' => 'ES', 'state' => 'B', 'city' => 'Vic', 'postcode' => '08500',
        ]);
        Http::fake(['https://shop.test/wp-json/wc/v3/orders/7093' => Http::response($payload)]);
        $this->actingAs($user)->post('/sync/woocommerce/single', ['woo_order_id' => 7093])->assertSessionHasNoErrors();
        $address = Order::with('address')->firstOrFail()->address;
        self::assertSame('ES', $address->country);
        self::assertSame('Barcelona', $address->getRawOriginal('province_state'));
        self::assertSame('Vic', $address->city);
        self::assertSame('08500', $address->postal_code);

        // Query update simulates an old row without invoking the new model writer.
        $address->newQuery()->whereKey($address->id)->update(['province_state' => 'B']);
        $plan = hash('sha256', json_encode([[(int) $address->order_id, (int) $address->id, 'ES', 'B', 'Barcelona']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $this->artisan('orders:preview-province-normalization', ['--order-id' => (string) $address->order_id])
            ->expectsOutput('{"mode":"read_only","scanned":1,"recognized":1,"manual_protected":0,"allocated_or_shipment":0,"eligible":1,"eligible_by_country":{"ES":1},"plan_sha256":"'.$plan.'"}')
            ->assertExitCode(0);
        self::assertSame('B', $address->fresh()->getRawOriginal('province_state'));
        $this->artisan('orders:preview-province-normalization', ['--order-id' => (string) $address->order_id, '--apply' => true, '--expect-plan' => str_repeat('0', 64)])
            ->assertExitCode(1);
        self::assertSame('B', $address->fresh()->getRawOriginal('province_state'));
        $this->artisan('orders:preview-province-normalization', ['--order-id' => (string) $address->order_id, '--apply' => true, '--expect-plan' => $plan])
            ->assertExitCode(0);
        self::assertSame('Barcelona', $address->fresh()->getRawOriginal('province_state'));
        self::assertSame('Vic', $address->fresh()->city);
        self::assertSame('08500', $address->fresh()->postal_code);
        $this->assertDatabaseHas('audit_records', ['entity_id' => (string) $address->order_id, 'action' => 'order.province_normalized']);
        $this->artisan('orders:preview-province-normalization', ['--order-id' => (string) $address->order_id, '--apply' => true, '--expect-plan' => $plan])
            ->assertExitCode(1);
        // Existing manual override and shipment must each keep the legacy row untouched.
        $address->newQuery()->whereKey($address->id)->update(['province_state' => 'B']);
        $order = Order::findOrFail($address->order_id);
        app(OrderManualFieldProtection::class)->protect($order, ['address.province_state'], $user);
        $this->artisan('orders:preview-province-normalization', ['--order-id' => (string) $order->id, '--apply' => true, '--expect-plan' => $plan])->assertExitCode(1);
        self::assertSame('B', $address->fresh()->getRawOriginal('province_state'));
        DB::table('order_manual_field_overrides')->where('order_id', $order->id)->delete();
        $order->shipment()->create(['shipment_status' => 'pending', 'warehouse_id' => Warehouse::query()->firstOrFail()->id]);
        $this->artisan('orders:preview-province-normalization', ['--order-id' => (string) $order->id, '--apply' => true, '--expect-plan' => $plan])->assertExitCode(1);
        self::assertSame('B', $address->fresh()->getRawOriginal('province_state'));
    }

    public function test_manual_erp_address_fields_win_over_repeated_woo_sync_and_unprotected_fields_can_update(): void
    {
        $user = $this->userWith(['sync.operate']);
        $product = Product::create(['woocommerce_product_id' => 7091, 'sku' => 'MANUAL-WINS', 'name' => 'Widget', 'product_type' => 'simple']);
        $first = $this->wooOrder(7091, 'WC-7091', 'processing', '19.95', 7091, 'MANUAL-WINS');
        $later = $this->wooOrder(7091, 'WC-7091', 'processing', '24.95', 7091, 'MANUAL-WINS');
        $later['shipping']['city'] = 'Woo Changed City';
        $later['shipping']['address_1'] = 'Woo Changed Street';
        $later['shipping']['state'] = 'HH';
        Http::fakeSequence('https://shop.test/wp-json/wc/v3/orders/7091')->push($first)->push($later);
        $this->actingAs($user)->post('/sync/woocommerce/single', ['woo_order_id' => 7091])->assertSessionHasNoErrors();
        $order = Order::with(['items', 'address'])->firstOrFail();
        $itemId = $order->items->first()->id;
        app(OrderService::class)->update(
            $order, ['city' => 'ERP Manual City', 'address_line_1' => 'ERP Manual Street'], null, $user
        );
        $this->actingAs($user)->post('/sync/woocommerce/single', ['woo_order_id' => 7091])->assertSessionHasNoErrors();
        $order->refresh()->load('items', 'address');
        self::assertSame('ERP Manual City', $order->address->city);
        self::assertSame('ERP Manual Street', $order->address->address_line_1);
        self::assertSame('Hamburg', $order->address->province_state);
        self::assertSame($itemId, $order->items->first()->id);
        self::assertSame('24.95', $order->items->first()->unit_price);
        $this->assertDatabaseHas('order_manual_field_overrides', ['order_id' => $order->id, 'field_key' => 'address.city']);
        $this->assertDatabaseHas('order_manual_field_overrides', ['order_id' => $order->id, 'field_key' => 'address.address_line_1']);
    }

    public function test_legacy_audited_manual_changes_are_protected_without_new_lock_rows(): void
    {
        $user = $this->userWith(['sync.operate']);
        Product::create(['woocommerce_product_id' => 7092, 'sku' => 'LEGACY-AUDIT', 'name' => 'Widget', 'product_type' => 'simple']);
        $first = $this->wooOrder(7092, 'WC-7092', 'processing', '19.95', 7092, 'LEGACY-AUDIT');
        $later = $first;
        $later['shipping']['city'] = 'Woo New City';
        Http::fakeSequence('https://shop.test/wp-json/wc/v3/orders/7092')->push($first)->push($later);
        $this->actingAs($user)->post('/sync/woocommerce/single', ['woo_order_id' => 7092])->assertSessionHasNoErrors();
        $order = Order::firstOrFail();
        app(OrderService::class)->update($order, ['city' => 'Legacy ERP City'], null, $user);
        DB::table('order_manual_field_overrides')->where('order_id', $order->id)->delete();
        $this->actingAs($user)->post('/sync/woocommerce/single', ['woo_order_id' => 7092])->assertSessionHasNoErrors();
        self::assertSame('Legacy ERP City', $order->fresh('address')->address->city);
    }

    public function test_manual_erp_item_edit_wins_and_stable_line_id_survives_woo_sync(): void
    {
        $user = $this->userWith(['sync.operate']);
        Product::create(['woocommerce_product_id' => 7093, 'sku' => 'WOO-SOURCE', 'name' => 'Source', 'product_type' => 'simple']);
        $other = Product::create(['sku' => 'ERP-ACTUAL', 'name' => 'Local Actual', 'product_type' => 'simple']);
        Http::fakeSequence('https://shop.test/wp-json/wc/v3/orders/7093')
            ->push($this->wooOrder(7093, 'WC-7093', 'processing', '20.00', 7093, 'WOO-SOURCE'))
            ->push($this->wooOrder(7093, 'WC-7093', 'processing', '30.00', 7093, 'WOO-SOURCE'));
        $this->actingAs($user)->post('/sync/woocommerce/single', ['woo_order_id' => 7093])->assertSessionHasNoErrors();
        $order = Order::firstOrFail();
        $item = $order->items()->firstOrFail();
        app(OrderService::class)->update($order, [], [[
            'id' => $item->id, 'product_id' => $other->id, 'quantity' => 1, 'unit_price' => '22.00',
        ]], $user);
        $this->actingAs($user)->post('/sync/woocommerce/single', ['woo_order_id' => 7093])->assertSessionHasNoErrors();
        $item->refresh();
        self::assertSame('ERP-ACTUAL', $item->sku);
        self::assertSame($other->id, $item->product_id);
        self::assertSame('22.00', $item->unit_price);
        $this->assertDatabaseHas('order_manual_field_overrides', ['order_id' => $order->id, 'field_key' => 'items']);
    }

    public function test_allocated_gift_sku_and_line_id_cannot_be_reset_by_woo_sync(): void
    {
        $user = $this->userWith(['sync.operate']);
        $source = Product::create(['woocommerce_product_id' => 7094, 'sku' => 'gift', 'name' => 'Gift', 'product_type' => 'simple']);
        $gift = Product::create(['sku' => 'VX610A', 'name' => 'Actual factory gift', 'product_type' => 'simple']);
        Http::fakeSequence('https://shop.test/wp-json/wc/v3/orders/7094')
            ->push($this->wooOrder(7094, 'WC-7094', 'processing', '0.00', 7094, 'gift'))
            ->push($this->wooOrder(7094, 'WC-7094', 'processing', '0.00', 7094, 'gift'));
        $this->actingAs($user)->post('/sync/woocommerce/single', ['woo_order_id' => 7094])->assertSessionHasNoErrors();
        $order = Order::firstOrFail();
        $item = $order->items()->firstOrFail();
        $item->forceFill(['source_sku' => 'gift', 'source_product_id' => $source->id,
            'sku' => 'VX610A', 'product_id' => $gift->id, 'resolved_fulfillment_sku' => 'VX610A'])->save();
        $order->fulfillmentAllocation()->create(['status' => 'submitted', 'decision_source' => 'manual', 'plan_snapshot' => ['segments' => []]]);
        $this->actingAs($user)->post('/sync/woocommerce/single', ['woo_order_id' => 7094])->assertSessionHasNoErrors();
        $saved = $order->items()->firstOrFail();
        self::assertSame($item->id, $saved->id);
        self::assertSame('VX610A', $saved->sku);
        self::assertSame($gift->id, $saved->product_id);
        self::assertSame('gift', $saved->source_sku);
        self::assertSame($source->id, $saved->source_product_id);
    }

    public function test_composite_sku_resolves_each_component_and_reimport_preserves_ids_and_revenue(): void
    {
        $user = $this->userWith(['sync.operate']);
        Product::create(['woocommerce_product_id' => 8800, 'sku' => 'M1 & N1', 'name' => 'Bundle', 'product_type' => 'simple']);
        $ids = [];
        foreach (['M1', 'N1', 'A1'] as $sku) {
            $ids[] = Product::create(['sku' => $sku, 'name' => 'Product '.$sku, 'product_type' => 'simple'])->id;
        }
        $payload = $this->wooOrder(880, '880', 'processing', '10.01', 8800, ' M1 & N1&A1 ');
        $payload['line_items'][0]['quantity'] = 2;
        $payload['line_items'][0]['total'] = '20.01';
        Http::fake(['https://shop.test/wp-json/wc/v3/orders/880' => Http::response($payload, 200)]);
        $this->actingAs($user)->post('/sync/woocommerce/single', ['woo_order_id' => 880])->assertSessionHasNoErrors();
        $order = Order::firstOrFail();
        $items = $order->items()->orderBy('woocommerce_component_index')->get();
        $this->assertSame(['M1', 'N1', 'A1'], $items->pluck('sku')->all());
        $this->assertSame($ids, $items->pluck('product_id')->all());
        $this->assertSame(['Product M1', 'Product N1', 'Product A1'], $items->pluck('product_summary')->all());
        $this->assertSame([2, 2, 2], $items->pluck('quantity')->all());
        $this->assertSame([1, 2, 3], $items->pluck('woocommerce_component_index')->all());
        $this->assertSame([100880, 100880, 100880], $items->pluck('woocommerce_line_item_id')->all());
        $this->assertSame(2001, $items->sum(fn ($item) => (int) round((float) $item->line_revenue * 100)));
        $this->assertSame('6.67', $items[0]->line_revenue);
        $this->assertSame([['id' => 100880, 'quantity' => 2]], WooCompositeTrackingBindings::forPackage($order, $order));
        $this->actingAs($user)->post('/sync/woocommerce/single', ['woo_order_id' => 880])->assertSessionHasNoErrors();
        $this->assertSame($items->pluck('id')->all(), $order->items()->orderBy('woocommerce_component_index')->pluck('id')->all());
        $this->assertSame(3, $order->items()->count());
    }

    public function test_composite_unknown_component_cannot_inherit_bundle_product_id(): void
    {
        $user = $this->userWith(['sync.operate']);
        Product::create(['woocommerce_product_id' => 8801, 'sku' => 'M1 & MISSING', 'name' => 'Bundle', 'product_type' => 'simple']);
        $known = Product::create(['sku' => 'M1', 'name' => 'M1', 'product_type' => 'simple']);
        Http::fake(['https://shop.test/wp-json/wc/v3/orders/881' => Http::response(
            $this->wooOrder(881, '881', 'processing', '10.00', 8801, 'M1 & MISSING'), 200
        )]);
        $this->actingAs($user)->post('/sync/woocommerce/single', ['woo_order_id' => 881])->assertSessionHasNoErrors();
        $items = Order::firstOrFail()->items()->orderBy('woocommerce_component_index')->get();
        $this->assertSame($known->id, $items[0]->product_id);
        $this->assertSame('MISSING', $items[1]->sku);
        $this->assertNull($items[1]->product_id);
        $this->assertSame(2, Product::count());
        $preview = app(FulfillmentPlanPreviewService::class)
            ->preview('DE', $items->toArray());
        $this->assertSame('blocked', $preview['status']);
        $this->assertSame('unresolved_or_empty_items', $preview['reason_code']);
    }

    public function test_legacy_composite_is_expanded_on_resync_only_before_allocation(): void
    {
        $user = $this->userWith(['sync.operate']);
        $bundle = Product::create(['woocommerce_product_id' => 8803, 'sku' => 'M1 & N1', 'name' => 'Bundle', 'product_type' => 'simple']);
        foreach (['M1', 'N1'] as $sku) {
            Product::create(['sku' => $sku, 'name' => $sku, 'product_type' => 'simple']);
        }
        $legacy = $this->wooOrder(883, '883', 'processing', '10.00', 8803, 'LEGACY');
        $new = $this->wooOrder(883, '883', 'processing', '10.00', 8803, 'M1 & N1');
        Http::fakeSequence('https://shop.test/wp-json/wc/v3/orders/883')->push($legacy)->push($new);
        $this->actingAs($user)->post('/sync/woocommerce/single', ['woo_order_id' => 883])->assertSessionHasNoErrors();
        $order = Order::firstOrFail();
        $this->assertSame($bundle->id, $order->items()->firstOrFail()->product_id);
        $this->actingAs($user)->post('/sync/woocommerce/single', ['woo_order_id' => 883])->assertSessionHasNoErrors();
        $this->assertSame(['M1', 'N1'], $order->items()->orderBy('woocommerce_component_index')->pluck('sku')->all());

        $legacy = $this->wooOrder(884, '884', 'processing', '10.00', 8803, 'LEGACY');
        $new = $this->wooOrder(884, '884', 'processing', '10.00', 8803, 'M1 & N1');
        Http::fakeSequence('https://shop.test/wp-json/wc/v3/orders/884')->push($legacy)->push($new);
        $this->actingAs($user)->post('/sync/woocommerce/single', ['woo_order_id' => 884])->assertSessionHasNoErrors();
        $allocated = Order::latest('id')->firstOrFail();
        $original = $allocated->items()->firstOrFail();
        $allocated->fulfillmentAllocation()->create(['status' => 'submitted', 'decision_source' => 'manual', 'plan_snapshot' => ['segments' => []]]);
        $this->actingAs($user)->post('/sync/woocommerce/single', ['woo_order_id' => 884])->assertSessionHasNoErrors();
        $this->assertSame([$original->id], $allocated->items()->pluck('id')->all());
        $this->assertDatabaseHas('audit_records', ['action' => 'order.inbound_items_conflict_preserved']);
    }

    public function test_composite_invalid_separator_fails_without_partial_import(): void
    {
        $payload = $this->wooOrder(882, '882', 'processing', '10.00', 0, 'M1 && A1');
        $this->expectExceptionMessage('WOO_INVALID_COMPOSITE_SKU');
        app(WooCommerceOrderNormalizer::class)->normalize($payload, 'shop-a');
    }

    private function refreshFixture(int $id = 9901): array
    {
        $payload = $this->wooOrder($id, 'WC-'.$id, 'processing', '20.00', 0, 'SYNTHETIC-SKU');
        $payload['total'] = '20.00';
        $payload['refunds'] = [];
        $order = app(OrderService::class)->upsertInbound(app(WooCommerceOrderNormalizer::class)->normalize($payload, 'shop-a'), null)['order'];
        $next = $payload;
        $next['date_modified_gmt'] = '2026-08-28T01:05:03';
        $next['shipping']['address_1'] = '2 Example Street';
        $next['line_items'][0]['quantity'] = 2;
        $next['refunds'] = [['id' => 100, 'total' => '-5.00', 'total_tax' => '0.00']];

        return [$order, $next];
    }

    public function test_manual_website_refresh_updates_exact_existing_order_and_receipt_without_duplicate_or_outbound(): void
    {
        [$order,$next] = $this->refreshFixture();
        $before = $order->items()->firstOrFail()->id;
        $user = $this->userWith(['orders.view', 'sync.operate']);
        Http::preventStrayRequests();
        Http::fake(['https://shop.test/wp-json/wc/v3/orders/9901' => Http::response($next)]);
        $this->actingAs($user)->postJson('/customers/orders/'.$order->id.'/refresh-website', ['woo_order_id' => 888])
            ->assertOk()->assertJsonPath('updated', ['address', 'items', 'refund'])
            ->assertJsonPath('source_refund_amount', '5.00');
        $this->assertSame(1, Order::count());
        $this->assertSame($before, $order->items()->firstOrFail()->id);
        $this->assertSame(2, $order->items()->firstOrFail()->quantity);
        $this->assertSame('2 Example Street', $order->fresh()->address->address_line_1);
        $this->assertSame('5.00', $order->fresh()->financials->refund_amount);
        $this->assertSame('15.00', (string) $order->fresh()->order_total);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r->method() === 'GET' && str_ends_with($r->url(), '/9901'));
        $this->assertDatabaseHas('audit_records', ['action' => 'order.website_refresh', 'entity_id' => (string) $order->id]);
    }

    public function test_pending_assigned_order_refreshes_address_but_preserves_items_warehouse_and_receipt(): void
    {
        [$order,$next] = $this->refreshFixture();
        $warehouse = Warehouse::query()->where('code', 'US-LA')->firstOrFail();
        $shipment = $order->shipment()->create(['warehouse_id' => $warehouse->id, 'shipment_status' => 'pending', 'carrier' => 'USPS', 'service' => 'Priority']);
        $reservationId = DB::table('inventory_reservations')->insertGetId([
            'reservation_key' => 'website-refresh-test-reservation', 'payload_hash' => str_repeat('a', 64),
            'order_id' => $order->id, 'warehouse_id' => $warehouse->id, 'status' => 'reserved', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $reservationBefore = DB::table('inventory_reservations')->find($reservationId);
        $financial = $order->financials;
        $financial->forceFill(['payment_transaction_id' => 'ORIGINAL-RECEIPT', 'revenue_provenance' => 'confirmed_manual'])->save();
        Http::preventStrayRequests();
        Http::fake(['https://shop.test/wp-json/wc/v3/orders/9901' => Http::response($next)]);
        $this->actingAs($this->userWith(['orders.view', 'sync.operate']))
            ->postJson('/customers/orders/'.$order->id.'/refresh-website')
            ->assertOk()->assertJsonPath('updated', ['address'])->assertJsonStructure(['conflicts' => ['items', 'refund'], 'warnings' => [0]]);
        $this->assertSame('2 Example Street', $order->fresh()->address->address_line_1);
        $this->assertSame(1, $order->items()->firstOrFail()->quantity);
        $this->assertSame($warehouse->id, $shipment->fresh()->warehouse_id);
        $this->assertSame('Priority', $shipment->fresh()->service);
        $this->assertEquals($reservationBefore, DB::table('inventory_reservations')->find($reservationId));
        $this->assertSame('ORIGINAL-RECEIPT', $financial->fresh()->payment_transaction_id);
        $this->assertSame('0.00', $financial->fresh()->refund_amount);
    }

    public function test_shipped_order_address_and_sku_unchanged_but_provider_refund_may_refresh(): void
    {
        [$order,$next] = $this->refreshFixture();
        $warehouse = Warehouse::query()->where('code', 'US-LA')->firstOrFail();
        $order->shipment()->create(['warehouse_id' => $warehouse->id, 'shipment_status' => 'shipped', 'carrier' => 'USPS', 'tracking_number' => 'SYNTHETIC-TRACK', 'shipped_at' => now()]);
        $order->forceFill(['order_status' => 'shipped'])->save();
        Http::preventStrayRequests();
        Http::fake(['https://shop.test/wp-json/wc/v3/orders/9901' => Http::response($next)]);
        $this->actingAs($this->userWith(['orders.view', 'sync.operate']))
            ->postJson('/customers/orders/'.$order->id.'/refresh-website')
            ->assertOk()->assertJsonPath('updated', ['refund'])->assertJsonStructure(['conflicts' => ['address', 'items']]);
        $this->assertSame('1 Test Str', $order->fresh()->address->address_line_1);
        $this->assertSame(1, $order->items()->firstOrFail()->quantity);
        $this->assertSame('SYNTHETIC-TRACK', $order->fresh()->shipment->tracking_number);
        $this->assertSame('5.00', $order->fresh()->financials->refund_amount);
    }

    public function test_refresh_unauthorized_wrong_connection_child_and_historical_identity_never_contact_website(): void
    {
        [$order,$next] = $this->refreshFixture();
        Http::preventStrayRequests();
        Http::fake();
        $this->actingAs($this->userWith(['orders.view']))->postJson('/customers/orders/'.$order->id.'/refresh-website')->assertForbidden();
        $operator = $this->userWith(['orders.view', 'sync.operate']);
        $order->externalReferences()->update(['connection_key' => 'other-shop']);
        $this->actingAs($operator)->postJson('/customers/orders/'.$order->id.'/refresh-website')->assertConflict();
        $order->externalReferences()->update(['connection_key' => 'shop-a']);
        $order->forceFill(['order_kind' => 'fulfillment_derived'])->save();
        $this->actingAs($operator)->postJson('/customers/orders/'.$order->id.'/refresh-website')->assertConflict();
        $order->forceFill(['order_kind' => 'customer', 'archived_at' => now()])->save();
        $this->actingAs($operator)->postJson('/customers/orders/'.$order->id.'/refresh-website')->assertConflict();
        Http::assertNothingSent();
    }

    public function test_refresh_wrong_provider_id_stale_or_connection_failure_preserves_order(): void
    {
        [$order,$next] = $this->refreshFixture();
        $wrong = [...$next, 'id' => 9902];
        $stale = [...$next, 'date_modified_gmt' => '2026-08-26T01:05:03'];
        Http::preventStrayRequests();
        Http::fakeSequence('https://shop.test/wp-json/wc/v3/orders/9901')->push($wrong)->push($stale)->pushStatus(503)->pushStatus(503)->pushStatus(503);
        $this->actingAs($this->userWith(['orders.view', 'sync.operate']));
        $url = '/customers/orders/'.$order->id.'/refresh-website';
        $this->postJson($url)->assertConflict();
        $this->postJson($url)->assertConflict();
        $this->postJson($url)->assertServiceUnavailable();
        $this->assertSame('1 Test Str', $order->fresh()->address->address_line_1);
        $this->assertSame(1, Order::count());
        $this->assertDatabaseMissing('audit_records', ['action' => 'order.website_refresh']);
    }

    public function test_manual_refresh_does_not_regress_its_own_source_version_or_advance_global_import_cursor(): void
    {
        [$order,$next] = $this->refreshFixture();
        $referenceDate = $order->externalReferences()->firstOrFail()->provider_modified_at;
        $stale = [...$next, 'date_modified_gmt' => '2026-08-27T10:00:00'];
        $stale['shipping']['address_1'] = 'STALE';
        Http::preventStrayRequests();
        Http::fakeSequence('https://shop.test/wp-json/wc/v3/orders/9901')->push($next)->push($stale);
        $url = '/customers/orders/'.$order->id.'/refresh-website';
        $this->actingAs($this->userWith(['orders.view', 'sync.operate']))->postJson($url)->assertOk();
        $this->postJson($url)->assertConflict();
        $this->assertSame('2 Example Street', $order->fresh()->address->address_line_1);
        $this->assertTrue($referenceDate->eq($order->externalReferences()->firstOrFail()->provider_modified_at));
    }

    public function test_website_refresh_preserves_pending_exported_order_and_authorizes_operations_preset(): void
    {
        [$order,$next] = $this->refreshFixture();
        $warehouse = Warehouse::query()->where('code', 'US-LA')->firstOrFail();
        $order->shipment()->create(['warehouse_id' => $warehouse->id, 'shipment_status' => 'pending', 'carrier' => 'USPS']);
        DB::table('audit_records')->insert([
            'action' => 'order.dispatch_export_result', 'entity_type' => Order::class, 'entity_id' => (string) $order->id,
            'after' => json_encode(['outcome' => 'generated', 'route' => 'logistics.oversea.export']), 'created_at' => now(),
        ]);
        $role = Role::create(['key' => RolePreset::Operations->roleKey(), 'label' => 'Operations']);
        foreach (['sync.view', 'orders.view'] as $key) {
            $role->permissions()->firstOrCreate(['key' => $key], ['label' => $key]);
        }
        $operator = User::factory()->create(['permission_mode' => 'role', 'is_active' => true]);
        $operator->roles()->attach($role);
        Http::preventStrayRequests();
        Http::fake(['https://shop.test/wp-json/wc/v3/orders/9901' => Http::response($next)]);
        $this->actingAs($operator)->postJson('/customers/orders/'.$order->id.'/refresh-website')
            ->assertOk()->assertJsonPath('updated', ['refund'])->assertJsonStructure(['conflicts' => ['address', 'items']]);
        $this->assertSame('1 Test Str', $order->fresh()->address->address_line_1);
        $this->assertSame(1, $order->items()->firstOrFail()->quantity);
    }

    public function test_refresh_rejects_missing_relative_or_invalid_utc_versions_without_writes(): void
    {
        [$order,$next] = $this->refreshFixture();
        Http::preventStrayRequests();
        $seq = Http::fakeSequence('https://shop.test/wp-json/wc/v3/orders/9901');
        foreach ([null, 'now', '2026-02-30T02:00:00', '2026-08-28T25:00:00', '2026-08-28T01:05:03+08:00'] as $version) {
            $seq->push([...$next, 'date_modified_gmt' => $version]);
        }
        $seq->push([...$next, 'date_modified_gmt' => '2026-08-28T01:05:03Z']);
        $this->actingAs($this->userWith(['orders.view', 'sync.operate']));
        $url = '/customers/orders/'.$order->id.'/refresh-website';
        for ($i = 0; $i < 5; $i++) {
            $this->postJson($url)->assertConflict();
        }
        $this->assertSame('1 Test Str', $order->fresh()->address->address_line_1);
        $this->assertDatabaseMissing('audit_records', ['action' => 'order.website_refresh']);
        $this->postJson($url)->assertOk()->assertJsonPath('updated', ['address', 'items', 'refund']);
    }

    public function test_refresh_preserves_omitted_optional_fields_but_respects_explicit_blank_or_nonempty_billing_fallback(): void
    {
        [$order,$next] = $this->refreshFixture();
        $order->address()->update(['address_line_2' => 'Suite 7', 'company' => 'Existing company', 'email' => 'synthetic@example.test']);
        unset($next['shipping']['address_2']);
        $second = $next;
        $second['date_modified_gmt'] = '2026-08-29T01:05:03+00:00';
        $second['shipping']['address_2'] = '';
        $second['billing']['company'] = '';
        $second['billing']['email'] = 'new-synthetic@example.test';
        Http::preventStrayRequests();
        Http::fakeSequence('https://shop.test/wp-json/wc/v3/orders/9901')->push($next)->push($second);
        $this->actingAs($this->userWith(['orders.view', 'sync.operate']));
        $url = '/customers/orders/'.$order->id.'/refresh-website';
        $this->postJson($url)->assertOk();
        $address = $order->fresh()->address;
        $this->assertSame('2 Example Street', $address->address_line_1);
        $this->assertSame('Suite 7', $address->address_line_2);
        $this->assertSame('Existing company', $address->company);
        $this->assertSame('synthetic@example.test', $address->email);
        $this->postJson($url)->assertOk();
        $address = $order->fresh()->address;
        $this->assertSame('', (string) $address->address_line_2);
        $this->assertSame('', (string) $address->company);
        $this->assertSame('new-synthetic@example.test', $address->email);
    }

    public function test_refresh_conflict_for_manual_address_includes_edit_path_without_overwrite(): void
    {
        [$order,$next] = $this->refreshFixture();
        $operator = $this->userWith(['orders.view', 'orders.edit', 'sync.operate']);
        app(OrderService::class)->update($order, ['address_line_1' => 'Manually confirmed address'], null, $operator, 'manual confirmed');
        Http::preventStrayRequests();
        Http::fake(['https://shop.test/wp-json/wc/v3/orders/9901' => Http::response($next)]);
        $response = $this->actingAs($operator)->postJson('/customers/orders/'.$order->id.'/refresh-website')->assertOk();
        $this->assertStringContainsString('编辑 → 收件与地址 → 保存', $response->json('conflicts.address'));
        $this->assertSame('Manually confirmed address', $order->fresh()->address->address_line_1);
    }

    private function userWith(array $permissions): User
    {
        $role = Role::create(['key' => 'woo-inbound-'.uniqid(), 'label' => 'Woo Inbound']);
        foreach ($permissions as $permission) {
            $role->permissions()->firstOrCreate(['key' => $permission], ['label' => $permission]);
        }
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);

        return $user;
    }
}
