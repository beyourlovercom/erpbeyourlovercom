<?php

namespace Tests\Feature\Identity;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class MailboxSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const MAILBOX = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private function pilot(): void
    {
        config(['byl_mail_center.pilot'=>true,'byl_mail_center.endpoint'=>'http://127.0.0.1:19876','byl_mail_center.signing_key'=>base64_encode(str_repeat('x',32))]);
        Http::preventStrayRequests();
    }

    private function mailbox(array $extra = []): array
    {
        return $extra + ['id'=>self::MAILBOX,'address'=>'staff@example.test','kind'=>'personal','enabled'=>false,'read'=>true,'send'=>true,'manage'=>true,'sync_days'=>30,'default'=>false];
    }

    private function admin(): User
    {
        $user=User::factory()->create(['is_active'=>true,'permission_mode'=>'custom']);
        $permission=Permission::query()->firstOrCreate(['key'=>'system.permissions.manage'],['label'=>'Manage permissions']);
        $user->customPermissions()->attach($permission);
        return $user;
    }

    public function test_guest_external_and_disabled_accounts_cannot_access_settings(): void
    {
        $this->getJson('/account/mailboxes/data')->assertUnauthorized();
        $external=User::factory()->create(['is_active'=>true]);
        $role=Role::query()->firstOrCreate(['key'=>'dealer_external'],['label'=>'Dealer']);
        $external->roles()->attach($role);
        $this->actingAs($external)->getJson('/account/mailboxes/data')->assertForbidden();
        $disabled=User::factory()->create(['is_active'=>false]);
        $this->actingAs($disabled)->getJson('/account/mailboxes/data')->assertRedirect(route('login'));
    }

    public function test_offline_page_and_mutation_do_not_call_network(): void
    {
        $this->withoutVite();
        Http::fake();
        config(['byl_mail_center.pilot'=>false]);
        $u=User::factory()->create(['is_active'=>true]);
        $this->actingAs($u)->get('/account/mailboxes')->assertOk()->assertInertia(fn (Assert $p)=>$p->component('Identity/Account/Mailboxes')->where('canAdmin',false));
        $this->getJson('/account/mailboxes/data')->assertOk()->assertJsonPath('online',false)->assertJsonPath('mailboxes',[]);
        $this->postJson('/account/mailboxes/provision',['address'=>'staff@example.test','password'=>'fixture','kind'=>'personal','sync_days'=>30])->assertStatus(503);
        Http::assertNothingSent();
    }

    public function test_real_session_actor_signed_and_secret_never_projected(): void
    {
        $this->pilot();
        $u=User::factory()->create(['is_active'=>true]);
        Http::fake(['http://127.0.0.1:19876/v1/settings'=>Http::response(['admin'=>true,'mailboxes'=>[$this->mailbox(['password'=>'fixture-sensitive'])],'shared'=>[$this->mailbox(['kind'=>'shared'])]])]);
        $r=$this->actingAs($u)->getJson('/account/mailboxes/data?actor=erp-999');
        $r->assertOk()->assertJsonPath('admin',false)->assertJsonPath('shared',[])->assertJsonPath('mailboxes.0.address','staff@example.test')->assertDontSee('fixture-sensitive');
        Http::assertSent(fn ($request)=>$request->hasHeader('X-BYL-Actor','erp-'.$u->id) && $request->hasHeader('X-BYL-Signature'));
    }

    public function test_personal_provision_no_enable_or_impersonation(): void
    {
        $this->pilot();
        $u=User::factory()->create(['is_active'=>true]);
        Http::fake(['http://127.0.0.1:19876/v1/settings/provision'=>Http::response(['enabled'=>false],201)]);
        $this->actingAs($u)->postJson('/account/mailboxes/provision',['address'=>'staff@example.test','password'=>'fixture','kind'=>'personal','sync_days'=>30,'actor'=>'erp-999','enabled'=>true])->assertOk()->assertJsonPath('ok',true)->assertDontSee('fixture');
        Http::assertSent(fn ($request)=>$request->hasHeader('X-BYL-Actor','erp-'.$u->id) && !isset($request['actor']) && !isset($request['enabled']) && $request['sync_days']===30);
        $this->postJson('/account/mailboxes/provision',['address'=>'shared@example.test','password'=>'fixture','kind'=>'shared','sync_days'=>30])->assertForbidden();
        $this->postJson('/account/mailboxes/provision',['address'=>'staff@example.test','password'=>'fixture','kind'=>'personal','sync_days'=>0])->assertStatus(422);
        Http::assertSentCount(1);
    }

    public function test_update_is_scoped_and_disabled_only(): void
    {
        $this->pilot();
        $u=User::factory()->create(['is_active'=>true]);
        Http::fake([
            'http://127.0.0.1:19876/v1/settings'=>Http::response(['admin'=>false,'mailboxes'=>[$this->mailbox()]]),
            'http://127.0.0.1:19876/v1/mailboxes/'.self::MAILBOX.'/settings'=>Http::response(['updated'=>true]),
        ]);
        $data=['password'=>'fixture','sync_days'=>90,'address'=>'other@example.test','enabled'=>true];
        $this->actingAs($u)->postJson('/account/mailboxes/'.str_repeat('b',32).'/settings',$data)->assertForbidden();
        $this->postJson('/account/mailboxes/'.self::MAILBOX.'/settings',$data)->assertOk();
        Http::assertSent(fn ($r)=>str_ends_with($r->url(),'/settings') && $r->method()==='POST' && $r['days']===90 && !isset($r['enabled']) && !isset($r['address']));
    }

    public function test_admin_grant_only_existing_active_internal_user(): void
    {
        $this->pilot();
        $admin=$this->admin();
        $staff=User::factory()->create(['is_active'=>true]);
        $disabled=User::factory()->create(['is_active'=>false]);
        Http::fake([
            'http://127.0.0.1:19876/v1/settings'=>Http::response(['admin'=>true,'mailboxes'=>[],'shared'=>[$this->mailbox(['kind'=>'shared','grants'=>[]])]]),
            'http://127.0.0.1:19876/v1/mailboxes/'.self::MAILBOX.'/grants'=>Http::response(['updated'=>true]),
        ]);
        $url='/account/mailboxes/'.self::MAILBOX.'/grants';
        $data=['employee_id'=>$staff->id,'read'=>true,'send'=>false,'manage'=>false];
        $this->actingAs($staff)->postJson($url,$data)->assertForbidden();
        $this->actingAs($admin)->postJson($url,$data)->assertOk();
        Http::assertSent(fn ($r)=>str_ends_with($r->url(),'/grants') && $r->hasHeader('X-BYL-Actor','erp-'.$admin->id) && $r['actor']==='erp-'.$staff->id);
        $this->postJson($url,array_replace($data,['employee_id'=>$disabled->id]))->assertForbidden();
        $this->postJson($url,['employee_id'=>$disabled->id,'read'=>false,'send'=>false,'manage'=>false])->assertOk();
    }
}
