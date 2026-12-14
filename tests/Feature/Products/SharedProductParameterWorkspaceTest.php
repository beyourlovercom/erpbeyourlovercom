<?php

namespace Tests\Feature\Products;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Products\Application\SharedProductParameters;
use App\Modules\Products\Application\ProductLogisticsProjection;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductParameterTask;
use App\Modules\Products\Infrastructure\Models\ProductParameterSubmission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class SharedProductParameterWorkspaceTest extends TestCase
{
    use RefreshDatabase;
    private function actor(array $keys): User
    {
        $u=User::factory()->create(['is_active'=>true]);
        $r=Role::create(['key'=>'shared-workspace-'.$u->id,'label'=>'Fixture']);
        foreach($keys as $key)$r->permissions()->firstOrCreate(['key'=>$key],['label'=>$key]);
        $u->roles()->attach($r);
        return $u;
    }

    public function test_three_roles_and_restock_use_one_current_master_with_history_and_stale_guard(): void
    {
        $this->withoutVite();
        $p=Product::create(['sku'=>'SHARED-UAT','name'=>'Fixture','weight_kg'=>1.2,'standard_purchase_cost'=>999]);
        $other=Product::create(['sku'=>'PRIVATE-SKU','name'=>'Other']);
        $designer=$this->actor(['products.design.operate']);
        $factory=$this->actor(['products.parameters.submit']);
        $ops=$this->actor(['products.view','products.operate']);
        $logistics=$this->actor(['logistics.view','logistics.operate']);
        ProductParameterTask::create(['product_id'=>$p->id,'assigned_user_id'=>$factory->id,'enabled'=>true,'is_required'=>true,'required_fields'=>['carton_gross_weight_kg']]);
        $base='/products/parameter-master';
        $id=$p->id;
        $first=$this->actingAs($designer)->getJson($base.'?product_id='.$id)->assertOk()->assertJsonMissingPath('page.data.0.standard_purchase_cost')->json('page.data.0');
        $a=$this->postJson($base.'/'.$id,['revision'=>$first['revision'],'patch'=>['units_per_carton'=>6,'carton_length_cm'=>35.1,'carton_width_cm'=>40.4,'carton_height_cm'=>39.7,'estimated_contents_kg'=>12,'carton_auxiliary_kg'=>2]])->assertOk()->assertJsonPath('values.carton_gross_weight_kg',14)->json();
        $this->actingAs($factory)->getJson($base)->assertOk()->assertJsonPath('page.total',1)->assertJsonPath('page.data.0.values.carton_gross_weight_kg',14);
        $this->getJson($base.'?product_id='.$other->id)->assertForbidden();
        $this->getJson($base.'/'.$other->id.'/history')->assertForbidden();
        $this->postJson($base.'/'.$other->id,['revision'=>$a['revision'],'patch'=>['units_per_carton'=>6]])->assertForbidden();
        $b=$this->postJson($base.'/'.$id,['revision'=>$a['revision'],'patch'=>['carton_gross_weight_kg'=>11.7]])->assertOk()->assertJsonPath('values.carton_gross_weight_kg',11.7)->json();
        $this->postJson($base.'/'.$id,['revision'=>$a['revision'],'patch'=>['carton_gross_weight_kg'=>99]])->assertUnprocessable();
        $this->getJson($base.'/'.$id.'/history')->assertOk()->assertJsonPath('data.0.actor',$factory->name)->assertJsonPath('data.0.before.fields.carton_gross_weight_kg',14)->assertJsonPath('data.0.after.fields.carton_gross_weight_kg',11.7);
        $this->post('/products/factory-parameters/'.$id.'/draft',['snapshot_shared'=>true])->assertRedirect();
        $draft=ProductParameterSubmission::where('task_id','!=',null)->sole();
        $this->assertEquals(11.7,$draft->measurements['carton_gross_weight_kg']);
        $this->actingAs($ops)->get('/products/'.$id)->assertOk()->assertInertia(fn($page)=>$page
            ->where('sharedPackagingMeasurements.carton_gross_weight_kg',11.7)->where('sharedRevision',$b['revision'])->where('designReference',null));
        $this->put('/products/'.$id.'/inline-parameters',[
            'shared_revision'=>$b['revision'],'barcode_69'=>null,'weight_kg'=>1.2,'shipping_weight_kg'=>null,
            'length_cm'=>null,'width_cm'=>null,'height_cm'=>null,'measurements'=>['carton_gross_weight_kg'=>12.1],
        ])->assertRedirect();
        $restock='/logistics/independent-restock/products/'.$id.'/parameters';
        $current=$this->actingAs($logistics)->getJson($restock)->assertOk()->assertJsonPath('parameters.carton_gross_weight_kg',12.1)->json();
        $this->putJson($restock,['expected_revision'=>$b['revision'],'parameters'=>['carton_gross_weight_kg'=>12.2]])->assertUnprocessable();
        $this->putJson($restock,['expected_revision'=>$current['revision'],'parameters'=>['carton_gross_weight_kg'=>12.2]])->assertOk()->assertJsonPath('parameters.carton_gross_weight_kg',12.2);
        $this->actingAs($designer)->getJson($base.'?product_id='.$id)->assertOk()->assertJsonPath('page.data.0.values.carton_gross_weight_kg',12.2);
        $this->actingAs($ops)->get('/products/list?view=measurements&search=SHARED-UAT')->assertOk()
            ->assertInertia(fn($page)=>$page->where('products.data.0.carton_gross_weight_kg',12.2));
        $row=collect(app(ProductLogisticsProjection::class)->rows([$id]))->first();
        $this->assertSame(12.2,$row['carton_weight_kg']);
        $this->assertEquals(11.7,$draft->fresh()->measurements['carton_gross_weight_kg']);
        $this->assertDatabaseMissing('product_parameter_submissions',['product_id'=>$id,'status'=>'design_ref']);
    }

    public function test_brand_filter_is_server_side_and_options_respect_product_scope(): void
    {
        $p=Product::create(['sku'=>'BRAND-A-001','name'=>'Fixture','brand'=>'Brand A']);
        Product::create(['sku'=>'BRAND-B-001','name'=>'Fixture','brand'=>'Brand B']);
        Product::create(['sku'=>'BRAND-A-002','name'=>'Fixture','brand'=>'Brand A']);
        $designer=$this->actor(['products.design.operate']);
        $factory=$this->actor(['products.parameters.submit']);
        ProductParameterTask::create(['product_id'=>$p->id,'assigned_user_id'=>$factory->id,'enabled'=>true,'is_required'=>false,'required_fields'=>[]]);
        $base='/products/parameter-master';
        $this->actingAs($designer)->getJson($base.'?brand=Brand%20A')
            ->assertOk()->assertJsonPath('page.total',2)->assertJsonPath('page.data.0.brand','Brand A')
            ->assertJsonPath('brands',['Brand A','Brand B']);
        $this->getJson($base.'?brand=Brand%20A&q=002')
            ->assertOk()->assertJsonPath('page.total',1)->assertJsonPath('page.data.0.sku','BRAND-A-002');
        $this->actingAs($factory)->getJson($base.'?brand=Brand%20B')->assertOk()
            ->assertJsonPath('page.total',0)->assertJsonPath('brands',['Brand A']);
        $this->getJson($base.'?brand=Brand%20A')->assertOk()->assertJsonPath('page.total',1);
    }

    public function test_filled_filter_and_personal_reversible_sku_visibility(): void
    {
        $p=Product::create(['sku'=>'FILTER-A','name'=>'Fixture','brand'=>'Filter Brand','weight_kg'=>1.2]);
        $other=Product::create(['sku'=>'FILTER-B','name'=>'Fixture','brand'=>'Filter Brand']);
        $designer=$this->actor(['products.design.operate']);
        $ops=$this->actor(['products.view','products.operate']);
        $factory=$this->actor(['products.parameters.submit']);
        ProductParameterTask::create(['product_id'=>$p->id,'assigned_user_id'=>$factory->id,'enabled'=>true,'is_required'=>false,'required_fields'=>[]]);
        $base='/products/parameter-master';
        $row=$this->actingAs($designer)->getJson($base.'?status=unfilled&brand=Filter%20Brand')
            ->assertOk()->assertJsonPath('page.total',2)->assertJsonPath('page.data.0.filled',false)->json('page.data.0');
        $saved=$this->postJson($base.'/'.$p->id,['revision'=>$row['revision'],'patch'=>['net_weight_kg'=>1.1]])
            ->assertOk()->assertJsonPath('filled',true)->json();
        $this->getJson($base.'?status=filled&brand=Filter%20Brand')->assertOk()->assertJsonPath('page.total',1)->assertJsonPath('page.data.0.id',$p->id);
        $this->getJson($base.'?status=unfilled')->assertOk()->assertJsonPath('page.total',1)->assertJsonPath('page.data.0.id',$other->id);
        $this->putJson($base.'/'.$p->id.'/visibility',['hidden'=>true])->assertOk()->assertJsonPath('hidden',true);
        $this->getJson($base.'?status=filled')->assertOk()->assertJsonPath('page.total',0)->assertJsonPath('hidden_count',1);
        $this->getJson($base.'?visibility=hidden&status=filled')->assertOk()->assertJsonPath('page.total',1)->assertJsonPath('page.data.0.hidden',true);
        $this->getJson($base.'?visibility=all')->assertOk()->assertJsonPath('page.total',2);
        $this->getJson($base.'?product_id='.$p->id)->assertOk()->assertJsonPath('page.total',1)->assertJsonPath('page.data.0.values.net_weight_kg',1.1);
        $this->actingAs($ops)->getJson($base.'?status=filled')->assertOk()->assertJsonPath('page.total',1)->assertJsonPath('hidden_count',0);
        $this->actingAs($factory)->putJson($base.'/'.$other->id.'/visibility',['hidden'=>true])->assertForbidden();
        $this->actingAs($designer)->putJson($base.'/'.$p->id.'/visibility',['hidden'=>false])->assertOk();
        $this->getJson($base.'?status=filled')->assertOk()->assertJsonPath('page.total',1)->assertJsonPath('hidden_count',0);
        $this->postJson($base.'/'.$p->id,['revision'=>$saved['revision'],'patch'=>['net_weight_kg'=>null]])
            ->assertOk()->assertJsonPath('filled',false);
        $this->getJson($base.'?status=unfilled')->assertOk()->assertJsonPath('page.total',2);
        $this->assertDatabaseCount('products',2);
        $this->assertDatabaseCount('product_parameter_submissions',2);
    }

    public function test_field_filters_combine_before_pagination_with_scope_and_visibility(): void
    {
        $designer=$this->actor(['products.design.operate']);
        $factory=$this->actor(['products.parameters.submit']);
        $this->actingAs($designer);
        $base='/products/parameter-master';
        for($i=1;$i<=22;$i++)Product::create(['sku'=>sprintf('FIELD-A%02d',$i),'name'=>'Fixture','brand'=>'Filter']);
        $p=Product::create(['sku'=>'FIELD-B','name'=>'Fixture','brand'=>'Filter','length_cm'=>10,'width_cm'=>20,'height_cm'=>30,'weight_kg'=>1.2]);
        $q=Product::create(['sku'=>'FIELD-C','name'=>'Fixture','brand'=>'Filter','length_cm'=>10,'shipping_weight_kg'=>2]);
        $r=Product::create(['sku'=>'FIELD-D','name'=>'Fixture','brand'=>'Other','length_cm'=>10,'width_cm'=>20,'height_cm'=>30,'weight_kg'=>1.2]);
        $master=app(SharedProductParameters::class);
        $master->save($p->id,$master->forProductIds([$p->id])[$p->id]['revision'],['net_weight_kg'=>1],$designer);
        $this->getJson($base.'?brand=Filter&field_filters[product_size]=empty&per_page=20&page=2')->assertOk()->assertJsonPath('page.total',22)->assertJsonCount(2,'page.data');
        $this->getJson($base.'?brand=Filter&field_filters[product_size]=partial')->assertOk()->assertJsonPath('page.total',1)->assertJsonPath('page.data.0.id',$q->id);
        $filter='?brand=Filter&status=filled&field_filters[product_size]=complete&field_filters[net_weight_kg]=filled&field_filters[weight_kg]=filled&field_filters[shipping_weight_kg]=empty';
        $this->getJson($base.$filter)->assertOk()->assertJsonPath('page.total',1)->assertJsonPath('page.data.0.id',$p->id);
        $this->putJson($base.'/'.$p->id.'/visibility',['hidden'=>true])->assertOk();
        $this->getJson($base.$filter)->assertOk()->assertJsonPath('page.total',0);
        $this->getJson($base.$filter.'&visibility=hidden')->assertOk()->assertJsonPath('page.total',1);
        $this->putJson($base.'/'.$p->id.'/visibility',['hidden'=>false])->assertOk();
        ProductParameterTask::create(['product_id'=>$q->id,'assigned_user_id'=>$factory->id,'enabled'=>true,'is_required'=>false,'required_fields'=>[]]);
        $this->actingAs($factory)->getJson($base.'?field_filters[product_size]=complete')->assertOk()->assertJsonPath('page.total',0);
        $this->getJson($base.'?field_filters[shipping_weight_kg]=filled')->assertOk()->assertJsonPath('page.total',1)->assertJsonPath('page.data.0.id',$q->id);
        $this->getJson($base.'?field_filters[unknown]=empty')->assertUnprocessable();
        $this->getJson($base.'?field_filters[weight_kg]=partial')->assertUnprocessable();
        $this->assertDatabaseCount('product_parameter_submissions',1);
    }

    public function test_unverified_estimate_is_visible_but_not_invented_for_actual_shipment_box(): void
    {
        $p=Product::create(['sku'=>'ESTIMATE-ONLY','name'=>'Fixture']);
        $designer=$this->actor(['products.design.operate']);
        $s=app(SharedProductParameters::class);
        $row=$s->forProductIds([$p->id])[$p->id];
        $s->save($p->id,$row['revision'],['units_per_carton'=>6,'carton_length_cm'=>35.1,'carton_width_cm'=>40.4,'carton_height_cm'=>39.7,'estimated_contents_kg'=>12,'carton_auxiliary_kg'=>2],$designer);
        $payload=['warehouse_id'=>null,'lines'=>[['product_id'=>$p->id,'sku'=>$p->sku,'units_per_carton'=>6]],'cartons'=>[['carton_no'=>1,'lines'=>[['product_id'=>$p->id,'qty'=>6]]]]];
        $docs=app(\App\Modules\Inventory\Application\IndependentRestock\DocumentSnapshot::class);
        $plan=$docs->enrich($payload);
        $this->assertSame(14.0,$plan['cartons'][0]['weight_kg']);
        $actual=$docs->enrich($payload,true);
        $this->assertNull($actual['cartons'][0]['weight_kg']);
        $this->assertNull($actual['cartons'][0]['length_cm']);
        $payload['cartons'][0]['weight_kg']=11.7;
        $this->assertSame(11.7,$docs->enrich($payload,true)['cartons'][0]['weight_kg']);
    }
}
