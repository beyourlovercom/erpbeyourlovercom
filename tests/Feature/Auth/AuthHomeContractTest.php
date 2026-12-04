<?php

namespace Tests\Feature\Auth;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuthHomeContractTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_receive_the_same_login_component_at_root_and_login(): void
    {
        $this->withoutVite();
        $this->get('/')->assertOk()->assertSee('"component":"Auth\\/Login"', false);
        $this->get('/login')->assertOk()->assertSee('"component":"Auth\\/Login"', false);
    }

    public function test_authenticated_users_are_redirected_from_root_and_login_to_dashboard(): void
    {
        $user = $this->dashboardUser();

        $this->actingAs($user)->get('/')->assertRedirect('/dashboard');
        $this->actingAs($user)->get('/login')->assertRedirect('/dashboard');
    }

    public function test_workspace_resume_preserves_explicit_intended_url_and_current_permissions(): void
    {
        $user=$this->dashboardUser();
        $user->update(['password'=>Hash::make('workspace-test-password')]);
        $permission=Permission::firstOrCreate(['key'=>'orders.view'],['label'=>'Orders']);
        $user->roles()->firstOrFail()->permissions()->attach($permission);
        $url='/ui/preferences/workspace.tabs.v3';
        $this->actingAs($user->fresh())->putJson($url,['value'=>['version'=>3,'userId'=>$user->id,'tabs'=>[['href'=>'/orders','pinned'=>true]],'active'=>'/orders']])->assertOk();
        $this->get('/')->assertRedirect('/orders');
        auth()->logout();
        $this->post('/login',['email'=>$user->email,'password'=>'workspace-test-password'])->assertRedirect('/orders');
        auth()->logout();
        $this->withSession(['url.intended'=>url('/dashboard')])->post('/login',['email'=>$user->email,'password'=>'workspace-test-password'])->assertRedirect('/dashboard');
        auth()->logout();
        $user->roles()->firstOrFail()->permissions()->detach($permission);
        $this->post('/login',['email'=>$user->email,'password'=>'workspace-test-password'])->assertRedirect('/dashboard');
    }

    public function test_login_without_a_dashboard_grant_reaches_the_universal_dashboard(): void
    {
        $this->withoutVite();
        $user = User::factory()->create(['is_active' => true, 'permission_mode' => 'custom']);
        $user->update(['password' => Hash::make('dashboard-contract-test-password')]);
        $this->post('/login', ['email' => $user->email, 'password' => 'dashboard-contract-test-password'])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);
        $this->get('/dashboard')->assertOk();
    }

    public function test_login_is_persistent_without_a_remember_request_parameter(): void
    {
        $user = $this->dashboardUser();
        $user->update(['password' => Hash::make('test-password')]);
        $remembered = false;
        Event::listen(Login::class, function (Login $event) use (&$remembered): void {
            $remembered = $event->remember;
        });

        $response = $this->post('/login', ['email' => $user->email, 'password' => 'test-password']);

        $response->assertRedirect('/dashboard');
        $this->assertTrue($remembered);
        $this->assertSame(60 * 24 * 30, config('auth.guards.web.remember'));
        $this->assertNotNull($user->fresh()->remember_token);
    }

    public function test_company_email_local_part_authenticates_in_production(): void
    {
        $user = $this->dashboardUser();
        $user->update([
            'name' => 'Andy Owner',
            'email' => 'andy@beyourlover.com',
            'password' => Hash::make('andy-password-123'),
        ]);

        $this->post('/login', ['email' => 'andy', 'password' => 'andy-password-123'])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);
    }

    public function test_display_name_authenticates_when_company_email_alias_does_not_exist(): void
    {
        $user = $this->dashboardUser();
        $user->update([
            'name' => 'Dede',
            'email' => 'operations@beyourlover.com',
            'password' => Hash::make('dede-password-123'),
        ]);

        $this->post('/login', ['email' => 'dede', 'password' => 'dede-password-123'])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);
    }

    public function test_company_email_alias_has_priority_over_a_matching_display_name(): void
    {
        $companyUser = $this->dashboardUser();
        $companyUser->update([
            'name' => 'Primary Andy',
            'email' => 'andy@beyourlover.com',
            'password' => Hash::make('company-password-123'),
        ]);
        $nameUser = User::factory()->create([
            'name' => 'andy',
            'email' => 'other@beyourlover.com',
            'is_active' => true,
            'password' => Hash::make('name-password-123'),
        ]);

        $this->post('/login', ['email' => 'andy', 'password' => 'company-password-123'])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($companyUser);
        $this->assertFalse(auth()->user()->is($nameUser));
    }

    public function test_local_uat_admin_alias_authenticates_only_in_non_production_environments(): void
    {
        $role = Role::create(['key' => 'uat-admin-alias', 'label' => 'UAT Admin Alias']);
        $permission = Permission::create(['key' => 'dashboard.view', 'label' => 'Dashboard view']);
        $role->permissions()->attach($permission);
        $user = User::factory()->create([
            'email' => 'admin@local.test',
            'is_active' => true,
            'password' => Hash::make('password'),
        ]);
        $user->roles()->attach($role);

        $this->app->instance('env', 'testing');
        $this->post('/login', ['email' => 'admin', 'password' => 'password'])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);
        auth()->logout();

        $this->app->instance('env', 'production');
        $this->post('/login', ['email' => 'admin', 'password' => 'password']);
        $this->assertGuest();
    }

    public function test_inactive_user_loses_an_existing_authenticated_session(): void
    {
        $user = $this->dashboardUser();
        $this->actingAs($user);
        $user->update(['is_active' => false]);

        $this->get('/dashboard')->assertRedirect('/login');
        $this->assertGuest();
    }

    private function dashboardUser(): User
    {
        $role = Role::create(['key' => 'auth-home-contract', 'label' => 'Auth Home Contract']);
        $permission = Permission::create(['key' => 'dashboard.view', 'label' => 'Dashboard view']);
        $role->permissions()->attach($permission);
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);

        return $user;
    }
}
