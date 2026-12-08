<?php

namespace Tests\Feature\Inventory;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\Permission;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Products\Infrastructure\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class IndependentRestockIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private function employee(array $permissions): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $role = Role::create(['key' => 'restock-test-'.$user->id, 'label' => 'Restock test']);
        foreach ($permissions as $key) {
            $permission = Permission::firstOrCreate(['key' => $key], ['label' => $key]);
            $role->permissions()->attach($permission);
        }
        $user->roles()->attach($role);
        return $user;
    }

    private function readWorkbook(string $url, string $filename): \PhpOffice\PhpSpreadsheet\Spreadsheet
    {
        $response = $this->get($url)->assertOk()->assertDownload($filename);
        $path = tempnam(sys_get_temp_dir(), 'restock-http-');
        try {
            file_put_contents($path, $response->streamedContent());
            return \PhpOffice\PhpSpreadsheet\IOFactory::load($path);
        } finally {
            unlink($path);
        }
    }

    public function test_real_rbac_audit_and_two_versions(): void
    {
        self::assertSame('sqlite', DB::getDriverName());
        self::assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->withoutVite();
        $warehouse = Warehouse::create(['slug' => 'restock-integration', 'code' => 'RTEST', 'name' => 'Test warehouse', 'country_code' => 'US', 'address_line1' => '123 Test Street', 'city' => 'Test City']);
        $product = Product::create(['sku' => 'RTEST-1', 'name' => 'Test product', 'is_active' => true]);
        DB::table('product_warehouse_skus')->insert(['product_id'=>$product->id,'warehouse_id'=>$warehouse->id,'sku'=>'VERIFIED-PL-SKU','is_active'=>true,'verified_at'=>now()]);
        DB::table('product_material_versions')->insert(['product_id'=>$product->id,'material_code'=>'VERIFIED-FACTORY-CODE','code_key'=>'VERIFIED-FACTORY-CODE','material_name'=>'Verified material description','factory_stock_approved'=>true,'verified_at'=>now()]);
        $url = '/logistics/independent-restock';
        $input = ['reference' => 'RTEST-VERSIONS', 'warehouse_id' => $warehouse->id, 'transport_mode' => 'sea',
            'lines' => [['product_id' => $product->id, 'requested_qty' => 13, 'units_per_carton' => 12, 'rounding' => 'up']], 'cartons' => []];
        $this->actingAs($this->employee([]))->getJson($url)->assertForbidden();
        $this->actingAs($this->employee(['logistics.view']))->getJson($url)->assertOk();
        $this->postJson($url, $input)->assertForbidden();
        $operator = $this->employee(['logistics.view', 'logistics.operate']);
        $this->actingAs($operator)->get($url)->assertOk();
        $id = $this->postJson($url, $input)->assertCreated()->json('id');
        $this->assertDatabaseCount('independent_restock_versions', 0);
        $this->get($url.'/'.$id.'/versions/1/download')->assertNotFound();
        $input['revision'] = 0;
        $input['action'] = 'arrange';
        $this->putJson($url.'/'.$id, $input)->assertOk();
        $this->assertDatabaseHas('audit_records', ['entity_type' => 'independent_restock_order', 'entity_id' => (string) $id, 'actor_id' => $operator->id, 'action' => 'inventory.independent_restock.arrange']);
        $v1 = DB::table('independent_restock_versions')->where('order_id', $id)->where('version', 1)->value('payload');
        self::assertSame(24, json_decode($v1, true)['lines'][0]['actual_qty']);
        $input['revision'] = 1;
        $input['action'] = 'finalize';
        $input['lines'][0]['actual_qty'] = 13;
        $input['cartons'] = [['carton_no' => 1, 'lines' => [['product_id' => $product->id, 'qty' => 13]]]];
        $this->putJson($url.'/'.$id, $input)->assertOk();
        self::assertSame($v1, DB::table('independent_restock_versions')->where('order_id', $id)->where('version', 1)->value('payload'));
        $this->getJson($url.'/'.$id)->assertOk()->assertJsonPath('versions.1.payload.lines.0.actual_qty', 13);
        $this->assertDatabaseHas('audit_records', ['entity_type' => 'independent_restock_order', 'entity_id' => (string) $id, 'actor_id' => $operator->id, 'action' => 'inventory.independent_restock.finalize']);
        $this->assertDatabaseCount('warehouse_inventory', 0);
        $v1Url = $url.'/'.$id.'/versions/1/download';
        $v2Url = $url.'/'.$id.'/versions/2/download';
        $this->actingAs($this->employee([]))->get($v1Url)->assertForbidden();
        $reader = $this->employee(['logistics.view']);
        $this->actingAs($reader)->get($url.'/'.$id.'/versions/3/download')->assertNotFound();
        $product->update(['name'=>'Changed after version freeze']);
        DB::table('product_material_versions')->where('product_id',$product->id)->update(['material_name'=>'Changed after version freeze','material_code'=>'CHANGED']);
        DB::table('product_warehouse_skus')->where('product_id',$product->id)->update(['sku'=>'CHANGED']);
        $v1Workbook = $this->readWorkbook($v1Url, 'restock-'.$id.'-V1-PI-PL.xlsx');
        $v2Workbook = $this->readWorkbook($v2Url, 'restock-'.$id.'-V2-PI-PL.xlsx');
        self::assertSame(24, $v1Workbook->getSheetByName('PI')->getCell('E5')->getValue());
        self::assertSame(13, $v2Workbook->getSheetByName('PI')->getCell('E5')->getValue());
        self::assertSame('Verified material description', $v1Workbook->getSheetByName('PI')->getCell('D5')->getValue());
        self::assertSame('Verified material description', $v2Workbook->getSheetByName('PI')->getCell('D5')->getValue());
        self::assertSame('VERIFIED-FACTORY-CODE',$v1Workbook->getSheetByName('PI')->getCell('C5')->getValue());
        self::assertSame('VERIFIED-PL-SKU',$v1Workbook->getSheetByName('PL-美国仓')->getCell('B5')->getValue());
        self::assertStringContainsString('123 Test Street',$v1Workbook->getSheetByName('PI')->getCell('B8')->getValue());
        self::assertEquals(2, $v1Workbook->getSheetByName('PI')->getCell('G6')->getCalculatedValue());
        self::assertEquals(1, $v2Workbook->getSheetByName('PI')->getCell('G6')->getCalculatedValue());
        $v1Workbook->disconnectWorksheets(); $v2Workbook->disconnectWorksheets();
        $this->assertDatabaseCount('independent_restock_versions', 2);
        $this->assertDatabaseCount('warehouse_inventory', 0);

    }
}
