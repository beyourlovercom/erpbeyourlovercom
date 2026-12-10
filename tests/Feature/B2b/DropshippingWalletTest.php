<?php

namespace Tests\Feature\B2b;

use App\Models\Permission;
use App\Models\Role;
use App\Modules\B2b\Application\PriceBookService;
use App\Modules\B2b\Application\Wallet\DropshippingWallet;
use App\Modules\Customers\Infrastructure\Models\Company;
use App\Modules\Finance\Application\FxReferenceSettingsService;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Logistics\Application\Domestic\DomesticDispatchEligibility;
use App\Modules\Logistics\Application\FulfillmentPaymentGate;
use App\Modules\Logistics\Application\OverseaFiles\OverseaOutboundFileService;
use App\Modules\Logistics\Application\ShipmentService;
use App\Modules\Logistics\Application\ShipOut\ShipOutOutboundPayloadFactory;
use App\Modules\Logistics\Application\Xlwms\SingleOrderPreview;
use App\Modules\Logistics\Infrastructure\Models\Carrier;
use App\Modules\Logistics\Infrastructure\Models\CarrierService;
use App\Modules\Logistics\Infrastructure\Models\OverseaWarehouseReview;
use App\Modules\Orders\Application\OrderService;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Products\Infrastructure\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class DropshippingWalletTest extends TestCase
{
    use RefreshDatabase;

    private function user(array $keys): User
    {
        $u = User::factory()->create(['is_active' => true]);
        $r = Role::create(['key' => 'wallet-'.uniqid(), 'label' => 'Wallet test']);
        foreach ($keys as $k) {
            $r->permissions()->attach(Permission::firstOrCreate(['key' => $k], ['label' => $k]));
        }
        $u->roles()->attach($r);

        return User::query()->findOrFail($u->id);
    }

    private function reject(int $status, callable $fn): void
    {
        try {
            $fn();
            $this->fail('expected rejection');
        } catch (HttpException $e) {
            $this->assertSame($status, $e->getStatusCode());
        }
    }

    public function test_wallet_reservation_posting_and_authoritative_freight_corrections(): void
    {
        $this->withoutVite();
        config(['b2b_wallet.enabled' => true]);
        $sales = $this->user(['module.b2b']);
        $finance = $this->user(['accounting.view', 'b2b.wallet.finance']);
        $outside = $this->user(['orders.view', 'accounting.view']);
        $p = Product::create(['sku' => 'WALLET-SYN-A', 'name' => 'Synthetic Wallet A', 'brand' => 'MOMONII', 'is_active' => true]);
        $prices = app(PriceBookService::class);
        $standard = (int) DB::table('b2b_price_books')->where('kind', 'standard')->value('id');
        $rev = $prices->submit($sales, $standard, ['base_revision_id' => null, 'currency' => 'USD', 'rows' => [['product_id' => $p->id, 'catalogue_brand' => 'MOMONII', 'msrp' => '69', 'wholesale_price' => '37', 'distributor_price' => '30']], 'warehouse_ids' => []]);
        $c = Company::create(['name' => 'Synthetic Wallet Dealer', 'owner_id' => $sales->id, 'status' => 'prospect']);
        $book = $prices->createBook($sales, 'dealer', $c->id);
        $policy = ['scope' => 'all', 'selected_ids' => [], 'excluded_ids' => [], 'inherit_terms' => true, 'price_mode' => 'dropshipping'];
        $dealerRev = $prices->submit($sales, $book->id, ['base_revision_id' => null, 'currency' => 'USD', 'rows' => [], 'warehouse_ids' => [], 'policy' => $policy]);
        $w = app(DropshippingWallet::class);
        $this->actingAs($sales)->postJson("/b2b/wallets/{$book->id}/open")->assertForbidden();
        $this->actingAs($outside)->get('/b2b/wallets')->assertForbidden();
        $this->reject(403, fn () => $w->open($sales, $book->id));
        $a = $this->actingAs($finance)->postJson("/b2b/wallets/{$book->id}/open")->assertCreated()->json('account_id');
        $this->assertSame($a, $w->open($finance, $book->id));
        $this->reject(403, fn () => $w->summary($outside, $book->id));
        $this->reject(403, fn () => $w->recharge($sales, $a, '100', 'BANK-A', 'SYN-TX-1', '2026-01-01', 'Confirmed'));
        $body = ['amount' => '100.00', 'bank_account_code' => 'BANK-A', 'bank_reference' => 'SYN-TX-1', 'received_on' => '2026-01-01', 'note' => 'Confirmed', 'confirmed' => false];
        $this->postJson("/b2b/wallets/{$book->id}/recharge", $body)->assertUnprocessable();
        $e = $this->postJson("/b2b/wallets/{$book->id}/recharge", [...$body, 'confirmed' => true])->assertCreated()->json('entry_id');
        $this->get("/b2b/wallets?book={$book->id}")->assertOk()->assertInertia(fn (AssertableInertia $r) => $r->component('B2b/Wallet')->where('summary.balances.posted_cents', 10000)->where('summary.entries.0.evidence.bank_reference', 'SYN-TX-1')->where('canFinance', true));
        $this->actingAs($sales)->get("/b2b/wallets?book={$book->id}")->assertOk()->assertInertia(fn (AssertableInertia $r) => $r->component('B2b/Wallet')->missing('summary.entries.0.evidence')->where('canFinance', false));
        $this->assertSame($e, $w->recharge($finance, $a, '100', 'BANK-A', 'syn-tx-1', '2026-01-01', 'Confirmed'));
        $this->reject(409, fn () => $w->recharge($finance, $a, '120', 'BANK-A', 'SYN-TX-1', '2026-01-01', 'Confirmed'));
        $address = ['recipient_name' => 'Synthetic', 'phone' => '5550000000', 'country' => 'US', 'province_state' => 'CA', 'city' => 'Los Angeles', 'address_line_1' => 'Synthetic 1', 'postal_code' => '90001'];
        $items = [['product_id' => $p->id, 'quantity' => 2]];
        $firstId = $this->actingAs($sales)->postJson("/b2b/wallets/{$book->id}/orders", ['reference' => 'ORDER-1', 'address' => $address, 'items' => $items])->assertCreated()->json('id');
        $first = DB::table('b2b_wallet_orders')->where('id', $firstId)->firstOrFail();
        $second = $w->createOrder($sales, $book->id, $address, $items, 'ORDER-2');
        $this->assertSame('reserved', $first->state);
        $this->assertSame('waiting', $second->state);
        $this->assertEquals(7600, $first->product_cents);
        $this->assertEquals(2400, $first->freight_cents);
        $this->assertSame(['posted_cents' => 10000, 'reserved_cents' => 10000, 'available_cents' => 0], $w->summary($sales, $book->id)['balances']);
        $this->reject(409, fn () => $w->createOrder($sales, $book->id, $address, $items, 'ORDER-1'));
        $this->assertFalse($w->reserve($sales, $second->id)['reserved']);
        $this->assertFalse(app(FulfillmentPaymentGate::class)->evaluateDispatch(Order::find($first->order_id))['allowed']);
        $this->assertFalse(app(FulfillmentPaymentGate::class)->prepareDispatch([Order::find($first->order_id), Order::find($second->order_id)])[$second->order_id]['allowed']);
        $w->recharge($finance, $a, '100', 'BANK-A', 'SYN-TX-2', '2026-01-01', 'Confirmed');
        $this->assertDatabaseHas('b2b_wallet_orders', ['id' => $second->id, 'state' => 'reserved', 'reserved_cents' => 10000]);
        $this->assertTrue($w->reserve($sales, $second->id)['reserved']);
        $this->reject(409, fn () => $w->settle($first->id));
        // New catalogue price must not rewrite either order.
        $prices->submit($sales, $standard, ['base_revision_id' => $rev, 'currency' => 'USD', 'rows' => [['product_id' => $p->id, 'catalogue_brand' => 'MOMONII', 'msrp' => '79', 'wholesale_price' => '47', 'distributor_price' => '40']], 'warehouse_ids' => []]);
        $o = Order::findOrFail($first->order_id);
        $this->assertSame('38.00', $o->items()->first()->unit_price);
        $wh = Warehouse::where('code', 'US-LA')->firstOrFail();
        $s = $o->shipment()->create(['warehouse_id' => $wh->id, 'shipment_status' => 'shipped', 'carrier' => 'USPS', 'tracking_number' => 'SYN-WALLET-TRACK1', 'shipped_at' => now()]);
        $this->assertSame(['posted_cents' => 10000, 'reserved_cents' => 10000, 'available_cents' => 0], $w->settle($first->id));
        $this->assertSame(['posted_cents' => 10000, 'reserved_cents' => 10000, 'available_cents' => 0], $w->settle($first->id));
        $s->billingEvidence()->create(['actual_cost' => '19.67', 'currency' => 'USD', 'data_source' => 'warehouse_bill_bridge:moreplus', 'billed_at' => now()]);
        $s->overseasHandlingEvidence()->create(['actual_cost' => '2.40', 'currency' => 'USD', 'data_source' => 'warehouse_bill_bridge:moreplus', 'billed_at' => now()]);
        $this->assertSame(['posted_cents' => 10433, 'reserved_cents' => 10000, 'available_cents' => 433], $w->settle($first->id));
        $this->assertSame(['posted_cents' => 10433, 'reserved_cents' => 10000, 'available_cents' => 433], $w->settle($first->id));
        $this->assertDatabaseCount('b2b_wallet_entries', 4);
        $this->assertDatabaseHas('b2b_wallet_entries', ['kind' => 'freight_adjustment', 'amount_cents' => 433]);
        $this->assertDatabaseHas('b2b_wallet_orders', ['id' => $first->id, 'state' => 'charged', 'freight_source' => 'confirmed_bill', 'freight_cents' => 1967]);
        // An actual cost higher than the estimate can create debt; no silent waiver.
        $o2 = Order::findOrFail($second->order_id);
        $s2 = $o2->shipment()->create(['warehouse_id' => $wh->id, 'shipment_status' => 'shipped', 'carrier' => 'USPS', 'tracking_number' => 'SYN-WALLET-TRACK2', 'shipped_at' => now()]);
        $s2->billingEvidence()->create(['actual_cost' => '35.00', 'currency' => 'USD', 'data_source' => 'warehouse_bill_bridge:moreplus', 'billed_at' => now()]);
        $this->assertSame(['posted_cents' => -667, 'reserved_cents' => 0, 'available_cents' => -667], $w->settle($second->id));
        $third = $w->createOrder($sales, $book->id, $address, $items, 'ORDER-3');
        $this->assertSame('waiting', $third->state);
        $this->assertFalse($w->reserve($sales, $third->id)['reserved']);
        $this->assertDatabaseCount('order_cost_entries', 0);
        config(['b2b_wallet.enabled' => false]);
        $this->actingAs($finance)->get('/b2b/wallets')->assertNotFound();
        $this->assertFalse(app(FulfillmentPaymentGate::class)->evaluateDispatch(Order::find($third->order_id))['allowed']);
    }

    public function test_split_packages_and_corrections(): void
    {
        $this->withoutVite();
        config(['b2b_wallet.enabled' => true, 'b2b_wallet.dispatch_enabled' => true]);
        $sales = $this->user(['module.b2b']);
        $finance = $this->user(['accounting.view', 'b2b.wallet.finance']);
        $p = Product::create(['sku' => 'WALLET-SPLIT-A', 'name' => 'Fixture A', 'brand' => 'MOMONII', 'is_active' => true]);
        $p2 = Product::create(['sku' => 'WALLET-SPLIT-B', 'name' => 'Fixture B', 'brand' => 'MOMONII', 'is_active' => true]);
        $prices = app(PriceBookService::class);
        $standard = (int) DB::table('b2b_price_books')->where('kind', 'standard')->value('id');
        $prices->submit($sales, $standard, ['base_revision_id' => null, 'currency' => 'USD', 'rows' => [
            ['product_id' => $p->id, 'catalogue_brand' => 'MOMONII', 'msrp' => '69', 'wholesale_price' => '37', 'distributor_price' => '30'],
            ['product_id' => $p2->id, 'catalogue_brand' => 'MOMONII', 'msrp' => '109', 'wholesale_price' => '75', 'distributor_price' => '62'],
        ], 'warehouse_ids' => []]);
        $company = Company::create(['name' => 'Fixture Split Dealer', 'owner_id' => $sales->id, 'status' => 'prospect']);
        $book = $prices->createBook($sales, 'dealer', $company->id);
        $policy = ['scope' => 'all', 'selected_ids' => [], 'excluded_ids' => [], 'inherit_terms' => true, 'price_mode' => 'dropshipping'];
        $prices->submit($sales, $book->id, ['base_revision_id' => null, 'currency' => 'USD', 'rows' => [], 'warehouse_ids' => [], 'policy' => $policy]);
        $w = app(DropshippingWallet::class);
        $a = $w->open($finance, $book->id);
        $entry = $w->recharge($finance, $a, '200', 'BANK-A', 'FIXTURE-001', '2026-01-01', 'Confirmed test deposit');
        $address = ['recipient_name' => 'Fixture', 'phone' => '5550000000', 'country' => 'US', 'province_state' => 'CA', 'city' => 'Los Angeles', 'address_line_1' => 'Fixture 1', 'postal_code' => '90001'];
        $items = [['product_id' => $p->id, 'quantity' => 1], ['product_id' => $p2->id, 'quantity' => 1]];
        $o = $w->createOrder($sales, $book->id, $address, $items, 'SPLIT-1');
        $this->assertSame('reserved', $o->state);
        $root = Order::findOrFail($o->order_id);
        $gate = app(FulfillmentPaymentGate::class);
        $this->assertTrue($gate->evaluateDispatch($root)['allowed']);
        $this->reject(409, fn () => $w->reverseRecharge($finance, $book->id, $entry, 'Cannot reverse reserved funds'));
        $this->reject(409, fn () => app(OrderService::class)->update($root, ['currency' => 'EUR'], null, $sales));
        $children = [];
        foreach ($root->items()->get() as $i => $line) {
            $child = Order::create(['internal_order_number' => 'FIXTURE-SPLIT-'.$i, 'erp_order_id' => $root->erp_order_id.chr(65 + $i), 'fulfillment_parent_id' => $root->id, 'fulfillment_suffix' => chr(65 + $i), 'fulfillment_role' => 'original', 'source_type' => 'manual_other', 'order_kind' => 'fulfillment_derived', 'order_status' => 'pending_shipment', 'order_date' => now()->toDateString(), 'currency' => 'USD', 'owner_id' => $sales->id]);
            $child->items()->create(['product_id' => $line->product_id, 'source_product_id' => $line->product_id, 'sku' => 'WAREHOUSE-'.$i, 'source_sku' => $line->sku, 'product_summary' => 'Fixture', 'quantity' => 1, 'unit_price' => $line->unit_price, 'line_revenue' => $line->line_revenue]);
            $children[] = $child;
        }
        $this->assertFalse($gate->evaluateDispatch($root)['allowed']);
        foreach ($children as $child) {
            $this->assertTrue($gate->evaluateDispatch($child)['allowed']);
        }
        $this->reject(409, fn () => $w->cancel($sales, $book->id, $o->id, 'Already split'));
        $wh = Warehouse::where('code', 'US-LA')->firstOrFail();
        $s = $children[0]->shipment()->create(['warehouse_id' => $wh->id, 'shipment_status' => 'shipped', 'carrier' => 'USPS', 'tracking_number' => 'FIXTURE-SPLIT-A', 'shipped_at' => now()]);
        $s->billingEvidence()->create(['actual_cost' => '9.00', 'currency' => 'USD', 'data_source' => 'warehouse_bill_bridge:moreplus', 'billed_at' => now()]);
        $this->assertSame(['posted_cents' => 15300, 'reserved_cents' => 8200, 'available_cents' => 7100], $w->settle($o->id));
        $this->assertSame(['posted_cents' => 15300, 'reserved_cents' => 8200, 'available_cents' => 7100], $w->settle($o->id));
        $this->assertDatabaseHas('b2b_wallet_orders', ['id' => $o->id, 'state' => 'partial']);
        $this->assertFalse($gate->evaluateDispatch($children[0])['allowed']);
        $this->assertTrue($gate->evaluateDispatch($children[1])['allowed']);
        $s2 = $children[1]->shipment()->create(['warehouse_id' => $wh->id, 'shipment_status' => 'shipped', 'carrier' => 'USPS', 'tracking_number' => 'FIXTURE-SPLIT-B', 'shipped_at' => now()]);
        $this->assertSame(['posted_cents' => 7100, 'reserved_cents' => 0, 'available_cents' => 7100], $w->settle($o->id));
        $this->assertDatabaseCount('b2b_wallet_packages', 2);
        $s2->billingEvidence()->create(['actual_cost' => '14.00', 'currency' => 'USD', 'data_source' => 'warehouse_bill_bridge:moreplus', 'billed_at' => now()]);
        $this->assertSame(['posted_cents' => 6900, 'reserved_cents' => 0, 'available_cents' => 6900], $w->settle($o->id));
        $this->assertDatabaseHas('b2b_wallet_entries', ['kind' => 'freight_adjustment', 'amount_cents' => -200]);
        $this->assertSame(['posted_cents' => 20000, 'reserved_cents' => 0, 'available_cents' => 20000], $w->refund($finance, $book->id, $o->id, 'Confirmed full return to balance'));
        $this->assertSame(['posted_cents' => 20000, 'reserved_cents' => 0, 'available_cents' => 20000], $w->refund($finance, $book->id, $o->id, 'Retry'));
        $this->reject(409, fn () => $w->settle($o->id));
        $cancel = $w->createOrder($sales, $book->id, $address, [['product_id' => $p->id, 'quantity' => 1]], 'CANCEL-1');
        $this->assertSame(['posted_cents' => 20000, 'reserved_cents' => 0, 'available_cents' => 20000], $w->cancel($sales, $book->id, $cancel->id, 'Cancelled before allocation'));
        $this->assertDatabaseHas('orders', ['id' => $cancel->order_id, 'order_status' => 'cancelled']);
        $this->assertSame(['posted_cents' => 0, 'reserved_cents' => 0, 'available_cents' => 0], $w->reverseRecharge($finance, $book->id, $entry, 'Bank receipt reversed'));
        $this->assertSame(['posted_cents' => 0, 'reserved_cents' => 0, 'available_cents' => 0], $w->reverseRecharge($finance, $book->id, $entry, 'Retry'));
        Storage::fake('local');
        $file = UploadedFile::fake()->createWithContent('receipt.pdf', '%PDF-1.4
1 0 obj
<< /Type /Catalog >>
endobj
%%EOF');
        $body = ['amount' => '30.00', 'bank_account_code' => 'BANK-A', 'bank_reference' => 'FIXTURE-002', 'received_on' => '2026-01-01', 'note' => 'Fixture finance note', 'confirmed' => '1', 'receipt' => $file];
        $receiptId = $this->actingAs($finance)->post("/b2b/wallets/{$book->id}/recharge", $body, ['Accept' => 'application/json'])->assertCreated()->json('entry_id');
        $this->get("/b2b/wallets/{$book->id}/entries/$receiptId/receipt")->assertOk()->assertDownload("bank-receipt-$receiptId.pdf");
        $this->actingAs($sales)->get("/b2b/wallets/{$book->id}/entries/$receiptId/receipt")->assertForbidden();
        $this->actingAs($sales)->postJson("/b2b/wallets/{$book->id}/portal", ['revoke' => false, 'confirmed' => true])->assertForbidden();
        $issued = $this->actingAs($finance)->postJson("/b2b/wallets/{$book->id}/portal", ['revoke' => false, 'confirmed' => true])->assertOk()->json();
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $issued['code']);
        $this->assertSame(hash('sha256', $issued['code']), DB::table('b2b_wallet_accounts')->where('id', $a)->value('portal_digest'));
        $this->get('/b2b/wallet-portal')->assertOk()->assertSee('Sign in')->assertDontSee('Fixture Split Dealer');
        $this->post('/b2b/wallet-portal/login', ['access_code' => $issued['code']])->assertRedirect('/b2b/wallet-portal');
        $this->get('/b2b/wallet-portal')->assertOk()->assertSee('Fixture Split Dealer')->assertSee('SPLIT-1')->assertDontSee('FIXTURE-002')->assertDontSee('Fixture finance note')->assertDontSee($issued['code']);
        $customerFile = $this->get('/b2b/wallet-portal/statement')->assertOk()->assertDownload();
        $staffFile = $this->actingAs($finance)->get("/b2b/wallets/{$book->id}/statement")->assertOk()->assertDownload();
        foreach ([$customerFile, $staffFile] as $file) {
            $path = tempnam(sys_get_temp_dir(), 'wallet-xlsx-');
            try {
                file_put_contents($path, $file->streamedContent());
                $xlsx = IOFactory::createReader('Xlsx')->load($path);
                $this->assertSame(['Summary', 'Ledger', 'Orders', 'Shipments'], $xlsx->getSheetNames());
                $this->assertSame(30.0, (float) $xlsx->getSheetByName('Summary')->getCell('B5')->getValue());
                $this->assertSame(3, $xlsx->getSheetByName('Orders')->getHighestDataRow());
                $this->assertSame(3, $xlsx->getSheetByName('Shipments')->getHighestDataRow());
                $this->assertSame(30.0, (float) $xlsx->getSheetByName('Ledger')->getCell('F'.$xlsx->getSheetByName('Ledger')->getHighestDataRow())->getValue());
                $this->assertStringNotContainsString('FIXTURE-002', json_encode($xlsx->getSheetByName('Ledger')->toArray()));
                $xlsx->disconnectWorksheets();
            } finally {
                unlink($path);
            }
        }
        $this->actingAs($this->user(['orders.view']))->get("/b2b/wallets/{$book->id}/statement")->assertForbidden();
        $w->issuePortal($finance, $book->id, true);
        $this->get('/b2b/wallet-portal')->assertSee('Sign in')->assertDontSee('Fixture Split Dealer');
        $this->get('/b2b/wallet-portal/statement')->assertForbidden();

    }

    public function test_canonical_shipment_confirmation_posts_and_debt_blocks_new_dispatch(): void
    {
        config(['b2b_wallet.enabled' => true, 'b2b_wallet.dispatch_enabled' => true]);
        Http::preventStrayRequests();
        $sales = $this->user(['module.b2b']);
        $finance = $this->user(['accounting.view', 'b2b.wallet.finance']);
        $p = Product::create(['sku' => 'WALLET-CANONICAL-A', 'name' => 'Fixture', 'brand' => 'MOMONII', 'is_active' => true]);
        $prices = app(PriceBookService::class);
        $standard = (int) DB::table('b2b_price_books')->where('kind', 'standard')->value('id');
        $prices->submit($sales, $standard, ['base_revision_id' => null, 'currency' => 'USD', 'rows' => [['product_id' => $p->id, 'catalogue_brand' => 'MOMONII', 'msrp' => '69', 'wholesale_price' => '37', 'distributor_price' => '30']], 'warehouse_ids' => []]);
        $c = Company::create(['name' => 'Canonical wallet fixture', 'owner_id' => $sales->id, 'status' => 'prospect']);
        $book = $prices->createBook($sales, 'dealer', $c->id);
        $prices->submit($sales, $book->id, ['base_revision_id' => null, 'currency' => 'USD', 'rows' => [], 'warehouse_ids' => [], 'policy' => ['scope' => 'all', 'selected_ids' => [], 'excluded_ids' => [], 'inherit_terms' => true, 'price_mode' => 'dropshipping']]);
        $w = app(DropshippingWallet::class);
        $a = $w->open($finance, $book->id);
        $w->recharge($finance, $a, '100', 'BANK-A', 'CANONICAL-1', '2026-01-01', 'Confirmed');
        $address = ['recipient_name' => 'Fixture', 'phone' => '5550000000', 'country' => 'US', 'province_state' => 'CA', 'city' => 'Los Angeles', 'address_line_1' => 'Fixture 1', 'postal_code' => '90001'];
        $items = [['product_id' => $p->id, 'quantity' => 1]];
        $first = $w->createOrder($sales, $book->id, $address, $items, 'FIRST');
        $second = $w->createOrder($sales, $book->id, $address, $items, 'SECOND');
        $third = $w->createOrder($sales, $book->id, $address, $items, 'THIRD');
        $gate = app(FulfillmentPaymentGate::class);
        $o = Order::findOrFail($first->order_id);
        $o2 = Order::findOrFail($second->order_id);
        $o3 = Order::findOrFail($third->order_id);
        $this->assertTrue($gate->evaluateDispatch($o)['allowed']);
        $this->assertTrue($gate->evaluateDispatch($o2)['allowed']);
        $this->assertFalse($gate->evaluateDispatch($o3)['allowed']);
        $this->reject(409, fn () => $gate->assertConfirmationAllowed($o3));
        $this->assertNotEmpty(app(DomesticDispatchEligibility::class)->blockers($o3));
        foreach (['US-SM', 'US-NY', 'DE'] as $code) {
            $preview = app(SingleOrderPreview::class)->forOrder($o3, false, false, $code);
            $this->assertContains('wallet_dispatch_hold', $preview['blockers']);
        }
        try {
            app(ShipOutOutboundPayloadFactory::class)->fromApprovedOrder($o3, 'fixture', now()->toDateString());
            $this->fail('MorePlus should block');
        } catch (\RuntimeException $e) {
            $this->assertSame('WALLET_DISPATCH_HOLD', $e->getMessage());
        }
        $wh = Warehouse::where('code', 'US-LA')->firstOrFail();
        $carrier = Carrier::firstOrCreate(['name' => 'USPS'], ['name_en' => 'USPS', 'is_active' => true]);
        $service = CarrierService::firstOrCreate(['carrier_id' => $carrier->id, 'service_key' => 'priority'], ['service_value' => 'Priority', 'name_en' => 'Priority', 'is_active' => true, 'sort_order' => 1]);
        $carrier->update(['default_service_id' => $service->id]);
        foreach ([$o, $o2, $o3] as $order) {
            $order->forceFill(['workflow_status' => 'sending'])->save();
            $shipment = $order->shipment()->create(['warehouse_id' => $wh->id, 'shipment_status' => 'pending', 'warehouse_selection_source' => 'manual', 'carrier' => 'USPS', 'service' => 'Priority']);
            OverseaWarehouseReview::create(['order_id' => $order->id, 'submitted_warehouse_id' => $wh->id, 'reviewed_warehouse_id' => $wh->id, 'reviewed_by' => $sales->id, 'reviewed_at' => now(), 'status' => 'approved']);
        }
        $this->reject(409, fn () => app(OverseaOutboundFileService::class)->export('us-moreplus', [$o3->fresh()->shipment]));
        $o->shipment()->first()->billingEvidence()->create(['actual_cost' => '18.00', 'currency' => 'USD', 'data_source' => 'warehouse_bill_bridge:moreplus', 'billed_at' => now()]);
        $shipper = app(ShipmentService::class);
        $attributes = ['warehouse_id' => $wh->id, 'carrier' => 'USPS', 'service' => 'Priority', 'tracking_number' => 'FIXTURE-CANONICAL-1', 'shipped_at' => now()];
        $shipper->markShipped($o, $attributes, $sales);
        $this->assertDatabaseHas('b2b_wallet_orders', ['id' => $first->id, 'state' => 'charged', 'freight_cents' => 1800]);
        $this->assertSame(['posted_cents' => 4400, 'reserved_cents' => 5000, 'available_cents' => -600], $w->summary($sales, $book->id)['balances']);
        $this->assertFalse($gate->evaluateDispatch($o2->fresh())['allowed']);
        $this->assertTrue($w->confirmationDecision($o2->fresh())['allowed']);
        $this->reject(409, fn () => $gate->assertConfirmationAllowed($o3->fresh()));
        $shipper->markShipped($o2, [...$attributes, 'tracking_number' => 'FIXTURE-CANONICAL-2'], $sales);
        $this->assertDatabaseHas('b2b_wallet_orders', ['id' => $second->id, 'state' => 'charged', 'freight_cents' => 1200]);
        $this->assertSame(['posted_cents' => -600, 'reserved_cents' => 0, 'available_cents' => -600], $w->summary($sales, $book->id)['balances']);
        $shipper->markShipped($o2->fresh(), [...$attributes, 'tracking_number' => 'FIXTURE-CANONICAL-2'], $sales);
        $this->assertDatabaseCount('b2b_wallet_packages', 2);
        $this->assertDatabaseCount('b2b_wallet_entries', 3);
        // Remove the intentionally forged unpaid shipment fixture; normal allocation is blocked before draft creation.
        OverseaWarehouseReview::where('order_id', $o3->id)->delete();
        $o3->shipment()->delete();
        $w->recharge($finance, $a, '56', 'BANK-A', 'CANONICAL-2', '2026-01-01', 'Confirmed');
        $this->assertTrue($gate->evaluateDispatch($o3->fresh())['allowed']);
        // Non-USD authoritative bill uses the existing ERP accounting FX bridge.
        $fx = app(FxReferenceSettingsService::class);
        $fx->save(['USD' => 7, 'EUR' => 7.7], ['USD' => false, 'EUR' => false], $finance->id);
        $bill = $o2->shipment()->first()->billingEvidence()->create(['actual_cost' => '10.00', 'currency' => 'EUR', 'data_source' => 'warehouse_bill_bridge:test', 'billed_at' => now()]);
        $this->assertSame(['posted_cents' => 5100, 'reserved_cents' => 5000, 'available_cents' => 100], $w->settle($second->id));
        $p = DB::table('b2b_wallet_packages')->where('wallet_order_id', $second->id)->first();
        $this->assertSame('1.10000000', json_decode($p->freight_evidence, true)['fx']['source_to_usd_rate']);
        $fx->save(['USD' => 7, 'EUR' => 8.4], ['USD' => false, 'EUR' => false], $finance->id);
        $this->assertSame(['posted_cents' => 5100, 'reserved_cents' => 5000, 'available_cents' => 100], $w->settle($second->id));
        $bill->update(['actual_cost' => '12.00', 'billed_at' => now()->addSecond()]);
        $this->assertSame(['posted_cents' => 4880, 'reserved_cents' => 5000, 'available_cents' => -120],$w->settle($second->id));
        $this->assertFalse($gate->evaluateDispatch($o3->fresh())['allowed']);

    }
}
