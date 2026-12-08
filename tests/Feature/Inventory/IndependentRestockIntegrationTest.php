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

    public function test_real_rbac_audit_and_two_versions(): void
    {
        self::assertSame('sqlite', DB::getDriverName());
        self::assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->withoutVite();
        $warehouse = Warehouse::create(['slug' => 'restock-integration', 'code' => 'RTEST', 'name' => 'Test warehouse']);
        $product = Product::create(['sku' => 'RTEST-1', 'name' => 'Test product', 'is_active' => true]);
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
    }
}
