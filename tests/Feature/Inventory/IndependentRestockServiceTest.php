<?php

namespace Tests\Feature\Inventory;

use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Inventory\Application\IndependentRestock\RestockService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class IndependentRestockServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::assertSame('sqlite', DB::getDriverName());
        self::assertSame(':memory:', DB::connection()->getDatabaseName());
        Schema::create('users', function (Blueprint $t) { $t->id(); $t->boolean('is_active')->default(true); });
        Schema::create('warehouses', function (Blueprint $t) { $t->id(); $t->string('name')->default('测试仓'); });
        Schema::create('products', function (Blueprint $t) { $t->id(); $t->string('sku')->nullable(); $t->string('name')->default('测试商品'); $t->string('material_full_name')->nullable(); $t->string('lifecycle_status', 32)->nullable(); });
        Schema::create('product_packaging_profiles', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('product_id'); $t->boolean('is_active'); $t->unsignedInteger('units_per_carton')->nullable(); $t->unsignedBigInteger('current_measurement_record_id')->nullable(); $t->string('preset_key')->nullable(); $t->string('custom_method')->nullable(); });
        Schema::create('product_warehouse_skus', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('product_id'); $t->unsignedBigInteger('warehouse_id'); $t->string('sku'); $t->boolean('is_active'); $t->timestamp('verified_at')->nullable(); });
        Schema::create('product_material_versions', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('product_id'); $t->string('material_code'); $t->string('material_name'); $t->boolean('factory_stock_approved'); $t->timestamp('verified_at')->nullable(); });
        Schema::create('packaging_measurement_records', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('product_id'); $t->string('status'); $t->string('packaging_method_key')->nullable(); foreach (['packaging_length_cm','packaging_width_cm','packaging_height_cm','packaged_weight_kg'] as $c) $t->decimal($c, 12, 3)->nullable(); $t->timestamp('measured_at')->nullable(); });
        Schema::create('product_parameter_submissions', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('product_id'); $t->unsignedBigInteger('created_by'); $t->unsignedBigInteger('task_id')->nullable(); $t->string('status'); $t->json('measurements')->nullable(); $t->json('accessories')->nullable(); $t->text('notes')->nullable(); $t->timestamp('submitted_at')->nullable(); $t->timestamp('reviewed_at')->nullable(); $t->timestamps(); });
        (require database_path('migrations/2026_12_07_170000_create_independent_restock_orders.php'))->up();
        (require database_path('migrations/2026_12_10_090000_create_independent_restock_shortfalls.php'))->up();
        (require database_path('migrations/2026_12_10_180000_create_ca_restock_inbounds.php'))->up();
        DB::table('users')->insert(['id' => 1]);
        DB::table('warehouses')->insert(['id' => 1]);
        DB::table('products')->insert(['id' => 1, 'sku' => 'REAL-SKU']);
        DB::table('product_packaging_profiles')->insert(['product_id' => 1, 'is_active' => true, 'units_per_carton' => 12]);
        $this->app->instance(AuditRecorder::class, \Mockery::mock(AuditRecorder::class)->shouldReceive('record')->andReturnNull()->getMock());
    }

    private function actor(): \Illuminate\Contracts\Auth\Authenticatable
    {
        return new class implements \Illuminate\Contracts\Auth\Authenticatable {
            public function getAuthIdentifierName() { return 'id'; }
            public function getAuthIdentifier() { return 1; }
            public function getAuthPasswordName() { return 'password'; }
            public function getAuthPassword() { return ''; }
            public function getRememberToken() { return null; }
            public function setRememberToken($value) {}
            public function getRememberTokenName() { return 'remember_token'; }
        };
    }

    private function input(): array
    {
        return ['reference' => 'R1', 'warehouse_id' => 1, 'transport_mode' => null, 'lines' => [['product_id' => 1, 'sku' => 'FAKE', 'requested_qty' => 13, 'units_per_carton' => 12, 'rounding' => 'up', 'actual_qty' => 999]], 'cartons' => []];
    }

    public function test_http_permissions_and_persistence(): void
    {
        $this->withoutMiddleware(\App\Http\Middleware\HandleInertiaRequests::class);
        $url = '/logistics/independent-restock';
        $this->getJson($url)->assertUnauthorized();
        $user = (new class extends \App\Models\User { public function hasPermission(string $permission): bool { return false; } })->forceFill(['id' => 1, 'is_active' => true])->setRelation('roles', new \Illuminate\Database\Eloquent\Collection());
        \Illuminate\Support\Facades\Gate::define('logistics.view', fn () => true);
        \Illuminate\Support\Facades\Gate::define('logistics.operate', fn () => false);
        $this->actingAs($user)->getJson($url)->assertOk();
        $this->postJson($url, $this->input())->assertForbidden();
        \Illuminate\Support\Facades\Gate::define('logistics.operate', fn () => true);
        $id = $this->postJson($url, $this->input())->assertCreated()->json('id');
        $this->getJson($url.'/'.$id)->assertOk()->assertJsonPath('order.draft_payload.lines.0.sku', 'REAL-SKU');
        $this->putJson($url.'/'.$id, $this->input() + ['revision' => 0, 'action' => 'arrange'])->assertOk();
        $this->putJson($url.'/'.$id, $this->input() + ['revision' => 0, 'action' => 'save'])->assertStatus(409);
    }

    public function test_browser_workspace_and_product_search(): void
    {
        $this->withoutMiddleware(\App\Http\Middleware\HandleInertiaRequests::class);
        $user = (new class extends \App\Models\User { public function hasPermission(string $permission): bool { return true; } })->forceFill(['id' => 1, 'is_active' => true])->setRelation('roles', new \Illuminate\Database\Eloquent\Collection());
        \Illuminate\Support\Facades\Gate::define('logistics.view', fn () => true);
        \Illuminate\Support\Facades\Gate::define('logistics.operate', fn () => true);
        $this->actingAs($user)->withHeaders(['X-Inertia' => 'true'])->get('/logistics/independent-restock')
            ->assertOk()->assertJsonPath('component', 'Inventory/IndependentRestock');
        $this->getJson('/logistics/independent-restock/products?q=REAL')->assertOk()->assertJsonPath('0.sku', 'REAL-SKU')->assertJsonPath('0.units_per_carton', 12)->assertJsonPath('0.restock_warning', null);
        DB::table('products')->where('id', 1)->update(['lifecycle_status' => 'discontinued']);
        $this->getJson('/logistics/independent-restock/products?q=REAL')->assertOk()->assertJsonPath('0.sku', 'REAL-SKU')->assertJsonPath('0.restock_warning', '产品已停售或清仓，请确认人工备货需求。');
    }

    public function test_multi_sku_is_excluded_from_search_and_new_restock_even_with_forged_sku(): void
    {
        $this->withoutMiddleware(\App\Http\Middleware\HandleInertiaRequests::class);
        $u=(new class extends \App\Models\User {public function hasPermission(string $permission):bool{return true;}})->forceFill(['id'=>1,'is_active'=>true])->setRelation('roles',new \Illuminate\Database\Eloquent\Collection());
        \Illuminate\Support\Facades\Gate::define('logistics.view',fn()=>true);\Illuminate\Support\Facades\Gate::define('logistics.operate',fn()=>true);$this->actingAs($u);
        DB::table('products')->insert(['id'=>2,'sku'=>'REAL&OTHER','name'=>'Bundle']);
        $this->getJson('/logistics/independent-restock/products?q=REAL')->assertOk()->assertJsonCount(1)->assertJsonPath('0.sku','REAL-SKU');
        $input=$this->input();$input['lines'][0]['product_id']=2;
        $this->postJson('/logistics/independent-restock',$input)->assertUnprocessable()->assertJsonValidationErrors('lines');
        self::assertSame(0,DB::table('independent_restock_orders')->count());
        $normal=$this->input();$id=$this->postJson('/logistics/independent-restock',$normal)->assertCreated()->json('id');
        DB::table('products')->where('id',1)->update(['sku'=>'REAL&OTHER-2']);
        $this->putJson('/logistics/independent-restock/'.$id,$normal+['revision'=>0,'action'=>'arrange'])->assertUnprocessable()->assertJsonValidationErrors('lines');
        self::assertSame('draft',DB::table('independent_restock_orders')->where('id',$id)->value('status'));
    }

    public function test_preexisting_confirmed_sku_can_reconcile_but_cannot_add_multi_sku(): void
    {
        $service=app(RestockService::class);$actor=$this->actor();$input=$this->input();
        $id=$service->save($input,$actor);$service->save($input+['revision'=>0],$actor,$id,'arrange');
        $v1=DB::table('independent_restock_versions')->where('order_id',$id)->where('version',1)->value('payload');
        DB::table('products')->where('id',1)->update(['sku'=>'REAL&OTHER']);DB::table('products')->insert(['id'=>2,'sku'=>'NEW&COMBO']);
        $extra=$input;$extra['lines'][0]['requested_qty']=36;
        try{$service->save($extra+['revision'=>1],$actor,$id,'revise_v1');self::fail('increased legacy bundle');}catch(ValidationException $e){self::assertArrayHasKey('lines',$e->errors());}
        $extra=$input+['revision'=>1];$extra['cartons']=[['carton_no'=>1,'lines'=>[['product_id'=>2,'qty'=>1]]]];
        try{$service->save($extra,$actor,$id);self::fail('new bundle accepted');}catch(ValidationException $e){self::assertArrayHasKey('lines',$e->errors());}
        $input['revision']=1;$input['cartons']=[['carton_no'=>1,'lines'=>[['product_id'=>1,'qty'=>13]]]];
        $input['reconciliation_token']=app(\App\Modules\Inventory\Application\IndependentRestock\Reconciliation::class)->review($id,$input,$actor)['token'];$input['differences_confirmed']=true;
        $service->save($input,$actor,$id,'finalize');self::assertSame($v1,DB::table('independent_restock_versions')->where('order_id',$id)->where('version',1)->value('payload'));self::assertSame('final',DB::table('independent_restock_orders')->where('id',$id)->value('status'));
    }

    public function test_snapshots_are_immutable_and_final_quantities_are_independent(): void
    {
        $service = app(RestockService::class); $input = $this->input();
        $id = $service->save($input, $this->actor());
        $input['revision'] = 0;
        $service->save($input, $this->actor(), $id, 'arrange');
        $v1 = DB::table('independent_restock_versions')->where('version', 1)->value('payload');
        self::assertSame(24, json_decode($v1, true)['lines'][0]['actual_qty']);
        self::assertSame('REAL-SKU', json_decode($v1, true)['lines'][0]['sku']);
        $input['revision'] = 1; $input['lines'][0]['actual_qty'] = 13;
        $input['cartons'] = [['carton_no' => 1, 'lines' => [['product_id' => 1, 'qty' => 13]]]];
        $actor=$this->actor();
        $input['reconciliation_token']=app(\App\Modules\Inventory\Application\IndependentRestock\Reconciliation::class)->review($id,$input,$actor)['token'];
        $input['differences_confirmed']=true;
        $service->save($input, $actor, $id, 'finalize');
        self::assertSame($v1, DB::table('independent_restock_versions')->where('version', 1)->value('payload'));
        self::assertSame(13, json_decode(DB::table('independent_restock_versions')->where('version', 2)->value('payload'), true)['lines'][0]['actual_qty']);
        self::assertSame('final', DB::table('independent_restock_orders')->value('status'));
        $this->expectException(HttpException::class);
        $service->save($input, $this->actor(), $id);
    }

    public function test_stale_revision_and_invalid_carton_do_not_change_versions(): void
    {
        $service = app(RestockService::class); $input = $this->input();
        $id = $service->save($input, $this->actor()); $input['revision'] = 0;
        $service->save($input, $this->actor(), $id, 'arrange');
        try { $service->save($input, $this->actor(), $id); self::fail('stale edit accepted'); } catch (HttpException $e) { self::assertSame(409, $e->getStatusCode()); }
        $input['revision'] = 1; $input['lines'][0]['actual_qty'] = 13;
        $input['cartons'] = [['carton_no' => 2, 'lines' => [['product_id' => 1, 'qty' => 12]]]];
        try { $service->save($input, $this->actor(), $id, 'finalize'); self::fail('invalid carton numbering accepted'); } catch (ValidationException $e) { self::assertArrayHasKey('cartons', $e->errors()); }
        self::assertSame(1, DB::table('independent_restock_versions')->count());
        self::assertSame(1, DB::table('independent_restock_orders')->value('current_revision'));
    }
}
