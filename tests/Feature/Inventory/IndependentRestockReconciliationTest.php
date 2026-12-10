<?php

namespace Tests\Feature\Inventory;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Inventory\Application\WarehouseRestockProjection;
use App\Modules\Inventory\Application\IndependentRestock\Shortfalls;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Products\Infrastructure\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

final class IndependentRestockReconciliationTest extends TestCase
{
    use RefreshDatabase;
    private const BASE='/logistics/independent-restock';
    private User $operator;
    private Warehouse $warehouse;
    private Product $a;
    private Product $b;
    private Product $c;
    protected function setUp():void
    {
        parent::setUp();
        self::assertSame('sqlite',DB::getDriverName());
        self::assertSame(':memory:',DB::connection()->getDatabaseName());
        $this->operator=User::factory()->create(['is_active'=>true]);
        Gate::define('logistics.view',fn()=>true);
        Gate::define('logistics.operate',fn()=>true);
        $this->actingAs($this->operator);
        $this->warehouse=Warehouse::create(['slug'=>'reconcile-test','code'=>'RECON','name'=>'Fixture']);
        $this->a=Product::create(['sku'=>'RECON-A','name'=>'A','is_active'=>true]);
        $this->b=Product::create(['sku'=>'RECON-B','name'=>'B','is_active'=>true]);
        $this->c=Product::create(['sku'=>'RECON-C','name'=>'C','is_active'=>true]);
    }
    private function plan(string $ref,array $quantities,array $carryover=[]):array
    {
        $lines=[];
        foreach($quantities as $id=>$n){
            $line=['product_id'=>$id,'requested_qty'=>$n,'rounding'=>'exact'];
            if(isset($carryover[$id]))$line+=['carryover_requested_qty'=>$carryover[$id],'carryover_warehouse_id'=>$this->warehouse->id];
            $lines[]=$line;
        }
        $input=['reference'=>$ref,'warehouse_id'=>$this->warehouse->id,'lines'=>$lines,'cartons'=>[]];
        $id=$this->postJson(self::BASE,$input)->assertCreated()->json('id');
        return [$id,$input+['revision'=>0,'action'=>'arrange']];
    }
    private function arrange(string $ref,array $quantities,array $carryover=[]):int
    {
        [$id,$input]=$this->plan($ref,$quantities,$carryover);
        $this->putJson(self::BASE.'/'.$id,$input)->assertOk();
        return $id;
    }
    private function payload(int $id,array $quantities,int $revision=1):array
    {
        $order=DB::table('independent_restock_orders')->find($id);
        $items=[];foreach($quantities as $product=>$qty)if($qty>0)$items[]=['product_id'=>$product,'qty'=>$qty];
        return ['reference'=>$order->reference,'warehouse_id'=>$order->warehouse_id,'revision'=>$revision,'action'=>'finalize','cartons'=>$items?[['carton_no'=>1,'lines'=>$items,'weight_kg'=>10,'length_cm'=>50,'width_cm'=>40,'height_cm'=>30]]:[],'allow_empty_actual'=>!$items];
    }
    private function finalize(int $id,array $quantities):void
    {
        $input=$this->payload($id,$quantities);
        $review=$this->postJson(self::BASE.'/'.$id.'/reconciliation',$input)->assertOk()->json();
        $this->putJson(self::BASE.'/'.$id,$input+['differences_confirmed'=>true,'reconciliation_token'=>$review['token']])->assertOk();
    }
    private function pending(int $id):array
    {
        return app(Shortfalls::class)->totals($this->warehouse->id)[$id]??['remaining'=>0,'reserved'=>0,'available'=>0];
    }
    public function test_review_gate_actual_pi_and_sku_shortfall_lifecycle():void
    {
        $a=$this->a->id;$b=$this->b->id;$c=$this->c->id;
        $id=$this->arrange('RECON-FIRST',[$a=>100,$b=>10]);
        $original=DB::table('independent_restock_versions')->where('order_id',$id)->value('payload');
        $url=self::BASE.'/'.$id;
        $input=$this->payload($id,[$a=>90,$c=>30]);
        $this->putJson($url,$input)->assertUnprocessable();
        $review=$this->postJson($url.'/reconciliation',$input)->assertOk()->assertJsonPath('planned',110)->assertJsonPath('actual',120)->assertJsonPath('shortfall',20)->assertJsonPath('excess',30)->json();
        $this->assertDatabaseCount('independent_restock_shortfalls',0);
        Gate::define('logistics.operate',fn()=>false);
        $this->postJson($url.'/reconciliation',$input)->assertForbidden();
        $this->putJson($url,$input+['differences_confirmed'=>true,'reconciliation_token'=>$review['token']])->assertForbidden();
        Gate::define('logistics.operate',fn()=>true);
        $changed=$input;$changed['cartons'][0]['weight_kg']=11;
        $this->putJson($url,$changed+['differences_confirmed'=>true,'reconciliation_token'=>$review['token']])->assertUnprocessable();
        $this->putJson($url,$input+['differences_confirmed'=>false,'reconciliation_token'=>$review['token']])->assertUnprocessable();
        $this->putJson($url,$input+['differences_confirmed'=>true,'reconciliation_token'=>$review['token']])->assertOk();
        $this->putJson($url,$input+['differences_confirmed'=>true,'reconciliation_token'=>$review['token']])->assertStatus(409);
        $this->getJson($url)->assertOk()->assertJsonPath('effective_pi.lines.0.actual_qty',90)->assertJsonPath('effective_pi.lines.1.product_id',$c)->assertJsonPath('effective_pi.reconciliation.shortfall',20)->assertJsonPath('effective_pi.reconciliation.confirmed_by',$this->operator->id);
        self::assertSame($original,DB::table('independent_restock_versions')->where('order_id',$id)->where('version',1)->value('payload'));
        self::assertSame(['remaining'=>10,'reserved'=>0,'available'=>10],$this->pending($a));
        self::assertSame(10,$this->pending($b)['available']);
        self::assertSame(0,$this->pending($c)['remaining']);
        $this->assertDatabaseCount('independent_restock_shortfalls',2);
        $this->getJson(self::BASE.'/suggestions?warehouse_id='.$this->warehouse->id)->assertOk()->assertJsonFragment(['product_id'=>$a,'final_restock_qty'=>10,'carryover_available_qty'=>10]);
        $other=Warehouse::create(['slug'=>'reconcile-other','code'=>'RECON2','name'=>'Other']);
        $this->getJson(self::BASE.'/shortfalls?warehouse_id='.$other->id)->assertOk()->assertExactJson([]);
        // Two drafts may read the same suggestion, but only one can claim it.
        [$next,$nextPlan]=$this->plan('RECON-NEXT',[$a=>10],[$a=>10]);
        [$stale,$stalePlan]=$this->plan('RECON-STALE',[$a=>10],[$a=>10]);
        $this->putJson(self::BASE.'/'.$next,$nextPlan)->assertOk();
        $this->putJson(self::BASE.'/'.$stale,$stalePlan)->assertUnprocessable();
        self::assertSame('draft',DB::table('independent_restock_orders')->where('id',$stale)->value('status'));
        self::assertSame(['remaining'=>10,'reserved'=>10,'available'=>0],$this->pending($a));
        $this->finalize($next,[$a=>6]);
        self::assertSame(['remaining'=>4,'reserved'=>0,'available'=>4],$this->pending($a));
        $this->assertDatabaseCount('independent_restock_shortfalls',2);
        $next2=$this->arrange('RECON-NEXT2',[$a=>4],[$a=>4]);
        $this->postJson(self::BASE.'/'.$next2.'/cancel',['revision'=>1,'acknowledged'=>true])->assertOk();
        self::assertSame(4,$this->pending($a)['available']);
        $next3=$this->arrange('RECON-NEXT3',[$a=>4],[$a=>4]);
        $this->finalize($next3,[$a=>4]);
        self::assertSame(0,$this->pending($a)['remaining']);
        self::assertSame(10,$this->pending($b)['available']);
        $rows=$this->getJson(self::BASE.'/shortfalls?warehouse_id='.$this->warehouse->id)->assertOk()->json();
        $gap=collect($rows)->firstWhere('product_id',$b);
        $cancel=self::BASE.'/shortfalls/'.$gap['id'].'/cancel';
        $this->postJson($cancel,['warehouse_id'=>$this->warehouse->id,'available'=>9,'acknowledged'=>true])->assertUnprocessable();
        $this->postJson($cancel,['warehouse_id'=>$this->warehouse->id,'available'=>10,'acknowledged'=>true])->assertOk();
        self::assertSame(0,$this->pending($b)['remaining']);
        $this->assertDatabaseHas('audit_records',['action'=>'inventory.independent_restock.shortfall_cancelled','actor_id'=>$this->operator->id]);
        $this->assertDatabaseCount('warehouse_inventory',0);
    }
    public function test_all_missing_is_explicit_and_never_creates_inventory_or_duplicate_gap():void
    {
        $a=$this->a->id;
        $id=$this->arrange('RECON-EMPTY',[$a=>12]);
        $input=$this->payload($id,[]);
        $bad=$input;$bad['allow_empty_actual']=false;
        $this->postJson(self::BASE.'/'.$id.'/reconciliation',$bad)->assertUnprocessable();
        $this->finalize($id,[]);
        self::assertSame(12,$this->pending($a)['available']);
        $next=$this->arrange('RECON-EMPTY-AGAIN',[$a=>12],[$a=>12]);
        $this->finalize($next,[]);
        self::assertSame(12,$this->pending($a)['available']);
        $this->assertDatabaseCount('independent_restock_shortfalls',1);
        $this->assertDatabaseCount('warehouse_inventory',0);
    }
}
