<?php
namespace Tests\Feature;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
final class UserUiPreferenceTest extends TestCase
{
    use RefreshDatabase;
    public function test_preference_is_scoped_to_authenticated_account_and_overwritten_in_place(): void
    {
        $a = User::factory()->create(); $b = User::factory()->create(); $url = '/ui/preferences/grid.customers.groups.v1';
        $this->actingAs($a)->putJson($url, ['value' => ['columns' => [['key' => 'email', 'visible' => false]]]])->assertOk();
        $this->actingAs($a)->putJson($url, ['value' => ['columns' => [['key' => 'phone', 'visible' => true]]]])->assertOk();
        $this->assertDatabaseCount('user_ui_preferences', 1);
        $this->actingAs($a)->getJson($url)->assertOk()->assertJsonPath('value.columns.0.key', 'phone');
        $this->actingAs($b)->getJson($url)->assertOk()->assertJsonPath('value', null);
    }
    public function test_preference_routes_require_authentication(): void { $this->get('/ui/preferences/grid.customers.groups.v1')->assertRedirect('/login'); }
    public function test_large_compact_grid_layout_is_bounded_and_account_scoped(): void
    {
        $user=User::factory()->create();
        $other=User::factory()->create();
        $url='/ui/preferences/grid.orders.master.v1';
        $columns=array_map(fn ($i)=>['of__synthetic__'.str_repeat('a',45).$i,0,$i===1?10:($i===2?15000:180),null],range(1,1600));
        $layout=['version'=>1,'compactColumns'=>$columns,'pinnedLeft'=>1,'pinnedRight'=>1,'density'=>'compact','pageSize'=>50];
        $this->assertGreaterThan(65535,strlen(json_encode($layout)));
        $revision=$this->actingAs($user)->getJson($url)->assertOk()->json('revision');
        $this->putJson($url,['value'=>$layout,'baseRevision'=>$revision])->assertOk();
        $readback=$this->actingAs($user)->getJson($url)->assertOk()->json('value');
        $expected=$layout; ksort($expected); ksort($readback);
        $this->assertSame($expected,$readback);
        $this->actingAs($other)->getJson($url)->assertOk()->assertJsonPath('value',null);
        $malformed=$layout;
        $malformed['compactColumns'][0][2]=['arbitrary'=>'blob'];
        $this->actingAs($user)->putJson($url,['value'=>$malformed])->assertUnprocessable();
        $malformed=$layout;
        $malformed['compactColumns'][0][2]=9007199254740992;
        $this->actingAs($user)->putJson($url,['value'=>$malformed])->assertUnprocessable();
        $malformed=$layout+['blob'=>str_repeat('x',500)];
        $this->actingAs($user)->putJson($url,['value'=>$malformed])->assertUnprocessable();
        $this->actingAs($user)->putJson('/ui/preferences/other.settings',['value'=>$layout])->assertUnprocessable();
        $readback=$this->actingAs($user)->getJson($url)->assertOk()->json('value');
        $expected=$layout; ksort($expected); ksort($readback);
        $this->assertSame($expected,$readback);
    }

    public function test_workspace_is_account_scoped_bounded_and_filtered_on_permission_change(): void
    {
        $a = User::factory()->create(['is_active'=>true]);
        $b = User::factory()->create(['is_active'=>true]);
        $role = \App\Models\Role::create(['key'=>'workspace-test','label'=>'Workspace']);
        $permissions = [];
        foreach (['dashboard.view','orders.view','logistics.view','inventory.view'] as $key) {
            $permissions[$key]=\App\Models\Permission::firstOrCreate(['key'=>$key],['label'=>$key])->id;
        }
        $role->permissions()->attach(array_values($permissions));
        $a->roles()->attach($role);
        $url='/ui/preferences/workspace.tabs.v3';
        $value=['version'=>3,'userId'=>$a->id,'active'=>'/orders','tabs'=>array_map(
            fn ($href)=>['href'=>$href,'pinned'=>true,'lastUsed'=>100],
            ['/dashboard','/orders','/logistics/china?view=pending','/inventory','/orders','//evil.example','/orders?search=private','/orders/123','/customers/orders/create','/logout']
        )];
        $this->actingAs($a)->putJson($url,['value'=>$value])->assertOk()
            ->assertJsonCount(4,'value.tabs')->assertJsonPath('value.tabs.3.pinned',false)->assertJsonPath('value.active','/orders');
        $this->actingAs($a)->getJson($url)->assertOk()->assertJsonPath('userId',$a->id)->assertJsonCount(4,'value.tabs')->assertJsonPath('value.tabs.0.pinOrder',1);
        // Display order can change without changing the chronological pin order.
        $value['tabs'] = [
            ['href'=>'/logistics/china?view=pending','pinned'=>true,'pinOrder'=>3],
            ['href'=>'/dashboard','pinned'=>true,'pinOrder'=>1],
            ['href'=>'/orders','pinned'=>true,'pinOrder'=>2],
            ['href'=>'/inventory','pinned'=>false],
        ];
        $this->actingAs($a)->putJson($url,['value'=>$value])->assertOk()
            ->assertJsonPath('value.tabs.0.href','/logistics/china?view=pending')
            ->assertJsonPath('value.tabs.0.pinOrder',3)
            ->assertJsonPath('value.tabs.1.pinOrder',1);
        $this->actingAs($a)->getJson($url)->assertOk()
            ->assertJsonPath('value.tabs.0.pinOrder',3)->assertJsonPath('value.tabs.1.pinOrder',1);
        $this->actingAs($b)->getJson($url)->assertOk()->assertJsonPath('value',null);
        $this->actingAs($b)->putJson($url,['value'=>$value])->assertForbidden();
        $role->permissions()->detach($permissions['orders.view']);
        $this->actingAs($a->fresh())->getJson($url)->assertOk()->assertJsonCount(3,'value.tabs')->assertJsonPath('value.active',null);
        $this->assertDatabaseCount('user_ui_preferences',1);
    }

    public function test_oversized_preference_payload_is_rejected(): void
    {
        $user = User::factory()->create();
        $response = $this->actingAs($user)->put('/ui/preferences/grid.customers.groups.v1', ['value' => ['blob' => str_repeat('x', 66000)]]);
        self::assertSame(302, $response->getStatusCode());
        $this->assertDatabaseCount('user_ui_preferences', 0);
    }

    public function test_fixed_grid_layout_rejects_stale_revisions_and_old_tabs(): void
    {
        $user=User::factory()->create();
        $url='/ui/preferences/grid.products.global.v1';
        $base=$this->actingAs($user)->getJson($url)->assertOk()->json('revision');
        $layout=['version'=>1,'columns'=>[['colId'=>'sku','hide'=>false],['colId'=>'actions','hide'=>false]],
            'fixedLeftIds'=>['sku'],'fixedRightIds'=>['actions'],'pinnedLeft'=>1,'pinnedRight'=>1,'defaultHiddenIds'=>['new']];
        $legacy=$layout; unset($legacy['fixedLeftIds'],$legacy['fixedRightIds']);
        $this->putJson($url,['value'=>$legacy])->assertConflict();
        $base=$this->putJson($url,['value'=>$legacy,'baseRevision'=>$base])->assertOk()->json('revision');
        $this->putJson($url,['value'=>$legacy])->assertConflict();
        $saved=$this->putJson($url,['value'=>$layout,'baseRevision'=>$base])->assertOk()->assertJsonPath('value.defaultHiddenIds',['new'])->json('revision');
        $this->assertNotSame($base,$saved);
        $changed=$layout;
        $changed['fixedLeftIds']=[];
        $changed['pinnedLeft']=0;
        $this->putJson($url,['value'=>$changed,'baseRevision'=>$base])->assertConflict()->assertJsonPath('revision',$saved);
        $this->putJson($url,['value'=>['version'=>1,'columns'=>$layout['columns']]])->assertConflict();
        $this->putJson($url,['value'=>$changed,'baseRevision'=>$saved])->assertOk()->assertJsonPath('value.fixedLeftIds',[]);
        $this->actingAs(User::factory()->create())->getJson($url)->assertOk()->assertJsonPath('value',null);
    }
    public function test_empty_action_preferences_remain_empty_for_the_same_view_and_actor(): void
    {
        $owner=User::factory()->create();
        $another=User::factory()->create();
        $pending='/ui/preferences/grid.logistics.domestic.pending.global.v1';
        $all='/ui/preferences/grid.logistics.domestic.all.global.v1';
        $state=['version'=>1,'columns'=>[['colId'=>'order','hide'=>false,'width'=>184],['colId'=>'actions','hide'=>false,'width'=>205]],
            'fixedLeftIds'=>['order'],'fixedRightIds'=>['actions'],'pinnedLeft'=>1,'pinnedRight'=>1,'pageSize'=>50];
        $rev=$this->actingAs($owner)->getJson($pending)->assertOk()->json('revision');
        $updated=$this->putJson($pending,['value'=>$state+['actionChoices'=>[]],'baseRevision'=>$rev])->assertOk()->json('revision');
        $this->putJson($pending,['value'=>$state,'baseRevision'=>$rev])->assertConflict();
        $this->putJson($pending,['value'=>$state,'baseRevision'=>$updated])->assertOk()->assertJsonPath('value.actionChoices',[])
            ->assertJsonPath('value.fixedLeftIds',['order'])->assertJsonPath('value.fixedRightIds',['actions']);
        $this->getJson($all)->assertOk()->assertJsonPath('value',null);
        $this->actingAs($another)->getJson($pending)->assertOk()->assertJsonPath('value',null);
    }

    public function test_action_choices_are_revision_protected_and_compact_validated(): void
    {
        $user=User::factory()->create();
        $url='/ui/preferences/grid.actions.test';
        $revision=$this->actingAs($user)->getJson($url)->json('revision');
        $layout=['version'=>1,'compactColumns'=>array_map(fn ($i)=>['field'.str_repeat('x',50).$i,0,100,null],range(1,1200)),
            'fixedLeftIds'=>['field1'],'fixedRightIds'=>[],'pinnedLeft'=>1,'pinnedRight'=>0,
            'actionChoices'=>[['id'=>'fill_logistics','visible'=>true],['id'=>'reject','visible'=>false]]];
        $saved=$this->putJson($url,['value'=>$layout,'baseRevision'=>$revision])->assertOk()->json('revision');
        $old=$layout; unset($old['actionChoices']);
        $this->putJson($url,['value'=>$old,'baseRevision'=>$saved])->assertOk()->assertJsonPath('value.actionChoices.1.id','reject');
        $changed=$layout; $changed['actionChoices'][1]['visible']=true;
        $this->putJson($url,['value'=>$changed,'baseRevision'=>$revision])->assertConflict();
        $this->putJson($url,['value'=>$changed,'baseRevision'=>$saved])->assertOk()->assertJsonPath('value.actionChoices.1.visible',true);
        $changed['actionChoices'][]=['id'=>'reject','visible'=>true];
        $this->putJson($url,['value'=>$changed])->assertUnprocessable();
    }

}
