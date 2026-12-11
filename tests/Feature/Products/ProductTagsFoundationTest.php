<?php

namespace Tests\Feature\Products;

use App\Modules\Products\Application\ProductTagPolicy;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductTag;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class ProductTagsFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeded_tags_can_be_shared_without_changing_product_identity(): void
    {
        $a = Product::create(['name' => 'Alpha', 'sku' => 'TAG-A', 'is_active' => true]);
        $b = Product::create(['name' => 'Beta', 'sku' => 'TAG-B', 'is_active' => false]);
        $hot = ProductTag::where('name', '爆款')->firstOrFail();
        $profit = ProductTag::where('name', '利润款')->firstOrFail();

        $a->tags()->sync([$hot->id, $profit->id]);
        $b->tags()->sync([$hot->id]);

        $this->assertSame(12, ProductTag::count());
        $this->assertSame(['爆款', '利润款'], $a->tags()->pluck('name')->all());
        $this->assertSame(2, $hot->products()->count());
        $this->assertNull($a->fresh()->lifecycle_status);
        $this->assertNull($b->fresh()->lifecycle_status);
        $this->assertTrue($a->fresh()->is_active);
        $this->assertFalse($b->fresh()->is_active);
    }

    public function test_only_explicit_protected_lifecycle_values_require_sold_out(): void
    {
        foreach ([null, 'development', 'sampling', 'normal', 'clearance'] as $value) {
            $this->assertFalse(ProductTagPolicy::requiresSoldOut($value));
        }
        foreach (['paused', 'discontinued', 'obsolete'] as $value) {
            $this->assertTrue(ProductTagPolicy::requiresSoldOut($value));
        }
    }
}
