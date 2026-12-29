<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\User;
use App\Modules\Identity\Application\MailNativeDetailTiming;
use App\Modules\Identity\Application\MailNativeSession;
use App\Modules\Identity\Experience\Controllers\MailNativeGatewayController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class MailNativeGatewayTest extends TestCase
{
    use RefreshDatabase;

    private const MB = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const MSG = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private function req(string $path, string $method = 'GET', array $body = [], ?string $token = null, string $origin = 'https://mail.beyourlover.com', string $host = 'mail.beyourlover.com'): Request
    {
        return Request::create('https://'.$host.'/internal/mail-native/gateway', $method, $body, $token ? [MailNativeSession::COOKIE => $token] : [], [],
            ['ANDY_MAIL_ORIGINAL_URI' => $path, 'HTTP_ORIGIN' => $origin]);
    }

    public function test_detail_timing_only_exposes_allowlisted_bounded_numeric_phases(): void
    {
        $timings = MailNativeDetailTiming::canonical('mail_gateway;dur=23.5, mail_hot_cache;dur=0, unknown;dur=1, mail_service;dur=2;desc="secret", mail_ticket_projection;dur=999999, mail_order_projection;dur=4');
        $this->assertSame(['mail_gateway' => 23.5, 'mail_hot_cache' => 0.0, 'mail_order_projection' => 4.0], $timings);
        $this->assertSame('mail_gateway;dur=23.50, mail_hot_cache;dur=0.00, mail_order_projection;dur=4.00, mail_native_acl;dur=1.00', MailNativeDetailTiming::header($timings + ['mail_native_acl' => 1.0, 'mail_native_original' => INF, 'mail_native_projection' => -3, 'secret' => 17]));
    }

    public function test_exact_read_both_entries_no_write_no_remote_html_and_service_failure(): void
    {
        $u = User::factory()->create(['is_active' => true, 'permission_mode' => 'custom']);
        $sid = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMN';
        config(['session.driver' => 'database', 'session.domain' => null, 'mail-native.enabled' => true, 'mail-native.transport_verified' => true, 'mail-native.public_origin' => 'https://mail.beyourlover.com', 'mail-native.cache_store' => 'array',
            'mail-native.bindings' => ['admin' => ['erp_user_id' => $u->id, 'password_hash' => password_hash('password', PASSWORD_DEFAULT)]],
            'byl_mail_center.pilot' => true, 'byl_mail_center.workspace_pilot' => true, 'byl_mail_center.endpoint' => 'http://127.0.0.1:19876', 'byl_mail_center.signing_key' => base64_encode(str_repeat('x', 32))]);
        DB::table('sessions')->insert(['id' => $sid, 'user_id' => $u->id, 'payload' => 'synthetic', 'last_activity' => now()->timestamp]);
        $available = true;
        Http::preventStrayRequests();
        Http::fake(function ($r) use ($u, &$available) {
            if (! $available) {
                return Http::response([], 503);
            }
            $this->assertTrue($r->hasHeader('X-BYL-Actor', 'erp-'.$u->id));
            if (str_ends_with($r->url(), '/settings')) {
                return Http::response(['mailboxes' => [['id' => self::MB, 'address' => 'support@example.invalid', 'enabled' => true, 'read' => true]]]);
            }
            if (str_ends_with($r->url(), '/folders/inbox/search')) {
                return Http::response(['items' => [['id' => self::MSG, 'subject' => 'Shipping update #58241', 'from' => 'Emma <buyer@example.invalid>', 'to' => 'support@example.invalid', 'sort_at' => 1766400000, 'unread' => true]], 'total' => 1, 'next' => null]);
            }
            if (str_ends_with($r->url(), '/messages/'.self::MSG)) {
                return Http::response(['subject' => 'Shipping update #58241', 'from' => 'Emma <buyer@example.invalid>', 'to' => 'support@example.invalid', 'sort_at' => 1766400000, 'text' => 'Synthetic body', 'body_html' => '<script>alert(1)</script><img src="https://tracker.invalid/pixel">']);
            }

            return Http::response([], 403);
        });
        $s = app(MailNativeSession::class);
        $g = app(MailNativeGatewayController::class);
        $ticket = $s->issue($u, $sid);
        $this->assertSame(403, $g->gateway($this->req('/_andy_mail_exchange', 'POST', ['code' => $ticket], null, 'https://wrong.invalid'))->getStatusCode());
        $exchange = $g->gateway($this->req('/_andy_mail_exchange', 'POST', ['code' => $ticket], null, MailNativeSession::ERP_ORIGIN));
        $this->assertSame(303, $exchange->getStatusCode());
        $erp = $exchange->headers->getCookies()[0]->getValue();
        $this->assertSame(403, $g->gateway($this->req('/_andy_mail_exchange', 'POST', ['code' => $ticket], null, MailNativeSession::ERP_ORIGIN))->getStatusCode());
        $login = $g->gateway($this->req('/api/auth/login', 'POST', ['email' => 'admin', 'password' => 'password']));
        $this->assertSame(200, $login->getStatusCode());
        $independent = $login->headers->getCookies()[0]->getValue();
        $id = self::MB.'~'.self::MSG.'~inbox';
        // Actual HTTP route with dedicated FastCGI server metadata; no production hostname resolution.
        $this->withServerVariables(['ANDY_MAIL_ORIGINAL_URI' => '/api/emails/'.$id])
            ->withUnencryptedCookie(MailNativeSession::COOKIE, $erp)->withCredentials()
            ->getJson('https://mail.beyourlover.com/internal/mail-native/gateway')
            ->assertOk()->assertJsonPath('email.originalMessageId', self::MSG)
            ->assertHeaderContains('Cache-Control', 'no-store');

        foreach ([$erp, $independent] as $token) {
            $result = $g->gateway($this->req('/api/emails?accountId='.self::MB.'&limit=50&offset=0', 'GET', [], $token));
            $this->assertSame(200, $result->getStatusCode(), $result->getContent());
            $this->assertSame($id, json_decode($result->getContent(), true)['emails'][0]['id']);
            $detail = $g->gateway($this->req('/api/emails/'.$id, 'GET', [], $token));
            $this->assertSame(200, $detail->getStatusCode(), $detail->getContent());
            $email = json_decode($detail->getContent(), true)['email'];
            $this->assertSame(self::MSG, $email['originalMessageId']);
            $this->assertSame('Synthetic body', $email['bodyText']);
            $this->assertNull($email['bodyHtml']);
            $this->assertSame([], $email['bylOrders']);
            $this->assertSame(403, $g->gateway($this->req('/api/send', 'POST', [], $token))->getStatusCode());
            $this->assertSame(403, $g->gateway($this->req('/api/emails/'.$id, 'PATCH', [], $token))->getStatusCode());
            $this->assertSame(403, $g->gateway($this->req('/api/emails/'.str_repeat('d', 32).'~'.self::MSG.'~inbox', 'GET', [], $token))->getStatusCode());
        }
        // Existing order relation, shared by the two entry modes; revoke business scope without revoking mail.
        $permission = Permission::firstOrCreate(['key' => 'orders.view'], ['label' => 'Orders']);
        $u->customPermissions()->attach($permission);
        $customer = DB::table('customers')->insertGetId(['name' => 'Emma synthetic']);
        $order = DB::table('orders')->insertGetId(['customer_id' => $customer, 'internal_order_number' => 'PRIVATE-58241', 'external_order_number' => '58241', 'source_type' => 'manual', 'order_kind' => 'customer', 'order_date' => '2026-12-23', 'order_status' => 'completed']);
        DB::table('mail_business_links')->insert(['mailbox' => self::MB, 'message' => self::MSG, 'object_type' => 'order', 'object_id' => $order, 'actor_id' => $u->id, 'linked_at' => now()]);
        DB::table('shipments')->insert(['order_id' => $order, 'shipment_status' => 'shipped', 'carrier' => '4PX', 'tracking_number' => 'R2-SYNTH-TRACK-58241']);
        foreach ([$erp, $independent] as $token) {
            $reply = $g->gateway($this->req('/api/emails/'.$id, 'GET', [], $token));
            $this->assertSame('58241', json_decode($reply->getContent(), true)['email']['bylOrders'][0]['number']);
            $this->assertSame('R2-SYNTH-TRACK-58241', json_decode($reply->getContent(), true)['email']['bylOrders'][0]['shipping'][0]['tracking_number']);
            $this->assertStringNotContainsString('PRIVATE-58241', $reply->getContent());
            $this->assertSame(403, $g->gateway($this->req('/api/emails/'.$id.'/byl-ticket/123', 'GET', [], $token))->getStatusCode());
        }
        $u->customPermissions()->detach($permission);
        $reply = $g->gateway($this->req('/api/emails/'.$id, 'GET', [], $independent));
        $this->assertSame(200, $reply->getStatusCode());
        $timing = $reply->headers->get('Server-Timing');
        foreach (['mail_gateway', 'mail_native_acl', 'mail_native_original', 'mail_native_projection'] as $phase) {
            $this->assertStringContainsString($phase.';dur=', $timing);
        }
        $this->assertStringNotContainsString(self::MSG, $timing);
        $this->assertStringContainsString('no-store', $reply->headers->get('Cache-Control'));
        $this->assertSame([], json_decode($reply->getContent(), true)['email']['bylOrders']);
        $available = false;
        $this->assertSame(503, $g->gateway($this->req('/api/accounts', 'GET', [], $erp))->getStatusCode());
        $this->assertSame(404, $g->gateway($this->req('/api/accounts', 'GET', [], $erp, 'https://mail.beyourlover.com', 'erp.beyourlover.com'))->getStatusCode());
        DB::table('sessions')->where('id', $sid)->delete();
        $this->assertSame(401, $g->gateway($this->req('/api/accounts', 'GET', [], $erp))->getStatusCode());
        $denied = $g->gateway($this->req('/api/emails/'.$id, 'GET', [], $erp));
        $this->assertSame(401, $denied->getStatusCode());
        $this->assertFalse($denied->headers->has('Server-Timing'));
        $this->assertSame(200, $g->gateway($this->req('/api/auth/me', 'GET', [], $independent))->getStatusCode());
        $this->assertDatabaseCount('mail_business_links', 1);
    }
}
