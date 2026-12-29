<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Modules\Marketing\Application\SeoSsoSession;
use App\Modules\Marketing\Experience\Controllers\SeoSsoGatewayController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class AndySeoSsoSessionTest extends TestCase
{
    use RefreshDatabase;

    private string $sid = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMN';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config([
            'session.driver' => 'database', 'session.domain' => null,
            'andy-app-access.enabled' => true, 'andy-app-access.private_transport_verified' => true,
            'andy-app-access.apps.seo.enabled' => true,
            'seo-native.enabled' => true, 'seo-native.private_access_verified' => true,
            'seo-native.origin' => 'https://synthetic-node.tail123.ts.net:10444',
            'seo-sso.enabled' => true, 'seo-sso.transport_verified' => true,
            'seo-sso.public_origin' => 'https://seo.beyourlover.com',
            'seo-sso.upstream_origin' => 'https://synthetic-node.tail123.ts.net:10447',
            'seo-sso.hmac_key' => str_repeat('a', 64), 'seo-sso.cache_store' => 'array',
        ]);
    }

    private function actor(): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $role = Role::firstOrCreate(['key' => 'seo-r9-operator'], ['label' => 'SEO R9']);
        $role->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['key' => 'marketing.view'], ['label' => 'Marketing'])->id]);
        $user->roles()->attach($role);
        config(['andy-app-access.apps.seo.allowed_erp_ids' => [(string) $user->id]]);
        DB::table('sessions')->insert(['id' => $this->sid, 'user_id' => $user->id, 'payload' => 'synthetic', 'last_activity' => now()->getTimestamp()]);

        return $user;
    }

    public function test_launch_hides_the_single_use_post_form_and_submits_exactly_once_without_a_button(): void
    {
        $actor = $this->actor();
        $request = Request::create('https://erp.beyourlover.com/seo', 'GET');
        $request->setUserResolver(fn () => $actor);
        $session = app('session.store');
        $session->setId($this->sid);
        $request->setLaravelSession($session);
        $controller = app(SeoSsoGatewayController::class);
        $response = $controller->launch($request);
        $this->assertSame(200, $response->getStatusCode());
        $html = (string) $response->getContent();
        $this->assertStringContainsString('正在进入 Andy SEO OS', $html);
        $this->assertStringNotContainsString('<button', $html);
        $this->assertSame(1, substr_count($html, 'f.submit()'));
        $this->assertStringContainsString('if(!f.dataset.submitted)', $html);
        $this->assertStringContainsString('action="https://seo.beyourlover.com/_andy_sso_exchange" hidden', $html);
        $this->assertStringContainsString('form-action https://seo.beyourlover.com;', (string) $response->headers->get('Content-Security-Policy'));
        $this->assertSame('strict-origin', $response->headers->get('Referrer-Policy'));
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->assertMatchesRegularExpression('/name="code" value="[a-f0-9]{64}"/', $html);
        preg_match('/name="code" value="([a-f0-9]{64})"/', $html, $match);
        $grant = app(SeoSsoSession::class)->exchange($match[1]);
        $this->assertNotNull($grant);
        $this->assertNull(app(SeoSsoSession::class)->exchange($match[1]));
        $this->assertSame($actor->id, app(SeoSsoSession::class)->verifiedUser($grant)->id);
    }

    public function test_exchange_is_one_time_and_logout_revokes_all(): void
    {
        $user = $this->actor();
        $service = app(SeoSsoSession::class);
        $code = $service->issue($user, $this->sid);
        $this->assertTrue(SeoSsoSession::validOpaque($code));
        $grant = $service->exchange($code);
        $this->assertTrue(SeoSsoSession::validOpaque($grant));
        $this->assertNull($service->exchange($code));
        $this->assertSame($user->id, $service->verifiedUser($grant)->id);
        DB::table('sessions')->where('id', $this->sid)->delete();
        $this->assertNull($service->verifiedUser($grant));
    }

    public function test_expired_session_revocation_and_feature_off(): void
    {
        $user = $this->actor();
        $service = app(SeoSsoSession::class);
        $code = $service->issue($user, $this->sid);
        DB::table('sessions')->where('id', $this->sid)->update(['last_activity' => now()->subHours(3)->getTimestamp()]);
        $this->assertNull($service->exchange($code));
        DB::table('sessions')->where('id', $this->sid)->update(['last_activity' => now()->getTimestamp()]);
        $grant = $service->exchange($service->issue($user, $this->sid));
        $this->assertNotNull($grant);
        config(['andy-app-access.apps.seo.allowed_erp_ids' => []]);
        $this->assertNull($service->verifiedUser($grant));
        $this->assertNull($service->issue($user, $this->sid));
        config(['seo-sso.enabled' => false]);
        $this->assertNull(SeoSsoSession::publicOrigin());
    }

    public function test_spoofed_host_missing_adapter_and_bad_paths_are_denied(): void
    {
        $this->actor();
        $this->get('/internal/seo-sso/gateway')->assertNotFound();
        $this->get('https://seo.beyourlover.com/internal/seo-sso/gateway')->assertStatus(400);
        foreach (['//evil.test', '/../x.php', '/a/../../x.php', '/%2e%2e/a', '/a%2fb.php', '/x.php#abc', '/a\\b.php'] as $uri) {
            $this->assertFalse(SeoSsoGatewayController::safeUri($uri), $uri);
        }
        $this->assertTrue(SeoSsoGatewayController::safeUri('/andy-content.php?section=keywords'));
        foreach (['/config/sp-config.php', '/cron.php', '/login.php', '/api/test.php', '/aibot-collect.php', '/__andy_dispatch.php'] as $path) {
            $this->assertFalse(SeoSsoGatewayController::allowedPath($path), $path);
        }
    }

    public function test_cross_origin_exchange_and_proxy_cannot_forward_erp_cookie_or_spoofed_identity(): void
    {
        $user = $this->actor();
        $service = app(SeoSsoSession::class);
        $code = $service->issue($user, $this->sid);
        $request = Request::create('https://seo.beyourlover.com/internal/seo-sso/gateway', 'POST', ['code' => $code], [], [], [
            'ANDY_SEO_ORIGINAL_URI' => '/_andy_sso_exchange', 'HTTP_ORIGIN' => 'https://untrusted.example',
        ], 'code='.$code);
        $ctl = app(SeoSsoGatewayController::class);
        $this->assertSame(403, $ctl->gateway($request)->getStatusCode());
        $request->headers->set('Origin', 'https://erp.beyourlover.com');
        $response = $ctl->gateway($request);
        $this->assertSame(303, $response->getStatusCode());
        $cookies = $response->headers->getCookies();
        $grant = collect($cookies)->first(fn ($c) => $c->getName() === SeoSsoSession::COOKIE);
        $this->assertTrue($grant->isSecure());
        $this->assertTrue($grant->isHttpOnly());
        $this->assertNull($grant->getDomain());
        Http::fake(['https://synthetic-node.tail123.ts.net:10447/*' => Http::response('native', 200, ['Content-Type' => 'text/html', 'Set-Cookie' => ['ANDYSEO_NATIVE=abcdefghijklmnopqrstuv; Path=/; Secure; HttpOnly', 'erp_session=bad; Path=/']])]);
        $req = Request::create('https://seo.beyourlover.com/internal/seo-sso/gateway', 'GET', [], [
            SeoSsoSession::COOKIE => $grant->getValue(), 'erp_session' => 'secret', 'ANDYSEO_NATIVE' => 'abcdefghijklmnopqrstuv',
        ], [], ['ANDY_SEO_ORIGINAL_URI' => '/andy-content.php?section=keywords', 'HTTP_X_ANDY_SEO_ACTOR' => '999999']);
        $proxied = $ctl->gateway($req);
        $this->assertSame(200, $proxied->getStatusCode());
        $this->assertSame('native', $proxied->getContent());
        Http::assertSent(function ($out) use ($user) {
            return $out->hasHeader('X-Andy-Seo-Actor', (string) $user->id)
                && $out->hasHeader('Cookie', 'ANDYSEO_NATIVE=abcdefghijklmnopqrstuv')
                && ! str_contains(json_encode($out->headers()), 'secret')
                && ! str_contains(json_encode($out->headers()), '999999');
        });
        $this->assertCount(1, $proxied->headers->getCookies());
        $req->server->set('ANDY_SEO_ORIGINAL_URI', '/cron.php');
        $this->assertSame(403, $ctl->gateway($req)->getStatusCode());
    }

    public function test_verified_static_snapshot_stays_behind_sso_and_exact_versions_only(): void
    {
        $user = $this->actor();
        $service = app(SeoSsoSession::class);
        $grant = $service->exchange($service->issue($user, $this->sid));
        $dir = sys_get_temp_dir().'/andy-seo-static-fixture-'.bin2hex(random_bytes(8));
        mkdir($dir.'/css', 0700, true);
        $css = 'body{color:#123456}';
        $sha = hash('sha256', $css);
        file_put_contents($dir.'/css/native.css', $css);
        $manifest = json_encode(['format'=>1,'assets'=>['/css/native.css'=>[
            'size'=>strlen($css),'sha256'=>$sha,'content_type'=>'text/css; charset=utf-8','queries'=>['','v1.2.0'],
        ]]]);
        file_put_contents($dir.'/_mirror_manifest.json', $manifest);
        config(['seo-sso.static_mirror_directory'=>$dir,'seo-sso.static_mirror_manifest_sha256'=>hash('sha256',$manifest)]);
        Http::fake(['https://synthetic-node.tail123.ts.net:10447/*'=>Http::response('native',200,['Content-Type'=>'text/css'])]);
        $ctl=app(SeoSsoGatewayController::class);
        $request=fn($uri,$method='GET',$cookie=null,$etag=null)=>Request::create(
            'https://seo.beyourlover.com/internal/seo-sso/gateway',$method,[], ($cookie??$grant) !== '' ? [SeoSsoSession::COOKIE=>$cookie??$grant] : [],[],
            array_filter(['ANDY_SEO_ORIGINAL_URI'=>$uri,'HTTP_IF_NONE_MATCH'=>$etag],fn($v)=>$v!==null));
        try {
            $anonymous=$ctl->gateway($request('/css/native.css?v1.2.0','GET',''));
            $this->assertSame(302,$anonymous->getStatusCode());
            $this->assertStringNotContainsString($css,(string)$anonymous->getContent());
            $r=$ctl->gateway($request('/css/native.css?v1.2.0'));
            $this->assertSame(200,$r->getStatusCode());
            $this->assertSame($css,$r->getContent());
            $this->assertSame('text/css; charset=utf-8',$r->headers->get('Content-Type'));
            $this->assertSame('"'.$sha.'"',$r->headers->get('ETag'));
            $this->assertSame('verified-mirror',$r->headers->get('X-Andy-Seo-Static'));
            $this->assertTrue($r->headers->hasCacheControlDirective('private'));
            $this->assertTrue($r->headers->hasCacheControlDirective('no-cache'));
            $this->assertFalse($r->headers->hasCacheControlDirective('public'));
            $this->assertSame('nosniff',$r->headers->get('X-Content-Type-Options'));
            $head=$ctl->gateway($request('/css/native.css','HEAD'));
            $this->assertSame(200,$head->getStatusCode());
            $this->assertSame('',$head->getContent());
            $this->assertSame((string)strlen($css),$head->headers->get('Content-Length'));
            $notModified=$ctl->gateway($request('/css/native.css','GET',$grant,'"'.$sha.'"'));
            $this->assertSame(304,$notModified->getStatusCode());
            $this->assertSame('',$notModified->getContent());
            Http::assertNothingSent();
            $unknown=$ctl->gateway($request('/css/native.css?v2.0.0'));
            $this->assertSame('native',$unknown->getContent());
            $dynamic=$ctl->gateway($request('/andy-content.php?section=growth'));
            $this->assertTrue($dynamic->headers->hasCacheControlDirective('no-store'));
            $this->assertNull($dynamic->headers->get('X-Andy-Seo-Static'));
            file_put_contents($dir.'/css/native.css', 'tampered');
            $this->assertSame('native',$ctl->gateway($request('/css/native.css'))->getContent());
            file_put_contents($dir.'/css/native.css',$css);
            file_put_contents($dir.'/_mirror_manifest.json',$manifest.' ');
            $this->assertSame('native',$ctl->gateway($request('/css/native.css'))->getContent());
            file_put_contents($dir.'/_mirror_manifest.json',$manifest);
            $this->assertSame(403,$ctl->gateway($request('/config/sp-config.php'))->getStatusCode());
            DB::table('sessions')->where('id',$this->sid)->delete();
            $revoked=$ctl->gateway($request('/css/native.css','GET',$grant,'"'.$sha.'"'));
            $this->assertSame(302,$revoked->getStatusCode());
            $this->assertNull($revoked->headers->get('X-Andy-Seo-Static'));
            Http::assertSentCount(4);
        } finally {
            \Illuminate\Support\Facades\File::deleteDirectory($dir);
        }
    }

    public function test_only_read_only_alert_poll_is_allowed_on_native_post(): void
    {
        $actor = $this->actor();
        $sessions = app(SeoSsoSession::class);
        $grant = $sessions->exchange($sessions->issue($actor, $this->sid));
        $controller = app(SeoSsoGatewayController::class);
        Http::fake(['https://synthetic-node.tail123.ts.net:10447/*' => Http::response('{"notification":"","unseen_notification":0}', 200)]);
        $req = function (string $sec, string $view) use ($grant) {
            $body = http_build_query(['sec' => $sec, 'view' => $view]);

            return Request::create('https://seo.beyourlover.com/internal/seo-sso/gateway', 'POST', ['sec' => $sec, 'view' => $view],
                [SeoSsoSession::COOKIE => $grant], [], ['ANDY_SEO_ORIGINAL_URI' => '/alerts.php', 'HTTP_ORIGIN' => 'https://seo.beyourlover.com', 'CONTENT_TYPE' => 'application/x-www-form-urlencoded'], $body);
        };
        $this->assertSame(403, $controller->gateway($req('fetch_alerts', '1'))->getStatusCode());
        $this->assertSame(403, $controller->gateway($req('delete_all_alerts', '0'))->getStatusCode());
        $this->assertSame(200, $controller->gateway($req('fetch_alerts', '0'))->getStatusCode());
        $this->assertSame(200, $controller->gateway($req('fetch_alerts', ''))->getStatusCode());
        Http::assertSentCount(2);
    }
}
