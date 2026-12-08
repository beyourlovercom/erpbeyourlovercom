<?php

namespace Tests\Feature\Logistics;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Modules\Finance\Application\FxReferenceSettingsService;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Logistics\Application\Domestic\DomesticPendingBatchExporter;
use App\Modules\Logistics\Application\Domestic\DomesticTrackingReturnReader;
use App\Modules\Logistics\Application\Domestic\DomesticTrackingReturnService;
use App\Modules\Logistics\Application\Domestic\SpeedaOutboundExporter;
use App\Modules\Logistics\Experience\Controllers\DomesticLogisticsController;
use App\Modules\Orders\Application\OrderKind;
use App\Modules\Orders\Application\OrderSourceType;
use App\Modules\Orders\Application\OrderStatus;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Sync\Application\Contracts\WooCommerceTrackingGateway;
use App\Modules\Sync\Application\ManualSyncStatus;
use App\Modules\Sync\Infrastructure\EloquentSyncOrchestrationRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

final class DomesticLogisticsProductionClosureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_domestic_workspace_is_formal_and_obsolete_pending_workspace_is_retired(): void
    {
        $formal = collect(config('erp_shell_navigation'))->firstWhere('key', 'logistics');
        self::assertSame(
            ['待分仓', '国内发货', '海外仓发货', 'Tingon发货', '已发待单号', '运输中', '异常订单', '物流商', '运费测算', '备货'],
            collect($formal['children'])->pluck('label')->all(),
        );
        self::assertSame(
            ['/logistics/wait-stock', '/logistics/china', '/logistics/oversea', '/logistics/tingon', '/logistics/awaiting-tracking', '/logistics/in-transit', '/logistics/exceptions', '/logistics/carriers', '/logistics/rates', '/logistics/restock'],
            collect($formal['children'])->pluck('path')->all(),
        );
        self::assertNotContains('/logistics/pending', collect($formal['children'])->pluck('path')->all());
        self::assertNotContains('/logistics/pending', collect(config('erp_navigation.logistics.children'))->pluck('path')->all());

        $domestic = app('router')->getRoutes()->getByName('logistics.china');
        self::assertSame(DomesticLogisticsController::class.'@index', $domestic?->getActionName());

        $user = $this->logisticsViewer();
        $this->actingAs($user)->get('/logistics')->assertRedirect('/logistics/wait-stock');
        $this->actingAs($user)->get('/logistics/pending')->assertRedirect('/logistics/wait-stock');
        $this->actingAs($user)->get('/logistics/wait-stock')->assertInertia(fn ($page) => $page->component('Logistics/FulfillmentAllocation'));
    }

    public function test_domestic_grid_reads_order_recipient_customs_id_and_preserves_empty_values(): void
    {
        $order = $this->domesticOrder('007-TAX-FIXTURE', '4PX', false, '13800138011', 1);
        $order->address()->update(['country' => 'BR']);
        $order->address->update(['recipient_customs_id' => '001-SYNTHETIC-TAX']);
        $this->actingAs($this->logisticsViewer())
            ->get('/logistics/china?view=review')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('rows.data.0.recipient_customs_id', '001-SYNTHETIC-TAX'));
        $order->address->update(['recipient_customs_id' => null]);
        $this->get('/logistics/china?view=review&global_grid=0')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('rows.data.0.recipient_customs_id', null));
    }

    public function test_r4_l1_domestic_grid_uses_real_backend_search_and_bounded_pagination(): void
    {
        $order = $this->domesticOrder('007-GRID-L1-ANCHOR', '4PX', false, '13800138011', 2);
        $viewer = $this->logisticsViewer();

        // Owner-approved rollout contract: domestic opens in Global Grid by default,
        // with an explicit legacy escape hatch for any authorized logistics viewer.
        $this->actingAs($viewer)
            ->get('/logistics/china?view=review')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Logistics/Domestic/Index')
                ->where('globalGridPilotAvailable', true)
                ->where('globalGridPilotEnabled', true)
                ->where('rows.per_page', 50)
                ->where('rows.total', 1));

        // Untested carrier/dispatch views keep the original native table.
        // R4 second independent release: stockout retains its only authorized
        // per-row action, approved for the common pinned-right Grid.
        $this->actingAs($viewer)
            ->get('/logistics/china?view=stockout')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('globalGridPilotAvailable', true)
                ->where('globalGridPilotEnabled', true)
                ->where('view', 'stockout'));

        $this->actingAs($viewer)
            ->get('/logistics/china?view=stockout&global_grid=0')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('globalGridPilotEnabled', false)
                ->where('view', 'stockout'));

        $this->actingAs($viewer)
            ->get('/logistics/china?view=pending')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('globalGridPilotEnabled', true)
                ->where('view', 'pending'));

        $this->actingAs($viewer)
            ->get('/logistics/china?view=pending&global_grid=0')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('globalGridPilotEnabled', false)
                ->where('view', 'pending'));

        // R4-4 is the fourth independently approved Global Grid view.
        $this->actingAs($viewer)
            ->get('/logistics/china?view=today')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('globalGridPilotEnabled', true)
                ->where('view', 'today'));

        $this->actingAs($viewer)
            ->get('/logistics/china?view=today&global_grid=0')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('globalGridPilotEnabled', false)
                ->where('view', 'today'));

        $this->actingAs($viewer)
            ->get('/logistics/china?view=review&global_grid=1&per_page=20&search=007-GRID-L1-ANCHOR')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Logistics/Domestic/Index')
                ->where('globalGridPilotEnabled', true)
                ->where('view', 'review')
                ->where('rows.per_page', 20)
                ->where('rows.total', 1)
                ->where('rows.data.0.erp_order_id', '007-GRID-L1-ANCHOR')
                ->missing('rows.data.0.provider_reference'));

        $this->actingAs($viewer)
            ->get('/logistics/china?view=review&search='.urlencode($order->external_order_number))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('rows.total', 0));

        $this->actingAs($viewer)
            ->get('/logistics/china?view=review&search=Closure%20Recipient')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('rows.total', 1));

        $this->actingAs($viewer)
            ->get('/logistics/china?view=review&global_grid=1&per_page=9999&search=R4-L1-NOT-FOUND')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('rows.per_page', 50)
                ->where('rows.total', 0));

        $this->actingAs($viewer)
            ->get('/logistics/china?view=review&global_grid=0&per_page=20&search=R4-L1-NOT-FOUND')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('globalGridPilotEnabled', false)
                ->where('rows.per_page', 50)
                ->where('rows.total', 1));
    }

    public function test_all_domestic_orders_replaces_provider_history_with_authoritative_second_row_filters(): void
    {
        $this->withoutVite();
        config()->set('inertia.testing.ensure_pages_exist', false);
        $speeda = $this->domesticOrder('007-ALL-SPEEDA', '4PX', true, '13800138001', 1);
        $weship = $this->domesticOrder('007-ALL-WESHIP', 'Weship', true, '13800138002', 1);
        $other = $this->domesticOrder('007-ALL-OTHER', 'Deppon', false, '13800138003', 1);
        $weship->shipment->update(['shipment_status' => 'shipped', 'tracking_number' => 'WESHIP-ALL-01', 'shipped_at' => now()]);
        $viewer = $this->logisticsViewer();

        $this->actingAs($viewer)->get('/logistics/china?view=all&global_grid=1&per_page=20')
            ->assertOk()->assertInertia(fn ($page) => $page
            ->where('view', 'all')->where('rows.total', 3)
            ->where('globalGridPilotEnabled', true)->where('rows.per_page', 20)
            ->where('viewCounts.all', 3)->missing('viewCounts.4px')->missing('viewCounts.weship'));

        foreach (['4px' => $speeda->id, 'weship' => $weship->id, 'deppon' => $other->id] as $carrier => $id) {
            $this->actingAs($viewer)->get('/logistics/china?view=all&global_grid=1&filter_carrier='.$carrier)
                ->assertOk()->assertInertia(fn ($page) => $page
                ->where('rows.total', 1)->where('rows.data.0.order_id', $id)
                ->where('gridFilters.carrier', $carrier));
        }
        $this->actingAs($viewer)->get('/logistics/china?view=all&global_grid=1&filter_shipment_status=shipped')
            ->assertOk()->assertInertia(fn ($page) => $page
            ->where('rows.total', 1)->where('rows.data.0.order_id', $weship->id));
        $this->actingAs($viewer)->get('/logistics/china?view=all&global_grid=1&filter_review=pending')
            ->assertOk()->assertInertia(fn ($page) => $page
            ->where('rows.total', 1)->where('rows.data.0.order_id', $other->id));
        $this->actingAs($viewer)->get('/logistics/china?view=all&global_grid=1&filter_tracking=WESHIP-ALL')
            ->assertOk()->assertInertia(fn ($page) => $page
            ->where('rows.total', 1)->where('rows.data.0.order_id', $weship->id));
        $this->actingAs($viewer)->get('/logistics/china?view=all&global_grid=1&filter_shipment_status=DROP_TABLE')
            ->assertOk()->assertInertia(fn ($page) => $page->where('rows.total', 0));

        // Legacy provider URLs are retired rather than rendering a second page.
        foreach (['4px', 'weship'] as $legacy) {
            $response = $this->actingAs($viewer)->get('/logistics/china?view='.$legacy.'&global_grid=1');
            $response->assertRedirect();
            self::assertStringContainsString('view=all', (string) $response->headers->get('Location'));
            self::assertStringContainsString('filter_carrier='.$legacy, (string) $response->headers->get('Location'));
        }
    }

    public function test_domestic_daily_views_render_rows_with_enum_manual_sync_status(): void
    {
        $this->withoutVite();
        config()->set('inertia.testing.ensure_pages_exist', false);
        $speeda = $this->domesticOrder('007-1029-C-ENUM-4PX', '4PX', true, '13800138001', 1);
        $weship = $this->domesticOrder('007-1029-C-ENUM-WE', 'Weship', true, '13800138002', 1);
        $speeda->manualSync()->create(['website_sync_status' => ManualSyncStatus::Completed]);
        $weship->manualSync()->create(['website_sync_status' => ManualSyncStatus::Pending]);
        $viewer = $this->logisticsViewer();

        foreach (['today-4px' => 1, 'today-weship' => 1, 'today' => 2] as $view => $expected) {
            $this->actingAs($viewer)->get('/logistics/china?view='.$view)
                ->assertOk()->assertInertia(fn ($page) => $page
                ->component('Logistics/Domestic/Index')
                ->where('view', $view)
                ->where('rows.total', $expected));
        }
    }

    public function test_speeda_export_uses_real_27_column_contract_and_blocks_missing_phone(): void
    {
        $order = $this->domesticOrder('007-0923-c50001', '4PX', reviewed: true, phone: '13800138000', quantity: 2);
        $this->attachBarcode($order);
        $bytes = app(SpeedaOutboundExporter::class)->export(collect([$order->fresh()]));
        $path = tempnam(sys_get_temp_dir(), 'speeda-test-');
        file_put_contents($path, $bytes);

        try {
            $book = IOFactory::load($path);
            $sheet = $book->getSheetByName('标准上传格式');
            self::assertNotNull($sheet);
            self::assertSame('客户单号', $sheet->getCell('A1')->getValue());
            self::assertSame('发件人税号', $sheet->getCell('X1')->getValue());
            self::assertSame('C50001-007', $sheet->getCell('A2')->getValue());
            self::assertSame('', (string) $sheet->getCell('C2')->getValue());
            self::assertSame('Germany', $sheet->getCell('D2')->getValue());
            self::assertSame('Closure Recipient', $sheet->getCell('E2')->getValue());
            self::assertSame('13800138000', $sheet->getCell('I2')->getValue());
            self::assertSame('buyer@example.test', $sheet->getCell('J2')->getValue());
            self::assertSame('01219', $sheet->getCell('K2')->getValue());
            self::assertSame('0.5', (string) $sheet->getCell('L2')->getValue(), 'non-green fixed template field must be preserved');
            self::assertSame('', (string) $sheet->getCell('M2')->getValue());
            self::assertSame('', (string) $sheet->getCell('N2')->getValue());
            self::assertSame('hand held massager', $sheet->getCell('O2')->getValue(), 'non-green fixed template field must be preserved');
            self::assertSame('', (string) $sheet->getCell('P2')->getValue());
            self::assertSame(2, (int) $sheet->getCell('Q2')->getValue());
            self::assertSame('', (string) $sheet->getCell('W2')->getValue());
            self::assertSame('', (string) $sheet->getCell('X2')->getValue());
            self::assertSame('商家产品识别码', $sheet->getCell('Y1')->getValue());
            self::assertSame('制造商产品识别码', $sheet->getCell('Z1')->getValue());
            self::assertSame('国际标准商品编码', $sheet->getCell('AA1')->getValue());
            self::assertSame('TEST-SKU', $sheet->getCell('Y2')->getValue());
            self::assertSame('0697729139053', $sheet->getCell('Z2')->getValue());
            self::assertSame('', (string) $sheet->getCell('AA2')->getValue());
            self::assertSame(27, Coordinate::columnIndexFromString($sheet->getHighestDataColumn()));
            self::assertSame(2, $sheet->getHighestDataRow());
            $book->disconnectWorksheets();
        } finally {
            @unlink($path);
        }

        $missingPhone = $this->domesticOrder('007-0923-c50002', '4PX', reviewed: true, phone: '', quantity: 1);
        $this->attachBarcode($missingPhone);
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('收件人电话');
        app(SpeedaOutboundExporter::class)->export(collect([$missingPhone]));
    }

    public function test_speeda_download_route_writes_europe_barcode_and_keeps_aa_blank(): void
    {
        $order = $this->domesticOrder('007-0923-c50999', '4PX', true, '13800138000', 2);
        $this->attachBarcode($order);
        $response = $this->actingAs($this->logisticsViewer())->get('/logistics/china/export/4px');
        $response->assertOk();
        self::assertSame('1', $response->headers->get('X-BYL-Exported-Orders'));
        $path = tempnam(sys_get_temp_dir(), '4px-27col-');
        file_put_contents($path, $response->getContent());
        try {
            $book = IOFactory::load($path);
            $sheet = $book->getSheetByName('标准上传格式');
            self::assertSame('TEST-SKU', $sheet->getCell('Y2')->getValue());
            self::assertSame('0697729139053', $sheet->getCell('Z2')->getValue());
            self::assertEmpty($sheet->getCell('AA2')->getValue());
            self::assertSame('AA', $sheet->getHighestDataColumn());
            $book->disconnectWorksheets();
        } finally {
            @unlink($path);
        }
    }

    public function test_real_4px_download_exports_all_countries_and_ignores_missing_69_barcode(): void
    {
        $us = $this->domesticOrder('007-1030-c59901', '4PX', true, '13800138001', 1);
        $us->address()->update(['country' => 'US', 'province_state' => 'CA', 'city' => 'Los Angeles']);
        $this->attachBarcode($us);
        $de = $this->domesticOrder('007-1030-c59902', '4PX', true, '13800138002', 1);
        $de->items()->update(['sku' => 'NO-BARCODE-DE', 'product_id' => null]);

        $response = $this->actingAs($this->logisticsViewer())->get('/logistics/china/export/4px');
        $response->assertOk();
        self::assertSame('2', $response->headers->get('X-BYL-Exported-Orders'));
        self::assertSame('0', $response->headers->get('X-BYL-Blocked-Orders'));

        $path = tempnam(sys_get_temp_dir(), 'speeda-optional-');
        file_put_contents($path, $response->getContent());
        try {
            $book = IOFactory::load($path);
            $sheet = $book->getSheetByName('标准上传格式');
            self::assertSame('AA', $sheet->getHighestDataColumn());
            self::assertSame(3, $sheet->getHighestDataRow());
            self::assertSame('TEST-SKU', $sheet->getCell('Y2')->getValue());
            self::assertSame('0697729139053', $sheet->getCell('Z2')->getValue());
            self::assertSame('NO-BARCODE-DE', $sheet->getCell('Y3')->getValue());
            self::assertEmpty($sheet->getCell('Z3')->getValue());
            self::assertEmpty($sheet->getCell('AA2')->getValue());
            self::assertEmpty($sheet->getCell('AA3')->getValue());
            $book->disconnectWorksheets();
        } finally {
            @unlink($path);
        }
    }

    public function test_weship_export_reuses_the_24_column_contract_but_remains_provider_isolated(): void
    {
        $speeda = $this->domesticOrder('007-0923-c50008', '4PX', reviewed: true, phone: '13800138008', quantity: 1);
        $weship = $this->domesticOrder('007-0923-c50009', 'Weship', reviewed: true, phone: '13800138009', quantity: 3);
        $user = $this->logisticsViewer();

        $response = $this->actingAs($user)->get('/logistics/china/export/weship');
        $response->assertOk();
        self::assertStringContainsString('007-weship-orders-', (string) $response->headers->get('Content-Disposition'));
        self::assertSame('1', $response->headers->get('X-BYL-Exported-Orders'));
        self::assertSame('0', $response->headers->get('X-BYL-Blocked-Orders'));

        $path = tempnam(sys_get_temp_dir(), 'weship-shared-template-');
        file_put_contents($path, $response->getContent());
        try {
            $book = IOFactory::load($path);
            $sheet = $book->getSheetByName('标准上传格式');
            self::assertNotNull($sheet);
            self::assertSame(24, Coordinate::columnIndexFromString($sheet->getHighestDataColumn()));
            self::assertSame(2, $sheet->getHighestDataRow());
            self::assertSame('C50009-007', $sheet->getCell('A2')->getValue());
            self::assertSame('13800138009', $sheet->getCell('I2')->getValue());
            self::assertSame('buyer@example.test', $sheet->getCell('J2')->getValue());
            self::assertSame(3, (int) $sheet->getCell('Q2')->getValue());
            self::assertNotSame('C50008-007', $sheet->getCell('A2')->getValue());
            $book->disconnectWorksheets();
        } finally {
            @unlink($path);
        }

        self::assertSame('pending', $speeda->fresh()->shipment->shipment_status);
        self::assertSame('pending', $weship->fresh()->shipment->shipment_status);
    }

    public function test_speeda_batch_export_keeps_valid_orders_moving_when_one_order_is_blocked(): void
    {
        $ready = $this->domesticOrder('007-0923-c50006', '4PX', reviewed: true, phone: '13800138001', quantity: 1);
        $blocked = $this->domesticOrder('007-0923-c50007', '4PX', reviewed: true, phone: '', quantity: 1);

        $this->attachBarcode($ready);
        $result = app(SpeedaOutboundExporter::class)->exportReady(collect([$ready, $blocked]));

        self::assertSame(1, $result['exported_count']);
        self::assertCount(1, $result['blocked']);
        self::assertSame('007-0923-c50007', $result['blocked'][0]['erp_order_id']);
        self::assertContains('收件人电话', $result['blocked'][0]['reasons']);

        $path = tempnam(sys_get_temp_dir(), 'speeda-continuity-');
        file_put_contents($path, $result['bytes']);
        try {
            $book = IOFactory::load($path);
            $sheet = $book->getSheetByName('标准上传格式');
            self::assertSame(2, $sheet->getHighestDataRow());
            self::assertSame('C50006-007', $sheet->getCell('A2')->getValue());
            $book->disconnectWorksheets();
        } finally {
            @unlink($path);
        }
    }

    public function test_domestic_pending_and_downloads_allow_unreviewed_but_exclude_shipped_and_unreleased_procurement(): void
    {
        $this->withoutVite();
        config()->set('inertia.testing.ensure_pages_exist', false);
        $approved = $this->domesticOrder('007-1111-c52341', '4PX', true, '111', 1);
        $unreviewed = $this->domesticOrder('007-1111-c52342', '4PX', false, '222', 1);
        $shipped = $this->domesticOrder('007-1111-c52343', '4PX', true, '333', 1);
        $external = $this->domesticOrder('007-1111-c52344', '4PX', false, '444', 1);
        $this->attachBarcode($approved);
        $this->attachBarcode($unreviewed);
        $this->attachBarcode($shipped);

        // Reproduce the real 2026-11-14 "out_of_stock -> sending" staff override.
        $unreviewed->forceFill(['workflow_status' => 'sending'])->save();
        $external->forceFill(['workflow_status' => 'sending'])->save();
        $shipped->forceFill(['workflow_status' => 'sending', 'order_status' => OrderStatus::Completed])->save();
        $shipped->shipment->forceFill([
            'shipment_status' => 'shipped', 'tracking_number' => '4PX-REAL-TRACK',
            'shipped_at' => now(),
        ])->save();
        $external->procurementOrder()->create([
            'procurement_number' => 'PURCHASE-TEST-1',
            'origin' => 'external', 'status' => 'pending',
        ]);

        $viewer = $this->logisticsViewer();
        $this->actingAs($viewer)->get('/logistics/china?view=pending')->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('rows.total', 2)
                ->where('rows.data.0.erp_order_id', $approved->erp_order_id)
                ->where('rows.data.1.erp_order_id', $unreviewed->erp_order_id));
        $this->actingAs($viewer)->get('/logistics/china?view=review')->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('rows.total', 1)
                ->where('rows.data.0.erp_order_id', $unreviewed->erp_order_id));

        $batch = $this->actingAs($viewer)->get('/logistics/china/pending-batch/export')->assertOk();
        self::assertSame('2', $batch->headers->get('X-BYL-Exported-Orders'));
        $path = tempnam(sys_get_temp_dir(), 'domestic-gate-').'.xlsx';
        file_put_contents($path, $batch->baseResponse->getContent());
        try {
            $book = IOFactory::load($path);
            self::assertSame(3, $book->getActiveSheet()->getHighestDataRow());
            self::assertSame($approved->erp_order_id, $book->getActiveSheet()->getCell('A2')->getValue());
            self::assertSame($unreviewed->erp_order_id, $book->getActiveSheet()->getCell('A3')->getValue());
            $book->disconnectWorksheets();
        } finally {
            @unlink($path);
        }

        self::assertSame([], app(SpeedaOutboundExporter::class)->blockers($approved->fresh()));
        $carrier = $this->actingAs($viewer)->get('/logistics/china/export/4px')->assertOk();
        self::assertSame('2', $carrier->headers->get('X-BYL-Exported-Orders'));
        $blockers = app(SpeedaOutboundExporter::class);
        self::assertSame([], $blockers->blockers($unreviewed->fresh()));
        self::assertContains('外采尚未验收到货放行，禁止导出', $blockers->blockers($external->fresh()));
        self::assertContains('该单已离开待发货队列，禁止重复导出', $blockers->blockers($shipped->fresh()));
    }

    public function test_pending_exports_include_only_selected_order_ids_and_reject_invalid_scope(): void
    {
        $first = $this->domesticOrder('007-1120-c53001', '4PX', true, '111', 1);
        $second = $this->domesticOrder('007-1120-c53002', '4PX', true, '222', 2);
        $third = $this->domesticOrder('007-1120-c53003', '4PX', true, '333', 3);
        $viewer = $this->logisticsViewer();
        $base = '/logistics/china/pending-batch/export';

        $this->actingAs($viewer)->get($base)->assertOk()
            ->assertHeader('X-BYL-Exported-Orders', '3');
        foreach ([$base, $base.'-sku-merged'] as $url) {
            $response = $this->actingAs($viewer)->get($url.'?order_ids[0]='.$third->id.'&order_ids[1]='.$first->id)
                ->assertOk()->assertHeader('X-BYL-Exported-Orders', '2');
            $path = tempnam(sys_get_temp_dir(), 'selected-domestic-').'.xlsx';
            file_put_contents($path, $response->getContent());
            try {
                $book = IOFactory::load($path);
                $sheet = $book->getActiveSheet();
                self::assertSame(3, $sheet->getHighestDataRow());
                self::assertSame($first->erp_order_id, $sheet->getCell('A2')->getValue());
                self::assertSame($third->erp_order_id, $sheet->getCell('A3')->getValue());
                $book->disconnectWorksheets();
            } finally {
                @unlink($path);
            }
        }
        $this->actingAs($viewer)->get($base.'?order_ids=bad')->assertStatus(302);
        $this->actingAs($viewer)->getJson($base.'?order_ids=bad')->assertUnprocessable();
        $this->actingAs($viewer)->getJson($base.'?order_ids[0]='.$first->id.'&order_ids[1]='.$first->id)->assertUnprocessable();
        $this->actingAs($viewer)->get($base.'?order_ids[0]='.$first->id.'&order_ids[1]=999999')->assertStatus(422);
        self::assertSame('pending', $second->fresh()->shipment->shipment_status);
    }

    public function test_pending_exports_convert_recorded_fx_to_usd_without_writing_finance_or_fetching_rates(): void
    {
        $this->healthyWooSyncFixture();
        Http::fake();
        Cache::put('ecb_fx_snapshot', [
            'rates' => ['CNY' => 8.4, 'USD' => 1.2, 'GBP' => 0.8, 'CAD' => 1.6, 'AUD' => 2.0],
            'reference_date' => '2026-11-30', 'fetched_at' => now()->subHours(13)->toIso8601String(),
        ]);
        app(FxReferenceSettingsService::class)
            ->save(['USD' => 7.0, 'EUR' => 8.4], ['USD' => false, 'EUR' => false], null);
        $cases = [
            ['USD', '100.00', null, '100.00 USD'],
            ['EUR', '100.00', '1.15000000', '115.00 USD'],
            ['EUR', '100.00', null, '120.00 USD'],
            ['GBP', '100.00', null, '150.00 USD'],
            ['CAD', '100.00', null, '75.00 USD'],
            ['AUD', '100.00', null, '60.00 USD'],
            ['CNY', '70.00', null, '10.00 USD'],
            ['USD', '0.00', null, '0.00 USD'],
        ];
        $orders = collect();
        foreach ($cases as $i => [$currency, $total, $rate, $expected]) {
            $order = $this->domesticOrder('007-FX-'.$i, '4PX', true, '111', 1);
            $order->update(['source_type' => OrderSourceType::WooCommerce, 'currency' => $currency]);
            $order->financials()->create([
                'currency' => $currency, 'provider_order_total' => $total, 'paid_at' => now(),
                'provider_order_status' => 'processing',
                'fx_rate' => $rate, 'fx_rate_date' => $rate ? '2026-11-25' : null,
                'fx_rate_source' => $rate ? 'settings_fx_posting:fixture' : null,
            ]);
            $orders->push($order->fresh());
        }
        $before = $orders->map(fn ($order) => $order->financials()->first()->getRawOriginal())->all();
        foreach (['export', 'exportSkuMerged'] as $method) {
            $bytes = app(DomesticPendingBatchExporter::class)->$method($orders);
            $path = tempnam(sys_get_temp_dir(), 'domestic-fx-');
            file_put_contents($path, $bytes);
            try {
                $book = IOFactory::load($path);
                $sheet = $book->getActiveSheet();
                self::assertSame('金额', $sheet->getCell('P1')->getValue());
                foreach ($cases as $i => $case) {
                    self::assertSame($case[3], $sheet->getCell('P'.($i + 2))->getValue());
                }
                $book->disconnectWorksheets();
            } finally {
                @unlink($path);
            }
        }
        self::assertSame($before, $orders->map(fn ($order) => $order->financials()->first()->getRawOriginal())->all());
        Http::assertNothingSent();
    }

    public function test_pending_export_split_uses_parent_currency_and_snapshot(): void
    {
        $this->healthyWooSyncFixture();
        Http::fake();
        $parent = $this->domesticOrder('007-FX-PARENT', '4PX', true, '111', 1);
        $parent->update(['source_type' => OrderSourceType::WooCommerce, 'currency' => 'EUR']);
        $parent->financials()->create([
            'currency' => 'EUR', 'provider_order_total' => '99.95',
            'provider_order_status' => 'processing', 'paid_at' => now(),
            'fx_rate' => '1.12345678', 'fx_rate_date' => '2026-11-25', 'fx_rate_source' => 'settings_fx_posting:fixture',
        ]);
        $child = $this->domesticOrder('007-FX-CHILD', '4PX', true, '111', 1);
        $child->forceFill(['fulfillment_parent_id' => $parent->id, 'fulfillment_suffix' => 'A',
            'fulfillment_role' => 'original', 'order_kind' => OrderKind::FulfillmentDerived])->save();
        $bytes = app(DomesticPendingBatchExporter::class)->export(collect([$child->fresh()]));
        $path = tempnam(sys_get_temp_dir(), 'domestic-fx-split-');
        file_put_contents($path, $bytes);
        try {
            $book = IOFactory::load($path);
            self::assertSame('112.29 USD', $book->getActiveSheet()->getCell('P2')->getValue());
            $book->disconnectWorksheets();
        } finally {
            @unlink($path);
        }
        self::assertNull($child->fresh()->financials);
        Http::assertNothingSent();
    }

    public function test_selected_domestic_export_isolates_missing_fx_without_exporting_unselected_orders(): void
    {
        $this->healthyWooSyncFixture();
        Http::fake();
        Cache::forget('ecb_fx_snapshot');
        $good = $this->domesticOrder('C55101-007', '4PX', true, '111', 1);
        $bad = $this->domesticOrder('C55102-007', '4PX', true, '222', 1);
        $other = $this->domesticOrder('C55103-007', '4PX', true, '333', 1);
        $bad->update(['source_type' => OrderSourceType::WooCommerce, 'currency' => 'EUR']);
        $bad->financials()->create(['currency' => 'EUR', 'provider_order_total' => '100.00', 'paid_at' => now(), 'provider_order_status' => 'processing']);
        $viewer = $this->logisticsViewer();
        foreach (['export', 'export-sku-merged'] as $endpoint) {
            $response = $this->actingAs($viewer)->get('/logistics/china/pending-batch/'.$endpoint.'?'.http_build_query(['order_ids' => [$good->id, $bad->id]]))
                ->assertOk()->assertHeader('X-BYL-Exported-Orders', '1')->assertHeader('X-BYL-Blocked-Orders', '1');
            self::assertStringContainsString($bad->erp_order_id, rawurldecode($response->headers->get('X-BYL-Blocked-Details')));
        }
        self::assertSame('pending', $other->fresh()->shipment->shipment_status);
        Http::assertNothingSent();
    }

    public function test_pending_exports_reject_missing_recorded_fx_with_order_specific_error(): void
    {
        $this->healthyWooSyncFixture();
        Http::fake();
        Cache::forget('ecb_fx_snapshot');
        $order = $this->domesticOrder('007-FX-MISSING', '4PX', true, '111', 1);
        $order->update(['source_type' => OrderSourceType::WooCommerce, 'currency' => 'EUR']);
        $order->financials()->create(['currency' => 'EUR', 'provider_order_total' => '100.00', 'paid_at' => now(), 'provider_order_status' => 'processing']);
        foreach (['export', 'exportSkuMerged'] as $method) {
            try {
                app(DomesticPendingBatchExporter::class)->$method(collect([$order->fresh()]));
                self::fail('Missing rate must not be exported as USD');
            } catch (\DomainException $e) {
                self::assertStringContainsString('007-FX-MISSING', $e->getMessage());
                self::assertStringContainsString('EUR → USD', $e->getMessage());
            }
        }
        Http::assertNothingSent();
    }

    public function test_pending_batch_export_and_mixed_carrier_tracking_upload_are_carrier_safe(): void
    {
        $speeda = $this->domesticOrder('007-0923-c50101', '4PX', reviewed: true, phone: '111', quantity: 1);
        $other = $this->domesticOrder('007-0923-c50102', 'DHL', reviewed: true, phone: '222', quantity: 2);

        $bytes = app(DomesticPendingBatchExporter::class)->export(collect([$speeda, $other]));
        $path = tempnam(sys_get_temp_dir(), 'domestic-pending-').'.xlsx';
        file_put_contents($path, $bytes);
        try {
            $book = IOFactory::load($path);
            $sheet = $book->getActiveSheet();
            self::assertSame('ERP订单号', $sheet->getCell('A1')->getValue());
            self::assertSame('物流商', $sheet->getCell('C1')->getValue());
            self::assertSame('Tracking', $sheet->getCell('E1')->getValue());
            self::assertSame('Email', $sheet->getCell('H1')->getValue());
            self::assertSame('SKU', $sheet->getCell('N1')->getValue());
            self::assertSame('数量', $sheet->getCell('O1')->getValue());
            self::assertSame('金额', $sheet->getCell('P1')->getValue());
            self::assertSame('物流备注', $sheet->getCell('Q1')->getValue());
            self::assertSame('1', $sheet->getCell('O2')->getValue());
            self::assertSame('2', $sheet->getCell('O3')->getValue());
            self::assertSame('007-0923-c50101', $sheet->getCell('A2')->getValue());
            self::assertSame('速达', $sheet->getCell('C2')->getValue());
            self::assertSame('buyer@example.test', $sheet->getCell('H2')->getValue());
            self::assertSame('007-0923-c50102', $sheet->getCell('A3')->getValue());
            self::assertSame('DHL / 敦豪', $sheet->getCell('C3')->getValue());
            self::assertSame('', (string) $sheet->getCell('E2')->getValue());
            $book->disconnectWorksheets();
        } finally {
            @unlink($path);
        }

        $sheet = new Spreadsheet;
        $ws = $sheet->getActiveSheet();
        $ws->fromArray([
            ['ERP订单号', '客户单号', '物流商', '服务', 'Tracking'],
            ['007-0923-c50101', '', '速达', '', 'GENERIC-4PX-1'],
            ['007-0923-c50102', '', 'UPS', '', 'GENERIC-WRONG-1'],
        ]);
        $uploadPath = tempnam(sys_get_temp_dir(), 'domestic-generic-').'.xlsx';
        (new Xlsx($sheet))->save($uploadPath);
        $sheet->disconnectWorksheets();

        try {
            $preview = app(DomesticTrackingReturnService::class)->preview(
                'generic',
                new UploadedFile($uploadPath, 'ERP待发货批量登记.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            );
        } finally {
            @unlink($uploadPath);
        }

        self::assertSame(1, $preview['apply_count']);
        self::assertSame(1, $preview['blocked_count']);
        self::assertSame('apply', $preview['rows'][0]['status']);
        self::assertStringContainsString('物流商与回传文件不一致', $preview['rows'][1]['message']);

        $actor = User::factory()->create(['is_active' => true]);
        $result = app(DomesticTrackingReturnService::class)->apply('generic', $preview, $preview['token'], $actor);
        self::assertSame(1, $result['applied_count']);
        self::assertSame('shipped', $speeda->fresh()->shipment->shipment_status);
        self::assertSame('GENERIC-4PX-1', $speeda->fresh()->shipment->tracking_number);
        self::assertSame('pending', $other->fresh()->shipment->shipment_status);
    }

    public function test_old_generic_excel_header_and_internal_codes_remain_importable(): void
    {
        $sheet = new Spreadsheet;
        $sheet->getActiveSheet()->fromArray([
            ['ERP订单号', '承运商', 'Tracking'],
            ['007-OLD-1', '4PX', '4PX-LEGACY-TRACK'],
            ['007-OLD-2', 'Weship', 'WESHIP-LEGACY-TRACK'],
        ]);
        $path = tempnam(sys_get_temp_dir(), 'domestic-old-header-').'.xlsx';
        (new Xlsx($sheet))->save($path);
        $sheet->disconnectWorksheets();
        try {
            $file = new UploadedFile($path, 'old-erp-template.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
            $reader = app(DomesticTrackingReturnReader::class);
            self::assertSame('generic', $reader->detectProvider($file));
            $rows = $reader->read('generic', $file);
            self::assertSame('4PX', $rows[0]['carrier']);
            self::assertSame('Weship', $rows[1]['carrier']);
        } finally {
            @unlink($path);
        }
    }

    public function test_pending_batch_export_expands_multi_sku_without_shifting_amount_or_logistics_note(): void
    {
        $single = $this->domesticOrder('007-0923-c50901', '4PX', reviewed: true, phone: '111', quantity: 1);
        $multi = $this->domesticOrder('007-0923-c50902', '4PX', reviewed: true, phone: '222', quantity: 2);
        $multi->items()->create([
            'product_summary' => 'Second Product',
            'sku' => 'SECOND-SKU',
            'quantity' => 3,
            'unit_price' => '5.00',
            'line_revenue' => '15.00',
        ]);

        $bytes = app(DomesticPendingBatchExporter::class)->export(collect([$single, $multi->fresh(['items', 'shipment'])]));
        $path = tempnam(sys_get_temp_dir(), 'domestic-multi-sku-').'.xlsx';
        file_put_contents($path, $bytes);
        try {
            $book = IOFactory::load($path);
            $sheet = $book->getActiveSheet();
            self::assertSame('SKU', $sheet->getCell('N1')->getValue());
            self::assertSame('数量', $sheet->getCell('O1')->getValue());
            self::assertSame('SKU2', $sheet->getCell('P1')->getValue());
            self::assertSame('数量2', $sheet->getCell('Q1')->getValue());
            self::assertSame('金额', $sheet->getCell('R1')->getValue());
            self::assertSame('物流备注', $sheet->getCell('S1')->getValue());
            self::assertSame('TEST-SKU', $sheet->getCell('N2')->getValue());
            self::assertSame('1', $sheet->getCell('O2')->getValue());
            self::assertSame('', (string) $sheet->getCell('P2')->getValue());
            self::assertSame('TEST-SKU', $sheet->getCell('N3')->getValue());
            self::assertSame('2', $sheet->getCell('O3')->getValue());
            self::assertSame('SECOND-SKU', $sheet->getCell('P3')->getValue());
            self::assertSame('3', $sheet->getCell('Q3')->getValue());
            self::assertSame('', (string) $sheet->getCell('R3')->getValue());
            $book->disconnectWorksheets();
        } finally {
            @unlink($path);
        }
    }

    public function test_pending_sku_merged_download_includes_unreviewed_factory_orders(): void
    {
        $single = $this->domesticOrder('007-0923-c51901', '4PX', reviewed: true, phone: '111', quantity: 1);
        $multi = $this->domesticOrder('007-0923-c51902', '4PX', reviewed: true, phone: '222', quantity: 2);
        $multi->items()->create([
            'product_summary' => 'Second Product',
            'sku' => 'SECOND-SKU',
            'quantity' => 3,
            'unit_price' => '5.00',
            'line_revenue' => '15.00',
        ]);
        $notReviewed = $this->domesticOrder('007-0923-c51903', '4PX', reviewed: false, phone: '333', quantity: 5);
        $url = '/logistics/china/pending-batch/export-sku-merged';

        $this->actingAs(User::factory()->create(['is_active' => true]))->get($url)->assertForbidden();
        $response = $this->actingAs($this->logisticsViewer())->get($url)->assertOk();
        self::assertSame('3', $response->headers->get('X-BYL-Exported-Orders'));
        self::assertStringContainsString('007-domestic-pending-sku-merged-', $response->headers->get('Content-Disposition'));
        self::assertSame('pending', $single->fresh()->shipment->shipment_status);
        self::assertSame('pending', $multi->fresh()->shipment->shipment_status);
        self::assertSame('pending', $notReviewed->fresh()->shipment->shipment_status);

        $path = tempnam(sys_get_temp_dir(), 'domestic-merged-sku-').'.xlsx';
        file_put_contents($path, $response->getContent());
        try {
            $book = IOFactory::load($path);
            $sheet = $book->getActiveSheet();
            $headers = [
                'ERP订单号', '客户单号', '物流商', '服务', 'Tracking',
                '收件人', '电话', 'Email', '国家/地区', '州/省', '城市', '邮编', '地址',
                'SKU', '数量', '金额', '物流备注',
            ];
            foreach ($headers as $index => $header) {
                self::assertSame($header, $sheet->getCell([$index + 1, 1])->getValue());
            }
            self::assertSame('Q', $sheet->getHighestDataColumn());
            self::assertSame(4, $sheet->getHighestDataRow());
            self::assertSame('007-0923-c51901', $sheet->getCell('A2')->getValue());
            self::assertSame('007-0923-c51902', $sheet->getCell('A3')->getValue());
            self::assertSame('007-0923-c51903', $sheet->getCell('A4')->getValue());
            self::assertSame('TEST-SKU', $sheet->getCell('N2')->getValue());
            self::assertSame('1', $sheet->getCell('O2')->getValue());
            self::assertSame("TEST-SKU\nSECOND-SKU", $sheet->getCell('N3')->getValue());
            self::assertSame("2\n3", $sheet->getCell('O3')->getValue());
            self::assertSame('s', $sheet->getCell('N3')->getDataType());
            self::assertTrue($sheet->getStyle('N3')->getAlignment()->getWrapText());
            self::assertSame('', (string) $sheet->getCell('P3')->getValue());
            self::assertSame('', (string) $sheet->getCell('Q3')->getValue());
            $book->disconnectWorksheets();
        } finally {
            @unlink($path);
        }
    }

    public function test_selected_stockout_export_requires_risk_confirmation_without_changing_order_state(): void
    {
        $good = $this->domesticOrder('C56301-007', '4PX', true, '111', 1);
        $other = $this->domesticOrder('C56302-007', '4PX', true, '222', 1);
        foreach ([$good, $other] as $order) {
            $order->forceFill(['workflow_status' => 'out_of_stock'])->save();
            $order->operationalMarkers()->create(['marker' => 'domestic_stockout', 'marked_at' => now()]);
        }
        $viewer = $this->logisticsViewer();
        $url = '/logistics/china/stockout/export-selected';
        $body = ['order_ids' => [$good->id], 'merged' => false];
        $this->actingAs($viewer)->postJson($url, $body)->assertForbidden();
        $viewer->roles()->first()->permissions()->attach(Permission::firstOrCreate(['key' => 'logistics.operate'], ['label' => 'logistics.operate']));
        $actor = $viewer->fresh();
        $this->actingAs($actor);
        $token = $this->postJson($url, $body)->assertConflict()
            ->assertJsonPath('error_code', 'MANUAL_BUSINESS_RISK_CONFIRMATION_REQUIRED')->json('confirmation');
        $this->assertDatabaseMissing('audit_records', ['action' => 'logistics.manual_business_risk_confirmed', 'entity_id' => (string) $good->id]);
        $this->postJson($url, ['order_ids' => [$other->id], 'merged' => false, 'risk_confirmation' => $token])->assertConflict();
        $this->postJson($url, ['order_ids' => [$good->id], 'merged' => true, 'risk_confirmation' => $token])->assertConflict();
        $result = $this->postJson($url, $body + ['risk_confirmation' => $token])->assertOk()->assertHeader('X-BYL-Exported-Orders', '1');
        self::assertStringStartsWith('PK', $result->getContent());
        self::assertSame('out_of_stock', $good->fresh()->workflow_status);
        self::assertSame('pending', $good->fresh()->shipment->shipment_status);
        self::assertNull($good->fresh()->shipment->tracking_number);
        self::assertTrue($good->operationalMarkers()->where('marker', 'domestic_stockout')->exists());
        self::assertSame('pending', $other->fresh()->shipment->shipment_status);
        $this->assertDatabaseHas('audit_records', ['action' => 'logistics.manual_business_risk_confirmed', 'entity_id' => (string) $good->id, 'actor_id' => $actor->id]);
        $this->assertDatabaseMissing('audit_records', ['action' => 'logistics.manual_business_risk_confirmed', 'entity_id' => (string) $other->id]);
    }

    public function test_domestic_batch_stockout_risk_requires_one_scoped_confirmation(): void
    {
        $normal = $this->domesticOrder('C56101-007', '4PX', true, '111', 1);
        $risk = $this->domesticOrder('C56102-007', '4PX', true, '222', 1);
        $risk->forceFill(['workflow_status' => 'out_of_stock'])->save();
        $risk->operationalMarkers()->create(['marker' => 'domestic_stockout', 'marked_at' => now()]);
        $user = $this->logisticsViewer();
        $user->roles()->first()->permissions()->attach(Permission::firstOrCreate(['key' => 'logistics.operate'], ['label' => 'logistics.operate']));
        $base = '/logistics/china/4px/tracking-import';
        $file = $this->speedaReturnXls([['C56101-007', 'REAL-56101'], ['C56102-007', 'REAL-56102']]);
        $this->actingAs($user)->post($base.'/preview', ['file' => $file])->assertRedirect();
        $stored = session('domestic_tracking_preview_4px');
        self::assertSame(2, $stored['apply_count']);
        self::assertSame(1, $stored['risk_count']);
        $payload = ['token' => $stored['token']];
        $token = $this->postJson($base.'/apply', $payload)->assertConflict()
            ->assertJsonPath('error_code', 'MANUAL_BUSINESS_RISK_CONFIRMATION_REQUIRED')->json('confirmation');
        self::assertSame('pending', $normal->fresh()->shipment->shipment_status);
        self::assertSame('pending', $risk->fresh()->shipment->shipment_status);
        $this->postJson($base.'/apply', $payload + ['risk_confirmation' => 'invalid'])->assertConflict();
        $this->postJson($base.'/apply', $payload + ['risk_confirmation' => $token])->assertOk()
            ->assertJsonPath('applied_count', 2)->assertJsonPath('failed_count', 0);
        self::assertSame('shipped', $normal->fresh()->shipment->shipment_status);
        self::assertSame('shipped', $risk->fresh()->shipment->shipment_status);
        self::assertFalse($risk->operationalMarkers()->where('marker', 'domestic_stockout')->exists());
        $this->assertDatabaseHas('audit_records', ['action' => 'logistics.manual_business_risk_confirmed', 'entity_id' => (string) $risk->id, 'actor_id' => $user->id]);
    }

    public function test_speeda_legacy_xls_return_applies_unreviewed_factory_order(): void
    {
        $safe = $this->domesticOrder('007-0923-c50003', '4PX', reviewed: true, phone: '111', quantity: 1);
        $blocked = $this->domesticOrder('C50004-007', '4PX', reviewed: false, phone: '222', quantity: 1);
        $file = $this->speedaReturnXls([
            ['C50003-007', '4PX-TRACK-SAFE'],
            ['C50004-007', '4PX-TRACK-BLOCKED'],
        ]);

        $service = app(DomesticTrackingReturnService::class);
        $preview = $service->preview('4px', $file);

        self::assertSame(2, $preview['apply_count']);
        self::assertSame(0, $preview['noop_count']);
        self::assertSame(0, $preview['blocked_count']);
        self::assertSame('apply', $preview['rows'][0]['status']);
        self::assertSame('apply', $preview['rows'][1]['status']);
        self::assertSame('C50003-007', $preview['rows'][0]['order_number']);
        self::assertSame('007-0923-c50003', $preview['rows'][0]['erp_order_id']);
        self::assertSame('C50004-007', $preview['rows'][1]['erp_order_id']);

        $actor = User::factory()->create(['is_active' => true]);
        $result = $service->apply('4px', $preview, $preview['token'], $actor);

        self::assertSame(2, $result['applied_count']);
        self::assertSame(0, $result['blocked_count']);
        self::assertSame(0, $result['failed_count']);
        self::assertSame('shipped', $safe->fresh()->shipment->shipment_status);
        self::assertSame('4PX-TRACK-SAFE', $safe->fresh()->shipment->tracking_number);
        self::assertSame('shipped', $blocked->fresh()->shipment->shipment_status);
        self::assertSame('4PX-TRACK-BLOCKED', $blocked->fresh()->shipment->tracking_number);
    }

    public function test_weship_return_conflict_is_blocked_without_guessing(): void
    {
        $order = $this->domesticOrder('007-0923-c50005', 'Weship', reviewed: true, phone: '333', quantity: 1);
        $sheet = new Spreadsheet;
        $ws = $sheet->getActiveSheet();
        $ws->fromArray([
            ['客户单号', '运单号', '服务商单号', '操作状态'],
            ['C50005-007', 'WE-A', 'WE-B', '已签入'],
        ]);
        $path = tempnam(sys_get_temp_dir(), 'weship-return-').'.xlsx';
        (new Xlsx($sheet))->save($path);
        $sheet->disconnectWorksheets();

        try {
            $preview = app(DomesticTrackingReturnService::class)->preview(
                'weship',
                new UploadedFile($path, '纬狮数据.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            );
        } finally {
            @unlink($path);
        }

        self::assertSame(0, $preview['apply_count']);
        self::assertSame(1, $preview['blocked_count']);
        self::assertSame('blocked', $preview['rows'][0]['status']);
        self::assertStringContainsString('运单号与服务商单号不一致', $preview['rows'][0]['message']);
        self::assertSame('pending', $order->fresh()->shipment->shipment_status);
    }

    public function test_unified_upload_validation_error_is_json_for_island_clients(): void
    {
        $this->withoutMiddleware();
        $this->actingAs(User::factory()->create(['is_active' => true]))
            ->postJson('/logistics/china/tracking-import/preview', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['file']);
    }

    public function test_unified_upload_detects_speeda_weship_and_generic_by_headers(): void
    {
        $reader = app(DomesticTrackingReturnReader::class);
        $speeda = $this->speedaReturnXls([['C50120-007', '4PX123']]);
        self::assertSame('4px', $reader->detectProvider($speeda));

        foreach ([
            ['weship', [['客户单号', '运单号'], ['C50121-007', 'WE123']]],
            ['generic', [['ERP订单号', '承运商', 'Tracking'], ['C50122-007', '4PX', '4PX124']]],
        ] as [$expected, $rows]) {
            $book = new Spreadsheet;
            $book->getActiveSheet()->fromArray($rows);
            $path = tempnam(sys_get_temp_dir(), 'domestic-unified-').'.xlsx';
            (new Xlsx($book))->save($path);
            $book->disconnectWorksheets();
            try {
                $file = new UploadedFile($path, 'unknown-name.xlsx', null, null, true);
                self::assertSame($expected, $reader->detectProvider($file));
            } finally {
                @unlink($path);
            }
        }
    }

    public function test_batch_ship_stages_periodic_outbox_without_http_and_is_idempotent(): void
    {
        Queue::fake();
        $gateway = Mockery::mock(WooCommerceTrackingGateway::class);
        $gateway->shouldReceive('descriptor')->andReturn(['configured' => true, 'connection_key' => 'shop-test']);
        $gateway->shouldNotReceive('syncTracking');
        $gateway->shouldNotReceive('syncOrderStatus');
        $this->app->instance(WooCommerceTrackingGateway::class, $gateway);
        $order = $this->domesticOrder('007-0923-c50123', '4PX', true, '111', 1);
        $order->update(['source_type' => OrderSourceType::WooCommerce]);
        $order->items()->update(['woocommerce_line_item_id' => 12345]);
        $order->externalReferences()->create([
            'provider' => 'woocommerce',
            'connection_key' => 'shop-test',
            'reference' => '912345',
            'provider_modified_at' => now(),
        ]);
        $order->financials()->create([
            'currency' => 'USD',
            'provider' => 'woocommerce',
            'provider_reference' => (string) $order->external_order_number,
            'provider_order_status' => 'processing',
            'provider_modified_at' => now(),
            'paid_at' => now(),
            'provider_order_total' => '49.00',
            'revenue_provenance' => 'provider_import',
            'completeness_status' => 'INCOMPLETE',
        ]);
        $file = $this->speedaReturnXls([['C50123-007', '4PX-QUEUED']]);
        $service = app(DomesticTrackingReturnService::class);
        $preview = $service->preview('4px', $file);

        $result = $service->apply('4px', $preview, $preview['token'], User::factory()->create(['is_active' => true]));
        self::assertSame(1, $result['applied_count']);
        self::assertSame('pending', $result['rows'][0]['sync']);
        self::assertSame('shipped', $order->fresh()->shipment->shipment_status);
        Queue::assertNothingPushed();
        $this->assertDatabaseHas('sync_outbox', [
            'operation' => 'woocommerce.tracking_outbound',
            'aggregate_id' => (string) $order->fresh()->shipment->id,
            'status' => 'pending',
            'attempts' => 0,
        ]);
        $this->assertCount(1, app(EloquentSyncOrchestrationRepository::class)
            ->dueTrackingOutbox(50, 0), 'Old Shipment IDs must still be picked up by new Outbox IDs');

        $repeated = $service->preview('4px', $file);
        self::assertSame(0, $repeated['apply_count']);
        self::assertSame(1, $repeated['noop_count']);
        $service->apply('4px', $repeated, $repeated['token'], User::factory()->create(['is_active' => true]));
        Queue::assertNothingPushed();
        $this->assertDatabaseCount('sync_outbox', 1);
    }

    private function logisticsViewer(): User
    {
        $permission = Permission::query()->firstOrCreate(['key' => 'logistics.view'], ['label' => 'logistics.view']);
        $role = Role::query()->create(['key' => 'domestic-closure-viewer', 'label' => 'Domestic Closure Viewer']);
        $role->permissions()->attach($permission);
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);

        return $user;
    }

    private function healthyWooSyncFixture(): void
    {
        config(['services.woocommerce.order_sync_enabled' => true,
            'services.woocommerce.connection_key' => 'fx-test']);
        \App\Modules\Sync\Infrastructure\Models\SyncRun::create([
            'run_type' => 'woocommerce_order_incremental', 'provider_key' => 'woocommerce',
            'connection_key' => 'fx-test', 'status' => 'completed',
            'started_at' => now()->subMinutes(5), 'completed_at' => now(),
        ]);
    }

    private function attachBarcode(Order $order): void
    {
        $product = Product::query()->firstOrCreate(['sku' => 'TEST-SKU'], [
            'name' => 'Closure Test SKU', 'source_type' => 'manual',
            'product_type' => 'simple', 'barcode_69' => '0697729139053',
        ]);
        $order->items()->update(['product_id' => $product->id]);
    }

    private function domesticOrder(string $erpOrderId, string $carrier, bool $reviewed, string $phone, int $quantity): Order
    {
        $order = Order::query()->create([
            'erp_order_id' => $erpOrderId,
            'internal_order_number' => 'INT-'.uniqid(),
            'source_type' => OrderSourceType::Manual,
            'order_kind' => OrderKind::Customer,
            'external_order_number' => 'EXT-'.uniqid(),
            'order_date' => '2026-09-23',
            'order_status' => OrderStatus::PendingShipment,
            'currency' => 'USD',
        ]);
        $order->address()->create([
            'recipient_name' => 'Closure Recipient',
            'phone' => $phone,
            'email' => 'buyer@example.test',
            'country' => 'DE',
            'province_state' => 'DE-SN',
            'city' => 'Dresden',
            'address_line_1' => 'Wiener Straße 96',
            'address_line_2' => '',
            'postal_code' => '01219',
        ]);
        $order->items()->create([
            'product_summary' => 'Test Product',
            'sku' => 'TEST-SKU',
            'quantity' => $quantity,
            'unit_price' => '10.00',
            'line_revenue' => number_format($quantity * 10, 2, '.', ''),
        ]);
        $factory = Warehouse::query()->where('code', 'FACTORY')->firstOrFail();
        $order->shipment()->create([
            'warehouse_id' => $factory->id,
            'warehouse_selection_source' => 'manual',
            'shipment_status' => 'pending',
            'carrier' => $carrier,
            'service' => $carrier === '4PX' ? 'SD经济挂号-带电' : null,
            'carrier_selection_source' => 'manual',
        ]);
        if ($reviewed) {
            $order->operationalMarkers()->create([
                'marker' => 'domestic_reviewed',
                'marked_at' => now(),
            ]);
        }

        return $order->fresh(['address', 'items', 'shipment', 'operationalMarkers', 'externalReferences']);
    }

    /** @param list<array{0:string,1:string}> $rows */
    private function speedaReturnXls(array $rows): UploadedFile
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->fromArray([['状态', '原单号', '转单号', '运输方式', '创建时间', '出货时间']]);
        foreach ($rows as $index => [$reference, $tracking]) {
            $sheet->fromArray([['已出货', $reference, $tracking, 'SD经济挂号-带电', '2026-09-23 10:00:00', '2026-09-23 11:00:00']], null, 'A'.($index + 2));
        }
        $path = tempnam(sys_get_temp_dir(), 'speeda-return-').'.xls';
        (new Xls($book))->save($path);
        $book->disconnectWorksheets();

        return new UploadedFile($path, '速达-发货单号上传模板.xls', 'application/vnd.ms-excel', null, true);
    }
}
