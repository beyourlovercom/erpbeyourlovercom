<?php

namespace Tests\Feature\Products;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Products\Application\ProductDesignData;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductParameterSubmission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class ProductDesignDataTest extends TestCase
{
    use RefreshDatabase;
    private function sample(): array
    {
        return ['package_length_mm'=>338,'package_width_mm'=>195,'package_height_mm'=>122,
            'carton_length_mm'=>351,'carton_width_mm'=>404,'carton_height_mm'=>397,
            'layout_length'=>1,'layout_width'=>2,'layout_height'=>3,
            'flat_card_length_mm'=>336,'flat_card_width_mm'=>389,'flat_card_material'=>'B3B',
            'flat_card_top'=>1,'flat_card_bottom'=>1,'estimated_contents_kg'=>12,'carton_auxiliary_kg'=>2,
            'proposed_barcode_69'=>'06977291391350'];
    }
    public function test_draft_publish_idempotency_and_master_isolation(): void
    {
        $user=User::factory()->create(['is_active'=>true]);
        $product=Product::create(['sku'=>'SF036C','name'=>'Fixture','weight_kg'=>1.2,'barcode_69'=>'6977291391350']);
        $service=app(ProductDesignData::class);
        $draft=$service->save($product->id,null,$this->sample(),false,$user);
        $this->assertSame('design_draft',$draft['status']);
        $this->assertNull($service->forProductIds([$product->id])[$product->id]['published']);
        $published=$service->save($product->id,$draft['revision'],$this->sample(),true,$user);
        $this->assertSame(6,$published['derived']['units_per_carton']);
        $this->assertSame(14.0,$published['derived']['carton_gross_weight_kg']);
        $this->assertEqualsWithDelta(0.056296188,$published['derived']['cbm'],1e-9);
        $this->assertSame('06977291391350',$published['input']['proposed_barcode_69']);
        $this->assertEquals(338,$published['input']['package_length_mm']);
        $this->assertSame($published['revision'],$service->save($product->id,$draft['revision'],$this->sample(),true,$user)['revision']);
        $this->assertDatabaseCount('product_parameter_submissions',2);
        $this->assertSame('6977291391350',$product->fresh()->barcode_69);
        $this->assertEquals(1.2,$product->fresh()->weight_kg);
        $stored=ProductParameterSubmission::findOrFail($published['revision'])->measurements;
        $this->assertEquals(33.8,$stored['package_length_cm']);
        $this->assertArrayNotHasKey('cbm',$stored);
        $this->assertArrayNotHasKey('units_per_carton',$stored);
        $this->assertArrayNotHasKey('carton_gross_weight_kg',$stored);
        $changed=$this->sample(); $changed['carton_length_mm']=360;
        $newDraft=$service->save($product->id,$published['revision'],$changed,false,$user);
        $this->assertSame($published['revision'],$service->forProductIds([$product->id])[$product->id]['published']['revision']);
        $this->assertNotSame($newDraft['revision'],$published['revision']);
        $this->expectException(ValidationException::class);
        $service->save($product->id,$published['revision'],$this->sample(),false,$user);
    }
    public function test_invalid_inputs_and_unknown_draft_fields(): void
    {
        $service=app(ProductDesignData::class);
        $this->assertSame([], $service->normalize([],false));
        $this->expectException(ValidationException::class);
        $service->normalize(['weight_kg'=>123],false);
    }
    public function test_incomplete_design_cannot_publish(): void
    {
        $this->expectException(ValidationException::class);
        app(ProductDesignData::class)->normalize(['package_length_mm'=>338],true);
    }
}
