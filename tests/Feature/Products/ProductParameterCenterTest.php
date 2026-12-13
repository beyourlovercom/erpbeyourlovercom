<?php

namespace Tests\Feature\Products;

use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Products\Application\ProductDesignData;
use App\Modules\Products\Application\SharedProductParameters;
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

    public function test_overview_and_filtered_grid_use_same_effective_status(): void
    {
        $this->withoutVite();
        $manager=$this->user(['products.view','products.operate']);
        $this->actingAs($manager);
        $native=Product::create(['sku'=>'STATUS-A','name'=>'Native imported','weight_kg'=>1.2,'barcode_69'=>'6977291391350']);
        $clear=Product::create(['sku'=>'STATUS-B','name'=>'Cleared']);
        $approved=Product::create(['sku'=>'STATUS-C','name'=>'Approved evidence']);
        $legacy=Product::create(['sku'=>'STATUS-D','name'=>'Legacy profile']);
        $weight=Product::create(['sku'=>'STATUS-E','name'=>'Adopted weight']);
        $master=app(SharedProductParameters::class);
        $r=$master->save($clear->id,$master->forProductIds([$clear->id])[$clear->id]['revision'],['net_weight_kg'=>1],$manager);
        $master->save($clear->id,$r['revision'],['net_weight_kg'=>null],$manager);
        ProductParameterSubmission::create(['product_id'=>$approved->id,'created_by'=>$manager->id,'status'=>'approved','measurements'=>['material'=>'fixture'],'accessories'=>[],'reviewed_at'=>now(),'submitted_at'=>now()]);
        \App\Modules\Products\Infrastructure\Models\ProductPackagingProfile::create(['product_id'=>$legacy->id,'preset_key'=>'carton','units_per_carton'=>4,'is_active'=>true]);
        $e=\App\Modules\Products\Infrastructure\Models\ProductWeightEvidence::create(['product_id'=>$weight->id,'weight_kind'=>'product_weight','observed_weight_kg'=>2,'source_type'=>'manual_measurement','status'=>'pending']);
        $this->post('/products/weight-evidence/'.$e->id.'/adopt',['shared_revision'=>$master->forProductIds([$weight->id])[$weight->id]['revision']])->assertSessionHasNoErrors();
        $base='/products/parameter-master?q=STATUS-';
        $this->getJson($base.'&status=filled')->assertOk()->assertJsonPath('page.total',3)->assertJsonPath('page.data.0.sku','STATUS-C')->assertJsonPath('page.data.2.sku','STATUS-E');
        $this->getJson($base.'&status=unfilled')->assertOk()->assertJsonPath('page.total',2)->assertJsonPath('page.data.0.sku','STATUS-A')->assertJsonPath('page.data.1.sku','STATUS-B');
        $this->get('/products/parameter-center?q=STATUS-')->assertOk()->assertInertia(fn($p)=>$p
            ->where('summary.total',5)->where('summary.design_missing',2)->where('page.data.0.design_published',false)->where('page.data.1.design_published',false)
            ->where('page.data.2.design_published',true)->where('page.data.3.design_published',true)->where('page.data.4.design_published',true));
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
