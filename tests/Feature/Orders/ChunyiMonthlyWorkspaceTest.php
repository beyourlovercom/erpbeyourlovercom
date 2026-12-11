<?php

namespace Tests\Feature\Orders;

use App\Models\Role;
use App\Models\User;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Orders\Infrastructure\Models\OrderCollaborationPartner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

final class ChunyiMonthlyWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    private function user(array $keys): User
    {
        $role = Role::create(['key' => 'cy-test-'.uniqid(), 'label' => 'CY test']);
        foreach ($keys as $key) {
            $role->permissions()->firstOrCreate(['key' => $key], ['label' => $key]);
        }
        $u = User::factory()->create(['is_active' => true]);
        $u->roles()->attach($role);

        return $u->fresh();
    }

    private function fixture(int $partner, string $suffix, string $date, ?string $actual = null): Order
    {
        $o = Order::create(['internal_order_number' => 'CY-FIX-'.$suffix, 'erp_order_id' => 'FIX-'.$suffix, 'external_order_number' => '10376936035852'.$suffix, 'order_kind' => 'customer', 'source_type' => 'collaboration', 'collaboration_partner_id' => $partner, 'order_date' => '2026-11-25', 'order_status' => 'shipped', 'currency' => 'USD']);
        $o->items()->create(['sku' => 'FIXTURE-SKU', 'product_summary' => 'Fixture', 'quantity' => 1, 'unit_price' => '28.00', 'line_revenue' => '28.00']);
        $w = Warehouse::where('code', 'US-LA')->firstOrFail();
        $s = $o->shipment()->create(['warehouse_id' => $w->id, 'shipment_status' => 'shipped', 'carrier' => 'USPS', 'tracking_number' => 'FIX-TRACK-'.$suffix, 'shipped_at' => $date]);
        if ($actual !== null) {
            $s->billingEvidence()->create(['actual_cost' => $actual, 'currency' => 'USD', 'data_source' => 'warehouse_bill_bridge:test', 'billed_at' => now()]);
        }

        return $o;
    }

    public function test_fixed_partner_and_monthly_draft_export(): void
    {
        $this->withoutVite();
        $cy = OrderCollaborationPartner::where('code', 'CHUNYI')->firstOrFail();
        $aj = OrderCollaborationPartner::where('code', 'AMAZON_JENNY')->firstOrFail();
        $this->fixture($cy->id, '001', '2026-11-27 08:00:00', '9.52');
        $this->fixture($cy->id, '002', '2026-11-30 22:00:00');
        $this->fixture($cy->id, '003', '2026-12-01 01:00:00', '11.00');
        $this->fixture($aj->id, '004', '2026-11-27 08:00:00', '8.00');
        $ops = $this->user(['orders.view']);
        $finance = $this->user(['orders.view', 'accounting.view']);
        $this->actingAs($ops)->get('/orders/collaboration/cy')->assertRedirect('/orders/collaboration/cy/order');
        $this->get('/orders/collaboration/cy/order?partner_id='.$aj->id)->assertOk()->assertInertia(fn (Assert $p) => $p->component('Orders/Index')->where('fixedCollaborationPartner', 'CHUNYI')->where('filters.partner_id', (string) $cy->id)->where('orders.total', 3));
        $this->get('/orders/collaboration/cy/accounting?month=2026-11')->assertForbidden();
        $this->get('/orders/collaboration/cy/accounting/export?month=2026-11')->assertForbidden();
        $this->actingAs($finance)->get('/orders/collaboration/cy/accounting?month=2026-11&partner_id='.$aj->id)->assertOk()->assertInertia(fn (Assert $p) => $p->component('Orders/ChunyiAccounting')->where('report.totals.orders', 2)->where('report.totals.goods_cents', 5600)->where('report.totals.actual_cents', 952)->where('report.totals.estimate_cents', 1200)->where('report.totals.total_cents', 7952)->where('report.totals.confirmed_count', 1)->where('report.totals.estimated_count', 1));
        $this->get('/orders/collaboration/cy/accounting?month=2026-11&timezone=Asia%2FShanghai')->assertOk()->assertInertia(fn (Assert $p) => $p->where('report.totals.orders', 1));
        $file = $this->get('/orders/collaboration/cy/accounting/export?month=2026-11')->assertOk()->assertDownload('CY-2026-11-settlement-review.xlsx');
        $path = tempnam(sys_get_temp_dir(), 'cy-export-');
        try {
            file_put_contents($path, $file->streamedContent());
            $book = IOFactory::createReader('Xlsx')->load($path);
            $this->assertSame(['跨部门结算单', '财务订单明细', '物流费用', '待核对'], $book->getSheetNames());
            $this->assertSame(3, $book->getSheetByName('财务订单明细')->getHighestDataRow());
            $this->assertSame('10376936035852001', $book->getSheetByName('财务订单明细')->getCell('B2')->getValue());
            $this->assertSame('s', $book->getSheetByName('财务订单明细')->getCell('B2')->getDataType());
            $book->disconnectWorksheets();
        } finally {
            unlink($path);
        }
        $this->assertDatabaseCount('orders',4);
        $this->assertDatabaseCount('b2b_wallet_entries',0);
    }
}
