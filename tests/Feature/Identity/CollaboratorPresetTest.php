<?php

namespace Tests\Feature\Identity;

use App\Models\User;
use App\Models\Role;
use App\Modules\Identity\Application\RolePreset;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class CollaboratorPresetTest extends TestCase
{
    use RefreshDatabase;

    public function test_collaborators_share_type_but_permissions_are_independently_assigned(): void
    {
        $this->withoutVite();
        $admin=User::factory()->create(['is_active'=>true]);
        $role=Role::create(['key'=>'collaborator-test-admin','label'=>'Test Admin']);
        $role->permissions()->firstOrCreate(['key'=>'system.permissions.manage'],['label'=>'Manage permissions']);
        $admin->roles()->attach($role);
        $this->actingAs($admin)->get('/settings/users/create')->assertOk()->assertInertia(fn(Assert $p)=>$p
            ->component('Identity/Users/Create')->where('rolePresets',fn($items)=>collect($items)->contains(fn($item)=>$item['value']==='collaborator'&&$item['label']==='协作者')));
        foreach (['design-fixture','factory-fixture'] as $name) {
            $this->post('/settings/users',['name'=>$name,'email'=>$name.'@example.test','password'=>'fixture-password-only','password_confirmation'=>'fixture-password-only','role'=>'collaborator'])->assertRedirect('/settings/users');
        }
        $designer=User::where('email','design-fixture@example.test')->firstOrFail();
        $factory=User::where('email','factory-fixture@example.test')->firstOrFail();
        $this->assertSame(RolePreset::Collaborator->roleKey(),$designer->roles()->sole()->key);
        $this->assertSame($designer->roles()->sole()->id,$factory->roles()->sole()->id);
        $this->actingAs($designer)->get('/dashboard')->assertOk()->assertInertia(fn(Assert $p)=>$p->where('workspace.role','collaborator'));
        $this->get('/products/parameter-center')->assertForbidden();
        $this->actingAs($admin)->post('/settings/users/'.$designer->id.'/permissions',['mode'=>'custom','permissions'=>['dashboard.view','products.design.operate']])->assertRedirect();
        $this->post('/settings/users/'.$factory->id.'/permissions',['mode'=>'custom','permissions'=>['dashboard.view','products.parameters.submit','inventory.packaging.submit']])->assertRedirect();
        $this->assertSame(['dashboard.view'],$designer->roles()->sole()->permissions()->pluck('key')->all());
        $this->actingAs($designer->fresh())->get('/products/parameter-center')->assertRedirect('/products/weight-evidence?tab=design');
        $this->get('/products/factory-parameters')->assertForbidden();
        $this->get('/inventory/packaging')->assertForbidden();
        $this->get('/orders')->assertForbidden();
        $this->get('/settings/users')->assertForbidden();
        $this->actingAs($factory->fresh())->get('/products/parameter-center')->assertRedirect('/products/factory-parameters');
        $this->get('/products/factory-parameters')->assertOk()->assertInertia(fn(Assert $p)=>$p->has('parameterCenterTabs',2)->where('parameterCenterTabs.0.key','factory')->where('parameterCenterTabs.1.key','packaging'));
        $this->get('/inventory/packaging')->assertOk();
        $this->get('/inventory/packaging?tab=optimization')->assertForbidden();
        $this->getJson('/products/weight-evidence/design-data')->assertForbidden();
        $this->get('/products/list')->assertForbidden();
        $this->get('/orders')->assertForbidden();
        $this->get('/settings/users')->assertForbidden();
    }
}
