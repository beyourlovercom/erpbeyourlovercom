<?php

namespace Tests\Feature\Identity;

use App\Models\User;
use App\Modules\Customers\Infrastructure\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class DealerAccountMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_legacy_account_keeps_identity_password_and_company_scope(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Transactional DDL fixture uses SQLite; MySQL migration has separate CI gate.');
        }
        $migration = require database_path('migrations/2026_12_11_230000_create_dealer_account_bindings.php');
        $migration->down();
        $u = User::factory()->create(['is_active' => true]);
        $original = $u->getRawOriginal('password');
        $role = DB::table('roles')->where('key', 'chunyi_external')->firstOrFail();
        $u->roles()->attach($role->id);
        $c = Company::create(['name' => '春意', 'owner_id' => $u->id, 'status' => 'prospect']);
        config(['chunyi_workspace.company_id' => $c->id]);
        DB::table('b2b_price_books')->insert(['kind' => 'dealer', 'identity_key' => 'dealer:'.$c->id, 'company_id' => $c->id, 'created_at' => now(), 'updated_at' => now()]);
        $migration->up();
        $this->assertDatabaseHas('roles', ['id' => $role->id, 'key' => 'dealer_external', 'label' => '经销商']);
        $this->assertDatabaseHas('role_user', ['user_id' => $u->id, 'role_id' => $role->id]);
        $this->assertDatabaseHas('dealer_account_bindings', ['user_id' => $u->id, 'company_id' => $c->id, 'landing_key' => 'cy.import']);
        $this->assertSame($original, $u->fresh()->getRawOriginal('password'));
        $this->assertSame($u->email, $u->fresh()->email);
        $this->assertFalse($u->fresh()->hasPermission('orders.view'));
        // Prove destructive rollback blocked while account exists, then clean only test data for RefreshDatabase teardown.
        try {
            $migration->down();
            $this->fail('Rollback should refuse active bindings');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Refuse', $e->getMessage());
        } finally {
            DB::table('dealer_account_bindings')->where('user_id', $u->id)->delete();
            $u->roles()->detach();
        }
    }
}
