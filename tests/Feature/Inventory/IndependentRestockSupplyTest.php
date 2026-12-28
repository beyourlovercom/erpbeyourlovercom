<?php

namespace Tests\Feature\Inventory;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\Permission;
use App\Modules\Inventory\Application\IndependentRestock\Supply;
use App\Modules\Inventory\Application\WarehouseRestockProjection;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Inventory\Infrastructure\Models\WarehouseInventory;
use App\Modules\Logistics\Application\Restock\TrackingImport;
use App\Modules\Logistics\Application\Restock\TrackingSkuMatcher;
use App\Modules\Logistics\Application\Restock\WarehouseReceiptEvidence;
use App\Modules\Products\Infrastructure\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class IndependentRestockSupplyTest extends TestCase
{
    use RefreshDatabase;
    private const URL='/logistics/independent-restock';
    private function employee(bool $write): User
    {
        $u=User::factory()->create(['is_active'=>true]);
        $r=Role::create(['key'=>Str::random(16),'label'=>'SCM test']);
        foreach ($write?['logistics.view','logistics.operate']:['logistics.view'] as $k)
            $r->permissions()->attach(Permission::firstOrCreate(['key'=>$k],['label'=>$k]));
        $u->roles()->attach($r);
        return $u;
    }
    private function row(Warehouse $w, Product $p): array
    {
        return collect(app(WarehouseRestockProjection::class)->forWarehouse($w)['rows'])->firstWhere('product_id',$p->id);
    }
    private function batch(User $u, Product $p, int $qty, string $warehouse='MOREPLUS'): string
    {
        $id=(string)Str::uuid();
        $raw=['row'=>2,'ship'=>now()->subDays(10)->toDateString(),'warehouse'=>$warehouse,'channelRaw'=>'海运','tracking'=>'IB-'.$id,'arrived'=>'','remark'=>'','items'=>[['row'=>2,'name'=>$p->sku,'qty'=>$qty,'boxes'=>1]],'qty'=>$qty,'boxes'=>1,'country'=>'US','site'=>'TEST','department'=>'TEST'];
        $import=DB::table('scm_tracking_imports')->insertGetId(['sha256'=>hash('sha256',$id),'filename'=>'fixture.xlsx','uploaded_by'=>$u->id,'original_base64'=>'','snapshot'=>'[]','created_at'=>now(),'updated_at'=>now()]);
        DB::table('scm_tracking_batches')->insert(['id'=>$id,'import_id'=>$import,'evidence'=>json_encode($raw,JSON_THROW_ON_ERROR),'created_at'=>now(),'updated_at'=>now()]);
        app(TrackingSkuMatcher::class)->refresh();
        return $id;
    }
    private function evidence(string $batchId, int $qty, int $received, int $put): void
    {
        $batch=collect(app(TrackingImport::class)->records())->firstWhere('id',$batchId);
        $ref=$batch['tracking'];
        $row=['inboundOrderNO'=>$ref,'inboundingId'=>'123','warehouseId'=>'1265864414750314497','inboundingType'=>1,'status'=>$put===3?'6':($received?'4':'2'),'putStatus'=>$put,'receiveCount'=>[['totalCount'=>1,'receivedCount'=>$received===$qty?1:0]],'inboundItemCount'=>[['inboundingId'=>'123','omsSku'=>$batch['items'][0]['skuMatch']['sku'],'quantity'=>$qty,'receivedQuantity'=>$received,'receivedStandardQty'=>$received,'receivedBrokenQty'=>0]]];
        $svc=app(WarehouseReceiptEvidence::class);
        $proof=$svc->shipout($batch,$row,'1265864414750314497',$ref);
        self::assertSame('provider_match',$proof['kind']);
        $proof['linkedWarehouse']='US-LA';
        $svc->store($batchId,'shipout',$ref,$proof,now()->toIso8601String());
    }
    public function test_supply_lifecycle_split_batch_receipt_and_cancellation(): void
    {
        self::assertSame('sqlite',DB::getDriverName());
        self::assertSame(':memory:',DB::connection()->getDatabaseName());
        $u=$this->employee(true);
        $this->actingAs($u);
        $w=Warehouse::query()->where('code','US-LA')->first()??Warehouse::create(['slug'=>'supply-moreplus','code'=>'US-LA','name'=>'MOREPLUS','country_code'=>'US']);
        $p=Product::create(['sku'=>'RESTOCK-SUPPLY-A','name'=>'Fixture A','is_active'=>true]);
        $other=Product::create(['sku'=>'RESTOCK-SUPPLY-B','name'=>'Fixture B','is_active'=>true]);
        WarehouseInventory::create(['warehouse_id'=>$w->id,'product_id'=>$p->id,'quantity_on_hand'=>10,'quantity_reserved'=>0,'provider_available_quantity'=>10,'provider_stock_synced_at'=>now(),'expected_restock_qty'=>5]);
        $o=DB::table('orders')->insertGetId(['internal_order_number'=>'SUPPLY-DEMAND-1','source_type'=>'woocommerce','order_kind'=>'customer','order_date'=>now()->toDateString(),'order_status'=>'shipped']);
        DB::table('order_items')->insert(['order_id'=>$o,'product_id'=>$p->id,'product_summary'=>'Fixture','sku'=>$p->sku,'quantity'=>400,'unit_price'=>1,'line_revenue'=>400]);
        DB::table('shipments')->insert(['order_id'=>$o,'warehouse_id'=>$w->id,'shipment_status'=>'shipped','carrier'=>'TEST','tracking_number'=>'SUPPLY-DEMAND-1','shipped_at'=>now()]);
        $input=['reference'=>'SUPPLY-1','warehouse_id'=>$w->id,'lines'=>[['product_id'=>$p->id,'requested_qty'=>200,'units_per_carton'=>12,'rounding'=>'up']],'cartons'=>[]];
        $id=$this->postJson(self::URL,$input)->assertCreated()->json('id');
        $url=self::URL.'/'.$id;
        self::assertSame(390,$this->row($w,$p)['formula_restock_qty']);
        $this->getJson(self::URL.'/suggestions?warehouse_id='.$w->id)->assertOk()->assertJsonFragment(['product_id'=>$p->id,'final_restock_qty'=>395]);
        $input['action']='arrange';$input['revision']=0;
        $this->putJson($url,$input)->assertOk();
        $r=$this->row($w,$p);
        self::assertSame(204,$r['confirmed_preparing_qty']);
        self::assertSame(186,$r['formula_restock_qty']);
        self::assertSame(191,$r['final_restock_qty']);
        $v1=DB::table('independent_restock_versions')->where('order_id',$id)->where('version',1)->value('payload');
        $input['revision']=1;$input['action']='save';$input['lines'][0]['actual_qty']=180;
        $input['cartons']=array_map(fn($i)=>['carton_no'=>$i,'lines'=>[['product_id'=>$p->id,'qty'=>12]]],range(1,15));
        $this->putJson($url,$input)->assertOk();
        self::assertSame(204,$this->row($w,$p)['confirmed_preparing_qty'],'Unconfirmed draft must not change supply.');
        $input['revision']=2;$input['action']='finalize';
        $input['reconciliation_token']=$this->postJson($url.'/reconciliation',$input)->assertOk()->json('token');
        $input['differences_confirmed']=true;
        $this->putJson($url,$input)->assertOk();
        self::assertSame(180,$this->row($w,$p)['confirmed_preparing_qty']);
        self::assertSame($v1,DB::table('independent_restock_versions')->where('order_id',$id)->where('version',1)->value('payload'));
        $v2=DB::table('independent_restock_versions')->where('order_id',$id)->where('version',2)->value('payload');
        $b1=$this->batch($u,$p,120);$b2=$this->batch($u,$p,60);
        $too=$this->batch($u,$p,181);$wrong=$this->batch($u,$p,1,'德国仓');$bad=$this->batch($u,$other,1);
        $r=$this->row($w,$p);
        self::assertSame(180,$r['confirmed_preparing_qty']);
        self::assertSame(361,$r['unlinked_scm_qty']);
        self::assertSame(210,$r['formula_restock_qty']);
        self::assertSame(24,$r['carryover_available_qty']);
        self::assertSame(215,$r['final_restock_qty'],'Demand formula already includes this shortage; do not add twice.');
        $this->actingAs($this->employee(false))->postJson($url.'/scm',['batch_id'=>$b1])->assertForbidden();
        $this->actingAs($u)->postJson($url.'/scm',['batch_id'=>$too])->assertUnprocessable();
        $this->postJson($url.'/scm',['batch_id'=>$wrong])->assertUnprocessable();
        $this->postJson($url.'/scm',['batch_id'=>$bad])->assertUnprocessable();
        $this->postJson($url.'/scm',['batch_id'=>$b1])->assertOk()->assertJsonCount(1,'bound');
        $this->postJson($url.'/scm',['batch_id'=>$b1])->assertOk()->assertJsonCount(1,'bound');
        $r=$this->row($w,$p);
        self::assertSame(60,$r['confirmed_preparing_qty']);
        self::assertSame(120,$r['confirmed_transit_qty']);
        self::assertSame(210,$r['formula_restock_qty']);
        $this->postJson($url.'/scm',['batch_id'=>$b2])->assertOk()->assertJsonCount(2,'bound');
        $r=$this->row($w,$p);
        self::assertSame(0,$r['confirmed_preparing_qty']);
        self::assertSame(180,$r['confirmed_transit_qty']);
        self::assertSame(181,$r['unlinked_scm_qty']);
        $this->assertDatabaseCount('independent_restock_scm_links',2);
        $this->postJson($url.'/cancel',['revision'=>3,'acknowledged'=>true])->assertStatus(409);
        $ref='IB-'.$b1;
        $this->postJson('/logistics/restock/'.$b1.'/inbound-link',['warehouse'=>'US-LA','reference'=>$ref,'note'=>'Synthetic verified link','acknowledged'=>true])->assertOk();
        $this->evidence($b1,120,0,1);
        self::assertSame(180,$this->row($w,$p)['confirmed_transit_qty']);
        $this->travel(1)->seconds();
        $this->evidence($b1,120,40,2);
        $r=$this->row($w,$p);
        self::assertSame(140,$r['confirmed_transit_qty']);
        self::assertSame(40,$r['supply_uncertain_qty']);
        self::assertSame(250,$r['formula_restock_qty']);
        $this->travel(1)->seconds();
        $this->evidence($b1,120,120,3);
        $r=$this->row($w,$p);
        self::assertSame(60,$r['confirmed_transit_qty']);
        self::assertSame(0,$r['supply_uncertain_qty']);
        self::assertSame(330,$r['formula_restock_qty']);
        self::assertSame(10,$r['quantity_available'],'No stock activation by projection.');
        $this->assertDatabaseHas('audit_records',['entity_type'=>'independent_restock_order','entity_id'=>(string)$id,'action'=>'inventory.independent_restock.bind_scm','actor_id'=>$u->id]);
        self::assertSame($v2,DB::table('independent_restock_versions')->where('order_id',$id)->where('version',2)->value('payload'));
        $input['reference']='SUPPLY-2';$input['revision']=0;$input['action']='arrange';
        $id2=$this->postJson(self::URL,$input)->assertCreated()->json('id');
        $this->putJson(self::URL.'/'.$id2,$input)->assertOk();
        self::assertSame(204,$this->row($w,$p)['confirmed_preparing_qty']);
        $this->postJson(self::URL.'/'.$id2.'/cancel',['revision'=>1,'acknowledged'=>true])->assertOk();
        self::assertSame(0,$this->row($w,$p)['confirmed_preparing_qty']);
        $this->assertDatabaseHas('independent_restock_orders',['id'=>$id2,'status'=>'cancelled']);
        $this->assertDatabaseHas('independent_restock_versions',['order_id'=>$id2,'version'=>1]);
        $this->assertDatabaseCount('warehouse_inventory',1);
    }
}
