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
            DB::table('products')->insert(['id'=>$pid,'sku'=>'ERP-'.$pid,'name'=>'Fixture '.$pid,'is_active'=>true]);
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
            ['box_no'=>'1','box_barcode'=>'IC123456789012345600001','sku_code'=>'CA-A','sku_id'=>'8000000001','plan_qty'=>'10'],
            ['box_no'=>'1','box_barcode'=>'IC123456789012345600001','sku_code'=>'CA-B','sku_id'=>'8000000002','plan_qty'=>'2'],
            ['box_no'=>'2','box_barcode'=>'IC123456789012345600002','sku_code'=>'CA-A','sku_id'=>'8000000001','plan_qty'=>'6'],
            ['box_no'=>'2','box_barcode'=>'IC123456789012345600002','sku_code'=>'CA-B','sku_id'=>'8000000002','plan_qty'=>'1']]];
        Http::preventStrayRequests();
        Http::fake(function($req){
            parse_str(parse_url($req->url(),PHP_URL_QUERY),$query);$method=$query['method']??'unknown';$this->calls[]=$method;
            if($method==='fu.wms.inbound.getlist')return Http::response(['result'=>'1','data'=>['total'=>$this->remote?1:0,'consignmentlist'=>$this->remote?[$this->remote]:[]]]);
            if($method==='fu.wms.sku.getlist')return Http::response(['result'=>'1','data'=>['skulist'=>array_map(fn($sku)=>['sku_code'=>$sku,'customer_code'=>'TEST1','sku_id'=>'8000000001','include_batch'=>'N','expired_date'=>'N','sn_rule_code'=>null],['CA-A','CA-B'])]]);
            if($method==='grl.wms.inbound.create'){
                self::assertEquals(CanadaInboundContract::payload($this->snapshot,'RESTOCK-TEST-1'),$req->data());
                if($this->createMode==='timeout')throw new \Illuminate\Http\Client\ConnectionException('fixture transport timeout');
                $this->remote=$this->createFixture;
                return Http::response(['result'=>'1','data'=>['consignment_no'=>$this->remote['consignment_no']]]);
            }
            if($method==='fu.wms.inbound.getinboundlabel'){
                if($this->labelMode==='failed')return Http::response(['result'=>'0','msg'=>'Fail!','errors'=>[['error_code'=>'com_err_044']]]);
                return Http::response(['result'=>'1','data'=>['consignment_no'=>'IC1234567890123456','label_url'=>'https://example.com/fixture.pdf']]);
            }
            throw new RuntimeException('Unexpected network request: '.$method);
        });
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
    public function test_fake_create_one_claim_and_exact_readback():void
    {
        $p=$this->preview();$this->createFixture=$this->remote;$this->remote=[];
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
        $p=$this->preview();$this->createFixture=$this->remote;$this->remote=[];$this->createMode='timeout';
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
        $mock=\Mockery::mock(CanadaLabelDownload::class);$mock->shouldReceive('fetch')->twice()->with('https://example.com/fixture.pdf')->andReturn(null,$bytes);
        $this->app->instance(CanadaLabelDownload::class,$mock);
        $verify=\Mockery::mock(CanadaPdfVerifier::class);$verify->shouldReceive('verify')->once()->withArgs(fn($b,$proof)=>$b===$bytes);
        $this->app->instance(CanadaPdfVerifier::class,$verify);
        $this->postJson($this->base.'/labels')->assertStatus(202)->assertJsonPath('status','pending');
        self::assertSame($bytes,$this->post($this->base.'/labels')->assertOk()->getContent());
        $this->assertDatabaseHas('ca_restock_inbounds',['order_id'=>$this->id,'label_source'=>'official','label_sha256'=>hash('sha256',$bytes),'label_url_encrypted'=>null]);
        self::assertSame(1,count(array_filter($this->calls,fn($x)=>$x==='fu.wms.inbound.getinboundlabel')));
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
    public function test_worker_queue_and_complete_zip_reuse_v2_and_provider_sku():void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $this->bind();
        $first=$this->postJson($this->base.'/blue')->assertStatus(202)->assertJsonPath('status','queued')->json();
        $this->postJson($this->base.'/blue')->assertStatus(202)->assertJsonPath('reference',$first['reference']);
        $this->assertDatabaseCount('warehouse_restock_document_jobs',1);
        $service=app(\App\Modules\Inventory\Application\WarehouseRestockDocumentJobService::class);
        self::assertNull($service->claimNext('legacy-worker'));
        $job=$service->claimNext('bt94-worker',true);
        self::assertNotNull($job);self::assertSame($this->id,(int)$job->independent_restock_order_id);
        self::assertSame(16,$job->payload['items'][0]['restock_qty']);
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
            foreach(['PI-PL.xlsx','箱唛.pdf','SKU标签/CA-A.pdf','SKU标签/CA-B.pdf','蓝标/ERP-101.btw','蓝标/ERP-101.pdf','蓝标/ERP-102.btw','蓝标/ERP-102.pdf','打印数量.csv','manifest.json'] as $name)self::assertNotFalse($zip->getFromName($name),$name);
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
