<?php

namespace Tests\Feature\Identity;

use App\Models\User;
use App\Modules\Identity\Application\ExmailAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class ExmailAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_grant_and_revoke_are_enforced_on_both_page_and_data(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['is_active' => true]);
        $staff = User::factory()->create(['is_active' => true]);
        Gate::define('system.permissions.manage', fn (User $user) => $user->is($admin));

        $this->actingAs($staff)->get('/exmail/settings')->assertForbidden();
        $this->get('/exmail/vita')->assertForbidden();
        $this->getJson('/exmail/vita/data')->assertForbidden();
        $this->postJson('/exmail/settings/bindings', ['user_id' => $staff->id, 'entry' => 'vita'])->assertForbidden();

        $this->actingAs($admin)->post('/exmail/settings/bindings', ['user_id' => $staff->id, 'entry' => 'vita'])->assertRedirect('/exmail/settings');
        $this->post('/exmail/settings/bindings', ['user_id' => $staff->id, 'entry' => 'vita'])->assertRedirect('/exmail/settings');
        $this->assertDatabaseCount('exmail_staff_bindings', 1);
        $this->actingAs($staff)->get('/exmail/vita')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('source', 'support'));
        $this->getJson('/exmail/vita/data')->assertStatus(503)->assertHeader('Cache-Control', 'no-store, private');
        $this->get('/exmail/support')->assertForbidden();
        $this->getJson('/exmail/greta/data')->assertForbidden();

        $this->actingAs($admin)->post('/exmail/settings/bindings', ['user_id' => $staff->id, 'entry' => 'greta', 'previous_entry' => 'vita'])->assertRedirect('/exmail/settings');
        $this->assertDatabaseCount('exmail_staff_bindings', 1);
        $this->assertSame('support', app(ExmailAccess::class)->sourceFor($staff, 'greta'));
        $this->actingAs($staff)->get('/exmail/vita')->assertForbidden();
        $this->getJson('/exmail/greta/data')->assertStatus(503);
        $this->actingAs($admin)->delete('/exmail/settings/bindings/'.$staff->id.'/greta')->assertStatus(303);
        $this->actingAs($staff)->getJson('/exmail/greta/data')->assertForbidden();
    }

    public function test_unknown_entries_and_inactive_workers_cannot_be_bound(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $disabled = User::factory()->create(['is_active' => false]);
        Gate::define('system.permissions.manage', fn (User $user) => $user->is($admin));
        $this->actingAs($admin)->postJson('/exmail/settings/bindings', ['user_id' => $disabled->id, 'entry' => 'vita'])->assertUnprocessable();
        $this->postJson('/exmail/settings/bindings', ['user_id' => $admin->id, 'entry' => 'unknown'])->assertUnprocessable();
        $this->getJson('/exmail/unknown/data')->assertNotFound();
        $this->assertSame(0, DB::table('exmail_staff_bindings')->count());
    }
}
