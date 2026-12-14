<?php

namespace Tests\Feature\Products;

use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Products\Application\ProductDesignData;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductParameterTask;
use App\Modules\Products\Infrastructure\Models\ProductParameterSubmission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class ProductParameterCenterTest extends TestCase
{
    use RefreshDatabase;
    private function user(array $keys): User
    {
        $u=User::factory()->create(['is_active'=>true]);
        $r=Role::create(['key'=>'center-'.uniqid(),'label'=>'Center test']);
        foreach($keys as $key)$r->permissions()->firstOrCreate(['key'=>$key],['label'=>$key]);
        $u->roles()->attach($r);
        return $u;
    }

    public function test_center_has_one_menu_and_scoped_legacy_routes(): void
    {
        $this->withoutVite();
        $designer=$this->user(['dashboard.view','products.design.operate']);
        $factory=$this->user(['dashboard.view','products.parameters.submit']);
        $packager=$this->user(['dashboard.view','inventory.packaging.submit']);
        $noAccess=$this->user(['dashboard.view']);
        $this->actingAs($designer)->get('/products/parameter-center')->assertRedirect('/products/weight-evidence?tab=design');
        $this->get('/products/weight-evidence?tab=design')->assertOk()->assertInertia(fn($p)=>$p->has('parameterCenterTabs',1)->where('parameterCenterTabs.0.key','design')->missing('evidences'));
        $this->actingAs($factory)->get('/products/parameter-center')->assertRedirect('/products/factory-parameters');
        $this->get('/products/factory-parameters')->assertOk()->assertInertia(fn($p)=>$p->has('parameterCenterTabs',1)->where('parameterCenterTabs.0.key','factory'));
        $this->get('/products/weight-evidence?tab=design')->assertForbidden();
        $this->actingAs($packager)->get('/products/parameter-center')->assertRedirect('/inventory/packaging');
        $this->get('/inventory/packaging')->assertOk()->assertInertia(fn($p)=>$p->has('parameterCenterTabs',1)->where('parameterCenterTabs.0.key','packaging'));
        $this->actingAs($noAccess)->get('/products/parameter-center')->assertForbidden();
    }

    public function test_overview_reads_published_design_and_assigned_factory_without_overwriting_master(): void
    {
        $this->withoutVite();
        $manager=$this->user(['products.view','products.operate','products.parameters.submit','inventory.packaging.review']);
        $factory=$this->user(['products.parameters.submit']);
        $product=Product::create(['sku'=>'SF036C','name'=>'Fixture','weight_kg'=>1.2,'shipping_weight_kg'=>1.4,'barcode_69'=>'6977291391350']);
        $other=Product::create(['sku'=>'UNASSIGNED','name'=>'Other']);
        $task=ProductParameterTask::create(['product_id'=>$product->id,'assigned_user_id'=>$factory->id,'enabled'=>true,'is_required'=>true,'required_fields'=>['package_length_cm']]);
        $input=['package_length_mm'=>338,'package_width_mm'=>195,'package_height_mm'=>122,'carton_length_mm'=>351,'carton_width_mm'=>404,'carton_height_mm'=>397,'layout_length'=>1,'layout_width'=>2,'layout_height'=>3,'estimated_contents_kg'=>12,'carton_auxiliary_kg'=>2];
        $svc=app(ProductDesignData::class);
        $draft=$svc->save($product->id,null,$input,false,$manager);
        $this->actingAs($factory)->get('/products/factory-parameters/'.$product->id)->assertOk()->assertInertia(fn($p)=>$p->where('sharedValues.package_length_cm',null)->where('draft',null));
        $published=$svc->save($product->id,$draft['revision'],$input,true,$manager);
        $changed=$input;$changed['package_length_mm']=399;
        $svc->save($product->id,$published['revision'],$changed,false,$manager);
        $this->actingAs($factory)->get('/products/factory-parameters/'.$product->id)->assertOk()->assertInertia(fn($p)=>$p
            ->where('sharedValues.package_length_cm',33.8)->where('sharedValues.units_per_carton',6)->where('draft',null));
        $this->get('/products/factory-parameters/'.$other->id)->assertForbidden();
        $current=$this->getJson('/products/parameter-master?product_id='.$product->id)->assertOk()->json('page.data.0');
        $this->postJson('/products/parameter-master/'.$product->id,['revision'=>$current['revision'],'patch'=>['package_length_cm'=>33.7]])->assertOk()->assertJsonPath('values.package_length_cm',33.7);
        $this->post('/products/factory-parameters/'.$product->id.'/draft',['snapshot_shared'=>true])->assertRedirect();
        $record=ProductParameterSubmission::query()->where('task_id',$task->id)->sole();
        $this->post('/products/factory-parameters/'.$product->id.'/submissions/'.$record->id.'/submit')->assertRedirect();
        $this->actingAs($manager)->get('/products/parameter-center?q=SF036C')->assertOk()->assertInertia(fn($p)=>$p
            ->component('Products/ParameterCenter')->has('parameterCenterTabs',5)->where('summary.total',2)->where('summary.design_missing',1)
            ->where('summary.factory_assigned',1)->where('summary.factory_missing',0)->where('summary.factory_pending_review',1)->has('page.data',1)
            ->where('page.data.0.sku','SF036C')->where('page.data.0.design_status','parameter_master')
            ->where('page.data.0.design_published',true)->where('page.data.0.factory_status','submitted'));
        $this->get('/products/parameter-center?view=factory')->assertOk()->assertInertia(fn($p)=>$p->where('factory',true));
        $this->assertEquals(1.2,$product->fresh()->weight_kg);
        $this->assertEquals(33.7,$record->fresh()->measurements['package_length_cm']);
    }
}
