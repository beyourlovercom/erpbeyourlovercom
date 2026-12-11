<?php

namespace Tests\Feature\Products;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Inventory\Application\Contracts\InventoryAvailabilityReader;
use App\Modules\Products\Application\ProductSaleSyncService;
use App\Modules\Products\Application\ProductTagsService;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductExternalReference;
use App\Modules\Sync\Infrastructure\Models\SyncOutbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class ProductSaleSyncServiceTest extends TestCase
{
    use RefreshDatabase;

    private array $remote = [];
    private array $writes = [];
    private bool $stockKnown = true;
    private bool $failVariationRead = false;
    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.woocommerce.url'=>'https://woo.test',
            'services.woocommerce.consumer_key'=>'test',
            'services.woocommerce.consumer_secret'=>'test',
            'services.woocommerce.connection_key'=>'beyourlover.com',
            'services.woocommerce.product_sale_sync_enabled'=>true]);
        $this->actor=User::factory()->create(['is_active'=>true]);
        $this->mock(InventoryAvailabilityReader::class,function ($mock):void {
            $mock->shouldReceive('forProductIds')->andReturnUsing(function(array $ids):array {
                return array_fill_keys($ids,$this->stockKnown?[['can_auto_allocate'=>true,'quantity_available'=>10]]:[]);
            });
        });
        Http::preventStrayRequests();
        Http::fake(function(Request $request) {
            $path=parse_url($request->url(),PHP_URL_PATH);
            if ($path==='/wp-json/wc/v3/products' && $request->method()==='GET') {
                return Http::response(array_values(array_filter($this->remote,fn ($row)=>!isset($row['parent_id']))));
            }
            if (!preg_match('~/products/([0-9]+)(?:/variations/([0-9]+))?$~D',$path,$matches)) {
                return Http::response([],404);
            }
            $parent=(int)$matches[1];
            $id=isset($matches[2])?(int)$matches[2]:$parent;
            if (!isset($this->remote[$id]) || (isset($matches[2]) && ($this->remote[$id]['parent_id']??null)!==$parent)) {
                return Http::response([],404);
            }
            if (isset($matches[2]) && $this->failVariationRead) return Http::response([],445);
            if ($request->method()==='PUT') {
                $this->assertSame(['stock_status'],$this->sortedKeys($request->data()));
                $this->remote[$id]['stock_status']=$request['stock_status'];
                $this->writes[]=$id;
                if (isset($matches[2])) {
                    $this->remote[$parent]['stock_status']=collect($this->remote[$parent]['variations'])
                        ->contains(fn($child)=>$this->remote[$child]['stock_status']==='instock')?'instock':'outofstock';
                }
            }
            return Http::response($this->remote[$id]);
        });
    }

    private function sortedKeys(array $data):array
    {
        $keys=array_keys($data);sort($keys);return $keys;
    }

    private function product(int $id,string $type='simple',string $refType='product'):Product
    {
        $p=Product::create(['sku'=>'SALE-'.$id,'name'=>'Sale '.$id,'product_type'=>$type,'is_active'=>true]);
        ProductExternalReference::create(['product_id'=>$p->id,'provider'=>'woocommerce','connection_key'=>'beyourlover.com','reference'=>(string)$id,'reference_type'=>$refType]);
        return $p;
    }

    private function row(int $id,array $extra=[]):array
    {
        return array_replace(['id'=>$id,'type'=>'simple','manage_stock'=>false,'backorders'=>'no','stock_status'=>'instock','variations'=>[]],$extra);
    }

    private function decide(Product $p,string $state):void
    {
        app(ProductTagsService::class)->updateProducts([$p->id],['lifecycle_status'=>$state],$this->actor);
    }

    private function runWorker(bool $reconcile=false):array
    {
        return app(ProductSaleSyncService::class)->run($reconcile);
    }

    public function test_simple_stop_recovery_drift_and_restore_are_verified_and_idempotent():void
    {
        $p=$this->product(10);
        $this->remote[10]=$this->row(10);
        $this->decide($p,'discontinued');
        $this->assertSame(1,$this->runWorker()['completed']);
        $this->assertSame('outofstock',$this->remote[10]['stock_status']);
        $this->assertSame('outofstock',$p->fresh()->sale_sync_verified_status);
        $this->assertSame([10],$this->writes);
        $this->assertSame(0,$this->runWorker()['completed']);
        $this->remote[10]['stock_status']='instock';
        $this->assertSame(1,$this->runWorker(true)['requeued']);
        $this->assertSame(1,$this->runWorker()['completed']);
        $this->assertSame('outofstock',$this->remote[10]['stock_status']);
        $this->decide($p,'normal');
        $this->assertSame(1,$this->runWorker()['completed']);
        $this->assertSame('instock',$this->remote[10]['stock_status']);
        $this->assertSame('instock',$p->fresh()->sale_sync_verified_status);
        $this->assertNull($p->fresh()->sale_sync_state);
    }

    public function test_independent_variation_never_stops_its_sellable_sibling():void
    {
        $root=$this->product(20,'variable');
        $child=$this->product(21,'variation','variation');
        $this->remote=[20=>$this->row(20,['type'=>'variable','variations'=>[21,22]]),
            21=>$this->row(21,['parent_id'=>20]),22=>$this->row(22,['parent_id'=>20])];
        $this->decide($child,'discontinued');
        $this->assertSame(1,$this->runWorker()['completed']);
        $this->assertSame([21],$this->writes);
        $this->assertSame('outofstock',$this->remote[21]['stock_status']);
        $this->assertSame('instock',$this->remote[22]['stock_status']);
        $this->assertSame('instock',$this->remote[20]['stock_status']);
        $this->assertNull($root->fresh()->lifecycle_status);
    }

    public function test_old_decision_cannot_write_after_employee_restores_normal_status():void
    {
        $p=$this->product(30);
        $this->remote[30]=$this->row(30);
        $this->decide($p,'discontinued');
        $old=$p->fresh()->sale_sync_outbox_id;
        $this->decide($p,'normal');
        $result=$this->runWorker();
        $this->assertSame(1,$result['superseded']);
        $this->assertSame(1,$result['completed']);
        $this->assertSame([],$this->writes);
        $this->assertSame('sale_intent_superseded',SyncOutbox::findOrFail($old)->last_error_code);
    }

    public function test_unknown_inventory_never_reopens_previously_stopped_product():void
    {
        $p=$this->product(40);
        $this->remote[40]=$this->row(40);
        $this->decide($p,'discontinued');
        $this->assertSame(1,$this->runWorker()['completed']);
        $this->stockKnown=false;
        $this->decide($p,'normal');
        $this->assertSame(1,$this->runWorker()['retry']);
        $this->assertSame('outofstock',$this->remote[40]['stock_status']);
        $this->assertSame('erp_sellable_stock_unknown',SyncOutbox::findOrFail($p->fresh()->sale_sync_outbox_id)->last_error_code);
    }

    public function test_variation_read_failure_prevents_partial_family_write():void
    {
        $p=$this->product(50,'variable');
        $this->remote=[50=>$this->row(50,['type'=>'variable','variations'=>[51]]),
            51=>$this->row(51,['parent_id'=>50])];
        $this->failVariationRead=true;
        $this->decide($p,'discontinued');
        $this->assertSame(1,$this->runWorker()['retry']);
        $this->assertSame([],$this->writes);
        $this->assertSame('woo_http_445',SyncOutbox::findOrFail($p->fresh()->sale_sync_outbox_id)->last_error_code);
    }

    public function test_managed_stock_contract_fails_without_changing_quantity_or_management():void
    {
        $p=$this->product(60);
        $this->remote[60]=$this->row(60,['manage_stock'=>true,'stock_quantity'=>12]);
        $this->decide($p,'discontinued');
        $this->assertSame(1,$this->runWorker()['retry']);
        $this->assertSame([],$this->writes);
        $this->assertSame(12,$this->remote[60]['stock_quantity']);
    }
}
