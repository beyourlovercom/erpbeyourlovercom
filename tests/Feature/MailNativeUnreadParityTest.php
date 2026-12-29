<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\User;
use App\Modules\Identity\Application\MailNativeReadProjection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

final class MailNativeUnreadParityTest extends TestCase
{
    use RefreshDatabase;

    public function test_frozen_visit_and_list_receipts_use_canonical_original_identity(): void
    {
        $actor = User::factory()->create(['is_active' => true, 'permission_mode' => 'custom']);
        $actor->customPermissions()->attach(Permission::firstOrCreate(['key' => 'customers.view'], ['label' => 'view']));
        $mb = str_repeat('a', 32);
        $m1 = str_repeat('1', 32);
        $m2 = str_repeat('2', 32);
        $m3 = str_repeat('3', 32);
        config(['byl_mail_center.pilot' => true, 'byl_mail_center.workspace_pilot' => true, 'byl_mail_center.support_workspace' => true,
            'byl_mail_center.endpoint' => 'http://127.0.0.1:19876', 'byl_mail_center.signing_key' => base64_encode(str_repeat('x', 32)),
            'support_triage.enabled' => true, 'support_triage.vita_actor_id' => $actor->id, 'support_triage.mailbox' => $mb, 'mail-native.cache_store' => 'array']);
        $rows = [['id' => $m1, 'folder' => 'inbox', 'subject' => 'Synthetic A', 'from' => 'a@example.invalid', 'sort_at' => 202], ['id' => $m2, 'folder' => 'inbox', 'subject' => 'Synthetic B', 'from' => 'b@example.invalid', 'sort_at' => 201]];
        $captures = 0;
        $posts = 0;
        Http::preventStrayRequests();
        Http::fake(function ($r) use ($actor, $mb, &$rows, &$captures, &$posts) {
            $this->assertTrue($r->hasHeader('X-BYL-Actor', 'erp-'.$actor->id));
            if (str_ends_with($r->url(), '/settings')) {
                return Http::response(['support_sync' => true, 'mailboxes' => [['id' => $mb, 'address' => 'support@beyourlover.com', 'enabled' => true, 'read' => true]]]);
            }
            if (str_ends_with($r->url(), '/sync/inbox')) {
                if ($r->method() === 'POST') {
                    $posts++;
                }

                return Http::response(['state' => $posts ? 'queued' : 'idle', 'requested' => 123 + $posts, 'completed' => 122], $r->method() === 'POST' ? 202 : 200);
            }
            if (str_ends_with($r->url(), '/folders/all_mail/search')) {
                $p = $r->data();
                $fixed = array_key_exists('include_ids', $p);
                if (! $fixed) {
                    $captures++;
                }
                $items = array_values(array_filter($rows, fn ($row) => $fixed ? in_array($row['id'], $p['include_ids'], true) : ! in_array($row['id'], $p['read_ids'] ?? [], true)));
                $n = count($items);
                $items = array_slice($items, $p['page'] * $p['limit'], $p['limit']);

                return Http::response(['items' => $items, 'total' => $n, 'next' => ($p['page'] + 1) * $p['limit'] < $n ? $p['page'] + 1 : null]);
            }

            return Http::response([], 403);
        });
        $reader = app(MailNativeReadProjection::class);
        $visit = ['accountId' => $mb, 'view' => 'new', 'unreadSession' => str_repeat('c', 32)];
        $first = $reader->list($actor, $visit);
        $this->assertSame([$m1, $m2], array_column($first['emails'], 'originalMessageId'));
        $this->assertSame([$mb => 2], $first['bylUnreadCounts']);
        $this->assertNull($reader->accounts($actor)[0]['unreadCount']);
        DB::table('mail_center_read_marks')->insert(['mailbox' => $mb, 'message' => $m1, 'actor_id' => $actor->id, 'read_at' => now()]);
        DB::table('mail_center_action_receipts')->insert(['mailbox' => $mb, 'actor_id' => $actor->id, 'source_message_id' => $m1, 'job_id' => str_repeat('d', 32), 'state' => 'accepted', 'kind' => 'reply', 'accepted_at' => 1800000000, 'created_at' => now()]);
        array_unshift($rows, ['id' => $m3, 'folder' => 'inbox', 'subject' => 'Synthetic C', 'from' => 'c@example.invalid', 'sort_at' => 203]);
        $same = $reader->list($actor, $visit);
        $this->assertSame([$m1, $m2], array_column($same['emails'], 'originalMessageId'));
        $this->assertArrayNotHasKey('bylUnreadCounts', $same, 'Frozen visit membership is not the live unread total');
        $this->assertTrue($same['emails'][0]['isRead']);
        $this->assertSame(1800000000, $same['emails'][0]['bylStatus']['replyAcceptedAt']);
        $this->assertFalse($same['emails'][0]['bylStatus']['replyUnknown']);
        $this->assertTrue($same['emails'][1]['bylStatus']['replyUnknown']);
        $this->assertSame(1, $captures);
        $again = $reader->list($actor, [...$visit, 'unreadSession' => str_repeat('e', 32)]);
        $this->assertSame([$m3, $m2], array_column($again['emails'], 'originalMessageId'));
        $this->assertSame(2, $captures);
        $this->assertSame([$mb => 2], $again['bylUnreadCounts']);
        for ($i = 4; $i <= 76; $i++) {
            $rows[] = ['id' => str_pad(dechex($i), 32, '0', STR_PAD_LEFT), 'folder' => 'inbox', 'subject' => 'Synthetic row', 'from' => 'a@example.invalid', 'sort_at' => 200 - $i];
        }
        $live = $reader->list($actor, ['accountId' => $mb, 'view' => 'new']);
        $this->assertCount(50, $live['emails']);
        $this->assertSame([$mb => 75], $live['bylUnreadCounts'], 'Canonical total, not visible row count');
        $filtered = $reader->list($actor, ['accountId' => $mb, 'view' => 'new', 'q' => 'synthetic']);
        $this->assertArrayNotHasKey('bylUnreadCounts', $filtered);
        $this->assertSame(['inbox'], $reader->accounts($actor)[0]['bylSyncFolders']);
        $this->assertSame('idle', $reader->sync($actor, $mb, 'inbox', 'GET')['state']);
        $this->assertSame('queued', $reader->sync($actor, $mb, 'inbox', 'POST')['state']);
        $this->assertSame(1, $posts);
        $this->assertSame('queued', $reader->sync($actor, $mb, 'inbox', 'GET')['state']);
        $this->assertSame(1, $posts);
        try {
            $reader->sync($actor, $mb, 'sent', 'POST');
            $this->fail('support sent sync must remain unavailable');
        } catch (HttpExceptionInterface $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
    }
}
