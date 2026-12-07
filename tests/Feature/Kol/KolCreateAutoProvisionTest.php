<?php

namespace Tests\Feature\Kol;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Modules\Kol\Application\AffiliateWp\ConnectorResponse;
use App\Modules\Kol\Application\AffiliateWp\KolProvisioningService;
use App\Modules\Kol\Application\Contracts\AffiliateWpGateway;
use App\Modules\Kol\Application\Contracts\WooCouponSettingsGateway;
use App\Modules\Kol\Application\KolAccountOnboardingV2;
use App\Modules\Kol\Infrastructure\AffiliateWp\HttpAffiliateWpGateway;
use App\Modules\Kol\Infrastructure\Models\Kol;
use App\Modules\Kol\Infrastructure\Models\KolAffiliateAccount;
use App\Modules\Kol\Infrastructure\Models\KolAffiliateCoupon;
use App\Modules\Kol\Infrastructure\Models\KolApprovalDecision;
use App\Modules\Kol\Infrastructure\WooCommerce\LocalUatWooCouponSettingsGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class KolCreateAutoProvisionTest extends TestCase
{
    use RefreshDatabase;

    private const CONNECTION = 'beyourlover.com';

    private function specialist(): User
    {
        $role = Role::create(['key' => 'test_kol_create_'.uniqid(), 'label' => 'KOL Specialist']);
        foreach (['kol.view', 'kol.operate'] as $key) {
            $permission = Permission::firstOrCreate(['key' => $key], ['label' => $key]);
            $role->permissions()->attach($permission);
        }
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);

        return $user;
    }

    private function mockGateway(): AffiliateWpGateway&MockInterface
    {
        $mock = Mockery::mock(AffiliateWpGateway::class);
        $mock->shouldReceive('descriptor')->andReturn(['connection_key' => self::CONNECTION])->byDefault();
        $this->app->instance(AffiliateWpGateway::class, $mock);
        $this->app->instance(WooCouponSettingsGateway::class, new LocalUatWooCouponSettingsGateway);
        config([
            'kol.create_auto_provision.coupon_discount_type' => 'percent',
            'kol.create_auto_provision.coupon_amount' => '15',
            'kol.create_auto_provision.coupon_expiry' => null,
        ]);

        return $mock;
    }

    private function response(array $data, string $requestId): ConnectorResponse
    {
        return ConnectorResponse::fromArray([
            'ok' => true,
            'contract_version' => '1',
            'request_id' => $requestId,
            'connection_key' => self::CONNECTION,
            'data' => $data,
        ]);
    }

    private function payload(string $email = 'new-kol@example.test', string $code = 'NEWKOL15'): array
    {
        return [
            'display_name' => 'New Auto KOL',
            'status' => 'active',
            'relationship_stage' => 'prospect',
            'contact_email' => $email,
            'wordpress_username' => 'creator-login',
            'wordpress_password' => 'Abcdefg',
            'wordpress_password_confirmation' => 'Abcdefg',
            'affiliate_coupon_code' => $code,
            'joined_at' => '2026-11-12',
            'kol_profile_url' => 'https://www.instagram.com/new-kol/',
            'social_accounts' => [],
        ];
    }

    public function test_v2_local_save_precedes_any_provider_io_and_retries_read_failure(): void
    {
        $actor = $this->specialist();
        $mock = $this->mockGateway();
        config(['kol.create_auto_provision.local_first' => true]);
        $mock->shouldReceive('checkAffiliateIdentity')->once()->andThrow(new \RuntimeException('provider offline'));
        $mock->shouldNotReceive('provisionAffiliate');

        $response = $this->actingAs($actor)->postJson('/kol/library', $this->payload());
        $response->assertCreated()->assertJsonPath('account_onboarding_status', 'queued');
        self::assertDatabaseCount('kols', 1);
        self::assertDatabaseCount('kol_affiliate_accounts', 0);
        $run = DB::table('kol_account_onboarding_runs')->first();
        self::assertStringNotContainsString('Abcdefg', $run->request_metadata);
        app(KolAccountOnboardingV2::class)->drain();
        self::assertDatabaseHas('kol_account_onboarding_runs', ['id' => $run->id, 'status' => 'queued', 'result_code' => 'PROVIDER_READ_RETRY']);
        self::assertDatabaseCount('kols', 1);
    }

    public function test_v2_existing_wp_reuses_verified_identity_and_never_sends_password(): void
    {
        $actor = $this->specialist();
        $mock = $this->mockGateway();
        config(['kol.create_auto_provision.local_first' => true]);
        $email = 'existing@example.test';
        $mock->shouldReceive('checkAffiliateIdentity')->twice()->with($email)->andReturn(
            $this->response(['available' => false, 'wp_user_id' => 77, 'user_login' => 'original-customer'], 'v2-check'),
            $this->response(['available' => false, 'wp_user_id' => 77, 'user_login' => 'original-customer', 'affiliate_id' => 88, 'affiliate_status' => 'active'], 'v2-verify'),
        );
        $mock->shouldReceive('provisionAffiliate')->once()->withArgs(function (array $payload, string $key): bool {
            return $payload['existing_account_policy'] === 'reuse_verified'
                && $payload['expected_wp_user_id'] === 77 && $payload['preferred_username'] === 'original-customer'
                && ! array_key_exists('password', $payload) && str_starts_with($key, 'kol-v2-');
        })->andReturn($this->response(['wp_user_id' => 77, 'affiliate_id' => 88, 'affiliate_status' => 'active'], 'v2-provision'));
        $mock->shouldNotReceive('checkCoupon');
        $payload = $this->payload($email);
        unset($payload['wordpress_password'], $payload['wordpress_password_confirmation'], $payload['affiliate_coupon_code']);
        $this->actingAs($actor)->postJson('/kol/library', $payload)->assertCreated()->assertJsonPath('account_onboarding_status', 'queued');
        self::assertDatabaseCount('kol_affiliate_accounts', 0);
        app(KolAccountOnboardingV2::class)->drain();
        self::assertDatabaseHas('kol_affiliate_accounts', ['wordpress_user_id' => 77, 'affiliate_id' => 88, 'wordpress_user_login' => 'original-customer']);
        self::assertDatabaseHas('kol_account_onboarding_runs', ['status' => 'complete', 'result_code' => 'EXISTING_WP_AFFILIATE_CREATED']);
    }

    public function test_v2_duplicate_is_advisory_but_external_write_is_held(): void
    {
        $actor = $this->specialist();
        $mock = $this->mockGateway();
        config(['kol.create_auto_provision.local_first' => true]);
        $mock->shouldNotReceive('checkAffiliateIdentity');
        $mock->shouldNotReceive('provisionAffiliate');
        $this->actingAs($actor)->postJson('/kol/library', $this->payload())->assertCreated();
        $this->actingAs($actor)->postJson('/kol/library', $this->payload())->assertCreated()->assertJsonPath('account_onboarding_status', 'needs_review');
        self::assertDatabaseCount('kols', 2);
        self::assertDatabaseHas('kol_account_onboarding_runs', ['status' => 'needs_review', 'result_code' => 'LOCAL_DUPLICATE_NO_EXTERNAL_WRITE']);
        app(KolAccountOnboardingV2::class)->drain();
        self::assertDatabaseCount('kol_affiliate_accounts', 0);
    }

    public function test_v2_existing_pending_affiliate_is_linked_without_activation_or_coupon_write(): void
    {
        $actor = $this->specialist();
        $mock = $this->mockGateway();
        config(['kol.create_auto_provision.local_first' => true]);
        $email = 'pending@example.test';
        $identity = ['available' => false, 'wp_user_id' => 77, 'user_login' => 'original-customer', 'affiliate_id' => 88, 'affiliate_status' => 'pending'];
        $mock->shouldReceive('checkAffiliateIdentity')->twice()->with($email)->andReturn($this->response($identity, 'v2-pending'));
        $mock->shouldReceive('provisionAffiliate')->once()->andReturn($this->response(['wp_user_id' => 77, 'affiliate_id' => 88, 'affiliate_status' => 'pending'], 'v2-reuse'));
        $mock->shouldNotReceive('setAffiliateStatus');
        $mock->shouldNotReceive('checkCoupon');
        $this->actingAs($actor)->postJson('/kol/library', $this->payload($email))->assertCreated();
        app(KolAccountOnboardingV2::class)->drain();
        self::assertDatabaseHas('kol_affiliate_accounts', ['wordpress_user_id' => 77, 'affiliate_id' => 88, 'provider_status' => 'pending']);
        self::assertDatabaseHas('kol_account_onboarding_runs', ['status' => 'needs_review', 'result_code' => 'EXISTING_AFFILIATE_LINKED']);
        self::assertDatabaseCount('kols', 1);
    }

    public function test_v2_new_account_uses_original_strict_provision_pipeline_after_save(): void
    {
        $actor = $this->specialist();
        $mock = $this->mockGateway();
        config(['kol.create_auto_provision.local_first' => true]);
        $mock->shouldReceive('checkAffiliateIdentity')->once()->andReturn($this->response(['available' => true], 'v2-new'));
        $mock->shouldReceive('checkCoupon')->twice()->andReturn($this->response(['available' => true], 'coupon-check'));
        $mock->shouldReceive('provisionAffiliate')->once()->withArgs(function (array $payload, string $key): bool {
            return $payload['password'] === 'Abcdefg' && $payload['existing_account_policy'] === 'reject';
        })->andReturn($this->response(['affiliate_id' => 91001, 'wp_user_id' => 71001, 'affiliate_status' => 'active', 'created_user' => true, 'created_affiliate' => true], 'affiliate'));
        $mock->shouldReceive('provisionCoupon')->once()->andReturnUsing(fn ($payload) => $this->response([
            'coupon_id' => 92001, 'code' => $payload['code'], 'normalized_code' => 'newkol15', 'affiliate_id' => 91001,
            'discount_type' => 'percent', 'amount' => '15', 'date_expires' => $payload['expiry'],
        ], 'coupon'));
        $this->actingAs($actor)->postJson('/kol/library', $this->payload())->assertCreated()->assertJsonPath('account_onboarding_status', 'queued');
        self::assertDatabaseCount('kol_affiliate_accounts', 0);
        app(KolAccountOnboardingV2::class)->drain();
        self::assertDatabaseHas('kol_account_onboarding_runs', ['status' => 'complete', 'result_code' => 'NEW_ACCOUNT_CREATED']);
        self::assertDatabaseHas('kol_affiliate_accounts', ['affiliate_id' => 91001, 'provisioning_status' => 'active']);
        self::assertDatabaseHas('kol_affiliate_coupons', ['coupon_id' => 92001, 'provisioning_status' => 'active']);
    }

    public function test_create_transport_budget_failure_returns_preflight_error_without_local_writes(): void
    {
        $specialist = $this->specialist();
        $this->mockGateway();
        config([
            'services.andy_core.url' => 'https://wp.test',
            'services.andy_core.connection_key' => self::CONNECTION,
            'services.andy_core.key_id' => 'test-key',
            'services.andy_core.shared_secret' => 'test-secret',
            'services.andy_core.retry_times' => 2,
            'services.andy_core.retry_sleep_ms' => 0,
        ]);
        $this->app->instance(AffiliateWpGateway::class, new HttpAffiliateWpGateway);
        Http::fake(function () {
            self::assertIsFloat(request()->attributes->get('kol.create_connector_deadline'));
            request()->attributes->set('kol.create_connector_deadline', hrtime(true) / 1e9 - 1);

            return Http::response([], 503);
        });

        $this->actingAs($specialist)->from('/kol/library/create')
            ->post('/kol/library', $this->payload())
            ->assertRedirect('/kol/library/create')
            ->assertSessionHasErrors('contact_email');

        self::assertDatabaseCount('kols', 0);
        self::assertDatabaseCount('kol_affiliate_accounts', 0);
        self::assertDatabaseCount('kol_affiliate_coupons', 0);
        Http::assertSentCount(1);
    }

    public function test_specialist_create_runs_strict_auto_approval_affiliate_coupon_and_notification_without_affiliate_manage(): void
    {
        $specialist = $this->specialist();
        $mock = $this->mockGateway();
        $mock->shouldReceive('checkAffiliateIdentity')->once()->with('new-kol@example.test')
            ->andReturn($this->response(['available' => true], 'identity-1'));
        $mock->shouldReceive('checkCoupon')->twice()->with('NEWKOL15')
            ->andReturn($this->response(['available' => true, 'normalized_code' => 'newkol15'], 'coupon-check'));

        $capturedAffiliatePayload = null;
        $mock->shouldReceive('provisionAffiliate')->once()
            ->andReturnUsing(function (array $payload, string $key) use (&$capturedAffiliatePayload): ConnectorResponse {
                $capturedAffiliatePayload = $payload;
                self::assertNotSame('', $key);

                return $this->response([
                    'affiliate_id' => 91001,
                    'wp_user_id' => 71001,
                    'affiliate_status' => 'active',
                    'affiliate_url_slug' => 'creator-login',
                    'created_user' => true,
                    'created_affiliate' => true,
                ], 'affiliate-provision');
            });
        $mock->shouldReceive('provisionCoupon')->once()
            ->withArgs(function (array $payload, string $key): bool {
                self::assertSame('NEWKOL15', $payload['code']);
                self::assertSame('percent', $payload['discount_type']);
                self::assertSame('15', $payload['amount']);
                self::assertSame('2029-11-12T23:59:59+00:00', $payload['expiry']);
                self::assertNotSame('', $key);

                return true;
            })
            ->andReturnUsing(fn (array $payload) => $this->response([
                'coupon_id' => 92001,
                'code' => $payload['code'],
                'normalized_code' => 'newkol15',
                'affiliate_id' => 91001,
                'discount_type' => 'percent',
                'amount' => '15',
                'date_expires' => $payload['expiry'],
            ], 'coupon-provision'));

        $response = $this->actingAs($specialist)->post('/kol/library', $this->payload());
        $kol = Kol::query()->where('contact_email', 'new-kol@example.test')->firstOrFail();

        $response->assertRedirect(route('kol.library.show', $kol));
        $response->assertSessionHas('success');
        self::assertSame($specialist->id, (int) $kol->owner_id);
        self::assertSame('approved', $kol->approval_status);
        self::assertFalse($specialist->can('kol.affiliates.manage'));
        self::assertSame('approved', KolApprovalDecision::query()->where('kol_id', $kol->id)->sole()->outcome);
        self::assertSame('system_auto_provision', KolApprovalDecision::query()->where('kol_id', $kol->id)->sole()->source);

        $account = KolAffiliateAccount::query()->where('kol_id', $kol->id)->firstOrFail();
        self::assertSame('active', $account->provisioning_status);
        self::assertSame(91001, $account->affiliate_id);
        self::assertSame(71001, $account->wordpress_user_id);
        $coupon = KolAffiliateCoupon::query()->where('kol_id', $kol->id)->firstOrFail();
        self::assertSame('active', $coupon->provisioning_status);
        self::assertSame(92001, $coupon->coupon_id);

        self::assertSame('Abcdefg', $capturedAffiliatePayload['password']);
        self::assertSame('reject', $capturedAffiliatePayload['existing_account_policy']);
        self::assertSame('new-kol@example.test', $capturedAffiliatePayload['email']);
        self::assertSame('creator-login', $capturedAffiliatePayload['preferred_username']);
        self::assertSame('creator-login', $capturedAffiliatePayload['display_name']);
        self::assertArrayNotHasKey('affiliate_url_slug', $capturedAffiliatePayload,
            'An Affiliate URL equal to Username must use the default referral identifier, not Custom Slugs.');

        self::assertDatabaseCount('notifications', 1);

        $persisted = DB::table('audit_records')->get()->toJson()
            .DB::table('notifications')->get()->toJson()
            .DB::table('kol_affiliate_accounts')->get()->toJson()
            .DB::table('kol_affiliate_coupons')->get()->toJson();
        self::assertStringNotContainsString('Abcdefg', $persisted);
    }

    public function test_native_welcome_waits_for_coupon_and_keeps_password_out_of_storage(): void
    {
        $specialist = $this->specialist();
        $mock = $this->mockGateway();
        config(['kol.create_auto_provision.native_welcome' => true, 'kol.create_auto_provision.coupon_amount' => '20']);
        $mock->shouldReceive('checkAffiliateIdentity')->once()->andReturn($this->response(['available' => true], 'identity'));
        $mock->shouldReceive('checkCoupon')->twice()->andReturn($this->response(['available' => true], 'check'));
        $mock->shouldReceive('provisionAffiliate')->once()->ordered()->withArgs(function ($payload, $key) {
            self::assertTrue($payload['defer_welcome']);
            self::assertSame('Abcdefg', $payload['password']);

            return true;
        })->andReturn($this->response(['affiliate_id' => 91001, 'wp_user_id' => 71001, 'affiliate_status' => 'active', 'affiliate_url_slug' => 'creator-login', 'created_user' => true, 'created_affiliate' => true], 'affiliate'));
        $mock->shouldReceive('provisionCoupon')->once()->ordered()->andReturnUsing(function ($payload) {
            self::assertSame('Abcdefg', $payload['initial_password']);
            self::assertSame('20', $payload['amount']);

            return $this->response(['coupon_id' => 92001, 'code' => $payload['code'], 'normalized_code' => 'newkol15', 'affiliate_id' => 91001, 'discount_type' => 'percent', 'amount' => '20', 'date_expires' => $payload['expiry'], 'welcome_status' => 'mail_accepted'], 'coupon');
        });
        $this->actingAs($specialist)->post('/kol/library', $this->payload())->assertSessionHas('success');
        self::assertSame('active', KolAffiliateCoupon::query()->sole()->provisioning_status);
        foreach (['audit_records', 'notifications', 'kol_affiliate_accounts', 'kol_affiliate_coupons'] as $table) {
            self::assertStringNotContainsString('Abcdefg', DB::table($table)->get()->toJson());
        }
    }

    public function test_email_center_new_account_queues_after_signed_identity_readback(): void
    {
        $specialist = $this->specialist();
        $mock = $this->mockGateway();
        config(['kol.email_center.enabled' => true, 'kol.email_center.key' => base64_encode(random_bytes(32)), 'kol.email_center.secret_store' => 'array', 'kol.create_auto_provision.native_welcome' => true, 'kol.create_auto_provision.coupon_amount' => '20']);
        $mock->shouldReceive('checkAffiliateIdentity')->twice()->andReturn($this->response(['available' => true], 'preflight'), $this->response(['available' => false, 'wp_user_id' => 71001, 'affiliate_id' => 91001], 'readback'));
        $mock->shouldReceive('health')->once()->andReturn($this->response(['email_center_ready' => true], 'health'));
        $mock->shouldReceive('checkCoupon')->twice()->andReturn($this->response(['available' => true], 'check'));
        $mock->shouldReceive('provisionAffiliate')->once()->withArgs(function ($payload, $key) {
            self::assertTrue($payload['defer_welcome']);

            return true;
        })->andReturn($this->response(['affiliate_id' => 91001, 'wp_user_id' => 71001, 'affiliate_status' => 'active', 'affiliate_url_slug' => 'creator-login', 'created_user' => true, 'created_affiliate' => true], 'affiliate'));
        $mock->shouldReceive('provisionCoupon')->once()->andReturnUsing(function ($payload) {
            self::assertArrayNotHasKey('initial_password', $payload);

            return $this->response(['coupon_id' => 92001, 'code' => $payload['code'], 'normalized_code' => 'newkol15', 'affiliate_id' => 91001, 'discount_type' => 'percent', 'amount' => '20', 'date_expires' => $payload['expiry']], 'coupon');
        });
        $this->actingAs($specialist)->post('/kol/library', $this->payload())->assertSessionHas('success');
        $task = DB::table('kol_email_tasks')->sole();
        self::assertSame('pending', $task->status);
        self::assertSame(91001, (int) $task->affiliate_id);
        self::assertSame('new-kol@example.test', $task->recipient);
        self::assertSame(60, (int) Carbon::parse($task->created_at)->diffInMinutes(Carbon::parse($task->due_at)));
    }

    public function test_unconfirmed_native_welcome_preserves_created_account_and_coupon(): void
    {
        $specialist = $this->specialist();
        $mock = $this->mockGateway();
        config(['kol.create_auto_provision.native_welcome' => true, 'kol.create_auto_provision.coupon_amount' => '20']);
        $mock->shouldReceive('checkAffiliateIdentity')->once()->andReturn($this->response(['available' => true], 'identity'));
        $mock->shouldReceive('checkCoupon')->twice()->andReturn($this->response(['available' => true], 'check'));
        $mock->shouldReceive('provisionAffiliate')->once()->andReturn($this->response(['affiliate_id' => 91001, 'wp_user_id' => 71001, 'affiliate_status' => 'active', 'affiliate_url_slug' => 'creator-login', 'created_user' => true, 'created_affiliate' => true], 'affiliate'));
        $mock->shouldReceive('provisionCoupon')->once()->andReturnUsing(fn ($payload) => $this->response(['coupon_id' => 92001, 'code' => $payload['code'], 'normalized_code' => 'newkol15', 'affiliate_id' => 91001, 'discount_type' => 'percent', 'amount' => '20', 'date_expires' => $payload['expiry'], 'welcome_status' => 'needs_review'], 'coupon'));
        $this->actingAs($specialist)->post('/kol/library', $this->payload())->assertRedirect();
        self::assertSame('active', KolAffiliateAccount::query()->sole()->provisioning_status);
        $coupon = KolAffiliateCoupon::query()->sole();
        self::assertSame('active', $coupon->provisioning_status);
        self::assertSame('WELCOME_MAIL_NEEDS_REVIEW', $coupon->last_error_code);
    }

    private function historicalAccount(): KolAffiliateAccount
    {
        return KolAffiliateAccount::create([
            'connection_key' => self::CONNECTION, 'affiliate_id' => 260,
            'wordpress_user_id' => 655, 'wordpress_user_login' => 'creator-login',
            'wordpress_user_email' => 'legacy@example.test', 'email' => 'legacy@example.test',
            'display_name' => 'Legacy creator', 'provider_status' => 'active',
            'sync_status' => 'synced', 'reconciliation_status' => 'present',
            'affiliate_referral_url' => 'https://example.test/ref/creator-login/',
        ]);
    }

    private function historicalPayload(): array
    {
        $payload = $this->payload('legacy@example.test');
        unset($payload['wordpress_password'], $payload['wordpress_password_confirmation'], $payload['affiliate_coupon_code']);

        return $payload;
    }

    public function test_historical_identity_creates_only_erp_profile_and_binds_original_account_and_coupon(): void
    {
        $specialist = $this->specialist();
        $account = $this->historicalAccount();
        $coupon = KolAffiliateCoupon::create([
            'connection_key' => self::CONNECTION, 'coupon_id' => 17506,
            'affiliate_id' => 260, 'code' => 'legacy', 'normalized_code' => 'legacy',
            'date_expires' => '2029-07-21', 'provider_status' => 'publish',
            'sync_status' => 'synced', 'reconciliation_status' => 'present',
        ]);
        $mock = $this->mockGateway();
        $mock->shouldReceive('checkAffiliateIdentity')->once()->with('legacy@example.test')
            ->andReturn($this->response(['available' => false, 'wp_user_id' => 655, 'affiliate_id' => 260], 'legacy'));
        $mock->shouldNotReceive('provisionAffiliate');
        $mock->shouldNotReceive('provisionCoupon');
        $mock->shouldNotReceive('updateWordpressPassword');
        $this->actingAs($specialist)->getJson('/kol/library/duplicate-check?wordpress_username=creator-login')
            ->assertOk()->assertJsonPath('exists', false)->assertJsonPath('historical_account.affiliate_id', 260)
            ->assertJsonMissing(['email' => 'legacy@example.test']);
        $payload = $this->historicalPayload();
        $payload['owner_id'] = User::factory()->create()->id;
        $this->post('/kol/library', $payload)->assertSessionHas('success');
        $kol = Kol::query()->sole();
        self::assertSame($specialist->id, (int) $kol->owner_id);
        self::assertSame((int) $kol->id, (int) $account->fresh()->kol_id);
        self::assertSame(655, $account->fresh()->wordpress_user_id);
        self::assertSame(260, $account->fresh()->affiliate_id);
        self::assertSame('https://example.test/ref/creator-login/', $account->fresh()->affiliate_referral_url);
        self::assertSame((int) $kol->id, (int) $coupon->fresh()->kol_id);
        self::assertSame('2029-07-21', $coupon->fresh()->date_expires->format('Y-m-d'));
        self::assertSame(17506, $coupon->fresh()->coupon_id);
        self::assertDatabaseCount('kol_affiliate_accounts', 1);
        self::assertDatabaseCount('kol_affiliate_coupons', 1);
        $this->post('/kol/library', $this->payload('legacy@example.test'))->assertSessionHasErrors('wordpress_username');
        self::assertDatabaseCount('kols', 1);
    }

    public function test_vben_json_contract_reuses_historical_binding_and_original_permissions(): void
    {
        $specialist = $this->specialist();
        $account = $this->historicalAccount();
        $mock = $this->mockGateway();
        $mock->shouldReceive('checkAffiliateIdentity')->once()->with('legacy@example.test')
            ->andReturn($this->response(['available' => false, 'wp_user_id' => 655, 'affiliate_id' => 260], 'legacy'));
        $mock->shouldNotReceive('provisionAffiliate');
        $mock->shouldNotReceive('provisionCoupon');
        $this->actingAs($specialist)->getJson('/kol/library/create')
            ->assertOk()->assertJsonPath('currentUserId', $specialist->id)->assertJsonPath('canManageViews', false);
        $response = $this->postJson('/kol/library', $this->historicalPayload())->assertCreated()
            ->assertJsonPath('success', true)->assertJsonPath('historical_binding', true);
        $kol = Kol::query()->sole();
        $response->assertJsonPath('kol_id', $kol->id);
        self::assertSame($kol->id, $account->fresh()->kol_id);
        $this->postJson('/kol/library', [...$this->historicalPayload(), 'reuse_existing_account' => true])->assertUnprocessable()
            ->assertJsonValidationErrors('wordpress_username');
        self::assertDatabaseCount('kols', 1);
    }

    public function test_historical_identity_wrong_email_or_live_conflict_never_creates_profile(): void
    {
        $specialist = $this->specialist();
        $account = $this->historicalAccount();
        $mock = $this->mockGateway();
        $mock->shouldReceive('checkAffiliateIdentity')->once()->with('legacy@example.test')
            ->andReturn($this->response(['available' => false, 'wp_user_id' => 999, 'affiliate_id' => 260], 'mismatch'));
        $mock->shouldNotReceive('provisionAffiliate');
        $mock->shouldNotReceive('provisionCoupon');
        $payload = $this->historicalPayload();
        $this->actingAs($specialist)->post('/kol/library', [...$payload, 'contact_email' => 'wrong@example.test'])
            ->assertSessionHasErrors('contact_email');
        $this->post('/kol/library', $payload)->assertSessionHasErrors('contact_email');
        self::assertDatabaseCount('kols', 0);
        self::assertNull($account->fresh()->kol_id);
    }

    public function test_unsynced_provider_identity_is_imported_on_demand_without_importing_other_accounts(): void
    {
        $specialist = $this->specialist();
        $mock = $this->mockGateway();
        $mock->shouldReceive('checkAffiliateIdentity')->once()->with('legacy@example.test')
            ->andReturn($this->response(['available' => false, 'wp_user_id' => 655, 'affiliate_id' => 260], 'legacy'));
        $mock->shouldReceive('snapshot')->once()->with('affiliates', null, null)->andReturn($this->response([
            'items' => [
                ['affiliate_id' => 999, 'user_id' => 888, 'username' => 'unrelated', 'email' => 'unrelated@example.test', 'status' => 'active'],
                ['affiliate_id' => 260, 'user_id' => 655, 'username' => 'creator-login', 'email' => 'legacy@example.test', 'status' => 'active'],
            ],
            'next_cursor' => null,
        ], 'affiliate-snapshot'));
        $mock->shouldReceive('snapshot')->once()->with('coupons', null, null)->andReturn($this->response([
            'items' => [
                ['coupon_id' => 17506, 'code' => 'legacy', 'discount_type' => 'percent', 'amount' => '15', 'status' => 'publish', 'linked_affiliate_id' => 260, 'date_expires' => '2029-07-21'],
                ['coupon_id' => 17507, 'code' => 'unrelated', 'discount_type' => 'percent', 'amount' => '15', 'status' => 'publish', 'linked_affiliate_id' => 999],
            ],
            'next_cursor' => null,
        ], 'coupon-snapshot'));
        $mock->shouldNotReceive('provisionAffiliate');
        $mock->shouldNotReceive('provisionCoupon');
        $mock->shouldNotReceive('updateWordpressPassword');
        $this->actingAs($specialist)->post('/kol/library', [...$this->historicalPayload(), 'reuse_existing_account' => true])
            ->assertSessionHas('success');
        $kol = Kol::query()->sole();
        self::assertSame($specialist->id, (int) $kol->owner_id);
        self::assertDatabaseCount('kol_affiliate_accounts', 1);
        self::assertDatabaseHas('kol_affiliate_accounts', ['affiliate_id' => 260, 'wordpress_user_id' => 655, 'kol_id' => $kol->id]);
        self::assertDatabaseCount('kol_affiliate_coupons', 1);
        self::assertDatabaseHas('kol_affiliate_coupons', ['coupon_id' => 17506, 'affiliate_id' => 260, 'kol_id' => $kol->id]);
    }

    public function test_unsynced_provider_identity_login_conflict_or_missing_account_is_fail_closed(): void
    {
        $specialist = $this->specialist();
        $mock = $this->mockGateway();
        $mock->shouldReceive('checkAffiliateIdentity')->once()->with('legacy@example.test')
            ->andReturn($this->response(['available' => false, 'wp_user_id' => 655, 'affiliate_id' => 260], 'legacy'));
        $mock->shouldReceive('snapshot')->once()->with('affiliates', null, null)->andReturn($this->response([
            'items' => [['affiliate_id' => 260, 'user_id' => 655, 'username' => 'other-login', 'email' => 'legacy@example.test', 'status' => 'active']],
            'next_cursor' => null,
        ], 'affiliate-snapshot'));
        $mock->shouldReceive('checkAffiliateIdentity')->once()->with('absent@example.test')
            ->andReturn($this->response(['available' => true], 'absent'));
        $mock->shouldNotReceive('provisionAffiliate');
        $mock->shouldNotReceive('provisionCoupon');
        $this->actingAs($specialist)->post('/kol/library', [...$this->historicalPayload(), 'reuse_existing_account' => true])
            ->assertSessionHasErrors('contact_email');
        $this->post('/kol/library', [...$this->historicalPayload(), 'contact_email' => 'absent@example.test', 'reuse_existing_account' => true])
            ->assertSessionHasErrors('contact_email');
        self::assertDatabaseCount('kols', 0);
        self::assertDatabaseCount('kol_affiliate_accounts', 0);
        self::assertDatabaseCount('kol_affiliate_coupons', 0);
    }

    public function test_existing_provider_identity_blocks_before_kol_creation(): void
    {
        $specialist = $this->specialist();
        $mock = $this->mockGateway();
        $mock->shouldReceive('checkAffiliateIdentity')->once()->with('existing@example.test')
            ->andReturn($this->response(['available' => false, 'wp_user_id' => 77], 'identity-conflict'));
        $mock->shouldNotReceive('checkCoupon');
        $mock->shouldNotReceive('provisionAffiliate');
        $mock->shouldNotReceive('provisionCoupon');

        $this->actingAs($specialist)->from('/kol/library/create')
            ->post('/kol/library', $this->payload('existing@example.test'))
            ->assertRedirect('/kol/library/create')
            ->assertSessionHasErrors('contact_email');

        self::assertSame(0, Kol::query()->count());
    }

    public function test_existing_coupon_blocks_before_kol_creation(): void
    {
        $specialist = $this->specialist();
        $mock = $this->mockGateway();
        $mock->shouldReceive('checkAffiliateIdentity')->once()
            ->andReturn($this->response(['available' => true], 'identity-ok'));
        $mock->shouldReceive('checkCoupon')->once()->with('USED15')
            ->andReturn($this->response(['available' => false, 'coupon_id' => 5001], 'coupon-used'));
        $mock->shouldNotReceive('provisionAffiliate');
        $mock->shouldNotReceive('provisionCoupon');

        $this->actingAs($specialist)->from('/kol/library/create')
            ->post('/kol/library', $this->payload('coupon-new@example.test', 'USED15'))
            ->assertRedirect('/kol/library/create')
            ->assertSessionHasErrors('affiliate_coupon_code');

        self::assertSame(0, Kol::query()->count());
    }

    public function test_missing_influencer_link_is_rejected_before_any_provider_call(): void
    {
        $specialist = $this->specialist();
        $mock = $this->mockGateway();
        $mock->shouldNotReceive('checkAffiliateIdentity');
        $mock->shouldNotReceive('provisionAffiliate');
        $mock->shouldNotReceive('provisionCoupon');

        $payload = $this->payload();
        unset($payload['kol_profile_url']);
        $this->actingAs($specialist)->from('/kol/library/create')
            ->post('/kol/library', $payload)
            ->assertRedirect('/kol/library/create')
            ->assertSessionHasErrors('kol_profile_url');

        self::assertSame(0, Kol::query()->count());
    }

    public function test_unsafe_influencer_link_is_rejected(): void
    {
        $specialist = $this->specialist();
        $mock = $this->mockGateway();
        $mock->shouldNotReceive('provisionAffiliate');
        $payload = $this->payload();
        $payload['kol_profile_url'] = 'javascript:alert(1)';
        $this->actingAs($specialist)->from('/kol/library/create')
            ->post('/kol/library', $payload)
            ->assertSessionHasErrors('kol_profile_url');
        self::assertSame(0, Kol::query()->count());
    }

    public function test_manual_wordpress_username_is_not_reformatted_or_length_limited_by_erp(): void
    {
        self::assertSame('_dolordemuelas_', KolProvisioningService::resolveUsername('_dolordemuelas_', 'fallback'));
        self::assertSame(' Spaces AND @punctuation! ', KolProvisioningService::resolveUsername(' Spaces AND @punctuation! ', 'fallback'));
        self::assertSame(str_repeat('X', 300), KolProvisioningService::resolveUsername(str_repeat('X', 300), 'fallback'));
    }

    public function test_custom_affiliate_name_overrides_wordpress_display_name(): void
    {
        $specialist = $this->specialist();
        $mock = $this->mockGateway();
        $mock->shouldReceive('checkAffiliateIdentity')->once()
            ->andReturn($this->response(['available' => true], 'identity-ok'));
        $mock->shouldReceive('checkCoupon')->twice()
            ->andReturn($this->response(['available' => true], 'coupon-ok'));
        $mock->shouldReceive('provisionAffiliate')->once()
            ->withArgs(fn (array $payload) => $payload['preferred_username'] === 'creator-login'
                && $payload['display_name'] === 'Custom Affiliate Name')
            ->andReturn($this->response(['affiliate_id' => 93011, 'wp_user_id' => 73011, 'affiliate_status' => 'active', 'affiliate_url_slug' => 'creator-login'], 'affiliate-ok'));
        $mock->shouldReceive('provisionCoupon')->once()
            ->withArgs(fn (array $payload) => $payload['expiry'] === '2032-12-31T23:59:59+00:00')
            ->andReturnUsing(fn (array $payload) => $this->response([
                'coupon_id' => 94011, 'code' => 'NEWKOL15', 'normalized_code' => 'newkol15',
                'affiliate_id' => 93011, 'discount_type' => 'percent', 'amount' => '15',
                'date_expires' => $payload['expiry'],
            ], 'coupon-ok'));
        $payload = $this->payload();
        $payload['affiliate_name'] = 'Custom Affiliate Name';
        $payload['affiliate_url_slug'] = 'creator-login';
        $payload['affiliate_coupon_expiry'] = '2032-12-31';
        $this->actingAs($specialist)->post('/kol/library', $payload)->assertSessionHas('success');
        self::assertSame('Custom Affiliate Name', KolAffiliateAccount::query()->sole()->display_name);
    }

    public function test_leading_underscore_affiliate_url_passes_erp_validation_to_provider_preflight(): void
    {
        $specialist = $this->specialist();
        $mock = $this->mockGateway();
        $mock->shouldReceive('checkAffiliateIdentity')->once()
            ->andReturn($this->response(['available' => false], 'provider-preflight'));
        $mock->shouldNotReceive('checkCoupon');
        $mock->shouldNotReceive('provisionAffiliate');
        $payload = $this->payload();
        $payload['wordpress_username'] = '_dolordemuelas_';
        $payload['affiliate_url_slug'] = '_dolordemuelas_';

        $this->actingAs($specialist)->from('/kol/library/create')
            ->post('/kol/library', $payload)
            ->assertSessionHasErrors('contact_email')
            ->assertSessionDoesntHaveErrors(['wordpress_username', 'affiliate_url_slug']);
        self::assertSame(0, Kol::query()->count());
    }

    public function test_custom_affiliate_url_keeps_operator_case_characters_and_length(): void
    {
        $requestedSlug = ' Creator-2026_? '.str_repeat('X', 100);
        $profile = KolProvisioningService::resolveAffiliateProfile(
            'Affiliate Display', $requestedSlug, 'original_username'
        );
        self::assertSame('Affiliate Display', $profile['name']);
        self::assertSame($requestedSlug, $profile['slug']);
    }

    public function test_password_policy_requires_english_letter_first_and_more_than_six_characters(): void
    {
        $specialist = $this->specialist();
        $mock = $this->mockGateway();
        $mock->shouldNotReceive('checkAffiliateIdentity');
        $mock->shouldNotReceive('checkCoupon');
        $mock->shouldNotReceive('provisionAffiliate');
        $mock->shouldNotReceive('provisionCoupon');

        foreach (['1Abcdef', 'Abcdef', 'shor1'] as $invalidPassword) {
            $payload = $this->payload();
            $payload['wordpress_password'] = $invalidPassword;
            $payload['wordpress_password_confirmation'] = $invalidPassword;

            $this->actingAs($specialist)->from('/kol/library/create')
                ->post('/kol/library', $payload)
                ->assertRedirect('/kol/library/create')
                ->assertSessionHasErrors('wordpress_password');
        }

        self::assertSame(0, Kol::query()->count());
    }

    public function test_letter_first_password_without_digits_or_length_ceiling_reaches_identity_preflight(): void
    {
        $specialist = $this->specialist();
        $mock = $this->mockGateway();
        $mock->shouldReceive('checkAffiliateIdentity')->once()
            ->andReturn($this->response(['available' => false], 'identity-exists'));
        $mock->shouldNotReceive('checkCoupon');
        $mock->shouldNotReceive('provisionAffiliate');
        $mock->shouldNotReceive('provisionCoupon');

        $payload = $this->payload();
        $payload['wordpress_password'] = 'A'.str_repeat('b', 180);
        $payload['wordpress_password_confirmation'] = $payload['wordpress_password'];

        $this->actingAs($specialist)->from('/kol/library/create')
            ->post('/kol/library', $payload)
            ->assertSessionHasErrors('contact_email')
            ->assertSessionDoesntHaveErrors('wordpress_password');
        self::assertSame(0, Kol::query()->count());
    }

    public function test_affiliate_readback_failure_keeps_kol_and_moves_approval_to_pending_with_notification(): void
    {
        $specialist = $this->specialist();
        $mock = $this->mockGateway();
        $mock->shouldReceive('checkAffiliateIdentity')->once()
            ->andReturn($this->response(['available' => true], 'identity-ok'));
        $mock->shouldReceive('checkCoupon')->once()->with('NEWKOL15')
            ->andReturn($this->response(['available' => true], 'coupon-ok'));
        $mock->shouldReceive('provisionAffiliate')->once()
            ->andReturn($this->response([
                'affiliate_id' => 93001,
                'wp_user_id' => 73001,
                'affiliate_status' => 'pending',
            ], 'affiliate-readback'));
        $mock->shouldNotReceive('provisionCoupon');

        $response = $this->actingAs($specialist)->post('/kol/library', $this->payload());
        $kol = Kol::query()->where('contact_email', 'new-kol@example.test')->firstOrFail();

        $response->assertRedirect(route('kol.library.show', $kol));
        $response->assertSessionHas('error', fn ($value) => str_contains($value, '自动开户失败')
            && str_contains($value, 'AffiliateWP 账号未确认 Active')
            && str_contains($value, 'READBACK_MISMATCH')
            && str_contains($value, 'WordPress 核查'));
        self::assertSame('pending', $kol->fresh()->approval_status);
        self::assertSame(['approved', 'pending'], KolApprovalDecision::query()->where('kol_id', $kol->id)->orderBy('id')->pluck('outcome')->all());
        self::assertSame('readback_mismatch', KolAffiliateAccount::query()->where('kol_id', $kol->id)->firstOrFail()->provisioning_status);
        self::assertDatabaseCount('notifications', 1);
        $this->actingAs($specialist)->get('/kol/library/'.$kol->id)->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('affiliateReady', false)
                ->where('affiliateAdminUrl', 'https://www.beyourlover.com/wp-admin/admin.php?page=affiliate-wp-affiliates&affiliate_id=93001&action=edit_affiliate')
                ->where('kolCreateFailureReason', 'affiliate_readback_mismatch')
                ->where('affiliateAccount.last_error_code', 'READBACK_MISMATCH'));
        $notification = json_decode((string) DB::table('notifications')->firstOrFail()->data, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('网红自动开户失败 · 需核查 WordPress', $notification['title']);
        self::assertStringContainsString('READBACK_MISMATCH', $notification['message']);
        self::assertStringContainsString('WordPress', $notification['message']);
        self::assertStringNotContainsString('Abcdefg', json_encode($notification));
        self::assertSame(0, KolAffiliateCoupon::query()->where('kol_id', $kol->id)->count());
    }

    public function test_coupon_readback_failure_shows_explicit_failure_without_new_affiliate_or_coupon_retry(): void
    {
        $specialist = $this->specialist();
        $mock = $this->mockGateway();
        $mock->shouldReceive('checkAffiliateIdentity')->once()
            ->andReturn($this->response(['available' => true], 'identity-ok'));
        $mock->shouldReceive('checkCoupon')->twice()
            ->andReturn($this->response(['available' => true], 'coupon-ok'));
        $mock->shouldReceive('provisionAffiliate')->once()
            ->andReturn($this->response(['affiliate_id' => 93088, 'wp_user_id' => 73088, 'affiliate_status' => 'active', 'affiliate_url_slug' => 'creator-login'], 'affiliate-ok'));
        $mock->shouldReceive('provisionCoupon')->once()
            ->andReturn($this->response(['coupon_id' => 94088, 'code' => 'WRONGCODE', 'affiliate_id' => 93088], 'coupon-mismatch'));

        $response = $this->actingAs($specialist)->post('/kol/library', $this->payload());
        $kol = Kol::query()->where('contact_email', 'new-kol@example.test')->firstOrFail();
        $response->assertRedirect(route('kol.library.show', $kol))
            ->assertSessionHas('error', fn ($value) => str_contains($value, 'WooCommerce Coupon 未确认创建成功')
                && str_contains($value, 'READBACK_MISMATCH'));
        self::assertSame('pending', $kol->fresh()->approval_status);
        self::assertSame('active', KolAffiliateAccount::where('kol_id', $kol->id)->firstOrFail()->provisioning_status);
        self::assertSame('readback_mismatch', KolAffiliateCoupon::where('kol_id', $kol->id)->firstOrFail()->provisioning_status);
        $this->actingAs($specialist)->get('/kol/library/'.$kol->id)->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('affiliateReady', true)
                ->where('kolCreateFailureReason', 'coupon_readback_mismatch')
                ->where('affiliateAccount.coupon.last_error_code', 'READBACK_MISMATCH'));
        self::assertDatabaseCount('notifications', 1);
    }

    public function test_missing_coupon_policy_blocks_before_kol_creation(): void
    {
        $specialist = $this->specialist();
        $mock = $this->mockGateway();
        config(['kol.create_auto_provision.coupon_amount' => null]);
        $mock->shouldNotReceive('checkAffiliateIdentity');
        $mock->shouldNotReceive('checkCoupon');

        $this->actingAs($specialist)->from('/kol/library/create')
            ->post('/kol/library', $this->payload())
            ->assertRedirect('/kol/library/create')
            ->assertSessionHasErrors('affiliate_coupon_code');

        self::assertSame(0, Kol::query()->count());
    }

    public function test_order_onboarding_creates_and_approves_profile_before_resuming_draft(): void
    {
        $this->withoutVite();
        $specialist = $this->specialist();
        $specialist->roles()->firstOrFail()->permissions()->attach(
            Permission::firstOrCreate(['key' => 'orders.create'], ['label' => 'orders.create'])
        );
        $this->actingAs($specialist)->post('/kol/onboarding-draft', [
            'smart' => ['username_hint' => 'creator-login', 'product_hint' => 'Synthetic Product'],
            'order' => ['currency' => 'USD'],
        ])->assertRedirect();
        $token = session('kol.onboarding.draft.token');

        $mock = $this->mockGateway();
        $mock->shouldReceive('checkAffiliateIdentity')->once()->andReturn($this->response(['available' => true], 'draft-identity'));
        $mock->shouldReceive('checkCoupon')->twice()->andReturn($this->response(['available' => true, 'normalized_code' => 'newkol15'], 'draft-coupon-check'));
        $mock->shouldReceive('provisionAffiliate')->once()->andReturn($this->response([
            'affiliate_id' => 91001, 'wp_user_id' => 71001, 'affiliate_status' => 'active',
            'affiliate_url_slug' => 'creator-login',
        ], 'draft-affiliate'));
        $mock->shouldReceive('provisionCoupon')->once()->andReturnUsing(fn (array $payload) => $this->response([
            'coupon_id' => 92001, 'code' => $payload['code'], 'normalized_code' => 'newkol15',
            'affiliate_id' => 91001, 'discount_type' => 'percent', 'amount' => '15', 'date_expires' => $payload['expiry'],
        ], 'draft-coupon'));

        $response = $this->post('/kol/library', array_merge($this->payload(), ['onboarding_token' => $token]));
        $kol = Kol::query()->where('display_name', 'New Auto KOL')->sole();
        $response->assertRedirect(route('kol.orders.create', ['kol_id' => $kol->id, 'onboarding_token' => $token]));
        self::assertSame('approved', $kol->approval_status);
        self::assertSame('active', KolAffiliateAccount::query()->where('kol_id', $kol->id)->sole()->provisioning_status);
        self::assertSame('active', KolAffiliateCoupon::query()->where('kol_id', $kol->id)->sole()->provisioning_status);
        self::assertDatabaseCount('orders', 0);
        $this->get(route('kol.orders.create', ['kol_id' => $kol->id, 'onboarding_token' => $token]))
            ->assertOk()->assertInertia(fn ($page) => $page
            ->where('selectedKolId', $kol->id)
            ->where('resumeOrderDraft.smart.product_hint', 'Synthetic Product'));
    }
}
