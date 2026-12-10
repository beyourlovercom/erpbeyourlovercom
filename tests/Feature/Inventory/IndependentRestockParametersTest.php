<?php

namespace Tests\Feature\Inventory;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Inventory\Application\IndependentRestock\RestockService;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Products\Application\ProductRestockParameters;
use App\Modules\Products\Application\ProductLogisticsProjection;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductParameterSubmission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class IndependentRestockParametersTest extends TestCase
{
    use RefreshDatabase;

    public function test_confirmed_reference_reused_without_overwriting_approved_or_mixed_carton(): void
    {
        self::assertSame('sqlite',DB::getDriverName());
        self::assertSame(':memory:',DB::connection()->getDatabaseName());
        $u=User::factory()->create(['is_active'=>true]);
        $w=Warehouse::create(['slug'=>'ref-fixture','code'=>'REFT','name'=>'Fixture']);
        $p=Product::create(['sku'=>'RESTOCK-PARAM-A','name'=>'A','is_active'=>true]);
        $q=Product::create(['sku'=>'RESTOCK-PARAM-B','name'=>'B','is_active'=>true]);
        $approved=ProductParameterSubmission::create(['product_id'=>$p->id,'created_by'=>$u->id,'task_id'=>null,'status'=>'approved','measurements'=>['units_per_carton'=>12,'carton_length_cm'=>60,'carton_width_cm'=>40,'carton_height_cm'=>40,'carton_gross_weight_kg'=>15.5,'package_length_cm'=>10,'package_width_cm'=>8,'package_height_cm'=>6,'color_box_gross_kg'=>0.9],'accessories'=>[],'reviewed_by'=>$u->id,'reviewed_at'=>now(),'submitted_at'=>now()]);
        $reader=app(ProductRestockParameters::class);
        $data=$reader->forProductIds([$p->id,$q->id]);
        self::assertSame(12,$data[$p->id]['units_per_carton']);
        self::assertSame(15.5,$data[$p->id]['carton_gross_weight_kg']);
        self::assertSame(0.9,$data[$p->id]['unit_weight_kg']);
        self::assertNull($data[$q->id]['units_per_carton']);
        $input=['reference'=>'PARAM-1','warehouse_id'=>$w->id,'lines'=>[
            ['product_id'=>$p->id,'requested_qty'=>14,'rounding'=>'exact'],
            ['product_id'=>$q->id,'requested_qty'=>14,'units_per_carton'=>6,'rounding'=>'exact','reference_parameters'=>['units_per_carton'=>6,'unit_length_cm'=>12,'unit_width_cm'=>8,'unit_height_cm'=>5,'unit_weight_kg'=>0.5]]
        ],'cartons'=>[]];
        $svc=app(RestockService::class);
        $id=$svc->save($input,$u);
        $input['revision']=0;
        $svc->save($input,$u,$id,'arrange');
        $v1=DB::table('independent_restock_versions')->where('order_id',$id)->where('version',1)->value('payload');
        $snapshot=json_decode($v1,true);
        self::assertSame(12,$snapshot['lines'][0]['units_per_carton']);
        self::assertEquals(15.5,$snapshot['cartons'][0]['weight_kg']);
        self::assertNull($snapshot['cartons'][1]['weight_kg']);
        $input['revision']=1;
        $input['lines'][0]['actual_qty']=14;
        $input['lines'][1]['actual_qty']=14;
        $input['lines'][0]['reference_parameters']=['units_per_carton'=>12,'unit_weight_kg'=>99,'carton_gross_weight_kg'=>999];
        $input['cartons']=[
            ['carton_no'=>1,'lines'=>[['product_id'=>$p->id,'qty'=>12]]],
            ['carton_no'=>2,'lines'=>[['product_id'=>$q->id,'qty'=>6]],'weight_kg'=>4.5,'length_cm'=>30,'width_cm'=>20,'height_cm'=>10],
            ['carton_no'=>3,'lines'=>[['product_id'=>$q->id,'qty'=>6]],'weight_kg'=>4.5,'length_cm'=>30,'width_cm'=>20,'height_cm'=>10],
            ['carton_no'=>4,'lines'=>[['product_id'=>$p->id,'qty'=>2],['product_id'=>$q->id,'qty'=>2]],'weight_kg'=>99,'length_cm'=>99,'width_cm'=>99,'height_cm'=>99],
        ];
        $input['reconciliation_token']=app(\App\Modules\Inventory\Application\IndependentRestock\Reconciliation::class)->review($id,$input,$u)['token'];
        $input['differences_confirmed']=true;
        $svc->save($input,$u,$id,'finalize');
        $data=$reader->forProductIds([$p->id,$q->id]);
        self::assertSame(0.9,$data[$p->id]['unit_weight_kg']);
        self::assertSame(15.5,$data[$p->id]['carton_gross_weight_kg']);
        self::assertSame(6,$data[$q->id]['units_per_carton']);
        self::assertSame(4.5,$data[$q->id]['carton_gross_weight_kg']);
        self::assertSame(30.0,$data[$q->id]['carton_length_cm']);
        self::assertSame(0.5,$data[$q->id]['unit_weight_kg']);
        self::assertSame('approved',$approved->fresh()->status);
        self::assertSame(15.5,$approved->fresh()->measurements['carton_gross_weight_kg']);
        $this->assertDatabaseHas('product_parameter_submissions',['product_id'=>$q->id,'status'=>ProductRestockParameters::STATUS,'reviewed_by'=>null,'reviewed_at'=>null]);
        $this->assertDatabaseMissing('product_parameter_submissions',['product_id'=>$q->id,'status'=>'approved']);
        $this->assertDatabaseHas('audit_records',['action'=>'product.restock_parameters.reference_added','actor_id'=>$u->id]);
        self::assertSame($v1,DB::table('independent_restock_versions')->where('order_id',$id)->where('version',1)->value('payload'));
        $row=collect(app(ProductLogisticsProjection::class)->rows([$q->id]))->first();
        self::assertSame('30×20×10',$row['carton_dimensions']);
        self::assertSame('含备货实测参考（未审核）',$row['restock_parameter_source']);
        self::assertSame('待测量',$row['shipping_status']);
        $new=['reference'=>'PARAM-2','warehouse_id'=>$w->id,'lines'=>[['product_id'=>$q->id,'requested_qty'=>12,'rounding'=>'exact']],'cartons'=>[]];
        $id2=$svc->save($new,$u);$new['revision']=0;$svc->save($new,$u,$id2,'arrange');
        $v=json_decode(DB::table('independent_restock_versions')->where('order_id',$id2)->value('payload'),true);
        self::assertSame(6,$v['lines'][0]['units_per_carton']);
        self::assertCount(2,$v['cartons']);
        self::assertEquals(4.5,$v['cartons'][0]['weight_kg']);
        self::assertEquals(4.5,$v['cartons'][1]['weight_kg']);
        self::assertEquals(0.5,$v['lines'][0]['unit_gross_kg']);
    }
}
