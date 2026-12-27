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
}
