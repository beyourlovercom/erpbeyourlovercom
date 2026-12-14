<?php

namespace Tests\Feature\Products;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Products\Application\ProductDesignData;
use App\Modules\Products\Application\SharedProductParameters;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductParameterSubmission;
use App\Modules\Products\Infrastructure\Models\ProductParameterTask;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class SharedProductParametersTest extends TestCase
{
    use RefreshDatabase;

    private function actor(array $permissions): User
    {
        $u=User::factory()->create(['is_active'=>true]);
        $r=Role::create(['key'=>'shared-'.uniqid(),'label'=>'Shared fixture']);
        foreach ($permissions as $key) $r->permissions()->firstOrCreate(['key'=>$key],['label'=>$key]);
        $u->roles()->attach($r);
        return $u;
    }

    private function product(string $sku='SHARED-FIXTURE'): Product
    {
        return Product::create(['sku'=>$sku,'name'=>'Fixture','length_cm'=>29.2,'weight_kg'=>1.2,'barcode_69'=>'6977291391350']);
    }

    private function assign(Product $p, User $u): void
    {
        ProductParameterTask::create(['product_id'=>$p->id,'enabled'=>true,'is_required'=>false,'assigned_user_id'=>$u->id,'required_fields'=>[]]);
    }

    private function row(SharedProductParameters $s, Product $p): array
    {
        return $s->forProductIds([$p->id])[$p->id];
    }

    public function test_fast_filled_status_matches_exact_projection_for_legacy_and_clear_cases(): void
    {
        $manager=$this->actor(['products.view','products.operate']);
        $this->actingAs($manager);
        $master=app(SharedProductParameters::class);
        $ids=[];
        $add=function($p,$status,$measurements)use($manager){
            return ProductParameterSubmission::create(['product_id'=>$p->id,'created_by'=>$manager->id,'status'=>$status,'measurements'=>$measurements,'accessories'=>[],'submitted_at'=>now(),'reviewed_at'=>now()]);
        };
        $make=function($name)use(&$ids){
            $p=Product::create(['sku'=>'STATUS-PROOF-'.$name,'name'=>'Fixture','weight_kg'=>1.2]);
            $ids[]=$p->id;return $p;
        };
        $make('native');
        $p=$make('draft');$add($p,'design_draft',['material'=>'draft only']);
        $p=$make('approved');$add($p,'approved',['material'=>'old']);$add($p,'approved',['net_weight_kg'=>0]);
        $p=$make('approved-latest');$add($p,'approved',['net_weight_kg'=>2]);
        $p=$make('invalid');$add($p,'approved',['net_weight_kg'=>-2,'material'=>false]);
        $p=$make('profile');\App\Modules\Products\Infrastructure\Models\ProductPackagingProfile::create(['product_id'=>$p->id,'preset_key'=>'carton','units_per_carton'=>4,'is_active'=>true]);
        $p=$make('reference');$add($p,'restock_ref',['units_per_carton'=>4,'carton_length_cm'=>40]);
        $p=$make('restock-actual');$add($p,'restock_actual',['units_per_carton'=>4,'carton_gross_weight_kg'=>7]);
        $p=$make('evidence-only');$add($p,'restock_actual',['_shared_revision'=>'old','units_per_carton'=>4]);
        $p=$make('legacy-design');$add($p,'design_ref',['net_weight_kg'=>1.1]);
        $p=$make('explicit-null');$add($p,'approved',['net_weight_kg'=>1.5]);
        $master->save($p->id,$master->forProductIds([$p->id])[$p->id]['revision'],['net_weight_kg'=>null],$manager);
        $p=$make('native-clear');$master->save($p->id,$master->forProductIds([$p->id])[$p->id]['revision'],['weight_kg'=>null],$manager);
        $p=$make('stored');$master->save($p->id,$master->forProductIds([$p->id])[$p->id]['revision'],['flat_card_top'=>0],$manager);
        $p=$make('unknown-source');$add($p,'parameter_master',['values'=>['net_weight_kg'=>1.2],'sources'=>['net_weight_kg'=>['source'=>'unrecognized']]]);
        $p=$make('override-mixed');$add($p,'approved',['material'=>'old','net_weight_kg'=>2]);$master->save($p->id,$master->forProductIds([$p->id])[$p->id]['revision'],['material'=>null],$manager);
        $expected=array_map(fn($r)=>$master->isFilled($r),$master->forProductIds($ids));
        $actual=$master->filledForProductIds($ids);ksort($expected);ksort($actual);
        $this->assertSame($expected,$actual);
        $this->assertCount(count($ids),$actual);
    }

    public function test_three_people_edit_same_values_with_field_audit_and_no_historical_mutation(): void
    {
        $p=$this->product();
        $designer=$this->actor(['products.design.operate']);
        $factory=$this->actor(['products.parameters.submit']);
        $ops=$this->actor(['products.view','products.operate']);
        $this->assign($p,$factory);
        $s=app(SharedProductParameters::class);
        $start=$this->row($s,$p);
        $this->assertEquals(29.2,$start['values']['product_length_cm']);
        $this->assertSame('6977291391350',$start['values']['barcode_69']);
        $this->assertNull($start['values']['carton_gross_weight_kg']);
        $a=$s->save($p->id,$start['revision'],[
            'package_length_cm'=>33.8,'package_width_cm'=>19.5,'package_height_cm'=>12.2,
            'carton_length_cm'=>35.1,'carton_width_cm'=>40.4,'carton_height_cm'=>39.7,
            'layout_length'=>1,'layout_width'=>2,'layout_height'=>3,
            'estimated_contents_kg'=>12,'carton_auxiliary_kg'=>2,
            'flat_card_material'=>'B3B','barcode_69'=>'06977291391350',
        ],$designer);
        $this->assertSame(6,$a['values']['units_per_carton']);
        $this->assertSame(14.0,$a['values']['carton_gross_weight_kg']);
        $this->assertSame('calculated_estimate',$a['sources']['carton_gross_weight_kg']['source']);
        $this->assertEqualsWithDelta(0.056296188,$a['derived']['carton_cbm'],1e-9);
        $this->assertSame('06977291391350',$p->fresh()->barcode_69);
        $old=ProductParameterSubmission::where('product_id',$p->id)->where('status',SharedProductParameters::STATUS)->sole();
        $historical=$old->measurements;
        $b=$s->save($p->id,$a['revision'],['package_length_cm'=>33.7,'carton_gross_weight_kg'=>11.7],$factory);
        $this->assertSame(11.7,$b['values']['carton_gross_weight_kg']);
        $this->assertSame($factory->id,$b['sources']['carton_gross_weight_kg']['actor_id']);
        $this->assertSame($designer->id,$b['sources']['flat_card_material']['actor_id']);
        $this->assertSame($historical,$old->fresh()->measurements);
        $c=$s->save($p->id,$b['revision'],['estimated_contents_kg'=>10,'flat_card_top'=>1,'product_length_cm'=>29.3],$ops);
        $this->assertSame(11.7,$c['values']['carton_gross_weight_kg']);
        $this->assertSame(33.7,$c['values']['package_length_cm']);
        $this->assertEquals(29.3,$p->fresh()->length_cm);
        $this->assertSame($ops->id,$c['sources']['product_length_cm']['actor_id']);
        $this->assertSame($c,$this->row($s,$p));
        $this->assertDatabaseCount('product_parameter_submissions',3);
        $this->assertDatabaseHas('audit_records',['action'=>'product.shared_parameters.updated','actor_id'=>$factory->id]);
        $this->assertSame($c,$s->save($p->id,$c['revision'],['flat_card_top'=>1],$ops));
        try {
            $s->save($p->id,$a['revision'],['package_length_cm'=>99],$designer);
            $this->fail('stale revision accepted');
        } catch(ValidationException $e) { $this->assertArrayHasKey('revision',$e->errors()); }
        $this->assertSame(33.7,$this->row($s,$p)['values']['package_length_cm']);
    }

    public function test_legacy_actual_wins_and_pending_or_draft_does_not_replace_it(): void
    {
        $p=$this->product();$ops=$this->actor(['products.view','products.operate']);
        $actual=ProductParameterSubmission::create(['product_id'=>$p->id,'created_by'=>$ops->id,'status'=>'restock_actual','measurements'=>[
            'units_per_carton'=>6,'carton_length_cm'=>40.4,'carton_width_cm'=>31.5,'carton_height_cm'=>39.7,'carton_gross_weight_kg'=>11.7,
        ],'accessories'=>[]]);
        ProductParameterSubmission::create(['product_id'=>$p->id,'created_by'=>$ops->id,'status'=>'submitted','measurements'=>['carton_gross_weight_kg'=>99],'accessories'=>[]]);
        $d=app(ProductDesignData::class);
        $d->save($p->id,null,['package_length_mm'=>338,'package_width_mm'=>195,'package_height_mm'=>122,
            'carton_length_mm'=>351,'carton_width_mm'=>404,'carton_height_mm'=>397,'layout_length'=>1,'layout_width'=>2,'layout_height'=>3,
            'estimated_contents_kg'=>12,'carton_auxiliary_kg'=>2],true,$ops);
        $s=app(SharedProductParameters::class);$row=$this->row($s,$p);
        $this->assertSame(11.7,$row['values']['carton_gross_weight_kg']);
        $this->assertSame(40.4,$row['values']['carton_length_cm']);
        $this->assertSame(33.8,$row['values']['package_length_cm']);
        $this->assertSame('legacy_design_estimate',$row['sources']['package_length_cm']['source']);
        $r=$s->save($p->id,$row['revision'],['carton_gross_weight_kg'=>null],$ops);
        $this->assertNull($r['values']['carton_gross_weight_kg']);
        $this->assertNull($this->row($s,$p)['values']['carton_gross_weight_kg']);
        $this->assertSame(11.7,$actual->fresh()->measurements['carton_gross_weight_kg']);
        $this->assertSame('restock_actual',$actual->fresh()->status);
    }

    public function test_factory_is_scoped_and_cannot_adopt_formal_shipping_weight(): void
    {
        $p=$this->product();$other=$this->product('OTHER-SKU');
        $factory=$this->actor(['products.parameters.submit']);$this->assign($p,$factory);
        $s=app(SharedProductParameters::class);
        foreach ([[$other,['net_weight_kg'=>2]],[$p,['shipping_weight_kg'=>3]]] as [$product,$patch]) {
            try {
                $s->save($product->id,$this->row($s,$product)['revision'],$patch,$factory);
                $this->fail('unauthorized save succeeded');
            } catch(HttpException $e) { $this->assertSame(403,$e->getStatusCode()); }
        }
        $this->assertDatabaseCount('product_parameter_submissions',0);
        $row=$s->save($p->id,$this->row($s,$p)['revision'],['net_weight_kg'=>1.1],$factory);
        $this->assertSame(1.1,$row['values']['net_weight_kg']);
        $this->assertEquals(1.2,$p->fresh()->weight_kg);
    }

    public function test_carton_count_change_requires_reconfirmation_and_native_change_invalidates_revision(): void
    {
        $p=$this->product();$ops=$this->actor(['products.view','products.operate']);$s=app(SharedProductParameters::class);
        $a=$s->save($p->id,$this->row($s,$p)['revision'],['units_per_carton'=>6,'carton_length_cm'=>40,'carton_gross_weight_kg'=>11],$ops);
        try {
            $s->save($p->id,$a['revision'],['units_per_carton'=>8],$ops);
            $this->fail('mixed carton accepted');
        } catch(ValidationException $e) { $this->assertArrayHasKey('patch.units_per_carton',$e->errors()); }
        $b=$s->save($p->id,$a['revision'],['units_per_carton'=>8,'carton_length_cm'=>40,'carton_gross_weight_kg'=>null],$ops);
        $this->assertSame(8,$b['values']['units_per_carton']);
        $this->assertNull($b['values']['carton_gross_weight_kg']);
        $p->update(['length_cm'=>30]);
        $this->expectException(ValidationException::class);
        $s->save($p->id,$b['revision'],['flat_card_material'=>'X'],$ops);
    }
    public function test_calculated_values_clear_or_become_explicit_without_reintroducing_old_estimates(): void
    {
        $p=$this->product();$ops=$this->actor(['products.view','products.operate']);$s=app(SharedProductParameters::class);
        $a=$s->save($p->id,$this->row($s,$p)['revision'],['estimated_contents_kg'=>12,'carton_auxiliary_kg'=>2],$ops);
        $b=$s->save($p->id,$a['revision'],['estimated_contents_kg'=>null],$ops);
        $this->assertNull($b['values']['carton_gross_weight_kg']);
        $c=$s->save($p->id,$b['revision'],['estimated_contents_kg'=>12],$ops);
        $this->assertSame(14.0,$c['values']['carton_gross_weight_kg']);
        $d=$s->save($p->id,$c['revision'],['carton_gross_weight_kg'=>14],$ops);
        $this->assertSame('shared_edit',$d['sources']['carton_gross_weight_kg']['source']);
        $e=$s->save($p->id,$d['revision'],['estimated_contents_kg'=>8],$ops);
        $this->assertSame(14.0,$e['values']['carton_gross_weight_kg']);
    }

    public function test_complete_impossible_carton_is_rejected(): void
    {
        $p=$this->product();$ops=$this->actor(['products.view','products.operate']);$s=app(SharedProductParameters::class);
        try {
            $s->save($p->id,$this->row($s,$p)['revision'],[
                'package_length_cm'=>10,'package_width_cm'=>10,'package_height_cm'=>10,
                'carton_length_cm'=>10,'carton_width_cm'=>10,'carton_height_cm'=>10,'units_per_carton'=>2,
            ],$ops);
            $this->fail('impossible carton accepted');
        } catch(ValidationException $e) { $this->assertArrayHasKey('patch.units_per_carton',$e->errors()); }
        $this->assertDatabaseCount('product_parameter_submissions',0);
    }

    public function test_native_weight_uses_existing_evidence_and_never_uses_estimated_weight(): void
    {
        $p=$this->product();$ops=$this->actor(['products.view','products.operate']);$s=app(SharedProductParameters::class);
        $this->actingAs($ops);
        $a=$s->save($p->id,$this->row($s,$p)['revision'],['weight_kg'=>1.3,'shipping_weight_kg'=>2.1],$ops);
        $this->assertSame(1.3,$a['values']['weight_kg']);
        $this->assertSame(2.1,$a['values']['shipping_weight_kg']);
        $p->refresh();
        $this->assertNotNull($p->weight_evidence_id);
        $this->assertNotNull($p->shipping_weight_evidence_id);
        $this->assertSame($ops->id,$a['sources']['weight_kg']['actor_id']);
        $b=$s->save($p->id,$a['revision'],['weight_kg'=>null],$ops);
        $this->assertNull($b['values']['weight_kg']);
        $this->assertNull($p->fresh()->weight_evidence_id);
    }

}
