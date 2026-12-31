<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Identity\Application\MailNativeSession;
use App\Modules\Identity\Experience\Controllers\MailNativeGatewayController;
use App\Modules\Identity\Experience\Controllers\VitaMailGatewayController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class VitaMailScopedGatewayTest extends TestCase
{
    use RefreshDatabase;

    public function test_vita_only_scoped_exchange_and_original_session_isolation(): void
    {
        $owner = User::factory()->create(['id' => 1, 'is_active' => true]);
        $vita = User::factory()->create(['id' => 18, 'is_active' => true]);
        $sid = str_repeat('A', 40);
        $oid = str_repeat('B', 40);
        config(['session.driver' => 'database', 'session.domain' => null, 'mail-native.enabled' => true,
            'mail-native.transport_verified' => true, 'mail-native.public_origin' => 'https://mail.beyourlover.com',
            'mail-native.cache_store' => 'array', 'mail-native.bindings' => [
                'owner' => ['erp_user_id' => 1], 'vita' => ['erp_user_id' => 18],
            ], 'support_triage.enabled' => true, 'support_triage.mailbox' => str_repeat('a', 32), 'support_triage.vita_actor_id' => 18,
        ]);
        foreach ([[$vita, $sid], [$owner, $oid]] as [$u, $id]) {
            DB::table('sessions')->insert(['id' => $id, 'user_id' => $u->id, 'payload' => 'synthetic', 'last_activity' => now()->timestamp]);
        }
        $s = app(MailNativeSession::class);
        $g = app(VitaMailGatewayController::class);
        $normal = app(MailNativeGatewayController::class);
        $req = fn ($path, $method = 'GET', $data = [], $cookies = [], $origin = 'https://mail.beyourlover.com') => Request::create('https://mail.beyourlover.com/internal/mail-native/vita-gateway', $method, $data, $cookies, [], ['ANDY_MAIL_ORIGINAL_URI' => $path, 'HTTP_ORIGIN' => $origin]);
        $this->assertSame(404, $g->gateway($req('/vita/api/auth/me'))->getStatusCode());
        config(['mail-native.vita_scoped_enabled' => true]);
        // The genuine cross-origin browser form requires a non-opaque Origin.
        // strict-origin sends only the ERP origin, never its URL or form code.
        $launch = Request::create('https://erp.beyourlover.com/mail/vita');
        $session = app('session')->driver();
        $session->setId($sid);
        $launch->setLaravelSession($session);
        $launch->setUserResolver(fn () => $vita);
        $response = $g->launch($launch);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('strict-origin', $response->headers->get('Referrer-Policy'));
        $this->assertStringContainsString('action="https://mail.beyourlover.com/vita/_andy_mail_exchange"', $response->getContent());
        $this->assertStringContainsString('form-action https://mail.beyourlover.com', $response->headers->get('Content-Security-Policy'));
        $ordinary = $s->exchange($s->issue($vita, $sid));
        $this->assertNotNull($ordinary);
        $wrong = $g->gateway($req('/vita/_andy_mail_exchange', 'POST', ['code' => $s->issue($owner, $oid)], [], MailNativeSession::ERP_ORIGIN));
        $this->assertSame(403, $wrong->getStatusCode());
        $this->assertCount(0, $wrong->headers->getCookies());
        $ticket = $s->issue($vita, $sid);
        $this->assertSame(403, $g->gateway($req('/vita/_andy_mail_exchange', 'POST', ['code' => $ticket]))->getStatusCode());
        $this->assertSame(403, $g->gateway($req('/vita/_andy_mail_exchange', 'POST', ['code' => $ticket], [], 'null'))->getStatusCode());
        $ex = $g->gateway($req('/vita/_andy_mail_exchange', 'POST', ['code' => $ticket], [MailNativeSession::COOKIE => $ordinary], MailNativeSession::ERP_ORIGIN));
        $this->assertSame(303, $ex->getStatusCode());
        $this->assertSame('/vita/', $ex->headers->get('Location'));
        $cookies = $ex->headers->getCookies();
        $this->assertCount(1, $cookies);
        $this->assertSame(VitaMailGatewayController::COOKIE, $cookies[0]->getName());
        $this->assertSame('/vita/', $cookies[0]->getPath());
        $this->assertTrue($cookies[0]->isHttpOnly());
        $token = $cookies[0]->getValue();
        $this->assertNotSame($ordinary, $token);
        $this->assertSame(403, $g->gateway($req('/vita/_andy_mail_exchange', 'POST', ['code' => $ticket], [], MailNativeSession::ERP_ORIGIN))->getStatusCode());
        foreach ([[MailNativeSession::COOKIE => $ordinary], [VitaMailGatewayController::COOKIE => $ordinary]] as $bad) {
            $this->assertSame(401, $g->gateway($req('/vita/api/accounts', 'GET', [], $bad))->getStatusCode());
        }
        $scoped = [VitaMailGatewayController::COOKIE => $token, MailNativeSession::COOKIE => $ordinary];
        $this->assertSame('18', json_decode($g->gateway($req('/vita/api/auth/me', 'GET', [], $scoped))->getContent(), true)['user']['id']);
        $this->assertSame(404, $g->gateway($req('/api/auth/me', 'GET', [], $scoped))->getStatusCode());
        $this->assertSame(404, $g->gateway($req('/vita/api/auth/login', 'POST', [], $scoped))->getStatusCode());
        $this->assertSame(403, $g->gateway($req('/vita/api/vita-local-sent', 'GET', [], $scoped))->getStatusCode());
        config(['mail-native.vita_local_sent_enabled' => true]);
        $this->assertSame(401, $g->gateway($req('/vita/api/vita-local-sent', 'GET', [], [MailNativeSession::COOKIE => $ordinary]))->getStatusCode());
        $this->assertSame(403, $g->gateway($req('/vita/api/vita-local-sent', 'POST', [], $scoped))->getStatusCode());
        $this->assertSame(422, $g->gateway($req('/vita/api/vita-local-sent?offset=xyz', 'GET', [], $scoped))->getStatusCode());
        $this->assertSame(403, $normal->gateway($req('/api/vita-local-sent', 'GET', [], [MailNativeSession::COOKIE => $ordinary]))->getStatusCode());
        $logout = $g->gateway($req('/vita/api/auth/logout', 'POST', [], $scoped));
        $this->assertSame(200, $logout->getStatusCode());
        $this->assertSame(VitaMailGatewayController::COOKIE, $logout->headers->getCookies()[0]->getName());
        $this->assertNull($s->verified($token));
        $this->assertSame(18, (int) $s->verified($ordinary)->id);
        $this->assertSame('18', json_decode($normal->gateway($req('/api/auth/me', 'GET', [], [MailNativeSession::COOKIE => $ordinary]))->getContent(), true)['user']['id']);
    }
}
