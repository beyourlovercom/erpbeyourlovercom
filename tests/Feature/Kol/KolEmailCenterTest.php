<?php

namespace Tests\Feature\Kol;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Modules\Kol\Application\AffiliateWp\ConnectorResponse;
use App\Modules\Kol\Application\Contracts\WelcomeMailTransport;
use App\Modules\Kol\Application\Email\WelcomeMailCenter;
use App\Modules\Kol\Application\Email\WelcomeTemplate;
use App\Modules\Kol\Infrastructure\Models\Kol;
use App\Modules\Kol\Infrastructure\Models\KolAffiliateAccount;
use App\Modules\Kol\Infrastructure\Models\KolAffiliateCoupon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Mockery;
use Tests\TestCase;

final class KolEmailCenterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['kol.email_center.enabled' => true, 'kol.email_center.key' => base64_encode(random_bytes(32)), 'kol.email_center.secret_store' => 'array']);
    }

    private function actor(bool $admin = true): User
    {
        $role = Role::create(['key' => 'mail_test_'.uniqid(), 'label' => 'Mail']);
        foreach ($admin ? ['kol.view', 'kol.affiliates.manage', 'system.permissions.manage'] : ['kol.view'] as $p) {
            $role->permissions()->attach(Permission::firstOrCreate(['key' => $p], ['label' => $p]));
        }
        $u = User::factory()->create(['is_active' => true]);
        $u->roles()->attach($role);

        return $u;
    }

    private function fixture(): array
    {
        $k = Kol::create(['display_name' => 'Fixture', 'status' => 'active', 'relationship_stage' => 'cooperating', 'contact_email' => 'fixture@example.test', 'owner_id' => $this->actor()->id]);
        $a = KolAffiliateAccount::create(['connection_key' => 'test-site', 'affiliate_id' => 701, 'kol_id' => $k->id, 'wordpress_user_id' => 501, 'wordpress_user_email' => 'fixture@example.test', 'provider_status' => 'active', 'origin' => 'erp_provisioned', 'sync_status' => 'synced', 'reconciliation_status' => 'present', 'provisioning_status' => 'active']);
        $c = KolAffiliateCoupon::create(['connection_key' => 'test-site', 'coupon_id' => 801, 'code' => 'FIXTURE20', 'normalized_code' => 'fixture20', 'discount_type' => 'percent', 'amount' => '20', 'affiliate_id' => 701, 'kol_id' => $k->id, 'origin' => 'erp_provisioned', 'sync_status' => 'synced', 'reconciliation_status' => 'present', 'provisioning_status' => 'active']);

        return [$k, $a, $c];
    }

    public function test_settings_access_and_template_validation(): void
    {
        $this->actingAs($this->actor(false))->get('/kol/email-center')->assertForbidden();
        $this->actingAs($this->actor())->get('/kol/email-center')->assertRedirect('/marketing/emails?tab=affiliate');
        $data = WelcomeTemplate::defaults();
        self::assertSame(60, $data['delay_minutes']);
        $data['delay_minutes'] = 30;
        $this->patch('/kol/email-center/settings', $data)->assertSessionHas('success');
        self::assertSame(30, (int) DB::table('kol_email_settings')->sole()->delay_minutes);
        $data['body'] = '<p>Incomplete template</p>';
        $this->patch('/kol/email-center/settings', $data)->assertSessionHasErrors('body');
    }

    public function test_due_time_and_single_dispatch(): void
    {
        [$k,$a,$c] = $this->fixture();
        $center = app(WelcomeMailCenter::class);
        $value = 'Fixture'.bin2hex(random_bytes(8));
        self::assertSame('pending', $center->enqueue($k, $a, $c, $value));
        self::assertSame('existing', $center->enqueue($k, $a, $c, $value));
        $task = DB::table('kol_email_tasks')->sole();
        self::assertStringNotContainsString($value, json_encode($task));
        $mock = Mockery::mock(WelcomeMailTransport::class);
        $mock->shouldReceive('sendQueuedWelcome')->once()->andReturnUsing(function ($data, $key) use ($task, $value) {
            self::assertSame($task->id, $key);
            self::assertSame($value, $data['initial_password']);
            self::assertNull(Cache::store('array')->get('kol-email-secret:v1:'.$task->id));

            return new ConnectorResponse(true, '1', 'fixture', 'test-site', ['affiliate_id' => 701, 'coupon_id' => 801, 'welcome_status' => 'mail_accepted']);
        });
        self::assertSame(['sent' => 0, 'needs_review' => 0], $center->drain($mock));
        $this->travel(59)->minutes();
        self::assertSame(['sent' => 0, 'needs_review' => 0], $center->drain($mock));
        $this->travel(1)->minutes();
        self::assertSame(['sent' => 1, 'needs_review' => 0], $center->drain($mock));
        self::assertSame('sent', DB::table('kol_email_tasks')->sole()->status);
        self::assertSame(['sent' => 0, 'needs_review' => 0], $center->drain($mock));
    }

    public function test_detail_mail_history_is_scoped_and_never_exposes_template(): void
    {
        [$k,$a,$c] = $this->fixture();
        $center = app(WelcomeMailCenter::class);
        $center->enqueue($k, $a, $c, 'FixtureExample123');
        $actor = User::findOrFail($k->owner_id);
        $this->actingAs($actor)->get("/kol/library/{$k->id}")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Kol/Show')->has('emailRecords', 1)->where('emailRecords.0.recipient', 'fixture@example.test')
            ->where('emailRecords.0.status_label', '待发送')->missing('emailRecords.0.body')->missing('emailRecords.0.initial_password'));
        self::assertSame([], $center->recordsForKol(999999));
        $task = DB::table('kol_email_tasks')->sole();
        DB::table('kol_email_tasks')->where('id', $task->id)->update(['status' => 'sent', 'result_code' => 'MAIL_RECEIPT_VERIFIED', 'sent_at' => now()]);
        self::assertSame('已确认收件', $center->recordsForKol($k->id)[0]['status_label']);
    }

    public function test_matching_provider_uncertain_receipt_is_not_accepted_or_retried(): void
    {
        [$k,$a,$c] = $this->fixture();
        $center = app(WelcomeMailCenter::class);
        $center->enqueue($k, $a, $c, 'FixtureExample123');
        $this->travel(61)->minutes();
        $mock = Mockery::mock(WelcomeMailTransport::class);
        $mock->shouldReceive('sendQueuedWelcome')->once()->andReturn(new ConnectorResponse(true, '1', 'fixture', 'test-site', ['affiliate_id' => 701, 'coupon_id' => 801, 'welcome_status' => 'needs_review']));
        self::assertSame(['sent' => 0, 'needs_review' => 1], $center->drain($mock));
        self::assertSame('PROVIDER_NEEDS_REVIEW', DB::table('kol_email_tasks')->sole()->result_code);
        self::assertSame(['sent' => 0, 'needs_review' => 0], $center->drain($mock));
    }

    public function test_opt_in_real_redis_expiry_and_erasure(): void
    {
        $port = getenv('BYL_EMAIL_CENTER_ISOLATED_REDIS_PORT');
        if (! $port) {
            $this->markTestSkipped('Dedicated loopback Redis fixture not supplied.');
        }
        config(['database.redis.cache.url' => null, 'database.redis.cache.host' => '127.0.0.1', 'database.redis.cache.port' => (int) $port, 'database.redis.cache.password' => null, 'database.redis.cache.username' => null, 'kol.email_center.secret_store' => 'redis']);
        [$k,$a,$c] = $this->fixture();
        $center = app(WelcomeMailCenter::class);
        $center->assertReady();
        $value = 'Fixture'.bin2hex(random_bytes(12));
        self::assertSame('pending', $center->enqueue($k, $a, $c, $value));
        $task = DB::table('kol_email_tasks')->sole();
        $key = 'kol-email-secret:v1:'.$task->id;
        $cipher = Cache::store('redis')->get($key);
        self::assertIsString($cipher);
        self::assertStringNotContainsString($value, $cipher);
        self::assertStringNotContainsString($value, json_encode($task));
        $store = Cache::store('redis')->getStore();
        $ttl = $store->connection()->ttl($store->getPrefix().$key);
        self::assertGreaterThan(0, $ttl);
        self::assertLessThanOrEqual(13800, $ttl);
        self::assertTrue($center->cancel($task->id, $this->actor()->id));
        self::assertNull(Cache::store('redis')->get($key));
    }

    public function test_cancelled_task_never_dispatches(): void
    {
        [$k,$a,$c] = $this->fixture();
        $center = app(WelcomeMailCenter::class);
        self::assertSame('pending', $center->enqueue($k, $a, $c, 'FixtureExample123'));
        $task = DB::table('kol_email_tasks')->sole();
        self::assertTrue($center->cancel($task->id, $this->actor()->id));
        self::assertSame('cancelled', DB::table('kol_email_tasks')->sole()->status);
        $this->travel(61)->minutes();
        $mock = Mockery::mock(WelcomeMailTransport::class);
        $mock->shouldNotReceive('sendQueuedWelcome');
        $center->drain($mock);
    }

    public function test_transport_uncertainty_does_not_retry(): void
    {
        [$k,$a,$c] = $this->fixture();
        $center = app(WelcomeMailCenter::class);
        $center->enqueue($k, $a, $c, 'FixtureExample123');
        $this->travel(61)->minutes();
        $mock = Mockery::mock(WelcomeMailTransport::class);
        $mock->shouldReceive('sendQueuedWelcome')->once()->andThrow(new \RuntimeException('Fixture timeout'));
        self::assertSame(['sent' => 0, 'needs_review' => 1], $center->drain($mock));
        self::assertSame('needs_review', DB::table('kol_email_tasks')->sole()->status);
        $center->drain($mock);
    }
}
