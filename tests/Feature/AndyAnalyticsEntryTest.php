<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Modules\Shell\Application\ErpShellNavigation;
use App\Modules\Shell\Application\WorkspacePreference;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class AndyAnalyticsEntryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function actor(array $permissions, string $roleKey): User
    {
        $role = Role::firstOrCreate(['key' => $roleKey], ['label' => $roleKey]);
        foreach ($permissions as $key) {
            $role->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['key' => $key], ['label' => $key])->id]);
        }
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);
        return $user;
    }

    public function test_analytics_requires_authenticated_internal_marketing_permission(): void
    {
        $this->get('/ana')->assertRedirect('/login');
        $reader = $this->actor(['dashboard.view'], 'analytics-denied');
        $this->actingAs($reader)->get('/ana')->assertForbidden();
        $dealer = $this->actor(['marketing.view'], 'dealer_external');
        $this->actingAs($dealer)->get('/ana')->assertStatus(403);
        $authorized = $this->actor(['marketing.view'], 'analytics-reader');
        $response = $this->actingAs($authorized)->get('/ana');
        $response->assertOk()->assertHeader('X-Robots-Tag','noindex, nofollow')
            ->assertHeader('X-Content-Type-Options','nosniff')
            ->assertSee('Andy Analytics OS', false)
            ->assertSee('href="/marketing" aria-label="返回 ERP"', false)
            ->assertSee('数据待接入', false)
            ->assertDontSee('http://127.0.0.1:4320', false);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString("connect-src 'none'", $response->headers->get('Content-Security-Policy'));
        $content=$response->getContent();
        preg_match('~<script>(.*?)</script>~s',$content,$script);
        $this->assertStringContainsString("'sha256-".base64_encode(hash('sha256',$script[1],true))."'", $response->headers->get('Content-Security-Policy'));
        $this->assertStringNotContainsString('1284,', $content);
        $external=$this->actingAs($authorized)->withHeader('X-Inertia','true')->get('/ana')->assertStatus(409);
        $location=$external->headers->get('X-Inertia-Location');
        $this->assertSame('/ana', parse_url($location, PHP_URL_PATH));
        $host=parse_url($location, PHP_URL_HOST);
        $this->assertTrue($host === null || $host === parse_url(url('/ana'), PHP_URL_HOST));
    }

    public function test_menu_adds_single_standalone_child_without_workspace_tab(): void
    {
        $authorized=$this->actor(['marketing.view'], 'analytics-menu-reader');
        $items=app(ErpShellNavigation::class)->for($authorized);
        $marketing=collect($items)->firstWhere('key','marketing');
        $items=collect($marketing['children']);
        $this->assertCount(1,$items->where('key','marketing-analytics'));
        $entry=$items->firstWhere('key','marketing-analytics');
        $this->assertSame('/ana',$entry['path']);
        $this->assertSame('分析系统',$entry['label']);
        $this->assertTrue($entry['full_page']);
        $this->assertNotNull($items->firstWhere('key','marketing-traffic'));
        $normalized=app(WorkspacePreference::class)->normalize($authorized, ['active'=>'/ana','tabs'=>[['href'=>'/ana','lastUsed'=>1]]]);
        $this->assertSame([], $normalized['tabs']);
        $this->assertNull($normalized['active']);
        $this->actingAs($authorized)->get('/marketing')->assertInertia(fn ($page)=>$page->component('Marketing/Overview')->where('canAccessAnalytics',true));

        $denied=$this->actor(['dashboard.view'], 'analytics-menu-denied');
        $items=app(ErpShellNavigation::class)->for($denied);
        $this->assertNull(collect($items)->firstWhere('key','marketing'));
    }

    public function test_direct_native_entry_requires_actual_app_binding_and_preserves_fallback(): void
    {
        $owner = $this->actor(['marketing.view'], 'analytics-mapped');
        $unmapped = $this->actor(['marketing.view'], 'analytics-unmapped');
        $url = 'https://synthetic-node.tail123.ts.net:10443/';
        config([
            'analytics-native.enabled' => true, 'analytics-native.private_access_verified' => true,
            'analytics-native.origin' => $url,
            'andy-app-access.enabled' => true, 'andy-app-access.private_transport_verified' => true,
            'andy-app-access.apps.analytics.enabled' => true,
            'andy-app-access.apps.analytics.allowed_erp_ids' => [(string) $owner->getKey()],
            'andy-app-access.apps.seo.enabled' => true,
            'andy-app-access.apps.seo.allowed_erp_ids' => [(string) $owner->getKey()],
            'seo-native.enabled' => true, 'seo-native.private_access_verified' => true,
            'seo-native.origin' => 'https://synthetic-node.tail123.ts.net:10444',
        ]);
        $this->actingAs($owner)->get('/ana')->assertRedirect($url);
        $this->get('/ana/workspace')->assertOk()->assertSee('href="/ana/native"', false)->assertSee('<option value="seo">Andy SEO OS</option>', false);
        $this->withHeader('X-Inertia', 'true')->get('/ana')->assertStatus(409)->assertHeader('X-Inertia-Location', $url);
        $this->withHeader('X-Inertia', '')->actingAs($unmapped)->get('/ana')->assertOk()->assertDontSee('href="/ana/native"', false)->assertDontSee('<option value="seo">', false);
        $this->get('/ana/native')->assertForbidden();
        config(['andy-app-access.apps.analytics.allowed_erp_ids' => []]);
        $this->actingAs($owner)->get('/ana')->assertOk()->assertDontSee('href="/ana/native"', false);
        $this->get('/ana/native')->assertForbidden();
    }

    public function test_native_entry_is_disabled_until_private_access_is_verified(): void
    {
        config(['analytics-native.enabled' => false, 'analytics-native.private_access_verified' => false,
            'analytics-native.origin' => 'https://synthetic-node.tail123.ts.net:10443',
            'andy-app-access.enabled' => true, 'andy-app-access.private_transport_verified' => true,
            'andy-app-access.apps.analytics.enabled' => true]);
        $this->get('/ana/native')->assertRedirect('/login');
        $reader = $this->actor(['dashboard.view'], 'native-denied');
        $this->actingAs($reader)->get('/ana/native')->assertForbidden();
        $external = $this->actor(['marketing.view'], 'dealer_external');
        $this->actingAs($external)->get('/ana/native')->assertForbidden();
        $authorized = $this->actor(['marketing.view'], 'native-reader');
        config(['andy-app-access.apps.analytics.allowed_erp_ids' => [(string) $authorized->getKey()]]);
        $this->actingAs($authorized)->get('/ana/native')->assertNotFound();
        $this->get('/ana')->assertOk()->assertDontSee('href="/ana/native"', false)
            ->assertSee('Andy Analytics OS')->assertSee('Andy ERP')->assertSee('Andy Mail');

        config(['analytics-native.enabled' => true]);
        $this->get('/ana/native')->assertNotFound();
        config(['analytics-native.private_access_verified' => true]);
        $this->get('/ana')->assertRedirect('https://synthetic-node.tail123.ts.net:10443/');
        $this->get('/ana/workspace')->assertOk()->assertSee('href="/ana/native"', false);
        $response = $this->get('/ana/native?next=https://untrusted.example.test');
        $response->assertRedirect('https://synthetic-node.tail123.ts.net:10443/')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->withHeader('X-Inertia', 'true')->get('/ana/native')
            ->assertStatus(409)->assertHeader('X-Inertia-Location', 'https://synthetic-node.tail123.ts.net:10443/');

        config(['analytics-native.origin' => 'https://synthetic-node.tail123.ts.net:10443']);
        $this->get('/ana/native')->assertStatus(409)
            ->assertHeader('X-Inertia-Location', 'https://synthetic-node.tail123.ts.net:10443/');
        $this->withHeader('X-Inertia', '')->get('/ana/native')
            ->assertRedirect('https://synthetic-node.tail123.ts.net:10443/');

        foreach (['https://analytics-private.example.test', 'https://synthetic-node.tail123.ts.net', 'http://analytics-private.example.test', 'https://user:password@analytics-private.example.test',
            'https://synthetic-node.tail123.ts.net:10443/path', 'https://synthetic-node.tail123.ts.net:10443/?token=x',
            'https://127.0.0.1', 'https://localhost', 'https://analytics-private.example.test:9999'] as $bad) {
            config(['analytics-native.origin' => $bad]);
            $this->get('/ana/native')->assertNotFound();
        }
    }
    public function test_auto_login_issues_only_exact_mapped_owner_signed_post(): void
    {
        $owner = $this->actor(['marketing.view'], 'analytics-launch');
        $this->assertSame(1, (int) $owner->getKey());
        $other = $this->actor(['marketing.view'], 'analytics-other');
        $origin = 'https://synthetic-node.tail123.ts.net:10443';
        $keys = sodium_crypto_sign_keypair();
        $path = tempnam(sys_get_temp_dir(), 'andy-launch-');
        file_put_contents($path, sodium_crypto_sign_secretkey($keys));
        chmod($path, 0600);
        try {
            config([
                'analytics-native.enabled' => true, 'analytics-native.private_access_verified' => true,
                'analytics-native.origin' => $origin, 'analytics-native.auto_login_enabled' => true,
                'analytics-native.auto_login_native_id' => '12345678-1234-1234-1234-123456789abc',
                'analytics-native.auto_login_key_path' => $path,
                'andy-app-access.enabled' => true, 'andy-app-access.private_transport_verified' => true,
                'andy-app-access.apps.analytics.enabled' => true,
                'andy-app-access.apps.analytics.allowed_erp_ids' => ['1'],
            ]);
            $r = $this->actingAs($owner)->get('/ana')->assertOk()
                ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
                ->assertSee($origin.'/andy-native-launch', false);
            $this->assertSame(1, preg_match('/name="ticket" value="([^"]+)"/', $r->getContent(), $match));
            [$raw, $sig] = explode('.', $match[1]);
            $decode = static fn ($value) => base64_decode(strtr($value, '-_', '+/'), true);
            $this->assertTrue(sodium_crypto_sign_verify_detached($decode($sig), $raw, sodium_crypto_sign_publickey($keys)));
            $claims = json_decode($decode($raw), true);
            $this->assertSame($origin, $claims['host']);
            $this->assertSame(1, $claims['actor']);
            $this->assertSame(30000, $claims['exp'] - $claims['iat']);
            $this->withHeader('X-Inertia', 'true')->get('/ana')->assertStatus(409)->assertHeader('X-Inertia-Location', '/ana/native');
            $this->withHeader('X-Inertia', '')->actingAs($other)->get('/ana')->assertOk()->assertDontSee('name="ticket"', false);
            $this->get('/ana/native')->assertForbidden();
            config(['andy-app-access.apps.analytics.allowed_erp_ids' => ['1', (string) $other->getKey()]]);
            $this->get('/ana/native')->assertRedirect($origin.'/');
            config(['analytics-native.auto_login_key_path' => '/not/available']);
            $this->actingAs($owner)->get('/ana')->assertStatus(503);
        } finally {
            unlink($path);
        }
    }
}
