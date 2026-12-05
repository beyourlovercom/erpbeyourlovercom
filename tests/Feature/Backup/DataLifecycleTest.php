<?php

namespace Tests\Feature\Backup;

use App\Modules\Audit\Application\OrderAuditProjection;
use App\Modules\Backup\Application\DataLifecycleArchiveStore;
use App\Modules\Backup\Application\DataLifecycleService;
use App\Modules\Identity\Infrastructure\Models\Permission;
use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Sync\Infrastructure\EloquentSyncRunRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\TestCase;

final class DataLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = storage_path('framework/testing/lifecycle-'.bin2hex(random_bytes(6)));
        config([
            'data_lifecycle.directory' => $this->directory.'/primary',
            'data_lifecycle.mirror_directory' => $this->directory.'/mirror',
            'data_lifecycle.apply_enabled' => false,
            'data_lifecycle.schedule_enabled' => true,
            'backup.encryption.key' => base64_encode(random_bytes(32)),
            'backup.encryption.key_id' => 'lifecycle-test',
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    private function order(): Order
    {
        return Order::create(['internal_order_number' => 'LC-001', 'source_type' => 'woocommerce',
            'order_kind' => 'customer', 'external_order_number' => 'LC-001',
            'order_date' => '2026-08-28', 'order_status' => 'shipped', 'currency' => 'USD']);
    }

    private function audit(Order $order, ?int $actor = null, string $action = 'order.inbound_updated'): int
    {
        return DB::table('audit_records')->insertGetId([
            'actor_id' => $actor, 'entity_type' => Order::class, 'entity_id' => (string) $order->id,
            'action' => $action, 'source' => 'woocommerce:inbound', 'reason' => 'woocommerce_inbound',
            'before' => '{"status":"processing"}', 'after' => '{"status":"completed"}',
            'created_at' => now()->subDays(60),
        ]);
    }

    private function rejected(callable $fn): void
    {
        try {
            $fn();
            self::fail('Unsafe lifecycle operation was accepted.');
        } catch (RuntimeException $expected) {
            self::assertNotEmpty($expected->getMessage());
        }
    }

    public function test_archive_is_opt_in_exact_and_recoverable_with_staff_history_preserved(): void
    {
        $order = $this->order();
        $staff = User::factory()->create();
        $old = $this->audit($order);
        $latest = $this->audit($order);
        $manual = $this->audit($order, $staff->id);
        $security = $this->audit($order, null, 'permission.changed');
        $service = app(DataLifecycleService::class);
        $plan = $service->preview('audit_records');
        self::assertSame([$old], array_column($plan['rows'], 'id'));
        $this->rejected(fn () => $service->apply('audit_records', $plan['token']));
        config(['data_lifecycle.apply_enabled' => true]);
        $this->rejected(fn () => $service->apply('audit_records', str_repeat('0', 64)));
        config(['data_lifecycle.mirror_directory' => null]);
        $this->rejected(fn () => $service->apply('audit_records', $plan['token']));
        $this->assertDatabaseHas('audit_records', ['id' => $old]);
        config(['data_lifecycle.mirror_directory' => $this->directory.'/mirror']);
        self::assertSame(1, $service->apply('audit_records', $plan['token'])['archived']);
        $this->assertDatabaseMissing('audit_records', ['id' => $old]);
        foreach ([$latest, $manual, $security] as $id) {
            $this->assertDatabaseHas('audit_records', ['id' => $id]);
        }
        $store = app(DataLifecycleArchiveStore::class);
        self::assertSame($plan['rows'], $store->readScope('audit_records', (string) $order->id));
        $events = app(OrderAuditProjection::class)->forOrder($order, $staff);
        self::assertContains($old, array_column($events, 'id'));
        self::assertSame(1, $service->restoreToIsolatedDatabase('audit_records', (string) $order->id));
        self::assertSame(0, $service->restoreToIsolatedDatabase('audit_records', (string) $order->id));
        $this->assertDatabaseHas('audit_records', ['id' => $old, 'before' => '{"status":"processing"}']);
    }

    public function test_historic_console_audit_is_eligible_but_staff_browser_and_nonloopback_are_not(): void
    {
        $order = $this->order();
        $staff = User::factory()->create();
        $console = $this->audit($order);
        $ipv6 = $this->audit($order);
        $browser = $this->audit($order);
        $remote = $this->audit($order);
        $manual = $this->audit($order, $staff->id);
        $unknown = $this->audit($order);
        $security = $this->audit($order, null, 'permission.changed');
        $latest = $this->audit($order);
        foreach ([$console, $manual, $security, $latest] as $id) {
            DB::table('audit_records')->where('id', $id)->update(['user_agent' => 'Symfony', 'ip_address' => '127.0.0.1']);
        }
        DB::table('audit_records')->where('id', $ipv6)->update(['user_agent' => 'Symfony', 'ip_address' => '::1']);
        DB::table('audit_records')->where('id', $browser)->update(['user_agent' => 'Mozilla/5.0', 'ip_address' => '127.0.0.1']);
        DB::table('audit_records')->where('id', $remote)->update(['user_agent' => 'Symfony', 'ip_address' => '192.0.2.1']);
        DB::table('audit_records')->where('id', $unknown)->update(['user_agent' => null, 'ip_address' => '192.0.2.2']);
        $service = app(DataLifecycleService::class);
        $plan = $service->preview('audit_records');
        self::assertSame([$console, $ipv6], array_column($plan['rows'], 'id'));
        config(['data_lifecycle.apply_enabled' => true]);
        $this->assertSame(2, $service->apply('audit_records', $plan['token'])['archived']);
        foreach ([$latest, $browser, $remote, $manual, $unknown, $security] as $id) {
            $this->assertDatabaseHas('audit_records', ['id' => $id]);
        }
        $this->assertSame($plan['rows'], app(DataLifecycleArchiveStore::class)->readScope('audit_records', (string) $order->id));
        $this->assertSame(2, $service->restoreToIsolatedDatabase('audit_records', (string) $order->id));
    }

    public function test_successful_automatic_sync_detail_is_rehydrated_and_failed_or_manual_items_stay_online(): void
    {
        $order = $this->order();
        $staff = User::factory()->create();
        $old = now()->subDays(60);
        $run = DB::table('sync_runs')->insertGetId(['run_type' => 'woo', 'status' => 'partial',
            'requested_items' => 2, 'processed_items' => 2, 'succeeded_items' => 1,
            'failed_items' => 1, 'started_at' => $old, 'completed_at' => $old]);
        $manualRun = DB::table('sync_runs')->insertGetId(['run_type' => 'woo', 'status' => 'completed',
            'initiated_by' => $staff->id, 'requested_items' => 1, 'processed_items' => 1,
            'succeeded_items' => 1, 'started_at' => $old, 'completed_at' => $old]);
        $base = ['sync_run_id' => $run, 'sequence' => 1, 'operation' => 'woocommerce.order_inbound',
            'order_id' => $order->id, 'status' => 'succeeded', 'completed_at' => $old];
        $id = DB::table('sync_run_items')->insertGetId($base);
        $failed = DB::table('sync_run_items')->insertGetId([...$base, 'sequence' => 2, 'status' => 'failed', 'error_code' => 'FAIL']);
        $manual = DB::table('sync_run_items')->insertGetId([...$base, 'sync_run_id' => $manualRun]);
        $service = app(DataLifecycleService::class);
        $plan = $service->preview('sync_run_items');
        self::assertSame([$id], array_column($plan['rows'], 'id'));
        config(['data_lifecycle.apply_enabled' => true]);
        $service->apply('sync_run_items', $plan['token']);
        $this->assertDatabaseMissing('sync_run_items', ['id' => $id]);
        $this->assertDatabaseHas('sync_run_items', ['id' => $failed]);
        $this->assertDatabaseHas('sync_run_items', ['id' => $manual]);
        self::assertSame([$id, $failed], app(EloquentSyncRunRepository::class)->detail($run)->items->pluck('id')->all());
        self::assertSame([$id], array_column(app(DataLifecycleArchiveStore::class)->readOrderSyncItems([$order->id]), 'id'));
    }

    public function test_oms_archive_retains_first_two_latest_transitions_and_aggregate_evidence(): void
    {
        $old = now()->subDays(60)->startOfDay();
        $ids = [];
        for ($i = 0; $i < 5; $i++) {
            $ids[] = DB::table('shipout_oms_readbacks')->insertGetId([
                'order_id' => 90001, 'dispatch_attempt_id' => 90002, 'provider_order_id' => 'OMS-TEST',
                'provider_status' => 3, 'state' => 'confirmed', 'checked_at' => $old->copy()->addMinutes($i),
                'created_at' => $old, 'observation_count' => $i === 3 ? 5 : 1,
            ]);
        }
        $service = app(DataLifecycleService::class);
        $plan = $service->preview('shipout_oms_readbacks');
        self::assertSame([$ids[2]], array_column($plan['rows'], 'id'));
        config(['data_lifecycle.apply_enabled' => true]);
        $service->apply('shipout_oms_readbacks', $plan['token']);
        $this->assertDatabaseMissing('shipout_oms_readbacks', ['id' => $ids[2]]);
        $this->assertDatabaseCount('shipout_oms_readbacks', 4);
        self::assertSame(1, $service->restoreToIsolatedDatabase('shipout_oms_readbacks', 'global'));
    }

    public function test_stock_archive_excludes_failure_days_and_preserves_checkpoints(): void
    {
        $warehouse = DB::table('warehouses')->where('code', 'US-LA')->first();
        if (! $warehouse) {
            $warehouse = DB::table('warehouses')->first();
        }
        $product = Product::create([
            'sku' => 'LC-STOCK-01', 'name' => 'Lifecycle test product',
        ]);
        $old = now()->subDays(60)->startOfDay();
        $base = ['warehouse_id' => $warehouse->id, 'product_id' => $product->id,
            'provider_sku' => 'LC-STOCK-01', 'event_type' => 'source_read', 'status' => 'read_success',
            'raw_quantity' => 80, 'reference_quantity' => 80, 'source' => 'sync', 'created_at' => $old];
        $ids = [];
        for ($i = 0; $i < 4; $i++) {
            $ids[] = DB::table('warehouse_stock_read_events')->insertGetId([...$base, 'occurred_at' => $old->copy()->addMinutes($i)]);
        }
        $failureDay = $old->copy()->addDay();
        for ($i = 0; $i < 4; $i++) {
            DB::table('warehouse_stock_read_events')->insert([...$base, 'occurred_at' => $failureDay->copy()->addMinutes($i)]);
        }
        DB::table('warehouse_stock_read_events')->insert([...$base, 'event_type' => 'source_read_failed',
            'status' => 'read_failed_last_known', 'occurred_at' => $failureDay->copy()->addMinutes(10)]);
        $service = app(DataLifecycleService::class);
        $plan = $service->preview('warehouse_stock_read_events');
        self::assertSame([$ids[1], $ids[2]], array_column($plan['rows'], 'id'));
        config(['data_lifecycle.apply_enabled' => true]);
        $service->apply('warehouse_stock_read_events', $plan['token']);
        $this->assertDatabaseCount('warehouse_stock_read_events', 7);
        $this->assertDatabaseHas('warehouse_stock_read_events', ['id' => $ids[0]]);
        $this->assertDatabaseHas('warehouse_stock_read_events', ['id' => $ids[3]]);
        self::assertSame(2, $service->restoreToIsolatedDatabase('warehouse_stock_read_events', 'global'));
    }

    public function test_catalog_detects_missing_archive_and_uses_verified_mirror(): void
    {
        $order = $this->order();
        $this->audit($order);
        $this->audit($order);
        $service = app(DataLifecycleService::class);
        $plan = $service->preview('audit_records');
        config(['data_lifecycle.apply_enabled' => true]);
        $service->apply('audit_records', $plan['token']);
        File::deleteDirectory($this->directory.'/primary');
        self::assertSame($plan['rows'], app(DataLifecycleArchiveStore::class)->readScope('audit_records', (string) $order->id));
        File::deleteDirectory($this->directory.'/mirror');
        $this->rejected(fn () => app(DataLifecycleArchiveStore::class)->readScope('audit_records', (string) $order->id));
    }

    public function test_corrupt_primary_archive_prevents_deletion(): void
    {
        $order = $this->order();
        $id = $this->audit($order);
        $this->audit($order);
        $service = app(DataLifecycleService::class);
        $plan = $service->preview('audit_records');
        $store = app(DataLifecycleArchiveStore::class);
        $digest = $store->put('audit_records', (string) $order->id, $plan['rows']);
        $file = $this->directory.'/primary/audit_records/'.$order->id.'/'.$digest.'.json.gz.enc';
        file_put_contents($file, 'CORRUPT');
        config(['data_lifecycle.apply_enabled' => true]);
        $this->rejected(fn () => $service->apply('audit_records', $plan['token']));
        $this->assertDatabaseHas('audit_records', ['id' => $id]);
    }

    public function test_scheduled_preview_and_read_only_admin_page(): void
    {
        $order = $this->order();
        $id = $this->audit($order);
        $this->audit($order);
        $this->artisan('erp:data-lifecycle --scheduled')->assertSuccessful();
        $this->assertDatabaseHas('audit_records', ['id' => $id]);
        $staff = User::factory()->create(['is_active' => true]);
        $this->actingAs($staff)->get('/settings')->assertForbidden();
        $this->get('/settings/database-health')->assertForbidden();
        $this->get('/settings/database/')->assertForbidden();
        $role = Role::create(['key' => 'lifecycle-admin-test', 'label' => 'Lifecycle admin']);
        $permission = Permission::firstOrCreate(['key' => 'system.permissions.manage'], ['label' => 'System manage']);
        $role->permissions()->attach($permission->id);
        $staff->roles()->attach($role);
        $this->actingAs($staff->fresh())->get('/settings')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Settings/Index')->missing('health'));
        $this->get('/settings/database/')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Settings/Database')
                ->where('health.driver', 'sqlite')->where('health.apply_enabled', false)
                ->where('health.last_maintenance.mode', 'preview'));
        $this->get('/settings/database-health')->assertRedirect('/settings/database/');
        $this->post('/settings/database-health')->assertStatus(405);
        $this->post('/settings/database/')->assertStatus(405);
    }
}
