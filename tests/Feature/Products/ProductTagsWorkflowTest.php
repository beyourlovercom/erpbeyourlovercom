<?php

namespace Tests\Feature\Products;

use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductTag;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class ProductTagsWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // HTTP/props contract is independent of the separately tested Vite build.
        $this->withoutVite();
    }

    private function userWith(array $permissions): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $role = Role::create(['key' => 'product-tags-'.uniqid(), 'label' => 'Test product tags']);
        foreach ($permissions as $permission) {
            $role->permissions()->firstOrCreate(['key' => $permission], ['label' => $permission]);
        }
        $user->roles()->attach($role);
        return $user;
    }

    public function test_viewer_cannot_mutate_or_manage_tag_definitions(): void
    {
        $p = Product::create(['sku' => 'TAG-VIEW', 'name' => 'Viewer']);
        $this->actingAs($this->userWith(['products.view']))->get('/products/tags')->assertOk();
        $this->patch('/products/'.$p->id.'/tags', ['lifecycle_status' => 'discontinued'])->assertForbidden();
        $this->post('/products/tags/definitions', [])->assertForbidden();
    }

    public function test_bulk_stop_queues_only_selected_products_and_does_not_make_http_calls(): void
    {
        Http::fake();
        $p = Product::create(['sku' => 'TAG-STOP', 'name' => 'Selected']);
        $other = Product::create(['sku' => 'TAG-OTHER', 'name' => 'Not selected']);
        $this->actingAs($this->userWith(['products.view', 'products.operate']))
            ->post('/products/tags/bulk', ['product_ids' => [$p->id], 'action' => 'lifecycle', 'value' => 'discontinued'])
            ->assertRedirect();
        $p->refresh();
        $this->assertSame('discontinued', $p->lifecycle_status);
        $this->assertTrue($p->is_active);
        $this->assertNull($other->fresh()->lifecycle_status);
        $this->assertDatabaseHas('sync_outbox', ['id' => $p->sale_sync_outbox_id,
            'operation' => 'woocommerce.product_sale_outbound', 'status' => 'pending']);
        $this->post('/products/tags/bulk', ['product_ids' => [$p->id], 'action' => 'lifecycle', 'value' => 'discontinued'])
            ->assertRedirect();
        $this->assertSame((int) $p->sale_sync_outbox_id, (int) $p->fresh()->sale_sync_outbox_id);
        $this->assertDatabaseCount('sync_outbox', 1);
        Http::assertNothingSent();
        $this->get('/products/tags?lifecycle_status=discontinued')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Products/Tags')->where('products.total', 1)
                ->where('products.data.0.id', $p->id));
    }

    public function test_bulk_tag_add_preserves_existing_tags_and_does_not_enqueue_woo(): void
    {
        $p = Product::create(['sku' => 'TAG-ADD', 'name' => 'Add']);
        $hot = ProductTag::where('name', '爆款')->firstOrFail();
        $profit = ProductTag::where('name', '利润款')->firstOrFail();
        $p->tags()->attach($hot->id);
        $this->actingAs($this->userWith(['products.view', 'products.operate']))
            ->post('/products/tags/bulk', ['product_ids' => [$p->id], 'action' => 'add_tag', 'value' => (string) $profit->id])
            ->assertRedirect();
        $this->assertSame(['爆款','利润款'], $p->tags()->pluck('name')->all());
        $this->assertNull($p->fresh()->sale_sync_outbox_id);
    }
    public function test_multi_tag_batch_preserves_other_tags_and_untouched_products(): void
    {
        $p = Product::create(['sku'=>'TAG-MULTI','name'=>'Multi']);
        $q = Product::create(['sku'=>'TAG-MULTI-2','name'=>'Second']);
        $other = Product::create(['sku'=>'TAG-OTHER','name'=>'Other']);
        $hot = ProductTag::where('name','爆款')->firstOrFail();
        $profit = ProductTag::where('name','利润款')->firstOrFail();
        $potential = ProductTag::where('name','潜力款')->firstOrFail();
        $p->tags()->attach($hot->id);
        $this->actingAs($this->userWith(['products.view','products.operate']))
            ->post('/products/tags/bulk',['product_ids'=>[$p->id,$q->id],'action'=>'add_tag','tag_ids'=>[$profit->id,$potential->id]])->assertRedirect();
        $this->assertCount(3,$p->fresh()->tags);
        $this->assertCount(2,$q->fresh()->tags);
        $this->assertCount(0,$other->fresh()->tags);
        $this->post('/products/tags/bulk',['product_ids'=>[$p->id,$q->id],'action'=>'remove_tag','tag_ids'=>[$profit->id,$potential->id]])->assertRedirect();
        $this->assertSame([$hot->id],$p->fresh()->tags->modelKeys());
        $this->assertCount(0,$q->fresh()->tags);
        $this->assertDatabaseCount('sync_outbox',0);
    }

}
