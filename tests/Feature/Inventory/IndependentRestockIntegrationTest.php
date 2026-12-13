<?php

namespace Tests\Feature\Inventory;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\Permission;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Products\Infrastructure\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class IndependentRestockIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private function employee(array $permissions): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $role = Role::create(['key' => 'restock-test-'.$user->id, 'label' => 'Restock test']);
        foreach ($permissions as $key) {
            $permission = Permission::firstOrCreate(['key' => $key], ['label' => $key]);
            $role->permissions()->attach($permission);
        }
        $user->roles()->attach($role);
        return $user;
    }

    public function test_shared_product_parameters_are_saved_immediately_and_visible_on_product_detail(): void
    {
        $this->withoutVite();
        $p=Product::create(['sku'=>'SHARED-PARAM','name'=>'Fixture','is_active'=>true,'length_cm'=>25,'width_cm'=>18,'height_cm'=>10,'shipping_weight_kg'=>0.673]);
        $url='/logistics/independent-restock/products/'.$p->id.'/parameters';
        $input=['parameters'=>['units_per_carton'=>24,'unit_length_cm'=>26,'unit_weight_kg'=>0.7,'carton_length_cm'=>52]];
        $this->actingAs($this->employee(['logistics.view']))->getJson($url)->assertOk()->assertJsonPath('parameters.unit_length_cm',null);
        $this->putJson($url,$input)->assertForbidden();
        $u=$this->employee(['logistics.view','logistics.operate','products.view','products.operate']);
        $first=$this->actingAs($u)->getJson($url)->assertOk()->assertJsonPath('master.length_cm',fn($v)=>(float)$v===25.0)->json('revision');
        $this->putJson($url,$input)->assertUnprocessable();
        $saved=$this->putJson($url,$input+['expected_revision'=>$first])->assertOk()->assertJsonPath('parameters.units_per_carton',24)->assertJsonPath('parameters.unit_length_cm',26)->json();
        $record=\App\Modules\Products\Infrastructure\Models\ProductParameterSubmission::where('product_id',$p->id)->where('status','restock_actual')->sole();
        self::assertEquals(26,$record->measurements['package_length_cm']);
        self::assertEquals(0.7,$record->measurements['color_box_gross_kg']);
        self::assertSame($saved['revision'],$record->measurements['_shared_revision']);
        $this->getJson('/products/parameter-master/'.$p->id.'/history')->assertOk()
            ->assertJsonPath('data.0.before.fields.package_length_cm',null)
            ->assertJsonPath('data.0.after.fields.package_length_cm',26)
            ->assertJsonPath('data.0.before.revision',$first)->assertJsonPath('data.0.after.revision',$saved['revision']);
        $this->get('/products/'.$p->id)->assertOk()->assertInertia(fn($page)=>$page->component('Products/Show')->where('sharedPackagingMeasurements.package_length_cm',26)->where('sharedPackagingMeasurements.units_per_carton',24)->where('sharedPackagingMeasurements.color_box_gross_kg',0.7));
        $next=$this->putJson($url,['parameters'=>['unit_length_cm'=>27],'expected_revision'=>$saved['revision']])->assertOk()->assertJsonPath('parameters.unit_length_cm',27)->json();
        $this->putJson($url,['parameters'=>['unit_length_cm'=>99],'expected_revision'=>$saved['revision']])->assertUnprocessable();
        $next=$this->putJson($url,['parameters'=>['units_per_carton'=>12],'expected_revision'=>$next['revision']])->assertOk()->assertJsonPath('parameters.units_per_carton',12)->assertJsonPath('parameters.carton_length_cm',null)->json();
        $this->assertDatabaseMissing('product_parameter_submissions',['product_id'=>$p->id,'status'=>'approved']);
        $approved=\App\Modules\Products\Infrastructure\Models\ProductParameterSubmission::create(['product_id'=>$p->id,'created_by'=>$u->id,'status'=>'approved','measurements'=>['package_length_cm'=>29],'accessories'=>[],'reviewed_by'=>$u->id,'reviewed_at'=>now(),'submitted_at'=>now()]);
        $current=$this->getJson($url)->assertOk()->assertJsonPath('parameters.unit_length_cm',27)->json();
        $this->putJson($url,['parameters'=>['unit_length_cm'=>null],'expected_revision'=>$current['revision']])->assertOk()->assertJsonPath('parameters.unit_length_cm',null);
        $this->getJson($url)->assertOk()->assertJsonPath('parameters.unit_length_cm',null);
        self::assertEquals(29,$approved->fresh()->measurements['package_length_cm']);
        $this->assertDatabaseCount('independent_restock_orders',0);
        $this->assertDatabaseHas('audit_records',['action'=>'product.restock_parameters.actual_saved','actor_id'=>$u->id]);
    }

    public function test_list_edits_are_document_only_by_default_and_explicit_sync_is_atomic(): void
    {
        $this->withoutVite();
        $u=$this->employee(['logistics.view','logistics.operate','products.view','products.operate']);
        $designer=$this->employee(['products.design.operate']);
        $this->actingAs($u);
        $w=Warehouse::create(['slug'=>'actual-params','code'=>'ACTP','name'=>'Fixture']);
        $p=Product::create(['sku'=>'ACTUAL-PARAM-A','name'=>'A','is_active'=>true]);
        $q=Product::create(['sku'=>'ACTUAL-PARAM-B','name'=>'B','is_active'=>true]);
        $base='/logistics/independent-restock';
        $url=$base.'/products/'.$p->id.'/parameters';
        $first=$this->getJson($url)->assertOk()->json('revision');
        $fresh=$this->putJson($url,['expected_revision'=>$first,'parameters'=>['units_per_carton'=>24,'unit_length_cm'=>25,'unit_width_cm'=>18,'unit_height_cm'=>7,'unit_weight_kg'=>0.67,'carton_length_cm'=>52.5,'carton_width_cm'=>49,'carton_height_cm'=>33.2,'carton_gross_weight_kg'=>17.1]])->assertOk()->json();
        $line=['product_id'=>$p->id,'requested_qty'=>24,'rounding'=>'exact','units_per_carton'=>12,'code'=>'CODE-A','parameter_edits'=>['units_per_carton'=>12,'code'=>'CODE-A']];
        $input=['warehouse_id'=>$w->id,'lines'=>[$line],'cartons'=>[]];
        $id=$this->postJson($base,$input)->assertCreated()->json('id');
        $this->getJson($url)->assertOk()->assertJsonPath('revision',$fresh['revision'])->assertJsonPath('parameters.units_per_carton',24)->assertJsonPath('parameters.code',null);
        $this->putJson($base.'/'.$id,$input+['action'=>'arrange','revision'=>0])->assertOk();
        $snapshot=DB::table('independent_restock_versions')->where('order_id',$id)->where('version',1)->value('payload');

        $stale=$this->getJson($base.'/products?q=ACTUAL-PARAM-A&warehouse_id='.$w->id)->assertOk()->assertJsonPath('0.parameter_revision',$fresh['revision'])->json('0.parameter_revision');
        $changed=$this->actingAs($designer)->postJson('/products/parameter-master/'.$p->id,['revision'=>$stale,'patch'=>['carton_gross_weight_kg'=>18]])->assertOk()->json();
        $this->actingAs($u);
        $sync=$line+['sync_parameters'=>true,'parameter_revision'=>$stale];
        $counts=[DB::table('independent_restock_orders')->count(),DB::table('product_parameter_submissions')->count(),DB::table('audit_records')->count()];
        $this->postJson($base,['warehouse_id'=>$w->id,'lines'=>[$sync],'cartons'=>[]])->assertUnprocessable();
        self::assertSame($counts,[DB::table('independent_restock_orders')->count(),DB::table('product_parameter_submissions')->count(),DB::table('audit_records')->count()]);
        $sync['parameter_revision']=$changed['revision'];
        $this->postJson($base,['warehouse_id'=>$w->id,'lines'=>[$sync],'cartons'=>[]])->assertCreated();
        $new=$this->getJson($url)->assertOk()->assertJsonPath('parameters.units_per_carton',12)->assertJsonPath('parameters.code','CODE-A')->assertJsonPath('parameters.carton_length_cm',null)->assertJsonPath('parameters.carton_gross_weight_kg',null)->assertJsonPath('parameters.unit_length_cm',25)->json();
        $this->getJson('/products/parameter-master/'.$p->id.'/history')->assertOk()->assertJsonPath('data.0.before.fields.units_per_carton',24)->assertJsonPath('data.0.after.fields.units_per_carton',12)->assertJsonPath('data.0.before.fields.carton_gross_weight_kg',18)->assertJsonPath('data.0.after.fields.carton_gross_weight_kg',null)->assertJsonPath('data.0.after.revision',$new['revision']);
        $this->getJson($base.'/products/'.$q->id.'/parameters')->assertOk()->assertJsonPath('parameters.units_per_carton',null)->assertJsonPath('parameters.code',null);
        self::assertSame($snapshot,DB::table('independent_restock_versions')->where('order_id',$id)->where('version',1)->value('payload'));
    }

    public function test_reference_auto_generated_and_draft_editable_but_frozen_after_v1(): void
    {
        $u=$this->employee(['logistics.view','logistics.operate']);
        $this->actingAs($u);
        $w=Warehouse::create(['slug'=>'ref-auto','code'=>'REFA','name'=>'Fixture']);
        $p=Product::create(['sku'=>'REF-AUTO','name'=>'Fixture','is_active'=>true]);
        $url='/logistics/independent-restock';
        $input=['warehouse_id'=>$w->id,'lines'=>[['product_id'=>$p->id,'requested_qty'=>12,'units_per_carton'=>12,'rounding'=>'exact']],'cartons'=>[]];
        $id=$this->postJson($url,$input)->assertCreated()->json('id');
        $first=DB::table('independent_restock_orders')->where('id',$id)->value('reference');
        self::assertMatchesRegularExpression('/^007-BH-[0-9]{8}-[A-F0-9]{10}$/',$first);
        $id2=$this->postJson($url,$input+['reference'=>''])->assertCreated()->json('id');
        self::assertNotSame($first,DB::table('independent_restock_orders')->where('id',$id2)->value('reference'));
        $this->putJson($url.'/'.$id,$input+['revision'=>0,'action'=>'save','reference'=>'MANUAL-BH'])->assertOk();
        $this->postJson($url,$input+['reference'=>'MANUAL-BH'])->assertUnprocessable();
        $this->putJson($url.'/'.$id,$input+['revision'=>1,'action'=>'arrange'])->assertOk();
        $this->assertDatabaseHas('independent_restock_orders',['id'=>$id,'reference'=>'MANUAL-BH','status'=>'arranged']);
        $this->putJson($url.'/'.$id,$input+['revision'=>2,'action'=>'save','reference'=>'OTHER'])->assertUnprocessable();
        $payload=json_decode(DB::table('independent_restock_versions')->where('order_id',$id)->where('version',1)->value('payload'),true);
        self::assertSame('MANUAL-BH',$payload['reference']);
    }

    public function test_v1_can_be_revised_by_another_operator_and_latest_download_replaces_supply(): void
    {
        $w=Warehouse::create(['slug'=>'revise-v1','code'=>'RV1','name'=>'Fixture']);
        $a=Product::create(['sku'=>'REVISE-A','name'=>'A','is_active'=>true]);
        $b=Product::create(['sku'=>'REVISE-B','name'=>'B','is_active'=>true]);
        $c=Product::create(['sku'=>'REVISE-C','name'=>'C','is_active'=>true]);
        $u=$this->employee(['logistics.view','logistics.operate']);
        $this->actingAs($u);
        $url='/logistics/independent-restock';
        $input=['reference'=>'REVISE-1','warehouse_id'=>$w->id,'lines'=>[
            ['product_id'=>$a->id,'requested_qty'=>13,'units_per_carton'=>12,'rounding'=>'up'],
            ['product_id'=>$b->id,'requested_qty'=>6,'units_per_carton'=>6,'rounding'=>'exact'],
        ],'cartons'=>[]];
        $id=$this->postJson($url,$input)->assertCreated()->json('id');
        $url.='/'.$id;
        $this->putJson($url,$input+['revision'=>0,'action'=>'arrange'])->assertOk();
        $old=DB::table('independent_restock_versions')->where('order_id',$id)->where('version',1)->first();
        $snapshot=json_decode($old->payload,true);
        $input['lines']=[
            ['product_id'=>$a->id,'requested_qty'=>30,'units_per_carton'=>12,'rounding'=>'up'],
            ['product_id'=>$c->id,'requested_qty'=>5,'units_per_carton'=>null,'rounding'=>'exact'],
        ];
        $input['cartons']=array_values(array_filter($snapshot['cartons'],fn($box)=>$box['lines'][0]['product_id']===$a->id));
        $this->actingAs($this->employee(['logistics.view']))->putJson($url,$input+['revision'=>1,'action'=>'revise_v1'])->assertForbidden();
        $second=$this->employee(['logistics.view','logistics.operate']);
        $this->actingAs($second)->putJson($url,$input+['revision'=>1,'action'=>'revise_v1'])->assertOk();
        $this->putJson($url,$input+['revision'=>1,'action'=>'revise_v1'])->assertStatus(409);
        $data=$this->getJson($url)->assertOk()->assertJsonPath('versions.0.payload.v1_revision',2)->assertJsonPath('versions.0.payload.lines.0.actual_qty',36)->assertJsonPath('versions.0.payload.lines.1.actual_qty',5)->json();
        self::assertCount(3,$data['versions'][0]['payload']['cartons']);
        $this->assertDatabaseCount('independent_restock_versions',1);
        $this->assertDatabaseHas('audit_records',['entity_type'=>'independent_restock_order','entity_id'=>(string)$id,'action'=>'inventory.independent_restock.revise_v1','actor_id'=>$second->id]);
        $supply=app(\App\Modules\Inventory\Application\IndependentRestock\Supply::class)->forWarehouse($w);
        self::assertSame(36,$supply[$a->id]['preparing']);
        self::assertArrayNotHasKey($b->id,$supply);
        self::assertSame(5,$supply[$c->id]['preparing']);
        $workbook=$this->readWorkbook($url.'/versions/1/download','REVISE-1-V1-R2-PI-PL.xlsx');
        self::assertSame(36,$workbook->getSheetByName('PI')->getCell('E5')->getValue());
        self::assertSame(5,$workbook->getSheetByName('PI')->getCell('E6')->getValue());
        $workbook->disconnectWorksheets();
        $latest=DB::table('independent_restock_versions')->where('order_id',$id)->where('version',1)->first();
        self::assertSame($old->created_at,$latest->created_at);
        $final=$data['versions'][0]['payload'];
        $final['cartons'][]=['carton_no'=>4,'lines'=>[['product_id'=>$c->id,'qty'=>5]]];
        $review=$this->postJson($url.'/reconciliation',$final+['revision'=>2])->assertOk()->json('token');
        $this->putJson($url,$final+['revision'=>2,'action'=>'finalize','differences_confirmed'=>true,'reconciliation_token'=>$review])->assertOk();
        $this->putJson($url,$input+['revision'=>3,'action'=>'revise_v1'])->assertStatus(409);
        self::assertSame($latest->payload,DB::table('independent_restock_versions')->where('order_id',$id)->where('version',1)->value('payload'));
        $this->assertDatabaseCount('warehouse_inventory',0);
    }

    public function test_carton_first_v2_ai_preview_draft_and_final_are_independent_of_v1(): void
    {
        $this->actingAs($this->employee(['logistics.view','logistics.operate']));
        $w=Warehouse::create(['slug'=>'actual-ca','code'=>'CA-ACT','name'=>'Fixture','country_code'=>'CA']);
        $qty=['SF036C'=>18,'VA617A-GREEN'=>12,'TL278B'=>10,'TL278A'=>6,'M2'=>5,'VX219A'=>2,'TW05C'=>2,'VA400A'=>2,'VP757A'=>3,'VA617A'=>16,'VX723A'=>2,'VX607A'=>3,'VA617A-PINK'=>15,'BY489A'=>100,'CL279B'=>2,'MW520A'=>3,'MW820A'=>3];
        $products=[];
        foreach($qty as $sku=>$n)$products[$sku]=Product::create(['sku'=>$sku,'name'=>$sku,'is_active'=>true]);
        $input=['reference'=>'CA-ACTUAL','warehouse_id'=>$w->id,'lines'=>array_map(fn($sku,$n)=>['product_id'=>$products[$sku]->id,'requested_qty'=>$n,'rounding'=>'exact','units_per_carton'=>$sku==='SF036C'?6:null],array_keys($qty),array_values($qty)),'cartons'=>[]];
        $base='/logistics/independent-restock';
        $id=$this->postJson($base,$input)->assertCreated()->json('id');$url=$base.'/'.$id;
        $this->putJson($url,$input+['revision'=>0,'action'=>'arrange'])->assertOk();
        $v1=DB::table('independent_restock_versions')->where('order_id',$id)->value('payload');
        // The master address was missing at V1 confirmation. Populate it later without mutating V1.
        $w->update(['address_line1'=>'2301 Royal Windsor Dr #6','address_line2'=>'TT / 647 9966387','city'=>'Mississauga','state_region'=>'ON','postal_code'=>'L5J1K5']);
        $v1Book=$this->readWorkbook($url.'/versions/1/download','CA-ACTUAL-V1-PI-PL.xlsx');
        self::assertStringContainsString('2301 Royal Windsor Dr #6',$v1Book->getSheet(0)->getCell('B24')->getValue());
        self::assertStringContainsString('L5J1K5',$v1Book->getSheet(0)->getCell('B24')->getValue());
        self::assertSame('PL-加拿大仓',$v1Book->getSheet(1)->getTitle());
        $v1Book->disconnectWorksheets();
        self::assertSame($v1,DB::table('independent_restock_versions')->where('order_id',$id)->value('payload'));

        DB::table('products')->where('id',$products['SF036C']->id)->update(['material_full_name'=>'库存正式品名 SF036C']);
        DB::table('products')->where('id',$products['VA617A-GREEN']->id)->update(['material_full_name'=>'库存正式品名 绿色']);
        $this->getJson($url)->assertOk()->assertJsonPath('inventory_names.'.$products['SF036C']->id,'库存正式品名 SF036C');
        $this->getJson($base.'/products?warehouse_id='.$w->id.'&q=SF036C')->assertOk()->assertJsonPath('0.inventory_description','库存正式品名 SF036C');
        $groups=[['SF036C'=>6],['SF036C'=>6],['SF036C'=>6],['VA617A-GREEN'=>12,'TL278B'=>10,'TL278A'=>6],['M2'=>5,'VX219A'=>2,'TW05C'=>2,'VA400A'=>2,'VP757A'=>3],['VA617A'=>16,'VX723A'=>2,'VX607A'=>3],['VA617A-PINK'=>15,'BY489A'=>100,'CL279B'=>2],['MW520A'=>3],['MW820A'=>1],['MW820A'=>1],['MW820A'=>1]];
        $boxes=[];foreach($groups as $i=>$group)$boxes[]=['carton_no'=>$i+1,'items'=>array_map(fn($sku,$n)=>['sku'=>$sku,'qty'=>$n],array_keys($group),array_values($group)),'weight_kg'=>null,'length_cm'=>null,'width_cm'=>null,'height_cm'=>null];
        $json=['schema_version'=>'1.0','reference'=>'CA-ACTUAL','cartons'=>$boxes,'uncertain_fields'=>['第7箱重量待核实']];
        $preview=$this->postJson($url.'/actual-preview',['revision'=>1,'result'=>json_encode($json)])->assertOk()->json();
        self::assertCount(11,$preview['cartons']);self::assertCount(17,$preview['lines']);
        self::assertSame(204,array_sum(array_column($preview['lines'],'actual_qty')));
        self::assertCount(3,$preview['cartons'][3]['lines']);
        self::assertSame('库存正式品名 SF036C',collect($preview['lines'])->firstWhere('sku','SF036C')['description']);
        self::assertNull($preview['cartons'][0]['weight_kg']);
        $this->assertDatabaseCount('independent_restock_versions',1);
        $bad=$json;$bad['cartons'][0]['items'][0]['sku']='UNKNOWN-SKU';
        $this->postJson($url.'/actual-preview',['revision'=>1,'result'=>json_encode($bad)])->assertOk()->assertJsonPath('needs_review',true)->assertJsonCount(11,'review_cartons')->assertJsonPath('review_cartons.0.items.0.raw_text','UNKNOWN-SKU')->assertJsonPath('review_cartons.0.items.0.qty',6)->assertJsonPath('review_cartons.1.items.0.sku','SF036C');
        $bad=$json;$bad['cartons'][3]['items'][0]=['sku'=>null,'qty'=>12,'raw_text'=>'617绿色'];
        $this->postJson($url.'/actual-preview',['revision'=>1,'result'=>json_encode($bad)])->assertOk()->assertJsonPath('review_cartons.3.items.0.raw_text','617绿色')->assertJsonPath('review_cartons.3.items.0.qty',12);
        $bad=$json;$bad['cartons'][0]['items']=[];
        $this->postJson($url.'/actual-preview',['revision'=>1,'result'=>json_encode($bad)])->assertOk()->assertJsonPath('review_cartons.0.items.0.issue','请补录箱内商品');
        $this->postJson($url.'/actual-preview',['revision'=>1,'result'=>"识别结果：
```json
".json_encode($json)."
```"])->assertOk()->assertJsonCount(11,'cartons');
        $bad=$json;$bad['cartons'][1]['carton_no']=1;
        $this->postJson($url.'/actual-preview',['revision'=>1,'result'=>json_encode($bad)])->assertUnprocessable();
        $bad=$json;$bad['cartons'][0]['items'][0]['qty']=0;
        $this->postJson($url.'/actual-preview',['revision'=>1,'result'=>json_encode($bad)])->assertOk()->assertJsonPath('review_cartons.0.items.0.issue','数量待确认');
        $bad=$json;$bad['reference']='WRONG';
        $this->postJson($url.'/actual-preview',['revision'=>1,'result'=>json_encode($bad)])->assertUnprocessable();
        // Manual correction, including an extra SKU and a shortage; spoofed PI totals are ignored.
        $extra=Product::create(['sku'=>'EXTRA-ACTUAL','name'=>'Extra','is_active'=>true]);
        $actual=$preview;unset($actual['v2_carton_first']);$actual['cartons'][3]['lines'][0]['qty']=10;
        $actual['cartons'][3]['lines'][]=['product_id'=>$extra->id,'qty'=>3];
        $actual['cartons'][0]['weight_kg']=11.7;
        $actual['lines'][0]['actual_qty']=999;
        $this->putJson($url,$actual+['revision'=>1,'action'=>'save'])->assertOk();
        $this->assertDatabaseCount('independent_restock_versions',1);
        $draft=$this->readWorkbook($url.'/actual-draft/download','CA-ACTUAL-V2-DRAFT-PI-PL.xlsx');
        self::assertStringContainsString('未确认',$draft->getSheet(0)->getCell('D2')->getValue());
        self::assertStringContainsString('未确认',$draft->getSheet(1)->getCell('F3')->getValue());
        self::assertStringContainsString('第7箱重量待核实',$draft->getSheet(1)->getCell('A30')->getValue());
        self::assertEquals(205,$draft->getSheet(0)->getCell('E23')->getCalculatedValue());
        self::assertEquals(11,$draft->getSheet(1)->getCell('D27')->getCalculatedValue());
        self::assertEquals(205,$draft->getSheet(1)->getCell('F27')->getCalculatedValue());
        self::assertSame('库存正式品名 SF036C',$draft->getSheet(1)->getCell('C5')->getValue());
        self::assertSame('库存正式品名 绿色',$draft->getSheet(1)->getCell('C8')->getValue());
        self::assertSame(10,$draft->getSheet(1)->getCell('E8')->getValue());
        self::assertSame('TL278B',$draft->getSheet(1)->getCell('B9')->getValue());
        self::assertEquals(29,$draft->getSheet(1)->getCell('F8')->getCalculatedValue());
        self::assertEquals(205,$draft->getSheet(1)->getCell('E27')->getCalculatedValue());
        self::assertArrayHasKey('A8:A11',$draft->getSheet(1)->getMergeCells());
        self::assertArrayHasKey('K8:K11',$draft->getSheet(1)->getMergeCells());
        self::assertStringContainsString('2301 Royal Windsor Dr #6',$draft->getSheet(0)->getCell('B25')->getValue());
        self::assertNull($draft->getSheet(1)->getCell('G6')->getValue());
        $draft->disconnectWorksheets();
        $this->putJson($url,$actual+['revision'=>2,'action'=>'finalize'])->assertUnprocessable();
        $review=$this->postJson($url.'/reconciliation',$actual+['revision'=>2])->assertOk()->json('token');
        $this->putJson($url,$actual+['revision'=>2,'action'=>'finalize','uncertainties_reviewed'=>true,'differences_confirmed'=>true,'reconciliation_token'=>$review])->assertOk();
        $this->assertDatabaseCount('independent_restock_versions',2);
        self::assertSame($v1,DB::table('independent_restock_versions')->where('order_id',$id)->where('version',1)->value('payload'));
        $final=json_decode(DB::table('independent_restock_versions')->where('order_id',$id)->where('version',2)->value('payload'),true);
        self::assertSame(205,array_sum(array_column($final['lines'],'actual_qty')));
        self::assertSame(10,collect($final['lines'])->firstWhere('sku','VA617A-GREEN')['actual_qty']);
        self::assertSame(3,collect($final['lines'])->firstWhere('sku','EXTRA-ACTUAL')['actual_qty']);
        $this->assertDatabaseCount('warehouse_inventory',0);
        $this->getJson($url.'/actual-draft/download')->assertNotFound();
    }

    private function readWorkbook(string $url, string $filename): \PhpOffice\PhpSpreadsheet\Spreadsheet
    {
        $response = $this->get($url)->assertOk()->assertDownload($filename);
        $path = tempnam(sys_get_temp_dir(), 'restock-http-');
        try {
            file_put_contents($path, $response->streamedContent());
            return \PhpOffice\PhpSpreadsheet\IOFactory::load($path);
        } finally {
            unlink($path);
        }
    }

    public function test_real_rbac_audit_and_two_versions(): void
    {
        self::assertSame('sqlite', DB::getDriverName());
        self::assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->withoutVite();
        $warehouse = Warehouse::create(['slug' => 'restock-integration', 'code' => 'RTEST', 'name' => 'Test warehouse', 'country_code' => 'US', 'address_line1' => '123 Test Street', 'city' => 'Test City']);
        $product = Product::create(['sku' => 'RTEST-1', 'name' => 'Test product', 'material_full_name'=>'Inventory display name', 'is_active' => true]);
        DB::table('product_warehouse_skus')->insert(['product_id'=>$product->id,'warehouse_id'=>$warehouse->id,'sku'=>'VERIFIED-PL-SKU','is_active'=>true,'verified_at'=>now()]);
        DB::table('product_material_versions')->insert(['product_id'=>$product->id,'material_code'=>'VERIFIED-FACTORY-CODE','code_key'=>'VERIFIED-FACTORY-CODE','material_name'=>'Verified material description','factory_stock_approved'=>true,'verified_at'=>now()]);
        $url = '/logistics/independent-restock';
        $input = ['reference' => 'RTEST-VERSIONS', 'warehouse_id' => $warehouse->id, 'transport_mode' => 'sea',
            'lines' => [['product_id' => $product->id, 'requested_qty' => 13, 'units_per_carton' => 12, 'rounding' => 'up']], 'cartons' => []];
        $this->actingAs($this->employee([]))->getJson($url)->assertForbidden();
        $this->actingAs($this->employee(['logistics.view']))->getJson($url)->assertOk();
        $this->postJson($url, $input)->assertForbidden();
        $operator = $this->employee(['logistics.view', 'logistics.operate']);
        $this->actingAs($operator)->get($url)->assertOk();
        $id = $this->postJson($url, $input)->assertCreated()->json('id');
        $this->assertDatabaseCount('independent_restock_versions', 0);
        $this->get($url.'/'.$id.'/versions/1/download')->assertNotFound();
        $input['revision'] = 0;
        $input['action'] = 'arrange';
        $this->putJson($url.'/'.$id, $input)->assertOk();
        $this->assertDatabaseHas('audit_records', ['entity_type' => 'independent_restock_order', 'entity_id' => (string) $id, 'actor_id' => $operator->id, 'action' => 'inventory.independent_restock.arrange']);
        $v1 = DB::table('independent_restock_versions')->where('order_id', $id)->where('version', 1)->value('payload');
        self::assertSame(24, json_decode($v1, true)['lines'][0]['actual_qty']);
        $input['revision'] = 1;
        $input['action'] = 'finalize';
        $input['lines'][0]['actual_qty'] = 13;
        $input['cartons'] = [['carton_no' => 1, 'lines' => [['product_id' => $product->id, 'qty' => 13]]]];
        $this->putJson($url.'/'.$id, $input)->assertUnprocessable();
        $input['reconciliation_token']=$this->postJson($url.'/'.$id.'/reconciliation',$input)->assertOk()->json('token');
        $input['differences_confirmed']=true;
        $this->putJson($url.'/'.$id, $input)->assertOk();
        self::assertSame($v1, DB::table('independent_restock_versions')->where('order_id', $id)->where('version', 1)->value('payload'));
        $this->getJson($url.'/'.$id)->assertOk()->assertJsonPath('versions.1.payload.lines.0.actual_qty', 13);
        $this->assertDatabaseHas('audit_records', ['entity_type' => 'independent_restock_order', 'entity_id' => (string) $id, 'actor_id' => $operator->id, 'action' => 'inventory.independent_restock.finalize']);
        $this->assertDatabaseCount('warehouse_inventory', 0);
        $v1Url = $url.'/'.$id.'/versions/1/download';
        $v2Url = $url.'/'.$id.'/versions/2/download';
        $this->actingAs($this->employee([]))->get($v1Url)->assertForbidden();
        $reader = $this->employee(['logistics.view']);
        $this->actingAs($reader)->get($url.'/'.$id.'/versions/3/download')->assertNotFound();
        $product->update(['name'=>'Changed after version freeze']);
        DB::table('product_material_versions')->where('product_id',$product->id)->update(['material_name'=>'Changed after version freeze','material_code'=>'CHANGED']);
        DB::table('product_warehouse_skus')->where('product_id',$product->id)->update(['sku'=>'CHANGED']);
        $v1Workbook = $this->readWorkbook($v1Url.'?original=1', 'RTEST-VERSIONS-V1-PI-PL.xlsx');
        $corrected=$this->readWorkbook($v1Url,'RTEST-VERSIONS-V1-RECONCILED-PI-PL.xlsx');
        self::assertSame(13,$corrected->getSheetByName('PI')->getCell('E5')->getValue());
        self::assertEquals(1,$corrected->getSheetByName('PI')->getCell('G6')->getCalculatedValue());
        $corrected->disconnectWorksheets();
        $v2Workbook = $this->readWorkbook($v2Url, 'RTEST-VERSIONS-V2-PI-PL.xlsx');
        self::assertSame(24, $v1Workbook->getSheetByName('PI')->getCell('E5')->getValue());
        self::assertSame(13, $v2Workbook->getSheetByName('PI')->getCell('E5')->getValue());
        self::assertSame('Verified material description', $v1Workbook->getSheetByName('PI')->getCell('D5')->getValue());
        self::assertSame('Inventory display name', $v2Workbook->getSheetByName('PI')->getCell('D5')->getValue());
        self::assertSame('Inventory display name', $v2Workbook->getSheetByName('PL-美国仓')->getCell('C5')->getValue());
        self::assertSame('VERIFIED-FACTORY-CODE',$v1Workbook->getSheetByName('PI')->getCell('C5')->getValue());
        self::assertSame('VERIFIED-PL-SKU',$v1Workbook->getSheetByName('PL-美国仓')->getCell('B5')->getValue());
        self::assertStringContainsString('123 Test Street',$v1Workbook->getSheetByName('PI')->getCell('B8')->getValue());
        self::assertEquals(2, $v1Workbook->getSheetByName('PI')->getCell('G6')->getCalculatedValue());
        self::assertEquals(1, $v2Workbook->getSheetByName('PI')->getCell('G6')->getCalculatedValue());
        $v1Workbook->disconnectWorksheets(); $v2Workbook->disconnectWorksheets();
        $this->assertDatabaseCount('independent_restock_versions', 2);
        $this->assertDatabaseCount('warehouse_inventory', 0);

    }
}
