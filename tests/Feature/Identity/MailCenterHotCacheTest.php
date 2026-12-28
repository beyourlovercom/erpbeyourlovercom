<?php

namespace Tests\Feature\Identity;

use App\Models\User;
use App\Modules\Identity\Application\MailCenterHotCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class MailCenterHotCacheTest extends TestCase
{
    use RefreshDatabase;

    private $vita;

    private string $mailbox;

    private string $id;

    protected function setUp(): void
    {
        parent::setUp();
        $this->vita = User::factory()->create(['is_active' => true]);
        $this->mailbox = str_repeat('a', 32);
        $this->id = str_repeat('b', 32);
        config(['app.key' => 'base64:'.base64_encode(str_repeat('c', 32)),
            'support_triage.enabled' => true, 'support_triage.mailbox' => $this->mailbox,
            'support_triage.vita_actor_id' => $this->vita->id, 'byl_mail_center.support_workspace' => true,
            'byl_mail_center.hot_cache.enabled' => true, 'byl_mail_center.hot_cache.store' => 'array']);
        DB::table('support_mail_index')->insert(['id' => $this->id, 'direction' => 'inbox', 'received_at' => now()->subHour()->timestamp, 'subject' => 'Synthetic fixture']);
    }

    private function response(): array
    {
        return ['status' => 200, 'data' => ['subject' => 'Private synthetic subject', 'text' => 'Synthetic body', 'from' => 'example@example.test',
            'body_html' => '<p>Example</p><img data-byl-signature-icon="email-icon01.png">', 'attachments' => [['part' => 1, 'name' => 'sample.txt', 'type' => 'text/plain', 'data' => 'PRIVATE BYTES']],
            'raw' => 'private raw', 'credential' => 'private credential']];
    }

    public function test_only_scoped_encrypted_recent_projections_and_no_attachment_bytes(): void
    {
        $c = app(MailCenterHotCache::class);
        $this->assertNull($c->get($this->vita, $this->mailbox, $this->id));
        $c->remember($this->vita, $this->mailbox, $this->id, $this->response());
        $v = $c->get($this->vita, $this->mailbox, $this->id);
        $this->assertSame('Synthetic body', $v['text']);
        $this->assertSame([['part' => 1, 'name' => 'sample.txt', 'type' => 'text/plain']], $v['attachments']);
        $this->assertStringContainsString('data-byl-signature-icon', $v['body_html']);
        $this->assertStringNotContainsString('base64,', $v['body_html']);
        $this->assertArrayNotHasKey('raw', $v);
        $this->assertArrayNotHasKey('credential', $v);
        $key = 'mailhot:v2:'.hash_hmac('sha256', $this->vita->id.'|'.$this->mailbox.'|detail:v3:'.$this->id, (string) config('app.key'));
        $cipher = Cache::store('array')->get($key);
        $this->assertIsString($cipher);
        $this->assertStringNotContainsString('Synthetic body', $cipher);
        $other = User::factory()->create(['is_active' => true]);
        $this->assertNull($c->get($other, $this->mailbox, $this->id));
        $this->assertNull($c->get($this->vita, str_repeat('c', 32), $this->id));
        $this->assertDatabaseCount('mail_center_read_marks', 0);
    }

    public function test_actual_cid_detail_remains_cold_not_plain_only(): void
    {
        $c = app(MailCenterHotCache::class);
        $response = $this->response();
        $response['data']['body_html'] = '<p>Original</p><img src="data:image/png;base64,abc">';
        $c->remember($this->vita,$this->mailbox,$this->id,$response);
        $this->assertNull($c->get($this->vita,$this->mailbox,$this->id));
    }

    public function test_revocation_and_lease_fail_closed(): void
    {
        $c = app(MailCenterHotCache::class);
        $c->remember($this->vita, $this->mailbox, $this->id, $this->response());
        $this->assertNotNull($c->get($this->vita, $this->mailbox, $this->id));
        config(['byl_mail_center.support_workspace' => false]);
        $this->assertNull($c->get($this->vita, $this->mailbox, $this->id));
        config(['byl_mail_center.support_workspace' => true]);
        $c->remember($this->vita, $this->mailbox, $this->id, ['status' => 403, 'data' => []]);
        $this->assertNull($c->get($this->vita, $this->mailbox, $this->id));
        $c->remember($this->vita, $this->mailbox, $this->id, $this->response());
        $this->travel(11)->minutes();
        $this->assertNull($c->get($this->vita, $this->mailbox, $this->id));
    }

    public function test_age_expired_missing_and_failed_read_not_cached(): void
    {
        $c = app(MailCenterHotCache::class);
        $c->remember($this->vita, $this->mailbox, $this->id, ['status' => 503, 'data' => []]);
        $this->assertNull($c->get($this->vita, $this->mailbox, $this->id));
        $c->remember($this->vita, $this->mailbox, str_repeat('c', 32), $this->response());
        $this->assertNull($c->get($this->vita, $this->mailbox, str_repeat('c', 32)));
        DB::table('support_mail_index')->where('id', $this->id)->update(['received_at' => now()->subHours(48)->subSecond()->timestamp]);
        $c->remember($this->vita, $this->mailbox, $this->id, $this->response());
        $this->assertNull($c->get($this->vita, $this->mailbox, $this->id));
        DB::table('support_mail_index')->where('id', $this->id)->update(['received_at' => now()->addMinute()->timestamp]);
        $c->remember($this->vita, $this->mailbox, $this->id, $this->response());
        $this->assertNull($c->get($this->vita, $this->mailbox, $this->id));
    }

    public function test_disabled_or_nonvolatile_store_falls_back(): void
    {
        $c = app(MailCenterHotCache::class);
        config(['byl_mail_center.hot_cache.enabled' => false]);
        $c->remember($this->vita, $this->mailbox, $this->id, $this->response());
        $this->assertNull($c->get($this->vita, $this->mailbox, $this->id));
        config(['byl_mail_center.hot_cache.enabled' => true, 'byl_mail_center.hot_cache.store' => 'database']);
        $c->remember($this->vita, $this->mailbox, $this->id, $this->response());
        $this->assertNull($c->get($this->vita, $this->mailbox, $this->id));
    }

    public function test_listing_cache_only_recent_unfiltered_inbox_and_expires_without_marking_read(): void
    {
        $c = app(MailCenterHotCache::class);
        $q = ['query' => '', 'page' => 0, 'limit' => 20, 'sort' => 'desc'];
        $data = ['status' => 200, 'data' => ['items' => [['id' => $this->id, 'subject' => 'Synthetic', 'folder' => 'inbox', 'snippet' => 'Preview', 'body' => 'Never cache list body']], 'total' => 1, 'next' => null]];
        $c->rememberList($this->vita, $this->mailbox, 'all_mail', $q, $data);
        $out = $c->getList($this->vita, $this->mailbox, 'all_mail', $q);
        $this->assertSame('Synthetic', $out['items'][0]['subject']);
        $this->assertArrayNotHasKey('body', $out['items'][0]);
        $this->assertNull($c->getList($this->vita, $this->mailbox, 'all_mail', array_replace($q, ['query' => 'test'])));
        $this->assertNull($c->getList($this->vita, $this->mailbox, 'sent', $q));
        $this->assertDatabaseCount('mail_center_read_marks', 0);
        $this->travel(181)->seconds();
        $this->assertNull($c->getList($this->vita, $this->mailbox, 'all_mail', $q));
    }

    public function test_signed_warm_and_open_need_no_additional_007_read(): void
    {
        config(['byl_mail_center.pilot' => true, 'byl_mail_center.workspace_pilot' => true,
            'byl_mail_center.endpoint' => 'http://127.0.0.1:19876', 'byl_mail_center.signing_key' => base64_encode(str_repeat('x', 32))]);
        Http::preventStrayRequests();
        $list = ['items' => [['id' => $this->id, 'subject' => 'Synthetic', 'folder' => 'inbox']], 'total' => 1, 'next' => null];
        Http::fake(['*/v1/settings' => Http::response(['mailboxes' => [['id' => $this->mailbox, 'read' => true]]]),
            '*/folders/inbox/search' => Http::response($list), '*/folders/all_mail/search' => Http::response($list),
            '*/messages/'.$this->id => Http::response($this->response()['data'])]);
        $c = app(MailCenterHotCache::class);
        $this->assertSame(1, $c->warm());
        Http::assertSentCount(4);
        $this->assertDatabaseCount('mail_center_read_marks', 0);
        $path = '/account/mailboxes/'.$this->mailbox.'/workspace';
        $this->actingAs($this->vita)->getJson($path.'/messages/'.$this->id)->assertOk()->assertJsonPath('text', 'Synthetic body')->assertHeaderContains('Server-Timing', 'mail_hot_cache');
        $this->postJson($path.'/folders/all_mail/search', ['query' => '', 'page' => 0, 'limit' => 20, 'sort' => 'desc'])->assertOk()->assertJsonPath('items.0.subject', 'Synthetic');
        $this->postJson($path.'/messages/'.$this->id.'/read-state', ['read' => true])->assertOk()->assertJsonPath('unread', false);
        Http::assertSentCount(4);
        $this->assertDatabaseCount('mail_center_read_marks', 1);
        $this->assertSame(0, $c->warm());
        Http::assertSentCount(7);
    }

    public function test_failed_warm_message_does_not_block_others_or_interactive_reads(): void
    {
        config(['byl_mail_center.pilot' => true, 'byl_mail_center.workspace_pilot' => true,
            'byl_mail_center.endpoint' => 'http://127.0.0.1:19876', 'byl_mail_center.signing_key' => base64_encode(str_repeat('x', 32))]);
        $failing = str_repeat('e',32);
        $next = str_repeat('d',32);
        foreach ([$failing,$next] as $id) {
            DB::table('support_mail_index')->insert(['id'=>$id,'direction'=>'inbox','received_at'=>now()->subMinutes($id===$failing?5:10)->timestamp,'subject'=>'Fixture']);
        }
        $list = ['items'=>[], 'total'=>0, 'next'=>null];
        Http::preventStrayRequests();
        Http::fake(['*/v1/settings'=>Http::response(['mailboxes'=>[['id'=>$this->mailbox,'read'=>true]]]),
            '*/folders/inbox/search'=>Http::response($list),'*/folders/all_mail/search'=>Http::response($list),
            '*/messages/'.$failing=>Http::sequence()->push([],503)->push($this->response()['data'],200),
            '*/messages/'.$next=>Http::response($this->response()['data']),
            '*/messages/'.$this->id=>Http::response($this->response()['data'])]);
        $c=app(MailCenterHotCache::class);
        $this->assertSame(3,$c->warm());
        $this->assertNull($c->get($this->vita,$this->mailbox,$failing));
        $this->assertNotNull($c->get($this->vita,$this->mailbox,$next));
        $this->assertNotNull($c->get($this->vita,$this->mailbox,$this->id));
        $this->assertSame(0,$c->warm());
        Http::assertSentCount(9);
        $this->actingAs($this->vita)->getJson('/account/mailboxes/'.$this->mailbox.'/workspace/messages/'.$failing)->assertOk();
        Http::assertSentCount(10);
        $this->assertNotNull($c->get($this->vita,$this->mailbox,$failing));
        $this->assertDatabaseCount('mail_center_read_marks',0);
    }

    public function test_volatile_redis_contract_when_local_uat_service_is_present(): void
    {
        if (getenv('BYL_MAIL_REAL_TEST') !== '1') {
            $this->assertSame('redis', config('cache.stores.mail_hot.driver'));
            $this->assertSame('mail_hot', config('cache.stores.mail_hot.connection'));

            return;
        }
        config(['byl_mail_center.hot_cache.store' => 'mail_hot', 'database.redis.mail_hot.port' => 16383,
            'database.redis.mail_hot.password' => trim(file_get_contents(base_path('redis-uat/secret')))]);
        $c = app(MailCenterHotCache::class);
        $c->remember($this->vita, $this->mailbox, $this->id, $this->response());
        $times = [];
        for ($i = 0; $i < 100; $i++) {
            $start = hrtime(true);
            $v = $c->get($this->vita, $this->mailbox, $this->id);
            $times[] = (hrtime(true) - $start) / 1e6;
            $this->assertSame('Synthetic body', $v['text'] ?? null);
        }
        sort($times);
        fwrite(STDOUT,'Volatile Redis synthetic cache p50='.round($times[49],2).'ms p95='.round($times[94],2)."ms\n");
        $key = 'mailhot:v2:'.hash_hmac('sha256',$this->vita->id.'|'.$this->mailbox.'|detail:v3:'.$this->id,(string) config('app.key'));
        $this->assertStringNotContainsString('Synthetic body',Cache::store('mail_hot')->get($key));
        $this->assertSame('mail_hot',config('cache.stores.mail_hot.connection'));
    }
}
