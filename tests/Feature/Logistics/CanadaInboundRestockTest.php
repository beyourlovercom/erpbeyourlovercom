<?php
namespace Tests\Feature\Logistics;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Logistics\Application\Wlwy\{CanadaInboundContract,CanadaInboundService,CanadaCartonPdf,CanadaLabelDownload,CanadaPdfVerifier};
use App\Modules\Logistics\Infrastructure\Xlwms\WarehouseOpenApiConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB,Gate,Http};
use Tests\TestCase;
use RuntimeException;

final class CanadaInboundRestockTest extends TestCase
{
    use RefreshDatabase;
    private int $id;
    private string $base;
    private array $snapshot;
    private array $remote;
    private array $calls=[];
    private string $labelMode='failed';
    private string $createMode='success';
    private array $createFixture=[];
    private bool $skuRegistered=false;
    private string $skuCreateMode='success';
    protected function setUp():void
    {
        parent::setUp();
        self::assertSame('sqlite',DB::getDriverName());
        self::assertSame(':memory:',DB::connection()->getDatabaseName());
        config(['wlwy.ca_customer_code'=>'TEST1','wlwy.ca_inbound_create_enabled'=>false,'wlwy.ca_inbound_fallback_approved'=>true]);
        $u=User::factory()->create(['is_active'=>true]);
        Gate::define('logistics.view',fn()=>true);Gate::define('logistics.operate',fn()=>true);
        $this->actingAs($u);
        $w=Warehouse::create(['slug'=>'ca-inbound-fixture','code'=>'CAFIX','name'=>'Fixture']);
        WarehouseOpenApiConnection::create(['warehouse_id'=>$w->id,'provider'=>'wlwy','oms_warehouse_code'=>'CA02','app_key_encrypted'=>'fixture-key','app_secret_encrypted'=>'fixture-secret']);
        foreach([101=>'CA-A',102=>'CA-B'] as $pid=>$sku){
            DB::table('products')->insert(['id'=>$pid,'sku'=>'ERP-'.$pid,'name'=>'Fixture '.$pid,'is_active'=>true,'has_battery'=>false]);
            DB::table('product_warehouse_skus')->insert(['product_id'=>$pid,'warehouse_id'=>$w->id,'sku'=>$sku,'is_active'=>true,'verified_at'=>now()]);
        }
        $this->snapshot=['reference'=>'RESTOCK-TEST-1','warehouse_id'=>$w->id,'transport_mode'=>'sea','lines'=>[
            ['product_id'=>101,'sku'=>'ERP-101','warehouse_sku'=>'CA-A','warehouse_sku_verified'=>true,'actual_qty'=>16],
            ['product_id'=>102,'sku'=>'ERP-102','warehouse_sku'=>'CA-B','warehouse_sku_verified'=>true,'actual_qty'=>3]],
            'cartons'=>[
                ['carton_no'=>1,'weight_kg'=>10,'length_cm'=>50,'width_cm'=>40,'height_cm'=>30,'lines'=>[['product_id'=>101,'qty'=>10],['product_id'=>102,'qty'=>2]]],
                ['carton_no'=>2,'weight_kg'=>8,'length_cm'=>50,'width_cm'=>40,'height_cm'=>30,'lines'=>[['product_id'=>101,'qty'=>6],['product_id'=>102,'qty'=>1]]]]];
        $this->id=DB::table('independent_restock_orders')->insertGetId(['reference'=>'RESTOCK-TEST-1','warehouse_id'=>$w->id,'transport_mode'=>'sea','status'=>'final','current_revision'=>2,'draft_payload'=>json_encode($this->snapshot),'created_by'=>$u->id,'created_at'=>now(),'updated_at'=>now()]);
        DB::table('independent_restock_versions')->insert(['order_id'=>$this->id,'version'=>2,'payload'=>json_encode($this->snapshot),'actor_id'=>$u->id,'created_at'=>now()]);
        $this->base='/logistics/independent-restock/'.$this->id.'/ca-inbound';
        $this->remote=['consignment_no'=>'IC1234567890123456','ref_no'=>'RESTOCK-TEST-1','to_warehouse_code'=>'CA02','customer_code'=>'TEST1','status'=>'A','lstsku'=>[
            ['box_no'=>'1','box_barcode'=>'IC123456789012345600001','sku_code'=>'CA-A','sku_id'=>'8000000001','product_code'=>'8000000001','plan_qty'=>'10'],
            ['box_no'=>'1','box_barcode'=>'IC123456789012345600001','sku_code'=>'CA-B','sku_id'=>'8000000002','product_code'=>'8000000002','plan_qty'=>'2'],
            ['box_no'=>'2','box_barcode'=>'IC123456789012345600002','sku_code'=>'CA-A','sku_id'=>'8000000001','product_code'=>'8000000001','plan_qty'=>'6'],
            ['box_no'=>'2','box_barcode'=>'IC123456789012345600002','sku_code'=>'CA-B','sku_id'=>'8000000002','product_code'=>'8000000002','plan_qty'=>'1']]];
        Http::preventStrayRequests();
        Http::fake(function($req){
            parse_str(parse_url($req->url(),PHP_URL_QUERY),$query);$method=$query['method']??'unknown';$this->calls[]=$method;
            if($method==='fu.wms.inbound.getlist')return Http::response(['result'=>'1','data'=>['total'=>$this->remote?1:0,'consignmentlist'=>$this->remote?[$this->remote]:[]]]);
            if($method==='fu.wms.sku.getlist'&&in_array($this->labelMode,['catalog_partial','catalog_full','catalog_conflict'],true)){
                $available=['ERP-101'=>'8000000101'];if($this->labelMode!=='catalog_partial')$available['ERP-102']='8000000102';
                $rows=[];foreach($available as $sku=>$id)if(in_array($sku,$req->data()['lstsku'],true))$rows[]=['sku_code'=>$sku,'customer_code'=>$this->labelMode==='catalog_conflict'&&$sku==='ERP-102'?'OTHER':'TEST1','sku_id'=>$id,'product_code'=>$id,'status'=>'C','include_batch'=>'N','expired_date'=>'N','sn_rule_code'=>null];
                return Http::response(['result'=>'1','data'=>['skulist'=>$rows]]);
            }
            if($method==='fu.wms.sku.getlist'&&config('wlwy.ca_sku_registration_enabled')){
                $available=['ERP-101'=>'8000000101'];if($this->skuRegistered)$available['ERP-102']='8000000102';
                $requested=$req->data()['lstsku'];
                $rows=[];foreach($available as $sku=>$id)if(in_array($sku,$requested,true))$rows[]=['sku_code'=>$sku,'customer_code'=>'TEST1','sku_id'=>$id,'status'=>'C','include_batch'=>'N','expired_date'=>'N','sn_rule_code'=>null];
                return Http::response(['result'=>'1','data'=>['skulist'=>$rows]]);
            }
            if($method==='fu.wms.sku.create'){
                self::assertSame('ERP-102',$req->data()['sku_code']);self::assertSame('TEST1',$req->data()['customer_code']);
                self::assertArrayNotHasKey('product_code',$req->data());
                if($this->skuCreateMode==='wrong_response')return Http::response(['result'=>'1','data'=>['sku_id'=>'8000000102','sku_code'=>'OTHER']]);
                if($this->skuCreateMode==='timeout')throw new \Illuminate\Http\Client\ConnectionException('fixture timeout');
                $this->skuRegistered=true;
                return Http::response(['result'=>'1','data'=>['sku_id'=>'8000000102','sku_code'=>'ERP-102']]);
            }
            if($method==='fu.wms.sku.getlist')return Http::response(['result'=>'1','data'=>['skulist'=>array_map(fn($sku)=>['sku_code'=>$sku,'customer_code'=>'TEST1','sku_id'=>'8000000001','include_batch'=>'N','expired_date'=>'N','sn_rule_code'=>null],['CA-A','CA-B'])]]);
            if($method==='grl.wms.inbound.create'){
                $expected=$this->snapshot;
                if(config('wlwy.ca_sku_registration_enabled'))foreach($expected['lines'] as &$line)$line['warehouse_sku']=$line['sku'];
                self::assertEquals(CanadaInboundContract::payload($expected,'RESTOCK-TEST-1'),$req->data());
                if($this->createMode==='timeout')throw new \Illuminate\Http\Client\ConnectionException('fixture transport timeout');
                $this->remote=$this->createFixture;
                return Http::response(['result'=>'1','data'=>['consignment_no'=>$this->remote['consignment_no']]]);
            }
            if($method==='fu.wms.inbound.getLabel'){
                self::assertSame(['consignment_no'=>'IC1234567890123456','type'=>'LABEL_BOX_L1'],$req->data());
                self::assertSame('api.wlwytech.com',parse_url($req->url(),PHP_URL_HOST));

                if($this->labelMode==='failed')return Http::response(['result'=>'0','msg'=>'Fail!','errors'=>[['error_code'=>'com_err_044']]]);
                return Http::response(['result'=>'1','data'=>['consignment_no'=>'IC1234567890123456','label_url'=>'https://static.wlwytech.com/fixture.pdf']]);
            }
            throw new RuntimeException('Unexpected network request: '.$method);
        });
    }
    public function test_retired_print_test_route_unavailable_even_for_admin():void
    {
        $svc=app(\App\Modules\Logistics\Application\Wlwy\CanadaRestockPrintTest::class);
        $u=auth()->user();
        self::assertFalse($svc::authorized($u,4));
        $this->get('/logistics/independent-restock/4/ca-inbound/test-download/all')->assertNotFound();
        $role=\App\Modules\Identity\Infrastructure\Models\Role::firstOrCreate(['key'=>\App\Modules\Identity\Application\RolePreset::Administrator->roleKey()],['label'=>'Administrator']);
        $u->roles()->attach($role);
        self::assertTrue($svc::authorized($u,4));
        self::assertFalse($svc::authorized($u,5));
        $this->get('/logistics/independent-restock/5/ca-inbound/test-download/all')->assertNotFound();
        $this->get('/logistics/independent-restock/4/ca-inbound/test-download/all')->assertNotFound();
        self::assertFalse($svc::available($u,4));
        $this->assertDatabaseCount('ca_restock_inbounds',0);$this->assertDatabaseCount('ca_sku_registrations',0);
        self::assertSame([],$this->calls);
    }
    public function test_retired_print_test_route_unavailable_even_for_named_acceptance_operator():void
    {
        $svc=app(\App\Modules\Logistics\Application\Wlwy\CanadaRestockPrintTest::class);
        $role=\App\Modules\Identity\Infrastructure\Models\Role::firstOrCreate(['key'=>\App\Modules\Identity\Application\RolePreset::Logistics->roleKey()],['label'=>'Logistics']);
        $dede=User::factory()->create(['id'=>19,'name'=>'dede','is_active'=>true]);
        $dede->roles()->attach($role);
        $other=auth()->user();$other->roles()->attach($role);
        self::assertTrue($svc::authorized($dede,4));
        self::assertFalse($svc::authorized($dede,5));
        self::assertFalse($svc::authorized($other,4));
        $this->actingAs($other)->get('/logistics/independent-restock/4/ca-inbound/test-download/factory')->assertNotFound();
        $this->actingAs($dede)->get('/logistics/independent-restock/4/ca-inbound/test-download/factory')->assertNotFound();
        $dede->is_active=false;self::assertFalse($svc::authorized($dede,4));
        $dede->is_active=true;$dede->name='other';self::assertFalse($svc::authorized($dede,4));
        self::assertSame([],$this->calls);
    }
    private function enableRegistration():void{
        $this->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
        $this->withSession(['_token'=>'ca-sku-test-token'])->withHeader('X-CSRF-TOKEN','ca-sku-test-token');
        config(['wlwy.ca_sku_registration_enabled'=>true,'wlwy.ca_sku_registration_canary_order_id'=>$this->id]);
        $this->app->instance('env','production');
    }
    private function skuProfile():array{
        return ['sku_name'=>'ERP 102','weight'=>673,'length'=>25,'width'=>18,'height'=>10,'wrapping'=>'H','appearance'=>'RS','logistics_package'=>'Y','package_material'=>'PA','include_battery'=>'N','acknowledged'=>true];
    }
    public function test_canonical_sku_registration_without_inbound_and_no_duplicate():void
    {
        $this->enableRegistration();
        $p=$this->postJson($this->base.'/sku-preview')->assertOk()->assertJsonPath('sku_catalog.0.status','ready')->assertJsonPath('sku_catalog.1.status','missing')->json();
        $r=['snapshot_hash'=>$p['snapshot_hash'],'sku_profiles'=>['ERP-102'=>$this->skuProfile()],'acknowledged'=>true];
        $this->postJson($this->base.'/sku-register',$r)->assertOk()->assertJsonPath('sku_catalog.1.status','ready');
        $this->postJson($this->base.'/sku-register',$r)->assertOk();
        $this->assertDatabaseHas('ca_sku_registrations',['sku'=>'ERP-102','status'=>'verified','remote_sku_id'=>'8000000102']);
        $this->assertDatabaseHas('product_warehouse_skus',['product_id'=>102,'sku'=>'CA-B']);
        $this->assertDatabaseCount('ca_restock_inbounds',0);$this->assertDatabaseCount('warehouse_inventory',0);
        self::assertSame(1,count(array_filter($this->calls,fn($x)=>$x==='fu.wms.sku.create')));
        self::assertNotContains('grl.wms.inbound.create',$this->calls);
    }
    public function test_registration_uses_erp_master_and_requires_only_missing_fields():void
    {
        $this->enableRegistration();
        DB::table('products')->where('id',102)->update(['name'=>'NAUGHTY CLOCK','shipping_weight_kg'=>0.673,'length_cm'=>25,'width_cm'=>18,'height_cm'=>10,'has_battery'=>false]);
        $p=$this->postJson($this->base.'/sku-preview')->assertOk()->assertJsonPath('sku_catalog.1.defaults.sku_name','NAUGHTY CLOCK')->assertJsonPath('sku_catalog.1.defaults.weight',673)->json();
        $missing=['wrapping'=>'H','appearance'=>'RS','logistics_package'=>'Y','package_material'=>'PA','acknowledged'=>true];
        $this->postJson($this->base.'/sku-register',['snapshot_hash'=>$p['snapshot_hash'],'sku_profiles'=>['ERP-102'=>$missing],'acknowledged'=>true])->assertOk();
        $claim=DB::table('ca_sku_registrations')->where('sku','ERP-102')->sole();
        $body=json_decode($claim->request_payload,true);
        self::assertSame('NAUGHTY CLOCK',$body['sku_name']);self::assertSame(673,$body['weight']);self::assertEquals(25,$body['length']);self::assertSame('N',$body['include_battery']);
        self::assertArrayNotHasKey('product_code',$body);
    }
    public function test_registration_timeout_never_resends_and_recovers_by_readback():void
    {
        $this->enableRegistration();$this->skuCreateMode='timeout';
        $p=$this->postJson($this->base.'/sku-preview')->assertOk()->json();
        $r=['snapshot_hash'=>$p['snapshot_hash'],'sku_profiles'=>['ERP-102'=>$this->skuProfile()],'acknowledged'=>true];
        $this->postJson($this->base.'/sku-register',$r)->assertUnprocessable();
        $this->assertDatabaseHas('ca_sku_registrations',['sku'=>'ERP-102','status'=>'uncertain']);
        $this->postJson($this->base.'/sku-register',$r)->assertUnprocessable();
        $this->skuRegistered=true;
        $this->postJson($this->base.'/sku-register',$r)->assertOk()->assertJsonPath('sku_catalog.1.status','ready');
        $this->assertDatabaseHas('ca_sku_registrations',['sku'=>'ERP-102','status'=>'verified']);
        self::assertSame(1,count(array_filter($this->calls,fn($x)=>$x==='fu.wms.sku.create')));
    }
    public function test_short_existing_sku_is_valid_but_short_create_is_not():void
    {
        $snapshot=$this->snapshot;
        DB::table('products')->where('id',101)->update(['sku'=>'M2']);
        $snapshot['lines'][0]['sku']='M2';
        $s=app(\App\Modules\Logistics\Application\Wlwy\CanadaSkuRegistration::class)->canonical($snapshot);
        self::assertSame('M2',$s['lines'][0]['warehouse_sku']);
        $this->expectExceptionMessage('CA_SKU_CREATE_CODE_UNSUPPORTED');
        \App\Modules\Logistics\Application\Wlwy\CanadaSkuRegistration::payload('M2','TEST1',$this->skuProfile());
    }
    public function test_registration_wrong_create_response_never_resends():void
    {
        $this->enableRegistration();$this->skuCreateMode='wrong_response';
        $p=$this->postJson($this->base.'/sku-preview')->assertOk()->json();
        $r=['snapshot_hash'=>$p['snapshot_hash'],'sku_profiles'=>['ERP-102'=>$this->skuProfile()],'acknowledged'=>true];
        $this->postJson($this->base.'/sku-register',$r)->assertUnprocessable();
        $this->assertDatabaseHas('ca_sku_registrations',['sku'=>'ERP-102','status'=>'uncertain']);
        $this->postJson($this->base.'/sku-register',$r)->assertUnprocessable();
        self::assertSame(1,count(array_filter($this->calls,fn($x)=>$x==='fu.wms.sku.create')));
    }
    public function test_registration_incomplete_battery_and_wrong_canary_fail_closed():void
    {
        $this->enableRegistration();
        DB::table('products')->where('id',102)->update(['has_battery'=>true]);
        $p=$this->postJson($this->base.'/sku-preview')->assertOk()->json();
        $profile=$this->skuProfile();$profile['include_battery']='Y';
        $r=['snapshot_hash'=>$p['snapshot_hash'],'sku_profiles'=>['ERP-102'=>$profile],'acknowledged'=>true];
        $this->postJson($this->base.'/sku-register',$r)->assertUnprocessable();
        config(['wlwy.ca_sku_registration_canary_order_id'=>999]);
        $this->postJson($this->base.'/sku-register',$r)->assertUnprocessable();
        $this->assertDatabaseCount('ca_sku_registrations',0);
        self::assertNotContains('fu.wms.sku.create',$this->calls);
    }
    public function test_new_inbound_uses_canonical_skus_and_registers_missing_first():void
    {
        $this->enableRegistration();
        config(['wlwy.ca_inbound_create_enabled'=>true,'wlwy.ca_inbound_canary_order_id'=>$this->id]);
        $this->createFixture=$this->remote;foreach($this->createFixture['lstsku'] as &$line){$line['sku_code']=$line['sku_code']==='CA-A'?'ERP-101':'ERP-102';$line['sku_id']=$line['sku_code']==='ERP-101'?'8000000101':'8000000102';}unset($line);
        $this->remote=[];$p=$this->preview();
        self::assertSame('ERP-101',$p['payload']['iconsignment_sku'][0]['sku_code']);
        $this->postJson($this->base.'/submit',['snapshot_hash'=>$p['snapshot_hash'],'payload_hash'=>$p['payload_hash'],'acknowledged'=>true,'sku_profiles'=>['ERP-102'=>$this->skuProfile()]])->assertOk()->assertJsonPath('status','verified');
        self::assertLessThan(array_search('grl.wms.inbound.create',$this->calls),array_search('fu.wms.sku.create',$this->calls));
        $this->assertDatabaseCount('ca_sku_registrations',1);$this->assertDatabaseCount('ca_restock_inbounds',1);
    }
    private function preview():array{return $this->postJson($this->base.'/preview')->assertOk()->json();}
    private function bind():void{
        $p=$this->preview();
        $this->postJson($this->base.'/submit',['snapshot_hash'=>$p['snapshot_hash'],'payload_hash'=>$p['payload_hash'],'acknowledged'=>true])->assertOk()->assertJsonPath('status','verified');
    }
    private function proof():array{return CanadaInboundContract::verify($this->remote,CanadaInboundContract::payload($this->snapshot,'RESTOCK-TEST-1'),'TEST1');}
    public function test_payload_frozen_box_mapping_and_duplicate_gate():void
    {
        $p=$this->preview();self::assertSame(4,count($p['payload']['iconsignment_sku']));
        self::assertSame('CA-A',$p['payload']['iconsignment_sku'][0]['sku_code']);
        self::assertEquals(18,$p['payload']['total_weight']);self::assertEquals(0.12,$p['payload']['total_volume']);
        $this->postJson($this->base.'/submit',['snapshot_hash'=>str_repeat('0',64),'payload_hash'=>$p['payload_hash'],'acknowledged'=>true])->assertUnprocessable();
        $this->remote['lstsku'][0]['plan_qty']='9';
        $this->postJson($this->base.'/submit',['snapshot_hash'=>$p['snapshot_hash'],'payload_hash'=>$p['payload_hash'],'acknowledged'=>true])->assertUnprocessable();
        $this->assertDatabaseCount('ca_restock_inbounds',0);
        $this->remote['lstsku'][0]['plan_qty']='10';
        $this->bind();$this->bind();
        $this->assertDatabaseCount('ca_restock_inbounds',1);
        $this->assertNotContains('grl.wms.inbound.create',$this->calls);
        $this->postJson('/logistics/independent-restock/'.$this->id.'/cancel',['revision'=>2,'acknowledged'=>true])->assertStatus(409);
        $this->assertDatabaseCount('warehouse_inventory',0);
        $this->remote['lstsku'][0]['box_barcode']='WRONG';
        $this->postJson($this->base.'/refresh')->assertUnprocessable();
        $this->assertDatabaseHas('ca_restock_inbounds',['order_id'=>$this->id,'status'=>'conflict']);
    }
    public function test_explicit_existing_inbound_with_different_reference_never_creates():void
    {
        $this->remote['ref_no']='MANUAL-EXISTING-REF';
        $id=$this->remote['consignment_no'];
        $p=$this->postJson($this->base.'/preview',['existing_consignment_no'=>$id])->assertOk()->assertJsonPath('payload.ref_no','MANUAL-EXISTING-REF')->json();
        $this->postJson($this->base.'/submit',['existing_consignment_no'=>$id,'snapshot_hash'=>$p['snapshot_hash'],'payload_hash'=>$p['payload_hash'],'acknowledged'=>true])->assertOk()->assertJsonPath('consignment_no',$id);
        $this->assertDatabaseHas('ca_restock_inbounds',['order_id'=>$this->id,'reference'=>'MANUAL-EXISTING-REF']);
        self::assertNotContains('grl.wms.inbound.create',$this->calls);
    }
    public function test_no_create_without_exact_production_gate_and_permissions():void
    {
        $p=$this->preview();$this->remote=[];
        $this->postJson($this->base.'/submit',['snapshot_hash'=>$p['snapshot_hash'],'payload_hash'=>$p['payload_hash'],'acknowledged'=>true])->assertUnprocessable();
        $this->assertDatabaseCount('ca_restock_inbounds',0);
        $this->assertNotContains('grl.wms.inbound.create',$this->calls);
        Gate::define('logistics.operate',fn()=>false);
        $this->postJson($this->base.'/submit',['snapshot_hash'=>$p['snapshot_hash'],'payload_hash'=>$p['payload_hash'],'acknowledged'=>true])->assertForbidden();
        $this->postJson($this->base.'/labels')->assertForbidden();
    }
    private function useExactLegacyFixture():void{
        foreach($this->snapshot['lines'] as &$line){
            DB::table('products')->where('id',$line['product_id'])->update(['sku'=>$line['warehouse_sku']]);
            $line['sku']=$line['warehouse_sku'];
        }unset($line);
        DB::table('independent_restock_versions')->where('order_id',$this->id)->where('version',2)->update(['payload'=>json_encode($this->snapshot)]);
    }
    public function test_fake_create_one_claim_and_exact_readback():void
    {
        $this->useExactLegacyFixture();$p=$this->preview();$this->createFixture=$this->remote;$this->remote=[];
        $this->app->instance('env','production');
        config(['wlwy.ca_inbound_create_enabled'=>true,'wlwy.ca_inbound_canary_order_id'=>$this->id]);
        $request=['snapshot_hash'=>$p['snapshot_hash'],'payload_hash'=>$p['payload_hash'],'acknowledged'=>true];
        $service=app(CanadaInboundService::class);
        self::assertSame('verified',$service->submit($this->id,$p['snapshot_hash'],$p['payload_hash'],null,1)['status']);
        self::assertSame('verified',$service->submit($this->id,$p['snapshot_hash'],$p['payload_hash'],null,1)['status']);
        self::assertSame(1,count(array_filter($this->calls,fn($x)=>$x==='grl.wms.inbound.create')));
        $this->assertDatabaseCount('ca_restock_inbounds',1);
        $this->assertDatabaseCount('warehouse_inventory',0);
    }
    public function test_fake_uncertain_create_is_never_retried():void
    {
        $this->useExactLegacyFixture();$p=$this->preview();$this->createFixture=$this->remote;$this->remote=[];$this->createMode='timeout';
        $this->app->instance('env','production');
        config(['wlwy.ca_inbound_create_enabled'=>true,'wlwy.ca_inbound_canary_order_id'=>$this->id]);
        $request=['snapshot_hash'=>$p['snapshot_hash'],'payload_hash'=>$p['payload_hash'],'acknowledged'=>true];
        $service=app(CanadaInboundService::class);
        try{$service->submit($this->id,$p['snapshot_hash'],$p['payload_hash'],null,1);self::fail('Expected transport uncertainty');}
        catch(RuntimeException $e){self::assertSame('CA_TRANSPORT_UNCERTAIN',$e->getMessage());}
        $this->assertDatabaseHas('ca_restock_inbounds',['order_id'=>$this->id,'status'=>'uncertain']);
        self::assertSame('uncertain',$service->submit($this->id,$p['snapshot_hash'],$p['payload_hash'],null,1)['status']);
        self::assertSame(1,count(array_filter($this->calls,fn($x)=>$x==='grl.wms.inbound.create')));
        $this->remote=$this->createFixture;
        self::assertSame('verified',$service->refresh($this->id)['status']);
        self::assertSame(1,count(array_filter($this->calls,fn($x)=>$x==='grl.wms.inbound.create')));
    }
    public function test_no_unverified_sku_or_bad_dimensions():void
    {
        $s=$this->snapshot;$s['lines'][0]['warehouse_sku_verified']=false;
        $this->expectExceptionMessage('CA_INBOUND_SKU_UNVERIFIED');
        CanadaInboundContract::payload($s,'RESTOCK-TEST-1');
    }
    public function test_missing_dimensions_are_not_invented():void
    {
        $s=$this->snapshot;$s['cartons'][0]['length_cm']=525;
        $this->expectExceptionMessage('CA_INBOUND_DIMENSIONS_REVIEW_REQUIRED');
        CanadaInboundContract::payload($s,'RESTOCK-TEST-1');
    }
    public function test_automatic_fallback_and_cache():void
    {
        $this->bind();
        $mock=\Mockery::mock(CanadaPdfVerifier::class);$mock->shouldReceive('verify')->once()->withArgs(fn($bytes,$proof)=>str_starts_with($bytes,'%PDF-')&&count($proof['boxes'])===2);
        $this->app->instance(CanadaPdfVerifier::class,$mock);
        $first=$this->post($this->base.'/labels')->assertOk()->assertHeader('Content-Type','application/pdf')->getContent();
        $this->assertDatabaseHas('ca_restock_inbounds',['order_id'=>$this->id,'label_source'=>'erp','label_sha256'=>hash('sha256',$first)]);
        $before=count($this->calls);
        $again=$this->post($this->base.'/labels')->assertOk()->getContent();
        self::assertSame($first,$again);self::assertSame($before,count($this->calls));
    }
    public function test_official_bytes_preferred_and_pending_retry():void
    {
        $this->bind();$this->labelMode='official';
        $bytes=(new CanadaCartonPdf)->render($this->proof(),true);
        $mock=\Mockery::mock(CanadaLabelDownload::class);$mock->shouldReceive('fetch')->twice()->with('https://static.wlwytech.com/fixture.pdf')->andReturn(null,$bytes);
        $this->app->instance(CanadaLabelDownload::class,$mock);
        $verify=\Mockery::mock(CanadaPdfVerifier::class);$verify->shouldReceive('verify')->once()->withArgs(fn($b,$proof)=>$b===$bytes);
        $this->app->instance(CanadaPdfVerifier::class,$verify);
        $this->postJson($this->base.'/labels')->assertStatus(202)->assertJsonPath('status','pending');
        self::assertSame($bytes,$this->post($this->base.'/labels')->assertOk()->getContent());
        $this->assertDatabaseHas('ca_restock_inbounds',['order_id'=>$this->id,'label_source'=>'official','label_sha256'=>hash('sha256',$bytes),'label_url_encrypted'=>null]);
        self::assertSame(1,count(array_filter($this->calls,fn($x)=>$x==='fu.wms.inbound.getLabel')));
    }
    public function test_one_click_carton_resolves_exact_reference_without_input():void
    {
        $this->labelMode='official';
        $bytes='%PDF-1.4 fixture';
        $mock=\Mockery::mock(CanadaLabelDownload::class);$mock->shouldReceive('fetch')->once()->with('https://static.wlwytech.com/fixture.pdf')->andReturn($bytes);
        $this->app->instance(CanadaLabelDownload::class,$mock);
        $verify=\Mockery::mock(CanadaPdfVerifier::class);$verify->shouldReceive('verify')->once();
        $this->app->instance(CanadaPdfVerifier::class,$verify);
        $response=$this->post($this->base.'/one-click/carton')->assertOk()->assertHeader('Content-Type','application/pdf');
        self::assertSame($bytes,$response->getContent());
        self::assertStringContainsString('第1箱',rawurldecode($response->headers->get('X-CA-Document-Warnings')));
        $this->assertDatabaseCount('ca_restock_inbounds',0);
        $this->assertDatabaseCount('warehouse_inventory',0);
        self::assertNotContains('grl.wms.inbound.create',$this->calls);
    }
    public function test_one_click_legacy_reference_is_exact_and_snapshot_fenced():void
    {
        $v=DB::table('independent_restock_versions')->where('order_id',$this->id)->where('version',2)->first();
        $this->remote['ref_no']='LEGACY-REF';
        config(['wlwy.ca_document_legacy_references'=>['RESTOCK-TEST-1'=>['snapshot_sha256'=>hash('sha256',$v->payload),'ref_no'=>'LEGACY-REF','consignment_no'=>$this->remote['consignment_no']]]]);
        $ctx=app(CanadaInboundService::class)->automaticDocumentContext($this->id);
        self::assertSame('LEGACY-REF',$ctx[0]['reference']);
        self::assertSame($this->remote['consignment_no'],$ctx[0]['consignment_no']);
        config(['wlwy.ca_document_legacy_references.RESTOCK-TEST-1.snapshot_sha256'=>str_repeat('0',64)]);
        $this->postJson($this->base.'/one-click/carton')->assertUnprocessable();
        $this->assertDatabaseCount('ca_restock_inbounds',0);
    }
    public function test_one_click_package_keeps_pi_when_carton_and_labels_missing():void
    {
        $this->remote=[];$this->labelMode='catalog_partial';
        $mock=\Mockery::mock(CanadaPdfVerifier::class);$mock->shouldReceive('verify')->once();
        $this->app->instance(CanadaPdfVerifier::class,$mock);
        $r=$this->post($this->base.'/one-click/all')->assertOk()->assertHeader('X-CA-Document-Partial','1');
        $path=tempnam(sys_get_temp_dir(),'ca-v27-test');file_put_contents($path,$r->getContent());
        try{$z=new \ZipArchive();self::assertTrue($z->open($path));$m=json_decode($z->getFromName('manifest.json'),true);
        self::assertTrue($m['partial']);self::assertNotFalse($z->getFromName('PI-PL.xlsx'));self::assertNotFalse($z->getFromName('仓库SKU标签.zip'));self::assertFalse($z->getFromName('官方箱唛.pdf'));self::assertSame('CA_DOCUMENT_REFERENCE_NOT_FOUND',$m['documents']['carton']['reason']);self::assertSame('CA_LABEL_WAREHOUSE_BARCODE_UNCONFIRMED',$m['documents']['blue']['reason']);$z->close();}finally{unlink($path);}
        $this->assertDatabaseCount('ca_restock_inbounds',0);
    }
    public function test_one_click_sku_blue_use_catalog_without_inbound_and_keep_permission():void
    {
        $this->labelMode='catalog_full';
        $this->postJson($this->base.'/one-click/blue')->assertStatus(202);
        $this->postJson($this->base.'/one-click/blue')->assertStatus(202);
        $this->assertDatabaseCount('warehouse_restock_document_jobs',1);
        self::assertNotContains('fu.wms.inbound.getlist',$this->calls);
        Gate::define('logistics.operate',fn()=>false);
        $this->postJson($this->base.'/one-click/sku')->assertForbidden();
        $this->assertDatabaseCount('ca_restock_inbounds',0);
    }
    public function test_independent_official_pdf_warns_on_sku_difference_without_binding():void
    {
        $this->remote['lstsku'][0]['sku_code']='CA-A-DIFFERENT';
        $this->labelMode='official';
        $ic=$this->remote['consignment_no'];
        $p=$this->postJson($this->base.'/document-preview',['consignment_no'=>$ic])->assertOk()->assertJsonPath('carton_ready',true)->json();
        self::assertNotEmpty($p['differences']);
        self::assertContains('CA-A-DIFFERENT',$p['omitted_skus']);
        $args=['consignment_no'=>$ic,'review_hash'=>$p['review_hash'],'acknowledged'=>true];
        $this->postJson($this->base.'/independent-document/carton',array_replace($args,['acknowledged'=>false]))->assertUnprocessable();
        $this->postJson($this->base.'/independent-document/carton',array_replace($args,['review_hash'=>str_repeat('0',64)]))->assertUnprocessable();
        $bytes='%PDF-1.4 fixture';
        $mock=\Mockery::mock(CanadaLabelDownload::class);$mock->shouldReceive('fetch')->once()->with('https://static.wlwytech.com/fixture.pdf')->andReturn($bytes);
        $this->app->instance(CanadaLabelDownload::class,$mock);
        $verify=\Mockery::mock(CanadaPdfVerifier::class);$verify->shouldReceive('verify')->once()->withArgs(fn($b,$proof)=>$b===$bytes&&count($proof['boxes'])===2);
        $this->app->instance(CanadaPdfVerifier::class,$verify);
        self::assertSame($bytes,$this->post($this->base.'/independent-document/carton',$args)->assertOk()->assertHeader('Content-Type','application/pdf')->getContent());
        $this->assertDatabaseCount('ca_restock_inbounds',0);
        $this->assertDatabaseCount('warehouse_inventory',0);
        self::assertNotContains('grl.wms.inbound.create',$this->calls);
    }
    public function test_independent_documents_reject_wrong_customer_and_permission():void
    {
        $ic=$this->remote['consignment_no'];
        $this->remote['customer_code']='OTHER';
        $this->postJson($this->base.'/document-preview',['consignment_no'=>$ic])->assertUnprocessable();
        $this->remote['customer_code']='TEST1';
        Gate::define('logistics.operate',fn()=>false);
        $this->postJson($this->base.'/document-preview',['consignment_no'=>$ic])->assertForbidden();
        $this->assertDatabaseCount('ca_restock_inbounds',0);
    }
    public function test_independent_catalog_partial_sku_download_does_not_require_inbound():void
    {
        $this->labelMode='catalog_partial';
        $p=$this->postJson($this->base.'/catalog-document-preview')->assertOk()->assertJsonPath('sku_ready',true)->assertJsonPath('blue_ready',false)->assertJsonPath('verified.0.sku','ERP-101')->json();
        self::assertArrayHasKey('ERP-102',$p['missing']);
        $args=['review_hash'=>$p['review_hash'],'acknowledged'=>true];
        $this->postJson($this->base.'/independent-document/blue',$args)->assertUnprocessable();
        $mock=\Mockery::mock(CanadaPdfVerifier::class);$mock->shouldReceive('verify')->once()->withArgs(fn($bytes,$proof)=>str_starts_with($bytes,'%PDF-')&&$proof['sku_id']==='8000000101');
        $this->app->instance(CanadaPdfVerifier::class,$mock);
        $bytes=$this->post($this->base.'/independent-document/sku',$args)->assertOk()->assertHeader('Content-Type','application/zip')->getContent();
        $path=tempnam(sys_get_temp_dir(),'ca-v26-test');file_put_contents($path,$bytes);
        try{$z=new \ZipArchive();self::assertTrue($z->open($path));$m=json_decode($z->getFromName('manifest.json'),true);self::assertTrue($m['partial']);self::assertSame(['ERP-101'],array_column($m['sku_labels'],'sku'));self::assertSame(16,$m['sku_labels'][0]['quantity']);self::assertFalse($z->getFromName('SKU标签/ERP-102.pdf'));$z->close();}finally{unlink($path);}
        $this->assertDatabaseCount('ca_restock_inbounds',0);
        $this->assertDatabaseCount('warehouse_inventory',0);
        self::assertNotContains('fu.wms.inbound.getlist',$this->calls);
    }
    public function test_independent_catalog_isolates_bad_sku_without_blocking_healthy_sku():void
    {
        $this->labelMode='catalog_conflict';
        $p=$this->postJson($this->base.'/catalog-document-preview')->assertOk()->assertJsonPath('sku_ready',true)->assertJsonPath('blue_ready',false)->assertJsonPath('verified.0.sku','ERP-101')->json();
        self::assertArrayHasKey('ERP-102',$p['missing']);
        self::assertCount(1,$p['verified']);
        $this->assertDatabaseCount('ca_restock_inbounds',0);
    }
    public function test_independent_catalog_complete_blue_can_queue_without_inbound():void
    {
        $this->labelMode='catalog_full';
        $p=$this->postJson($this->base.'/catalog-document-preview')->assertOk()->assertJsonPath('blue_ready',true)->json();
        $args=['review_hash'=>$p['review_hash'],'acknowledged'=>true];
        $this->postJson($this->base.'/independent-document/blue',$args)->assertStatus(202);
        $this->postJson($this->base.'/independent-document/blue',$args)->assertStatus(202);
        $this->assertDatabaseCount('warehouse_restock_document_jobs',1);
        $this->assertDatabaseCount('ca_restock_inbounds',0);
        self::assertNotContains('fu.wms.inbound.getlist',$this->calls);
    }
    public function test_fallback_cannot_be_enabled_without_approval():void
    {
        config(['wlwy.ca_inbound_fallback_approved'=>false]);$this->bind();
        $this->postJson($this->base.'/labels')->assertUnprocessable();
        $this->assertDatabaseHas('ca_restock_inbounds',['order_id'=>$this->id,'label_source'=>null,'label_sha256'=>null]);
    }
    public function test_independent_pdf_verifier_if_environment_available():void
    {
        $python=getenv('BYL_CA_TEST_PDF_PYTHON');
        if(!$python)$this->markTestSkipped('Dedicated PDFium/ZXing verifier environment is not configured');
        config(['wlwy.ca_inbound_pdf_python'=>$python]);$proof=$this->proof();
        $bytes=(new CanadaCartonPdf)->render($proof,true);app(CanadaPdfVerifier::class)->verify($bytes,$proof);
        $proof['boxes'][0]['pack_id']='INCORRECT';
        $this->expectExceptionMessage('CA_LABEL_BARCODE_VERIFICATION_FAILED');app(CanadaPdfVerifier::class)->verify($bytes,$proof);
    }
    public function test_compatibility_preview_is_test_only_and_groups_identical_contents():void
    {
        $p=$this->proof();$a=$p['boxes'][0];$a['box_no']=3;$a['pack_id']='IC123456789012345600003';$a['lines']=array_reverse($a['lines']);$p['boxes'][]=$a;
        $g=\App\Modules\Logistics\Application\Wlwy\CanadaLabelCompatibility::groups($p['boxes']);
        self::assertSame([1,2],[$g[1]['index'],$g[1]['total']]);self::assertSame([2,2],[$g[3]['index'],$g[3]['total']]);
        $pdf=(new CanadaCartonPdf)->render($p,true,true);self::assertStringContainsString('TEST ONLY - GROUP / LETTER RULES UNCONFIRMED',$pdf);self::assertStringContainsString('[1/2] 1/IC',$pdf);self::assertStringContainsString('[2/2] 3/IC',$pdf);
        $this->expectExceptionMessage('CA_LABEL_COMPATIBILITY_PREVIEW_ONLY');(new CanadaCartonPdf)->render($p,false,true);
    }
    public function test_blue_job_rejects_warehouse_aliases_and_unconfirmed_barcode():void
    {
        $this->bind();
        $this->postJson($this->base.'/blue')->assertUnprocessable();
        $this->assertDatabaseCount('warehouse_restock_document_jobs',0);
        $r=$this->proof()['boxes'][0]['lines'][0];$r['product_code']='8009999999';
        $this->expectExceptionMessage('CA_LABEL_WAREHOUSE_BARCODE_UNCONFIRMED');
        \App\Modules\Logistics\Application\Wlwy\CanadaLabelCompatibility::barcode($r);
    }
    public function test_exact_snapshot_protects_per_carton_qty_and_sku():void
    {
        $this->useExactLegacyFixture();$p=$this->proof();
        self::assertSame(['CA-A'=>'8000000001','CA-B'=>'8000000002'],\App\Modules\Logistics\Application\Wlwy\CanadaLabelCompatibility::exactSnapshotBarcodes($p,$this->snapshot));
        $p['boxes'][0]['lines'][0]['qty']--; $p['boxes'][1]['lines'][0]['qty']++;
        $this->expectExceptionMessage('CA_LABEL_WAREHOUSE_BARCODE_CONFLICT');
        \App\Modules\Logistics\Application\Wlwy\CanadaLabelCompatibility::exactSnapshotBarcodes($p,$this->snapshot);
    }
    public function test_worker_queue_and_complete_zip_reuse_v2_and_provider_sku():void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $this->useExactLegacyFixture();$this->bind();
        $first=$this->postJson($this->base.'/blue')->assertStatus(202)->assertJsonPath('status','queued')->json();
        $this->postJson($this->base.'/blue')->assertStatus(202)->assertJsonPath('reference',$first['reference']);
        $this->assertDatabaseCount('warehouse_restock_document_jobs',1);
        $service=app(\App\Modules\Inventory\Application\WarehouseRestockDocumentJobService::class);
        self::assertNull($service->claimNext('legacy-worker'));
        self::assertNull($service->claimNext('bt94-legacy',true));
        $job=$service->claimNext('bt94-worker',true,true);
        self::assertNotNull($job);self::assertSame($this->id,(int)$job->independent_restock_order_id);
        self::assertSame(16,$job->payload['items'][0]['restock_qty']);
        self::assertSame('ca02-v1',$job->payload['barcode_contract']);
        self::assertSame('8000000001',$job->payload['items'][0]['barcode_value']);
        self::assertSame('CA-A',$job->payload['items'][0]['label_sku']);
        $blueVerifier=\Mockery::mock(CanadaPdfVerifier::class);$blueVerifier->shouldReceive('verify')->twice()->withArgs(fn($bytes,$proof)=>$proof['kind']==='warehouse_blue'&&in_array($proof['barcode_value'],['8000000001','8000000002'],true));
        $this->app->instance(CanadaPdfVerifier::class,$blueVerifier);
        $this->postJson($this->base.'/documents/all')->assertStatus(202);
        $service->start($job->reference,'bt94-worker');
        $manifest=['schema_version'=>'byl.blue-label.output.v1','generator_version'=>'blue-label-runtime-v1','job_id'=>$job->reference,'plan_reference'=>$job->payload['plan_reference'],'plan_snapshot_checksum'=>$job->plan_snapshot_checksum,'template_version'=>'blue-label-picture-master-v1','runtime'=>['bartender'=>'BT_OK version=10.1 compatible=9.4'],'artifacts'=>[]];
        foreach($job->payload['items'] as $item){
            $sku=$item['label_sku'];$a=$item+['barcode'=>'Code128B','label_size_mm'=>[50,30]];
            foreach(['btw','pdf'] as $kind){
                $bytes=$kind==='btw'?'Document: CompatibleVersion=9.4; ArchiveVersion=88411 fixture':'%PDF-1.4 fixture';
                $a[$kind.'_sha256']=hash('sha256',$bytes);
                $service->storeArtifact($job->reference,'bt94-worker',$kind,$sku,\Illuminate\Http\UploadedFile::fake()->createWithContent($sku.'.'.$kind,$bytes),$a[$kind.'_sha256']);
            }
            $manifest['artifacts'][]=$a;
        }
        $service->complete($job->reference,'bt94-worker',$manifest,'C:\\UAT');
        $verify=\Mockery::mock(CanadaPdfVerifier::class);$verify->shouldReceive('verify')->times(3);
        $this->app->instance(CanadaPdfVerifier::class,$verify);
        $response=$this->post($this->base.'/documents/all')->assertOk()->assertHeader('Content-Type','application/zip');
        $path=tempnam(sys_get_temp_dir(),'ca-zip-test-');file_put_contents($path,$response->getContent());
        $zip=new \ZipArchive();
        try{
            self::assertTrue($zip->open($path));
            foreach(['PI-PL.xlsx','箱唛.pdf','SKU标签/CA-A.pdf','SKU标签/CA-B.pdf','蓝标/CA-A.btw','蓝标/CA-A.pdf','蓝标/CA-B.btw','蓝标/CA-B.pdf','打印数量.csv','manifest.json'] as $name)self::assertNotFalse($zip->getFromName($name),$name);
            self::assertSame(10,$zip->numFiles);
            $m=json_decode($zip->getFromName('manifest.json'),true);
            self::assertSame(19,array_sum(array_column($m['sku_labels'],'quantity')));
            self::assertSame('8000000001',$m['sku_labels'][0]['sku_id']);
            self::assertSame('erp',$m['carton_label_source']);
            foreach($m['files'] as $name=>$hash)self::assertSame($hash,hash('sha256',$zip->getFromName($name)));
            $zip->close();
        }finally{@unlink($path);}
        Gate::define('logistics.operate',fn()=>false);
        $this->post($this->base.'/documents/all')->assertForbidden();
    }
    public function test_sku_pdf_real_decoder_if_available():void
    {
        $python=getenv('BYL_CA_TEST_PDF_PYTHON');
        if(!$python)$this->markTestSkipped('Dedicated PDF verifier environment is not configured');
        config(['wlwy.ca_inbound_pdf_python'=>$python]);
        $rows=app(\App\Modules\Logistics\Application\Wlwy\CanadaSkuLabels::class)->artifacts($this->proof());
        self::assertCount(2,$rows);
        self::assertSame(19,array_sum(array_column($rows,'quantity')));
        self::assertSame('8000000001',$rows[0]['sku_id']);
    }
}
