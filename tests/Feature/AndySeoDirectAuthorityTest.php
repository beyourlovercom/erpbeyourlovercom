<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Modules\Marketing\Application\SeoDirectAuthority;
use App\Modules\Marketing\Experience\Controllers\SeoNativeEntryController;
use App\Modules\Marketing\Experience\Controllers\SeoSsoGatewayController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class AndySeoDirectAuthorityTest extends TestCase
{
    use RefreshDatabase;

    private string $temp;

    private string $sid = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMN';

    private string $bearer;

    private string $ticketPublic;

    private string $controlPublic;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->temp = sys_get_temp_dir().'/seo-direct-'.bin2hex(random_bytes(8));
        mkdir($this->temp, 0700);
        foreach (['ticket', 'control'] as $name) {
            $pair = sodium_crypto_sign_keypair();
            file_put_contents($this->temp.'/'.$name, bin2hex(sodium_crypto_sign_secretkey($pair)));
            $this->{$name.'Public'} = sodium_crypto_sign_publickey($pair);
        }
        $this->bearer = bin2hex(random_bytes(32));
        file_put_contents($this->temp.'/bearer', $this->bearer);
        config([
            'session.driver' => 'database', 'session.domain' => null,
            'andy-app-access.enabled' => true, 'andy-app-access.private_transport_verified' => true,
            'andy-app-access.apps.seo.enabled' => true,
            'seo-sso.public_origin' => 'https://seo.beyourlover.com',
            'seo-sso.direct.control_enabled' => true, 'seo-sso.direct.enabled' => true, 'seo-sso.direct.verified' => true,
            'seo-sso.direct.ticket_key_file' => $this->temp.'/ticket',
            'seo-sso.direct.control_key_file' => $this->temp.'/control',
            'seo-sso.direct.control_bearer_file' => $this->temp.'/bearer',
        ]);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->temp.'/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->temp);
        parent::tearDown();
    }

    private function actor(): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $role = Role::firstOrCreate(['key' => 'seo-direct-operator'], ['label' => 'SEO Direct']);
        $role->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['key' => 'marketing.view'], ['label' => 'Marketing'])->id]);
        $user->roles()->attach($role);
        config(['andy-app-access.apps.seo.allowed_erp_ids' => [(string) $user->id]]);
        DB::table('sessions')->insert(['id' => $this->sid, 'user_id' => $user->id, 'payload' => 'synthetic', 'last_activity' => now()->getTimestamp()]);

        return $user;
    }

    private function payload(string $token, string $key): array
    {
        [$h, $p, $s] = explode('.', $token);
        $decode = static fn ($str) => base64_decode(strtr($str, '-_', '+/'), true);
        $this->assertTrue(sodium_crypto_sign_verify_detached($decode($s), $h.'.'.$p, $key));

        return json_decode($decode($p), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_ticket_and_projection_are_independent_signed_identity_only_and_expire(): void
    {
        $u = $this->actor();
        $service = app(SeoDirectAuthority::class);
        $t = $service->issue($u, $this->sid);
        $this->assertNotNull($t);
        $ticket = $this->payload($t, $this->ticketPublic);
        $this->assertSame($u->id, $ticket['actor']);
        $this->assertSame('seo.beyourlover.com', $ticket['aud']);
        $this->assertSame(60, $ticket['exp'] - $ticket['iat']);
        $this->assertSame(7200, $ticket['session_exp'] - $ticket['iat']);
        $this->assertSame(2, $ticket['site']);
        $this->assertStringNotContainsString($this->sid, json_encode($ticket));
        $this->assertNull($service->projection(str_repeat('0', 64)));
        usleep(3000);
        $snap = $this->payload($service->projection($this->bearer), $this->controlPublic);
        $this->assertSame('seo.beyourlover.com:control', $snap['aud']);
        $this->assertGreaterThan($ticket['floor'], $snap['seq']);
        $this->assertSame(60, $snap['exp'] - $snap['iat']);
        $this->assertSame($ticket['binding'], $snap['sessions'][0]['binding']);
        $this->assertSame($ticket['scope'], $snap['sessions'][0]['scope']);
        $this->assertStringNotContainsString($this->sid, json_encode($snap));
        DB::table('sessions')->where('id', $this->sid)->delete();
        $this->assertSame([], $this->payload($service->projection($this->bearer), $this->controlPublic)['sessions']);
        $this->assertNull($service->issue($u, $this->sid));
    }

    public function test_direct_launch_is_single_click_and_legacy_gateway_is_disabled_even_when_misconfigured(): void
    {
        $u = $this->actor();
        $request = Request::create('https://erp.beyourlover.com/seo', 'GET');
        $request->setUserResolver(fn () => $u);
        $session = app('session.store');
        $session->setId($this->sid);
        $request->setLaravelSession($session);
        $this->assertSame('https://seo.beyourlover.com/', SeoNativeEntryController::nativeEntryUrl());
        $response = app(SeoNativeEntryController::class)($request);
        $this->assertSame(200, $response->getStatusCode());
        $html = $response->getContent();
        $this->assertStringContainsString('action="https://seo.beyourlover.com/_andy_sso_exchange"', $html);
        $this->assertSame(1, substr_count($html, 'f.submit()'));
        $this->assertStringNotContainsString('<button', $html);
        $this->assertStringNotContainsString('ts.net', $html);
        preg_match('/name="code" value="([A-Za-z0-9_.-]+)"/', $html, $match);
        $this->payload($match[1], $this->ticketPublic);
        $this->assertSame(404, app(SeoSsoGatewayController::class)->gateway(Request::create('https://seo.beyourlover.com/internal/seo-sso/gateway'))->getStatusCode());
        config(['seo-sso.direct.verified' => false]);
        $this->assertNull(SeoNativeEntryController::nativeEntryUrl());
        $this->assertSame(403, app(SeoNativeEntryController::class)($request)->getStatusCode());
        $this->assertSame(404, app(SeoSsoGatewayController::class)->gateway(Request::create('https://seo.beyourlover.com/internal/seo-sso/gateway'))->getStatusCode());
    }

    public function test_projection_endpoint_denies_bad_bearer_and_permission_revocation(): void
    {
        $u = $this->actor();
        $url = 'https://erp.beyourlover.com/internal/seo-direct/projection';
        $this->get($url)->assertForbidden();
        $this->get($url.'?a=1', ['Authorization' => 'Bearer '.$this->bearer])->assertForbidden();
        $r = $this->get($url, ['Authorization' => 'Bearer '.$this->bearer])->assertOk();
        $this->assertCount(1, $this->payload($r->getContent(), $this->controlPublic)['sessions']);
        config(['andy-app-access.apps.seo.allowed_erp_ids' => []]);
        $this->assertSame([], $this->payload($this->get($url, ['Authorization' => 'Bearer '.$this->bearer])->assertOk()->getContent(), $this->controlPublic)['sessions']);
        $this->assertNull(app(SeoDirectAuthority::class)->issue($u, $this->sid));
    }

    public function test_staging_control_can_soak_without_enabling_direct_launch(): void
    {
        $u = $this->actor();
        config(['seo-sso.direct.enabled' => false, 'seo-sso.direct.verified' => false]);
        $this->assertFalse(SeoDirectAuthority::ready());
        $this->assertTrue(SeoDirectAuthority::controlReady());
        $this->assertNull(app(SeoDirectAuthority::class)->issue($u, $this->sid));
        $this->assertCount(1, $this->payload(app(SeoDirectAuthority::class)->projection($this->bearer), $this->controlPublic)['sessions']);
        config(['seo-sso.direct.control_enabled' => false]);
        $this->assertNull(app(SeoDirectAuthority::class)->projection($this->bearer));
    }
}
