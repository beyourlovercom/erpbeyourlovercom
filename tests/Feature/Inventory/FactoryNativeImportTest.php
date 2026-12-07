<?php

namespace Tests\Feature\Inventory;

use App\Modules\Identity\Infrastructure\Models\Permission;
use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Inventory\Infrastructure\Models\WarehouseInventory;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductMaterialVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

final class FactoryNativeImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_verified_versions_are_updated_once_without_changing_unrelated_stock_or_costs(): void
    {
        $factory=Warehouse::query()->where('code','FACTORY')->firstOrFail();
        $other=Warehouse::query()->where('code','007')->firstOrFail();
        $p=Product::create(['sku'=>'FCTEST','name'=>'Website title','source_type'=>'manual','product_type'=>'simple','is_active'=>true,'standard_production_cost'=>88]);
        $held=Product::create(['sku'=>'HELDTEST','name'=>'Held title','source_type'=>'manual','product_type'=>'simple','is_active'=>true]);
        $actor=$this->actor(['products.operate','inventory.operate','products.view']);
        foreach(['CODE-A','CODE-B'] as $code) {
            $this->actingAs($actor)->putJson('/products/'.$p->id.'/material-versions',[
                'material_code'=>$code,'material_name'=>'old name','same_physical_product_confirmed'=>true,
                'binding_evidence'=>'Factory owner verified exact product and scoped finished goods inventory.',
                'factory_stock_approved'=>true,
            ])->assertOk();
        }
        ProductMaterialVersion::create(['material_code'=>'CODE-HELD','code_key'=>'CODE-HELD','material_name'=>'Held old',
            'product_id'=>$held->id,'binding_source'=>'manual_verified','factory_stock_approved'=>false]);
        foreach([[$factory,$p,99,4],[$other,$p,33,0],[$factory,$held,71,0]] as [$w,$product,$qty,$reserved]) {
            WarehouseInventory::create(['warehouse_id'=>$w->id,'product_id'=>$product->id,'quantity_on_hand'=>$qty,'quantity_reserved'=>$reserved]);
        }
        $path=$this->fixture([['CODE-A','Full name A',7,100],['CODE-B','Full name B',0,200],['CODE-HELD','Held name',9,0],['UNKNOWN','Unmatched name',500,50]]);
        try {
            $view=$this->actor(['inventory.view']);
            $this->actingAs($view)->nativePost(['file'=>$this->upload($path),'stock_count_at'=>'2026-11-16'],['Accept'=>'application/json'])->assertForbidden();
            $date=now()->subDay()->toDateString();
            $payload=fn()=>['file'=>$this->upload($path),'stock_count_at'=>$date];
            $this->actingAs($actor)->nativePost($payload(),['Accept'=>'application/json'])
                ->assertOk()->assertJsonPath('material_count',4)->assertJsonPath('linked',3)
                ->assertJsonPath('unmapped',1)->assertJsonPath('applied_products',1)->assertJsonPath('held_products',1)
                ->assertJsonPath('legacy_preserved_products',1)->assertJsonPath('availability_held_products',0);
            $this->assertDatabaseHas('warehouse_inventory',['warehouse_id'=>$factory->id,'product_id'=>$p->id,'quantity_on_hand'=>7,'quantity_reserved'=>4]);
            $this->assertDatabaseHas('warehouse_inventory',['warehouse_id'=>$other->id,'product_id'=>$p->id,'quantity_on_hand'=>33]);
            $this->assertDatabaseHas('warehouse_inventory',['warehouse_id'=>$factory->id,'product_id'=>$held->id,'quantity_on_hand'=>71,'factory_native_status'=>null]);
            self::assertSame(71,WarehouseInventory::query()->where('warehouse_id',$factory->id)->where('product_id',$held->id)->firstOrFail()->quantity_available);
            $this->assertDatabaseHas('product_material_versions',['code_key'=>'CODE-B','factory_physical_qty'=>0,'warehouse_007_qty'=>200,'material_name'=>'Full name B']);
            $this->assertDatabaseHas('product_material_versions',['code_key'=>'UNKNOWN','product_id'=>null,'factory_physical_qty'=>500]);
            $this->assertDatabaseHas('products',['id'=>$p->id,'name'=>'Website title','standard_production_cost'=>88]);
            $this->nativePost($payload(),['Accept'=>'application/json'])->assertOk()->assertJsonPath('duplicate',true);
            $this->assertDatabaseCount('factory_material_snapshots',1);
            $this->nativePost(['file'=>$this->upload($path),'stock_count_at'=>now()->subDays(2)->toDateString()],['Accept'=>'application/json'])->assertConflict();
            $this->withoutVite()->get('/products/skus?search=CODE-B')->assertOk()->assertInertia(fn($page)=>$page
                ->component('Products/Skus')->where('products.data.0.sku','FCTEST')->has('products.data.0.material_versions',2));
        } finally { @unlink($path); }
    }

    public function test_incomplete_new_snapshot_holds_previously_authoritative_stock_without_zeroing_it(): void
    {
        $factory=Warehouse::query()->where('code','FACTORY')->firstOrFail();
        $p=Product::create(['sku'=>'COVERED','name'=>'Covered','source_type'=>'manual','product_type'=>'simple','is_active'=>true]);
        foreach(['CODE-A','CODE-B'] as $code) ProductMaterialVersion::create([
            'material_code'=>$code,'code_key'=>$code,'material_name'=>'Verified name','product_id'=>$p->id,
            'binding_source'=>'manual_verified','factory_stock_approved'=>true]);
        $actor=$this->actor(['products.operate','inventory.operate','products.view']);
        $this->actingAs($actor);
        $path=$this->fixture([['CODE-A','Full name A',9,0],['CODE-B','Full name B',3,0]]);
        $next=$this->fixture([['CODE-A','Full name A',8,0]]);
        try {
            $this->nativePost(['file'=>$this->upload($path),'stock_count_at'=>now()->subDay()->toDateString()],['Accept'=>'application/json'])
                ->assertOk()->assertJsonPath('applied_products',1);
            $this->nativePost(['file'=>$this->upload($next),'stock_count_at'=>now()->toDateString()],['Accept'=>'application/json'])
                ->assertOk()->assertJsonPath('applied_products',0)->assertJsonPath('availability_held_products',1)->assertJsonPath('legacy_preserved_products',0);
            $this->assertDatabaseHas('warehouse_inventory',['warehouse_id'=>$factory->id,'product_id'=>$p->id,'quantity_on_hand'=>12,'factory_native_status'=>'held']);
            self::assertSame(0,WarehouseInventory::query()->where('warehouse_id',$factory->id)->where('product_id',$p->id)->firstOrFail()->quantity_available);
        } finally {@unlink($path);@unlink($next);}
    }

    public function test_first_import_reuses_exact_confirmed_factory_scope_not_other_versions(): void
    {
        $factory=Warehouse::query()->where('code','FACTORY')->firstOrFail();
        $p=Product::create(['sku'=>'HISTORY-A','name'=>'A','source_type'=>'manual','product_type'=>'simple','is_active'=>true]);
        $q=Product::create(['sku'=>'HISTORY-B','name'=>'B','source_type'=>'manual','product_type'=>'simple','is_active'=>true]);
        $actor=$this->actor(['inventory.operate','products.operate','products.view']);
        $stock=app(\App\Modules\Inventory\Application\InventoryBatchSyncService::class);
        $date=now()->subDays(2)->toDateString();
        $batch=$stock->preview($factory,[
            new \App\Modules\Inventory\Application\Sync\NormalizedRow(1,'HISTORY-A','sellable',$date,null,50,rawProductName:'Exact Name（A）'),
            new \App\Modules\Inventory\Application\Sync\NormalizedRow(2,'HISTORY-B','sellable',$date,null,80,rawProductName:'Ambiguous Name'),
        ],'xlsx','partial','legacy.xlsx',$date,$actor);
        $stock->confirm($batch,$actor);
        ProductMaterialVersion::create(['material_code'=>'OTHER-VERSION','code_key'=>'OTHER-VERSION','material_name'=>'Another version','product_id'=>$p->id,'binding_source'=>'manual_verified','factory_stock_approved'=>false]);
        $path=$this->fixture([['EXACT-CODE','Exact Name(A)',0,100],['OTHER-VERSION','Another version',900,0],['DUP-1','Ambiguous Name',30,0],['DUP-2','Ambiguous Name',50,0]]);
        try {
            $this->actingAs($actor)->nativePost(['file'=>$this->upload($path),'stock_count_at'=>now()->toDateString()],['Accept'=>'application/json'])
                ->assertOk()->assertJsonPath('legacy_scope_approved_materials',1)->assertJsonPath('applied_products',1)->assertJsonPath('unmapped',2);
            $this->assertDatabaseHas('product_material_versions',['code_key'=>'EXACT-CODE','product_id'=>$p->id,'factory_stock_approved'=>true,'binding_source'=>'confirmed_factory_history']);
            $this->assertDatabaseHas('warehouse_inventory',['warehouse_id'=>$factory->id,'product_id'=>$p->id,'quantity_on_hand'=>0,'factory_native_status'=>'verified']);
            $this->assertDatabaseHas('warehouse_inventory',['warehouse_id'=>$factory->id,'product_id'=>$q->id,'quantity_on_hand'=>80,'factory_native_status'=>null]);
            $this->assertDatabaseHas('product_material_versions',['code_key'=>'OTHER-VERSION','factory_stock_approved'=>false,'factory_physical_qty'=>900]);
            $this->assertDatabaseHas('products',['id'=>$p->id,'material_full_name'=>'Exact Name(A)']);
        } finally {@unlink($path);}
    }

    public function test_legacy_confirmation_date_prevents_older_snapshot_overwrite_when_source_date_missing(): void
    {
        $factory=Warehouse::query()->where('code','FACTORY')->firstOrFail();
        $actor=$this->actor(['inventory.operate']);
        DB::table('inventory_sync_batches')->insert(['warehouse_id'=>$factory->id,'source_type'=>'xlsx',
            'sync_mode'=>'partial','status'=>'confirmed','confirmer_user_id'=>$actor->id,'confirmed_at'=>now(),
            'created_at'=>now(),'updated_at'=>now()]);
        $path=$this->fixture([['A','Name A',12,0]]);
        try {
            $this->actingAs($actor)->nativePost(['file'=>$this->upload($path),'stock_count_at'=>now()->subDay()->toDateString()],['Accept'=>'application/json'])->assertConflict();
            $this->assertDatabaseCount('factory_material_snapshots',0);
        } finally {@unlink($path);}
    }

    public function test_material_identity_and_stock_approval_permissions_are_separate(): void
    {
        $p=Product::create(['sku'=>'PROD-A','name'=>'A','source_type'=>'manual','product_type'=>'simple','is_active'=>true]);
        $q=Product::create(['sku'=>'PROD-B','name'=>'B','source_type'=>'manual','product_type'=>'simple','is_active'=>true]);
        $user=$this->actor(['products.operate']);
        $payload=['material_code'=>'1code','material_name'=>'Full name','same_physical_product_confirmed'=>true,
            'binding_evidence'=>'Explicit physical product identity verification evidence.','factory_stock_approved'=>true];
        $this->actingAs($user)->putJson('/products/'.$p->id.'/material-versions',$payload)->assertForbidden();
        $payload['factory_stock_approved']=false;
        $this->putJson('/products/'.$p->id.'/material-versions',$payload)->assertOk();
        $payload['material_code']='1CODE';
        $this->putJson('/products/'.$q->id.'/material-versions',$payload)->assertConflict();
        $this->assertDatabaseCount('product_material_versions',1);
    }

    public function test_matrix_name_only_save_preserves_original_material_and_inventory(): void
    {
        $p=Product::create(['sku'=>'NAME-ONLY','name'=>'Website','source_type'=>'manual','is_active'=>true]);
        $factory=Warehouse::query()->where('code','FACTORY')->firstOrFail();
        $v=ProductMaterialVersion::create(['material_code'=>'ORIGINAL','code_key'=>'ORIGINAL','material_name'=>'Original source name',
            'product_id'=>$p->id,'binding_source'=>'manual_verified','factory_stock_approved'=>true]);
        WarehouseInventory::create(['warehouse_id'=>$factory->id,'product_id'=>$p->id,'quantity_on_hand'=>31,'quantity_reserved'=>2]);
        $url='/products/'.$p->id.'/material-info';
        $this->actingAs($this->actor(['products.view']))->putJson($url,['material_name'=>'New display'])->assertForbidden();
        $this->actingAs($this->actor(['products.operate']))->putJson($url,['material_name'=>'New display','factory_stock_approved'=>true])->assertUnprocessable();
        $this->putJson($url,['material_code'=>'','material_name'=>'New display','binding_evidence'=>'短'])->assertOk();
        $this->assertDatabaseHas('products',['id'=>$p->id,'material_full_name'=>'New display']);
        $this->assertDatabaseHas('product_material_versions',['id'=>$v->id,'material_name'=>'Original source name','factory_stock_approved'=>true]);
        $this->assertDatabaseHas('warehouse_inventory',['product_id'=>$p->id,'quantity_on_hand'=>31,'quantity_reserved'=>2]);
        $this->assertDatabaseCount('product_material_versions',1);
        $q=Product::create(['sku'=>'NO-CODE','name'=>'Website','source_type'=>'manual','is_active'=>true]);
        $this->putJson('/products/'.$q->id.'/material-info',['material_name'=>'Raw exact name'])->assertOk();
        $this->assertDatabaseCount('product_material_versions',1);
        $this->assertDatabaseHas('products',['id'=>$q->id,'material_full_name'=>'Raw exact name']);
    }

    public function test_matrix_code_save_preserves_original_identity_and_inventory_permission(): void
    {
        $p=Product::create(['sku'=>'CODE-EDIT','name'=>'Website','source_type'=>'manual','is_active'=>true]);
        $q=Product::create(['sku'=>'CODE-OTHER','name'=>'Other','source_type'=>'manual','is_active'=>true]);
        $url='/products/'.$p->id.'/material-info';
        $user=$this->actor(['products.operate']);
        $this->actingAs($user)->putJson($url,['material_code'=>'MATRIX-A','material_name'=>'Original name','factory_stock_approved'=>true])->assertForbidden();
        $this->putJson($url,['material_code'=>'MATRIX-A','material_name'=>'Original name'])->assertOk();
        $this->assertDatabaseHas('product_material_versions',['code_key'=>'MATRIX-A','product_id'=>$p->id,'factory_stock_approved'=>false]);
        $this->putJson('/products/'.$q->id.'/material-info',['material_code'=>'MATRIX-A','material_name'=>'Original name'])->assertConflict();
        $this->putJson($url,['material_code'=>'MATRIX-A','material_name'=>'Changed original'])->assertUnprocessable();
        $this->putJson($url,['material_name'=>'Existing display'])->assertOk();
        $this->actingAs($this->actor(['products.operate','inventory.operate']))->putJson($url,['material_code'=>'MATRIX-A','material_name'=>'Original name','factory_stock_approved'=>true,'binding_evidence'=>'核实'])->assertOk();
        $this->actingAs($user)->putJson($url,['material_code'=>'MATRIX-A','material_name'=>'Original name','binding_evidence'=>'短'])->assertOk();
        $this->putJson($url,['material_code'=>'MATRIX-A','material_name'=>'Original name','factory_stock_approved'=>false])->assertForbidden();
        $this->assertDatabaseHas('product_material_versions',['code_key'=>'MATRIX-A','product_id'=>$p->id,'material_name'=>'Original name','factory_stock_approved'=>true]);
        $this->assertDatabaseHas('products',['id'=>$p->id,'material_full_name'=>'Existing display']);
        $this->assertDatabaseCount('warehouse_inventory',0);
    }

    public function test_explicit_matrix_edit_saves_display_name_and_corrects_bound_code_without_rewriting_source_stock(): void
    {
        $p=Product::create(['sku'=>'EDIT-SKU','name'=>'Product','source_type'=>'manual','is_active'=>true,'material_full_name'=>'Old display']);
        $q=Product::create(['sku'=>'OTHER-EDIT','name'=>'Other','source_type'=>'manual','is_active'=>true]);
        $factory=Warehouse::query()->where('code','FACTORY')->firstOrFail();
        $old=ProductMaterialVersion::create(['product_id'=>$p->id,'code_key'=>'OLD-CODE','material_code'=>'OLD-CODE','material_name'=>'Original raw A','factory_stock_approved'=>true,'factory_physical_qty'=>31]);
        $target=ProductMaterialVersion::create(['code_key'=>'NEW-CODE','material_code'=>'NEW-CODE','material_name'=>'Original raw B','factory_stock_approved'=>false,'factory_physical_qty'=>19]);
        ProductMaterialVersion::create(['product_id'=>$q->id,'code_key'=>'OTHER-CODE','material_code'=>'OTHER-CODE','material_name'=>'Other raw','factory_stock_approved'=>false]);
        $p->forceFill(['selected_material_code_key'=>'OLD-CODE'])->save();
        WarehouseInventory::create(['warehouse_id'=>$factory->id,'product_id'=>$p->id,'quantity_on_hand'=>31,'quantity_reserved'=>2])->forceFill(['factory_native_status'=>'verified'])->save();
        $url='/products/'.$p->id.'/material-info';
        $payload=['manual_material_edit'=>true,'material_id'=>$old->id,'expected_material_code'=>'OLD-CODE','expected_display_name'=>'Old display',
            'material_code'=>'OLD-CODE','material_name'=>'New display'];
        $this->actingAs($this->actor(['products.view']))->putJson($url,$payload)->assertForbidden();
        $this->actingAs($this->actor(['products.operate']))->putJson($url,$payload)->assertOk()->assertJsonPath('material_name','New display');
        $this->assertDatabaseHas('products',['id'=>$p->id,'material_full_name'=>'New display','material_name_manual_override'=>true]);
        $this->assertDatabaseHas('product_material_versions',['id'=>$old->id,'material_code'=>'OLD-CODE','material_name'=>'Original raw A','factory_stock_approved'=>true,'factory_physical_qty'=>31]);
        $this->assertDatabaseHas('warehouse_inventory',['product_id'=>$p->id,'quantity_on_hand'=>31,'quantity_reserved'=>2,'factory_native_status'=>'verified']);
        $this->putJson($url,$payload)->assertConflict(); // stale display
        $payload['expected_display_name']='New display';
        $payload['material_code']='NEW-CODE';
        $payload['material_name']='Correct display';
        $this->putJson($url,$payload)->assertForbidden(); // independent stock permission
        $this->actingAs($this->actor(['products.operate','inventory.operate']));
        $this->putJson($url,array_replace($payload,['material_code'=>'OTHER-CODE']))->assertConflict();
        $this->putJson($url,array_replace($payload,['factory_stock_approved'=>true]))->assertUnprocessable();
        $this->assertDatabaseHas('product_material_versions',['id'=>$old->id,'product_id'=>$p->id,'factory_stock_approved'=>true]);
        $this->putJson($url,$payload)->assertOk()->assertJsonPath('material.id',$target->id)->assertJsonPath('factory_availability_held',true);
        $this->assertDatabaseHas('products',['id'=>$p->id,'selected_material_code_key'=>'NEW-CODE','material_full_name'=>'Correct display']);
        $this->assertDatabaseHas('product_material_versions',['id'=>$old->id,'product_id'=>null,'material_code'=>'OLD-CODE','material_name'=>'Original raw A',
            'binding_source'=>'manual_excluded','factory_stock_approved'=>false,'factory_physical_qty'=>31]);
        $this->assertDatabaseHas('product_material_versions',['id'=>$target->id,'product_id'=>$p->id,'material_name'=>'Original raw B',
            'factory_stock_approved'=>false,'factory_physical_qty'=>19]);
        $this->assertDatabaseHas('warehouse_inventory',['product_id'=>$p->id,'quantity_on_hand'=>31,'quantity_reserved'=>2,'factory_native_status'=>'held']);
        $this->assertSame(1,$p->materialVersions()->count());
        $this->putJson($url,array_replace($payload,['expected_display_name'=>'Correct display']))->assertConflict(); // stale binding
    }

    public function test_explicit_matrix_edit_allows_unapproved_code_replacement_and_preserves_multiple_independent_versions(): void
    {
        $p=Product::create(['sku'=>'EDIT-MULTI','name'=>'Product','source_type'=>'manual','is_active'=>true,'material_full_name'=>'Old display']);
        $old=ProductMaterialVersion::create(['product_id'=>$p->id,'code_key'=>'OLD-MULTI','material_code'=>'OLD-MULTI','material_name'=>'Raw old','factory_stock_approved'=>false]);
        $other=ProductMaterialVersion::create(['product_id'=>$p->id,'code_key'=>'KEEP-MULTI','material_code'=>'KEEP-MULTI','material_name'=>'Raw other','factory_stock_approved'=>false]);
        $url='/products/'.$p->id.'/material-info';
        $payload=['manual_material_edit'=>true,'material_id'=>$old->id,'expected_material_code'=>'OLD-MULTI','expected_display_name'=>'Old display',
            'material_code'=>'NEW-MULTI','material_name'=>'Corrected name'];
        $this->actingAs($this->actor(['products.operate']))->putJson($url,$payload)->assertOk()->assertJsonPath('factory_availability_held',false);
        $this->assertDatabaseHas('product_material_versions',['id'=>$old->id,'product_id'=>null,'material_name'=>'Raw old']);
        $this->assertDatabaseHas('product_material_versions',['id'=>$other->id,'product_id'=>$p->id,'material_name'=>'Raw other']);
        $this->assertDatabaseHas('product_material_versions',['code_key'=>'NEW-MULTI','product_id'=>$p->id,'material_name'=>'Corrected name','factory_stock_approved'=>false]);
        $this->assertDatabaseHas('products',['id'=>$p->id,'material_full_name'=>'Corrected name']);
        $this->assertSame(2,$p->materialVersions()->count());
        $this->assertDatabaseCount('warehouse_inventory',0);
    }

    public function test_incomplete_totals_fail_before_any_snapshot_or_stock_write(): void
    {
        $path=$this->fixture([['BAD','Incomplete',1,0]],2);
        try {
            $this->actingAs($this->actor(['inventory.operate']))
                ->nativePost(['file'=>$this->upload($path),'stock_count_at'=>now()->toDateString()],['Accept'=>'application/json'])->assertUnprocessable();
            $this->assertDatabaseCount('factory_material_snapshots',0);
            $this->assertDatabaseCount('product_material_versions',0);
        } finally {@unlink($path);}
    }

    public function test_material_name_prefix_auto_matching_preserves_full_suffix_and_stock_scope(): void
    {
        $p=Product::create(['sku'=>'SG02','name'=>'SG02','source_type'=>'manual','product_type'=>'simple','is_active'=>true]);
        $q=Product::create(['sku'=>'VA617A-PINK','name'=>'Pink','source_type'=>'manual','product_type'=>'simple','is_active'=>true]);
        $inactive=Product::create(['sku'=>'OLD99','name'=>'Old','source_type'=>'manual','product_type'=>'simple','is_active'=>false]);
        $actor=$this->actor(['products.operate','inventory.operate']);
        $path=$this->fixture([['SG-CODE','SG02可可新版美国',25,0],['PINK','va617a-pink 粉色',9,0],['SUFFIX','SG02B不同版本',8,0],['OLD','OLD99历史商品',3,0],['COMBO','SG02+VA617A组合',4,0]]);
        try {
            $this->actingAs($actor)->nativePost(['file'=>$this->upload($path),'stock_count_at'=>now()->toDateString()],['Accept'=>'application/json'])
                ->assertOk()->assertJsonPath('name_auto_linked',2)->assertJsonPath('linked',2)->assertJsonPath('applied_products',0);
            $this->assertDatabaseHas('product_material_versions',['code_key'=>'SG-CODE','product_id'=>$p->id,'binding_source'=>'material_name_sku_exact','factory_stock_approved'=>false]);
            $this->assertDatabaseHas('product_material_versions',['code_key'=>'PINK','product_id'=>$q->id]);
            foreach(['SUFFIX','OLD','COMBO'] as $key) $this->assertDatabaseHas('product_material_versions',['code_key'=>$key,'product_id'=>null]);
            ProductMaterialVersion::create(['code_key'=>'NEW-SG','material_code'=>'NEW-SG','material_name'=>'sg02 新包装','factory_physical_qty'=>500]);
            $this->actingAs($this->actor(['products.view']))->postJson('/products/skus/auto-match')->assertForbidden();
            $this->actingAs($actor)->postJson('/products/skus/auto-match')->assertOk()->assertJsonPath('matched',1)->assertJsonPath('remaining',3);
            $this->assertDatabaseHas('product_material_versions',['code_key'=>'NEW-SG','product_id'=>$p->id,'factory_stock_approved'=>false]);
            $this->postJson('/products/skus/auto-match')->assertOk()->assertJsonPath('matched',0);
            $this->assertDatabaseCount('warehouse_inventory',0);
        } finally {@unlink($path);}
    }

    public function test_retired_00w_products_are_not_in_matrix_or_export_but_history_can_resolve_identity(): void
    {
        $retired=Product::create(['sku'=>'00W01','name'=>'Retired','source_type'=>'woocommerce','is_active'=>false]);
        Product::create(['sku'=>'M1 & 00W64','name'=>'Allowed','source_type'=>'manual','is_active'=>true]);
        $this->withoutVite()->actingAs($this->actor(['products.view']));
        $this->get('/products/skus')->assertOk()->assertInertia(fn($page)=>$page
            ->component('Products/Skus')->where('products.total',1)->where('products.data.0.sku','M1 & 00W64'));
        $this->get('/products/skus?search=00W01')->assertOk()->assertInertia(fn($page)=>$page->where('products.total',0));
        self::assertSame('00W01',Product::findOrFail($retired->id)->sku);
    }

    public function test_sku_matrix_shared_grid_server_page_size_and_sort_are_bounded(): void
    {
        foreach (range(1, 25) as $n) Product::create(['sku'=>sprintf('GRID-%03d',$n),'name'=>'UAT title','source_type'=>'manual','product_type'=>'simple','is_active'=>true]);
        $this->withoutVite()->actingAs($this->actor(['products.view']));
        $this->get('/products/skus?search=GRID-&per_page=20&sort=sku&direction=desc')->assertOk()->assertInertia(fn($page)=>$page
            ->component('Products/Skus')->where('products.total',25)->where('products.per_page',20)
            ->where('products.data.0.sku','GRID-025')->has('products.data',20));
        $this->get('/products/skus?search=GRID-&per_page=1000&sort=invalid')->assertOk()->assertInertia(fn($page)=>$page
            ->where('products.per_page',50)->where('products.data.0.sku','GRID-001'));
    }

    public function test_sku_matrix_filters_actual_master_name_across_pages_without_writes(): void
    {
        foreach(range(1,25) as $n) Product::create(['sku'=>sprintf('A-%02d',$n),'name'=>'Normal','source_type'=>'manual','is_active'=>true,'material_full_name'=>'Existing']);
        $missing=Product::create(['sku'=>'ZZ-MISSING','name'=>'Missing','source_type'=>'manual','is_active'=>true]);
        $wrong=Product::create(['sku'=>'ZZ-WRONG','name'=>'Wrong','source_type'=>'manual','is_active'=>true,'material_full_name'=>'Wrong name']);
        foreach([$missing,$wrong] as $p) ProductMaterialVersion::create(['material_code'=>'CODE-'.$p->id,'code_key'=>'CODE-'.$p->id,'material_name'=>'Raw exact name','product_id'=>$p->id,'binding_source'=>'manual_verified','factory_stock_approved'=>false]);
        $this->withoutVite()->actingAs($this->actor(['products.view']));
        $this->get('/products/skus?per_page=20&name_status=missing')->assertOk()->assertInertia(fn($page)=>$page
            ->where('products.total',1)->where('products.data.0.sku','ZZ-MISSING')->where('products.data.0.material_name',null)
            ->where('products.data.0.source_material_name','Raw exact name'));
        $this->get('/products/skus?name_status=mismatch')->assertOk()->assertInertia(fn($page)=>$page
            ->where('products.total',1)->where('products.data.0.sku','ZZ-WRONG'));
        $this->get('/products/skus?'.http_build_query(['column_filters'=>['material_name'=>'为空','source_material_name'=>'Raw'],'per_page'=>20]))->assertOk()
            ->assertInertia(fn($page)=>$page->where('products.total',1)->where('products.data.0.sku','ZZ-MISSING'));
        $this->get('/products/skus?'.http_build_query(['column_filters'=>['material_name'=>'非空','source_material_name'=>'Raw'],'sort'=>'material_name','direction'=>'desc']))->assertOk()
            ->assertInertia(fn($page)=>$page->where('products.total',1)->where('products.data.0.sku','ZZ-WRONG'));
        $this->assertDatabaseHas('products',['id'=>$missing->id,'material_full_name'=>null]);
        $this->assertDatabaseHas('products',['id'=>$wrong->id,'material_full_name'=>'Wrong name']);
    }

    public function test_manual_unique_version_blocks_rebinding_from_import_and_auto_match(): void
    {
        $p=Product::create(['sku'=>'SELECT123','name'=>'Product','source_type'=>'manual','is_active'=>true,'material_full_name'=>'Old display']);
        $other=Product::create(['sku'=>'OTHER123','name'=>'Other','source_type'=>'manual','is_active'=>true]);
        $factory=Warehouse::query()->where('code','FACTORY')->firstOrFail();
        $a=ProductMaterialVersion::create(['product_id'=>$p->id,'code_key'=>'SEL-A','material_code'=>'SEL-A','material_name'=>'SELECT123 原表 A','factory_stock_approved'=>true,'factory_physical_qty'=>8]);
        $b=ProductMaterialVersion::create(['product_id'=>$p->id,'code_key'=>'SEL-B','material_code'=>'SEL-B','material_name'=>'SELECT123 原表 B','factory_stock_approved'=>true,'factory_physical_qty'=>12]);
        $new=ProductMaterialVersion::create(['code_key'=>'SEL-C','material_code'=>'SEL-C','material_name'=>'SELECT123 新版本','factory_stock_approved'=>false]);
        WarehouseInventory::create(['warehouse_id'=>$factory->id,'product_id'=>$p->id,'quantity_on_hand'=>20,'quantity_reserved'=>2,'factory_native_status'=>'verified']);
        $url='/products/'.$p->id.'/material-version-selection';
        $payload=['material_id'=>$a->id,'expected_ids'=>[$a->id,$b->id]];
        $this->actingAs($this->actor(['products.view']))->putJson($url,$payload)->assertForbidden();
        $this->actingAs($this->actor(['products.operate']))->putJson($url,$payload)->assertForbidden();
        $actor=$this->actor(['products.operate','products.view','inventory.operate']);
        $this->actingAs($actor)->putJson($url,['material_id'=>$new->id,'expected_ids'=>[$a->id,$b->id]])->assertUnprocessable();
        $this->putJson($url,['material_id'=>$a->id,'expected_ids'=>[$a->id,$new->id]])->assertConflict();
        $this->putJson($url,$payload)->assertOk()->assertJsonPath('removed',1)->assertJsonPath('factory_availability_held',true);
        $this->assertDatabaseHas('products',['id'=>$p->id,'selected_material_code_key'=>'SEL-A','material_full_name'=>'SELECT123 原表 A']);
        $this->assertDatabaseHas('product_material_versions',['id'=>$b->id,'product_id'=>null,'binding_source'=>'manual_excluded','factory_stock_approved'=>false,'factory_physical_qty'=>12]);
        $this->assertDatabaseHas('warehouse_inventory',['product_id'=>$p->id,'quantity_on_hand'=>20,'quantity_reserved'=>2,'factory_native_status'=>'held']);
        $this->putJson('/products/'.$p->id.'/material-info',['material_code'=>'SEL-B','material_name'=>'SELECT123 原表 B'])->assertConflict();
        $this->putJson('/products/'.$p->id.'/material-info',['material_name'=>'Manual display name'])->assertOk();
        $this->assertDatabaseHas('products',['id'=>$p->id,'material_full_name'=>'Manual display name','material_name_manual_override'=>true,'selected_material_code_key'=>'SEL-A']);
        $this->postJson('/products/skus/auto-match')->assertOk();
        $this->assertDatabaseHas('product_material_versions',['id'=>$new->id,'product_id'=>null]);
        \App\Modules\Products\Infrastructure\Models\ProductCostSource::create([
            'product_id'=>$p->id,'source_key'=>'SEL-D','unit_cost'=>12,'currency'=>'CNY',
            'status'=>'confirmed','source_type'=>'inventory_cost_book','source_reference'=>'fixture.xlsx',
            'source_fingerprint'=>hash('sha256','select123-d'),'effective_from'=>now()->subDay()->toDateString(),
        ]);
        $path=$this->fixture([['SEL-A','SELECT123 最新原表 A',9,0],['SEL-B','SELECT123 最新原表 B',50,0],['SEL-C','SELECT123 新版本',90,0],['SEL-D','SELECT123 新原表',100,0]]);
        try {
            $this->nativePost(['file'=>$this->upload($path),'stock_count_at'=>now()->subDay()->toDateString()],['Accept'=>'application/json'])->assertOk()->assertJsonPath('applied_products',1);
            $this->assertDatabaseHas('products',['id'=>$p->id,'material_full_name'=>'Manual display name','material_name_manual_override'=>true]);
            $this->assertDatabaseHas('product_material_versions',['id'=>$a->id,'material_name'=>'SELECT123 最新原表 A']);
            $this->assertDatabaseHas('warehouse_inventory',['product_id'=>$p->id,'quantity_on_hand'=>9,'quantity_reserved'=>2,'factory_native_status'=>'verified']);
            $this->assertDatabaseHas('product_material_versions',['id'=>$b->id,'product_id'=>null,'binding_source'=>'manual_excluded','factory_physical_qty'=>50]);
            $this->assertDatabaseHas('product_material_versions',['code_key'=>'SEL-D','product_id'=>null]);
            $this->assertSame(1,$p->materialVersions()->count());
            $this->assertDatabaseCount('factory_material_snapshot_rows',4);
        } finally {unlink($path);}
        $this->putJson('/products/'.$other->id.'/material-info',['material_code'=>'SEL-B','material_name'=>'SELECT123 最新原表 B'])->assertOk();
        $this->assertDatabaseHas('product_material_versions',['id'=>$b->id,'product_id'=>$other->id,'factory_stock_approved'=>false]);
    }

    public function test_unique_version_without_stock_scope_change_needs_only_product_permission(): void
    {
        $p=Product::create(['sku'=>'CHOOSE123','name'=>'Product','source_type'=>'manual','is_active'=>true]);
        $a=ProductMaterialVersion::create(['product_id'=>$p->id,'code_key'=>'CHOOSE-A','material_code'=>'CHOOSE-A','material_name'=>'CHOOSE123 原表 A','factory_stock_approved'=>false]);
        $b=ProductMaterialVersion::create(['product_id'=>$p->id,'code_key'=>'CHOOSE-B','material_code'=>'CHOOSE-B','material_name'=>'CHOOSE123 原表 B','factory_stock_approved'=>false]);
        $this->actingAs($this->actor(['products.operate']))->putJson('/products/'.$p->id.'/material-version-selection',['material_id'=>$b->id,'expected_ids'=>[$a->id,$b->id]])->assertOk()->assertJsonPath('factory_availability_held',false);
        $this->assertDatabaseHas('products',['id'=>$p->id,'selected_material_code_key'=>'CHOOSE-B','material_full_name'=>'CHOOSE123 原表 B']);
        $this->assertDatabaseHas('product_material_versions',['id'=>$a->id,'product_id'=>null,'binding_source'=>'manual_excluded']);
        $this->assertDatabaseCount('warehouse_inventory',0);
    }

    public function test_matrix_visibility_is_global_reversible_and_only_affects_matrix_and_export(): void
    {
        $p=Product::create(['sku'=>'HIDE-A','name'=>'A','source_type'=>'manual','is_active'=>true,'material_full_name'=>null]);
        $q=Product::create(['sku'=>'HIDE-B','name'=>'B','source_type'=>'manual','is_active'=>false]);
        $r=Product::create(['sku'=>'HIDE-C','name'=>'C','source_type'=>'manual','is_active'=>true]);
        $factory=Warehouse::query()->where('code','FACTORY')->firstOrFail();
        WarehouseInventory::create(['warehouse_id'=>$factory->id,'product_id'=>$p->id,'quantity_on_hand'=>31,'quantity_reserved'=>2]);
        $v=ProductMaterialVersion::create(['product_id'=>$p->id,'material_code'=>'HIDE-CODE','code_key'=>'HIDE-CODE','material_name'=>'Original','binding_source'=>'manual_verified','factory_stock_approved'=>true]);
        $url='/products/skus/visibility';
        $payload=['changes'=>[['id'=>$p->id,'hidden'=>true,'expected_hidden'=>false],['id'=>$q->id,'hidden'=>true,'expected_hidden'=>false]]];
        $viewer=$this->actor(['products.view']);
        $operator=$this->actor(['products.view','products.operate']);
        $this->actingAs($viewer)->getJson($url)->assertForbidden();
        $this->putJson($url,$payload)->assertForbidden();
        $this->actingAs($operator)->putJson($url,$payload)->assertOk()->assertJsonPath('updated',2);
        $this->getJson($url)->assertOk()->assertJsonPath('products.0.hidden',true)->assertJsonPath('products.1.hidden',true);
        $this->putJson($url,['changes'=>[['id'=>$p->id,'hidden'=>false,'expected_hidden'=>false],['id'=>$r->id,'hidden'=>true,'expected_hidden'=>false]]])->assertConflict();
        $this->assertDatabaseHas('products',['id'=>$r->id,'sku_matrix_hidden'=>false]);
        $this->actingAs($viewer)->withoutVite()->get('/products/skus?name_status=missing&per_page=20')->assertOk()->assertInertia(fn($page)=>$page->where('products.total',1)->where('products.data.0.sku','HIDE-C')->where('hiddenProductCount',2));
        $this->get('/products/skus?search=HIDE-A')->assertOk()->assertInertia(fn($page)=>$page->where('products.total',0));
        $response=$this->get('/products/skus/export?name_status=missing')->assertOk();
        $path=tempnam(sys_get_temp_dir(),'sku-hidden-');
        try {
            file_put_contents($path,$response->streamedContent());
            $book=(new \PhpOffice\PhpSpreadsheet\Reader\Xlsx())->load($path);
            $matrix=$book->getSheetByName('SKU映射中心');
            self::assertSame(2,$matrix->getHighestDataRow());
            self::assertSame('HIDE-C',$matrix->getCell('B2')->getValue());
            $book->disconnectWorksheets();
        } finally {unlink($path);}
        $this->assertDatabaseHas('products',['id'=>$p->id,'is_active'=>true,'sku_matrix_hidden'=>true,'material_full_name'=>null]);
        $this->assertDatabaseHas('products',['id'=>$q->id,'is_active'=>false,'sku_matrix_hidden'=>true]);
        $this->assertDatabaseHas('warehouse_inventory',['product_id'=>$p->id,'quantity_on_hand'=>31,'quantity_reserved'=>2]);
        $this->assertDatabaseHas('product_material_versions',['id'=>$v->id,'factory_stock_approved'=>true,'material_name'=>'Original']);
        $this->assertSame(3,Product::businessCatalog()->count());
        $this->actingAs($operator)->putJson($url,['changes'=>[['id'=>$p->id,'hidden'=>false,'expected_hidden'=>true]]])->assertOk()->assertJsonPath('updated',1);
        $this->actingAs($viewer)->get('/products/skus?search=HIDE-A')->assertOk()->assertInertia(fn($page)=>$page->where('products.total',1)->where('products.data.0.sku','HIDE-A'));
    }

    public function test_sku_matrix_export_contains_master_and_raw_names_and_literal_skus(): void
    {
        $p=Product::create(['sku'=>'EXPORT-001','name'=>'Website title','source_type'=>'manual','product_type'=>'simple','is_active'=>true]);
        ProductMaterialVersion::create(['material_code'=>'001CODE','code_key'=>'001CODE','material_name'=>'=literal inventory name',
            'product_id'=>$p->id,'binding_source'=>'manual_verified','factory_stock_approved'=>false]);
        $this->actingAs($this->actor(['inventory.view']))->get('/products/skus/export')->assertForbidden();
        $response=$this->actingAs($this->actor(['products.view']))->get('/products/skus/export?search=001CODE&name_status=missing')->assertOk();
        $path=tempnam(sys_get_temp_dir(),'sku-matrix-');
        try {
            file_put_contents($path,$response->streamedContent());
            $book=(new \PhpOffice\PhpSpreadsheet\Reader\Xlsx())->load($path);
            $matrix=$book->getSheetByName('SKU映射中心');
            self::assertSame(['产品图片','ERP SKU','库存表代码','库存表名称','网站 SKU','中国工厂','德国仓','加拿大仓','美西 MorePlus','美东','美世迈仓','别名数量','原表物料名称','名称核对'],$matrix->rangeToArray('A1:N1')[0]);
            self::assertSame('EXPORT-001',$matrix->getCell('B2')->getValue());
            self::assertSame('001CODE',$matrix->getCell('C2')->getValue());
            self::assertSame('=literal inventory name',$matrix->getCell('M2')->getValue());
            self::assertSame('s',$matrix->getCell('M2')->getDataType());
            self::assertSame('缺少名称',$matrix->getCell('N2')->getValue());
            self::assertNotNull($book->getSheetByName('批量维护'));
            $book->disconnectWorksheets();
        } finally {@unlink($path);}
    }

    public function test_batch_mapping_is_atomic_and_respects_both_permission_boundaries(): void
    {
        $p=Product::create(['sku'=>'BATCH-A','name'=>'A','source_type'=>'manual','product_type'=>'simple','is_active'=>true]);
        $q=Product::create(['sku'=>'BATCH-B','name'=>'B','source_type'=>'manual','product_type'=>'simple','is_active'=>true]);
        $evidence='Confirmed unique physical product identity from source inventory record.';
        $valid=['物料','BATCH-A','0001CODE','Original full name','','',$evidence,'是','否'];
        $conflicting=['物料','BATCH-B','0001code','Wrong owner','','',$evidence,'是','否'];
        $path=$this->mappingFixture([$valid,$conflicting]);
        try {
            $this->actingAs($this->actor(['products.view']))->post('/products/skus/batch',['file'=>$this->upload($path)],['Accept'=>'application/json'])->assertForbidden();
            $this->actingAs($this->actor(['products.operate']))->post('/products/skus/batch',['file'=>$this->upload($path)],['Accept'=>'application/json'])->assertUnprocessable();
            $this->assertDatabaseCount('product_material_versions',0);
        } finally {@unlink($path);}
        $path=$this->mappingFixture([$valid,['仓库','BATCH-A','','','DE','REAL-A',$evidence,'是','']]);
        try {
            $this->post('/products/skus/batch',['file'=>$this->upload($path)],['Accept'=>'application/json'])->assertOk()->assertJsonPath('updated',2);
            $this->assertDatabaseHas('product_material_versions',['product_id'=>$p->id,'code_key'=>'0001CODE','factory_stock_approved'=>false]);
            $this->assertDatabaseHas('product_warehouse_skus',['product_id'=>$p->id,'sku'=>'REAL-A']);
        } finally {@unlink($path);}
        $valid[8]='是';$path=$this->mappingFixture([$valid]);
        try {
            $this->post('/products/skus/batch',['file'=>$this->upload($path)],['Accept'=>'application/json'])->assertForbidden();
            $this->assertDatabaseHas('product_material_versions',['product_id'=>$p->id,'code_key'=>'0001CODE','factory_stock_approved'=>false]);
        } finally {@unlink($path);}
    }

    private function mappingFixture(array $rows): string
    {
        $book=new Spreadsheet();
        $sheet=$book->getActiveSheet();$sheet->setTitle('批量维护');
        $sheet->fromArray(['类型','ERP SKU','库存表代码','库存表名称','仓库代码','仓库 SKU','核实依据','确认同一商品','工厂库存范围已核实']);
        foreach($rows as $i=>$row) foreach($row as $j=>$v)
            $sheet->setCellValueExplicit([$j+1,$i+2],$v,\PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        $path=tempnam(sys_get_temp_dir(),'sku-batch-');
        (new Xlsx($book))->save($path);$book->disconnectWorksheets();
        return $path;
    }

    public function test_preview_is_read_only_and_confirmation_rejects_changed_state_and_mode(): void
    {
        $factory=Warehouse::query()->where('code','FACTORY')->firstOrFail();
        $p=Product::create(['sku'=>'DIFF-A','name'=>'Title','source_type'=>'manual','product_type'=>'simple','is_active'=>true,'material_full_name'=>'Old name']);
        ProductMaterialVersion::create(['material_code'=>'DIFF-CODE','code_key'=>'DIFF-CODE','material_name'=>'Old name',
            'product_id'=>$p->id,'binding_source'=>'manual_verified','factory_stock_approved'=>true,'factory_physical_qty'=>12]);
        $stock=WarehouseInventory::create(['warehouse_id'=>$factory->id,'product_id'=>$p->id,'quantity_on_hand'=>12,'quantity_reserved'=>2]);
        $this->actingAs($this->actor(['inventory.operate','products.operate']));
        $path=$this->fixture([['DIFF-CODE','New full name',0,0]]);
        try {
            $payload=fn()=>['file'=>$this->upload($path),'stock_count_at'=>now()->toDateString(),'sync_mode'=>'full'];
            $this->post('/inventory/sync/factory-native',$payload(),['Accept'=>'application/json'])->assertUnprocessable();
            $preview=$this->post('/inventory/sync/factory-native/preview',$payload(),['Accept'=>'application/json'])->assertOk();
            $diff=collect($preview->json('changes'));
            self::assertTrue($diff->contains(fn($r)=>$r['field']==='库存名称'&&$r['before']==='Old name'&&$r['after']==='New full name'));
            self::assertTrue($diff->contains(fn($r)=>$r['field']==='工厂库存'&&$r['before']===12&&$r['after']===0&&$r['status']==='zeroed'));
            $this->assertDatabaseCount('factory_material_snapshots',0);
            $this->assertDatabaseHas('warehouse_inventory',['id'=>$stock->id,'quantity_on_hand'=>12,'quantity_reserved'=>2]);
            $token=$preview->json('preview_token');
            $this->post('/inventory/sync/factory-native',[...$payload(),'sync_mode'=>'partial','preview_token'=>$token],['Accept'=>'application/json'])->assertConflict();
            $stock->update(['quantity_on_hand'=>15]);
            $this->post('/inventory/sync/factory-native',[...$payload(),'preview_token'=>$token],['Accept'=>'application/json'])->assertConflict();
            $this->assertDatabaseCount('factory_material_snapshots',0);
            $fresh=$this->post('/inventory/sync/factory-native/preview',$payload(),['Accept'=>'application/json'])->assertOk();
            $done=$this->post('/inventory/sync/factory-native',[...$payload(),'preview_token'=>$fresh->json('preview_token')],['Accept'=>'application/json'])->assertOk();
            self::assertSame($fresh->json('changes'),$done->json('changes'));
            $this->assertDatabaseHas('warehouse_inventory',['id'=>$stock->id,'quantity_on_hand'=>0,'quantity_reserved'=>2]);
            $this->assertDatabaseHas('products',['id'=>$p->id,'material_full_name'=>'New full name']);
        } finally {@unlink($path);}
    }

    public function test_partial_preserves_absent_verified_sku_while_full_previews_hold(): void
    {
        $factory=Warehouse::query()->where('code','FACTORY')->firstOrFail();
        $a=Product::create(['sku'=>'PART-A','name'=>'A','source_type'=>'manual','product_type'=>'simple','is_active'=>true]);
        $b=Product::create(['sku'=>'PART-B','name'=>'B','source_type'=>'manual','product_type'=>'simple','is_active'=>true]);
        foreach([[$a,'CODE-A'],[$b,'CODE-B']] as [$p,$code]){
            ProductMaterialVersion::create(['material_code'=>$code,'code_key'=>$code,'material_name'=>$code,'product_id'=>$p->id,'factory_stock_approved'=>true,'factory_physical_qty'=>20]);
            $inv=WarehouseInventory::create(['warehouse_id'=>$factory->id,'product_id'=>$p->id,'quantity_on_hand'=>20,'quantity_reserved'=>0]);
            $inv->forceFill(['factory_native_status'=>'verified'])->save();
        }
        $this->actingAs($this->actor(['inventory.operate']));
        $path=$this->fixture([['CODE-A','CODE-A',9,0]]);
        try{
            $payload=fn()=>['file'=>$this->upload($path),'stock_count_at'=>now()->toDateString()];
            $full=$this->post('/inventory/sync/factory-native/preview',[...$payload(),'sync_mode'=>'full'],['Accept'=>'application/json'])->assertOk()->assertJsonPath('availability_held_products',1);
            self::assertTrue(collect($full->json('changes'))->contains(fn($r)=>$r['sku']==='PART-B'&&$r['after']==='held'));
            $partial=$this->post('/inventory/sync/factory-native/preview',[...$payload(),'sync_mode'=>'partial'],['Accept'=>'application/json'])->assertOk()->assertJsonPath('availability_held_products',0);
            self::assertFalse(collect($partial->json('changes'))->contains(fn($r)=>$r['sku']==='PART-B'));
            $this->post('/inventory/sync/factory-native',[...$payload(),'sync_mode'=>'partial','preview_token'=>$partial->json('preview_token')],['Accept'=>'application/json'])->assertOk();
            $this->assertDatabaseHas('warehouse_inventory',['warehouse_id'=>$factory->id,'product_id'=>$a->id,'quantity_on_hand'=>9]);
            $this->assertDatabaseHas('warehouse_inventory',['warehouse_id'=>$factory->id,'product_id'=>$b->id,'quantity_on_hand'=>20,'factory_native_status'=>'verified']);
        }finally{@unlink($path);}
    }

    public function test_matching_stock_imports_while_name_and_warehouse_identity_conflicts_are_skipped(): void
    {
        config(['warehouse_final_sku.require_verified_mapping'=>true]);
        $factory=Warehouse::query()->where('code','FACTORY')->firstOrFail();
        $other=Warehouse::query()->where('code','007')->firstOrFail();
        $products=[];
        foreach (['TEST101','TEST102','TEST103'] as $sku) {
            $p=Product::create(['sku'=>$sku,'name'=>$sku,'source_type'=>'manual','product_type'=>'simple','is_active'=>true,'material_full_name'=>$sku.' 原名称']);
            $products[$sku]=$p;
            ProductMaterialVersion::create(['material_code'=>'MAT-'.$sku,'code_key'=>'MAT-'.$sku,'material_name'=>$sku.' 原名称','product_id'=>$p->id,'binding_source'=>'manual_verified','factory_stock_approved'=>true,'factory_physical_qty'=>20]);
            $stock=WarehouseInventory::create(['warehouse_id'=>$factory->id,'product_id'=>$p->id,'quantity_on_hand'=>20,'quantity_reserved'=>2]);
            $stock->forceFill(['factory_native_status'=>'verified'])->save();
        }
        \App\Modules\Products\Infrastructure\Models\ProductWarehouseSku::create(['product_id'=>$products['TEST103']->id,'warehouse_id'=>$factory->id,'sku'=>'TEST103-OTHER','is_active'=>true,'verified_at'=>now()]);
        WarehouseInventory::create(['warehouse_id'=>$other->id,'product_id'=>$products['TEST101']->id,'quantity_on_hand'=>33,'quantity_reserved'=>0]);
        $path=$this->fixture([['MAT-TEST101','TEST101 新名称',7,100],['MAT-TEST102','TEST104 错误型号',500,0],['MAT-TEST103','TEST103 新名称',800,0],['UNKNOWN','TEST999 未匹配',900,0]]);
        try {
            $this->actingAs($this->actor(['inventory.operate','products.operate']));
            $payload=['file'=>$this->upload($path),'stock_count_at'=>now()->toDateString(),'sync_mode'=>'partial'];
            $preview=$this->post('/inventory/sync/factory-native/preview',$payload,['Accept'=>'application/json'])->assertOk()
                ->assertJsonPath('applied_products',1)->assertJsonPath('identity_skipped_products',2);
            $this->assertDatabaseCount('factory_material_snapshots',0);
            $diff=collect($preview->json('changes'));
            self::assertTrue($diff->contains(fn($r)=>$r['sku']==='TEST102' && $r['status']==='blocked' && str_contains($r['note'],'TEST104')));
            self::assertTrue($diff->contains(fn($r)=>$r['sku']==='TEST103' && $r['status']==='blocked' && str_contains($r['note'],'SKU 映射')));
            $done=$this->post('/inventory/sync/factory-native',[...$payload,'preview_token'=>$preview->json('preview_token')],['Accept'=>'application/json'])->assertOk()
                ->assertJsonPath('applied_products',1)->assertJsonPath('identity_skipped_products',2);
            self::assertSame($preview->json('changes'),$done->json('changes'));
            $this->assertDatabaseHas('warehouse_inventory',['warehouse_id'=>$factory->id,'product_id'=>$products['TEST101']->id,'quantity_on_hand'=>7,'quantity_reserved'=>2]);
            foreach (['TEST102','TEST103'] as $sku) {
                $this->assertDatabaseHas('warehouse_inventory',['warehouse_id'=>$factory->id,'product_id'=>$products[$sku]->id,'quantity_on_hand'=>20,'quantity_reserved'=>2,'factory_native_status'=>'verified']);
                $this->assertDatabaseHas('products',['id'=>$products[$sku]->id,'material_full_name'=>$sku.' 原名称']);
            }
            $this->assertDatabaseHas('product_material_versions',['material_code'=>'MAT-TEST102','material_name'=>'TEST102 原名称','factory_physical_qty'=>20]);
            $this->assertDatabaseHas('factory_material_snapshot_rows',['material_code'=>'MAT-TEST102','material_name'=>'TEST104 错误型号','factory_qty'=>500,'product_id'=>null,'stock_approved'=>false]);
            $this->assertDatabaseHas('warehouse_inventory',['warehouse_id'=>$other->id,'product_id'=>$products['TEST101']->id,'quantity_on_hand'=>33]);
        } finally {@unlink($path);}
    }

    private function nativePost(array $payload,array $headers=[]): \Illuminate\Testing\TestResponse
    {
        $payload['sync_mode']??='full';
        $preview=$this->post('/inventory/sync/factory-native/preview',$payload,$headers);
        if ($preview->status()!==200 || $preview->json('duplicate')) return $preview;
        $payload['preview_token']=$preview->json('preview_token');
        return $this->post('/inventory/sync/factory-native',$payload,$headers);
    }

    private function fixture(array $rows, ?int $factoryTotal=null): string
    {
        $book=new Spreadsheet();
        $sheet=$book->getActiveSheet();$sheet->setTitle('谦禾库存明细');
        $sheet->setCellValue('B1','谦禾库存');
        $sheet->setCellValue('A2','Total');
        $sheet->setCellValue('C2',$factoryTotal??array_sum(array_column($rows,2)));
        $sheet->setCellValue('X2',array_sum(array_column($rows,3)));
        foreach(['A3'=>'物料代码(旧系统）','B3'=>'物料名称','C3'=>'成品库存汇总','X3'=>'B站-007成品仓','D3'=>'FBA库存','J3'=>'未生产订单'] as $cell=>$value) $sheet->setCellValue($cell,$value);
        foreach($rows as $i=>$row) {
            $n=$i+4;
            $sheet->setCellValue('A'.$n,$row[0]);$sheet->setCellValue('B'.$n,$row[1]);$sheet->setCellValue('C'.$n,$row[2]);$sheet->setCellValue('X'.$n,$row[3]);
            $sheet->setCellValue('D'.$n,999);$sheet->setCellValue('J'.$n,999);
        }
        $book->createSheet()->setTitle('未生产订单')->setCellValue('A1','9999');
        $path=tempnam(sys_get_temp_dir(),'factory-native-');
        (new Xlsx($book))->save($path);$book->disconnectWorksheets();
        return $path;
    }

    private function upload(string $path): UploadedFile
    {
        return new UploadedFile($path,'factory.xlsx','application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',null,true);
    }

    private function actor(array $keys): User
    {
        $user=User::factory()->create(['is_active'=>true]);
        $role=Role::create(['key'=>'factory-native-'.uniqid(),'label'=>'Factory Native']);
        foreach($keys as $key) $role->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['key'=>$key],['label'=>$key])->id]);
        $user->roles()->attach($role);return $user;
    }
}
