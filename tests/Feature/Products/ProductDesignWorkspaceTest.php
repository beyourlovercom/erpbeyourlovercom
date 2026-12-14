<?php

namespace Tests\Feature\Products;

use App\Modules\Identity\Application\RolePreset;
use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Products\Application\ProductDesignData;
use App\Modules\Products\Application\ProductRestockParameters;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductParameterSubmission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class ProductDesignWorkspaceTest extends TestCase
{
    use RefreshDatabase;
    private function user(array $keys): User
    {
        $user=User::factory()->create(['is_active'=>true]);
        $role=Role::create(['key'=>'design-test-'.uniqid(),'label'=>'Design']);
        foreach($keys as $key)$role->permissions()->firstOrCreate(['key'=>$key],['label'=>$key]);
        $user->roles()->attach($role);
        return $user;
    }
    private function sample(): array
    {
        return ['package_length_mm'=>338,'package_width_mm'=>195,'package_height_mm'=>122,
            'carton_length_mm'=>351,'carton_width_mm'=>404,'carton_height_mm'=>397,
            'layout_length'=>1,'layout_width'=>2,'layout_height'=>3,
            'estimated_contents_kg'=>12,'carton_auxiliary_kg'=>2,'flat_card_material'=>'B3B'];
    }
    public function test_designer_only_sees_scoped_workspace_and_can_save_without_product_access(): void
    {
        $this->withoutVite();
        $designer=$this->user(RolePreset::Designer->permissions());
        $product=Product::create(['sku'=>'SF036C','name'=>'Fixture','barcode_69'=>'6977291391350','standard_purchase_cost'=>321]);
        Product::create(['sku'=>'00W-EXCLUDED','name'=>'Excluded']);
        $this->actingAs($designer)->get('/products/weight-evidence')->assertOk()->assertInertia(fn($p)=>$p
            ->component('Products/WeightEvidence')->where('designOnly',true)->where('canDesign',true)->where('canOperate',false)->missing('evidences'));
        $page=$this->getJson('/products/weight-evidence/design-data')->assertOk()
            ->assertJsonPath('page.total',1)->assertJsonPath('page.data.0.sku','SF036C')
            ->assertJsonMissingPath('page.data.0.standard_purchase_cost')->json('page.data.0');
        $this->postJson('/products/weight-evidence/design-data/'.$product->id,['revision'=>null,'input'=>$this->sample(),'publish'=>true])->assertUnprocessable();
        $row=$this->postJson('/products/parameter-master/'.$product->id,['revision'=>$page['revision'],'patch'=>[
            'package_length_cm'=>33.8,'layout_length'=>1,'layout_width'=>2,'layout_height'=>3,
            'estimated_contents_kg'=>12,'carton_auxiliary_kg'=>2,
        ]])->assertOk()->assertJsonPath('values.units_per_carton',6)->assertJsonPath('values.carton_gross_weight_kg',14)->json();
        $this->getJson('/products/weight-evidence/design-data?q=SF036C')->assertOk()->assertJsonPath('page.data.0.revision',$row['revision']);
        $this->assertDatabaseMissing('product_parameter_submissions',['product_id'=>$product->id,'status'=>'design_ref']);
        $this->get('/products/list')->assertForbidden();
        $this->get('/products/'.$product->id)->assertForbidden();
        $this->postJson('/products/weight-evidence/1/adopt',[])->assertForbidden();
        $this->postJson('/products/parameter-submissions/'.$product->id.'/1/review',[])->assertForbidden();
        $this->get('/products/factory-parameters')->assertForbidden();
        $this->get('/dashboard')->assertOk();
    }
    public function test_read_only_product_user_cannot_mutate_design_records(): void
    {
        $reader=$this->user(['products.view']);
        $product=Product::create(['sku'=>'READ-ONLY','name'=>'Fixture']);
        $this->actingAs($reader)->getJson('/products/weight-evidence/design-data')->assertForbidden();
        $this->postJson('/products/weight-evidence/design-data/'.$product->id,['revision'=>null,'input'=>[],'publish'=>false])->assertForbidden();
        $this->assertDatabaseCount('product_parameter_submissions',0);
    }
    public function test_actual_values_and_packing_snapshot_are_not_overwritten_by_published_design(): void
    {
        $user=$this->user(['products.design.operate']);
        $product=Product::create(['sku'=>'SF036C','name'=>'Fixture']);
        $service=app(ProductDesignData::class);
        $draft=$service->save($product->id,null,$this->sample(),false,$user);
        $shared=app(ProductRestockParameters::class);
        $this->assertNull($shared->shared($product->id)['design_reference']);
        $service->save($product->id,$draft['revision'],$this->sample(),true,$user);
        ProductParameterSubmission::query()->create(['product_id'=>$product->id,'task_id'=>null,'created_by'=>$user->id,'status'=>'restock_actual','measurements'=>['units_per_carton'=>6,'carton_length_cm'=>40.4,'carton_width_cm'=>31.5,'carton_height_cm'=>39.7,'carton_gross_weight_kg'=>11.7],'accessories'=>[],'submitted_at'=>now()]);
        $facts=$shared->shared($product->id);
        $this->assertEquals(11.7,$facts['parameters']['carton_gross_weight_kg']);
        $this->assertEquals(40.4,$facts['parameters']['carton_length_cm']);
        $this->assertNull($facts['design_reference']);
        $master=app(\App\Modules\Products\Application\SharedProductParameters::class)->forProductIds([$product->id])[$product->id];
        $this->assertSame(11.7,$master['values']['carton_gross_weight_kg']);
        $this->assertSame(40.4,$master['values']['carton_length_cm']);
        $this->assertSame('restock_actual',$facts['parameters']['sources']['carton_gross_weight_kg']);
        $payload=['lines'=>[['product_id'=>$product->id,'sku'=>'SF036C','name'=>'Fixture','actual_qty'=>6]],'cartons'=>[['carton_no'=>1,'weight_kg'=>11.7,'length_cm'=>40.4,'width_cm'=>31.5,'height_cm'=>39.7,'lines'=>[['product_id'=>$product->id,'qty'=>6]]]]];
        $rows=\App\Modules\Inventory\Application\IndependentRestock\PackingListRows::from($payload);
        $this->assertSame(11.7,$rows[0]['weight_kg']);
        $this->assertSame(40.4,$rows[0]['length_cm']);
    }
}
