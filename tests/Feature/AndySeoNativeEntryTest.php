<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Modules\Shell\Application\ErpShellNavigation;
use App\Modules\Shell\Application\WorkspacePreference;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class AndySeoNativeEntryTest extends TestCase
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

    private function configureNative(bool $enabled = true, bool $verified = true, string $origin = 'https://synthetic-node.tail123.ts.net:10444'): void
    {
        config([
            'seo-native.enabled' => $enabled,
            'seo-native.private_access_verified' => $verified,
            'seo-native.origin' => $origin,
        ]);
    }

    public function test_disabled_or_invalid_private_entry_is_not_visible(): void
    {
        $authorized = $this->actor(['marketing.view'], 'seo-reader');
        $this->get('/seo')->assertRedirect('/login');
        foreach ([
            [false, true, 'https://synthetic-node.tail123.ts.net:10444'],
            [true, false, 'https://synthetic-node.tail123.ts.net:10444'],
            [true, true, 'https://synthetic-node.tail123.ts.net:10443'],
            [true, true, 'https://synthetic-node.tail123.ts.net'],
            [true, true, 'https://outside.example:10444'],
            [true, true, 'https://synthetic-node.tail123.ts.net:10444/?redirect=foo'],
            [true, true, 'http://synthetic-node.tail123.ts.net:10444'],
            [true, true, 'https://user@synthetic-node.tail123.ts.net:10444'],
            [true, true, 'https://127.0.0.1:10444'],
        ] as [$enabled, $verified, $origin]) {
            $this->configureNative($enabled, $verified, $origin);
            $this->actingAs($authorized)->get('/seo')->assertNotFound();
            $marketing = collect(app(ErpShellNavigation::class)->for($authorized))->firstWhere('key', 'marketing');
            $this->assertNull(collect($marketing['children'])->firstWhere('key', 'marketing-seo'));
        }
        $this->actingAs($authorized)->get('/marketing')->assertInertia(fn ($page) => $page->component('Marketing/Overview')->where('canAccessSeo', false));
    }

    public function test_verified_launch_requires_internal_active_marketing_actor_and_ignores_request_destination(): void
    {
        $this->configureNative();
        $denied = $this->actor(['dashboard.view'], 'seo-denied');
        $this->actingAs($denied)->get('/seo')->assertForbidden();
        $dealer = $this->actor(['marketing.view'], 'dealer_external');
        $this->actingAs($dealer)->get('/seo')->assertForbidden();
        $authorized = $this->actor(['marketing.view'], 'seo-authorized');
        $url = 'https://synthetic-node.tail123.ts.net:10444/';
        $response = $this->actingAs($authorized)->get('/seo?next=https://outside.example')->assertRedirect($url)
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->actingAs($authorized)->withHeader('X-Inertia', 'true')->get('/seo')->assertStatus(409)->assertHeader('X-Inertia-Location', $url);
    }

    public function test_verified_entry_is_standalone_and_does_not_remove_analytics(): void
    {
        $this->configureNative();
        $authorized = $this->actor(['marketing.view'], 'seo-menu-reader');
        $marketing = collect(app(ErpShellNavigation::class)->for($authorized))->firstWhere('key', 'marketing');
        $items = collect($marketing['children']);
        $entry = $items->firstWhere('key', 'marketing-seo');
        $this->assertCount(1, $items->where('key', 'marketing-seo'));
        $this->assertSame('/seo', $entry['path']);
        $this->assertTrue($entry['full_page']);
        $this->assertNotNull($items->firstWhere('key', 'marketing-analytics'));
        $normalized = app(WorkspacePreference::class)->normalize($authorized, ['active' => '/seo', 'tabs' => [['href' => '/seo', 'lastUsed' => 1]]]);
        $this->assertSame([], $normalized['tabs']);
        $this->assertNull($normalized['active']);
        $this->actingAs($authorized)->get('/marketing')->assertInertia(fn ($page) => $page->component('Marketing/Overview')->where('canAccessSeo', true)->where('canAccessAnalytics', true));
    }
}
