<?php

namespace Tests\Feature\Logistics;

use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Logistics\Application\OverseaFiles\WarehouseOrderReference;
use App\Modules\Orders\Infrastructure\Models\Order;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class WarehouseReferenceV2Test extends TestCase
{
    use RefreshDatabase;

    private function order(string $reference, string $warehouse = 'US-LA', string $carrier = 'USPS'): Order
    {
        $w = Warehouse::query()->firstOrCreate(['code' => $warehouse], [
            'slug' => strtolower($warehouse), 'name' => $warehouse, 'type' => 'warehouse', 'is_active' => true, 'priority' => 10,
        ]);
        $o = Order::query()->create([
            'internal_order_number' => 'SYN-'.uniqid(), 'erp_order_id' => $reference,
            'source_type' => 'manual_other', 'order_kind' => 'customer', 'order_date' => '2026-12-26', 'order_status' => 'pending_shipment',
        ]);
        $o->shipment()->create(['warehouse_id' => $w->id, 'shipment_status' => 'pending', 'carrier' => $carrier]);

        return $o;
    }

    public function test_arbitrary_provider_safe_reference_and_incompatible_reference_have_durable_identity(): void
    {
        Http::preventStrayRequests();
        $ref = app(WarehouseOrderReference::class);
        $manual = $this->order('CUSTOM-2026-X');
        $unsafe = $this->order('Manual / 中国 #42');
        $this->assertSame('CUSTOM-2026-X', $ref->warehouse($manual));
        $this->assertSame('BYL-ERP-'.$unsafe->id, $ref->warehouse($unsafe));
        $this->assertDatabaseCount('warehouse_order_references', 0);
        $saved = $ref->reserveWarehouse($unsafe);
        $unsafe->update(['erp_order_id' => 'EDITED-ORDER']);
        $this->assertSame($saved, $ref->warehouse($unsafe->fresh()));
        $this->assertSame($saved, $ref->reserveWarehouse($unsafe->fresh()));
        $this->assertDatabaseCount('warehouse_order_references', 1);
        Http::assertNothingSent();
    }

    public function test_legacy_collision_is_isolated_and_provider_scope_independent(): void
    {
        $ref = app(WarehouseOrderReference::class);
        $one = $this->order('Store1-1225-c12345');
        $two = $this->order('Store2-1225-c12345');
        $other = $this->order('Store3-1225-c12345', 'US-NY');
        $a = $ref->reserveWarehouse($one);
        $b = $ref->reserveWarehouse($two);
        $this->assertSame('BYL-ERP-'.$one->id, $a);
        $this->assertSame('BYL-ERP-'.$two->id, $b);
        $this->assertSame('C12345-007', $ref->reserveWarehouse($other));
        $this->assertDatabaseCount('warehouse_order_references', 3);
    }

    public function test_historical_receipt_wins_and_other_order_cannot_take_same_reference(): void
    {
        $ref = app(WarehouseOrderReference::class);
        $owner = $this->order('EDITED-ID');
        DB::table('shipout_dispatch_attempts')->insert([
            'order_id' => $owner->id, 'order_no' => 'OLD-PROVIDER-REF', 'provider_warehouse_id' => 'synthetic',
            'payload_hash' => str_repeat('a', 64), 'status' => 'uncertain', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertSame('OLD-PROVIDER-REF', $ref->warehouse($owner));
        $this->assertSame('OLD-PROVIDER-REF', $ref->reserveWarehouse($owner));
        $other = $this->order('old-provider-ref');
        $this->expectException(DomainException::class);
        $ref->reserveWarehouse($other);
    }

    public function test_speeda_and_canada_provider_specific_wire_constraints_do_not_restrict_business_order_id(): void
    {
        $ref = app(WarehouseOrderReference::class);
        $speeda = $this->order('A_B / C', 'FACTORY', '4PX');
        $canada = $this->order(str_repeat('X', 51), 'CA', 'Canada Post');
        $this->assertSame('BYL-ERP-'.$speeda->id, $ref->reserveWarehouse($speeda));
        $this->assertSame('BYL-ERP-'.$canada->id, $ref->reserveCanada($canada));
        $this->assertDatabaseCount('warehouse_order_references', 2);
    }

    public function test_unknown_old_us_sm_export_requires_reconciliation_instead_of_new_reference(): void
    {
        $ref = app(WarehouseOrderReference::class);
        $o = $this->order('C42914-007', 'US-SM');
        DB::table('audit_records')->insert([
            'action' => 'order.dispatch_export_result', 'entity_type' => Order::class, 'entity_id' => (string) $o->id,
            'after' => json_encode(['outcome' => 'generated', 'route' => 'logistics.xlwms.manual.export']),
            'created_at' => now(),
        ]);
        $this->assertDatabaseCount('warehouse_order_references', 0);
        $this->expectException(DomainException::class);
        $ref->reserveWarehouse($o);
    }

    public function test_old_export_without_receipt_cannot_gain_fallback_reference_on_edited_id(): void
    {
        $ref = app(WarehouseOrderReference::class);
        $o = $this->order('MANUAL / EDITED', 'US-LA');
        DB::table('audit_records')->insert([
            'action' => 'order.dispatch_export_result', 'entity_type' => Order::class, 'entity_id' => (string) $o->id,
            'after' => json_encode(['outcome' => 'generated', 'route' => 'logistics.oversea.export']),
            'created_at' => now(),
        ]);
        try {
            $ref->reserveWarehouse($o);
            $this->fail('Prior export must block a new unproven reference');
        } catch (DomainException) {
            $this->assertDatabaseCount('warehouse_order_references', 0);
        }
    }

    public function test_scope_unique_constraint_rejects_second_claim_and_migration_refuses_populated_rollback(): void
    {
        $one = $this->order('FIRST');
        $two = $this->order('SECOND');
        $ref = app(WarehouseOrderReference::class);
        $ref->reserveWarehouse($one);
        $row = (array) DB::table('warehouse_order_references')->where('order_id', $one->id)->first();
        unset($row['id']);
        $row['order_id'] = $two->id;
        // The independent database unique value, not a best effort application check.
        $this->assertSame(0, DB::table('warehouse_order_references')->insertOrIgnore($row));
        $this->assertDatabaseCount('warehouse_order_references', 1);
        $migration = require database_path('migrations/2026_12_26_032900_create_warehouse_order_references.php');
        $this->expectException(\RuntimeException::class);
        $migration->down();
    }

    public function test_stale_preview_does_not_reserve_or_submit(): void
    {
        $ref = app(WarehouseOrderReference::class);
        $o = $this->order('ORIGINAL');
        try {
            $ref->reserveWarehouse($o, 'STALE');
            $this->fail('Expected stale reference rejection');
        } catch (DomainException) {
            $this->assertDatabaseCount('warehouse_order_references', 0);
        }
    }
}
