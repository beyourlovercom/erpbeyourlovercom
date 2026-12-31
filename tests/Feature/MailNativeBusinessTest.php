<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\User;
use App\Modules\Identity\Application\MailNativeSession;
use App\Modules\Identity\Experience\Controllers\MailNativeGatewayController;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class MailNativeBusinessTest extends TestCase
{
    use RefreshDatabase;

    public function test_authorized_rfc_projection_and_original_business_ledger_no_subject_merge(): void
    {
        $this->withoutVite();
        $a = str_repeat('a', 32);
        $b = str_repeat('b', 32);
        $c = str_repeat('c', 32);
        $d = str_repeat('d', 32);
        $e = str_repeat('e', 32);
        $vita = User::factory()->create(['is_active' => true, 'permission_mode' => 'custom']);
        foreach (['orders.view', 'customers.view', 'customers.operate'] as $perm) {
            $vita->customPermissions()->attach(Permission::firstOrCreate(['key' => $perm], ['label' => $perm]));
        }
        config(['session.driver' => 'database', 'session.domain' => null, 'mail-native.enabled' => true, 'mail-native.transport_verified' => true, 'mail-native.cache_store' => 'array',
            'mail-native.public_origin' => 'https://mail.beyourlover.com', 'mail-native.business_enabled' => true,
            'mail-native.bindings' => ['vita' => ['erp_user_id' => $vita->id, 'password_hash' => password_hash('password', PASSWORD_DEFAULT)]],
            'byl_mail_center.pilot' => true, 'byl_mail_center.workspace_pilot' => true, 'byl_mail_center.support_workspace' => true, 'byl_mail_center.conversation_enabled' => true,
            'byl_mail_center.endpoint' => 'http://127.0.0.1:19876', 'byl_mail_center.signing_key' => base64_encode(str_repeat('x', 32)),
            'support_triage.enabled' => true, 'support_triage.mailbox' => $a, 'support_triage.vita_actor_id' => $vita->id,
            'ticket_os.enabled' => true, 'ticket_os.support_mail_integration_enabled' => true, 'ticket_os.public_ticket_numbers_enabled' => true]);
        DB::table('support_ticket_number_sequences')->where('scope', 'public')->update(['last_number' => 100]);
        foreach ([$b, $d, $e] as $id) {
            DB::table('support_mail_index')->insert(['id' => $id, 'received_at' => 100, 'direction' => 'inbox', 'subject' => 'Synthetic']);
        }
        $customer = DB::table('customers')->insertGetId(['name' => 'Emma synthetic', 'email' => 'buyer@example.invalid']);
        $order = DB::table('orders')->insertGetId(['customer_id' => $customer, 'internal_order_number' => 'PRIVATE-58241', 'external_order_number' => '58241', 'source_type' => 'manual', 'order_kind' => 'customer', 'order_date' => '2026-12-23', 'order_status' => 'completed']);
        $other = DB::table('orders')->insertGetId(['customer_id' => $customer, 'internal_order_number' => 'PRIVATE-58242', 'external_order_number' => '58242', 'source_type' => 'manual', 'order_kind' => 'customer', 'order_date' => '2026-12-24', 'order_status' => 'completed']);
        $rows = [
            $b => ['id' => $b, 'folder' => 'inbox', 'from' => 'buyer@example.invalid', 'subject' => 'Shipping update #58241', 'text' => 'Order #58241', 'reply_target' => 'buyer@example.invalid', 'reply_target_error' => null, 'reply_all_addresses' => ['buyer@example.invalid', 'support@beyourlover.com', 'vita@beyourlover.com', 'other@example.invalid', 'OTHER@example.invalid'], 'sort_at' => 100],
            $c => ['id' => $c, 'folder' => 'sent', 'from' => 'vita@beyourlover.com', 'subject' => 'Re: Shipping update #58241', 'text' => 'Sent update', 'sort_at' => 200],
            $d => ['id' => $d, 'folder' => 'inbox', 'from' => 'relay@example.invalid', 'subject' => 'Re: Shipping update #58241', 'text' => 'Relay', 'reply_target' => 'buyer@example.invalid', 'reply_target_error' => null, 'sort_at' => 300],
            $e => ['id' => $e, 'folder' => 'inbox', 'from' => 'other@example.invalid', 'subject' => 'Shipping update #58241', 'text' => 'Independent', 'reply_target' => null, 'reply_target_error' => 'reply_target_ambiguous', 'sort_at' => 400],
        ];
        $ghost = false;
        $sourceReads = 0;
        $settingsReads = 0;
        $busyAfterFirst = false;
        Http::preventStrayRequests();
        Http::fake(function ($req) use ($a, $b, $c, $d, $e, $vita, $rows, &$ghost, &$sourceReads, &$settingsReads, &$busyAfterFirst) {
            if (! $req->hasHeader('X-BYL-Actor', 'erp-'.$vita->id)) {
                return Http::response([], 403);
            }
            if (str_ends_with($req->url(), '/settings')) {
                $settingsReads++;
                if ($busyAfterFirst && $settingsReads > 1) {
                    return Http::response(['error' => 'archive_busy'], 503);
                }

                return Http::response(['mailboxes' => [['id' => $a, 'address' => 'support@beyourlover.com', 'enabled' => true, 'read' => true]]]);
            }
            if (str_ends_with($req->url(), '/folders/all_mail/search')) {
                $params = $req->data();
                if (! isset($params['conversation_anchor'])) {
                    $found = array_values(array_filter($rows, fn ($r) => $r['folder'] === 'inbox'
                        && (! isset($params['include_ids']) || in_array($r['id'], $params['include_ids'], true))
                        && (! isset($params['read_ids']) || ! in_array($r['id'], $params['read_ids'], true))));

                    return Http::response(['items' => $found, 'total' => count($found), 'next' => null]);
                }
                $anchor = $req->data()['conversation_anchor'];
                $ids = $anchor === $e ? [$e] : [$d, $c, $b];

                return Http::response(['items' => array_map(fn ($id) => $rows[$id], $ghost ? [$e, $c, $b] : $ids), 'member_ids' => $ids, 'total' => count($ids), 'next' => null, 'conversation_complete' => true, 'archived_receipt_jobs' => []]);
            }
            foreach ($rows as $id => $row) {
                if (str_ends_with($req->url(), '/messages/'.$id)) {
                    $sourceReads++;

                    return Http::response($row);
                }
            }

            return Http::response([], 403);
        });
        $token = app(MailNativeSession::class)->login('vita', 'password');
        $gateway = app(MailNativeGatewayController::class);
        $call = function ($uri, $method = 'GET', $body = []) use ($token, $gateway) {
            $request = Request::create('https://mail.beyourlover.com/internal/mail-native/gateway', $method, $body, [MailNativeSession::COOKIE => $token], [], ['ANDY_MAIL_ORIGINAL_URI' => $uri, 'HTTP_ORIGIN' => 'https://mail.beyourlover.com']);
            $res = $gateway->gateway($request);

            return [$res->getStatusCode(), json_decode($res->getContent(), true)];
        };
        $id = fn ($m) => '/api/emails/'.$a.'~'.$m.'~inbox';
        [$status,$body] = $call($id($b));
        $this->assertSame(200, $status);
        $this->assertSame(['buyer@example.invalid', 'OTHER@example.invalid'], $body['email']['bylReplyAll']);
        // Reproduce the real lease timing: first detail succeeds, next signed
        // settings call is busy. The bundled UI needs neither second read nor
        // cached authority; any independent manual operation still fails closed.
        $sourceReads = $settingsReads = 0;
        $busyAfterFirst = true;
        [$bundleStatus, $bundleBody] = $call($id($b));
        $this->assertSame(200, $bundleStatus);
        $bundled = $bundleBody['email']['bylBusinessOverview'];
        $this->assertSame([$order, $other], array_column($bundled['recommend']['items'], 'id'));
        $this->assertSame('ready', $bundled['orders']['state']);
        $this->assertTrue($bundled['tickets']['manualCreateEnabled']);
        $this->assertSame(1, $sourceReads);
        $this->assertSame(1, $settingsReads);
        $this->assertSame(503, $call($id($b).'/byl-orders', 'POST', ['op' => 'search', 'query' => '58241'])[0]);
        $this->assertSame(503, $call($id($b).'/byl-orders', 'POST', ['op' => 'add', 'ids' => [$order], 'revision' => 0])[0]);
        $this->assertDatabaseCount('mail_business_links', 0);
        $busyAfterFirst = false;
        $this->assertSame('buyer@example.invalid', $call($id($d))[1]['email']['bylReplyTarget']);
        $this->assertNull($call($id($e))[1]['email']['bylReplyTarget']);
        [$status,$body] = $call($id($b).'/byl-conversation');
        $this->assertSame(200, $status);
        $this->assertSame([$b, $c, $d], array_column($body['items'], 'originalMessageId'));
        $this->assertSame([$e], array_column($call($id($e).'/byl-conversation')[1]['items'], 'originalMessageId'));
        $ghost = true;
        $this->assertSame(503, $call($id($b).'/byl-conversation')[0]);
        $ghost = false;
        [$status,$body] = $call($id($b).'/byl-orders', 'POST', ['op' => 'recommend']);
        $this->assertSame(200, $status);
        $this->assertSame([$order, $other], array_column($body['orders'], 'id'));
        $this->assertSame(['exact_order_and_sender', 'exact_sender_email'], array_column($body['orders'], 'match'));
        $this->assertSame([$order], array_column($call($id($e).'/byl-orders', 'POST', ['op' => 'recommend'])[1]['orders'], 'id'));
        $sourceReads = $settingsReads = 0;
        [$overviewStatus,$overview] = $call($id($b).'/byl-business-overview');
        $this->assertSame(200, $overviewStatus);
        $this->assertSame('ready', $overview['orders']['state']);
        $this->assertSame('ready', $overview['recommend']['state']);
        $this->assertSame([$order, $other], array_column($overview['recommend']['items'], 'id'));
        $this->assertSame('ready', $overview['tickets']['state']);
        $this->assertTrue($overview['tickets']['manualCreateEnabled']);
        $this->assertSame(1, $sourceReads, 'one canonical original body read');
        $this->assertSame(1, $settingsReads, 'one exact source mailbox grant read');
        $this->assertSame([$order], array_column($call($id($b).'/byl-orders', 'POST', ['op' => 'search', 'query' => '58241'])[1]['orders'], 'id'));
        $this->assertDatabaseCount('mail_business_links', 0);
        // SQLite normally erases FOR UPDATE; emulate the real MySQL
        // READ ONLY rejection while preserving the exact controller.
        $connection = DB::connection();
        $ordinaryGrammar = $connection->getQueryGrammar();
        $guardGrammar = new class($connection) extends SQLiteGrammar
        {
            public bool $reject = true;

            public int $locks = 0;

            protected function compileLock(Builder $query, $value)
            {
                $this->locks++;
                if ($this->reject) {
                    throw new \RuntimeException('read-only FOR UPDATE denied');
                }

                return parent::compileLock($query, $value);
            }
        };
        $connection->setQueryGrammar($guardGrammar);
        try {
            $this->assertSame(200, $call($id($b).'/byl-orders', 'POST', ['op' => 'list'])[0]);
            $this->assertSame(200, $call($id($b).'/byl-orders', 'POST', ['op' => 'search', 'query' => '58241'])[0]);
            $this->assertSame(200, $call($id($b).'/byl-tickets', 'POST', ['op' => 'list'])[0]);
            $this->assertSame(0, $guardGrammar->locks);
            $this->assertDatabaseCount('mail_business_links', 0);
            $guardGrammar->reject = false;
            [$status,$body] = $call($id($b).'/byl-orders', 'POST', ['op' => 'add', 'ids' => [$order], 'revision' => 0]);
            $this->assertGreaterThan(0, $guardGrammar->locks);
        } finally {
            $connection->setQueryGrammar($ordinaryGrammar);
        }
        $this->assertSame(200, $status);
        $this->assertSame(409, $call($id($b).'/byl-orders', 'POST', ['op' => 'add', 'ids' => [$other], 'revision' => 0])[0]);
        $input = ['op' => 'create_ticket', 'revision' => 1, 'order_id' => $order, 'order_number' => '58241', 'subject' => 'Synthetic shipping', 'issue' => 'logistics', 'priority' => 'normal', 'allow_existing' => false];
        [$status,$body] = $call($id($b).'/byl-tickets', 'POST', $input);
        $this->assertSame(200, $status);
        $this->assertSame(409, $call($id($b).'/byl-tickets', 'POST', $input)[0]);
        $this->assertDatabaseCount('support_tickets', 1);
        $without = ['op' => 'create_ticket', 'revision' => 0, 'without_order' => true, 'subject' => 'No order', 'issue' => 'other', 'priority' => 'normal', 'allow_existing' => false];
        $this->assertSame(200, $call($id($e).'/byl-tickets', 'POST', $without)[0]);
        $this->assertDatabaseCount('support_tickets', 2);
        $view = '/api/emails?accountId='.$a.'&view=new&unreadSession='.str_repeat('a', 32);
        [$status,$body] = $call($view);
        $this->assertSame(200, $status);
        $this->assertCount(3, $body['emails']);
        $this->assertSame(200, $call($id($b), 'PATCH', ['isRead' => true, 'isNew' => false])[0]);
        $this->assertSame(200, $call($id($b), 'PATCH', ['isFlagged' => true])[0]);
        $this->assertCount(3, $call($view)[1]['emails']); // exact unread snapshot retains now-read mail.
        $fresh = '/api/emails?accountId='.$a.'&view=new&unreadSession='.str_repeat('c', 32);
        $this->assertCount(2, $call($fresh)[1]['emails']);
        $this->assertSame(403, $call($id($b), 'PATCH', ['folder' => 'Archive'])[0]); // canonical archive mutation is not authorized.
        config(['mail-native.business_enabled' => false]);
        $this->assertSame(403, $call($id($b).'/byl-orders', 'POST', ['op' => 'recommend'])[0]);
        $this->assertSame(403, $call($id($b).'/byl-business-overview')[0]);
        $this->assertSame(403, $call('/api/send', 'POST', [])[0]);
    }
}
