<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class AndyAppAccessPolicyTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = '/internal/andy-app-access/check';

    private const SEO_KEY = '1234567890abcdef1234567890abcdef1234567890abcdef1234567890abcdef';

    private const ANALYTICS_KEY = 'fedcba0987654321fedcba0987654321fedcba0987654321fedcba0987654321';

    private function actor(string $roleKey, array $permissions): User
    {
        $role = Role::firstOrCreate(['key' => $roleKey], ['label' => $roleKey]);
        foreach ($permissions as $key) {
            $role->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['key' => $key], ['label' => $key])->id]);
        }
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);

        return $user;
    }

    private function configurePolicy(User $user): void
    {
        config([
            'andy-app-access.enabled' => true,
            'andy-app-access.private_transport_verified' => true,
            'andy-app-access.nonce_store' => 'array',
            'andy-app-access.apps.seo' => ['enabled' => true, 'hmac_key' => self::SEO_KEY, 'allowed_erp_ids' => [(string) $user->id], 'source_ips' => ['127.0.0.1']],
            'andy-app-access.apps.analytics' => ['enabled' => true, 'hmac_key' => self::ANALYTICS_KEY, 'allowed_erp_ids' => [(string) $user->id], 'source_ips' => ['127.0.0.1']],
        ]);
    }

    private function body(User $actor, string $app = 'seo', array $overrides = []): array
    {
        return array_replace(['app' => $app, 'erp_user_id' => $actor->id, 'identity' => strtolower($actor->email), 'issued_at' => now()->getTimestamp(), 'nonce' => bin2hex(random_bytes(16))], $overrides);
    }

    private function send(array $body, ?string $key = null, ?string $signature = null): TestResponse
    {
        $raw = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $key ??= $body['app'] === 'analytics' ? self::ANALYTICS_KEY : self::SEO_KEY;
        $canonical = implode("\n", ['andy-app-access-v1', 'POST', self::PATH, $body['app'], (string) $body['issued_at'], $body['nonce'], hash('sha256', $raw)]);

        return $this->call('POST', self::PATH, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_ANDY_APP_SIGNATURE' => $signature ?? hash_hmac('sha256', $canonical, hex2bin($key)),
            'REMOTE_ADDR' => '127.0.0.1',
        ], $raw);
    }

    public function test_policy_is_closed_by_default_and_requires_verified_transport_and_signature(): void
    {
        $actor = $this->actor('andy-access-owner', ['marketing.view']);
        $this->send($this->body($actor))->assertNotFound();
        $this->configurePolicy($actor);
        config(['andy-app-access.private_transport_verified' => false]);
        $this->send($this->body($actor))->assertNotFound();
        config(['andy-app-access.private_transport_verified' => true]);
        $this->send($this->body($actor), signature: str_repeat('0', 64))->assertForbidden();
        $this->send($this->body($actor, 'analytics'), self::SEO_KEY)->assertForbidden();
        config(['andy-app-access.apps.seo.source_ips' => ['10.1.2.3']]);
        $this->send($this->body($actor))->assertForbidden();
    }

    public function test_expired_replayed_or_malformed_requests_fail_closed(): void
    {
        $actor = $this->actor('andy-access-replay', ['marketing.view']);
        $this->configurePolicy($actor);
        $this->send($this->body($actor, overrides: ['issued_at' => now()->subSeconds(31)->getTimestamp()]))->assertForbidden();
        $this->send($this->body($actor, overrides: ['nonce' => 'bad']))->assertForbidden();
        $this->send($this->body($actor, overrides: ['extra' => 'not accepted']))->assertForbidden();
        $body = $this->body($actor);
        $this->send($body)->assertOk()->assertJsonPath('allow', true)->assertJsonPath('erp_user_id', $actor->id)->assertJsonPath('app', 'seo');
        $this->send($body)->assertStatus(409)->assertJsonPath('allow', false);
        config(['andy-app-access.nonce_store' => 'nonexistent']);
        $this->send($this->body($actor))->assertStatus(503);
    }

    public function test_exact_identity_and_live_role_revocation_are_checked_every_time(): void
    {
        $actor = $this->actor('andy-access-role', ['marketing.view']);
        $this->configurePolicy($actor);
        $response = $this->send($this->body($actor, 'analytics'))->assertOk()->assertJsonPath('allow', true);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->send($this->body($actor, overrides: ['identity' => 'other@example.invalid']))->assertOk()->assertJsonPath('allow', false);

        $actor->roles()->first()->permissions()->detach(Permission::query()->where('key', 'marketing.view')->value('id'));
        $this->send($this->body($actor))->assertOk()->assertJsonPath('allow', false);
        $actor->roles()->first()->permissions()->attach(Permission::query()->where('key', 'marketing.view')->value('id'));
        $this->send($this->body($actor))->assertOk()->assertJsonPath('allow', true);
        $actor->update(['is_active' => false]);
        $this->send($this->body($actor))->assertOk()->assertJsonPath('allow', false);
    }

    public function test_per_app_explicit_account_and_external_dealer_are_denied(): void
    {
        $actor = $this->actor('andy-access-one-app', ['marketing.view']);
        $this->configurePolicy($actor);
        config(['andy-app-access.apps.analytics.allowed_erp_ids' => []]);
        $this->send($this->body($actor, 'analytics'))->assertOk()->assertJsonPath('allow', false);
        $this->send($this->body($actor, 'seo'))->assertOk()->assertJsonPath('allow', true);
        $dealer = $this->actor('dealer_external', ['marketing.view']);
        config(['andy-app-access.apps.seo.allowed_erp_ids' => [(string) $dealer->id]]);
        $this->send($this->body($dealer))->assertOk()->assertJsonPath('allow', false);
    }
}
