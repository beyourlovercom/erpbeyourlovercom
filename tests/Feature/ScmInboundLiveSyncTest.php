<?php
namespace Tests\Feature;
use App\Models\{Permission,Role,User};
use App\Modules\Logistics\Application\Restock\{TrackingImport,TrackingSkuMatcher,InboundReadSync,WarehouseReceiptEvidence};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
class ScmInboundLiveSyncTest extends TestCase {
 use RefreshDatabase;
 public function test_worker_scope_exact_link_job_and_persistent_live_result(): void {
  $token=str_repeat('a',64);
  config(['scm.read_worker_token_hash'=>hash('sha256',$token),'scm.read_worker_ip'=>'127.0.0.1']);
  $u=User::factory()->create(['is_active'=>true]);$r=Role::create(['key'=>'scm-test','label'=>'SCM']);
  foreach(['logistics.view','logistics.operate'] as $k)$r->permissions()->attach(Permission::firstOrCreate(['key'=>$k],['label'=>$k]));
  $u->roles()->attach($r);
  DB::table('products')->insert(['sku'=>'A','name'=>'A','is_active'=>true]);
  $version=DB::table('scm_tracking_imports')->insertGetId(['sha256'=>str_repeat('b',64),'filename'=>'fixture.xlsx','uploaded_by'=>$u->id,'original_base64'=>'','snapshot'=>'[]','created_at'=>now(),'updated_at'=>now()]);
  $id=(string)Str::uuid();
  $raw=['row'=>2,'ship'=>'2026-11-20','warehouse'=>'MOREPLUS美西仓','channelRaw'=>'海运','tracking'=>'IB001','arrived'=>'2026-11-27','remark'=>'','items'=>[['row'=>2,'name'=>'A','qty'=>10,'boxes'=>1]],'qty'=>10,'boxes'=>1,'country'=>'美国','site'=>'B站','department'=>'007'];
  DB::table('scm_tracking_batches')->insert(['id'=>$id,'import_id'=>$version,'evidence'=>json_encode($raw),'created_at'=>now(),'updated_at'=>now()]);
  app(TrackingSkuMatcher::class)->refresh();
  $base='/logistics/restock/'.$id;
  $this->actingAs($u);
  $this->postJson($base.'/inbound-link',['warehouse'=>'DE','reference'=>'IB001','note'=>'wrong warehouse','acknowledged'=>true])->assertUnprocessable();
  $this->postJson($base.'/inbound-sync')->assertUnprocessable();
  $this->postJson($base.'/inbound-link',['warehouse'=>'US-LA','reference'=>'IB001','note'=>'confirmed','acknowledged'=>true])->assertOk()->assertJsonPath('record.inboundLink.reference','IB001');
  $job=$this->postJson($base.'/inbound-sync')->assertStatus(202)->json('job');
  $this->postJson($base.'/inbound-sync')->assertStatus(202)->assertJsonPath('job',$job);
  $this->postJson('/_scm-read-worker/claim')->assertForbidden();
  $claim=$this->withToken($token)->postJson('/_scm-read-worker/claim')->assertOk()->json('job');
  $this->assertSame($job,$claim['id']);$this->assertSame('IB001',$claim['reference']);
  $row=['inboundOrderNO'=>'IB001','inboundingId'=>'123','warehouseId'=>'1265864414750314497','inboundingType'=>1,'status'=>'4','putStatus'=>3,'lastReceiveTime'=>'2026-11-28 10:00:00','receiveCount'=>[['totalCount'=>1,'receivedCount'=>1]],'inboundItemCount'=>[['inboundingId'=>'123','omsSku'=>'A','quantity'=>10,'receivedQuantity'=>10,'receivedStandardQty'=>10,'receivedBrokenQty'=>0]]];
  $this->withToken($token)->postJson('/_scm-read-worker/finish',['id'=>$job,'claim'=>str_repeat('0',48),'ok'=>true,'row'=>$row])->assertStatus(409);
  $this->withToken($token)->postJson('/_scm-read-worker/finish',['id'=>$job,'claim'=>$claim['claim'],'ok'=>true,'row'=>$row])->assertOk();
  $this->getJson($base.'/inbound-sync/'.$job)->assertOk()->assertJsonPath('status','done')->assertJsonPath('record.warehouseEvidence.0.received',10)->assertJsonPath('record.warehouseEvidence.0.putaway',10);
  $this->assertDatabaseCount('warehouse_inventory',0);$this->assertDatabaseCount('scm_tracking_milestones',0);
  $this->assertDatabaseCount('scm_warehouse_read_evidence',1);
  // A changed identity invalidates the historical proof; a failed refresh cannot invent zero.
  $this->postJson($base.'/inbound-link',['warehouse'=>'US-LA','reference'=>'IB002','note'=>'changed','acknowledged'=>true])->assertOk()->assertJsonPath('record.warehouseEvidence.0.kind','conflict');
  $job2=$this->postJson($base.'/inbound-sync')->assertStatus(202)->json('job');
  $claim2=$this->withToken($token)->postJson('/_scm-read-worker/claim')->assertOk()->json('job');
  $this->withToken($token)->postJson('/_scm-read-worker/finish',['id'=>$job2,'claim'=>$claim2['claim'],'ok'=>false,'row'=>null])->assertOk();
  $this->getJson($base.'/inbound-sync/'.$job2)->assertOk()->assertJsonPath('status','failed')->assertJsonPath('record.warehouseEvidence.0.received',null);
  $this->assertDatabaseCount('scm_warehouse_read_evidence',1);
 }
 public function test_xlwms_exact_detail_and_alias_validation(): void {
  DB::table('products')->insert(['id'=>101,'sku'=>'VM465A','name'=>'test','is_active'=>true]);
  DB::table('product_sku_aliases')->insert(['product_id'=>101,'alias_sku'=>'007-VM465A','match_key'=>'007-VM465A','is_active'=>true]);
  $b=['tracking'=>'IB1','qty'=>1,'boxes'=>1,'arrived'=>'2026-11-27','items'=>[['qty'=>1,'skuMatch'=>['sku'=>'VM465A','status'=>'matched']]]];
  $r=['inboundOrderNo'=>'IB1','whCode'=>'Hannover','status'=>4,'inboundType'=>1,'receivedEndTime'=>'2026-11-28 12:00:00','shelfEndTime'=>'2026-11-28 12:01:00','inboundSkuVOList'=>[['sku'=>'007-VM465A','quantity'=>1,'receivedQuantity'=>1,'goodQuantity'=>1,'badQuantity'=>0]]];
  $e=app(WarehouseReceiptEvidence::class)->xlwms($b,$r,'Hannover','IB1');
  $this->assertSame('provider_match',$e['kind']);$this->assertSame(1,$e['putaway']);$this->assertSame('007-VM465A',$e['items'][0]['sku']);
  $r['inboundSkuVOList'][0]['quantity']=2;
  $e=app(WarehouseReceiptEvidence::class)->xlwms($b,$r,'Hannover','IB1');
  $this->assertSame('conflict',$e['kind']);$this->assertNull($e['received']);
 }

 public function test_close_requires_current_full_api_proof_and_operator_confirmation(): void {
  $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-04 10:00:00'));
  $u=User::factory()->create(['is_active'=>true]);$r=Role::create(['key'=>'scm-close','label'=>'SCM']);
  foreach(['logistics.view','logistics.operate'] as $k)$r->permissions()->attach(Permission::firstOrCreate(['key'=>$k],['label'=>$k]));
  $u->roles()->attach($r);$this->actingAs($u);
  DB::table('products')->insert(['sku'=>'A','name'=>'A','is_active'=>true]);
  $version=DB::table('scm_tracking_imports')->insertGetId(['sha256'=>str_repeat('c',64),'filename'=>'fixture.xlsx','uploaded_by'=>$u->id,'original_base64'=>'','snapshot'=>'[]','created_at'=>now(),'updated_at'=>now()]);
  $id=(string)Str::uuid();
  $raw=['row'=>2,'ship'=>'2026-11-20','warehouse'=>'MOREPLUS美西仓','channelRaw'=>'海运','tracking'=>'IB001','arrived'=>'2026-11-27','remark'=>'','items'=>[['row'=>2,'name'=>'A','qty'=>10,'boxes'=>1]],'qty'=>10,'boxes'=>1,'country'=>'美国','site'=>'B站','department'=>'007'];
  DB::table('scm_tracking_batches')->insert(['id'=>$id,'import_id'=>$version,'evidence'=>json_encode($raw),'created_at'=>now(),'updated_at'=>now()]);
  app(TrackingSkuMatcher::class)->refresh();
  $base='/logistics/restock/'.$id;
  $this->postJson($base.'/milestone',['node'=>'closed','acknowledged'=>true])->assertUnprocessable();
  foreach(['received','putaway'] as $node)$this->postJson($base.'/milestone',['node'=>$node,'note'=>'人工','acknowledged'=>true])->assertUnprocessable();
  $this->postJson($base.'/inbound-link',['warehouse'=>'US-LA','reference'=>'IB001','note'=>'confirmed','acknowledged'=>true])->assertOk();
  $svc=app(WarehouseReceiptEvidence::class);$imports=app(TrackingImport::class);
  $batch=$imports->records()[0];
  $row=['inboundOrderNO'=>'IB001','inboundingId'=>'123','warehouseId'=>'1265864414750314497','inboundingType'=>1,'status'=>'4','putStatus'=>2,'lastReceiveTime'=>'2026-11-28 10:00:00','receiveCount'=>[['totalCount'=>1,'receivedCount'=>1]],'inboundItemCount'=>[['inboundingId'=>'123','omsSku'=>'A','quantity'=>10,'receivedQuantity'=>10,'receivedStandardQty'=>10,'receivedBrokenQty'=>0]]];
  $payload=$svc->shipout($batch,$row,'1265864414750314497','IB001');$payload['linkedWarehouse']='US-LA';$svc->store($id,'shipout','IB001',$payload,now()->toIso8601String());
  $this->assertFalse($imports->records()[0]['canClose']);
  $this->postJson($base.'/milestone',['node'=>'closed','acknowledged'=>true])->assertUnprocessable();
  $this->travel(1)->seconds();$row['putStatus']=3;
  $payload=$svc->shipout($batch,$row,'1265864414750314497','IB001');$payload['linkedWarehouse']='US-LA';$svc->store($id,'shipout','IB001',$payload,now()->toIso8601String());
  $this->assertTrue($imports->records()[0]['canClose']);
  $this->assertDatabaseCount('scm_tracking_milestones',0);
  $this->postJson($base.'/milestone',['node'=>'closed','acknowledged'=>false])->assertUnprocessable();
  $this->postJson($base.'/milestone',['node'=>'closed','acknowledged'=>true])->assertOk()->assertJsonPath('records.0.canClose',false)->assertJsonPath('records.0.manualEvents.closed.date','2026-12-04');
  $this->assertStringContainsString('IB001',DB::table('scm_tracking_milestones')->value('note'));
  $this->postJson($base.'/milestone',['node'=>'closed','acknowledged'=>true])->assertOk();
  $this->assertDatabaseCount('scm_tracking_milestones',1);
  $this->assertDatabaseCount('warehouse_inventory',0);
  $this->assertDatabaseCount('warehouse_inbound_batches',0);
  $this->travelBack();
 }

 public function test_production_queue_uses_exact_read_only_job(): void {
  $u=User::factory()->create(['is_active'=>true]);$r=Role::create(['key'=>'scm-test','label'=>'SCM']);
  foreach(['logistics.view','logistics.operate'] as $k)$r->permissions()->attach(Permission::firstOrCreate(['key'=>$k],['label'=>$k]));
  $u->roles()->attach($r);
  DB::table('products')->insert(['sku'=>'A','name'=>'A','is_active'=>true]);
  $version=DB::table('scm_tracking_imports')->insertGetId(['sha256'=>str_repeat('b',64),'filename'=>'fixture.xlsx','uploaded_by'=>$u->id,'original_base64'=>'','snapshot'=>'[]','created_at'=>now(),'updated_at'=>now()]);
  $id=(string)Str::uuid();
  $raw=['row'=>2,'ship'=>'2026-11-20','warehouse'=>'MOREPLUS美西仓','channelRaw'=>'海运','tracking'=>'IB001','arrived'=>'2026-11-27','remark'=>'','items'=>[['row'=>2,'name'=>'A','qty'=>10,'boxes'=>1]],'qty'=>10,'boxes'=>1,'country'=>'美国','site'=>'B站','department'=>'007'];
  DB::table('scm_tracking_batches')->insert(['id'=>$id,'import_id'=>$version,'evidence'=>json_encode($raw),'created_at'=>now(),'updated_at'=>now()]);
  app(TrackingSkuMatcher::class)->refresh();
  $base='/logistics/restock/'.$id;
  $this->actingAs($u);

  $this->postJson($base.'/inbound-link',['warehouse'=>'US-LA','reference'=>'IB001','note'=>'confirmed','acknowledged'=>true])->assertOk();
  $this->app->detectEnvironment(fn()=> 'production');
  config(['shipout.production_read_enabled'=>true,'shipout.production_warehouse_id'=>'1265864414750314497','shipout.production_app_key'=>'test','shipout.production_app_secret'=>'test','shipout.production_bearer'=>'test']);
  \Illuminate\Support\Facades\Queue::fake();
  $csrf=Str::random(40);
  $job=$this->withSession(['_token'=>$csrf])->postJson($base.'/inbound-sync',['_token'=>$csrf])->assertStatus(202)->json('job');
  \Illuminate\Support\Facades\Queue::assertPushed(\App\Modules\Logistics\Experience\Jobs\ProcessScmInboundRead::class,fn($j)=>$j->jobId===$job);
  $row=['inboundOrderNO'=>'IB001','inboundingId'=>'123','warehouseId'=>'1265864414750314497','inboundingType'=>1,'status'=>'4','putStatus'=>3,'lastReceiveTime'=>'2026-11-28 10:00:00','receiveCount'=>[['totalCount'=>1,'receivedCount'=>1]],'inboundItemCount'=>[['inboundingId'=>'123','omsSku'=>'A','quantity'=>10,'receivedQuantity'=>10,'receivedStandardQty'=>10,'receivedBrokenQty'=>0]]];
  \Illuminate\Support\Facades\Http::fake(['https://open.shipout.com/api/open-api/oms/inbound/list*'=>\Illuminate\Support\Facades\Http::response(['result'=>'OK','data'=>['total'=>'1','records'=>[$row]]],200)]);
  $worker=new \App\Modules\Logistics\Experience\Jobs\ProcessScmInboundRead($job);
  $worker->handle(app(InboundReadSync::class),app(TrackingImport::class),app(WarehouseReceiptEvidence::class));
  $worker->handle(app(InboundReadSync::class),app(TrackingImport::class),app(WarehouseReceiptEvidence::class));
  \Illuminate\Support\Facades\Http::assertSentCount(1);
  \Illuminate\Support\Facades\Http::assertSent(fn($r)=>$r->method()==='GET'&&str_contains($r->url(),'inboundOrderNO=IB001'));
  $this->getJson($base.'/inbound-sync/'.$job)->assertOk()->assertJsonPath('status','done')->assertJsonPath('record.warehouseEvidence.0.putaway',10);
  $this->assertDatabaseCount('warehouse_inventory',0);
  $this->assertDatabaseCount('warehouse_inbound_batches',0);
  $this->app->detectEnvironment(fn()=> 'testing');
 }
}
