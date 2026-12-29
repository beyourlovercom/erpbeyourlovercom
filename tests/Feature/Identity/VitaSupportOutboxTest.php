<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Application\VitaSupportOutbox;
use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class VitaSupportOutboxTest extends TestCase
{
    use RefreshDatabase;

    private const BOX = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const JOB = 'cccccccccccccccccccccccccccccccc';
    private const URL = 'https://100.64.0.22:18444';
    private string $path;
    private string $oldEnv;
    private User $vita;
    private User $other;

    protected function setUp(): void
    {
        parent::setUp();
        if (! extension_loaded('curl') || ! function_exists('posix_geteuid')) {
            $this->markTestSkipped('private transport extensions unavailable');
        }
        $this->path = realpath(sys_get_temp_dir()).'/vita-send-'.bin2hex(random_bytes(8));
        mkdir($this->path, 0700);
        foreach (['sender'=>str_repeat('s', 32),'read'=>str_repeat('r', 32),'andy'=>str_repeat('a', 32),'ca.pem'=>'pinned fixture'] as $file=>$value) {
            file_put_contents($this->path.'/'.$file, $value);
            chmod($this->path.'/'.$file, 0600);
        }
        $this->oldEnv = app()->environment();
        $this->app->instance('env','production');
        $this->vita = User::factory()->create(['is_active' => true]);
        $this->other = User::factory()->create(['is_active' => true]);
        config(['support_triage.enabled'=>true, 'support_triage.mailbox'=>self::BOX, 'support_triage.vita_actor_id'=>$this->vita->id,
            'byl_mail_center.support_workspace'=>true,'byl_mail_center.pilot'=>false,
            'byl_mail_center.endpoint'=>'https://100.64.0.22:18442','byl_mail_center.signing_key_file'=>$this->path.'/andy',
            'byl_mail_center.support_read'=>['endpoint'=>'https://100.64.0.22:18443','signing_key_file'=>$this->path.'/read',
                'private_peer'=>'100.64.0.22','private_ca'=>$this->path.'/ca.pem'],
            'byl_mail_center.support_sender'=>['enabled'=>true,'endpoint'=>self::URL,'signing_key_file'=>$this->path.'/sender',
                'private_peer'=>'100.64.0.22','private_ca'=>$this->path.'/ca.pem']]);
    }

    protected function tearDown(): void
    {
        if (isset($this->path)) {
            foreach (['sender','read','andy','ca.pem'] as $file) unlink($this->path.'/'.$file);
            rmdir($this->path);
        }
        if (isset($this->oldEnv)) $this->app->instance('env',$this->oldEnv);
        parent::tearDown();
    }

    private function outboxPath(): string { return '/v1/mailboxes/'.self::BOX.'/outbox'; }

    private function attestation(array $overrides = []): array
    {
        return $overrides + ['capabilities'=>['send'=>true],'sender'=>'vita@beyourlover.com',
            'actor'=>'erp-'.$this->vita->id,'mailbox'=>self::BOX,'jobs'=>[]];
    }

    private function draft(): array
    {
        return ['idempotency_key'=>'same-idempotency','reply_to'=>self::JOB,'message'=>[
            'to'=>['fixture@example.invalid'],'subject'=>'Confirmed HTML','body'=>'fixture','body_html'=>'<div>fixture</div>']];
    }

    public function test_vita_signature_key_is_actual_sender_not_support_physical_mailbox(): void
    {
        Http::fake([self::URL.'/*'=>Http::response($this->attestation())]);
        $url='/mail/settings/signatures';
        $this->withSession(['_token'=>'synthetic-signature-csrf'])->withHeader('X-CSRF-TOKEN','synthetic-signature-csrf');
        $signature=$this->actingAs($this->vita)->getJson($url)->assertOk()
            ->assertJsonPath('signatures.0.sender','vita@beyourlover.com')->json('signatures.0');
        $this->postJson($url.'/'.$signature['key'],['html'=>'<b>Vita fixture</b>','text'=>'Vita fixture','revision'=>$signature['revision']])
            ->assertOk()->assertJsonPath('sender','vita@beyourlover.com');
        $this->getJson('/mail/signatures/current/'.self::BOX)->assertOk()->assertJsonPath('html','<b>Vita fixture</b>');
        $this->actingAs($this->other)->getJson('/mail/signatures/current/'.self::BOX)->assertForbidden();
        $this->postJson($url.'/'.$signature['key'],['html'=>'','text'=>'','revision'=>$signature['revision']])->assertForbidden();
        Http::assertNotSent(fn($r)=>$r->method()==='POST');
    }

    public function test_support_manual_sync_is_only_the_existing_vita_inbox_task(): void
    {
        $prefix = '/v1/mailboxes/'.self::BOX.'/sync/';
        $endpoint = (string) config('byl_mail_center.support_read.endpoint');
        Http::fake(function (Request $x) {
            return Http::response(['state'=>$x->method()==='POST'?'queued':'idle','completed'=>0],$x->method()==='POST'?202:200);
        });
        $g = app(\App\Modules\Identity\Application\MailCenterSettingsGateway::class);
        self::assertSame(200,$g->call($this->vita,'GET',$prefix.'inbox')['status']);
        self::assertSame(202,$g->call($this->vita,'POST',$prefix.'inbox')['status']);
        self::assertSame(403,$g->call($this->vita,'POST',$prefix.'sent')['status']);
        self::assertSame(403,$g->call($this->vita,'POST',$prefix.'inbox',['task'=>'other'])['status']);
        self::assertSame(403,$g->call($this->vita,'POST','/v1/mailboxes/'.str_repeat('a',32).'/sync/inbox')['status']);
        self::assertNotSame(200,$g->call($this->other,'GET',$prefix.'inbox')['status']);
        $this->other->update(['permission_mode'=>'custom']);
        $permission = \App\Models\Permission::query()->firstOrCreate(['key'=>'system.permissions.manage'],['label'=>'Manage permissions']);
        $this->other->customPermissions()->attach($permission);
        $admin = $this->other->fresh();
        config(['byl_mail_center.support_read.admin_actor'=>'erp-'.$admin->id]);
        self::assertTrue($g->adminSupportWorkspaceEnabled($admin,self::BOX));
        self::assertSame(403,$g->call($admin,'GET',$prefix.'inbox')['status']);
        self::assertSame(403,$g->call($admin,'POST',$prefix.'inbox')['status']);
        Http::assertSentCount(2);
        Http::assertSent(fn(Request $x)=>$x->method()==='POST' && $x->url()===$endpoint.$prefix.'inbox'
            && $x->hasHeader('X-BYL-Actor','erp-'.$this->vita->id) && $x->body()==='{}');
        $url='/account/mailboxes/'.self::BOX.'/workspace/sync/';
        $this->withSession(['_token'=>'support-sync-csrf'])->withHeader('X-CSRF-TOKEN','support-sync-csrf');
        $this->actingAs($this->vita)->postJson($url.'inbox',['task'=>'forbidden'])->assertStatus(422);
        $this->postJson($url.'sent',[])->assertForbidden();
        Http::assertSentCount(2);
    }

    public function test_default_off_and_separately_pinned_sender_never_route_to_other_services(): void
    {
        Http::fake();
        $g = app(VitaSupportOutbox::class);
        config(['byl_mail_center.support_sender.enabled'=>false]);
        self::assertSame(403, $g->call($this->vita,self::BOX,'POST',null,$this->draft())['status']);
        config(['byl_mail_center.support_sender.enabled'=>true]);
        self::assertSame(403, $g->call($this->other,self::BOX,'GET')['status']);
        self::assertSame(403, $g->call($this->vita,str_repeat('a',32),'GET')['status']);
        self::assertSame(403, $g->call($this->vita,self::BOX,'POST',null,$this->draft()+['from'=>'andy@beyourlover.com'])['status']);
        $draft = $this->draft();
        $draft['message']['attachments'] = [['name'=>'a','data'=>'YQ==']];
        self::assertSame(403, $g->call($this->vita,self::BOX,'POST',null,$draft)['status']);
        config(['byl_mail_center.support_sender.endpoint'=>config('byl_mail_center.support_read.endpoint')]);
        self::assertSame(503, $g->call($this->vita,self::BOX,'GET')['status']);
        config(['byl_mail_center.support_sender.endpoint'=>self::URL]);
        file_put_contents($this->path.'/sender',str_repeat('a',32));
        self::assertSame(503, $g->call($this->vita,self::BOX,'GET')['status']);
        Http::assertNothingSent();
    }

    public function test_misbound_attestation_prevents_write_and_readiness(): void
    {
        Http::fake([self::URL.'/*'=>Http::response($this->attestation(['sender'=>'support@beyourlover.com']))]);
        $g = app(VitaSupportOutbox::class);
        self::assertFalse($g->live($this->vita,self::BOX));
        self::assertSame(503, $g->call($this->vita,self::BOX,'POST',null,$this->draft())['status']);
        Http::assertSentCount(2);
        Http::assertNotSent(fn (Request $x) => $x->method()==='POST');
    }

    public function test_owner_bound_vita_submits_and_reads_receipts_on_separate_signed_outbox(): void
    {
        $job = ['id'=>self::JOB,'state'=>'accepted','private_field'=>'no leakage',
            'to'=>['fixture@example.invalid', 'not an address'], 'created_at'=>1797591600, 'accepted_at'=>1797591900,
            'format'=>'html','body_html'=>'<div>fixture</div>','text'=>'fixture'];
        Http::fake(function (Request $x) use ($job) {
            if ($x->method()==='POST') return Http::response(['id'=>self::JOB,'status'=>'submitted'],202);
            if (str_ends_with($x->url(),'/'.self::JOB)) return Http::response($job);
            return Http::response($this->attestation(['jobs'=>[$job]]));
        });
        $g = app(VitaSupportOutbox::class);
        $list=$g->call($this->vita,self::BOX,'GET');
        self::assertSame('accepted',$list['data']['items'][0]['state']);
        self::assertArrayNotHasKey('private_field',$list['data']['items'][0]);
        self::assertSame('fixture@example.invalid', $list['data']['items'][0]['to']);
        self::assertSame(gmdate(DATE_RFC2822, 1797591900), $list['data']['items'][0]['date_header']);
        $detail=$g->call($this->vita,self::BOX,'GET',self::JOB);
        self::assertSame(200,$detail['status']);
        self::assertSame('<div>fixture</div>',$detail['data']['body_html']);
        self::assertSame('html',$detail['data']['format']);
        $send=$g->call($this->vita,self::BOX,'POST',null,$this->draft());
        self::assertSame(['status'=>202,'data'=>['id'=>self::JOB,'status'=>'submitted']],$send);
        Http::assertSentCount(5);
        Http::assertSent(fn (Request $x) => $x->method()==='POST' && $x->url()===self::URL.$this->outboxPath()
            && $x->hasHeader('X-BYL-Actor','erp-'.$this->vita->id) && $x->hasHeader('X-BYL-Signature')
            && $x['idempotency_key']==='same-idempotency' && $x['message']['body_html']==='<div>fixture</div>' && !isset($x['message']['from']));
    }
    public function test_source_quote_capability_is_explicit_and_exact_before_provider_claim():void
    {
        $cap=false;$source=str_repeat('d',32);$manifest=$this->draft();
        $manifest['reply_to']=$source;$manifest['quote_source']=$source;
        $manifest['message']['body_html']='<div>Reply</div><blockquote><img src="cid:byl-quote-'.str_repeat('a',64).'@inline.local"></blockquote>';
        Http::fake(function(Request $x)use(&$cap){
            if($x->method()==='POST')return Http::response(['id'=>self::JOB,'status'=>'queued'],202);
            return Http::response($this->attestation(['capabilities'=>['send'=>true,'source_quote_images'=>$cap],
                'receipt_evidence'=>[],'receipt_evidence_truncated'=>false]));
        });
        $g=app(VitaSupportOutbox::class);
        $this->assertFalse($g->call($this->vita,self::BOX,'GET')['data']['source_quote_images']);
        config(['mail-native.vita_source_quote_images_enabled'=>false]);$cap=true;
        $this->assertSame(422,$g->call($this->vita,self::BOX,'POST',null,$manifest)['status']);
        config(['mail-native.vita_source_quote_images_enabled'=>true]);$cap=false;
        $this->assertSame(422,$g->call($this->vita,self::BOX,'POST',null,$manifest)['status']);
        $cap=true;
        $this->assertTrue($g->call($this->vita,self::BOX,'GET')['data']['source_quote_images']);
        $bad=$manifest;$bad['quote_source']=str_repeat('e',32);
        $this->assertSame(422,$g->call($this->vita,self::BOX,'POST',null,$bad)['status']);
        $this->assertDatabaseCount('mail_center_action_intents',0);
        Http::assertNotSent(fn(Request $x)=>$x->method()==='POST');
        $this->assertSame(202,$g->call($this->vita,self::BOX,'POST',null,$manifest)['status']);
        Http::assertSent(fn(Request $x)=>$x->method()==='POST' && $x['quote_source']===$source && $x['reply_to']===$source
            && !isset($x['message']['attachments']) && str_contains($x['message']['body_html'],'cid:byl-quote-'));
        $this->assertDatabaseCount('mail_center_action_intents',1);
    }

    public function test_sanitized_failure_metadata_only(): void
    {
        $job=['id'=>self::JOB,'state'=>'failed','failure_reason'=>'smtp_rcpt','smtp_code'=>550,
            'error'=>'PRIVATE provider detail','subject'=>'fixture','to'=>['fixture@example.invalid']];
        Http::fake(function (Request $x) use (&$job) {
            return Http::response(str_ends_with($x->url(),'/'.self::JOB) ? $job : $this->attestation(['jobs'=>[$job]]));
        });
        $g=app(VitaSupportOutbox::class);
        $list=$g->call($this->vita,self::BOX,'GET')['data']['items'][0];
        self::assertSame('smtp_rcpt',$list['failure_reason']);
        self::assertSame(550,$list['smtp_code']);
        self::assertArrayNotHasKey('error',$list);
        $detail=$g->call($this->vita,self::BOX,'GET',self::JOB)['data'];
        self::assertSame('smtp_rcpt',$detail['failure_reason']);
        $job=array_replace($job,['failure_reason'=>'private@example.invalid','smtp_code'=>999]);
        $invalid=$g->call($this->vita,self::BOX,'GET')['data']['items'][0];
        self::assertNull($invalid['failure_reason']);self::assertNull($invalid['smtp_code']);
    }

    public function test_future_reply_receipt_is_scoped_and_requires_explicit_acceptance_time(): void
    {
        config(['ticket_os.support_mail_integration_enabled'=>true, 'ticket_os.support_reply_receipts_enabled'=>true]);
        $source = str_repeat('d', 32);
        $other = str_repeat('e', 32);
        $historical = str_repeat('f', 32);
        \Illuminate\Support\Facades\DB::table('support_mail_index')->insert([
            ['id'=>$source, 'received_at'=>1797591500, 'direction'=>'inbox', 'subject'=>'Parent'],
            ['id'=>$other, 'received_at'=>1797591500, 'direction'=>'inbox', 'subject'=>'Other'],
        ]);
        $phase = 'initial';
        Http::fake(function (Request $x) use (&$phase, $historical) {
            if ($x->method()==='POST') return Http::response(['id'=>self::JOB, 'status'=>'submitted'],202);
            $jobs = [['id'=>$historical,'state'=>'accepted','accepted_at'=>1797591550]];
            if ($phase==='without_time') $jobs[]=['id'=>self::JOB,'state'=>'accepted','created_at'=>1797591500];
            if ($phase==='accepted') $jobs[]=['id'=>self::JOB,'state'=>'accepted','accepted_at'=>1797591900];
            return Http::response($this->attestation(['jobs'=>$jobs]));
        });
        $gateway=app(VitaSupportOutbox::class);
        $draft=$this->draft();
        $draft['reply_to']=$source;
        self::assertSame(202,$gateway->call($this->vita,self::BOX,'POST',null,$draft)['status']);
        $this->assertDatabaseHas('support_reply_receipts',[
            'mailbox'=>self::BOX,'actor_id'=>$this->vita->id,'source_message_id'=>$source,'job_id'=>self::JOB,'accepted_at'=>null]);
        $this->assertDatabaseCount('support_reply_receipts',1); // No historical or guessed join.
        $phase='without_time';
        self::assertSame(200,$gateway->call($this->vita,self::BOX,'GET')['status']);
        $this->assertDatabaseHas('support_reply_receipts',['job_id'=>self::JOB,'accepted_at'=>null]);
        $phase='accepted';
        self::assertSame(200,$gateway->call($this->vita,self::BOX,'GET')['status']);
        $this->assertDatabaseHas('support_reply_receipts',['job_id'=>self::JOB,'accepted_at'=>1797591900]);
        $projection=app(\App\Modules\Support\Application\SupportReplyReceipts::class);
        $projection->remember($this->vita,self::BOX,$other,['id'=>self::JOB,'state'=>'submitted'],false);
        $projection->remember($this->vita,self::BOX,$other,['id'=>$historical,'state'=>'accepted','accepted_at'=>1797591800],false);
        $projection->observe($this->other,self::BOX,[['id'=>self::JOB,'state'=>'accepted','accepted_at'=>1797592000]]);
        $projection->observe($this->vita,str_repeat('a',32),[['id'=>self::JOB,'state'=>'accepted','accepted_at'=>1797592000]]);
        $this->assertDatabaseHas('support_reply_receipts',['job_id'=>self::JOB,'source_message_id'=>$source,'accepted_at'=>1797591900]);
        $this->assertDatabaseCount('support_reply_receipts',1);
    }

    public function test_workspace_renders_vita_identity_only_when_sender_capability_is_live(): void
    {
        $this->withoutVite();
        $live = true;
        $read = config('byl_mail_center.support_read.endpoint');
        Http::fake([
            $read.'/v1/settings' => Http::response(['mailboxes'=>[['id'=>self::BOX,'address'=>'support@beyourlover.com','read'=>true,'enabled'=>true]]]),
            self::URL.$this->outboxPath() => function () use (&$live) {
                return Http::response($this->attestation(['capabilities'=>['send'=>$live]]));
            },
        ]);
        $this->actingAs($this->vita)->get('/mail/workspace/'.self::BOX)->assertOk()
            ->assertInertia(fn (\Inertia\Testing\AssertableInertia $p) => $p
                ->where('account.address','support@beyourlover.com')->where('account.send_address','vita@beyourlover.com')
                ->where('account.send',true)->where('account.manage',false)->where('account.support_readonly',true));
        Http::assertSentCount(2);
        $live = false;
        $this->get('/mail/workspace/'.self::BOX)->assertOk()
            ->assertInertia(fn (\Inertia\Testing\AssertableInertia $p) => $p
                ->where('account.send',false)->missing('account.send_address'));
        Http::assertNotSent(fn (Request $x) => $x->method()!=='GET');
    }

    public function test_status_icons_use_only_scoped_future_verified_jobs_and_forward_source_never_leaves_erp(): void
    {
        $source=str_repeat('d',32);$other=str_repeat('e',32);$forward=str_repeat('a',32);$history=str_repeat('f',32);
        $phase=0;
        Http::fake(function(Request $x) use (&$phase,$forward,$history) {
            if(str_contains($x->url(),'/messages/'))return Http::response(['id'=>$forward,'subject'=>'Synthetic'],200);
            if($x->method()==='POST') {
                $this->assertArrayNotHasKey('forward_source',$x->data());
                $id=$phase===0?self::JOB:str_repeat('9',32);
                return Http::response(['id'=>$id,'status'=>'submitted'],202);
            }
            $jobs=[['id'=>$history,'status'=>'accepted','accepted_at'=>1797591000]];
            if($phase>=1)$jobs[]=['id'=>self::JOB,'status'=>$phase===1?'failed':'accepted','accepted_at'=>$phase>=2?1797591900:null];
            if($phase>=3)$jobs[]=['id'=>str_repeat('9',32),'status'=>$phase===3?'accepted':'failed','accepted_at'=>$phase===3?1797592100:null];
            return Http::response($this->attestation(['jobs'=>$jobs]));
        });
        $svc=app(\App\Modules\Identity\Application\MailCenterStatus::class);
        $gateway=app(VitaSupportOutbox::class);$draft=$this->draft();$draft['reply_to']=$source;
        self::assertSame(202,$gateway->call($this->vita,self::BOX,'POST',null,$draft)['status']);
        $p=$svc->project($this->vita,self::BOX,[$source,$other]);self::assertTrue($p[$source]['send_pending']);self::assertNull($p[$source]['reply_accepted_at']);self::assertTrue($p[$other]['reply_unknown']);
        $draftBad=$draft;$draftBad['reply_to']=$other;self::assertSame(409,$gateway->call($this->vita,self::BOX,'POST',null,$draftBad)['status']);
        $phase=1;$gateway->call($this->vita,self::BOX,'GET');$p=$svc->project($this->vita,self::BOX,[$source]);self::assertTrue($p[$source]['send_failed']);self::assertNull($p[$source]['reply_accepted_at']);
        $phase=2;$gateway->call($this->vita,self::BOX,'GET');self::assertSame([$source],$svc->filterIds($this->vita,self::BOX,'replied'));
        unset($draft['reply_to']);$draft['idempotency_key']='forward-fixture';self::assertSame(202,$gateway->call($this->vita,self::BOX,'POST',null,$draft,$forward)['status']);
        $phase=3;$gateway->call($this->vita,self::BOX,'GET');$p=$svc->project($this->vita,self::BOX,[$source,$forward,$other]);self::assertSame(1797591900,$p[$source]['reply_accepted_at']);self::assertSame(1797592100,$p[$forward]['forward_accepted_at']);self::assertNull($p[$forward]['reply_accepted_at']);
        self::assertSame([$forward],$svc->filterIds($this->vita,self::BOX,'forwarded'));
        $phase=4;$gateway->call($this->vita,self::BOX,'GET');self::assertSame(1797592100,$svc->project($this->vita,self::BOX,[$forward])[$forward]['forward_accepted_at']);
        $svc->remember($this->vita,self::BOX,$other,'reply',['id'=>$history,'status'=>'accepted','accepted_at'=>1797591000],false);
        $svc->observe($this->other,self::BOX,[['id'=>self::JOB,'status'=>'accepted','accepted_at'=>1797592200]]);
        $this->assertDatabaseCount('mail_center_action_receipts',2);
        self::assertTrue($svc->star($this->vita,self::BOX,$source,true));self::assertSame([$source],$svc->filterIds($this->vita,self::BOX,'star'));self::assertSame([],$svc->project($this->other,self::BOX,[$source]));
        self::assertFalse($svc->star($this->vita,self::BOX,$source,false));
    }

    public function test_status_filter_and_batch_star_are_scoped_to_actual_authorized_mailbox_and_source():void
    {
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class);
        $source=str_repeat('d',32);$inaccessible=str_repeat('e',32);$sent=str_repeat('f',32);
        $svc=app(\App\Modules\Identity\Application\MailCenterStatus::class);
        $svc->remember($this->vita,self::BOX,$source,'reply',['id'=>self::JOB,'status'=>'queued'],false);
        $svc->observe($this->vita,self::BOX,[['id'=>self::JOB,'status'=>'accepted','accepted_at'=>1797591900]]);
        Http::fake(function(Request $x)use($source,$inaccessible,$sent){
            if(str_ends_with($x->url(),'/outbox'))return Http::response($this->attestation(['jobs'=>[['id'=>self::JOB,'status'=>'accepted','accepted_at'=>1797591900]]]));
            if(str_contains($x->url(),'/folders/'))return Http::response(['items'=>array_map(fn($id)=>['id'=>$id,'folder'=>$id===$sent?'sent':'inbox'],
                array_values(array_intersect([$source,$sent],$x['include_ids']??[]))),'total'=>1,'next'=>null]);
            if(str_ends_with($x->url(),'/messages/'.$source))return Http::response(['id'=>$source]);
            return Http::response([],403);
        });
        $base='/account/mailboxes/'.self::BOX.'/workspace';
        $this->actingAs($this->vita)->postJson($base.'/folders/inbox/search',['query'=>'','page'=>0,'limit'=>20,'sort'=>'desc','status_filter'=>'replied'])
            ->assertOk()->assertJsonPath('items.0.id',$source)->assertJsonPath('items.0.reply_accepted_at',1797591900);
        Http::assertSent(fn(Request $x)=>str_ends_with($x->url(),'/folders/inbox/search')&&$x['include_ids']===[$source]);
        $this->postJson($base.'/messages/'.$source.'/star',['starred'=>true])->assertOk()->assertJsonPath('starred',true);
        $this->postJson($base.'/messages/'.$inaccessible.'/star',['starred'=>true])->assertForbidden();
        $this->postJson($base.'/bulk-read-state',['ids'=>[$source,$inaccessible,$sent],'read'=>true])->assertOk()->assertJsonPath('items.'.$source,false)->assertJsonPath('skipped',2);
        $this->assertDatabaseCount('mail_center_read_marks',1);
        $this->actingAs($this->other)->postJson($base.'/statuses',['ids'=>[$source]])->assertStatus(409);
        $this->assertDatabaseCount('mail_center_stars',1);
    }

    public function test_lost_post_receipt_recovers_exact_identity_without_resending():void
    {
        $source=str_repeat('d',32);$wrong=str_repeat('e',32);
        $draft=$this->draft();$draft['reply_to']=$source;
        $phase=0;
        Http::fake(function(Request $x)use(&$phase,$source,$wrong,$draft){
            if($x->method()==='POST')return Http::response([],503);
            $receipt=['id'=>self::JOB,'state'=>'accepted','accepted_at'=>1797591900,'request_hash'=>hash('sha256',$draft['idempotency_key']),'reply_to'=>$phase===1?$wrong:$source];
            return Http::response($this->attestation(['jobs'=>$phase===2?[$receipt]:[], 'receipt_evidence'=>$phase?[$receipt]:[]]));
        });
        $g=app(VitaSupportOutbox::class);$svc=app(\App\Modules\Identity\Application\MailCenterStatus::class);
        $this->assertSame(503,$g->call($this->vita,self::BOX,'POST',null,$draft)['status']);
        $phase=1;$g->call($this->vita,self::BOX,'GET');
        $this->assertDatabaseCount('mail_center_action_receipts',0);
        $phase=2;$sent=$g->call($this->vita,self::BOX,'GET');
        $this->assertSame(1797591900,$sent['data']['items'][0]['reply_accepted_at']);
        $this->assertArrayNotHasKey('request_hash',$sent['data']['items'][0]);
        $this->assertArrayNotHasKey('reply_to',$sent['data']['items'][0]);
        $this->assertSame(1797591900,$svc->project($this->vita,self::BOX,[$source])[$source]['reply_accepted_at']);
        $g->call($this->vita,self::BOX,'GET');
        $this->assertDatabaseCount('mail_center_action_receipts',1);
        $this->assertCount(1,Http::recorded(fn(Request $x)=>$x->method()==='POST'));
    }

    public function test_support_admin_cannot_change_shared_read_state_and_vita_status_returns_unread():void
    {
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class);
        $this->other->update(['permission_mode'=>'custom']);
        $perm=\App\Models\Permission::query()->firstOrCreate(['key'=>'system.permissions.manage'],['label'=>'Manage permissions']);
        $this->other->customPermissions()->attach($perm);
        $admin=$this->other->fresh();
        config(['byl_mail_center.support_read.admin_actor'=>'erp-'.$admin->id]);
        $source=str_repeat('d',32);
        \Illuminate\Support\Facades\DB::table('support_mail_index')->insert(['id'=>$source,'received_at'=>now()->timestamp,'direction'=>'inbox','subject'=>'Synthetic']);
        Http::fake(fn(Request $x)=>Http::response($this->attestation()));
        $base='/account/mailboxes/'.self::BOX.'/workspace';
        $this->actingAs($admin)->postJson($base.'/messages/'.$source.'/read-state',['read'=>true])->assertForbidden();
        $this->assertDatabaseCount('mail_center_read_marks',0);
        $this->actingAs($this->vita)->postJson($base.'/statuses',['ids'=>[$source]])->assertOk()->assertJsonPath('items.'.$source.'.unread',true);
        \Illuminate\Support\Facades\DB::table('mail_center_read_marks')->insert(['mailbox'=>self::BOX,'message'=>$source,'actor_id'=>$this->vita->id,'read_at'=>now()]);
        $this->postJson($base.'/statuses',['ids'=>[$source]])->assertOk()->assertJsonPath('items.'.$source.'.unread',false);
    }
    public function test_forward_recovery_requires_exact_hash_and_confirmed_acceptance():void
    {
        $svc=app(\App\Modules\Identity\Application\MailCenterStatus::class);
        $source=str_repeat('d',32);$key='synthetic-forward';$hash=hash('sha256',$key);
        $this->assertTrue($svc->claim($this->vita,self::BOX,$key,$source,'forward'));
        $base=['id'=>self::JOB,'state'=>'accepted','request_hash'=>$hash,'reply_to'=>null];
        $svc->observe($this->other,self::BOX,[$base+['accepted_at'=>1797591900]]);
        $svc->observe($this->vita,self::BOX,[array_replace($base,['request_hash'=>hash('sha256','wrong'),'accepted_at'=>1797591900])]);
        $this->assertDatabaseCount('mail_center_action_receipts',0);
        $svc->observe($this->vita,self::BOX,[$base]);
        $this->assertSame([], $svc->projectJobs($this->vita,self::BOX,[self::JOB]));
        $svc->observe($this->vita,self::BOX,[$base+['accepted_at'=>1797591900]]);
        $this->assertSame([self::JOB=>['forward_accepted_at'=>1797591900]],$svc->projectJobs($this->vita,self::BOX,[self::JOB]));
        $this->assertSame(1797591900,$svc->project($this->vita,self::BOX,[$source])[$source]['forward_accepted_at']);
    }
    public function test_exact_operation_recovery_preclaim_retry_and_racing_replay():void
    {
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class);
        $source=str_repeat('d',32);$phase='preflight_down';
        $draft=$this->draft();$draft['reply_to']=$source;
        $lookup=['idempotency_key'=>$draft['idempotency_key'],'kind'=>'reply','source_message_id'=>$source];
        Http::fake(function(Request $x)use(&$phase,$source,$draft){
            if($x->method()==='POST')return Http::response(['id'=>self::JOB,'status'=>'queued'],202);
            if($phase==='preflight_down')return Http::response([],503);
            $receipt=['id'=>self::JOB,'state'=>'accepted','accepted_at'=>1797591900,'request_hash'=>hash('sha256',$draft['idempotency_key']),'reply_to'=>$source];
            return Http::response($this->attestation(['jobs'=>[],'receipt_evidence'=>$phase==='accepted'?[$receipt]:[],
                'receipt_evidence_truncated'=>false]));
        });
        $base='/account/mailboxes/'.self::BOX.'/workspace/outbox';
        $this->actingAs($this->vita)->postJson($base,$draft)->assertStatus(503);
        $this->assertDatabaseCount('mail_center_action_intents',0);
        $phase='reachable';
        $this->postJson($base.'/recover',$lookup)->assertOk()->assertJsonPath('state','not_claimed');
        Http::assertNotSent(fn(Request $x)=>$x->method()==='POST');
        $this->postJson($base,$draft)->assertStatus(202)->assertJsonPath('status','queued');
        $this->assertDatabaseCount('mail_center_action_intents',1);
        $this->postJson($base.'/recover',$lookup)->assertOk()->assertJsonPath('state','unknown');
        $this->postJson($base,$draft)->assertStatus(202)->assertJsonPath('status','uncertain');
        $phase='accepted';
        $this->postJson($base.'/recover',$lookup)->assertOk()->assertJsonPath('state','accepted')
            ->assertJsonPath('id',self::JOB)->assertJsonPath('accepted_at',1797591900);
        $this->postJson($base,$draft)->assertStatus(202)->assertJsonPath('status','accepted');
        $this->assertCount(1,Http::recorded(fn(Request $x)=>$x->method()==='POST'));
        $this->actingAs($this->other)->postJson($base.'/recover',$lookup)->assertStatus(409);
    }
    public function test_operation_lost_post_unknown_does_not_grant_a_second_post():void
    {
        $source=str_repeat('d',32);$draft=$this->draft();$draft['reply_to']=$source;
        $lookup=['idempotency_key'=>$draft['idempotency_key'],'kind'=>'reply','source_message_id'=>$source];
        $phase='lost';
        Http::fake(function(Request $x)use(&$phase,$source,$draft){
            if($x->method()==='POST')return Http::response([],503);
            $receipt=['id'=>self::JOB,'state'=>'accepted','accepted_at'=>1797591900,'request_hash'=>hash('sha256',$draft['idempotency_key']),'reply_to'=>$phase==='wrong'?str_repeat('e',32):$source];
            return Http::response($this->attestation(['jobs'=>[],'receipt_evidence'=>$phase==='lost'?[]:[$receipt],
                'receipt_evidence_truncated'=>false]));
        });
        $g=app(VitaSupportOutbox::class);
        $this->assertSame(503,$g->call($this->vita,self::BOX,'POST',null,$draft)['status']);
        $this->assertSame('unknown',$g->call($this->vita,self::BOX,'GET',null,[],null,$lookup)['data']['state']);
        $this->assertSame('unknown',$g->call($this->vita,self::BOX,'GET',null,[],null,$lookup+['cancel_unclaimed'=>true])['data']['state']);
        $this->assertSame('uncertain',$g->call($this->vita,self::BOX,'POST',null,$draft)['data']['status']);
        $phase='wrong';
        $this->assertSame('unknown',$g->call($this->vita,self::BOX,'GET',null,[],null,$lookup)['data']['state']);
        $phase='accepted';
        $this->assertSame('accepted',$g->call($this->vita,self::BOX,'GET',null,[],null,$lookup)['data']['state']);
        $this->assertCount(1,Http::recorded(fn(Request $x)=>$x->method()==='POST'));
    }
    public function test_unclaimed_cancel_is_fenced_and_truncated_evidence_is_not_absence():void
    {
        $draft=$this->draft();
        $lookup=['idempotency_key'=>$draft['idempotency_key'],'kind'=>'reply','source_message_id'=>$draft['reply_to']];
        $truncated=true;$malformed=false;
        Http::fake(function(Request $x)use(&$truncated,&$malformed){
            return Http::response($this->attestation(['receipt_evidence'=>$malformed?[['invalid'=>true]]:[],
                'receipt_evidence_truncated'=>$truncated]));
        });
        $g=app(VitaSupportOutbox::class);
        $this->assertSame('unknown',$g->call($this->vita,self::BOX,'GET',null,[],null,$lookup+['cancel_unclaimed'=>true])['data']['state']);
        $this->assertDatabaseCount('mail_center_action_intents',0);
        $truncated=false;$malformed=true;
        $this->assertSame('unknown',$g->call($this->vita,self::BOX,'GET',null,[],null,$lookup+['cancel_unclaimed'=>true])['data']['state']);
        $this->assertDatabaseCount('mail_center_action_intents',0);
        $malformed=false;
        $this->assertSame('cancelled',$g->call($this->vita,self::BOX,'GET',null,[],null,$lookup+['cancel_unclaimed'=>true])['data']['state']);
        $this->assertSame('cancelled',$g->call($this->vita,self::BOX,'POST',null,$draft)['data']['status']);
        $this->assertDatabaseHas('mail_center_action_intents',['kind'=>'cancelled']);
        Http::assertNotSent(fn(Request $x)=>$x->method()==='POST');
    }
    public function test_provider_validation_after_admission_is_uncertain_not_preclaim_validation():void
    {
        Http::fake(fn(Request $x)=>$x->method()==='POST'?Http::response(['error'=>'invalid_request'],422):
            Http::response($this->attestation(['receipt_evidence'=>[],'receipt_evidence_truncated'=>false])));
        $g=app(VitaSupportOutbox::class);$draft=$this->draft();
        $this->assertSame(503,$g->call($this->vita,self::BOX,'POST',null,$draft)['status']);
        $this->assertSame('uncertain',$g->call($this->vita,self::BOX,'POST',null,$draft)['data']['status']);
        $this->assertCount(1,Http::recorded(fn(Request $x)=>$x->method()==='POST'));
    }

    public function test_unread_session_captures_canonical_ids_and_keeps_read_badges_current():void
    {
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class);
        $a=str_repeat('1',32);$b=str_repeat('2',32);$new=str_repeat('3',32);
        $inbox=[$a,$b];$calls=[];
        Http::fake(function(Request $x)use(&$inbox,&$calls){
            if(str_ends_with($x->url(),'/v1/settings'))return Http::response(['mailboxes'=>[['id'=>self::BOX,'enabled'=>true,'read'=>true]]]);
            if(str_contains($x->url(),'/messages/'))return Http::response(['id'=>basename($x->url()),'text'=>'Synthetic']);
            if(str_ends_with($x->url(),'/folders/all_mail/search')){
                $calls[]=$x->data();
                $ids=array_values(array_diff($inbox,$x['read_ids']??[]));
                if(isset($x['include_ids']))$ids=array_values(array_intersect($ids,$x['include_ids']));
                return Http::response(['items'=>array_map(fn($id)=>['id'=>$id,'folder'=>'inbox','subject'=>'Synthetic'],array_slice($ids,$x['page']*$x['limit'],$x['limit'])),
                    'total'=>count($ids),'next'=>($x['page']+1)*$x['limit']<count($ids)?$x['page']+1:null]);
            }
            return Http::response($this->attestation());
        });
        $base='/account/mailboxes/'.self::BOX.'/workspace';
        $search=['query'=>'','page'=>0,'limit'=>20,'sort'=>'desc'];
        $this->actingAs($this->vita)->postJson($base.'/folders/all_mail/search',$search+['unread_only'=>true,'capture_unread_session'=>true])
            ->assertOk()->assertJsonPath('unread_session_ids',[$a,$b])->assertJsonPath('items.0.unread',true)->assertJsonPath('total',2);
        self::assertSame(200,$calls[0]['limit']);
        $this->postJson($base.'/messages/'.$a.'/read-state',['read'=>true])->assertOk()->assertJsonPath('unread',false);
        $this->assertDatabaseHas('mail_center_read_marks',['mailbox'=>self::BOX,'message'=>$a]);
        $inbox=[$new,$a,$b];
        $this->postJson($base.'/folders/all_mail/search',$search+['unread_session_ids'=>[$a,$b],'refresh'=>true])
            ->assertOk()->assertJsonPath('total',2)->assertJsonPath('items.0.id',$a)->assertJsonPath('items.0.unread',false)
            ->assertJsonPath('items.1.id',$b)->assertJsonPath('items.1.unread',true);
        self::assertSame([],end($calls)['read_ids']);self::assertSame([$a,$b],end($calls)['include_ids']);
        $this->postJson($base.'/folders/all_mail/search',$search+['unread_only'=>true,'capture_unread_session'=>true])
            ->assertOk()->assertJsonPath('unread_session_ids',[$new,$b]);
        $this->actingAs($this->other)->postJson($base.'/folders/all_mail/search',$search+['unread_session_ids'=>[$a]])->assertStatus(409);
    }

    public function test_unread_capture_multiple_pages_and_rejects_inconsistent_or_excessive_membership():void
    {
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class);
        $ids=array_map(fn($i)=>str_pad(dechex($i),32,'0',STR_PAD_LEFT),range(1,201));
        $mode='ok';$calls=[];
        Http::fake(function(Request $x)use($ids,&$mode,&$calls){
            if(str_ends_with($x->url(),'/v1/settings'))return Http::response(['mailboxes'=>[['id'=>self::BOX,'read'=>true,'enabled'=>true]]]);
            if(str_ends_with($x->url(),'/folders/all_mail/search')){
                $calls[]=$x->data();$slice=array_slice($ids,$x['page']*200,200);
                if($mode==='duplicate'&&$x['page']===1)$slice=[$ids[0]];
                return Http::response(['items'=>array_map(fn($id)=>['id'=>$id,'folder'=>'inbox'],$slice),
                    'total'=>$mode==='too_many'?1001:($mode==='drift'&&$x['page']===1?202:201),'next'=>$x['page']===0?1:null]);
            }
            return Http::response($this->attestation());
        });
        $url='/account/mailboxes/'.self::BOX.'/workspace/folders/all_mail/search';
        $search=['query'=>'','page'=>0,'limit'=>20,'sort'=>'desc','unread_only'=>true,'capture_unread_session'=>true];
        $this->actingAs($this->vita)->postJson($url,$search)->assertOk()->assertJsonCount(201,'unread_session_ids')
            ->assertJsonCount(20,'items')->assertJsonPath('next',1)->assertJsonPath('total',201);
        self::assertCount(2,$calls);self::assertSame($calls[0]['read_ids'],$calls[1]['read_ids']);
        $mode='drift';$this->postJson($url,$search)->assertStatus(503);
        $mode='duplicate';$this->postJson($url,$search)->assertStatus(503);
        $mode='too_many';$before=count($calls);$this->postJson($url,$search)->assertStatus(503);
        self::assertCount($before+1,$calls);
    }

    public function test_unread_session_filters_intersect_membership_and_reject_ghost_rows():void
    {
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class);
        $a=str_repeat('a',32);$b=str_repeat('b',32);$c=str_repeat('c',32);$ghost=false;$sent=false;$last=[];
        $svc=app(\App\Modules\Identity\Application\MailCenterStatus::class);
        $svc->star($this->vita,self::BOX,$a,true);$svc->star($this->vita,self::BOX,$c,true);
        Http::fake(function(Request $x)use($a,$b,$c,&$ghost,&$sent,&$last){
            if(str_ends_with($x->url(),'/v1/settings'))return Http::response(['mailboxes'=>[['id'=>self::BOX,'read'=>true,'enabled'=>true]]]);
            if(str_ends_with($x->url(),'/folders/all_mail/search')){
                $last=$x->data();$ids=$ghost?[$c]:($x['include_ids']??[]);
                return Http::response(['items'=>array_map(fn($id)=>['id'=>$id,'folder'=>$sent?'sent':'inbox'],$ids),'total'=>count($ids),'next'=>null]);
            }
            return Http::response($this->attestation());
        });
        $base='/account/mailboxes/'.self::BOX.'/workspace/folders';
        $search=['query'=>'part','page'=>0,'limit'=>50,'sort'=>'asc'];
        $this->actingAs($this->vita)->postJson($base.'/all_mail/search',$search+['unread_session_ids'=>[$a,$b],'status_filter'=>'star'])
            ->assertOk()->assertJsonPath('items.0.id',$a)->assertJsonPath('total',1);
        self::assertSame([$a],$last['include_ids']);self::assertSame('part',$last['query']);self::assertSame('asc',$last['sort']);
        $this->postJson($base.'/all_mail/search',$search+['unread_session_ids'=>[]])->assertOk()->assertJsonPath('total',0);
        $ghost=true;$this->postJson($base.'/all_mail/search',$search+['unread_session_ids'=>[$a,$b]])->assertStatus(503);
        $ghost=false;$sent=true;$this->postJson($base.'/all_mail/search',$search+['unread_session_ids'=>[$a,$b]])->assertStatus(503);
        $this->postJson($base.'/inbox/search',$search+['unread_session_ids'=>[$a]])->assertStatus(422);
        $this->postJson($base.'/all_mail/search',$search+['unread_session_ids'=>[$a,$a]])->assertStatus(422);
        $this->postJson($base.'/all_mail/search',$search+['unread_session_ids'=>[$a],'unread_only'=>true])->assertStatus(422);
    }


    public function test_conversation_uses_only_actor_scoped_accepted_reply_receipts_and_readonly_members():void
    {
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class);
        config(['byl_mail_center.conversation_enabled'=>true]);
        $a=str_repeat('1',32);$b=str_repeat('2',32);$c=str_repeat('3',32);$job=str_repeat('a',32);$archived=str_repeat('b',32);
        $failed=str_repeat('c',32);$other=str_repeat('d',32);$forward=str_repeat('e',32);
        $record=fn($id,$source,$actor,$state,$kind='reply')=>['mailbox'=>self::BOX,'actor_id'=>$actor,
            'job_id'=>$id,'source_message_id'=>$source,'state'=>$state,'kind'=>$kind,
            'accepted_at'=>$state==='accepted'?1797591900:null,'created_at'=>now()];
        \Illuminate\Support\Facades\DB::table('mail_center_action_receipts')->insert([
            $record($job,$a,$this->vita->id,'accepted'),$record($archived,$b,$this->vita->id,'accepted'),
            $record($failed,$a,$this->vita->id,'failed'),$record($other,$a,$this->other->id,'accepted'),
            $record($forward,$a,$this->vita->id,'accepted','forward')]);
        $last=[];$mode='ok';
        Http::fake(function(Request $x)use($a,$b,$c,$archived,&$last,&$mode){
            if(!str_ends_with($x->url(),'/folders/all_mail/search'))return Http::response([],503);
            $last=$x->data();
            $ids=$mode==='duplicate'?[$a,$a]:[$a,$b];
            return Http::response(['items'=>[['id'=>$mode==='ghost'?$c:$a,'folder'=>'inbox','subject'=>'Fixture'],['id'=>$b,'folder'=>'sent']],
                'total'=>2,'next'=>null,'member_ids'=>$ids,'conversation_complete'=>true,'conversation_reason'=>null,
                'archived_receipt_jobs'=>[$mode==='bad_receipt'?$c:$archived]]);
        });
        $url='/account/mailboxes/'.self::BOX.'/workspace/messages/'.$a.'/conversation';
        $this->actingAs($this->vita)->postJson($url,['page'=>0,'reply_jobs'=>[['job'=>$other,'source'=>$a]]])
            ->assertOk()->assertJsonPath('member_ids',[$a,$b])->assertJsonPath('items.0.unread',true)
            ->assertJsonPath('items.1.unread',false)->assertJsonCount(1,'outgoing')->assertJsonPath('outgoing.0.job_id',$job)
            ->assertJsonPath('outgoing.0.source_id',$a)->assertJsonPath('outgoing.0.accepted_at',1797591900);
        self::assertSame($a,$last['conversation_anchor']);
        self::assertEqualsCanonicalizing([['job'=>$job,'source'=>$a],['job'=>$archived,'source'=>$b]],$last['reply_jobs']);
        $this->assertDatabaseCount('mail_center_read_marks',0);
        foreach(['ghost','duplicate','bad_receipt'] as $mode)$this->postJson($url,['page'=>0])->assertStatus(503);
        $this->actingAs($this->other)->postJson($url,['page'=>0])->assertStatus(409);
        config(['byl_mail_center.conversation_enabled'=>false]);
        $this->actingAs($this->vita)->postJson($url,['page'=>0])->assertStatus(409);
    }

    public function test_order_recommendations_require_exact_number_segment_and_verified_sender_no_write(): void
    {
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class);
        $this->vita->forceFill(['permission_mode'=>'custom'])->save();
        $this->vita->customPermissions()->attach(\App\Modules\Identity\Infrastructure\Models\Permission::query()->firstOrCreate(['key'=>'orders.view'],['label'=>'Orders']));
        $db=\Illuminate\Support\Facades\DB::class;
        $mk=function($key,$number,$email)use($db){
            $id=$db::table('orders')->insertGetId(['internal_order_number'=>$key,'external_order_number'=>$number,'source_type'=>'manual','order_kind'=>'customer','order_date'=>'2026-12-15','order_status'=>'completed']);
            $db::table('order_addresses')->insert(['order_id'=>$id,'recipient_name'=>'Fixture','phone'=>'000','country'=>'US','city'=>'Test','address_line_1'=>'Test','postal_code'=>'10001','email'=>$email]);
            return $id;
        };
        $a=$mk('RECOMMEND-A','WEB-43503','buyer@example.test');
        $b=$mk('RECOMMEND-B','43503-VA617A','Buyer@example.test');
        $mk('RECOMMEND-C','WEB-143503','buyer@example.test');
        $mk('RECOMMEND-D','WEB-43503','other@example.test');
        $mk('RECOMMEND-E','WEB-43999','buyer@example.test');
        $mid=str_repeat('7',32);
        $mail=['id'=>$mid,'from'=>'Buyer <BUYER@example.test>','subject'=>'Re: Order #43503','text'=>'Please check my shipment.'];
        Http::fake(fn(Request $x)=>str_ends_with($x->url(),'/messages/'.$mid)?Http::response($mail):Http::response([],404));
        $url='/account/mailboxes/'.self::BOX.'/workspace/messages/'.$mid.'/orders';
        $res=$this->actingAs($this->vita->fresh())->postJson($url,['op'=>'recommend','query'=>'43999'])->assertOk()->assertJsonCount(2,'orders')->json('orders');
        self::assertEqualsCanonicalizing([$a,$b],array_column($res,'id'));
        self::assertSame(['exact_order_and_sender','exact_order_and_sender'],array_column($res,'match'));
        $this->assertDatabaseCount('mail_business_links',0);
        $this->actingAs($this->other)->postJson($url,['op'=>'recommend'])->assertForbidden();
        $this->assertDatabaseCount('mail_business_links',0);
    }

    public function test_conversation_order_links_are_separate_authorized_readonly_context():void
    {
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class);
        config(['byl_mail_center.conversation_enabled'=>true]);
        $this->vita->forceFill(['permission_mode'=>'custom'])->save();
        $this->vita->customPermissions()->attach(\App\Modules\Identity\Infrastructure\Models\Permission::query()
            ->firstOrCreate(['key'=>'orders.view'],['label'=>'Orders']));
        $db=\Illuminate\Support\Facades\DB::class;
        $order=$db::table('orders')->insertGetId(['internal_order_number'=>'FIXTURE-CV','external_order_number'=>'WEB-CV',
            'source_type'=>'manual','order_kind'=>'customer','order_date'=>'2026-12-15','order_status'=>'completed']);
        $a=str_repeat('1',32);$b=str_repeat('2',32);$c=str_repeat('3',32);$d=str_repeat('4',32);$other=str_repeat('5',32);
        $link=fn($mail,$box=self::BOX)=>['mailbox'=>$box,'message'=>$mail,'object_type'=>'order','object_id'=>$order,'actor_id'=>$this->vita->id,'linked_at'=>now()];
        $db::table('mail_business_links')->insert([$link($a),$link($b),$link($c),$link($d),$link($other,str_repeat('9',32))]);
        $db::table('mail_business_links')->where('message',$d)->update(['removed_at'=>now()]);
        $searched=[];
        Http::fake(function(Request $x)use($a,$b,$c,$other,&$searched){
            if(!str_ends_with($x->url(),'/folders/all_mail/search'))return Http::response([],503);
            if(isset($x['conversation_anchor']))return Http::response(['items'=>[['id'=>$a,'folder'=>'inbox'],['id'=>$b,'folder'=>'inbox']],
                'member_ids'=>[$a,$b],'total'=>2,'next'=>null,'conversation_complete'=>true,'archived_receipt_jobs'=>[]]);
            $searched=$x['include_ids'];
            return Http::response(['items'=>[['id'=>$c,'folder'=>'inbox','subject'=>'Linked fixture'],['id'=>$other,'folder'=>'inbox']],'total'=>2,'next'=>null]);
        });
        $url='/account/mailboxes/'.self::BOX.'/workspace/messages/'.$a.'/conversation';
        $this->actingAs($this->vita->fresh())->postJson($url,['page'=>0])->assertOk()
            ->assertJsonPath('member_ids',[$a,$b])->assertJsonCount(2,'items')->assertJsonCount(1,'related')
            ->assertJsonPath('related.0.id',$c)->assertJsonPath('related.0.relation',['order']);
        self::assertSame([$c],$searched);
        $this->assertDatabaseCount('mail_business_links',5);
        $this->assertDatabaseCount('mail_center_read_marks',0);
    }

    public function test_customer_context_matches_actual_to_receipts_and_keeps_orders_separate():void
    {
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class);
        config(['byl_mail_center.conversation_enabled'=>true,'byl_mail_center.customer_communication_enabled'=>true,'mail-native.send_enabled'=>true]);
        $this->vita->forceFill(['permission_mode'=>'custom'])->save();
        $this->vita->customPermissions()->attach(\App\Modules\Identity\Infrastructure\Models\Permission::query()->firstOrCreate(['key'=>'orders.view'],['label'=>'Orders']));
        $db=\Illuminate\Support\Facades\DB::class;
        $a=str_repeat('1',32);$b=str_repeat('2',32);$sent=str_repeat('3',32);
        $job=str_repeat('a',32);$copy=str_repeat('b',32);$wrong=str_repeat('c',32);$pending=str_repeat('d',32);$compose=str_repeat('e',32);
        $time=1797591900;
        $orders=[];
        foreach([1,2] as $i)$orders[]=$db::table('orders')->insertGetId(['internal_order_number'=>'FIXTURE-CUST-'.$i,'external_order_number'=>'WEB-CUST-'.$i,'source_type'=>'manual','order_kind'=>'customer','order_date'=>'2026-12-15','order_status'=>'completed']);
        foreach([[$a,$orders[0]],[$b,$orders[1]]] as [$m,$order])$db::table('mail_business_links')->insert(['mailbox'=>self::BOX,'message'=>$m,'object_type'=>'order','object_id'=>$order,'actor_id'=>$this->vita->id,'linked_at'=>now()]);
        $db::table('mail_center_action_receipts')->insert(['mailbox'=>self::BOX,'actor_id'=>$this->vita->id,'job_id'=>$job,'source_message_id'=>$a,'kind'=>'reply','state'=>'accepted','accepted_at'=>$time,'created_at'=>now()]);
        $mk=fn($id,$to,$state='accepted')=>['id'=>$id,'state'=>$state,'to'=>$to,'subject'=>'Synthetic job','accepted_at'=>$state==='accepted'?$time:null,'created_at'=>$time];
        $jobs=[$mk($job,['Buyer@example.test']),$mk($copy,['Buyer@EXAMPLE.TEST']),$mk($wrong,['Other@example.test']),
            $mk($pending,['Buyer@example.test'],'uncertain'),$mk($compose,['Buyer@example.test','Second@example.test'])];
        $last=[];$senderDown=false;
        Http::fake(function(Request $x)use($a,$b,$sent,$jobs,$copy,$job,$compose,$time,&$last,&$senderDown){
            if(str_starts_with($x->url(),self::URL)){
                if($senderDown)return Http::response([],503);
                if(str_ends_with($x->url(),'/outbox'))return Http::response($this->attestation(['jobs'=>$jobs]));
                $id=basename($x->url());$row=collect($jobs)->firstWhere('id',$id);
                return $row?Http::response($row):Http::response([],404);
            }
            if(str_ends_with($x->url(),'/settings'))return Http::response(['mailboxes'=>[['id'=>self::BOX,'enabled'=>true,'read'=>true,'address'=>'support@beyourlover.com']]]);
            if(str_ends_with($x->url(),'/messages/'.$sent))return Http::response(['id'=>$sent,'folder'=>'sent','subject'=>'Canonical archive fixture','from'=>'vita@beyourlover.com']);
            if(str_ends_with($x->url(),'/folders/sent/search')){
                self::assertSame('POST',$x->method());
                self::assertSame([$sent],$x['include_ids']);
                return Http::response(['items'=>[['id'=>$sent,'folder'=>'sent']],'total'=>1,'next'=>null]);
            }
            if(!str_ends_with($x->url(),'/folders/all_mail/search'))return Http::response([],503);
            $last=$x['customer_context'];
            if(!isset($last['address']))return Http::response(['customer_choices'=>$last['kind']==='receipt'?['Buyer@example.test','Second@example.test']:['Buyer@example.test'],
                'customer_address'=>null,'items'=>[],'total'=>0,'next'=>null,'all_member_ids'=>[],'member_ids'=>[],'archived_receipt_jobs'=>[],'archived_receipt_links'=>[],'customer_complete'=>true]);
            $all=[$a,$b,$sent];$members=isset($last['filter_ids'])?array_values(array_intersect($all,$last['filter_ids'])):$all;
            $archived=in_array($sent,$members,true)&&in_array($copy,$last['receipt_jobs']??[],true);
            return Http::response(['customer_choices'=>['Buyer@example.test'],'customer_address'=>$last['address'],
                'items'=>array_map(fn($id)=>['id'=>$id,'folder'=>$id===$sent?'sent':'inbox','subject'=>'Fixture'],$members),
                'total'=>count($members),'next'=>null,'all_member_ids'=>$all,'member_ids'=>$members,
                'archived_receipt_jobs'=>$archived?[$copy]:[],'archived_receipt_links'=>$archived?[['job'=>$copy,'message'=>$sent]]:[],
                'customer_complete'=>true]);
        });
        $base='/account/mailboxes/'.self::BOX.'/workspace/messages/';
        $url=$base.$a.'/customer-communication';
        $this->actingAs($this->vita->fresh())->postJson($url,['kind'=>'archive','page'=>0])
            ->assertOk()->assertJsonPath('choices',['Buyer@example.test'])->assertJsonCount(0,'items');
        $this->postJson($url,['kind'=>'archive','address'=>'Buyer@EXAMPLE.TEST','page'=>0])
            ->assertOk()->assertJsonPath('address','Buyer@example.test')->assertJsonCount(3,'items')
            ->assertJsonPath('items.2.accepted_at',$time)->assertJsonCount(2,'outgoing')
            ->assertJsonPath('outgoing.0.job_id',$job)->assertJsonPath('outgoing.1.job_id',$compose)
            ->assertJsonCount(2,'order_options')->assertJsonPath('items.0.orders.0.number','WEB-CUST-1');
        self::assertEqualsCanonicalizing([$job,$copy,$compose],$last['receipt_jobs']);
        $this->postJson($url,['kind'=>'archive','address'=>'Buyer@example.test','order_id'=>$orders[0],'page'=>0])
            ->assertOk()->assertJsonPath('member_ids',[$a])->assertJsonCount(1,'items')->assertJsonCount(1,'outgoing')->assertJsonPath('outgoing.0.job_id',$job);
        self::assertSame([$a],$last['filter_ids']);
        $this->postJson($base.$compose.'/customer-communication',['kind'=>'receipt','page'=>0])->assertOk()
            ->assertJsonPath('choices',['Buyer@example.test','Second@example.test']);
        $this->assertDatabaseCount('mail_center_read_marks',0);
        Http::assertNotSent(fn(Request $x)=>str_starts_with($x->url(),self::URL)&&$x->method()==='POST');
        $native=app(\App\Modules\Identity\Application\MailNativeCanonicalSender::class);
        $receiptRows=$native->receipts($this->vita->fresh(),self::BOX);
        self::assertTrue($receiptRows['recentOnly']);
        self::assertCount(5,$receiptRows['items']);
        $indexed=collect($receiptRows['items'])->keyBy('id');
        self::assertSame('accepted',$indexed[$copy]['state']);
        self::assertSame('uncertain',$indexed[$pending]['state']);
        self::assertNull($indexed[$pending]['acceptedAt']);
        self::assertSame(['state'=>'archived','originalId'=>self::BOX.'~'.$sent.'~sent'],$native->receiptArchive($this->vita->fresh(),self::BOX,$copy));
        self::assertSame(['state'=>'pending_archive'],$native->receiptArchive($this->vita->fresh(),self::BOX,$job));
        self::assertSame(['state'=>'unverified'],$native->receiptArchive($this->vita->fresh(),self::BOX,$compose));
        try{$native->receipts($this->other,self::BOX);self::fail('read-only actor cannot access Vita receipts');}catch(\Symfony\Component\HttpKernel\Exception\HttpException $ex){self::assertSame(403,$ex->getStatusCode());}
        try{$native->receiptArchive($this->vita->fresh(),self::BOX,$pending);self::fail('uncertain is not sent');}catch(\Symfony\Component\HttpKernel\Exception\HttpException $ex){self::assertSame(409,$ex->getStatusCode());}
        Http::assertNotSent(fn(Request $x)=>str_starts_with($x->url(),self::URL)&&$x->method()==='POST');
        $senderDown=true;
        $this->postJson($url,['kind'=>'archive','address'=>'Buyer@example.test','page'=>0])
            ->assertOk()->assertJsonPath('complete',false)->assertJsonPath('reason','sender_unavailable')->assertJsonCount(0,'outgoing');
        $this->actingAs($this->other)->postJson($url,['kind'=>'archive','page'=>0])->assertStatus(409);
    }
    public function test_native_greta_alias_preserves_signed_cursor_pages_search_and_read_only_scope():void
    {
        $greta=User::factory()->create(['is_active'=>true,'email'=>'greta@beyourlover.com']);
        $owner=str_repeat('a',32);
        config(['greta_andy_read.enabled'=>true,'byl_mail_center.greta_alias_enabled'=>true,
            'byl_mail_center.greta_alias_user_id'=>(string)$greta->id,'byl_mail_center.production_address'=>'andy@beyourlover.com',
            'byl_mail_center.workspace_mailbox'=>$owner,'byl_mail_center.transport'=>'private_tls',
            'byl_mail_center.private_peer'=>'100.64.0.22','byl_mail_center.private_ca'=>$this->path.'/ca.pem',
            'byl_mail_center.signing_key'=>'','mail-native.cache_store'=>'array']);
        $rows=[];for($i=1;$i<=45;$i++)$rows[]=['id'=>str_pad(dechex($i),32,'0',STR_PAD_LEFT),'subject'=>$i===43?'Unique later result':'Synthetic '.$i,'from'=>'buyer@example.invalid'];
        $pages=[];
        Http::preventStrayRequests();
        Http::fake(function(Request $request)use($greta,$rows,&$pages){
            if(!$request->hasHeader('X-BYL-Actor','erp-'.$greta->id)||$request->method()!=='GET')return Http::response([],403);
            $path=parse_url($request->url(),PHP_URL_PATH);
            if(!preg_match('~^/v1/alias/greta/andy-read/(inbox|sent)(?:/before/([a-f0-9]{32}))?$~D',$path,$m))return Http::response([],403);
            $start=isset($m[2])?hexdec($m[2]):0;
            $slice=array_slice($rows,$start,20);$next=$start+count($slice)<count($rows)?end($slice)['id']:null;
            $pages[]=[$m[1],$start];
            return Http::response(['address'=>'andy@beyourlover.com','folder'=>$m[1],'items'=>$slice,'next'=>$next]);
        });
        $reader=app(\App\Modules\Identity\Application\MailNativeReadProjection::class);
        $accounts=$reader->accounts($greta);
        self::assertCount(1,$accounts);self::assertFalse($accounts[0]['access']['canSend']);self::assertFalse($accounts[0]['access']['canWrite']);
        foreach(['inbox','sent'] as $folder){
            $q=['accountId'=>$owner,'view'=>$folder==='sent'?'sent':'history','folder'=>$folder];
            $one=$reader->list($greta,$q);
            self::assertCount(20,$one['emails']);self::assertTrue($one['hasMore']);self::assertSame(20,$one['nextOffset']);
            $two=$reader->list($greta,$q+['offset'=>$one['nextOffset']]);
            self::assertCount(20,$two['emails']);self::assertTrue($two['hasMore']);self::assertSame(40,$two['nextOffset']);
            $three=$reader->list($greta,$q+['offset'=>$two['nextOffset']]);
            self::assertCount(5,$three['emails']);self::assertFalse($three['hasMore']);
            self::assertCount(45,array_unique(array_column(array_merge($one['emails'],$two['emails'],$three['emails']),'id')));
            self::assertStringEndsWith('~'.$folder,$three['emails'][0]['id']);
            $search=$reader->list($greta,$q+['q'=>'Unique later result']);
            self::assertCount(1,$search['emails']);self::assertSame('Unique later result',$search['emails'][0]['subject']);self::assertFalse($search['hasMore']);
        }
        try{$reader->list($greta,['accountId'=>self::BOX]);self::fail('Cross-mailbox archive access allowed');}catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){self::assertSame(403,$e->getStatusCode());}
        try{$reader->list($this->other,['accountId'=>$owner]);self::fail('Other actor inherited Greta access');}catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){self::assertSame(403,$e->getStatusCode());}
        Http::assertNotSent(fn(Request $request)=>$request->method()!=='GET');
        self::assertContains(['inbox',40],$pages);self::assertContains(['sent',40],$pages);
    }

}
