<?php

namespace Tests\Feature\Identity;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Modules\Shell\Application\ErpShellNavigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class PersonalMailNavigationTest extends TestCase
{
    use RefreshDatabase;

    private const A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const C = 'cccccccccccccccccccccccccccccccc';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config([
            'byl_mail_center.pilot' => true,
            'byl_mail_center.workspace_pilot' => true,
            'byl_mail_center.endpoint' => 'http://127.0.0.1:19876',
            'byl_mail_center.signing_key' => base64_encode(str_repeat('x', 32)),
        ]);
        Http::preventStrayRequests();
    }

    private function mailbox(string $id, bool $read = true): array
    {
        return ['id' => $id, 'address' => $id[0].'@example.test', 'read' => $read, 'enabled' => true, 'auth_secret' => 'fixture-only'];
    }

    public function test_same_entry_opens_only_the_signed_in_employees_mailbox(): void
    {
        $a = User::factory()->create(['is_active' => true]);
        $b = User::factory()->create(['is_active' => true]);
        Http::fake(['*/v1/settings' => fn ($request) => Http::response([
            'mailboxes' => $request->hasHeader('X-BYL-Actor', 'erp-'.$a->id)
                ? [$this->mailbox(self::A), $this->mailbox(self::C, false)]
                : ($request->hasHeader('X-BYL-Actor', 'erp-'.$b->id) ? [$this->mailbox(self::B)] : []),
        ])]);
        $this->actingAs($a)->get('/mail?view=legacy&actor=erp-'.$b->id.'&mailbox='.self::B)
            ->assertRedirect('/mail/workspace/'.self::A)->assertHeaderContains('Cache-Control', 'no-store');
        $this->get('/mail/workspace/'.self::A)->assertOk()->assertHeaderContains('Cache-Control', 'no-store')
            ->assertInertia(fn (Assert $page) => $page->component('Identity/Account/MailWorkspace')->where('canOpenSupportAllMail',false)
                ->where('account.address', 'a@example.test')->missing('account.auth_secret'));
        $this->get('/mail/workspace/'.self::B)->assertForbidden();
        $this->get('/mail/workspace/'.self::C)->assertForbidden();
        $this->actingAs($b)->get('/mail/workspace')->assertRedirect('/mail/workspace/'.self::B);
        $this->get('/mail/workspace/'.self::A)->assertForbidden();
        $this->get('/account/mailboxes/'.self::B.'/workspace')->assertOk();
        $this->get('/mail/settings')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Identity/Account/Mailboxes'));
    }

    public function test_support_assignee_enters_own_triage_from_the_same_link_without_granting_others_access(): void
    {
        $vita = User::factory()->create(['is_active' => true]);
        $other = User::factory()->create(['is_active' => true]);
        config([
            'byl_mail_center.workspace_pilot' => false,
            'support_triage.enabled' => true,
            'support_triage.mailbox' => self::A,
            'support_triage.vita_actor_id' => $vita->id,
        ]);
        Http::fake();

        $this->get('/mail/')->assertRedirect('/login');
        $this->actingAs($vita)->get('/mail/')->assertRedirect('/exmail/support-triage')
            ->assertHeaderContains('Cache-Control', 'no-store');
        $this->get('/mail/workspace')->assertRedirect('/exmail/support-triage');
        $this->get('/exmail/support-triage')->assertOk();
        $this->actingAs($other)->get('/mail/?actor=erp-'.$vita->id)->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('state', 'unavailable')->has('mailboxes', 0));
        $this->get('/exmail/support-triage')->assertForbidden();
        config(['support_triage.enabled' => false]);
        $this->actingAs($vita)->get('/mail/')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('state', 'unavailable')->has('mailboxes', 0));
        Http::assertNothingSent();
    }

    public function test_multiple_mailboxes_list_only_readable_rows_and_no_secret(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        Http::fake(['*/v1/settings' => Http::response(['mailboxes' => [
            $this->mailbox(self::A), $this->mailbox(self::B, false), $this->mailbox(self::C),
        ], 'shared' => [$this->mailbox(self::B)]])]);
        $this->actingAs($user)->get('/mail/workspace')->assertOk()->assertHeaderContains('Cache-Control', 'no-store')
            ->assertInertia(fn (Assert $page) => $page->component('Identity/Account/MailWorkspaceHome')
                ->where('state', 'ready')->where('mailboxes', [['id' => self::A, 'address' => 'a@example.test'], ['id' => self::C, 'address' => 'c@example.test']]));
    }

    public function test_empty_offline_and_disabled_workspaces_do_not_choose_someone_elses_mailbox(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        Http::fake(['*/v1/settings' => Http::sequence()->push(['mailboxes' => []])->push([], 503)]);
        $this->actingAs($user)->get('/mail/workspace')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('state', 'ready')->has('mailboxes', 0));
        $this->get('/mail/workspace')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('state', 'offline')->has('mailboxes', 0));
        config(['byl_mail_center.workspace_pilot' => false]);
        $this->get('/mail/workspace')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('state', 'unavailable')->has('mailboxes', 0));
        Http::assertSentCount(2);
    }

    public function test_production_does_not_open_an_employee_outside_the_existing_pilot(): void
    {
        $pilot = User::factory()->create(['is_active' => true]);
        $employee = User::factory()->create(['is_active' => true]);
        $this->app->instance('env', 'production');
        config([
            'byl_mail_center.pilot' => false,
            'byl_mail_center.workspace_pilot' => false,
            'byl_mail_center.production_settings' => true,
            'byl_mail_center.production_actor' => 'erp-'.$pilot->id,
            'byl_mail_center.workspace_mailbox' => self::A,
        ]);
        Http::fake();
        $this->actingAs($employee)->get('/mail/workspace')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('state', 'unavailable')->has('mailboxes', 0));
        $this->get('/mail/workspace/'.self::A)->assertStatus(409);
        Http::assertNothingSent();
    }

    public function test_directory_has_authorized_routes_and_read_only_placeholders_without_fake_connections(): void
    {
        $employee = User::factory()->create(['is_active'=>true, 'permission_mode'=>'custom']);
        $admin = User::factory()->create(['is_active'=>true, 'permission_mode'=>'custom']);
        $admin->customPermissions()->attach(Permission::firstOrCreate(['key'=>'system.permissions.manage'],['label'=>'Manage permissions']));
        config(['support_triage.enabled'=>true,'support_triage.mailbox'=>self::B]);
        Http::fake(['*/v1/settings'=>Http::response(['mailboxes'=>[
            ['address'=>'andy@beyourlover.com'] + $this->mailbox(self::A),
            ['address'=>'pr@beyourlover.com'] + $this->mailbox(self::C,false),
        ]])]);
        $this->get('/mail/hiko')->assertRedirect('/login');
        $this->actingAs($employee)->get('/mail/hiko')->assertForbidden();
        $this->get('/mail?view=mailboxes')->assertForbidden();
        $this->get('/mail')->assertRedirect('/mail/workspace/'.self::A);

        $this->actingAs($admin)->get('/mail?view=mailboxes')->assertOk()->assertHeaderContains('Cache-Control','private')
            ->assertInertia(fn (Assert $p) => $p->has('entries',7)
                ->where('entries.0.url','/mail/workspace/'.self::A)->where('entries.0.status','unverified')
                ->where('entries.1.url','/mail/hiko')->where('entries.1.status','unavailable')
                ->where('entries.2.status','unavailable')->where('entries.3.url','/exmail/support-triage')
                ->where('entries.4.url','/mail/newsletter')->where('entries.5.url','/mail/vita')->where('entries.6.url','/mail/greta')
                ->where('entries.6.sourceLabel',null)->missing('entries.0.auth_secret'));
        foreach (['hiko','pr','newsletter','vita','greta'] as $entry) {
            $this->get('/mail/'.$entry)->assertOk()->assertInertia(fn (Assert $p) => $p
                ->component('Identity/Account/ExmailPlaceholder')
                ->where('placeholder.key',$entry)
                ->where('placeholder.status','unavailable')
                ->missing('messages'));
        }
        $this->get('/mail/andy')->assertRedirect('/mail/workspace/'.self::A);
        $this->get('/mail/support')->assertRedirect('/exmail/support-triage');
        $this->get('/mail/settings')->assertOk()->assertInertia(fn (Assert $p) => $p->where('supportIndex',true)->where('supportEnrollment',false));
    }

    public function test_employee_menu_keeps_native_and_visible_legacy_entry_with_external_users_blocked(): void
    {
        $this->get('/mail/workspace')->assertRedirect('/login');
        $employee = User::factory()->create(['is_active' => true, 'permission_mode' => 'custom']);
        foreach (['marketing.view', 'marketing.emails.view'] as $key) {
            $employee->customPermissions()->attach(Permission::firstOrCreate(['key' => $key], ['label' => $key]));
        }
        $nav = collect(app(ErpShellNavigation::class)->for($employee->fresh()))->keyBy('key');
        $this->assertSame(['邮件工作台', '邮箱配置'], array_column($nav['mail']['children'], 'label'));
        $this->assertSame('/mail', $nav['mail']['path']);
        $this->assertSame('邮件工作台（旧版）', $nav['mail-legacy']['label']);
        $this->assertSame('/mail?view=legacy', $nav['mail-legacy']['path']);
        $this->assertSame('mail.index', $nav['mail-legacy']['route']);
        $this->assertTrue($nav['mail-legacy']['full_page']);
        $this->assertSame([], $nav['mail-legacy']['children']);
        $this->assertSame(array_search('mail', $nav->keys()->all(), true) + 1, array_search('mail-legacy', $nav->keys()->all(), true));
        $this->get('/mail?view=legacy')->assertRedirect('/login');
        $this->assertSame('网站邮件设置', collect($nav['marketing']['children'])->firstWhere('key', 'marketing-emails')['label']);
        $external = User::factory()->create(['is_active' => true]);
        $external->roles()->attach(Role::firstOrCreate(['key' => 'dealer_external'], ['label' => 'Dealer']));
        $this->assertNotContains('mail', array_column(app(ErpShellNavigation::class)->for($external), 'key'));
        $this->assertNotContains('mail-legacy', array_column(app(ErpShellNavigation::class)->for($external), 'key'));
        $inactive = User::factory()->create(['is_active' => false]);
        $inactiveKeys = array_column(app(ErpShellNavigation::class)->for($inactive), 'key');
        $this->assertNotContains('mail', $inactiveKeys);
        $this->assertNotContains('mail-legacy', $inactiveKeys);
        $this->actingAs($external)->get('/mail/workspace')->assertForbidden();
        $this->get('/mail/settings')->assertForbidden();
        $this->get('/mail?view=legacy')->assertForbidden();
    }

    public function test_vita_reuses_real_support_workspace_without_other_mailboxes_or_sender_override(): void
    {
        $vita = User::factory()->create(['is_active'=>true, 'permission_mode'=>'custom']);
        $other = User::factory()->create(['is_active'=>true, 'permission_mode'=>'custom']);
        config(['byl_mail_center.workspace_pilot'=>false, 'byl_mail_center.support_workspace'=>true,
            'support_triage.enabled'=>true, 'support_triage.mailbox'=>self::B, 'support_triage.vita_actor_id'=>$vita->id]);
        $support = ['address'=>'support@beyourlover.com','manage'=>true,'send'=>true] + $this->mailbox(self::B);
        Http::fake(['*/v1/settings'=>function () use (&$support) { return Http::response(['mailboxes'=>[$this->mailbox(self::A), $support]]); },
            '*/v1/mailboxes/'.self::B.'/messages/'.self::C=>Http::response(['text'=>'Only a synthetic body'])]);

        $this->actingAs($vita)->get('/mail/')->assertRedirect('/mail/workspace/'.self::B);
        $this->get('/mail/workspace/'.self::B)->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('Identity/Account/MailWorkspace')->where('account.address','support@beyourlover.com')
            ->where('account.send',false)->where('account.manage',false)->where('account.support_readonly',true)->where('canOpenSupportAllMail',true)->missing('account.auth_secret'));
        $this->get('/mail/workspace/'.self::A)->assertStatus(409);
        $this->getJson('/account/mailboxes/'.self::B.'/workspace/messages/'.self::C)->assertOk()
            ->assertJsonPath('text','Only a synthetic body');
        $this->postJson('/account/mailboxes/'.self::B.'/workspace/outbox', [
            'idempotency_key'=>'scoped-fixture','message'=>['to'=>['fixture@example.test'],'subject'=>'Fixture','body'=>'Fixture'],
        ])->assertForbidden();
        $this->actingAs($other)->get('/mail/workspace/'.self::B)->assertStatus(409);
        Http::assertSentCount(3);
        Http::assertSent(fn ($request) => $request->hasHeader('X-BYL-Actor','erp-'.$vita->id));

        $support = $this->mailbox(self::B);
        $this->actingAs($vita)->get('/mail/')->assertRedirect('/exmail/support-triage');
        $this->get('/mail/workspace/'.self::B)->assertForbidden();
    }

    public function test_production_support_read_requires_its_own_pinned_endpoint_and_never_routes_a_write(): void
    {
        if (! extension_loaded('curl') || ! function_exists('posix_geteuid')) $this->markTestSkipped('private transport extensions not available');
        $user = User::factory()->create(['is_active'=>true, 'permission_mode'=>'custom']);
        $dir = realpath(sys_get_temp_dir()).'/vita-reader-fixture-'.bin2hex(random_bytes(6));
        mkdir($dir, 0700);
        file_put_contents($dir.'/signing', str_repeat('s', 32)); chmod($dir.'/signing', 0600);
        file_put_contents($dir.'/ca.pem', 'fake trust fixture; Http is faked'); chmod($dir.'/ca.pem', 0600);
        $original = app()->environment();
        $this->app->instance('env','production');
        try {
            $endpoint = 'https://100.64.0.11:18443';
            config(['byl_mail_center.pilot'=>false,'byl_mail_center.support_workspace'=>true,
                'byl_mail_center.endpoint'=>'https://100.64.0.11:19443',
                'byl_mail_center.signing_key_file'=>$dir.'/other-service-key',
                'byl_mail_center.support_read'=>['endpoint'=>$endpoint,'private_peer'=>'100.64.0.11','private_ca'=>$dir.'/ca.pem','signing_key_file'=>$dir.'/signing'],
                'support_triage.enabled'=>true,'support_triage.mailbox'=>self::B,'support_triage.vita_actor_id'=>$user->id]);
            Http::fake([$endpoint.'/*'=>Http::response(['body'=>'fixture'])]);
            $gateway = app(\App\Modules\Identity\Application\MailCenterSettingsGateway::class);
            $route = '/v1/mailboxes/'.self::B.'/messages/'.self::C;
            self::assertSame(200,$gateway->call($user,'GET',$route)['status']);
            self::assertSame(200,$gateway->call($user,'GET',$route.'/attachments/2')['status']);
            self::assertSame(403,$gateway->call($user,'POST',$route)['status']);
            self::assertSame(403,$gateway->call($user,'GET','/v1/mailboxes/'.self::A.'/folders/inbox')['status']);
            self::assertSame(200,$gateway->call($user,'GET','/v1/mailboxes/'.self::B.'/sync/inbox')['status']);
            Http::assertSentCount(3);
            Http::assertSent(fn ($r) => str_starts_with($r->url(),$endpoint.'/') && $r->hasHeader('X-BYL-Actor','erp-'.$user->id));
            config(['byl_mail_center.support_read.endpoint'=>config('byl_mail_center.endpoint')]);
            self::assertSame(503,$gateway->call($user,'GET',$route)['status']);
            Http::assertSentCount(3);
        } finally {
            $this->app->instance('env',$original);
            unlink($dir.'/signing'); unlink($dir.'/ca.pem'); rmdir($dir);
        }
    }

    public function test_only_the_pinned_active_internal_administrator_can_use_the_native_support_workspace(): void
    {
        if (! extension_loaded('curl') || ! function_exists('posix_geteuid')) $this->markTestSkipped('private transport extensions not available');
        $admin = User::factory()->create(['is_active'=>true, 'permission_mode'=>'custom']);
        $other = User::factory()->create(['is_active'=>true, 'permission_mode'=>'custom']);
        $vita = User::factory()->create(['is_active'=>true, 'permission_mode'=>'custom']);
        $perm = Permission::firstOrCreate(['key'=>'system.permissions.manage'], ['label'=>'Manage permissions']);
        $admin->customPermissions()->attach($perm);
        $other->customPermissions()->attach($perm);
        $dir = realpath(sys_get_temp_dir()).'/admin-support-reader-fixture-'.bin2hex(random_bytes(6));
        mkdir($dir, 0700);
        foreach (['signing'=>str_repeat('s',32), 'ca.pem'=>'fake CA for fake HTTP'] as $file=>$value) {
            file_put_contents($dir.'/'.$file,$value); chmod($dir.'/'.$file,0600);
        }
        $original = app()->environment();
        $this->app->instance('env','production');
        try {
            $endpoint = 'https://100.64.0.11:18443';
            config(['byl_mail_center.pilot'=>false,'byl_mail_center.production_settings'=>false,
                'byl_mail_center.support_workspace'=>true,'byl_mail_center.endpoint'=>'https://100.64.0.11:19443',
                'byl_mail_center.signing_key_file'=>$dir.'/other-service-key','byl_mail_center.support_read'=>[
                    'endpoint'=>$endpoint,'private_peer'=>'100.64.0.11','private_ca'=>$dir.'/ca.pem',
                    'signing_key_file'=>$dir.'/signing','admin_actor'=>'erp-'.$admin->id],
                'support_triage.enabled'=>true, 'support_triage.mailbox'=>self::B, 'support_triage.vita_actor_id'=>$vita->id]);
            $support = ['address'=>'support@beyourlover.com'] + $this->mailbox(self::B);
            Http::fake([$endpoint.'/v1/settings'=>Http::response(['mailboxes'=>[$support]]),
                $endpoint.'/v1/mailboxes/'.self::B.'/folders/inbox'=>Http::response(['items'=>[]])]);
            $this->actingAs($admin)->get('/mail/support')->assertRedirect('/mail/workspace/'.self::B);
            $this->get('/mail/workspace/'.self::B)->assertOk()->assertInertia(fn (Assert $p) => $p
                ->where('account.address','support@beyourlover.com')->where('account.support_readonly',true)->where('canOpenSupportAllMail',true)
                ->where('account.send',false)->where('account.manage',false));
            $gateway = app(\App\Modules\Identity\Application\MailCenterSettingsGateway::class);
            $route = '/v1/mailboxes/'.self::B.'/folders/inbox';
            self::assertSame(200, $gateway->call($admin,'GET',$route)['status']);
            self::assertSame(403, $gateway->call($admin,'POST',$route)['status']);
            self::assertSame(503, $gateway->call($admin,'GET','/v1/mailboxes/'.self::A.'/folders/inbox')['status']);
            self::assertSame(503, $gateway->call($other,'GET',$route)['status']);
            $this->actingAs($other)->get('/mail/support')->assertRedirect('/exmail/support-triage');
            $this->get('/mail/workspace/'.self::B)->assertStatus(409);
            $admin->update(['is_active'=>false]);
            self::assertSame(403, $gateway->call($admin,'GET',$route)['status']);
            Http::assertSentCount(3);
            Http::assertSent(fn ($r)=>$r->hasHeader('X-BYL-Actor','erp-'.$admin->id) && ! $r->hasHeader('X-BYL-Actor','erp-'.$vita->id));
        } finally {
            $this->app->instance('env',$original);
            unlink($dir.'/signing'); unlink($dir.'/ca.pem'); rmdir($dir);
        }
    }


}
