<?php
namespace Tests\Feature;
use App\Modules\Logistics\Application\Restock\WarehouseReceiptEvidence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
class ScmWarehouseReceiptEvidenceTest extends TestCase {
 use RefreshDatabase;
 private function batch(): array {return ['tracking'=>"IB001\nCARRIER",'qty'=>10,'boxes'=>1,'arrived'=>'2026-11-27','items'=>[['qty'=>10,'skuMatch'=>['sku'=>'A','status'=>'manual']]]];}
 private function row(int $received,int $put,string $status): array {
  return ['inboundOrderNO'=>'IB001','inboundingId'=>'123','warehouseId'=>'W1','inboundingType'=>1,'status'=>$status,'putStatus'=>$put,'lastReceiveTime'=>null,'receiveCount'=>[['totalCount'=>1,'receivedCount'=>$received===10?1:0]],'inboundItemCount'=>[['inboundingId'=>'123','omsSku'=>'A','quantity'=>10,'receivedQuantity'=>$received,'receivedStandardQty'=>$received,'receivedBrokenQty'=>0]]];
 }
 public function test_exact_receipt_does_not_invent_putaway_or_modify_inventory(): void {
  $s=app(WarehouseReceiptEvidence::class);
  $zero=$s->shipout($this->batch(),$this->row(0,1,'2'),'W1');$this->assertSame(0,$zero['received']);$this->assertSame(0,$zero['putaway']);$this->assertNotEmpty($zero['warning']);
  $partial=$s->shipout($this->batch(),$this->row(5,2,'4'),'W1');$this->assertSame(5,$partial['received']);$this->assertNull($partial['putaway']);
  $done=$s->shipout($this->batch(),$this->row(10,3,'6'),'W1');$this->assertSame(10,$done['putaway']);$this->assertNull($done['lastReceiveTime']);
  $wrong=$this->row(10,3,'6');$wrong['inboundItemCount'][0]['omsSku']='B';
  $e=$s->shipout($this->batch(),$wrong,'W1');$this->assertSame('conflict',$e['kind']);$this->assertNull($e['received']);
  $s->store('test-batch','shipout','IB001',$done,'2026-12-03T00:00:00Z');
  $s->store('test-batch','shipout','IB001',$done,'2026-12-03T00:00:00Z');
  $this->assertDatabaseCount('scm_warehouse_read_evidence',1);$this->assertDatabaseCount('warehouse_inventory',0);
  $this->assertSame(10,$s->projections()['test-batch'][0]['received']);
  $changed=$this->batch();$changed['items'][0]['skuMatch']['sku']='B';
  $stale=$s->forBatch($changed,[$done])[0];$this->assertSame('conflict',$stale['kind']);$this->assertNull($stale['received']);
 }
 public function test_mismatched_reference_is_rejected(): void {
  $this->expectException(\RuntimeException::class);
  app(WarehouseReceiptEvidence::class)->shipout($this->batch(),$this->row(10,3,'6'),'OTHER');
 }

 public function test_gateway_reads_only_exact_reference_and_enforces_production_scope(): void {
  $this->app->detectEnvironment(fn()=> 'production');
  config(['shipout.production_read_enabled'=>true,'shipout.production_warehouse_id'=>'W1','shipout.production_app_key'=>'test','shipout.production_app_secret'=>'test','shipout.production_bearer'=>'test']);
  \Illuminate\Support\Facades\Http::fake(['https://open.shipout.com/api/open-api/oms/inbound/list*'=>\Illuminate\Support\Facades\Http::response(['result'=>'OK','data'=>['total'=>'1','records'=>[$this->row(10,3,'6')]]],200)]);
  $g=app(\App\Modules\Logistics\Infrastructure\ShipOut\ShipOutProductionReadOnlyGateway::class);
  $this->assertSame(1,$g->inboundByReference('IB001')['total']);
  \Illuminate\Support\Facades\Http::assertSent(fn($r)=>$r->method()==='GET'&&str_contains($r->url(),'inboundOrderNO=IB001')&&str_contains($r->url(),'warehouseId=W1'));
  $this->app->detectEnvironment(fn()=> 'testing');
  $this->expectException(\RuntimeException::class);
  $g->inboundByReference('IB001');
 }
}
