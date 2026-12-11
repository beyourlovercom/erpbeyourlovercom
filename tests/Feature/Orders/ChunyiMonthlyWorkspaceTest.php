<?php

namespace Tests\Feature\Orders;

use App\Models\Role;
use App\Models\User;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Orders\Infrastructure\Models\OrderCollaborationPartner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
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
            $this->assertSame(['2026年007-春意跨部门结算单', '11月财务订单明细', '仓库发货明细'], $book->getSheetNames());
            $this->assertSame(4, $book->getSheetByName('11月财务订单明细')->getHighestDataRow());
            $this->assertSame('10376936035852001', $book->getSheetByName('11月财务订单明细')->getCell('D2')->getValue());
            $this->assertSame('s', $book->getSheetByName('11月财务订单明细')->getCell('D2')->getDataType());
            $this->assertSame(79.52, round((float) $book->getSheet(0)->getCell('G27')->getCalculatedValue(), 2));
            $this->assertSame('=ROUND(E2*R2,2)', $book->getSheet(1)->getCell('U2')->getValue());
            $book->disconnectWorksheets();
        } finally {
            unlink($path);
        }
        $this->get('/orders/collaboration/cy/accounting?month=2026-11&estimate=1')->assertOk()->assertInertia(fn (Assert $p) => $p->where('report.totals.estimate_cents', 1200));
        $this->assertDatabaseCount('orders', 4);
        $this->assertDatabaseCount('b2b_wallet_entries', 0);
    }

    public function test_archive_original_hash_and_duplicate_guard(): void
    {
        $this->withoutVite();
        Storage::fake('local');
        $cy = OrderCollaborationPartner::where('code', 'CHUNYI')->firstOrFail();
        $o = $this->fixture($cy->id, '005', '2026-11-27 08:00:00', '9.52');
        $reader = $this->user(['orders.view', 'accounting.view']);
        $admin = $this->user(['orders.view', 'accounting.view', 'analysis.view']);
        $path = tempnam(sys_get_temp_dir(), 'cy-historical-');
        $book = new Spreadsheet;
        $book->getActiveSheet()->setTitle('2026年007-春意跨部门结算单');
        $s = $book->createSheet()->setTitle('10月财务订单明细');
        $s->fromArray(['ds', 'sku', '订单号', '数量', '发货日期', '发货仓', '运单编码', '货本单价', '尾程运费', '暂估尾程运费', '操作费', '合计应收']);
        $s->setCellValue('B2', 'FIXTURE-SKU');
        $s->setCellValueExplicit('C2', $o->external_order_number, DataType::TYPE_STRING);
        $s->setCellValue('D2', 1);
        $s->setCellValueExplicit('G2', 'FIX-TRACK-005', DataType::TYPE_STRING);
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();
        $bytes = file_get_contents($path);
        $hash = hash('sha256', $bytes);
        try {
            $upload = fn () => new UploadedFile($path, 'CY-historical.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
            $base = '/orders/collaboration/cy/accounting';
            $this->actingAs($reader)->post($base.'/archives', ['month' => '2026-10', 'file' => $upload(), 'confirmed' => '1'], ['Accept' => 'application/json'])->assertForbidden();
            $first = $this->actingAs($admin)->post($base.'/archives', ['month' => '2026-10', 'file' => $upload(), 'confirmed' => '1'], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('row_count', 1)->assertJsonPath('duplicate', false)->json('id');
            $this->post($base.'/archives', ['month' => '2026-10', 'file' => $upload(), 'confirmed' => '1'], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('duplicate', true);
            $this->post($base.'/archives', ['month' => '2026-09', 'file' => $upload(), 'confirmed' => '1'], ['Accept' => 'application/json'])->assertStatus(409);
            $this->get($base.'/archives/'.$first)->assertOk()->assertDownload('CY-historical.xlsx');
            $this->assertSame($bytes, Storage::disk('local')->get('chunyi-bill-archives/'.$hash.'.xlsx'));
            $this->postJson($base.'/operation-fee/'.$o->id, ['amount' => '2.00', 'reason' => 'Multi item fee', 'confirmed' => true])->assertStatus(409);
            $this->get($base.'?month=2026-11')->assertOk()->assertInertia(fn (Assert $p) => $p->where('report.totals.orders', 0)->where('report.totals.review_count', 1)->where('report.totals.total_cents', 0));
            $this->assertDatabaseCount('chunyi_bill_archives', 1);
            $this->assertDatabaseCount('chunyi_bill_archive_rows', 1);
            $this->assertDatabaseCount('orders', 1);
            $this->assertDatabaseCount('b2b_wallet_entries', 0);
        } finally {
            unlink($path);
        }
    }

    public function test_operation_revision_is_separate_and_auditable(): void
    {
        $this->withoutVite();
        $cy = OrderCollaborationPartner::where('code', 'CHUNYI')->firstOrFail();
        $aj = OrderCollaborationPartner::where('code', 'AMAZON_JENNY')->firstOrFail();
        $o = $this->fixture($cy->id, '007', '2026-11-27 08:00:00', '9.52');
        $other = $this->fixture($aj->id, '008', '2026-11-27 08:00:00', '9.52');
        $o->items()->update(['quantity' => 2, 'line_revenue' => '56.00']);
        $base = '/orders/collaboration/cy/accounting';
        $body = ['amount' => '2.00', 'reason' => 'Confirmed two item handling', 'confirmed' => true];
        $this->actingAs($this->user(['orders.view', 'accounting.view']))->postJson($base.'/operation-fee/'.$o->id, $body)->assertForbidden();
        $this->actingAs($this->user(['orders.view', 'accounting.view', 'analysis.view']))->postJson($base.'/operation-fee/'.$other->id, $body)->assertNotFound();
        $id = $this->postJson($base.'/operation-fee/'.$o->id, $body)->assertCreated()->json('id');
        $this->postJson($base.'/operation-fee/'.$o->id, $body)->assertOk()->assertJsonPath('id', $id);
        $this->get($base.'?month=2026-11')->assertOk()->assertInertia(fn (Assert $p) => $p->where('report.totals.goods_cents',5600)->where('report.totals.operation_cents',200)->where('report.totals.total_cents',6752)->where('report.totals.multi_item_count',0));
        $this->assertDatabaseCount('chunyi_operation_fee_revisions',1);
        $this->assertDatabaseCount('b2b_wallet_entries',0);
    }
}
