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

    public function test_all_mail_search_preserves_exact_mixed_folder_originals_and_pagination(): void
    {
        $actor = User::factory()->create(['is_active' => true, 'permission_mode' => 'custom']);
        $actor->customPermissions()->attach(Permission::firstOrCreate(['key' => 'customers.view'], ['label' => 'view']));
        $mb = str_repeat('a', 32);
        config(['byl_mail_center.pilot' => true, 'byl_mail_center.workspace_pilot' => true, 'byl_mail_center.support_workspace' => true,
            'byl_mail_center.endpoint' => 'http://127.0.0.1:19876', 'byl_mail_center.signing_key' => base64_encode(str_repeat('x', 32)),
            'support_triage.enabled' => true, 'support_triage.vita_actor_id' => $actor->id, 'support_triage.mailbox' => $mb, 'mail-native.cache_store' => 'array']);
        $rows = [];
        for ($i = 1; $i <= 55; $i++) {
            $rows[] = ['id' => str_pad(dechex($i), 32, '0', STR_PAD_LEFT), 'folder' => $i % 2 === 0 ? 'sent' : 'inbox',
                'subject' => 'Synthetic 43794', 'from' => 'a@example.invalid', 'sort_at' => 1800000000 - $i];
        }
        $bad = null;
        $paths = [];
        Http::preventStrayRequests();
        Http::fake(function ($r) use ($actor, $mb, &$rows, &$bad, &$paths) {
            $this->assertTrue($r->hasHeader('X-BYL-Actor', 'erp-'.$actor->id));
            if (str_ends_with($r->url(), '/settings')) {
                return Http::response(['mailboxes' => [['id' => $mb, 'address' => 'support@beyourlover.com', 'enabled' => true, 'read' => true]]]);
            }
            if (preg_match('~/folders/(all_mail|inbox|sent)/search$~D', $r->url(), $m)) {
                $this->assertSame('POST', $r->method());
                $paths[] = $m[1];
                $p = $r->data();
                $items = array_values(array_filter($rows, fn ($row) => ($m[1] === 'all_mail' || $row['folder'] === $m[1]) && str_contains($row['subject'], $p['query'])));
                if ($bad === 'direction') {
                    $items[0]['folder'] = 'unknown';
                } elseif ($bad === 'duplicate') {
                    $items[1]['id'] = $items[0]['id'];
                }
                $total = count($items);

                return Http::response(['items' => array_slice($items, $p['page'] * $p['limit'], $p['limit']), 'total' => $total,
                    'next' => ($p['page'] + 1) * $p['limit'] < $total ? $p['page'] + 1 : null]);
            }

            return Http::response([], 403);
        });
        $reader = app(MailNativeReadProjection::class);
        $query = ['accountId' => $mb, 'view' => 'all', 'q' => '43794'];
        $first = $reader->list($actor, $query);
        $second = $reader->list($actor, [...$query, 'offset' => 50]);
        $this->assertCount(50, $first['emails']);
        $this->assertTrue($first['hasMore']);
        $this->assertCount(5, $second['emails']);
        $this->assertFalse($second['hasMore']);
        $merged = array_merge($first['emails'], $second['emails']);
        $this->assertSame(array_column($rows, 'id'), array_column($merged, 'originalMessageId'));
        foreach ($rows as $i => $row) {
            $this->assertSame($mb.'~'.$row['id'].'~'.$row['folder'], $merged[$i]['id']);
            $this->assertSame($row['folder'], $merged[$i]['folder']);
            if ($row['folder'] === 'sent') {
                $this->assertTrue($merged[$i]['isRead']);
            }
        }
        [$account,$id,$folder] = $reader->exact($actor, $merged[1]['id']);
        $this->assertSame($mb, $account['id']);
        $this->assertSame($rows[1]['id'], $id);
        $this->assertSame('sent', $folder);
        $sent = $reader->list($actor, [...$query, 'view' => 'sent']);
        $this->assertCount(27, $sent['emails']);
        $this->assertSame(['sent'], array_values(array_unique(array_column($sent['emails'], 'folder'))));
        $inbox = $reader->list($actor, [...$query, 'folder' => 'inbox']);
        $this->assertCount(28, $inbox['emails']);
        $this->assertSame(['inbox'], array_values(array_unique(array_column($inbox['emails'], 'folder'))));
        $this->assertSame(['all_mail', 'all_mail', 'sent', 'inbox'], $paths);
        foreach (['direction', 'duplicate'] as $bad) {
            try {
                $reader->list($actor, $query);
                $this->fail('ambiguous mixed original must not be published');
            } catch (HttpExceptionInterface $e) {
                $this->assertSame(503, $e->getStatusCode());
            }
        }
    }

    public function test_sent_detail_verifies_exact_folder_membership_and_matches_list_read_state(): void
    {
        $actor = User::factory()->create(['is_active' => true, 'permission_mode' => 'custom']);
        $actor->customPermissions()->attach(Permission::firstOrCreate(['key' => 'customers.view'], ['label' => 'view']));
        $mb = str_repeat('a', 32);
        $sent = str_repeat('b', 32);
        $inbox = str_repeat('c', 32);
        config(['byl_mail_center.pilot' => true, 'byl_mail_center.workspace_pilot' => true, 'byl_mail_center.support_workspace' => true,
            'byl_mail_center.endpoint' => 'http://127.0.0.1:19876', 'byl_mail_center.signing_key' => base64_encode(str_repeat('x', 32)),
            'support_triage.enabled' => true, 'support_triage.vita_actor_id' => $actor->id, 'support_triage.mailbox' => $mb, 'mail-native.cache_store' => 'array']);
        $malformed = false;
        $bodyReads = 0;
        Http::preventStrayRequests();
        Http::fake(function ($r) use ($actor, $mb, $sent, $inbox, &$malformed, &$bodyReads) {
            $this->assertTrue($r->hasHeader('X-BYL-Actor', 'erp-'.$actor->id));
            if (str_ends_with($r->url(), '/settings')) {
                return Http::response(['mailboxes' => [['id' => $mb, 'address' => 'support@beyourlover.com', 'enabled' => true, 'read' => true]]]);
            }
            if (str_ends_with($r->url(), '/folders/sent/search')) {
                $this->assertSame('POST', $r->method());
                $this->assertSame('', $r->data()['query']);
                $ids = $r->data()['include_ids'] ?? [$sent];
                $items = in_array($sent, $ids, true) ? [['id' => $sent, 'folder' => $malformed ? 'inbox' : 'sent', 'subject' => 'Synthetic sent']] : [];

                return Http::response(['items' => $items, 'total' => count($items), 'next' => null]);
            }
            if (str_ends_with($r->url(), '/messages/'.$sent) || str_ends_with($r->url(), '/messages/'.$inbox)) {
                $this->assertSame('GET', $r->method());
                $bodyReads++;

                // Exact raw provider response deliberately has no folder/unread field.
                return Http::response(['subject' => 'Synthetic body', 'text' => 'Body retained']);
            }

            return Http::response([], 403);
        });
        $reader = app(MailNativeReadProjection::class);
        $list = $reader->list($actor, ['accountId' => $mb, 'view' => 'sent']);
        $this->assertTrue($list['emails'][0]['isRead']);
        $detail = $reader->detail($actor, $mb.'~'.$sent.'~sent')['email'];
        $this->assertTrue($detail['isRead']);
        $this->assertFalse($detail['isNew']);
        $this->assertSame('Body retained', $detail['bodyText']);
        $this->assertFalse($reader->detail($actor, $mb.'~'.$inbox.'~inbox')['email']['isRead']);
        $this->assertSame(2, $bodyReads);
        foreach ([false, true] as $malformed) {
            try {
                $reader->detail($actor, $mb.'~'.($malformed ? $sent : $inbox).'~sent');
                $this->fail('unproven Sent direction must not be accepted');
            } catch (HttpExceptionInterface $e) {
                $this->assertSame($malformed ? 503 : 404, $e->getStatusCode());
            }
        }
        $this->assertSame(2, $bodyReads, 'No body GET for a fabricated or malformed Sent identity');
    }
}
