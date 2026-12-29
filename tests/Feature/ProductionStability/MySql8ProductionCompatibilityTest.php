<?php

namespace Tests\Feature\ProductionStability;

use App\Models\Role;
use App\Models\User;
use App\Modules\Backup\Application\LocalDatabaseBackupService;
use App\Modules\Finance\Application\ConfirmedLossProjection;
use App\Modules\Inventory\Application\InventoryAvailabilityProjection;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Inventory\Infrastructure\Models\WarehouseInventory;
use App\Modules\Inventory\Infrastructure\UsNyStockClock;
use App\Modules\Logistics\Application\AllocationDispatchFence;
use App\Modules\Logistics\Application\FulfillmentAllocationSubmissionService;
use App\Modules\Logistics\Application\ParentFulfillmentReallocationService;
use App\Modules\Logistics\Application\ShipOut\ShipOutAttemptLedger;
use App\Modules\Logistics\Application\Xlwms\UsNyAllocationReservation;
use App\Modules\Logistics\Application\Xlwms\UsNyPhysicalStockSyncService;
use App\Modules\Logistics\Infrastructure\Xlwms\XlwmsInventorySnapshot;
use App\Modules\Orders\Application\OrderIdentityService;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductWarehouseSku;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class MySql8ProductionCompatibilityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (getenv('BYL_MYSQL_STABILITY_ENABLED') !== '1') {
            $this->markTestSkipped('MySQL 8 Production Stability gate is disabled.');
        }

        $connection = DB::connection();
        $database = $connection->getDatabaseName();
        $expectedDatabase = (string) getenv('BYL_MYSQL_STABILITY_DATABASE');

        $this->assertSame('mysql', $connection->getDriverName());
        $this->assertNotSame('', $expectedDatabase);
        $this->assertSame($expectedDatabase, $database);
        $this->assertMatchesRegularExpression('/^(?:byl_p4_|erp_stability_)[a-z0-9_]+$/', $database);

        $version = (string) $connection->scalar('select version()');
        $this->assertStringStartsWith('8.', $version, 'Production compatibility gate requires MySQL 8.x.');

        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    public function test_shipout_retry_upgrade_preserves_legacy_evidence_and_enforces_single_active_attempt(): void
    {
        $active = require database_path('migrations/2026_12_01_120200_add_shipout_active_attempt_identity.php');
        $binding = require database_path('migrations/2026_12_01_120100_bind_shipout_readback_to_attempt.php');
        $active->down();
        $binding->down();
        $now = now()->startOfSecond();
        $orderId = 990001;
        $old = DB::table('shipout_dispatch_attempts')->insertGetId([
            'order_id' => $orderId, 'order_no' => 'R6-OLD', 'provider_warehouse_id' => '1265864414750314497',
            'payload_hash' => str_repeat('a', 64), 'status' => 'acknowledged',
            'provider_order_id' => 'R6-OMS-OLD', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $legacy = DB::table('shipout_oms_readbacks')->insertGetId([
            'order_id' => $orderId, 'provider_order_id' => 'R6-OMS-OLD',
            'provider_status' => 6, 'state' => 'cancelled', 'reason_code' => 'PROVIDER_CANCELLED_OTHER',
            'checked_at' => $now, 'created_at' => $now,
        ]);
        $ambiguous = DB::table('shipout_oms_readbacks')->insertGetId([
            'order_id' => $orderId, 'provider_order_id' => 'R6-UNKNOWN', 'state' => 'unverified',
            'checked_at' => $now, 'created_at' => $now,
        ]);
        $before = (array) DB::table('shipout_dispatch_attempts')->find($old);
        $binding->up();
        $active->up();
        $after = (array) DB::table('shipout_dispatch_attempts')->find($old);
        $this->assertSame($before, array_intersect_key($after, $before));
        $this->assertSame(1, (int) $after['active_slot']);
        $this->assertSame($old, (int) DB::table('shipout_oms_readbacks')->find($legacy)->dispatch_attempt_id);
        $this->assertNull(DB::table('shipout_oms_readbacks')->find($ambiguous)->dispatch_attempt_id);

        $new = DB::transaction(function () use ($old, $orderId, $now) {
            DB::table('shipout_dispatch_attempts')->where('id', $old)->lockForUpdate()->first();
            DB::table('shipout_dispatch_attempts')->where('id', $old)->update(['active_slot' => null, 'superseded_at' => $now]);

            return DB::table('shipout_dispatch_attempts')->insertGetId([
                'order_id' => $orderId, 'order_no' => 'BYL-R-'.$orderId.'-'.$old,
                'provider_warehouse_id' => '1265864414750314497', 'payload_hash' => str_repeat('b', 64),
                'status' => 'acknowledged', 'provider_order_id' => 'R6-OMS-NEW', 'retry_of_attempt_id' => $old,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        });
        $this->assertSame($new, (int) ShipOutAttemptLedger::active($orderId)->value('id'));
        foreach ([
            ['order_id' => $orderId, 'order_no' => 'R6-DUPLICATE-ACTIVE', 'active_slot' => 1, 'retry_of_attempt_id' => null],
            ['order_id' => $orderId, 'order_no' => 'R6-DUPLICATE-SUCCESSOR', 'active_slot' => null, 'retry_of_attempt_id' => $old],
        ] as $collision) {
            try {
                DB::table('shipout_dispatch_attempts')->insert($collision + [
                    'provider_warehouse_id' => '1265864414750314497', 'payload_hash' => str_repeat('c', 64), 'status' => 'in_flight',
                ]);
                $this->fail('MySQL must reject duplicate attempt identity');
            } catch (QueryException $e) {
                $this->assertSame(1062, (int) ($e->errorInfo[1] ?? 0));
            }
        }
        DB::table('shipout_oms_readbacks')->insert([
            'order_id' => $orderId, 'dispatch_attempt_id' => $new, 'provider_order_id' => 'R6-OMS-NEW',
            'provider_status' => 4, 'state' => 'provider_shipped', 'checked_at' => $now, 'created_at' => $now,
        ]);
        DB::table('shipout_oms_readbacks')->insert([
            'order_id' => $orderId, 'dispatch_attempt_id' => $old, 'provider_order_id' => 'R6-OMS-OLD',
            'provider_status' => 6, 'state' => 'cancelled', 'checked_at' => $now, 'created_at' => $now,
        ]);
        $this->assertSame('provider_shipped', ShipOutAttemptLedger::latestReadback($orderId)->state);
        try {
            $active->down();
            $this->fail('Rollback must not destroy multi-attempt history');
        } catch (\RuntimeException $e) {
            $this->assertSame('SHIPOUT_MULTI_ATTEMPT_ROLLBACK_REQUIRES_FORWARD_FIX', $e->getMessage());
        }
        $this->assertSame(2, DB::table('shipout_dispatch_attempts')->where('order_id', $orderId)->count());
        $this->assertSame(4, DB::table('shipout_oms_readbacks')->where('order_id', $orderId)->count());
    }

    public function test_allocation_withdrawal_and_dispatch_share_mysql_row_lock(): void
    {
        $fence = AllocationDispatchFence::class;
        $reset = app(ParentFulfillmentReallocationService::class);
        $actor = User::factory()->create(['is_active' => true]);
        $role = Role::query()->create(['key' => 'reset-race-operator', 'label' => 'Synthetic reset race']);
        $role->permissions()->firstOrCreate(['key' => 'logistics.operate'], ['label' => 'logistics.operate']);
        $actor->roles()->attach($role);
        $product = Product::create(['sku' => 'RESET-RACE-SKU', 'name' => 'Synthetic reset race', 'is_active' => true,
            'product_type' => 'simple', 'source_type' => 'manual']);
        $factory = Warehouse::where('code', 'FACTORY')->firstOrFail();
        $makeOrder = function (string $suffix) use ($product, $actor): Order {
            $order = Order::create([
                'internal_order_number' => 'RESET-RACE-'.$suffix, 'erp_order_id' => 'C990099'.$suffix.'-007',
                'source_type' => 'manual', 'order_kind' => 'customer', 'order_date' => now()->toDateString(),
                'order_status' => 'pending_shipment', 'currency' => 'USD',
            ]);
            $order->address()->create(['recipient_name' => 'Synthetic Race', 'phone' => '10000000000',
                'country' => 'US', 'province_state' => 'NY', 'city' => 'New York', 'address_line_1' => '123 Test Ave', 'postal_code' => '10001']);
            $item = $order->items()->create(['product_id' => $product->id, 'sku' => $product->sku,
                'product_summary' => $product->name, 'quantity' => 1, 'unit_price' => '10.00', 'line_revenue' => '10.00']);
            app(FulfillmentAllocationSubmissionService::class)->submitManual($order, [
                ['order_item_id' => $item->id, 'source_code' => 'FACTORY'],
            ], 'Synthetic race allocation', $actor, true);

            return $order->fresh();
        };
        $first = $makeOrder('1');
        $second = $makeOrder('2');
        $primary = DB::getDefaultConnection();
        $peer = 'allocation_race_peer';
        config(['database.connections.'.$peer => config('database.connections.'.$primary)]);
        DB::connection($peer)->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $assertPeerBlocked = function (callable $callback) use ($primary, $peer): void {
            DB::setDefaultConnection($peer);
            try {
                $callback();
                $this->fail('Concurrent writer did not respect the allocation row lock');
            } catch (QueryException $e) {
                $this->assertSame(1205, (int) ($e->errorInfo[1] ?? 0));
            } finally {
                DB::setDefaultConnection($primary);
            }
        };
        try {
            // Claim wins: withdrawal must wait, then see the durable attempt.
            $firstToken = $reset::token($first, $first->fulfillmentAllocation);
            DB::beginTransaction();
            try {
                $fence::lock($first->id, $fence::revision($first), $factory->id);
                DB::table('shipout_dispatch_attempts')->insert([
                    'order_id' => $first->id, 'order_no' => $first->erp_order_id, 'provider_warehouse_id' => 'synthetic',
                    'payload_hash' => str_repeat('a', 64), 'status' => 'in_flight', 'created_at' => now(), 'updated_at' => now(),
                ]);
                $assertPeerBlocked(fn () => $reset->reset($first, $firstToken, $actor));
                DB::commit();
            } catch (\Throwable $e) {
                DB::rollBack();
                throw $e;
            }
            $reset->reset($first, $firstToken, $actor);
            $this->assertNull($first->fresh()->shipment->warehouse_id);
            $this->assertSame('pending_allocation', $first->fresh()->workflow_status);
            $this->assertDatabaseHas('shipout_dispatch_attempts', ['order_id' => $first->id, 'status' => 'in_flight']);
            $this->assertTrue($reset::requiresFreshIdentity($first));
            app(FulfillmentAllocationSubmissionService::class)->submitManual($first->fresh(), [
                ['order_item_id' => $first->items()->firstOrFail()->id, 'source_code' => 'FACTORY'],
            ], 'Synthetic retired identity', $actor, true, $first->fresh()->workflow_revision);
            $this->assertNull($first->fresh()->shipment->warehouse_id);
            $newChild = $first->originalFulfillmentChildren()->sole();
            $this->assertNotSame($first->id, $newChild->id);
            try {
                DB::transaction(fn () => $fence::lock($first->id, $fence::revision($first->fresh()), $factory->id));
                $this->fail('Retired root was eligible for a new dispatch');
            } catch (HttpException $e) {
                $this->assertSame(409, $e->getStatusCode());
            }

            // Withdrawal wins: a preflight from the old allocation must wait,
            // then fail even when the same warehouse is selected again.
            $oldRevision = $fence::revision($second);
            DB::beginTransaction();
            try {
                $reset->reset($second, $reset::token($second, $second->fulfillmentAllocation), $actor);
                $assertPeerBlocked(fn () => DB::transaction(fn () => $fence::lock($second->id, $oldRevision, $factory->id)));
                DB::commit();
            } catch (\Throwable $e) {
                DB::rollBack();
                throw $e;
            }
            $this->assertSame('pending_allocation', $second->fresh()->workflow_status);
            app(FulfillmentAllocationSubmissionService::class)->submitManual($second->fresh(), [
                ['order_item_id' => $second->items()->firstOrFail()->id, 'source_code' => 'FACTORY'],
            ], 'Synthetic race reallocation', $actor, true, $second->fresh()->workflow_revision);
            try {
                DB::transaction(fn () => $fence::lock($second->id, $oldRevision, $factory->id));
                $this->fail('Old dispatch preflight survived the same-warehouse reallocation');
            } catch (HttpException $e) {
                $this->assertSame(409, $e->getStatusCode());
            }
            $this->assertDatabaseMissing('shipout_dispatch_attempts', ['order_id' => $second->id]);
            DB::transaction(fn () => $fence::lock($second->id, $fence::revision($second->fresh()), $factory->id));
        } finally {
            DB::setDefaultConnection($primary);
            DB::purge($peer);
        }
    }

    public function test_us_ny_timestamp_and_real_manual_allocation_across_mysql_session_zones(): void
    {
        config(['xlwms.us_ny_inventory_physical_apply_enabled' => true]);
        $ny = Warehouse::where('code', 'US-NY')->firstOrFail();
        $product = Product::create([
            'sku' => 'NY-HOTFIX-CANONICAL', 'name' => 'NY stock fixture', 'is_active' => true,
            'product_type' => 'simple', 'source_type' => 'manual',
        ]);
        ProductWarehouseSku::create([
            'product_id' => $product->id, 'warehouse_id' => $ny->id, 'sku' => 'NY-HOTFIX-PHYSICAL',
            'is_active' => true, 'verified_at' => now(),
        ]);
        $clock = UsNyStockClock::class;
        $original = DB::scalar('SELECT @@session.time_zone');
        DB::statement("SET time_zone = '-08:00'");
        try {
            // Reproduce the original corrupt TIMESTAMP: UTC wall time written in a -08 session.
            $stock = WarehouseInventory::create([
                'warehouse_id' => $ny->id, 'product_id' => $product->id,
                'quantity_on_hand' => 25, 'quantity_reserved' => 0, 'provider_available_quantity' => 25,
                'provider_stock_synced_at' => now(),
            ]);
            $this->assertFalse($clock::fresh($clock::withEpoch($stock->newQuery())->findOrFail($stock->id)));
            $snapshot = $clock::utc(function () use ($ny, $product) {
                $s = XlwmsInventorySnapshot::create([
                    'warehouse_id' => $ny->id, 'wh_code' => 'US01', 'checksum' => str_repeat('b', 64),
                    'status' => 'blocked', 'fetched_at' => now(), 'provider_sku_count' => 1,
                    'mapped_sku_count' => 1, 'unmatched_sku_count' => 0, 'blocked_sku_count' => 0,
                    'summary' => ['v2' => true],
                ]);
                $s->rows()->create(['provider_sku' => 'NY-HOTFIX-PHYSICAL', 'product_id' => $product->id,
                    'resolution_status' => 'matched', 'oms_total' => 25, 'oms_available' => 25, 'oms_locked' => 0]);

                return $s;
            });
            $service = app(UsNyPhysicalStockSyncService::class);
            $service->reconcileSnapshot($snapshot->id, true);
            $this->assertSame('-08:00', DB::scalar('SELECT @@session.time_zone'));
            $projection = app(InventoryAvailabilityProjection::class);
            $this->assertSame(25, $projection->forRows(collect([$stock->fresh()]))[$stock->id]);
            $user = User::factory()->create(['is_active' => true]);
            $order = Order::create([
                'internal_order_number' => 'NY-HOTFIX-ORDER', 'erp_order_id' => 'K26112899-007',
                'source_type' => 'manual', 'order_kind' => 'customer', 'order_date' => now()->toDateString(),
                'order_status' => 'pending_shipment', 'currency' => 'USD',
            ]);
            $order->address()->create(['recipient_name' => 'Synthetic NY', 'phone' => '10000000000',
                'country' => 'US', 'province_state' => 'NY', 'city' => 'New York', 'address_line_1' => '123 Test Ave', 'postal_code' => '10001']);
            $item = $order->items()->create(['product_id' => $product->id, 'sku' => $product->sku,
                'product_summary' => $product->name, 'quantity' => 1, 'unit_price' => '19.99', 'line_revenue' => '19.99']);
            // The actual saveDraft path changes the MySQL session to UTC.
            app(FulfillmentAllocationSubmissionService::class)->submitManual(
                $order, [['order_item_id' => $item->id, 'source_code' => 'US-NY']], null, $user, true);
            $this->assertSame('+00:00', DB::scalar('SELECT @@session.time_zone'));
            $this->assertSame('pending_review', $order->fresh()->workflow_status);
            $this->assertSame(0, $stock->fresh()->quantity_reserved);
            $this->assertSame(25, $projection->forRows(collect([$stock->fresh()]))[$stock->id]);
            $this->assertSame([], app(UsNyAllocationReservation::class)->dispatchBlockers($order->fresh()));
            DB::statement("SET time_zone = '-08:00'");
            $service->reconcileSnapshot($snapshot->id, true);
            $this->assertSame(25, $projection->forRows(collect([$stock->fresh()]))[$stock->id]);
            $this->assertSame(0, $stock->fresh()->quantity_reserved);
            foreach ([now()->subHours(3), now()->addHours(8), null] as $timestamp) {
                $clock::utc(fn () => $stock->fresh()->forceFill(['provider_stock_synced_at' => $timestamp])->save());
                $this->assertSame(25, $projection->forRowsDetailed(collect([$stock->fresh()]))[$stock->id]);
                $this->assertSame([], app(UsNyAllocationReservation::class)->dispatchBlockers($order->fresh()));
            }
            $stock->fresh()->forceFill(['provider_stock_state' => 'read_failed'])->save();
            $this->assertSame(25, $projection->forRowsDetailed(collect([$stock->fresh()]))[$stock->id]);
            $stock->fresh()->forceFill(['provider_stock_state' => 'identity_invalidated'])->save();
            $this->assertNull($projection->forRowsDetailed(collect([$stock->fresh()]))[$stock->id]);
            $this->assertSame([], app(UsNyAllocationReservation::class)->dispatchBlockers($order->fresh()));
        } finally {
            DB::statement('SET time_zone = ?', [$original]);
        }
    }

    public function test_v2_kol_daily_counter_migration_and_allocation_on_mysql_8(): void
    {
        $this->assertTrue(Schema::hasTable('kol_daily_order_sequences'));
        $this->travelTo(Carbon::parse('2026-09-28 23:59:59', 'Asia/Shanghai'));
        $service = app(OrderIdentityService::class);
        $this->assertSame('K26092801-007', $service->allocateKol());
        $this->assertSame('K26092802-007', $service->allocateKol());
        $this->assertSame(2, (int) DB::table('kol_daily_order_sequences')->where('creation_date', '2026-09-28')->value('last_number'));
        $this->travelTo(Carbon::parse('2026-09-29 00:00:00', 'Asia/Shanghai'));
        $this->assertSame('K26092901-007', $service->allocateKol());
    }

    public function test_manual_backup_exports_real_mysql_schema_and_synthetic_data(): void
    {
        $directory = storage_path('framework/testing/mysql-backup-'.bin2hex(random_bytes(8)));
        config(['backup.local.directory' => $directory]);
        DB::statement('CREATE TABLE backup_uat_marker (id INT PRIMARY KEY, label VARCHAR(100))');
        DB::table('backup_uat_marker')->insert(['id' => 1, 'label' => 'synthetic-backup-marker']);
        try {
            $result = app(LocalDatabaseBackupService::class)->create();
            $bytes = stream_get_contents($result['stream']);
            fclose($result['stream']);
            $this->assertSame($result['sha256'], hash('sha256', $bytes));
            $sql = gzdecode($bytes);
            $this->assertIsString($sql);
            $this->assertStringContainsString('CREATE TABLE `backup_uat_marker`', $sql);
            $this->assertStringContainsString('synthetic-backup-marker', $sql);
            $this->assertStringContainsString('CREATE TABLE `orders`', $sql);
        } finally {
            File::deleteDirectory($directory);
        }
    }

    public function test_all_migrations_and_confirmed_loss_scope_execute_on_mysql_8(): void
    {
        $this->assertTrue(Schema::hasTable('orders'));
        $this->assertTrue(Schema::hasTable('order_financials'));
        $this->assertTrue(Schema::hasTable('order_cost_entries'));
        $this->assertTrue(Schema::hasTable('product_shipping_weight_standard_candidates'));

        $count = app(ConfirmedLossProjection::class)
            ->applyConfirmedLossScope(Order::query())
            ->count();

        $this->assertSame(0, $count);
    }
}
