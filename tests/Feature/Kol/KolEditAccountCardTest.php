<?php

namespace Tests\Feature\Kol;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Modules\Kol\Application\AffiliateWp\ConnectorResponse;
use App\Modules\Kol\Application\Contracts\AffiliateWpGateway;
use App\Modules\Kol\Application\Contracts\WooCouponSettingsGateway;
use App\Modules\Kol\Infrastructure\Models\Kol;
use App\Modules\Kol\Infrastructure\Models\KolAffiliateAccount;
use App\Modules\Kol\Infrastructure\Models\KolAffiliateCoupon;
use App\Modules\Kol\Infrastructure\WooCommerce\LocalUatWooCouponSettingsGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

final class KolEditAccountCardTest extends TestCase
{
    use RefreshDatabase;

    private const CONNECTION = 'beyourlover.com';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->app->instance(WooCouponSettingsGateway::class, new LocalUatWooCouponSettingsGateway);
        config([
            'services.andy_core.connection_key' => self::CONNECTION,
            'kol.create_auto_provision.coupon_discount_type' => 'percent',
            'kol.create_auto_provision.coupon_amount' => '15',
            'kol.create_auto_provision.coupon_expiry' => null,
        ]);
    }

    private function operator(): User
    {
        $role = Role::create(['key' => 'test_kol_edit_account_'.uniqid(), 'label' => 'KOL Operator']);
        foreach (['kol.view', 'kol.operate'] as $key) {
            $permission = Permission::firstOrCreate(['key' => $key], ['label' => $key]);
            $role->permissions()->attach($permission);
        }
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);

        return $user;
    }

    private function kol(User $owner, array $overrides = []): Kol
    {
        return Kol::create(array_merge([
            'display_name' => 'Existing KOL',
            'status' => 'active',
            'relationship_stage' => 'prospect',
            'owner_id' => $owner->id,
            'contact_email' => 'existing-kol@example.test',
        ], $overrides));
    }

    private function gateway(): AffiliateWpGateway&MockInterface
    {
        $mock = Mockery::mock(AffiliateWpGateway::class);
        $mock->shouldReceive('descriptor')->andReturn(['connection_key' => self::CONNECTION])->byDefault();
        $this->app->instance(AffiliateWpGateway::class, $mock);

        return $mock;
    }

    private function response(array $data, string $requestId = 'req-edit-account'): ConnectorResponse
    {
        return ConnectorResponse::fromArray([
            'ok' => true,
            'contract_version' => '1',
            'request_id' => $requestId,
            'connection_key' => self::CONNECTION,
            'data' => $data,
        ]);
    }

    public function test_edit_page_exposes_exact_wordpress_affiliate_and_coupon_facts(): void
    {
        $user = $this->operator();
        $kol = $this->kol($user);
        KolAffiliateAccount::create([
            'connection_key' => self::CONNECTION,
            'affiliate_id' => 81001,
            'kol_id' => $kol->id,
            'wordpress_user_id' => 71001,
            'wordpress_user_login' => 'creator-login',
            'wordpress_user_email' => 'existing-kol@example.test',
            'provider_status' => 'active',
            'origin' => 'erp_provisioned',
            'sync_status' => 'synced',
            'reconciliation_status' => 'present',
            'provisioning_status' => 'active',
        ]);
        KolAffiliateCoupon::create([
            'connection_key' => self::CONNECTION,
            'coupon_id' => 91001,
            'code' => 'CREATOR15',
            'normalized_code' => 'creator15',
            'discount_type' => 'percent',
            'amount' => '15',
            'affiliate_id' => 81001,
            'kol_id' => $kol->id,
            'origin' => 'erp_provisioned',
            'sync_status' => 'synced',
            'reconciliation_status' => 'present',
            'provisioning_status' => 'active',
        ]);

        $this->actingAs($user)->get("/kol/library/{$kol->id}/edit")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Kol/Edit')
                ->where('affiliateAccount.wordpress_user_id', 71001)
                ->where('affiliateAccount.wordpress_user_login', 'creator-login')
                ->where('affiliateAccount.wordpress_user_email', 'existing-kol@example.test')
                ->where('affiliateAccount.affiliate_id', 81001)
                ->where('affiliateAccount.provider_status', 'active')
                ->where('affiliateAccount.coupon.code', 'CREATOR15'));
    }

    public function test_existing_dossier_new_account_enqueues_welcome_after_identity_readback(): void
    {
        config(['kol.email_center.enabled' => true, 'kol.email_center.key' => base64_encode(random_bytes(32)), 'kol.email_center.secret_store' => 'array', 'kol.create_auto_provision.coupon_amount' => '20']);
        $user = $this->operator();
        $kol = $this->kol($user, ['approval_status' => 'pending']);
        $mock = $this->gateway();
        $mock->shouldReceive('health')->once()->andReturn($this->response(['email_center_ready' => true]));
        $mock->shouldReceive('checkAffiliateIdentity')->twice()->with('existing-kol@example.test')->andReturn(
            $this->response(['available' => true]),
            $this->response(['available' => false, 'wp_user_id' => 72001, 'affiliate_id' => 82001])
        );
        $mock->shouldReceive('checkCoupon')->twice()->with('EXISTING20')->andReturn($this->response(['available' => true, 'normalized_code' => 'existing20']));
        $mock->shouldReceive('provisionAffiliate')->once()->withArgs(fn (array $payload, string $key) => ($payload['defer_welcome'] ?? false) === true && $payload['existing_account_policy'] === 'reject')
            ->andReturn($this->response(['affiliate_id' => 82001, 'wp_user_id' => 72001, 'user_email' => 'existing-kol@example.test', 'affiliate_status' => 'active']));
        $mock->shouldReceive('provisionCoupon')->once()->withArgs(fn (array $payload, string $key) => ! isset($payload['initial_password']))
            ->andReturnUsing(fn (array $payload) => $this->response(['coupon_id' => 92001, 'code' => 'EXISTING20', 'normalized_code' => 'existing20', 'affiliate_id' => 82001, 'discount_type' => 'percent', 'amount' => '20', 'date_expires' => $payload['expiry']]));
        $password = 'Fixture'.bin2hex(random_bytes(10));
        $this->actingAs($user)->postJson("/kol/library/{$kol->id}/affiliate-account", [
            'password' => $password, 'password_confirmation' => $password, 'affiliate_coupon_code' => 'EXISTING20',
            'wordpress_username' => 'editor-choice', 'affiliate_name' => 'Edited Affiliate Name', 'affiliate_url_slug' => 'editor-choice',
            'kol_profile_url' => 'https://www.instagram.com/existing-kol/',
        ])->assertOk()->assertJsonPath('success', true);
        $task = DB::table('kol_email_tasks')->sole();
        self::assertSame('pending', $task->status);
        self::assertSame('existing-kol@example.test', $task->recipient);
        self::assertSame(82001, (int) $task->affiliate_id);
        self::assertSame(92001, (int) $task->coupon_id);
        self::assertStringNotContainsString($password, json_encode($task));
    }

    public function test_explicit_existing_kol_provision_creates_account_and_coupon_without_requiring_approval(): void
    {
        $user = $this->operator();
        $kol = $this->kol($user, ['approval_status' => 'pending']);
        $mock = $this->gateway();
        $mock->shouldReceive('checkAffiliateIdentity')->once()->with('existing-kol@example.test')
            ->andReturn($this->response(['available' => true], 'identity-ok'));
        $mock->shouldReceive('checkCoupon')->twice()->with('EXISTING15')
            ->andReturn($this->response(['available' => true, 'normalized_code' => 'existing15'], 'coupon-ok'));
        $mock->shouldReceive('provisionAffiliate')->once()
            ->withArgs(fn (array $payload, string $key) => $payload['erp_kol_id'] === $kol->id
                && $payload['email'] === 'existing-kol@example.test'
                && $payload['preferred_username'] === 'editor-choice'
                && $payload['display_name'] === 'Edited Affiliate Name'
                && $payload['password'] === 'Abcdefg'
                && $payload['existing_account_policy'] === 'reject'
                && $key !== '')
            ->andReturn($this->response([
                'affiliate_id' => 82001,
                'wp_user_id' => 72001,
                'user_email' => 'existing-kol@example.test',
                'affiliate_status' => 'active',
                'affiliate_url_slug' => 'editor-choice',
            ], 'affiliate-created'));
        $mock->shouldReceive('provisionCoupon')->once()
            ->andReturnUsing(fn (array $payload) => $this->response([
                'coupon_id' => 92001,
                'code' => 'EXISTING15',
                'normalized_code' => 'existing15',
                'affiliate_id' => 82001,
                'discount_type' => 'percent',
                'amount' => '15',
                'date_expires' => $payload['expiry'],
            ], 'coupon-created'));

        $this->actingAs($user)->postJson("/kol/library/{$kol->id}/affiliate-account", [
            'password' => 'Abcdefg',
            'password_confirmation' => 'Abcdefg',
            'affiliate_coupon_code' => 'EXISTING15',
            'wordpress_username' => 'editor-choice',
            'affiliate_name' => 'Edited Affiliate Name',
            'affiliate_url_slug' => 'editor-choice',
            'kol_profile_url' => 'https://www.instagram.com/existing-kol/',
        ])->assertOk()->assertJsonPath('success', true)
            ->assertJsonPath('affiliate_account.wordpress_user_id', 72001)
            ->assertJsonPath('affiliate_account.affiliate_id', 82001)
            ->assertJsonPath('affiliate_account.coupon.code', 'EXISTING15');

        $this->assertSame('pending', $kol->fresh()->approval_status);
        $this->assertSame('active', KolAffiliateAccount::where('kol_id', $kol->id)->sole()->provisioning_status);
        $this->assertSame('active', KolAffiliateCoupon::where('kol_id', $kol->id)->sole()->provisioning_status);
        $persisted = KolAffiliateAccount::where('kol_id', $kol->id)->get()->toJson()
            .KolAffiliateCoupon::where('kol_id', $kol->id)->get()->toJson();
        $this->assertStringNotContainsString('Abcdefg', $persisted);
    }

    public function test_explicit_password_update_uses_exact_bound_ids_and_never_persists_password(): void
    {
        $user = $this->operator();
        $kol = $this->kol($user);
        KolAffiliateAccount::create([
            'connection_key' => self::CONNECTION,
            'affiliate_id' => 83001,
            'kol_id' => $kol->id,
            'wordpress_user_id' => 73001,
            'wordpress_user_email' => 'existing-kol@example.test',
            'provider_status' => 'active',
            'origin' => 'erp_provisioned',
            'sync_status' => 'synced',
            'reconciliation_status' => 'present',
            'provisioning_status' => 'active',
        ]);
        $mock = $this->gateway();
        $mock->shouldReceive('updateWordpressPassword')->once()
            ->withArgs(fn (int $userId, array $payload, string $key) => $userId === 73001
                && $payload === [
                    'erp_kol_id' => $kol->id,
                    'affiliate_id' => 83001,
                    'password' => 'Zedabcd',
                ] && $key !== '')
            ->andReturn($this->response([
                'wordpress_user_id' => 73001,
                'affiliate_id' => 83001,
                'password_updated' => true,
            ], 'password-updated'));

        $this->actingAs($user)->postJson("/kol/library/{$kol->id}/wordpress-password", [
            'password' => 'Zedabcd',
            'password_confirmation' => 'Zedabcd',
        ])->assertOk()->assertJsonPath('message', 'WordPress 密码已更新并完成 exact read-back。');

        $persisted = Kol::whereKey($kol->id)->get()->toJson()
            .KolAffiliateAccount::where('kol_id', $kol->id)->get()->toJson();
        $this->assertStringNotContainsString('Zedabcd', $persisted);
    }

    public function test_edit_account_password_rule_rejects_numeric_first_and_six_character_values(): void
    {
        $user = $this->operator();
        $kol = $this->kol($user);
        $mock = $this->gateway();
        $mock->shouldNotReceive('provisionAffiliate');
        $mock->shouldNotReceive('updateWordpressPassword');

        foreach (['1Abcdef', 'Abcdef'] as $invalidPassword) {
            $this->actingAs($user)->postJson("/kol/library/{$kol->id}/affiliate-account", [
                'password' => $invalidPassword,
                'password_confirmation' => $invalidPassword,
                'affiliate_coupon_code' => 'EXISTING15',
                'kol_profile_url' => 'https://www.instagram.com/existing-kol/',
            ])->assertUnprocessable()->assertJsonValidationErrors('password');

            $this->actingAs($user)->postJson("/kol/library/{$kol->id}/wordpress-password", [
                'password' => $invalidPassword,
                'password_confirmation' => $invalidPassword,
            ])->assertUnprocessable()->assertJsonValidationErrors('password');
        }
    }

    public function test_normal_kol_save_never_provisions_or_changes_wordpress_password(): void
    {
        $user = $this->operator();
        $kol = $this->kol($user);
        $mock = $this->gateway();
        $mock->shouldNotReceive('provisionAffiliate');
        $mock->shouldNotReceive('provisionCoupon');
        $mock->shouldNotReceive('updateWordpressPassword');

        $this->actingAs($user)->patch("/kol/library/{$kol->id}", [
            'display_name' => 'Renamed KOL',
            'status' => 'active',
            'relationship_stage' => 'prospect',
            'contact_email' => 'existing-kol@example.test',
            'social_accounts' => [],
        ])->assertRedirect(route('kol.library.show', $kol));

        $this->assertSame('Renamed KOL', $kol->fresh()->display_name);
        $this->assertDatabaseCount('kol_affiliate_accounts', 0);
        $this->assertDatabaseCount('kol_affiliate_coupons', 0);
    }
}
