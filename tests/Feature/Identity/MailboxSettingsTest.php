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
    public function test_workspace_orders_require_both_scopes_and_preserve_history(): void
    {
        $this->pilot();
        config(['byl_mail_center.workspace_pilot'=>true]);
        $actor=User::factory()->create(['is_active'=>true,'permission_mode'=>'custom']);
        $mid=str_repeat('b',32);
        $url='/account/mailboxes/'.self::MAILBOX.'/workspace/messages/'.$mid.'/orders';
        Http::fake(['*/messages/'.$mid=>Http::response(['text'=>'not-for-erp'],200,['Server-Timing'=>'mail_service;dur=12.34']),
            '*/messages/'.str_repeat('c',32)=>Http::response([],403)]);
        $this->actingAs($actor)->postJson($url,['op'=>'list'])->assertForbidden();
        $this->getJson(substr($url,0,-7))->assertOk()->assertJsonPath('text','not-for-erp')
            ->assertJsonMissingPath('linked_orders')->assertHeaderContains('Server-Timing','mail_service;dur=12.34');
        $actor->customPermissions()->attach(Permission::firstOrCreate(['key'=>'orders.view'],['label'=>'Orders']));
        $this->actingAs($actor->fresh());
        $db=\Illuminate\Support\Facades\DB::class;
        $customer=$db::table('customers')->insertGetId(['name'=>'Synthetic buyer']);
        $ids=[];
        foreach ([1,2] as $i) {
            $ids[]=$db::table('orders')->insertGetId(['customer_id'=>$customer,'internal_order_number'=>'PRIVATE-'.$i,
                'external_order_number'=>'STORE-'.$i,'source_type'=>'manual','order_kind'=>'customer',
                'order_date'=>'2026-12-15','order_status'=>'completed']);
        }
        $this->postJson(str_replace($mid,str_repeat('c',32),$url),['op'=>'add','ids'=>$ids])->assertForbidden();
        $this->postJson($url,['op'=>'search','query'=>'Synthetic'])->assertOk()->assertJsonCount(2,'orders')
            ->assertDontSee('PRIVATE')->assertDontSee('not-for-erp');
        $this->postJson($url,['op'=>'add','ids'=>[$ids[0],999999]])->assertForbidden();
        $this->assertDatabaseCount('mail_business_links',0);
        foreach (['add','add','list'] as $op) {
            $this->postJson($url,compact('op','ids'))->assertOk()->assertJsonCount(2,'orders');
        }
        $this->postJson($url,['op'=>'remove','ids'=>[$ids[0]]])->assertOk()->assertJsonCount(1,'orders');
        $calls=count(Http::recorded());
        $this->getJson(substr($url,0,-7))->assertOk()->assertJsonPath('text','not-for-erp')
            ->assertJsonCount(1,'linked_orders')->assertJsonPath('linked_orders.0.number','STORE-2')
            ->assertHeaderContains('Cache-Control','no-store')->assertHeaderContains('Server-Timing','mail_gateway;dur=')
            ->assertHeaderContains('Server-Timing','mail_order_projection;dur=')->assertDontSee('PRIVATE');
        // One authorized signed archive call for both body and read-only associated order.
        Http::assertSentCount($calls+1);
        $this->getJson(str_replace($mid,str_repeat('c',32),substr($url,0,-7)))->assertForbidden()
            ->assertJsonMissingPath('linked_orders')->assertJsonMissingPath('text');
        $this->assertDatabaseCount('mail_business_links',2);
        $this->assertDatabaseHas('mail_business_links',['message'=>$mid,'object_id'=>$ids[0],'removed_by'=>$actor->id]);
        $this->assertDatabaseHas('orders',['id'=>$ids[0],'order_status'=>'completed']);
    }


    public function test_mail_signature_is_encrypted_scoped_and_revocable(): void
    {
        $this->pilot();
        config(['byl_mail_center.workspace_pilot'=>true]);
        $a=User::factory()->create(['is_active'=>true,'email'=>'erp-login@example.test']);
        $b=$this->admin();
        $authorized=true;
        Http::fake(function($request) use ($a,&$authorized) {
            $own=$request->hasHeader('X-BYL-Actor','erp-'.$a->id)&&$authorized;
            return Http::response(['admin'=>false,'mailboxes'=>[$this->mailbox(['enabled'=>true,'read'=>true,'send'=>$own,'manage'=>false])]]);
        });
        $url='/mail/settings/signatures';
        $list=$this->actingAs($a)->getJson($url)->assertOk()->assertJsonPath('signatures.0.sender','staff@example.test')->json('signatures.0');
        $key=$list['key'];$target=$url.'/'.$key;
        $html='<div style="color:red;background:url(https://tracker.invalid)"><b>Unique fixture signature</b><a href="https://example.test/">Site</a><img src="https://tracker.invalid/x"><script>evil()</script></div>';
        $safe=$this->postJson($target.'/preview',['html'=>$html,'text'=>'Unique fixture signature'])->assertOk()->assertDontSee('tracker.invalid')->assertDontSee('evil()')->json();
        self::assertStringContainsString('<b>Unique fixture signature</b>',$safe['html']);
        self::assertStringContainsString('href="https://example.test/"',$safe['html']);
        // A new signature authored directly as HTML needs no pasted plaintext.
        $sourceOnly='<table style="border-collapse:collapse"><tr><td style="font-size:13px;color:#116354" onclick="evil()">Andy <a href="https://example.test/">Site</a><script>evil()</script></td></tr></table>';
        $sourcePreview=$this->postJson($target.'/preview',['html'=>$sourceOnly,'text'=>''])->assertOk()->json();
        self::assertStringContainsString('<table style="border-collapse:collapse">',$sourcePreview['html']);
        self::assertStringContainsString('style="font-size:13px;color:#116354"',$sourcePreview['html']);
        self::assertStringNotContainsString('onclick',$sourcePreview['html']);
        self::assertStringNotContainsString('evil()',$sourcePreview['html']);
        self::assertSame('Andy Site',$sourcePreview['text']);
        $icon='https://www.beyourlover.com/wp-content/uploads/2025/08/email-icon07.png';
        $brand='<div style="display:flex;align-items:center;justify-content:space-between;gap:5px;position:fixed"><img src="'.str_replace('https:','http:',$icon).'" alt="Website" width="18" height="18" style="width:18px;margin-right:5px" srcset="https://tracker.invalid/i" onerror="evil()">Andy'
            .'<img src="'.$icon.'?uid=123"><img src="https://www.beyourlover.com/wp-content/uploads/2025/08/email-icon08.png"><img src="https://tracker.invalid/i"><img src="data:image/png;base64,abcd"><svg onload="evil()"></svg></div>';
        $brandPreview=$this->postJson($target.'/preview',['html'=>$brand,'text'=>''])->assertOk()->json();
        self::assertStringContainsString('style="display:flex;align-items:center;justify-content:space-between;gap:5px"',$brandPreview['html']);
        self::assertStringContainsString('<img src="'.$icon.'" alt="Website" width="18" height="18" style="width:18px;margin-right:5px">',$brandPreview['html']);
        self::assertSame(1,substr_count($brandPreview['html'],'<img'));
        foreach(['http://','?uid','email-icon08','tracker.invalid','data:image','srcset','onerror','position:fixed','evil()','<svg'] as $blocked)
            self::assertStringNotContainsString($blocked,$brandPreview['html']);
        self::assertSame('Andy',$brandPreview['text']);
        $this->postJson($target.'/preview',$brandPreview)->assertOk()->assertJsonPath('html',$brandPreview['html'])->assertJsonPath('text',$brandPreview['text']);

        $saved=$this->postJson($target,['html'=>$safe['html'],'text'=>$safe['text'],'revision'=>$list['revision']])->assertOk()->json();
        $this->getJson('/mail/signatures/current/'.self::MAILBOX)->assertOk()->assertJsonPath('html',$saved['html'])->assertHeaderContains('Cache-Control','no-store');
        $namespace='mail.signature.v1.'.hash('sha256','staff@example.test');
        $raw=\Illuminate\Support\Facades\DB::table('user_ui_preferences')->where('namespace',$namespace)->value('value');
        self::assertStringNotContainsString('Unique fixture signature',(string)$raw);
        $this->getJson('/ui/preferences/'.$namespace)->assertForbidden();
        $this->putJson('/ui/preferences/'.$namespace,['value'=>['sealed'=>'forged']])->assertForbidden();
        $this->getJson('/ui/preferences/'.strtoupper($namespace))->assertForbidden();
        $this->putJson('/ui/preferences/'.strtoupper($namespace),['value'=>['sealed'=>'forged']])->assertForbidden();
        $this->postJson($target,['html'=>'','text'=>'','revision'=>$list['revision']])->assertStatus(409);
        $this->actingAs($b)->getJson($url)->assertOk()->assertJsonCount(0,'signatures');
        $this->actingAs($b)->postJson($target,['html'=>'','text'=>'','revision'=>$saved['revision']])->assertForbidden();
        $this->actingAs($a)->postJson($target,['html'=>'','text'=>'','revision'=>$saved['revision']])->assertOk()->assertJsonPath('html','');
        $authorized=false;
        $this->getJson('/mail/signatures/current/'.self::MAILBOX)->assertForbidden();
        $this->postJson($target,['html'=>'','text'=>'','revision'=>$saved['revision']])->assertForbidden();
        Http::assertNotSent(fn($r)=>$r->method()==='POST');
    }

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

    public function test_queued_authentication_is_not_reported_as_successful_login(): void
    {
        $this->pilot();
        $owner=User::factory()->create(['is_active'=>true]);
        Http::fake([
            'http://127.0.0.1:19876/v1/settings'=>Http::response(['admin'=>false,'mailboxes'=>[$this->mailbox([
                'auth_state'=>'queued','auth_imap'=>false,'auth_smtp'=>false,'password'=>'fixture-secret',
            ])],'shared'=>[]]),
            'http://127.0.0.1:19876/v1/mailboxes/'.self::MAILBOX.'/test'=>Http::response(['auth_state'=>'queued','job_id'=>str_repeat('f',32)]),
        ]);
        $this->actingAs($owner)->postJson('/account/mailboxes/'.self::MAILBOX.'/test',[])
            ->assertStatus(202)->assertJsonPath('auth_state','queued')->assertJsonMissingPath('imap')->assertJsonMissingPath('job_id');
        $this->getJson('/account/mailboxes/data')->assertOk()->assertJsonPath('mailboxes.0.auth_state','queued')
            ->assertJsonPath('mailboxes.0.auth_imap',false)->assertJsonPath('mailboxes.0.enabled',false)->assertDontSee('fixture-secret');
    }

    public function test_production_settings_pilot_requires_exact_operator_private_file_and_mailbox(): void
    {
        if (! function_exists('posix_geteuid')) $this->markTestSkipped('POSIX owner verification required');
        $owner=User::factory()->create(['is_active'=>true]);
        $other=User::factory()->create(['is_active'=>true]);
        $dir=realpath(sys_get_temp_dir()).'/mail-production-pilot-'.bin2hex(random_bytes(12));
        mkdir($dir,0700);
        $key=$dir.'/key';$ca=$dir.'/ca.pem';
        file_put_contents($key,random_bytes(32));chmod($key,0600);
        file_put_contents($ca,'synthetic-fixture-ca');chmod($ca,0600);
        $old=app()->environment();
        try {
            app()->instance('env','production');
            config([
                'byl_mail_center.pilot'=>false,
                'byl_mail_center.production_settings'=>false,
                'byl_mail_center.production_actor'=>'erp-'.$owner->id,
                'byl_mail_center.production_address'=>'pilot@example.test',
                'byl_mail_center.transport'=>'private_tls',
                'byl_mail_center.endpoint'=>'https://100.99.21.57:18746',
                'byl_mail_center.private_peer'=>'100.99.21.57',
                'byl_mail_center.private_ca'=>$ca,
                'byl_mail_center.signing_key'=>'',
                'byl_mail_center.signing_key_file'=>$key,
            ]);
            Http::preventStrayRequests();
            Http::fake([
                'https://100.99.21.57:18746/v1/settings'=>Http::response(['admin'=>false,'mailboxes'=>[],'shared'=>[]]),
                'https://100.99.21.57:18746/v1/settings/provision'=>Http::response(['enabled'=>false],201),
            ]);
            $data=['address'=>'pilot@example.test','password'=>'fixture-only','kind'=>'personal','sync_days'=>30];
            $gateway=app(\App\Modules\Identity\Application\MailCenterSettingsGateway::class);
            $this->assertSame(503,$gateway->call($owner,'GET','/v1/settings')['status']);
            $this->assertSame(503,$gateway->call($owner,'POST','/v1/settings/provision',$data)['status']);
            Http::assertNothingSent();
            config(['byl_mail_center.production_settings'=>true]);
            $this->assertSame(503,$gateway->call($other,'POST','/v1/settings/provision',$data)['status']);
            $this->assertSame(403,$gateway->call($owner,'POST','/v1/settings/provision',array_replace($data,['address'=>'other@example.test']))['status']);
            $this->assertSame(403,$gateway->call($owner,'POST','/v1/settings/provision',array_replace($data,['sync_days'=>90]))['status']);
            $this->assertSame(200,$gateway->call($owner,'GET','/v1/settings')['status']);
            $this->assertSame(201,$gateway->call($owner,'POST','/v1/settings/provision',$data)['status']);
            Http::assertSentCount(2);
            Http::assertSent(fn ($r)=>$r->hasHeader('X-BYL-Actor','erp-'.$owner->id) && $r->hasHeader('X-BYL-Signature'));
            config(['byl_mail_center.signing_key_file'=>'','byl_mail_center.signing_key'=>base64_encode(random_bytes(32))]);
            $this->assertSame(503,$gateway->call($owner,'POST','/v1/settings/provision',$data)['status']);
            Http::assertSentCount(2);
        } finally {
            app()->instance('env',$old);
            unlink($key);unlink($ca);rmdir($dir);
        }
    }

    public function test_workspace_read_projection_and_cursor_validation(): void
    {
        $this->pilot();
        $u=User::factory()->create(['is_active'=>true]);
        $base='http://127.0.0.1:19876/v1/mailboxes/'.self::MAILBOX;
        Http::fake([
            $base.'/folders/inbox/5/20'=>Http::response(['items'=>[['id'=>str_repeat('c',32),'subject'=>'Fixture']],'next'=>null]),
            $base.'/messages/'.str_repeat('c',32)=>Http::response(['subject'=>'Fixture','text'=>'Plain text','attachments'=>[]]),
            $base.'/messages/'.str_repeat('c',32).'/attachments/1'=>Http::response(['content_type'=>'application/octet-stream','data'=>base64_encode('fixture bytes')]),
        ]);
        $path='/account/mailboxes/'.self::MAILBOX.'/workspace';
        $this->actingAs($u)->getJson($path.'/folders/inbox?epoch=5&before=20')->assertStatus(409);
        Http::assertNothingSent();
        config(['byl_mail_center.workspace_pilot'=>true]);
        $this->getJson($path.'/folders/inbox?epoch=5&before=20')->assertOk()->assertJsonPath('items.0.subject','Fixture');
        $this->getJson($path.'/folders/inbox?epoch=5')->assertStatus(422);
        $this->getJson($path.'/messages/'.str_repeat('c',32))->assertOk()->assertJsonPath('text','Plain text');
        $this->get($path.'/messages/'.str_repeat('c',32).'/attachments/1')->assertOk()
            ->assertHeader('Content-Type','application/octet-stream')->assertSee('fixture bytes');
        Http::assertSentCount(3);
        Http::assertSent(fn ($r)=>$r->hasHeader('X-BYL-Actor','erp-'.$u->id) && $r->hasHeader('X-BYL-Signature'));
    }

    public function test_explicit_read_marks_only_after_authorized_open_and_unread_search_is_scoped(): void
    {
        $this->pilot();
        config(['byl_mail_center.workspace_pilot'=>true]);
        $user=User::factory()->create(['is_active'=>true]);
        $id=str_repeat('c',32);
        $bad=str_repeat('d',32);
        $base='http://127.0.0.1:19876/v1/mailboxes/'.self::MAILBOX;
        Http::fake([
            '*/v1/settings'=>Http::response(['mailboxes'=>[$this->mailbox(['read'=>true])]]),
            $base.'/messages/'.$id=>Http::response(['subject'=>'Fixture','text'=>'Plain text','attachments'=>[]]),
            $base.'/messages/'.$bad=>Http::response([],403),
            $base.'/folders/all_mail/search'=>Http::response(['items'=>[],'total'=>0,'next'=>null]),
        ]);
        $path='/account/mailboxes/'.self::MAILBOX.'/workspace';
        $this->actingAs($user)->getJson($path.'/messages/'.$id)->assertOk()->assertJsonPath('unread',true);
        $this->assertDatabaseCount('mail_center_read_marks',0);
        $this->postJson($path.'/messages/'.$bad.'/read-state',['read'=>true])->assertForbidden();
        $this->assertDatabaseCount('mail_center_read_marks',0);
        $this->postJson($path.'/messages/'.$id.'/read-state',['read'=>true])->assertOk()->assertJsonPath('unread',false);
        $this->postJson($path.'/messages/'.$id.'/read-state',['read'=>true])->assertOk()->assertJsonPath('unread',false);
        $this->assertDatabaseCount('mail_center_read_marks',1);
        $this->getJson($path.'/messages/'.$id)->assertJsonPath('unread',false);
        $this->postJson($path.'/folders/all_mail/search',['query'=>'','page'=>0,'limit'=>20,'sort'=>'desc','unread_only'=>true])->assertOk();
        Http::assertSent(fn($request)=>str_ends_with($request->url(),'/folders/all_mail/search') && $request['read_ids']===[$id]);
        $this->postJson($path.'/messages/'.$id.'/read-state',['read'=>false])->assertOk()->assertJsonPath('unread',true);
        $this->assertDatabaseCount('mail_center_read_marks',0);
    }

    public function test_workspace_send_uses_canonical_actor_and_reports_queued_not_sent(): void
    {
        $this->pilot();
        config(['byl_mail_center.workspace_pilot'=>true]);
        $u=User::factory()->create(['is_active'=>true]);
        $path='/v1/mailboxes/'.self::MAILBOX.'/outbox';
        Http::fake(['http://127.0.0.1:19876'.$path=>Http::response(['id'=>str_repeat('b',32),'status'=>'queued'],202)]);
        $url='/account/mailboxes/'.self::MAILBOX.'/workspace/outbox';
        $this->actingAs($u)->postJson($url,['actor'=>'erp-999','idempotency_key'=>'fixture-one',
            'message'=>['to'=>['recipient@example.test'],'subject'=>'Fixture','body'=>'Fixture only']])
            ->assertStatus(202)->assertJsonPath('status','queued');
        Http::assertSent(fn ($r)=>$r->hasHeader('X-BYL-Actor','erp-'.$u->id) && $r->hasHeader('X-BYL-Signature')
            && $r['idempotency_key']==='fixture-one' && !isset($r['actor']) && !isset($r['message']['from']));
        $this->postJson($url,['idempotency_key'=>'fixture-two','message'=>['to'=>['recipient@example.test'],
            'subject'=>'Fixture','body'=>'Fixture only','from'=>'other@example.test']])->assertStatus(422);
        Http::assertSentCount(1);
    }

    public function test_inline_image_gate_keeps_legacy_attachments_and_rejects_unpaired_metadata(): void
    {
        $this->pilot();
        config(['byl_mail_center.workspace_pilot'=>true, 'byl_mail_center.inline_images_enabled'=>false]);
        $u=User::factory()->create(['is_active'=>true]);
        $path='/v1/mailboxes/'.self::MAILBOX.'/outbox';
        Http::fake(['http://127.0.0.1:19876'.$path=>Http::response(['id'=>str_repeat('b',32),'status'=>'queued'],202)]);
        $url='/account/mailboxes/'.self::MAILBOX.'/workspace/outbox';
        $cid='byl-'.str_repeat('a',32).'@inline.local';
        $message=['to'=>['recipient@example.test'],'subject'=>'Fixture','body'=>'[image]',
            'body_html'=>'<div><img src="cid:'.$cid.'"></div>',
            'attachments'=>[['name'=>'pixel.png','data'=>'YQ==','cid'=>$cid,'mime'=>'image/png']]];
        $this->actingAs($u)->postJson($url,['idempotency_key'=>'inline-one','message'=>$message])->assertStatus(422);
        Http::assertNothingSent();
        config(['byl_mail_center.inline_images_enabled'=>true]);
        $unpaired=$message;unset($unpaired['attachments'][0]['mime']);
        $this->postJson($url,['idempotency_key'=>'inline-two','message'=>$unpaired])->assertStatus(422);
        $this->postJson($url,['idempotency_key'=>'inline-three','message'=>$message])->assertStatus(202);
        Http::assertSent(fn($r)=>$r['message']['attachments'][0]['cid']===$cid && $r['message']['attachments'][0]['mime']==='image/png');
        config(['byl_mail_center.inline_images_enabled'=>false]);
        $legacy=$message;unset($legacy['body_html'],$legacy['attachments'][0]['cid'],$legacy['attachments'][0]['mime']);
        $this->postJson($url,['idempotency_key'=>'legacy','message'=>$legacy])->assertStatus(202);
        Http::assertSentCount(2);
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
