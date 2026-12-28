<?php
namespace Tests\Feature;

use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Inventory\Infrastructure\Models\WarehouseInventory;
use App\Modules\Inventory\Infrastructure\UsNyStockClock;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Products\Infrastructure\Models\Product;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Separate real DB connections, no transaction-wrapped fixtures. */
final class InventoryProviderReservationConcurrencyTest extends TestCase
{
    use DatabaseTruncation;

    public function test_concurrent_reserves_cannot_sell_one_provider_unit_twice(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') self::markTestSkipped('Actual row-lock concurrency requires MySQL.');
        $w=Warehouse::firstOrCreate(['code'=>'US-LA'],['slug'=>'us-la-race','name'=>'Synthetic US-LA','country_code'=>'US','type'=>'overseas','is_domestic'=>false,'is_active'=>true,'priority'=>1]);
        $p=Product::create(['sku'=>'V3-RACE','name'=>'Test']);
        $stock=UsNyStockClock::utc(fn()=>WarehouseInventory::create(['warehouse_id'=>$w->id,'product_id'=>$p->id,'quantity_on_hand'=>1,'quantity_reserved'=>0,'provider_available_quantity'=>1,'provider_stock_synced_at'=>now()]));
        $ids=[];
        for($i=0;$i<2;$i++){
            $o=Order::create(['internal_order_number'=>'V3-RACE-'.$i,'source_type'=>'manual','order_kind'=>'customer','order_date'=>now()->toDateString(),'order_status'=>'pending_shipment']);
            $o->items()->create(['product_id'=>$p->id,'sku'=>$p->sku,'product_summary'=>'Race','quantity'=>1,'unit_price'=>1,'line_revenue'=>1]);
            $ids[]=$o->id;
        }
        $children=[];
        $database = DB::connection()->getDatabaseName();
        foreach($ids as $id){
            $expr='require "vendor/autoload.php"; $app=require "bootstrap/app.php"; $app->make(\\Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); '
                .'if (app()->environment() !== "testing" || config("database.connections.mysql.database") !== '.var_export($database,true).') { echo "UNSAFE_TEST_DB"; exit(3); } '
                .'try { app(\\App\\Modules\\Inventory\\Application\\InventoryReservationService::class)->reserveAsSystem('.$id.','.$w->id.',"race-'.$id.'"); echo "RESERVE_OK"; } '
                .'catch (\\App\\Modules\\Inventory\\Application\\InventoryStockUnavailable $e) { echo "STOCK_BLOCK"; } '
                .'catch (\\Throwable $e) { echo get_class($e).": ".$e->getMessage(); exit(4); }';
            $config=config('database.connections.mysql');
            $env=array_merge(getenv(),['APP_ENV'=>'testing','APP_KEY'=>(string)config('app.key'),'DB_CONNECTION'=>'mysql',
                'DB_HOST'=>(string)$config['host'],'DB_PORT'=>(string)$config['port'],'DB_DATABASE'=>$database,
                'DB_USERNAME'=>(string)$config['username'],'DB_PASSWORD'=>(string)$config['password'],'DB_URL'=>'',
                'CACHE_STORE'=>'array','QUEUE_CONNECTION'=>'sync','SESSION_DRIVER'=>'array','MAIL_MAILER'=>'array']);
            $p=proc_open([PHP_BINARY,'-r',$expr],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,base_path(),$env);
            self::assertIsResource($p);
            fclose($pipes[0]);
            $children[]=[$p,$pipes];
        }
        $results=[];
        foreach($children as [$proc,$pipes]){
            $stdout=stream_get_contents($pipes[1]);
            $results[]=$stdout;
            $err=stream_get_contents($pipes[2]);
            fclose($pipes[1]);fclose($pipes[2]);
            self::assertSame(0,proc_close($proc),$stdout.' '.$err);
        }
        self::assertSame(1,count(array_filter($results,fn($r)=>str_contains($r,'RESERVE_OK'))));
        self::assertSame(1,count(array_filter($results,fn($r)=>str_contains($r,'STOCK_BLOCK'))));
        self::assertSame(1,$stock->fresh()->quantity_reserved);
        self::assertSame(1,$stock->fresh()->provider_available_quantity);
        self::assertSame(1,DB::table('inventory_reservations')->where('status','reserved')->count());
    }
}
