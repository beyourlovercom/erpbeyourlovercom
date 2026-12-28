<?php

namespace Tests\Feature;

use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Inventory\Infrastructure\Models\WarehouseInventory;
use App\Modules\Logistics\Application\Wlwy\CanadaOutboundBatch;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductWarehouseSku;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class ExternalWarehouseBatchConcurrencyV2Test extends TestCase
{
    use DatabaseTruncation;

    public function test_two_processes_can_confirm_zero_stock_but_cannot_claim_same_order_twice():void
    {
        if(DB::connection()->getDriverName()!=='mysql') self::markTestSkipped('Real MySQL shared-cache concurrency only.');
        config(['cache.default'=>'database','wlwy.ca_customer_code'=>'V2-FIXTURE','warehouse_final_sku.require_verified_mapping'=>true]);
        Http::preventStrayRequests();
        $w=Warehouse::firstOrCreate(['code'=>'CA'],['slug'=>'ca-fixture','name'=>'Synthetic CA','country_code'=>'CA','is_active'=>true]);
        $p=Product::create(['sku'=>'V2-CLAIM-RACE','name'=>'Synthetic']);
        ProductWarehouseSku::create(['product_id'=>$p->id,'warehouse_id'=>$w->id,'sku'=>$p->sku,'is_active'=>true,'verified_at'=>now()]);
        $actor=User::factory()->create(['is_active'=>true]);
        $stock=WarehouseInventory::create(['warehouse_id'=>$w->id,'product_id'=>$p->id,'quantity_on_hand'=>0,'quantity_reserved'=>0,'provider_available_quantity'=>0,'provider_stock_synced_at'=>now()]);
        $o=Order::create(['internal_order_number'=>'V2-RACE','erp_order_id'=>'C999-RACE-007','source_type'=>'manual','order_kind'=>'customer','order_date'=>now()->toDateString(),'order_status'=>'pending_shipment','routing_warehouse_code'=>'CA','workflow_status'=>'sending']);
        $o->items()->create(['product_id'=>$p->id,'sku'=>$p->sku,'product_summary'=>'Synthetic','quantity'=>1,'unit_price'=>1,'line_revenue'=>1]);
        $o->address()->create(['recipient_name'=>'Synthetic','phone'=>'10000000000','country'=>'CA','province_state'=>'ON','city'=>'Toronto','address_line_1'=>'1 Test','postal_code'=>'M5V 1A1']);
        $s=$o->shipment()->create(['warehouse_id'=>$w->id,'shipment_status'=>'pending','warehouse_selection_source'=>'manual','carrier'=>'Canada Post']);
        $s->overseaReview()->create(['status'=>'approved','reviewed_warehouse_id'=>$w->id,'reviewed_by'=>$actor->id,'reviewed_at'=>now()]);
        $preview=app(CanadaOutboundBatch::class)->preview([$o->id],$actor->id);
        self::assertSame(1,$preview['count']);
        self::assertNotEmpty($preview['items'][0]['stock_details']);
        $database=DB::connection()->getDatabaseName();$cfg=config('database.connections.mysql');
        $env=array_merge(getenv(),['APP_ENV'=>'testing','APP_KEY'=>(string)config('app.key'),'DB_CONNECTION'=>'mysql','DB_HOST'=>(string)$cfg['host'],'DB_PORT'=>(string)$cfg['port'],'DB_DATABASE'=>$database,'DB_USERNAME'=>(string)$cfg['username'],'DB_PASSWORD'=>(string)$cfg['password'],'DB_URL'=>'','CACHE_STORE'=>'database','QUEUE_CONNECTION'=>'sync','SESSION_DRIVER'=>'array','MAIL_MAILER'=>'array']);
        $expr='require "vendor/autoload.php";$app=require "bootstrap/app.php";$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();'
            .'if(!app()->environment("testing")||config("database.connections.mysql.database")!=='.var_export($database,true).'){echo "UNSAFE_TEST_DB";exit(3);}'
            .'config(["cache.default"=>"database","wlwy.ca_customer_code"=>"V2-FIXTURE","warehouse_final_sku.require_verified_mapping"=>true]);\Illuminate\Support\Facades\Http::preventStrayRequests();'
            .'try{$r=app(\App\Modules\Logistics\Application\Wlwy\CanadaOutboundBatch::class)->start('.$actor->id.','.var_export($preview['fingerprint'],true).',['.$o->id.'],"CONFIRM_CA_BATCH_1");echo ($r["total"]===1?"CLAIM_OK":"CLAIM_EMPTY");}'
            .'catch(\RuntimeException $e){if(in_array($e->getMessage(),["CA_BATCH_LOCKED","CA_BATCH_STALE"],true)){echo "CLAIM_BLOCK";}else{echo $e->getMessage();exit(4);}}';
        $children=[];
        for($i=0;$i<2;$i++){
            $child=proc_open([PHP_BINARY,'-r',$expr],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,base_path(),$env);
            self::assertIsResource($child);fclose($pipes[0]);$children[]=[$child,$pipes];
        }
        $results=[];
        foreach($children as [$child,$pipes]){
            $out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);
            fclose($pipes[1]);fclose($pipes[2]);self::assertSame(0,proc_close($child),$out.' '.$err);$results[]=$out;
        }
        self::assertSame(1,count(array_filter($results,fn($s)=>str_contains($s,'CLAIM_OK'))));
        self::assertSame(1,count(array_filter($results,fn($s)=>str_contains($s,'CLAIM_BLOCK'))));
        self::assertSame(1,DB::table('wlwy_ca_batch_items')->where('order_id',$o->id)->count());
        self::assertSame(0,DB::table('inventory_reservations')->count());
        self::assertSame(0,$stock->fresh()->provider_available_quantity);
        Http::assertNothingSent();
    }
}
