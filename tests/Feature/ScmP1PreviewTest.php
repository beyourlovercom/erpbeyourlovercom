<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ScmP1PreviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_preview_requires_authentication_and_logistics_permission(): void
    {
        $this->withoutVite();
        $this->get('/logistics/restock')->assertRedirect('/login');
        $user = User::factory()->create(['is_active' => true]);
        $this->actingAs($user)->get('/logistics/restock')->assertForbidden();
        $role = Role::create(['key' => 'scm-uat', 'label' => 'SCM UAT']);
        $permission = Permission::firstOrCreate(['key' => 'logistics.view'], ['label' => 'Logistics']);
        $role->permissions()->attach($permission);
        $authorized = User::factory()->create(['is_active' => true]);
        $authorized->roles()->attach($role);
        $this->actingAs($authorized)->get('/logistics/restock')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('SCM/Restock'));
    }
}
