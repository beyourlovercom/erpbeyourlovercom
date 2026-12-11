<?php

namespace Tests\Feature\B2b;

use App\Models\Role;
use App\Models\User;
use App\Modules\B2b\Application\OriginalXlsPriceExport;
use App\Modules\B2b\Application\ProductStandardPrice;
use App\Modules\Customers\Infrastructure\Models\Company;
use App\Modules\Orders\Infrastructure\Models\OrderCollaborationPartner;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductExternalReference;
use App\Modules\Products\Infrastructure\Models\ProductMedia;
use App\Modules\Products\Infrastructure\Models\ProductParameterSubmission;
use App\Modules\Products\Infrastructure\Models\ProductProviderSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\MemoryDrawing;
use PhpOffice\PhpSpreadsheet\Writer\Xls;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

final class PricingCenterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function user(array $keys): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $role = Role::query()->create(['key' => 'b2b-'.uniqid(), 'label' => 'B2B test']);
        foreach ($keys as $key) {
            $role->permissions()->firstOrCreate(['key' => $key], ['label' => $key]);
        }
        $user->roles()->attach($role);

        return $user;
    }

    private function book(string $kind = 'standard'): int
    {
        return (int) DB::table('b2b_price_books')->where('kind', $kind)->value('id');
    }

    private function row(Product $p, array $prices): array
    {
        return ['product_id' => $p->id, ...$prices];
    }

    private function submit(User $user, int $book, array $rows, ?int $base = null, array $other = []): int
    {
        return $this->actingAs($user)->postJson("/b2b/data/books/$book/submit", [
            'base_revision_id' => $base, 'currency' => 'USD', 'rows' => $rows, 'warehouse_ids' => [], ...$other,
        ])->assertCreated()->json('revision_id');
    }

    private function approve(User $user, int $book, int $rev): void
    {
        $this->actingAs($user)->postJson("/b2b/data/books/$book/review", ['revision_id' => $rev, 'approve' => true, 'note' => 'Confirmed synthetic prices'])->assertOk();
    }

    public function test_standard_approval_partner_reference_and_public_version_isolation(): void
    {
        $staff = $this->user(['module.b2b']);
        $admin = $this->user(['module.b2b', 'b2b.approve', 'b2b.partner.view', 'b2b.partner.operate']);
        $ops = $this->user(['b2b.partner.view', 'b2b.partner.operate']);
        $stranger = $this->user(['orders.view']);
        $product = Product::query()->create(['sku' => 'TEST-B2B-SF036C', 'name' => 'Synthetic product', 'brand' => 'Example', 'standard_purchase_cost' => 1.23, 'is_active' => true]);
        $book = $this->book();
        $draft = $this->submit($staff, $book, [$this->row($product, ['msrp' => '69', 'wholesale_price' => '25', 'distributor_price' => '17'])]);
        $this->actingAs($stranger)->postJson("/b2b/data/books/$book/review", ['revision_id' => $draft, 'approve' => true, 'note' => 'not authorized'])->assertForbidden();
        $this->actingAs($staff)->postJson("/b2b/data/books/$book/review", ['revision_id' => $draft, 'approve' => true, 'note' => 'already published'])->assertConflict();
        $this->actingAs($ops)->getJson('/b2b/data/products?kind=partner&search=TEST-B2B-SF036C')->assertOk()->assertJsonPath('products.0.reference.distributor_price', '17.00');

        $this->actingAs($ops)->getJson('/b2b/data/products?kind=partner&search=TEST-B2B-SF036C')->assertOk()->assertJsonPath('products.0.reference.distributor_price', '17.00')->assertJsonMissingPath('products.0.wholesale_price');
        $this->getJson("/b2b/data/books/$book")->assertForbidden();
        $this->get('/b2b')->assertForbidden();
        $partner = OrderCollaborationPartner::query()->where('code', 'AMAZON_JENNY')->firstOrFail();
        $pid = $this->postJson('/b2b/data/books', ['kind' => 'partner', 'entity_id' => $partner->id])->assertCreated()->json('book.id');
        $fees = ['operation_cost' => '1', 'estimated_shipping' => '12', 'tier_1' => '8', 'tier_2' => '7', 'tier_3' => '6', 'tier_4' => '5', 'promotion_price' => '1', 'promotion_enabled' => true, 'effective_month' => now('Asia/Shanghai')->format('Y-m')];
        $pRev = $this->submit($ops, $pid, [$this->row($product, ['unit_price' => '18', 'reference_revision_id' => $draft])], null, ['fees' => $fees]);
        $this->actingAs($ops)->postJson("/b2b/data/books/$pid/share", ['revoke' => false])->assertUnprocessable();
        $this->approve($admin, $pid, $pRev);
        $path = $this->actingAs($ops)->postJson("/b2b/data/books/$pid/share", ['revoke' => false])->assertOk()->json('path');
        $token = explode('#', $path)[1];
        $this->assertSame(hash('sha256', $token), DB::table('b2b_price_books')->where('id', $pid)->value('share_digest'));
        $this->actingAs($stranger)->getJson("/b2b/data/books/$pid")->assertForbidden();
        $this->postJson('/b2b/shared/data', ['token' => $token])->assertOk()->assertJsonPath('rows.0.unit_price', '18.00')->assertJsonMissingPath('rows.0.reference_price')->assertJsonMissingPath('rows.0.product_id')->assertJsonMissingPath('fees.operation_cost')->assertJsonMissingPath('rows.0.standard_purchase_cost');
        $new = $this->submit($staff, $book, [$this->row($product, ['msrp' => '70', 'wholesale_price' => '26', 'distributor_price' => '19'])], $draft);

        $this->actingAs($ops)->getJson('/b2b/data/products?kind=partner&search=TEST-B2B-SF036C')->assertJsonPath('products.0.reference.distributor_price', '19.00');
        $this->postJson('/b2b/shared/data', ['token' => $token])->assertJsonPath('rows.0.unit_price', '18.00');
        $pNew = $this->submit($ops, $pid, [$this->row($product, ['unit_price' => '21', 'reference_revision_id' => $new])], $pRev, ['fees' => $fees]);
        $this->postJson('/b2b/shared/data', ['token' => $token])->assertJsonPath('rows.0.unit_price', '18.00');
        $this->approve($admin, $pid, $pNew);
        $this->postJson('/b2b/shared/data', ['token' => $token])->assertJsonPath('rows.0.unit_price', '21.00');
        $this->actingAs($ops)->postJson("/b2b/data/books/$pid/share", ['revoke' => true])->assertOk();
        $this->postJson('/b2b/shared/data', ['token' => $token])->assertNotFound();
        $this->assertDatabaseCount('b2b_price_revisions', 4);
    }

    public function test_dealer_scope_stale_base_and_unpublished_standard_book(): void
    {
        $a = $this->user(['module.b2b']);
        $b = $this->user(['module.b2b']);
        $admin = $this->user(['module.b2b', 'b2b.approve']);
        $company = Company::query()->create(['name' => 'Synthetic Dealer A', 'owner_id' => $a->id, 'status' => 'prospect']);
        $id = $this->actingAs($a)->postJson('/b2b/data/books', ['kind' => 'dealer', 'entity_id' => $company->id])->assertCreated()->json('book.id');
        $this->actingAs($b)->getJson('/b2b/data/books?kind=dealer')->assertJsonCount(0, 'books');
        $this->getJson("/b2b/data/books/$id")->assertForbidden();
        $this->postJson('/b2b/data/books', ['kind' => 'dealer', 'entity_id' => $company->id])->assertForbidden();
        $p = Product::query()->create(['sku' => 'TEST-B2B-2', 'name' => 'Synthetic 2', 'is_active' => true]);
        $rev = $this->submit($a, $id, [$this->row($p, ['unit_price' => '10'])]);
        $this->postJson("/b2b/data/books/$id/submit", ['currency' => 'USD', 'rows' => [$this->row($p, ['unit_price' => '15'])]])->assertConflict();

        $this->actingAs($a)->postJson("/b2b/data/books/$id/submit", ['currency' => 'USD', 'rows' => [$this->row($p, ['unit_price' => '15'])]])->assertConflict();
        $this->postJson('/b2b/data/books/'.$this->book().'/share', ['revoke' => false])->assertUnprocessable();
        $company->update(['owner_id' => $b->id]);
        $this->getJson("/b2b/data/books/$id")->assertForbidden();
        $this->actingAs($b)->getJson("/b2b/data/books/$id")->assertOk();
        $this->get('/b2b/shared')->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive')->assertHeader('Referrer-Policy', 'no-referrer');
    }

    public function test_general_catalogue_all_approved_products_and_stable_share_are_isolated(): void
    {
        $staff = $this->user(['module.b2b']);
        $admin = $this->user(['module.b2b', 'b2b.approve']);
        $outsider = $this->user(['orders.view']);
        $book = $this->book();
        $rows = [];
        for ($i = 1; $i <= 55; $i++) {
            $p = Product::query()->create(['sku' => 'GENERAL-'.str_pad((string) $i, 3, '0', STR_PAD_LEFT), 'name' => 'Catalogue product '.$i, 'brand' => 'BeYourLover', 'is_active' => true, 'standard_purchase_cost' => 1.23]);
            $rows[] = $this->row($p, ['msrp' => '69', 'wholesale_price' => '25', 'distributor_price' => '17']);
        }
        $this->actingAs($outsider)->getJson('/b2b/data/approved-catalogue')->assertForbidden();
        $this->actingAs($staff)->getJson('/b2b/data/approved-catalogue')->assertJsonCount(0, 'products');
        $this->postJson("/b2b/data/books/$book/share", ['revoke' => false])->assertUnprocessable();
        $draft = $this->submit($staff, $book, $rows, null, ['terms' => ['wholesale_moq' => 20, 'payment' => 'Approved terms']]);
        $this->assertDatabaseHas('b2b_price_books', ['id' => $book, 'published_revision_id' => $draft, 'pending_revision_id' => null]);
        $this->assertDatabaseHas('b2b_price_revisions', ['id' => $draft, 'state' => 'published', 'submitted_by' => $staff->id, 'reviewed_by' => $staff->id]);

        $catalogue = $this->actingAs($staff)->getJson('/b2b/data/approved-catalogue')->assertOk()->assertJsonCount(55, 'products')->assertJsonPath('terms.wholesale_moq', 20)->json();
        $this->assertSame($draft, $catalogue['revision_id']);
        $this->postJson("/b2b/data/books/$book/share", ['revoke' => false])->assertUnprocessable();
        $link = $this->postJson('/b2b/data/brand-shares', ['brand' => 'BYL'])->assertOk()->json('path');
        $shareBook = (int) DB::table('b2b_price_books')->where('identity_key', 'brand-share:BYL')->value('id');
        $this->assertSame('/b2b/share/global', $link);
        $token = Crypt::decryptString(DB::table('b2b_price_books')->where('id', $shareBook)->value('share_ciphertext'));
        $this->postJson('/b2b/shared/data', ['token' => $token])->assertOk()->assertJsonPath('kind', 'standard')
            ->assertJsonCount(55, 'rows')->assertJsonPath('rows.0.tiers.distributor_price', '17.00')
            ->assertJsonMissingPath('rows.0.product_id')->assertJsonMissingPath('rows.0.unit_price')
            ->assertJsonMissingPath('rows.0.standard_purchase_cost')->assertJsonMissingPath('rows.0.reference_price')
            ->assertJsonPath('terms.wholesale_moq', 20)->assertJsonCount(0, 'warehouses')->assertJsonPath('fees', null);
        $company = Company::query()->create(['name' => 'General test dealer', 'owner_id' => $staff->id, 'status' => 'prospect']);
        $dealer = $this->postJson('/b2b/data/books', ['kind' => 'dealer', 'entity_id' => $company->id])->assertCreated()->json('book.id');
        $this->getJson("/b2b/data/books/$dealer")->assertJsonPath('default_terms.wholesale_moq', 20);
        $selected = array_map(fn ($p) => ['product_id' => $p['id'], 'unit_price' => $p['reference']['distributor_price'], 'reference_revision_id' => $p['reference']['revision_id']], $catalogue['products']);
        $selected[0]['unit_price'] = '15';
        $dealerRevision = $this->submit($staff, $dealer, $selected);

        $this->actingAs($staff)->getJson("/b2b/data/books/$dealer")->assertJsonCount(55, 'published.payload.rows')->assertJsonPath('published.payload.terms.wholesale_moq', 20)->assertJsonPath('published.payload.rows.0.unit_price', '15.00');
        $rows[0]['distributor_price'] = '19';
        $next = $this->submit($staff, $book, $rows, $draft);
        $this->postJson('/b2b/shared/data', ['token' => $token])->assertJsonPath('rows.0.tiers.distributor_price', '19.00');
        $this->actingAs($staff)->postJson("/b2b/data/books/$shareBook/existing-share")->assertJsonPath('path', $link);
        $this->postJson('/b2b/shared/data', ['token' => $token])->assertJsonPath('rows.0.tiers.distributor_price', '19.00')->assertJsonPath('terms.wholesale_moq', 20);
        $this->getJson("/b2b/data/books/$dealer")->assertJsonPath('published.payload.rows.0.unit_price', '15.00');
        Product::query()->whereKey($rows[54]['product_id'])->update(['is_active' => false]);
        $this->getJson('/b2b/data/approved-catalogue')->assertJsonCount(54, 'products');
        $this->postJson('/b2b/shared/data', ['token' => $token])->assertJsonCount(54, 'rows');
        $this->actingAs($outsider)->postJson("/b2b/data/books/$shareBook/existing-share")->assertForbidden();
        $this->actingAs($staff)->postJson("/b2b/data/books/$shareBook/share", ['revoke' => true])->assertOk();
        $this->postJson('/b2b/shared/data', ['token' => $token])->assertNotFound();
    }

    public function test_v3_brand_links_dynamic_all_custom_and_sparse_override_isolation(): void
    {
        $staff = $this->user(['module.b2b']);
        $outsider = $this->user(['orders.view']);
        $book = $this->book();
        $a = Product::query()->create(['sku' => 'V3-BYL', 'name' => 'Brand A', 'brand' => 'BeYourLover', 'is_active' => true]);
        $b = Product::query()->create(['sku' => 'V3-M', 'name' => 'Brand M', 'brand' => 'BeYourLover', 'is_active' => true]);
        $c = Product::query()->create(['sku' => 'V3-NEW', 'name' => 'New M', 'brand' => 'BeYourLover', 'is_active' => true]);
        $rows = [
            $this->row($a, ['catalogue_brand' => 'BYL', 'msrp' => '69', 'wholesale_price' => '25', 'distributor_price' => '17']),
            $this->row($b, ['catalogue_brand' => 'MOMONII', 'msrp' => '99', 'wholesale_price' => '35', 'distributor_price' => '27']),
        ];
        $rev = $this->submit($staff, $book, $rows, null, ['terms' => ['wholesale_moq' => 20]]);
        $this->actingAs($outsider)->postJson('/b2b/data/brand-shares', ['brand' => 'BYL'])->assertForbidden();
        $byl = $this->actingAs($staff)->postJson('/b2b/data/brand-shares', ['brand' => 'BYL'])->assertOk()->json('path');
        $m = $this->postJson('/b2b/data/brand-shares', ['brand' => 'MOMONII'])->assertOk()->json('path');
        $this->assertNotSame($byl, $m);
        $this->postJson('/b2b/data/brand-shares', ['brand' => 'BYL'])->assertJsonPath('path', $byl);
        $this->assertSame('/b2b/share/global', $byl);
        $this->assertSame('/b2b/share/m', $m);
        $tokenA = Crypt::decryptString(DB::table('b2b_price_books')->where('identity_key', 'brand-share:BYL')->value('share_ciphertext'));
        $tokenM = Crypt::decryptString(DB::table('b2b_price_books')->where('identity_key', 'brand-share:MOMONII')->value('share_ciphertext'));
        $this->postJson('/b2b/shared/data', ['slug' => 'global'])->assertOk()->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.sku', $a->sku);
        $this->postJson('/b2b/shared/data', ['slug' => 'm'])->assertOk()->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.sku', $b->sku);
        $this->postJson('/b2b/shared/data', ['token' => $tokenA])->assertOk()->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.sku', $a->sku);
        $this->postJson('/b2b/shared/data', ['token' => $tokenM])->assertOk()->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.sku', $b->sku)->assertJsonPath('rows.0.brand', 'MOMONII');
        $this->postJson('/b2b/shared/image', ['token' => $tokenA, 'sku' => $b->sku])->assertNotFound();
        $makeDealer = function ($name) use ($staff) {
            $company = Company::query()->create(['name' => $name, 'owner_id' => $staff->id, 'status' => 'prospect']);

            return $this->actingAs($staff)->postJson('/b2b/data/books', ['kind' => 'dealer', 'entity_id' => $company->id])->assertCreated()->json('book.id');
        };
        $all = $makeDealer('All inherited');
        $custom = $makeDealer('Custom inherited');
        $legacy = $makeDealer('Legacy snapshot');
        $policy = ['scope' => 'all', 'selected_ids' => [], 'excluded_ids' => [], 'inherit_terms' => true];
        $allRev = $this->submit($staff, $all, [['product_id' => $a->id, 'sku' => $a->sku, 'unit_price' => '15']], null, ['policy' => $policy]);
        $stored = json_decode(DB::table('b2b_price_revisions')->where('id', $allRev)->value('payload'), true);
        $this->assertCount(1, $stored['rows']);
        $this->assertSame('all', $stored['policy']['scope']);
        $this->submit($staff, $custom, [], null, ['policy' => [...$policy, 'scope' => 'custom', 'selected_ids' => [$b->id]]]);
        $this->submit($staff, $legacy, [$this->row($a, ['unit_price' => '12'])]);
        $links = [];
        foreach ([$all, $custom, $legacy] as $id) {
            $links[$id] = $this->postJson("/b2b/data/books/$id/share", ['revoke' => false, 'reuse' => true])->assertOk()->json('path');
        }
        $this->postJson("/b2b/data/books/$all/share", ['revoke' => false, 'reuse' => true])->assertJsonPath('path', $links[$all]);
        $rows[0]['distributor_price'] = '19';
        $rows[1]['distributor_price'] = '29';
        $rows[] = $this->row($c, ['catalogue_brand' => 'MOMONII', 'msrp' => '49', 'wholesale_price' => '15', 'distributor_price' => '9']);
        $next = $this->submit($staff, $book, $rows, $rev, ['terms' => ['wholesale_moq' => 30]]);
        $this->postJson('/b2b/shared/data', ['token' => $tokenA])->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.tiers.distributor_price', '19.00');
        $this->postJson('/b2b/shared/data', ['token' => $tokenM])->assertJsonCount(2, 'rows');
        $allToken = explode('#', $links[$all])[1];
        $this->postJson('/b2b/shared/data', ['token' => $allToken])->assertOk()->assertJsonCount(3, 'rows')
            ->assertJsonPath('rows.0.unit_price', '15.00')->assertJsonPath('rows.1.unit_price', '29.00')
            ->assertJsonPath('rows.2.unit_price', '9.00')->assertJsonPath('terms.wholesale_moq', 30)
            ->assertJsonMissingPath('rows.0.product_id')->assertJsonMissingPath('policy');
        $this->postJson('/b2b/shared/data', ['token' => explode('#', $links[$custom])[1]])->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.unit_price', '29.00');
        $this->postJson('/b2b/shared/data', ['token' => explode('#', $links[$legacy])[1]])->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.unit_price', '12.00');
        $this->getJson("/b2b/data/books/$all")->assertJsonCount(3, 'published.payload.rows')->assertJsonCount(1, 'published.payload.override_rows');
        $this->submit($staff, $all, [], $allRev, ['policy' => [...$policy, 'excluded_ids' => [$b->id]]]);
        $this->postJson('/b2b/shared/data', ['token' => $allToken])->assertJsonCount(2, 'rows')->assertJsonPath('rows.0.unit_price', '19.00');
        $rows[0]['catalogue_brand'] = 'MOMONII';
        $this->postJson("/b2b/data/books/$book/submit", ['base_revision_id' => $next, 'currency' => 'USD', 'rows' => $rows])->assertUnprocessable();
        $this->postJson('/b2b/shared/data', ['token' => $tokenA])->assertJsonCount(1, 'rows');
        $mId = DB::table('b2b_price_books')->where('identity_key', 'brand-share:MOMONII')->value('id');
        $this->postJson("/b2b/data/books/$mId/share", ['revoke' => true])->assertOk();
        $this->postJson('/b2b/shared/data', ['token' => $tokenM])->assertNotFound();
        $this->postJson('/b2b/shared/data', ['token' => $tokenA])->assertOk();
    }

    public function test_dropshipping_fourth_tier_dynamic_customer_overrides_and_public_privacy(): void
    {
        $staff = $this->user(['module.b2b']);
        $outsider = $this->user(['orders.view']);
        $book = $this->book();
        $a = Product::query()->create(['sku' => 'DROP-A', 'name' => 'Synthetic A', 'brand' => 'MOMONII', 'is_active' => true]);
        $b = Product::query()->create(['sku' => 'DROP-B', 'name' => 'Synthetic B', 'brand' => 'MOMONII', 'is_active' => true]);
        $rows = [
            $this->row($a, ['catalogue_brand' => 'MOMONII', 'msrp' => '69', 'wholesale_price' => '37', 'distributor_price' => '30']),
            $this->row($b, ['catalogue_brand' => 'MOMONII', 'msrp' => '109', 'wholesale_price' => '75', 'distributor_price' => '62']),
        ];
        $rev = $this->submit($staff, $book, $rows);
        $this->getJson("/b2b/data/books/$book")->assertJsonPath('published.payload.rows.0.dropshipping_price', '38.00')->assertJsonPath('published.payload.rows.1.dropshipping_price', '70.00')->assertJsonPath('published.payload.terms.dropshipping_markup', '8.00');
        $this->postJson('/b2b/data/brand-shares', ['brand' => 'MOMONII'])->assertOk();
        $this->postJson('/b2b/shared/data', ['slug' => 'm'])->assertOk()->assertJsonPath('rows.0.tiers.dropshipping_price', '38.00')->assertJsonMissingPath('terms.dropshipping_markup');
        $company = Company::query()->create(['name' => 'Synthetic dropshipping', 'owner_id' => $staff->id, 'status' => 'prospect']);
        $dealer = $this->postJson('/b2b/data/books', ['kind' => 'dealer', 'entity_id' => $company->id])->assertCreated()->json('book.id');
        $policy = ['scope' => 'all', 'selected_ids' => [], 'excluded_ids' => [], 'inherit_terms' => true, 'price_mode' => 'dropshipping'];
        $dr = $this->submit($staff, $dealer, [], null, ['policy' => $policy]);
        $path = $this->postJson("/b2b/data/books/$dealer/share", ['revoke' => false, 'reuse' => true])->assertOk()->json('path');
        $token = explode('#', $path)[1];
        $request = fn () => $this->postJson('/b2b/shared/data', ['token' => $token])->assertOk();
        $request()->assertJsonPath('price_mode', 'dropshipping')->assertJsonPath('rows.0.unit_price', '38.00')->assertJsonPath('rows.0.moq', 1)->assertJsonPath('rows.0.tiers.msrp', '69.00')->assertJsonPath('rows.0.tiers.distributor_price', '30.00')->assertJsonPath('rows.0.tiers.wholesale_price', '37.00')->assertJsonMissingPath('rows.0.dropshipping_markup')->assertJsonMissingPath('terms.dropshipping_markup')->assertJsonMissingPath('policy');
        $dr = $this->submit($staff, $dealer, [['product_id' => $b->id, 'sku' => $b->sku, 'dropshipping_markup' => '6.50']], $dr, ['policy' => [...$policy, 'dropshipping_markup' => '10']]);
        $request()->assertJsonPath('rows.0.unit_price', '40.00')->assertJsonPath('rows.1.unit_price', '68.50');
        $rows[0]['distributor_price'] = '31.25';
        $rows[1]['distributor_price'] = '63';
        $next = $this->submit($staff, $book, $rows, $rev, ['terms' => ['dropshipping_markup' => '9']]);
        $request()->assertJsonPath('rows.0.unit_price', '41.25')->assertJsonPath('rows.1.unit_price', '69.50');
        $this->getJson("/b2b/data/books/$book")->assertJsonPath('published.payload.rows.0.dropshipping_price', '40.25');
        $this->postJson("/b2b/data/books/$dealer/submit", ['base_revision_id' => $dr, 'currency' => 'USD', 'policy' => $policy, 'rows' => [['product_id' => $b->id, 'sku' => $b->sku, 'dropshipping_markup' => '6', 'unit_price' => '65']]])->assertUnprocessable();
        $dr = $this->submit($staff, $dealer, [], $dr, ['policy' => [...$policy, 'public_price_columns' => ['wholesale_price', 'distributor_price']]]);
        $request()->assertJsonPath('rows.0.tiers.wholesale_price', '37.00')->assertJsonPath('rows.0.tiers.distributor_price', '31.25')->assertJsonMissingPath('rows.0.tiers.msrp')->assertJsonMissingPath('rows.0.unit_price')->assertJsonPath('show_unit_price', false);
        $this->postJson("/b2b/data/books/$dealer/submit", ['base_revision_id' => $dr, 'currency' => 'USD', 'policy' => [...$policy, 'public_price_columns' => []], 'rows' => []])->assertUnprocessable();
        $dr = $this->submit($staff, $dealer, [['product_id' => $b->id, 'sku' => $b->sku, 'unit_price' => '65']], $dr, ['policy' => [...$policy, 'dropshipping_public_tiers' => 'none']]);
        $request()->assertJsonPath('rows.0.unit_price', '40.25')->assertJsonPath('rows.1.unit_price', '65.00')->assertJsonMissingPath('rows.0.tiers');
        $export = $this->get("/b2b/data/books/$dealer/export")->assertOk();
        $temp = tempnam(sys_get_temp_dir(), 'dropship-export-');
        try {
            file_put_contents($temp, $export->streamedContent());
            $sheet = IOFactory::createReader('Xlsx')->load($temp)->getActiveSheet();
            $this->assertSame('Dropshipping Price (USD)', $sheet->getCell('C1')->getValue());
            $this->assertEquals(40.25, $sheet->getCell('C2')->getValue());
            $this->assertEquals(65.00, $sheet->getCell('C3')->getValue());
            $this->assertSame('1', $sheet->getCell('D2')->getValue());
        } finally {
            @unlink($temp);
        }
        $this->actingAs($outsider)->get("/b2b/data/books/$dealer/export")->assertForbidden();
        $this->actingAs($staff)->get("/b2b/data/books/$book/export?brand=MOMONII")->assertOk();
        $this->postJson('/b2b/shared/data', ['slug' => 'm'])->assertOk()->assertJsonPath('rows.0.tiers.distributor_price', '31.25')->assertJsonPath('rows.0.tiers.dropshipping_price', '40.25');
    }

    public function test_public_discover_only_uses_exact_published_production_product_permalink(): void
    {
        config(['services.woocommerce.url' => 'https://www.beyourlover.com', 'services.woocommerce.connection_key' => 'beyourlover.com']);
        $staff = $this->user(['module.b2b']);
        $p = Product::query()->create(['sku' => 'DISCOVER-PROBE', 'name' => 'Synthetic', 'brand' => 'BeYourLover', 'is_active' => true]);
        $this->submit($staff, $this->book(), [$this->row($p, ['catalogue_brand' => 'BYL', 'msrp' => '69', 'wholesale_price' => '25', 'distributor_price' => '17'])]);
        $this->postJson('/b2b/data/brand-shares', ['brand' => 'BYL'])->assertOk();
        $request = fn () => $this->postJson('/b2b/shared/data', ['slug' => 'global'])->assertOk();
        $request()->assertJsonMissingPath('rows.0.product_url');
        DB::table('product_external_references')->insert(['product_id' => $p->id, 'provider' => 'woocommerce', 'connection_key' => 'beyourlover.com', 'reference_type' => 'product', 'reference' => '9118', 'created_at' => now(), 'updated_at' => now()]);
        $snapshot = ProductProviderSnapshot::create(['product_id' => $p->id, 'provider' => 'woocommerce', 'connection_key' => 'beyourlover.com', 'remote_product_id' => '9118', 'provider_sku' => $p->sku, 'provider_status' => 'publish', 'permalink' => 'https://www.beyourlover.com/product/synthetic-discover/', 'payload_hash' => str_repeat('a', 64), 'last_synced_at' => now()]);
        $request()->assertJsonPath('rows.0.product_url', 'https://www.beyourlover.com/product/synthetic-discover/');
        $snapshot->update(['provider_sku' => null]);
        $request()->assertJsonPath('rows.0.product_url', 'https://www.beyourlover.com/product/synthetic-discover/');
        $snapshot->update(['provider_sku' => $p->sku]);
        foreach ([
            ['provider_status' => 'draft'],
            ['provider_status' => 'private'],
            ['provider_status' => 'publish', 'provider_sku' => 'OTHER-SKU'],
            ['provider_sku' => $p->sku, 'remote_product_id' => '9999'],
            ['remote_product_id' => '9118', 'permalink' => 'https://dev.beyourlover.com/product/test/'],
            ['permalink' => 'https://www.beyourlover.com.evil.example/product/test/'],
            ['permalink' => 'javascript:alert(1)'],
            ['permalink' => null],
        ] as $change) {
            $snapshot->update($change);
            $request()->assertJsonMissingPath('rows.0.product_url');
        }
    }

    public function test_published_brand_share_uses_private_exact_workbook_thumbnail_fallback(): void
    {
        Storage::fake('local');
        $staff = $this->user(['module.b2b']);
        $a = Product::query()->create(['sku' => 'WB-FALLBACK-A', 'name' => 'Synthetic A', 'brand' => 'BeYourLover', 'is_active' => true]);
        $b = Product::query()->create(['sku' => 'WB-FALLBACK-B', 'name' => 'Synthetic B', 'brand' => 'BeYourLover', 'is_active' => true]);
        $path = 'b2b-source-workbooks/12345678-1234-1234-1234-123456789abc.xls';
        $im = imagecreatetruecolor(2, 2);
        ob_start();
        imagejpeg($im);
        $jpeg = ob_get_clean();
        Storage::disk('local')->put($path.'.images/1.jpg', $jpeg);
        Storage::disk('local')->put($path.'.images/2.jpg', $jpeg);
        DB::table('b2b_source_workbooks')->insert(['brand' => 'BYL', 'filename' => 'test.xls', 'extension' => 'xls',
            'sha256' => str_repeat('a', 64), 'size_bytes' => 1, 'storage_path' => $path, 'uploaded_by' => $staff->id,
            'preview' => json_encode(['rows' => [
                ['product_id' => null, 'sku' => $a->sku, 'images' => [['id' => '1']]],
                ['product_id' => $b->id, 'sku' => $b->sku, 'images' => [['id' => '2']]],
            ]]), 'created_at' => now(), 'updated_at' => now()]);
        $this->submit($staff, $this->book(), [$this->row($a, ['catalogue_brand' => 'BYL', 'msrp' => '69', 'wholesale_price' => '25', 'distributor_price' => '17']), $this->row($b, ['catalogue_brand' => 'MOMONII', 'msrp' => '99', 'wholesale_price' => '35', 'distributor_price' => '27'])]);
        $this->postJson('/b2b/data/brand-shares', ['brand' => 'BYL'])->assertOk();
        $this->postJson('/b2b/data/brand-shares', ['brand' => 'MOMONII'])->assertOk();
        $this->postJson('/b2b/shared/data', ['slug' => 'global'])->assertOk()->assertJsonPath('rows.0.has_image', true)->assertJsonMissingPath('rows.0.storage_path');
        $this->postJson('/b2b/shared/image', ['slug' => 'global', 'sku' => $a->sku])->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->postJson('/b2b/shared/image', ['slug' => 'global', 'sku' => $b->sku])->assertNotFound();
        $this->postJson('/b2b/shared/data', ['slug' => 'm'])->assertOk()->assertJsonPath('rows.0.has_image', false);
        $this->postJson('/b2b/shared/image', ['slug' => 'm', 'sku' => $b->sku])->assertNotFound();
    }

    public function test_short_share_password_alias_collision_and_legacy_protection(): void
    {
        $staff = $this->user(['module.b2b']);
        $outsider = $this->user(['orders.view']);
        $p = Product::query()->create(['sku' => 'SHORT-PROBE', 'name' => 'Synthetic', 'brand' => 'BeYourLover', 'is_active' => true]);
        $this->submit($staff, $this->book(), [$this->row($p, ['msrp' => '69', 'wholesale_price' => '25', 'distributor_price' => '17'])]);
        $make = function ($name) use ($staff, $p) {
            $company = Company::query()->create(['name' => $name, 'owner_id' => $staff->id, 'status' => 'prospect']);
            $book = $this->actingAs($staff)->postJson('/b2b/data/books', ['kind' => 'dealer', 'entity_id' => $company->id])->assertCreated()->json('book.id');
            $this->submit($staff, $book, [$this->row($p, ['unit_price' => '15'])]);

            return $book;
        };
        $a = $make('Short dealer A');
        $b = $make('Short dealer B');
        $legacy = $this->postJson("/b2b/data/books/$a/share", ['revoke' => false])->assertOk()->json('path');
        $token = explode('#', $legacy)[1];
        $config = ['slug' => 'cy', 'password_action' => 'set', 'password' => 'Synthetic-Test-987'];
        $this->actingAs($outsider)->postJson("/b2b/data/books/$a/short-share", $config)->assertForbidden();
        $this->actingAs($staff)->postJson("/b2b/data/books/$a/short-share", $config)->assertOk()->assertJsonPath('book.share_slug', 'cy')->assertJsonPath('book.share_password_required', true)->assertJsonMissingPath('book.share_password_hash');
        $this->postJson("/b2b/data/books/$b/short-share", ['slug' => 'cy', 'password_action' => 'keep'])->assertUnprocessable();
        $this->postJson("/b2b/data/books/$b/short-share", ['slug' => 'global', 'password_action' => 'keep'])->assertUnprocessable();
        $this->postJson("/b2b/data/books/$a/existing-share")->assertJsonPath('path', '/b2b/share/cy');
        $this->get('/b2b/share/cy')->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');
        $this->postJson('/b2b/shared/data', ['slug' => 'cy'])->assertUnauthorized();
        $this->postJson('/b2b/shared/data', ['token' => $token])->assertUnauthorized();
        $this->postJson('/b2b/shared/image', ['slug' => 'cy', 'sku' => $p->sku])->assertUnauthorized();
        $this->postJson('/b2b/shared/data', ['slug' => 'cy', 'password' => 'wrong'])->assertUnauthorized();
        $this->postJson('/b2b/shared/data', ['slug' => 'cy', 'password' => $config['password']])->assertOk()->assertJsonPath('rows.0.unit_price', '15.00')->assertJsonMissingPath('share_password_hash');
        $this->postJson('/b2b/shared/data', ['slug' => 'cy'])->assertOk();
        $this->postJson('/b2b/shared/data', ['token' => $token])->assertOk();
        $this->postJson("/b2b/data/books/$a/short-share", ['slug' => 'cy-new', 'password_action' => 'keep'])->assertOk();
        $this->postJson('/b2b/shared/data', ['slug' => 'cy'])->assertNotFound();
        $this->postJson('/b2b/shared/data', ['slug' => 'cy-new'])->assertUnauthorized();
        $this->postJson('/b2b/shared/data', ['token' => $token, 'password' => $config['password']])->assertOk();
        $this->postJson("/b2b/data/books/$a/share", ['revoke' => true])->assertOk();
        $this->postJson('/b2b/shared/data', ['slug' => 'cy-new'])->assertNotFound();
        $this->postJson('/b2b/shared/data', ['token' => $token])->assertNotFound();
    }

    public function test_legacy_pending_standard_can_be_resolved_by_its_authorized_operator_only(): void
    {
        $staff = $this->user(['module.b2b']);
        $outsider = $this->user(['orders.view']);
        $book = $this->book();
        $p = Product::query()->create(['sku' => 'LEGACY-DIRECT', 'name' => 'Synthetic', 'is_active' => true]);
        $row = $this->row($p, ['msrp' => '69', 'wholesale_price' => '25', 'distributor_price' => '17']);
        $rev = $this->submit($staff, $book, [$row]);
        // Synthetic pre-upgrade pending snapshot; no production migration.
        DB::table('b2b_price_revisions')->where('id', $rev)->update(['state' => 'pending', 'reviewed_by' => null, 'reviewed_at' => null]);
        DB::table('b2b_price_books')->where('id', $book)->update(['published_revision_id' => null, 'pending_revision_id' => $rev]);
        $request = ['revision_id' => $rev, 'approve' => true, 'note' => 'Owner confirms legacy version'];
        $this->actingAs($outsider)->postJson("/b2b/data/books/$book/review", $request)->assertForbidden();
        $this->actingAs($staff)->getJson("/b2b/data/books/$book")->assertJsonPath('published', null);
        $this->postJson("/b2b/data/books/$book/review", $request)->assertOk();
        $this->getJson("/b2b/data/books/$book")->assertJsonPath('published.id', $rev)->assertJsonPath('pending', null);
    }

    public function test_xls_and_xlsx_original_layout_preview_never_publishes(): void
    {
        $user = $this->user(['module.b2b']);
        Product::query()->create(['sku' => 'MATCH-01', 'name' => 'Canonical match', 'is_active' => true]);
        $this->actingAs($user);
        foreach (['xls', 'xlsx'] as $ext) {
            $sheet = new Spreadsheet;
            $sheet->getActiveSheet()->fromArray([
                ['Synthetic Price List 2026'],
                ['Name', 'Model', 'Image', 'Specifications', 'Key Features', "Recommend\nMSRP (US$)", 'Wholesale Price (US$)', 'Distributor Price (US$)'],
                ['Source', ' MATCH-01 ', '', 'Synthetic spec', 'Synthetic feature', 69, 25.49, 16.99],
                ['Unknown', 'MISSING-01', '', '', '', 69, 25.49, 16.99],
                ['Name', 'Model', 'Image', 'Specifications', 'Key Features', 'MSRP (US$)', 'Wholesale Price (US$)', 'Distributor Price (US$)'],
                ['Dup', 'DUP-01', '', '', '', 10, 5, 3], ['Dup', 'DUP-01', '', '', '', 11, 6, 4],
            ]);
            $path = tempnam(sys_get_temp_dir(), 'b2b-test-');
            try {
                ($ext === 'xls' ? new Xls($sheet) : new Xlsx($sheet))->save($path);
                $response = $this->post('/b2b/data/import-preview', ['file' => new UploadedFile($path, "synthetic.$ext", null, null, true)], ['Accept' => 'application/json']);
                $response->assertOk()->assertJsonCount(2, 'rows')->assertJsonPath('rows.0.sku', 'MATCH-01')->assertJsonPath('rows.0.distributor_price', '16.99')->assertJsonPath('rows.1.product_id', null)->assertJsonCount(2, 'issues');
                $this->assertDatabaseCount('b2b_price_revisions', 0);
            } finally {
                @unlink($path);
                $sheet->disconnectWorksheets();
            }
        }
    }

    public function test_dealer_public_tiers_terms_image_and_share_identity_are_scoped(): void
    {
        Storage::fake('local');
        $sales = $this->user(['module.b2b']);
        $admin = $this->user(['module.b2b', 'b2b.approve']);
        $p = Product::query()->create(['sku' => 'VISUAL-01', 'name' => 'Synthetic catalogue product', 'is_active' => true, 'brand' => 'Example']);
        $other = Product::query()->create(['sku' => 'VISUAL-02', 'name' => 'Not in quote', 'is_active' => true]);
        foreach ([$p, $other] as $item) {
            $path = 'products/'.$item->id.'/catalogue.png';
            Storage::disk('local')->put($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScLbtAAAAABJRU5ErkJggg=='));
            ProductMedia::query()->create(['product_id' => $item->id, 'provider' => 'erp_manual', 'connection_key' => 'local', 'provider_media_key' => 'fixture-'.$item->id, 'source_url' => 'local://fixture', 'storage_path' => $path, 'mime_type' => 'image/png', 'size_bytes' => 70, 'sha256' => hash('sha256', 'fixture-'.$item->id), 'position' => 1, 'is_primary' => true]);
        }
        $standard = $this->book();
        $v = $this->submit($sales, $standard, [$this->row($p, ['msrp' => '69', 'wholesale_price' => '25', 'distributor_price' => '17', 'specifications' => 'Synthetic spec'])]);

        $company = Company::query()->create(['name' => 'Visual Dealer A', 'owner_id' => $sales->id, 'status' => 'prospect']);
        $book = $this->actingAs($sales)->postJson('/b2b/data/books', ['kind' => 'dealer', 'entity_id' => $company->id])->assertCreated()->json('book.id');
        $terms = ['show_standard_prices' => true, 'sample_moq' => 2, 'wholesale_moq' => 10, 'distributor_moq' => 50, 'lead_time' => 'Test only', 'payment' => 'Synthetic terms'];
        $revision = $this->submit($sales, $book, [$this->row($p, ['unit_price' => '16', 'moq' => 12])], null, ['terms' => $terms]);

        $path = $this->actingAs($sales)->postJson("/b2b/data/books/$book/share", ['revoke' => false])->assertOk()->json('path');
        [$url,$token] = explode('#', $path);
        $id = basename($url);
        $this->assertSame('/b2b/share/'.substr(hash('sha256', $token), 0, 24), $url);
        $this->get($url)->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')->assertSee('Pricing Standards &amp; MOQ Rules', false);
        $payload = ['token' => $token, 'share_id' => $id];
        $this->postJson('/b2b/shared/data', $payload)->assertOk()->assertJsonPath('rows.0.tiers.msrp', '69.00')->assertJsonPath('rows.0.tiers.wholesale_price', '25.00')->assertJsonPath('rows.0.tiers.distributor_price', '17.00')->assertJsonPath('rows.0.unit_price', '16.00')->assertJsonPath('rows.0.moq', 12)->assertJsonPath('terms.sample_moq', 2)->assertJsonPath('rows.0.specifications', 'Synthetic spec')->assertJsonPath('rows.0.has_image', true)->assertJsonMissingPath('rows.0.product_id')->assertJsonMissingPath('rows.0.storage_path');
        $this->postJson('/b2b/shared/data', ['token' => $token, 'share_id' => str_repeat('a', 24)])->assertNotFound();
        $this->postJson('/b2b/shared/image', [...$payload, 'sku' => $p->sku])->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->postJson('/b2b/shared/image', [...$payload, 'sku' => $other->sku])->assertNotFound();
        $this->postJson("/b2b/data/books/$book/share-expiry", ['period' => '7'])->assertOk();
        $this->travel(8)->days();
        $this->postJson('/b2b/shared/image', [...$payload, 'sku' => $p->sku])->assertNotFound();
        $this->postJson("/b2b/data/books/$book/share-expiry", ['period' => 'forever'])->assertOk();
        $this->postJson('/b2b/shared/image', [...$payload, 'sku' => $p->sku])->assertOk();
        $this->travelBack();
        $next = $this->submit($sales, $standard, [$this->row($p, ['msrp' => '70', 'wholesale_price' => '26', 'distributor_price' => '19'])], $v);

        $this->postJson('/b2b/shared/data', $payload)->assertJsonPath('rows.0.tiers.distributor_price', '17.00');
        $draft = $this->submit($sales, $book, [$this->row($p, ['unit_price' => '18'])], $revision, ['terms' => ['show_standard_prices' => false]]);
        $this->postJson('/b2b/shared/data', $payload)->assertJsonPath('rows.0.unit_price', '18.00')->assertJsonMissingPath('rows.0.tiers');
        $this->postJson('/b2b/shared/data', $payload)->assertJsonPath('rows.0.unit_price', '18.00')->assertJsonMissingPath('rows.0.tiers');
        $this->actingAs($sales)->postJson("/b2b/data/books/$book/share", ['revoke' => true])->assertOk();
        $this->postJson('/b2b/shared/image', [...$payload, 'sku' => $p->sku])->assertNotFound();
    }

    public function test_existing_share_is_recoverable_without_rotation_and_legacy_is_not_changed(): void
    {
        $sales = $this->user(['module.b2b']);
        $admin = $this->user(['module.b2b', 'b2b.approve']);
        $other = $this->user(['module.b2b']);
        $p = Product::query()->create(['sku' => 'SHARE-RECOVERY-01', 'name' => 'Synthetic', 'is_active' => true]);
        $result = $this->actingAs($sales)->postJson('/b2b/data/companies', ['name' => 'Synthetic recovery dealer', 'country_code' => 'US', 'initialize_book' => true])->assertCreated();
        $book = $result->json('book.id');
        $rev = $this->submit($sales, $book, [$this->row($p, ['unit_price' => '16'])]);

        $this->actingAs($sales)->postJson("/b2b/data/books/$book/existing-share")->assertConflict();
        $path = $this->postJson("/b2b/data/books/$book/share", ['revoke' => false])->assertOk()->json('path');
        $token = explode('#', $path)[1];
        $before = DB::table('b2b_price_books')->where('id', $book)->first();
        $this->assertNotSame($token, $before->share_ciphertext);
        $this->assertSame($token, Crypt::decryptString($before->share_ciphertext));
        $this->postJson("/b2b/data/books/$book/existing-share")->assertOk()->assertJsonPath('path', $path)->assertHeader('Cache-Control', 'no-store, private');
        $this->postJson("/b2b/data/books/$book/existing-share")->assertOk()->assertJsonPath('path', $path);
        $this->assertEquals($before, DB::table('b2b_price_books')->where('id', $book)->first());
        $this->getJson('/b2b/data/books?kind=dealer')->assertJsonMissingPath('books.0.share_ciphertext')->assertJsonMissingPath('books.0.share_digest');
        $this->actingAs($other)->postJson("/b2b/data/books/$book/existing-share")->assertForbidden();
        DB::table('b2b_price_books')->where('id', $book)->update(['share_ciphertext' => null]);
        $this->actingAs($sales)->postJson("/b2b/data/books/$book/existing-share")->assertConflict();
        $this->postJson('/b2b/shared/data', ['token' => $token])->assertOk()->assertJsonPath('rows.0.unit_price', '16.00');
        $this->postJson("/b2b/data/books/$book/share", ['revoke' => true])->assertOk();
        $this->postJson('/b2b/shared/data', ['token' => $token])->assertNotFound();
        $this->postJson("/b2b/data/books/$book/existing-share")->assertConflict();
    }

    public function test_share_expiry_presets_custom_date_and_permanent_preserve_original_link(): void
    {
        $this->travelTo(Carbon::parse('2026-12-03 12:00:00', 'UTC'));
        $sales = $this->user(['module.b2b']);
        $admin = $this->user(['module.b2b', 'b2b.approve']);
        $other = $this->user(['module.b2b']);
        $p = Product::query()->create(['sku' => 'SHARE-EXPIRY-01', 'name' => 'Synthetic expiry', 'is_active' => true]);
        $book = $this->actingAs($sales)->postJson('/b2b/data/companies', ['name' => 'Synthetic expiry dealer', 'country_code' => 'US', 'initialize_book' => true])->assertCreated()->json('book.id');
        $rev = $this->submit($sales, $book, [$this->row($p, ['unit_price' => '16'])]);

        $this->actingAs($sales);
        $endpoint = "/b2b/data/books/$book/share-expiry";
        $this->postJson($endpoint, ['period' => 'forever'])->assertConflict();
        $path = $this->postJson("/b2b/data/books/$book/share", ['revoke' => false])->assertOk()->json('path');
        $token = explode('#', $path)[1];
        $before = DB::table('b2b_price_books')->where('id', $book)->first();
        $this->assertNull($before->share_expires_at);
        $this->getJson("/b2b/data/books/$book")->assertJsonPath('book.share_active', true)->assertJsonPath('book.share_issued', true);
        foreach ([7, 30, 90, 365] as $days) {
            $this->postJson($endpoint, ['period' => (string) $days])->assertOk()->assertJsonPath('book.share_expires_at', now()->addDays($days)->toDateTimeString());
            $this->postJson("/b2b/data/books/$book/existing-share")->assertJsonPath('path', $path);
        }
        $this->postJson($endpoint, ['period' => 'custom'])->assertUnprocessable();
        $this->postJson($endpoint, ['period' => 'custom', 'expires_on' => '2026-02-30'])->assertUnprocessable();
        $this->postJson($endpoint, ['period' => 'custom', 'expires_on' => '2026-12-02'])->assertUnprocessable();
        $this->postJson($endpoint, ['period' => 'custom', 'expires_on' => '2038-12-31'])->assertUnprocessable();
        $this->postJson($endpoint, ['period' => '999'])->assertUnprocessable();
        $this->postJson($endpoint, ['period' => 'forever', 'expires_on' => '2026-12-03'])->assertUnprocessable();
        $this->actingAs($other)->postJson($endpoint, ['period' => 'forever'])->assertForbidden();
        $this->actingAs($sales)->postJson($endpoint, ['period' => 'custom', 'expires_on' => '2026-12-03'])->assertOk()->assertJsonPath('book.share_expires_at', '2026-12-03 16:00:00');
        $this->postJson('/b2b/shared/data', ['token' => $token])->assertOk();
        $this->travelTo(Carbon::parse('2026-12-03 16:00:00', 'UTC'));
        $this->postJson('/b2b/shared/data', ['token' => $token])->assertNotFound();
        $this->postJson("/b2b/data/books/$book/existing-share")->assertConflict();
        $this->getJson("/b2b/data/books/$book")->assertJsonPath('book.share_active', false)->assertJsonPath('book.share_issued', true);
        $this->postJson($endpoint, ['period' => 'forever'])->assertOk()->assertJsonPath('book.share_expires_at', null)->assertJsonPath('book.share_active', true);
        $this->postJson("/b2b/data/books/$book/existing-share")->assertJsonPath('path', $path);
        $this->travelTo(Carbon::parse('2030-01-01 00:00:00', 'UTC'));
        $this->postJson('/b2b/shared/data', ['token' => $token])->assertOk()->assertJsonPath('rows.0.unit_price', '16.00');
        $after = DB::table('b2b_price_books')->where('id', $book)->first();
        $this->assertSame($before->share_digest, $after->share_digest);
        $this->assertSame($before->share_ciphertext, $after->share_ciphertext);
        $this->assertSame($before->published_revision_id, $after->published_revision_id);
        $this->postJson("/b2b/data/books/$book/share", ['revoke' => true])->assertOk();
        $this->postJson($endpoint, ['period' => 'forever'])->assertConflict();
        $this->postJson('/b2b/shared/data', ['token' => $token])->assertNotFound();
        $this->travelBack();
    }

    public function test_import_matches_layout_whitespace_without_merging_distinct_variants(): void
    {
        $user = $this->user(['module.b2b']);
        $p = Product::query()->create(['sku' => 'MODEL-01 shining version', 'name' => 'Variant', 'is_active' => true]);
        Product::query()->create(['sku' => 'MODEL-01', 'name' => 'Original', 'is_active' => true]);
        $this->actingAs($user);
        foreach (['xls', 'xlsx'] as $ext) {
            $book = new Spreadsheet;
            $book->getActiveSheet()->fromArray([
                ['Name', 'SKU', 'MSRP (US$)', 'Wholesale Price (US$)', 'Distributor Price (US$)'],
                ['Variant', "MODEL-01\nshining version", 45.99, 25.99, 17.99],
                ['Other', 'MODEL-01-G', 69, 25, 18],
            ]);
            $path = tempnam(sys_get_temp_dir(), 'b2b-source-test-');
            try {
                ($ext === 'xls' ? new Xls($book) : new Xlsx($book))->save($path);
                $this->post('/b2b/data/import-preview', ['file' => new UploadedFile($path, "synthetic.$ext", null, null, true)], ['Accept' => 'application/json'])
                    ->assertOk()->assertJsonPath('rows.0.product_id', $p->id)->assertJsonPath('rows.0.sku', 'MODEL-01 shining version')
                    ->assertJsonPath('rows.0.source_sku', "MODEL-01\nshining version")->assertJsonPath('rows.1.product_id', null)
                    ->assertJsonCount(1, 'issues');
                $this->assertDatabaseCount('b2b_price_revisions', 0);
            } finally {
                @unlink($path);
                $book->disconnectWorksheets();
            }
        }
    }

    public function test_product_detail_and_standard_book_share_one_published_source(): void
    {
        $sales = $this->user(['module.b2b', 'products.view', 'products.operate']);
        $admin = $this->user(['module.b2b', 'b2b.approve']);
        $viewer = $this->user(['products.view']);
        $p = Product::query()->create(['sku' => 'MASTER-01', 'name' => 'Synthetic master', 'is_active' => true, 'regular_price' => '29.00']);
        $other = Product::query()->create(['sku' => 'MASTER-02', 'name' => 'Other', 'is_active' => true]);
        $book = $this->book();
        $rev = $this->submit($sales, $book, [$this->row($p, ['msrp' => '30', 'wholesale_price' => '20', 'distributor_price' => '10']), $this->row($other, ['msrp' => '40', 'wholesale_price' => '25', 'distributor_price' => '15'])]);

        $service = app(ProductStandardPrice::class);
        $this->assertNull($service->read($viewer, $p));
        $this->assertSame('30.00', $service->read($sales, $p)['published']['msrp']);
        $input = ['base_revision_id' => $rev, 'msrp' => '31', 'wholesale_price' => '20', 'distributor_price' => '10', 'specifications' => 'Verified text', 'features' => ''];
        $this->actingAs($viewer)->postJson("/b2b/data/product/$p->id/submit", $input)->assertForbidden();
        $next = $this->actingAs($sales)->postJson("/b2b/data/product/$p->id/submit", $input)->assertCreated()->json('revision_id');
        $this->assertSame('31.00', $service->read($sales, $p)['published']['msrp']);
        $this->assertSame('31.00', $service->read($sales, $p)['published']['msrp']);
        $this->assertSame('40.00', $service->read($sales, $other)['published']['msrp']);
        $this->assertSame('29.00', $p->fresh()->regular_price);
        $this->actingAs($sales)->postJson("/b2b/data/product/$p->id/submit", $input)->assertConflict();
    }

    public function test_source_workbooks_keep_original_bytes_and_publish_only_exact_matches(): void
    {
        Storage::fake('local');
        $sales = $this->user(['module.b2b', 'products.operate']);
        $admin = $this->user(['module.b2b', 'b2b.approve']);
        $viewer = $this->user(['products.view']);
        $p = Product::query()->create(['sku' => 'SOURCE-01', 'name' => 'Synthetic', 'is_active' => true]);
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray([
            ['Name', 'SKU', 'MSRP (US$)', 'Wholesale Price (US$)', 'Distributor Price (US$)', 'Specifications', 'Package Info'],
            ['Source', 'SOURCE-01', 30, 20, 10, "Material: ABS\nWeight: 500g", '59*26*33cm 60pcs/ctn 14.8kgs/ctn'],
            ['Unknown', 'UNMATCHED-01', 40, 25, 15],
        ]);
        $path = tempnam(sys_get_temp_dir(), 'source-test-');
        try {
            foreach (['xls', 'xlsx'] as $ext) {
                ($ext === 'xls' ? new Xls($spreadsheet) : new Xlsx($spreadsheet))->save($path);
                $brand = $ext === 'xls' ? 'BYL' : 'MOMONII';
                $hash = hash_file('sha256', $path);
                $response = $this->actingAs($sales)->post('/b2b/data/source-workbooks', ['brand' => $brand, 'file' => new UploadedFile($path, "source.$ext", null, null, true)], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('version.sha256', $hash)->assertJsonPath('version.matched', 1);
                $id = $response->json('version.id');
                $stored = DB::table('b2b_source_workbooks')->find($id);
                $this->assertSame($hash, hash_file('sha256', Storage::disk('local')->path($stored->storage_path)));
                $this->get("/b2b/data/source-workbooks/$id/download")->assertOk();
                $this->getJson("/b2b/data/source-workbooks/$id")->assertJsonMissingPath('version.storage_path')->assertJsonPath('preview.rows.0.product_id', $p->id)->assertJsonPath('preview.rows.0.measurement_candidates.material', 'ABS')->assertJsonPath('preview.rows.0.measurement_candidates.units_per_carton', 60);
                $this->actingAs($viewer)->get("/b2b/data/source-workbooks/$id/download")->assertForbidden();
                $this->actingAs($sales)->postJson("/b2b/data/source-workbooks/$id/submit", ['base_revision_id' => null, 'rows' => [['index' => 1, 'product_id' => $p->id]]])->assertUnprocessable();
            }
            $this->assertDatabaseCount('b2b_source_workbooks', 2);
            $this->assertDatabaseCount('b2b_price_revisions', 0);
            $rev = $this->actingAs($sales)->postJson("/b2b/data/source-workbooks/$id/submit", ['base_revision_id' => null, 'include_parameters' => true, 'rows' => [['index' => 0, 'product_id' => $p->id]]])->assertCreated()->json('revision_id');

            $this->assertSame('30.00', app(ProductStandardPrice::class)->read($sales, $p)['published']['msrp']);
            $measurement = ProductParameterSubmission::query()->where('product_id', $p->id)->sole();
            $this->assertSame('submitted', $measurement->status);
            $this->assertSame('ABS', $measurement->measurements['material']);
            $this->assertSame(60, $measurement->measurements['units_per_carton']);
            $this->assertArrayNotHasKey('net_weight_kg', $measurement->measurements);
            $next = $this->submit($sales, $this->book(), [$this->row($p, ['msrp' => '31', 'wholesale_price' => '20', 'distributor_price' => '10'])], $rev);

            $response = $this->actingAs($sales)->get("/b2b/data/source-workbooks/$id/updated-download")->assertOk();
            $exported = $response->baseResponse->getFile()->getPathname();
            $w = IOFactory::createReader('Xlsx')->load($exported);
            $this->assertSame(31.0, (float) $w->getActiveSheet()->getCell('C2')->getValue());
            $this->assertSame(40.0, (float) $w->getActiveSheet()->getCell('C3')->getValue());
            $w->disconnectWorksheets();
            @unlink($exported);
            $xls = DB::table('b2b_source_workbooks')->where('extension', 'xls')->value('id');
            $otherBrandExport = $this->get("/b2b/data/source-workbooks/$xls/updated-download")->assertOk()->baseResponse->getFile()->getPathname();
            $this->assertSame(DB::table('b2b_source_workbooks')->where('id', $xls)->value('sha256'), hash_file('sha256', $otherBrandExport));
            @unlink($otherBrandExport);

        } finally {
            @unlink($path);
            $spreadsheet->disconnectWorksheets();
        }
    }

    public function test_approved_manual_mapping_reuses_same_brand_and_does_not_rename_product(): void
    {
        Storage::fake('local');
        $sales = $this->user(['module.b2b']);
        $admin = $this->user(['module.b2b', 'b2b.approve']);
        $p = Product::query()->create(['sku' => 'ERP-01', 'name' => 'Synthetic', 'is_active' => true]);
        $book = new Spreadsheet;
        $book->getActiveSheet()->fromArray([['Name', 'SKU', 'MSRP (US$)', 'Wholesale Price (US$)', 'Distributor Price (US$)'], ['Synthetic', 'SRC-01', 30, 20, 10]]);
        $path = tempnam(sys_get_temp_dir(), 'mapping-test-');
        try {
            (new Xlsx($book))->save($path);
            $id = $this->actingAs($sales)->post('/b2b/data/source-workbooks', ['brand' => 'BYL', 'file' => new UploadedFile($path, 'source.xlsx', null, null, true)], ['Accept' => 'application/json'])->assertCreated()->json('version.id');
            $url = "/b2b/data/source-workbooks/$id";
            $this->postJson("$url/mapping", ['index' => 0, 'product_id' => $p->id, 'reason' => 'Verified synthetic variant identity'])->assertCreated();
            $this->getJson($url)->assertJsonPath('preview.rows.0.product_id', $p->id)->assertJsonPath('preview.rows.0.mapping.state', 'approved');
            $input = ['base_revision_id' => null, 'rows' => [['index' => 0, 'product_id' => $p->id]]];
            $this->actingAs($sales)->getJson($url)->assertJsonPath('preview.rows.0.product_id', $p->id)->assertJsonPath('preview.rows.0.resolved_sku', 'ERP-01')->assertJsonCount(0, 'preview.issues');
            $rev = $this->postJson("$url/submit", $input)->assertCreated()->json('revision_id');

            $this->assertSame('ERP-01', $p->fresh()->sku);
            $this->assertSame('30.00', app(ProductStandardPrice::class)->read($sales, $p)['published']['msrp']);
            $book->getActiveSheet()->setCellValue('C2', 31);
            (new Xlsx($book))->save($path);
            $new = $this->post('/b2b/data/source-workbooks', ['brand' => 'BYL', 'file' => new UploadedFile($path, 'new.xlsx', null, null, true)], ['Accept' => 'application/json'])->assertCreated()->json('version.id');
            $this->getJson("/b2b/data/source-workbooks/$new")->assertJsonPath('preview.rows.0.product_id', $p->id)->assertJsonPath('preview.rows.0.match_method', 'history');
            $other = $this->post('/b2b/data/source-workbooks', ['brand' => 'MOMONII', 'file' => new UploadedFile($path, 'new.xlsx', null, null, true)], ['Accept' => 'application/json'])->assertCreated()->json('version.id');
            $this->getJson("/b2b/data/source-workbooks/$other")->assertJsonPath('preview.rows.0.product_id', null);
            $p->update(['is_active' => false]);
            $this->getJson("/b2b/data/source-workbooks/$new")->assertJsonPath('preview.rows.0.product_id', null);

        } finally {
            @unlink($path);
            $book->disconnectWorksheets();
        }
    }

    public function test_missing_source_sku_can_be_created_by_authorized_product_operator_and_rematched(): void
    {
        Storage::fake('local');
        $sales = $this->user(['module.b2b', 'products.operate']);
        $limited = $this->user(['module.b2b']);
        $book = new Spreadsheet;
        $book->getActiveSheet()->fromArray([['Name', 'SKU', 'MSRP (US$)', 'Wholesale Price (US$)', 'Distributor Price (US$)'], ['Synthetic A', 'NEW-A', 30, 20, 10], ['Synthetic B', 'NEW-B', 30, 20, 10]]);
        $path = tempnam(sys_get_temp_dir(), 'create-test-');
        try {
            (new Xlsx($book))->save($path);
            $id = $this->actingAs($sales)->post('/b2b/data/source-workbooks', ['brand' => 'BYL', 'file' => new UploadedFile($path, 'source.xlsx', null, null, true)], ['Accept' => 'application/json'])->assertCreated()->json('version.id');
            $url = "/b2b/data/source-workbooks/$id";
            $this->actingAs($limited)->postJson("$url/create-product", ['index' => 0, 'name' => 'Synthetic A'])->assertForbidden();
            $p = $this->actingAs($sales)->postJson("$url/create-product", ['index' => 0, 'name' => 'Synthetic A'])->assertCreated()->json('product_id');
            $this->getJson($url)->assertJsonPath('preview.rows.0.product_id', $p)->assertJsonPath('preview.rows.1.product_id', null);
            $this->postJson("$url/create-product", ['index' => 0, 'name' => 'Duplicate'])->assertConflict();
            $this->assertDatabaseHas('products', ['id' => $p, 'sku' => 'NEW-A']);
            $this->assertNull(DB::table('b2b_price_books')->where('identity_key', 'standard')->value('published_revision_id'));
        } finally {
            @unlink($path);
            $book->disconnectWorksheets();
        }
    }

    public function test_www_msrp_verified_usd_regular_price_preserves_approval_and_rejects_currency_mismatch(): void
    {
        $sales = $this->user(['module.b2b', 'products.operate']);
        $admin = $this->user(['module.b2b', 'b2b.approve']);
        $p = Product::query()->create(['sku' => 'WWW-01', 'name' => 'Synthetic', 'is_active' => true]);
        ProductExternalReference::query()->create(['product_id' => $p->id, 'provider' => 'woocommerce', 'connection_key' => 'beyourlover.com', 'reference' => '501', 'reference_type' => 'product']);
        config(['services.woocommerce.url' => 'https://www.beyourlover.com', 'services.woocommerce.connection_key' => 'beyourlover.com', 'services.woocommerce.consumer_key' => 'test', 'services.woocommerce.consumer_secret' => 'test']);
        $currency = 'USD';
        $remotePrice = '79.00';
        Http::fake(function ($request) use (&$currency, &$remotePrice) {
            if (str_ends_with($request->url(), '/woocommerce_currency')) {
                return Http::response(['id' => 'woocommerce_currency', 'value' => $currency]);
            }
            if (str_ends_with($request->url(), '/products/501')) {
                return Http::response(['id' => 501, 'sku' => 'WWW-01', 'type' => 'simple', 'regular_price' => $remotePrice, 'sale_price' => '9.99']);
            }

            return Http::response([], 404);
        });
        $input = ['base_revision_id' => null, 'msrp' => '0', 'wholesale_price' => '30', 'distributor_price' => '20', 'msrp_source' => 'www', 'refresh_www' => true];
        $url = "/b2b/data/product/$p->id/submit";
        $rev = $this->actingAs($sales)->postJson($url, $input)->assertCreated()->json('revision_id');
        $service = app(ProductStandardPrice::class);

        $this->assertSame('79.00', $service->read($sales, $p)['published']['msrp']);
        $this->assertSame('www', $service->read($sales, $p)['published']['msrp_source']);
        $input['base_revision_id'] = $rev;
        $currency = 'EUR';
        $this->actingAs($sales)->postJson($url, $input)->assertUnprocessable();
        $this->assertSame('79.00', $service->read($sales, $p)['published']['msrp']);
        $currency = 'USD';
        $remotePrice = '89.00';
        $next = $this->postJson($url, $input)->assertCreated()->json('revision_id');

        $this->assertSame('89.00', $service->read($sales, $p)['published']['msrp']);
        Http::assertSent(fn ($request) => $request->method() === 'GET');
    }

    public function test_xls_regular_stream_patch_keeps_nonprice_cells_and_original_length(): void
    {
        $w = new Spreadsheet;
        $s = $w->getActiveSheet();
        $s->setCellValue('A1', 'Preserve layout');
        $s->setCellValue('F3', 69.99);
        $s->setCellValue('G3', 29.00);
        $s->getStyle('F3')->getFont()->setBold(true);
        for ($i = 10; $i < 100; $i++) {
            $s->setCellValue('A'.$i, str_repeat('keep-', 40).$i);
        }
        $src = tempnam(sys_get_temp_dir(), 'xls-src-');
        $dst = tempnam(sys_get_temp_dir(), 'xls-dst-');
        try {
            (new Xls($w))->save($src);
            (new OriginalXlsPriceExport)->write($src, $dst, [$s->getTitle() => ['F3' => '70.01', 'G3' => '28.99']]);
            $this->assertSame(filesize($src), filesize($dst));
            $r = IOFactory::createReader('Xls')->load($dst);
            $this->assertSame(70.01, (float) $r->getActiveSheet()->getCell('F3')->getValue());
            $this->assertSame(28.99, (float) $r->getActiveSheet()->getCell('G3')->getValue());
            $this->assertTrue($r->getActiveSheet()->getStyle('F3')->getFont()->getBold());
            $this->assertSame('Preserve layout', $r->getActiveSheet()->getCell('A1')->getValue());
            $r->disconnectWorksheets();
        } finally {
            @unlink($src);
            @unlink($dst);
            $w->disconnectWorksheets();
        }
    }

    public function test_workbook_thumbnail_is_private_and_bound_to_version(): void
    {
        Storage::fake('local');
        $sales = $this->user(['module.b2b']);
        $viewer = $this->user(['products.view']);
        $p = Product::query()->create(['sku' => 'IMAGE-01', 'name' => 'Synthetic', 'is_active' => true]);
        $w = new Spreadsheet;
        $sheet = $w->getActiveSheet();
        $sheet->fromArray([['SKU', 'Name', 'Product Image', 'MSRP (US$)', 'Wholesale Price (US$)', 'Distributor Price (US$)'], [$p->sku, 'Synthetic', null, 30, 20, 10]]);
        $img = imagecreatetruecolor(500, 250);
        imagefill($img, 0, 0, imagecolorallocate($img, 30, 90, 100));
        $drawing = new MemoryDrawing;
        $drawing->setImageResource($img)->setRenderingFunction(MemoryDrawing::RENDERING_PNG)->setMimeType(MemoryDrawing::MIMETYPE_PNG)->setCoordinates('C2')->setWorksheet($sheet);
        $path = tempnam(sys_get_temp_dir(), 'source-image-test-');
        try {
            (new Xlsx($w))->save($path);
            $id = $this->actingAs($sales)->post('/b2b/data/source-workbooks', ['brand' => 'BYL', 'file' => new UploadedFile($path, 'source.xlsx', null, null, true)], ['Accept' => 'application/json'])->assertCreated()->json('version.id');
            $url = "/b2b/data/source-workbooks/$id";
            $this->getJson($url)->assertJsonPath('preview.rows.0.images.0.cell', 'C2')->assertJsonPath('preview.rows.0.images.0.id', '1')->assertJsonMissingPath('version.storage_path');
            $response = $this->get("$url/image/1")->assertOk()->assertHeader('Content-Type', 'image/jpeg');
            $size = getimagesizefromstring($response->getContent());
            $this->assertSame(320, $size[0]);
            $this->assertSame(160, $size[1]);
            $this->get("$url/image/2")->assertNotFound();
            $this->actingAs($viewer)->get("$url/image/1")->assertForbidden();
        } finally {
            @unlink($path);
            $w->disconnectWorksheets();
        }
    }
}
