<?php

namespace Tests\Feature\Logistics;

use App\Models\Role;
use App\Models\User;
use App\Modules\Finance\Application\FxReferenceSettingsService;
use App\Modules\Logistics\Application\FulfillmentPlanCostEstimator;
use App\Modules\Logistics\Application\LogisticsRateDraftService;
use App\Modules\Logistics\Application\LogisticsRatePostalEvidenceReader;
use App\Modules\Logistics\Application\UspsZoneChartSyncService;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

final class LogisticsRateCenterWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
    }

    private function actor(array $permissions): User
    {
        $role = Role::query()->create(['key' => 'rate-test-'.uniqid(), 'label' => 'Rate Test']);
        foreach ($permissions as $p) {
            $role->permissions()->firstOrCreate(['key' => $p], ['label' => $p]);
        }
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);

        return $user;
    }

    private function fixture(float $firstRate = 3.82, float $fuelPercent = 3, int $dimDivisor = 6000, float $extra = 0.8): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'erp-rate-test-');
        $book = new Spreadsheet;
        $local = $book->getActiveSheet()->setTitle('DE-DHL （本地）');
        $bands = ['0-1KG', '1-2KG', '2-3KG', '3-5KG', '5-10KG', '10-15KG', '15-20KG', '20-25KG', '25-31.5KG'];
        $prices = [$firstRate, 3.97, 4.27, 4.55, 5.03, 5.53, 6.22, 6.81, 7.14];
        foreach ($bands as $i => $band) {
            $local->setCellValue('B'.($i + 5), $band);
            $local->setCellValue('C'.($i + 5), $prices[$i]);
        }
        $local->setCellValue('B17', '燃油费率'.$fuelPercent.'%，燃油附加费=（运费+附加费）*燃油率');
        $local->setCellValue('B18', '实重计费，采用向上进一取整原则');
        $local->setCellValue('B19', '尺寸限制：L＜120cm，W＜60cm，H＜60cm，周长【L+2*(W+H)】＜360cm，包裹最小尺寸：15cm*11cm*1cm;');
        $local->setCellValue('B20', '重量限制：31.5kg');
        $local->setCellValue('C25', 0.19);
        $local->setCellValue('E25', '11 月 1 号至 12 月 31 号期间');
        $handling = $book->createSheet()->setTitle('库内基础服务费用');
        $handling->setCellValue('E12', '计费重以体积重与实重取大值计算，体积系数除以'.$dimDivisor.'。每增加1件加收 €'.$extra.';');
        foreach (['0 <x≤ 2 kg', '2 <x≤ 5 kg', '5<x≤ 10 kg', '10 <x≤ 20 kg', '20 <x≤ 30 kg'] as $i => $band) {
            $handling->setCellValue('C'.($i + 13), $band);
            $handling->setCellValue('D'.($i + 13), [0.8, 1.2, 1.68, 3, 4.2][$i]);
        }
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();

        return new UploadedFile($path, 'synthetic-germany.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    private function fourPxSourceFixture(): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'erp-4px-source-');
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet()->setTitle('4PX运费报价');
        $sheet->setCellValue('A1', '4PX 物流服务报价');
        $sheet->setCellValue('A2', '地区');
        $sheet->setCellValue('B2', '计费重');
        $sheet->setCellValue('C2', '运费');
        $sheet->setCellValue('A3', '示例地区');
        $sheet->setCellValue('B3', '0.5kg');
        $sheet->setCellValue('C3', 32.5);
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();

        return new UploadedFile($path, '4PX-2026-11-30-Rate.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    private function saveFixture(User $actor, float $price = 3.82): int
    {
        $file = $this->fixture($price);
        try {
            $service = app(LogisticsRateDraftService::class);
            $preview = $service->preview($file);

            return $service->save($file, $preview['sha256'], $preview['previous_version_id'], '2025-05-05', $actor->id)['version_id'];
        } finally {
            unlink($file->getPathname());
        }
    }

    private function request(int $id, array $package = []): array
    {
        return ['version_id' => $id, 'warehouse_code' => 'DE', 'carrier' => 'DHL', 'service' => 'domestic', 'country' => 'DE', 'postal_code' => '10115',
            'as_of' => '2026-10-01', 'handling_policy' => 'supplier', 'packages' => [['weight_kg' => 1, 'weight_basis' => 'measured_packaged', 'dimensions_cm' => [20, 15, 10], 'item_count' => 2, 'eligibility' => 'confirmed', ...$package]]];
    }

    public function test_usps_rectangular_dim_reference_uses_opt_in_whole_inch_rounding_and_dim_cap(): void
    {
        // Synthetic prices and postal scope; this is not a verified USPS rate import.
        $actor = $this->actor(['logistics.view']);
        $id = \Tests\Support\InventoryProductRateFixture::create($actor->id, 'draft', 'lb');
        $rule = ['basis' => 'conditional_max', 'volume_unit' => 'in3_lb', 'dim_divisor' => 139,
            'volume_threshold' => 1728, 'dim_inches_rounding' => 'ceil', 'dim_rounding_increment' => 1, 'dim_max_lb' => 70,
            'minimum' => 1, 'increment' => 1, 'max_actual_kg' => 31.7514659, 'max_billed' => 70,
            'coverage_complete' => false];
        DB::table('logistics_rate_versions')->where('id', $id)->update(['effective_from' => '2026-10-04', 'effective_until' => '2027-01-16']);
        DB::table('logistics_rate_components')->where('version_id', $id)->update([
            'warehouse_code' => 'US-LA', 'carrier' => 'USPS', 'service' => 'priority',
            'currency' => 'USD', 'rule_spec' => json_encode($rule, JSON_THROW_ON_ERROR)]);
        app(FxReferenceSettingsService::class)->save(['USD' => 7.5], ['USD' => false], null);
        $estimator = app(FulfillmentPlanCostEstimator::class);
        $request = [...$this->request($id, ['weight_kg' => 1, 'dimensions_cm' => [30.48, 30.48, 30.48], 'item_count' => 1]),
            'warehouse_code' => 'US-LA', 'carrier' => 'USPS', 'service' => 'priority', 'country' => 'US',
            'postal_code' => '10001', 'as_of' => '2026-11-30'];
        $at = $estimator->quoteDraftTransport($request);
        $this->assertSame('draft_estimate', $at['status']);
        $this->assertFalse($at['eligible_for_ranking']);
        $this->assertNull($at['total_cny']);
        $this->assertEquals(3, $at['components'][0]['billable_weight']);
        $request['packages'][0]['dimensions_cm'] = [30.49, 30.48, 30.48];
        $over = $estimator->quoteDraftTransport($request);
        $this->assertEquals(14, $over['components'][0]['dimensional_weight']);
        $this->assertEquals(14, $over['components'][0]['billable_weight']);
        $request['packages'][0]['dimensions_cm'] = [55, 55, 55];
        $this->assertEquals(70, $estimator->quoteDraftTransport($request)['components'][0]['billable_weight']);
        $request['packages'][0]['weight_kg'] = 32;
        $this->assertSame('package_weight_outside_rule', $estimator->quoteDraftTransport($request)['reason']);
        $request['packages'][0]['weight_kg'] = 1;
        $this->assertSame('rate_version_outside_effective_dates', $estimator->quoteDraftTransport([...$request, 'as_of' => '2027-01-17'])['reason']);
        $this->assertSame('rate_version_not_approved', $estimator->quoteVersioned($request)['reason']);
        DB::table('logistics_rate_components')->where('version_id', $id)->update(['rule_spec' => json_encode([...$rule, 'dim_inches_rounding' => 'guess'])]);
        $this->assertSame('rule_unsupported', $estimator->quoteDraftTransport($request)['reason']);
    }

    public function test_usps_zone_chart_sync_and_quotes_resolve_each_warehouse_and_service_exception(): void
    {
        $actor = $this->actor(['logistics.view']);
        $id = \Tests\Support\InventoryProductRateFixture::create($actor->id, 'draft', 'lb');
        $version = DB::table('logistics_rate_versions')->find($id);
        DB::table('logistics_rate_books')->where('id', $version->book_id)->update(['key' => 'usps_public_20261004']);
        DB::table('logistics_rate_versions')->where('id', $id)->update(['effective_from' => '2026-10-04', 'effective_until' => '2027-01-16']);
        DB::table('logistics_rate_bands')->whereIn('component_id', DB::table('logistics_rate_components')->where('version_id', $id)->pluck('id'))->delete();
        DB::table('logistics_rate_components')->where('version_id', $id)->delete();

        foreach ([
            ['slug' => 'usps-test-la', 'code' => 'USPS-LA-TEST', 'postal_code' => '90703'],
            ['slug' => 'usps-test-ny', 'code' => 'USPS-NY-TEST', 'postal_code' => '07624'],
            ['slug' => 'usps-test-nozip', 'code' => 'USPS-NOZIP-TEST', 'postal_code' => null],
        ] as $warehouse) {
            Warehouse::query()->create([...$warehouse, 'name' => $warehouse['code'], 'country_code' => 'US', 'is_active' => true]);
        }

        Http::fake(function (\Illuminate\Http\Client\Request $request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $prefix = $query['zipCode3Digit'] ?? '';
            if (($query['shippingDate'] ?? '') === '12/31/2026') {
                return Http::response(['ZIPCodeError' => '', 'ShippingDateError' => 'Mailing date must be between 10/01/2026 and 12/30/2026.', 'PageError' => ''], 200);
            }
            $column = match ($prefix) {
                '076' => [
                    ['ZipCodes' => '005---089', 'Zone' => '1*', 'MailService' => ''],
                    ['ZipCodes' => '090---099', 'Zone' => '7+', 'MailService' => ''],
                    ['ZipCodes' => '100---212', 'Zone' => '2', 'MailService' => ''],
                    ['ZipCodes' => '900---999', 'Zone' => $prefix === '076' ? '8' : '9', 'MailService' => ''],
                ],
                default => [
                    ['ZipCodes' => '005---089', 'Zone' => '8', 'MailService' => ''],
                    ['ZipCodes' => '090---099', 'Zone' => '8+', 'MailService' => ''],
                    ['ZipCodes' => '100---212', 'Zone' => '8', 'MailService' => ''],
                    ['ZipCodes' => '900---999', 'Zone' => '8', 'MailService' => ''],
                ],
            };
            return Http::response([
                'ZIPCodeError' => '', 'ShippingDateError' => '', 'PageError' => '',
                'EffectiveDate' => 'November 1, 2026',
                'Column0' => $column, 'Column1' => [], 'Column2' => [], 'Column3' => [['ZipCodes' => '96700', 'Zone' => '8', 'MailService' => '']],
                'Zip5Digit' => [
                    ['ZipCodes' => '09000---09999', 'Zone' => $prefix === '076' ? '5' : '7', 'MailService' => 'Priority Mail service'],
                    ['ZipCodes' => '09000---09999', 'Zone' => $prefix === '076' ? '5' : '7', 'MailService' => 'USPS Ground Advantage (< 16 oz.)'],
                ],
            ], 200);
        });

        foreach (['priority' => ['lb', 10.0], 'ground_advantage' => ['oz', 20.0]] as $service => [$unit, $priceBase]) {
            for ($zone = 1; $zone <= 9; $zone++) {
                $rule = [
                    'basis' => 'conditional_max', 'volume_unit' => 'in3_lb', 'dim_divisor' => 139,
                    'volume_threshold' => 1728, 'dim_inches_rounding' => 'ceil',
                    'dim_rounding_increment' => $unit === 'lb' ? 1 : 16, 'dim_max_lb' => 70,
                    'max_actual_kg' => 31.7514659, 'max_billed' => $unit === 'lb' ? 70 : 1120,
                    'max_girth_cm' => 330.201, 'coverage_complete' => false,
                    'nonstandard_length_fees' => [
                        ['min_exclusive_in' => 22, 'max_inclusive_in' => 30, 'amount' => 4.5],
                        ['min_exclusive_in' => 30, 'max_inclusive_in' => 130, 'amount' => $service === 'priority' ? 21 : 10],
                    ],
                    'nonstandard_volume_threshold_in3' => 3456,
                    'nonstandard_volume_fee' => $service === 'priority' ? 35 : 21,
                    'oversized_length_girth_min_in' => 108, 'oversized_length_girth_max_in' => 130,
                ];
                if ($service === 'ground_advantage') {
                    $rule['oversized_amount'] = 90 + $zone;
                }
                $componentId = DB::table('logistics_rate_components')->insertGetId([
                    'version_id' => $id, 'component_key' => 'usps-'.$service.'-'.$zone,
                    'warehouse_code' => 'USPS-PUBLIC', 'carrier' => 'USPS', 'service' => $service,
                    'destination_country' => 'US', 'destination_zone' => (string) $zone,
                    'component_type' => 'transport', 'currency' => 'USD', 'weight_unit' => $unit,
                    'pricing_mode' => 'fixed_band', 'rule_spec' => json_encode($rule, JSON_THROW_ON_ERROR),
                    'source_sheet' => 'Synthetic USPS', 'source_cells' => 'A1:J2', 'review_status' => 'needs_review',
                ]);
                DB::table('logistics_rate_bands')->insert([
                    'component_id' => $componentId, 'sequence' => 1, 'min_weight' => 0,
                    'max_weight' => $unit === 'lb' ? 70 : 1120, 'min_inclusive' => false, 'max_inclusive' => true,
                    'fixed_amount' => $priceBase + $zone, 'source_cells' => 'A1:B2',
                ]);
            }
        }

        $sync = app(UspsZoneChartSyncService::class)->sync($id, '2026-11-30');
        $this->assertSame('2026-11-01', $sync['effective_date']);
        $this->assertSame('2026-12-30', $sync['valid_until']);
        $this->assertGreaterThanOrEqual(2, $sync['warehouse_count']);
        $this->assertNotEmpty($sync['skipped_warehouses']);
        $this->assertGreaterThan(0, $sync['zone_count']);
        $this->assertDatabaseHas('logistics_rate_zones', [
            'version_id' => $id, 'warehouse_code' => 'USPS-LA-TEST', 'service' => 'priority',
            'postal_start' => '09000', 'postal_end' => '09999', 'zone_label' => '7', 'review_status' => 'verified',
        ]);

        $estimator = app(FulfillmentPlanCostEstimator::class);
        $base = [...$this->request($id, ['weight_kg' => 0.5, 'dimensions_cm' => [10, 10, 10], 'item_count' => 1]),
            'carrier' => 'USPS', 'country' => 'US', 'postal_code' => '09000', 'as_of' => '2026-11-30'];
        $laPriority = $estimator->quoteDraftTransport([...$base, 'warehouse_code' => 'USPS-LA-TEST', 'service' => 'priority']);
        $this->assertSame('draft_estimate', $laPriority['status']);
        $this->assertSame('7', $laPriority['zone']);
        $this->assertSame('90703', $laPriority['origin_zip']);
        $this->assertEquals(17, $laPriority['reference_native_totals']['USD']);
        $laFiveDigitException = $estimator->quoteDraftTransport([...$base, 'warehouse_code' => 'USPS-LA-TEST',
            'service' => 'priority', 'postal_code' => '96700']);
        $this->assertSame('8', $laFiveDigitException['zone']);
        $this->assertEquals(18, $laFiveDigitException['reference_native_totals']['USD']);

        $laPriorityLarge = $estimator->quoteDraftTransport([...$base, 'warehouse_code' => 'USPS-LA-TEST',
            'service' => 'priority', 'packages' => [['weight_kg' => 0.5, 'weight_basis' => 'measured_packaged',
                'dimensions_cm' => [50, 50, 50], 'item_count' => 1, 'eligibility' => 'unknown']]]);
        $this->assertEquals(58, $laPriorityLarge['components'][0]['dimensional_weight']);
        $this->assertEquals(58, $laPriorityLarge['components'][0]['billable_weight']);
        $this->assertEquals(35, $laPriorityLarge['components'][0]['nonstandard_amount']);
        $this->assertEquals(52, $laPriorityLarge['reference_native_totals']['USD']);

        $laGroundUnder16 = $estimator->quoteDraftTransport([...$base, 'warehouse_code' => 'USPS-LA-TEST',
            'service' => 'ground_advantage', 'packages' => [['weight_kg' => 0.3, 'weight_basis' => 'measured_packaged',
                'dimensions_cm' => [10, 10, 10], 'item_count' => 1, 'eligibility' => 'unknown']]]);
        $this->assertSame('7', $laGroundUnder16['zone']);
        $this->assertEquals(27, $laGroundUnder16['reference_native_totals']['USD']);

        $laGroundOver16 = $estimator->quoteDraftTransport([...$base, 'warehouse_code' => 'USPS-LA-TEST',
            'service' => 'ground_advantage', 'packages' => [['weight_kg' => 1, 'weight_basis' => 'measured_packaged',
                'dimensions_cm' => [10, 10, 10], 'item_count' => 1, 'eligibility' => 'confirmed']]]);
        $this->assertSame('8', $laGroundOver16['zone']);
        $this->assertEquals(28, $laGroundOver16['reference_native_totals']['USD']);

        $laGroundOversized = $estimator->quoteDraftTransport([...$base, 'warehouse_code' => 'USPS-LA-TEST',
            'service' => 'ground_advantage', 'packages' => [['weight_kg' => 1, 'weight_basis' => 'measured_packaged',
                'dimensions_cm' => [80, 50, 50], 'item_count' => 1, 'eligibility' => 'unknown']]]);
        $this->assertTrue($laGroundOversized['components'][0]['oversized_price_applied']);
        $this->assertEquals(0, $laGroundOversized['components'][0]['nonstandard_amount']);
        $this->assertEquals(98, $laGroundOversized['reference_native_totals']['USD']);

        $this->assertDatabaseHas('logistics_rate_zones', ['version_id' => $id, 'warehouse_code' => 'USPS-NY-TEST', 'postal_start' => '100', 'postal_end' => '212', 'zone_label' => '2']);
        $nyPriority = $estimator->quoteDraftTransport([...$base, 'warehouse_code' => 'USPS-NY-TEST', 'service' => 'priority', 'postal_code' => '10001']);
        $this->assertSame('draft_estimate', $nyPriority['status'], json_encode($nyPriority));
        $this->assertSame('2', $nyPriority['zone']);
        $this->assertEquals(12, $nyPriority['reference_native_totals']['USD']);

        $missingOrigin = $estimator->quoteDraftTransport([...$base, 'warehouse_code' => 'USPS-NOZIP-TEST', 'service' => 'priority']);
        $this->assertSame('warehouse_origin_zip_missing', $missingOrigin['reason']);
        $expiredZone = $estimator->quoteDraftTransport([...$base, 'warehouse_code' => 'USPS-LA-TEST', 'service' => 'priority', 'as_of' => '2027-01-01']);
        $this->assertSame('usps_zone_chart_outside_validity', $expiredZone['reason']);
        $this->assertNull($laPriority['total_cny']);
        $this->assertFalse($laPriority['eligible_for_ranking']);
        $this->assertDatabaseCount('order_cost_entries', 0);
    }

    public function test_actual_usps_notice_123_original_when_available(): void
    {
        $path = getenv('BYL_USPS_NOTICE123_FILE');
        if (! $path || ! is_file($path)) {
            $this->markTestSkipped('Exact Owner-supplied USPS workbook is not committed.');
        }
        $this->assertSame('testing', app()->environment());
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $actor = $this->actor(['logistics.view', 'logistics.operate', 'system.permissions.manage']);
        $file = new UploadedFile($path, basename($path), null, null, true);
        $draft = app(LogisticsRateDraftService::class);
        $preview = $draft->preview($file);
        $this->assertSame('4674cc49fac54a6193e4f521b11138668a5d66d989aa88edc5a857757fe42645', $preview['sha256']);
        $this->assertSame([18, 1305, 0], [$preview['component_count'], $preview['band_count'], $preview['zone_count']]);
        $this->assertSame('2026-10-04', $preview['effective_from']);
        $this->assertSame('2027-01-16', $preview['effective_until']);
        $this->assertFalse($preview['approval_allowed']);
        $id = $draft->save($file, $preview['sha256'], null, null, $actor->id)['version_id'];
        $this->assertDatabaseHas('logistics_rate_versions', ['id' => $id, 'status' => 'draft', 'effective_from' => '2026-10-04', 'effective_until' => '2027-01-16']);
        $this->assertDatabaseCount('logistics_rate_bands', 1305);
        // Independently computed from all 1,305 original XLSX XML values, sorted by service/zone/band.
        $rows = DB::table('logistics_rate_bands as b')->join('logistics_rate_components as c', 'c.id', '=', 'b.component_id')
            ->where('c.version_id', $id)->orderBy('c.service')->orderBy('c.destination_zone')->orderBy('b.sequence')
            ->get(['c.service', 'c.destination_zone', 'b.sequence', 'b.max_weight', 'b.fixed_amount']);
        $canonical = $rows->map(fn ($r) => implode('|', [$r->service, $r->destination_zone, $r->sequence,
            number_format((float) $r->max_weight, 6, '.', ''), number_format((float) $r->fixed_amount, 2, '.', '')]))->implode("\n");
        $this->assertSame('1d2bffb818e683b732451ddf8358584766de505ff17eb1ee3da8c8aa815d9bea', hash('sha256', $canonical));

        $this->assertDatabaseCount('logistics_rate_zones', 0);
        $this->assertTrue($draft->save($file, $preview['sha256'], null, null, $actor->id)['duplicate']);
        $this->assertSame(0, $draft->preview($file)['counts']['changed']);
        $this->assertSame(18, DB::table('logistics_rate_components')->where('warehouse_code', 'USPS-PUBLIC')->count());
        $priorityRule = json_decode(DB::table('logistics_rate_components')->where('version_id', $id)->where('service', 'priority')->first()->rule_spec, true);
        $groundRule = json_decode(DB::table('logistics_rate_components')->where('version_id', $id)->where('service', 'ground_advantage')->first()->rule_spec, true);
        $this->assertEquals(1, $priorityRule['dim_rounding_increment']);
        $this->assertEquals(16, $groundRule['dim_rounding_increment']);
        $this->assertEquals(139, $priorityRule['dim_divisor']);
        $this->assertEquals(4.5, $priorityRule['nonstandard_length_fees'][0]['amount']);
        $this->assertEquals(35, $priorityRule['nonstandard_volume_fee']);
        $this->assertEquals(112.94, $groundRule['oversized_amount']);
        $this->assertEquals(21, $groundRule['nonstandard_volume_fee']);
        $this->assertDatabaseCount('order_cost_entries', 0);
    }

    public function test_logistics_module_allows_draft_import_but_not_rate_approval(): void
    {
        $actor = $this->actor(['module.logistics']);
        $this->actingAs($actor)->get('/logistics/rates')->assertOk()->assertInertia(fn (Assert $p) => $p->where('canImport', true)->where('canApprove', false));
        $file = $this->fixture();
        try {
            $preview = $this->post('/logistics/rates/preview', ['file' => $file], ['Accept' => 'application/json'])->assertOk()->json();
            $id = $this->post('/logistics/rates/draft', ['file' => $file, 'sha256' => $preview['sha256'], 'effective_from' => '2025-05-05'], ['Accept' => 'application/json'])->assertOk()->json('version_id');
            $this->postJson('/logistics/rates/'.$id.'/approve-germany-domestic', [])->assertForbidden();
        } finally {
            unlink($file->getPathname());
        }
    }

    public function test_page_permission_and_draft_import_preview_diff_and_download(): void
    {
        $viewer = $this->actor(['logistics.view']);
        $logistics = $this->actor(['module.logistics']);
        $admin = $this->actor(['logistics.view', 'logistics.operate', 'system.permissions.manage']);
        $none = $this->actor([]);
        $this->actingAs($none)->get('/logistics/rates')->assertForbidden();
        $this->actingAs($viewer)->get('/logistics/rates')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Logistics/RateCenter/Index')->where('canImport', false)->where('canApprove', false));
        $this->actingAs($logistics)->get('/logistics/rates')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Logistics/RateCenter/Index')->where('canImport', true)->where('canApprove', false));
        $this->actingAs($admin)->get('/logistics/rates')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Logistics/RateCenter/Index')->where('canImport', true)->where('canApprove', true));
        $this->actingAs($viewer)->postJson('/logistics/rates/preview', [])->assertForbidden();
        $restricted = $this->actor(['logistics.view', 'logistics.operate']);
        $this->actingAs($restricted)->get('/logistics/rates')->assertOk()->assertInertia(fn (Assert $p) => $p->where('canImport', false)->where('canApprove', false));
        $this->actingAs($restricted)->postJson('/logistics/rates/preview', [])->assertForbidden();
        $this->actingAs($restricted)->postJson('/logistics/rates/draft', [])->assertForbidden();
        $file = $this->fixture();
        try {
            $preview = $this->actingAs($logistics)->post('/logistics/rates/preview', ['file' => $file], ['Accept' => 'application/json'])->assertOk()
                ->assertJsonPath('band_count', 14)->assertJsonPath('approval_allowed', false)->json();
            $this->assertDatabaseCount('logistics_rate_versions', 0);
            $save = $this->actingAs($logistics)->post('/logistics/rates/draft', ['file' => $file, 'sha256' => $preview['sha256'], 'effective_from' => '2025-05-05'], ['Accept' => 'application/json'])->assertOk()->json();
            $id = $save['version_id'];
            $this->assertDatabaseHas('logistics_rate_versions', ['id' => $id, 'status' => 'draft', 'approved_by' => null]);
            $this->assertDatabaseCount('logistics_rate_bands', 14);
            $this->assertDatabaseCount('logistics_rate_components', 2);
            $this->actingAs($admin)->get('/logistics/rates?view=bands&version_id='.$id)->assertOk()->assertInertia(fn (Assert $p) => $p->component('Logistics/RateCenter/Index')->where('rows.total', 14)->where('selectedVersion.status', 'draft'));
            $this->actingAs($viewer)->get('/logistics/rates/'.$id.'/original')->assertOk()->assertDownload('synthetic-germany.xlsx');
            $this->actingAs($admin)->post('/logistics/rates/draft', ['file' => $file, 'sha256' => $preview['sha256']], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('duplicate', true);
            $this->assertDatabaseCount('logistics_rate_versions', 1);
            $changed = $this->fixture(4.12);
            try {
                $diff = app(LogisticsRateDraftService::class)->preview($changed);
                $this->assertSame(1, $diff['counts']['changed']);
                $this->assertSame(15, $diff['counts']['unchanged']);
                $this->assertSame($id, $diff['previous_version_id']);
                $this->assertSame('3.820000', $diff['changes'][0]['old']['fixed']);
                $this->assertSame('4.120000', $diff['changes'][0]['new']['fixed']);
                $this->actingAs($admin)->post('/logistics/rates/draft', ['file' => $changed, 'sha256' => $diff['sha256'], 'previous_version_id' => $id], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('duplicate', false);
                $this->assertDatabaseCount('logistics_rate_versions', 2);
            } finally {
                unlink($changed->getPathname());
            }
        } finally {
            unlink($file->getPathname());
        }
    }

    public function test_fourpx_rate_file_can_be_uploaded_by_logistics_as_source_only_draft(): void
    {
        $logistics = $this->actor(['module.logistics']);
        $viewer = $this->actor(['logistics.view']);
        $file = $this->fourPxSourceFixture();

        try {
            $preview = $this->actingAs($logistics)->post('/logistics/rates/preview', ['file' => $file], ['Accept' => 'application/json'])
                ->assertOk()
                ->assertJsonPath('book_key', 'fourpx_source')
                ->assertJsonPath('source_only', true)
                ->assertJsonPath('component_count', 0)
                ->assertJsonPath('band_count', 0)
                ->assertJsonPath('zone_count', 0)
                ->assertJsonPath('approval_allowed', false)
                ->json();

            $saved = $this->actingAs($logistics)->post('/logistics/rates/draft', [
                'file' => $file, 'sha256' => $preview['sha256'],
            ], ['Accept' => 'application/json'])->assertOk()->json();
            $id = $saved['version_id'];

            $this->assertDatabaseHas('logistics_rate_versions', ['id' => $id, 'status' => 'draft', 'effective_from' => null, 'approved_by' => null]);
            $this->assertDatabaseHas('logistics_rate_books', ['key' => 'fourpx_source', 'supplier_name' => '4PX']);
            $this->assertDatabaseCount('logistics_rate_components', 0);
            $this->assertDatabaseCount('logistics_rate_bands', 0);
            $this->assertDatabaseCount('logistics_rate_zones', 0);
            $this->assertDatabaseCount('order_cost_entries', 0);

            $this->actingAs($logistics)->postJson('/logistics/rates/'.$id.'/approve-germany-domestic', [])->assertForbidden();
            $this->actingAs($viewer)->get('/logistics/rates/'.$id.'/original')->assertOk()->assertDownload('4PX-2026-11-30-Rate.xlsx');
        } finally {
            unlink($file->getPathname());
        }
    }

    public function test_versioned_quote_contract_with_source_based_isolated_dhl_fixture(): void
    {
        $actor = $this->actor(['logistics.view', 'logistics.operate', 'system.permissions.manage']);
        $id = $this->saveFixture($actor);
        $estimator = app(FulfillmentPlanCostEstimator::class);
        $request = $this->request($id);
        $this->assertSame('rate_version_not_approved', $estimator->quoteVersioned($request)['reason']);
        // Synthetic test-only approval of a bounded fixture. No real supplier version is activated.
        DB::table('logistics_rate_versions')->where('id', $id)->update(['status' => 'approved', 'approved_at' => now(), 'approved_by' => $actor->id]);
        foreach (DB::table('logistics_rate_components')->where('version_id', $id)->get() as $component) {
            $rule = json_decode($component->rule_spec, true);
            $rule['coverage_complete'] = true;
            DB::table('logistics_rate_components')->where('id', $component->id)->update(['rule_spec' => json_encode($rule), 'review_status' => 'verified']);
        }
        app(FxReferenceSettingsService::class)->save(['USD' => 7.5, 'EUR' => 8], ['USD' => false, 'EUR' => false], null);
        $quote = $estimator->quoteVersioned($request);
        $this->assertSame('ready', $quote['status']);
        $this->assertEqualsWithDelta(5.5346, $quote['native_totals']['EUR'], 0.000001);
        $this->assertEqualsWithDelta(44.2768, $quote['total_cny'], 0.000001);
        $this->assertEqualsWithDelta(3.9346, $quote['components'][0]['amount'], 0.000001);
        $this->assertEqualsWithDelta(1.6, $quote['components'][1]['amount'], 0.000001);
        $request['handling_policy'] = 'internal';
        $quote = $estimator->quoteVersioned($request);
        $this->assertEqualsWithDelta(4.7346, $quote['native_totals']['EUR'], 0.000001);
        $this->assertEqualsWithDelta(1, $quote['native_totals']['USD'], 0.000001);
        $this->assertEqualsWithDelta(45.3768, $quote['total_cny'], 0.000001);
        $request = $this->request($id, ['weight_kg' => 2.232, 'dimensions_cm' => [39, 25.5, 18.7], 'item_count' => 1]);
        $quote = $estimator->quoteVersioned($request);
        $this->assertSame('ready', $quote['status']);
        $this->assertEqualsWithDelta(3, $quote['components'][0]['billable_weight'], 0.000001);
        $this->assertEqualsWithDelta(3.099525, $quote['components'][1]['dimensional_weight'], 0.000001);
        $this->assertEqualsWithDelta(5.5981, $quote['native_totals']['EUR'], 0.000001);
        $request = $this->request($id, ['weight_kg' => 1, 'weight_basis' => 'bare', 'item_count' => 1]);
        $quote = $estimator->quoteVersioned($request);
        $this->assertEqualsWithDelta(1.2, $quote['components'][0]['gross_weight_kg'], 0.000001);
        $this->assertEqualsWithDelta(2, $quote['components'][0]['billable_weight'], 0.000001);
        $this->assertSame('missing_dimensions', $estimator->quoteVersioned($this->request($id, ['dimensions_cm' => [20, 15, 0]]))['reason']);
        $this->assertSame('eligibility_unconfirmed', $estimator->quoteVersioned($this->request($id, ['eligibility' => 'unknown']))['reason']);
        $this->assertSame('rate_scope_missing', $estimator->quoteVersioned([...$this->request($id), 'warehouse_code' => 'US-NY'])['reason']);
        $this->assertSame('rate_version_outside_effective_dates', $estimator->quoteVersioned([...$this->request($id), 'as_of' => '2025-05-04'])['reason']);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('logistics_rate_versions', 1);
        $this->assertSame('ready', $this->actingAs($actor)->postJson('/logistics/rates/quote', $this->request($id))->assertOk()->json('status'));
    }

    public function test_scoped_approval_rejects_missing_confirmation_and_preserves_history(): void
    {
        $actor = $this->actor(['logistics.view', 'logistics.operate', 'system.permissions.manage']);
        $viewer = $this->actor(['logistics.view']);
        $id = $this->saveFixture($actor);
        $version = DB::table('logistics_rate_versions')->find($id);
        $source = DB::table('logistics_rate_source_files')->find($version->source_file_id);
        $url = '/logistics/rates/'.$id.'/approve-germany-domestic';
        $approval = ['sha256' => $source->sha256, 'evidence' => 'Synthetic supplier scope and rule verification for test only',
            'confirm_contract' => true, 'confirm_rules' => true, 'confirm_restrictions' => true];
        $this->actingAs($viewer)->postJson($url, $approval)->assertForbidden();
        $this->actingAs($actor)->postJson($url, [...$approval, 'confirm_rules' => false])->assertUnprocessable();
        $this->actingAs($actor)->postJson($url, [...$approval, 'sha256' => str_repeat('0', 64)])->assertUnprocessable();
        $this->assertDatabaseHas('logistics_rate_versions', ['id' => $id, 'status' => 'draft']);
        $this->assertSame(0, DB::table('logistics_rate_components')->where('review_status', 'verified')->count());
        app(FxReferenceSettingsService::class)->save(['EUR' => 8, 'USD' => 7.5], ['EUR' => false, 'USD' => false], null);
        $estimator = app(FulfillmentPlanCostEstimator::class);
        $draft = $estimator->quoteDraftTransport($this->request($id));
        $this->assertSame('draft_estimate', $draft['status']);
        $this->assertFalse($draft['eligible_for_ranking']);
        $this->assertNull($draft['total_cny']);
        $this->assertNull($draft['native_totals']);
        $this->assertEqualsWithDelta(3.9346, $draft['reference_native_totals']['EUR'], 0.000001);
        $this->assertCount(1, $draft['components']);
        $this->actingAs($viewer)->postJson('/logistics/rates/quote', [...$this->request($id), 'mode' => 'draft_transport'])->assertOk()->assertJsonPath('status', 'draft_estimate');
        $this->assertSame('rate_version_not_approved', $estimator->quoteVersioned($this->request($id))['reason']);
        $this->actingAs($actor)->postJson($url, $approval)->assertOk()->assertJsonPath('status', 'approved');
        $this->assertSame('ready', $estimator->quoteVersioned($this->request($id))['status']);
        $this->assertSame('draft_rate_version_required', $estimator->quoteDraftTransport($this->request($id))['reason']);
        $this->assertDatabaseHas('logistics_rate_versions', ['id' => $id, 'status' => 'approved', 'approved_by' => $actor->id]);
        $this->actingAs($actor)->postJson($url, $approval)->assertUnprocessable();
        $file = $this->fixture(4.12);
        try {
            $service = app(LogisticsRateDraftService::class);
            $diff = $service->preview($file);
            $this->assertSame(1, $diff['counts']['changed']);
            $newId = $service->save($file, $diff['sha256'], $id, '2026-11-01', $actor->id)['version_id'];
            $newApproval = [...$approval, 'sha256' => $diff['sha256']];
            $this->actingAs($actor)->postJson('/logistics/rates/'.$newId.'/approve-germany-domestic', $newApproval)->assertOk();
            $this->assertDatabaseHas('logistics_rate_versions', ['id' => $id, 'status' => 'approved', 'effective_until' => '2026-10-31']);
            $this->assertSame('rate_version_outside_effective_dates', $estimator->quoteVersioned([...$this->request($id), 'as_of' => '2026-11-01'])['reason']);
            $this->assertSame('ready', $estimator->quoteVersioned([...$this->request($newId), 'as_of' => '2026-11-01'])['status']);
        } finally {
            unlink($file->getPathname());
        }
    }

    public function test_supplier_rule_values_are_read_from_new_workbook_not_frozen_constants(): void
    {
        $actor = $this->actor(['logistics.view', 'logistics.operate', 'system.permissions.manage']);
        $id = $this->saveFixture($actor);
        $file = $this->fixture(3.82, 4, 7000, 0.9);
        try {
            $service = app(LogisticsRateDraftService::class);
            $preview = $service->preview($file);
            $this->assertGreaterThan(0, $preview['counts']['changed']);
            $newId = $service->save($file, $preview['sha256'], $id, '2026-11-01', $actor->id)['version_id'];
            $rows = DB::table('logistics_rate_components')->where('version_id', $newId)->get();
            $this->assertEquals(4, json_decode($rows->firstWhere('component_type', 'transport')->rule_spec, true)['fuel_percent']);
            $handling = $rows->firstWhere('component_type', 'handling');
            $this->assertEquals(7000, json_decode($handling->rule_spec, true)['dim_divisor']);
            $this->assertEqualsWithDelta(0.9, (float) DB::table('logistics_rate_bands')->where('component_id', $handling->id)->first()->per_extra_item_amount, 0.000001);
            $this->assertDatabaseHas('logistics_rate_versions', ['id' => $newId, 'status' => 'draft']);
        } finally {
            unlink($file->getPathname());
        }
    }

    public function test_postal_reader_preserves_text_and_does_not_execute_or_read_formula_cells(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'erp-postal-');
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet()->setTitle('邮编分区');
        $sheet->setCellValue('L1', '【澳大利亚】分区邮编');
        $sheet->setCellValueExplicit('M3', '0200', DataType::TYPE_STRING);
        $sheet->setCellValue('M4', '=1+1');
        $sheet->setCellValue('Z3', 'not requested');
        try {
            $writer = new Xlsx($book);
            $writer->setPreCalculateFormulas(false);
            $writer->save($path);
            $result = (new LogisticsRatePostalEvidenceReader)->read($path, '邮编分区', ['L', 'M'], 10);
            $this->assertSame('0200', $result['M3']);
            $this->assertSame('【澳大利亚】分区邮编', $result['L1']);
            $this->assertArrayNotHasKey('M4', $result);
            $this->assertArrayNotHasKey('Z3', $result);
        } finally {
            $book->disconnectWorksheets();
            unlink($path);
        }
    }

    public function test_real_1123_draft_zone_bindings_and_source_specific_fees_when_available(): void
    {
        $path = getenv('BYL_SPEEDA_SD_FILE');
        if (! $path || ! is_file($path)) {
            $this->markTestSkipped('Private 1123 supplier workbook is not committed to Git.');
        }
        $this->assertSame('testing', app()->environment());
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->assertSame('e7edd7f11d32773a9761122c5a08bebac8128cbf22075cc641d475e4e96caef6', hash_file('sha256', $path));
        $actor = $this->actor(['logistics.view', 'logistics.operate', 'system.permissions.manage']);
        $file = new UploadedFile($path, '司沃康报价20261123新增SD标准-特货.xlsx', null, null, true);
        $service = app(LogisticsRateDraftService::class);
        $preview = $service->preview($file);
        $id = $service->save($file, $preview['sha256'], $preview['previous_version_id'], '2026-11-23', $actor->id)['version_id'];
        $estimator = app(FulfillmentPlanCostEstimator::class);
        $base = [...$this->request($id, ['weight_kg' => 0.5, 'dimensions_cm' => [20, 15, 10], 'item_count' => 1]),
            'warehouse_code' => 'FACTORY', 'carrier' => 'SPEEDA', 'as_of' => '2026-12-01'];

        foreach ([
            ['AU', '0800', 'sd_standard_battery', '澳大利亚-4区'],
            ['AU', '0800', 'sd_economy_battery', '澳大利亚-3区'],
            ['AU', '0200', 'sd_standard_general', '澳大利亚-2区'],
            ['PH', '1000', 'sd_standard_battery', '马尼拉大都会'],
            ['PH', '1083', 'sd_standard_general', '其他区域'],
            ['MY', '01000', 'sd_standard_battery', '西马'],
            ['MY', '87000', 'sd_standard_general', '东马'],
        ] as [$country, $postal, $channel, $zone]) {
            $q = $estimator->quoteDraftTransport([...$base, 'country' => $country, 'postal_code' => $postal, 'service' => $channel]);
            $this->assertSame('draft_estimate', $q['status'], json_encode($q, JSON_UNESCAPED_UNICODE));
            $this->assertSame($zone, $q['zone']);
            $this->assertFalse($q['eligible_for_ranking']);
            $this->assertNull($q['total_cny']);
            $line = $q['components'][0];
            $this->assertEqualsWithDelta(0.5, $line['billable_weight'], 0.000001);
            $band = DB::table('logistics_rate_bands')->find($line['band_id']);
            $this->assertEqualsWithDelta((float) $band->fixed_amount + 0.5 * (float) $band->per_weight_amount, $q['reference_native_totals']['CNY'], 0.000001);
        }
        $this->assertSame('postal_rate_excluded', $estimator->quoteDraftTransport([...$base, 'country' => 'AU', 'postal_code' => '9800', 'service' => 'sd_standard_battery'])['reason']);
        $this->assertSame('postal_code_invalid', $estimator->quoteDraftTransport([...$base, 'country' => 'AU', 'postal_code' => '200', 'service' => 'sd_standard_battery'])['reason']);
        $this->assertSame('postal_rate_excluded', $estimator->quoteDraftTransport([...$base, 'country' => 'KR', 'postal_code' => '00000', 'service' => 'sd_standard_battery'])['reason']);
        $remote = $estimator->quoteDraftTransport([...$base, 'country' => 'KR', 'postal_code' => '22300', 'service' => 'sd_standard_battery']);
        $this->assertSame('draft_estimate', $remote['status'], json_encode($remote, JSON_UNESCAPED_UNICODE));
        $this->assertEquals(30, $remote['components'][0]['nonstandard_amount']);
        $us = [...$base, 'country' => 'US', 'postal_code' => '10001', 'service' => 'sd_standard_special'];
        $us['packages'][0]['dimensions_cm'] = [40, 25, 20];
        $sized = $estimator->quoteDraftTransport($us);
        $this->assertSame('draft_estimate', $sized['status']);
        $this->assertEqualsWithDelta(2.5, $sized['components'][0]['billable_weight'], 0.000001);
        $this->assertEquals(20, $sized['components'][0]['nonstandard_amount']);
        $us['packages'][0]['dimensions_cm'] = [50, 25, 20];
        $this->assertSame('package_dimensions_outside_rule', $estimator->quoteDraftTransport($us)['reason']);
        $this->assertSame('supplier_catalog_restriction', $estimator->quoteDraftTransport([...$base, 'country' => 'US', 'postal_code' => '10001', 'service' => 'sd_economy_battery'])['reason']);
        $eu = [...$base, 'country' => 'DE', 'postal_code' => '10115', 'service' => 'sd_europe_tax_battery'];
        $eu['packages'][0]['declared_value'] = 50;
        $eu['packages'][0]['declared_currency'] = 'EUR';
        $eu['packages'][0]['vat_mode'] = 'supplier_prepay';
        $eu['packages'][0]['verified_supplier_vat_percent'] = 19;
        $q = $estimator->quoteDraftTransport($eu);
        $this->assertSame('draft_estimate', $q['status'], json_encode($q, JSON_UNESCAPED_UNICODE));
        $this->assertSame('duty_included_vat_excluded_unrounded', $q['coverage']);
        $this->assertEquals(68, $q['reference_native_totals']['CNY']); // H5: 27 + .5*82
        $this->assertEquals(10.5, $q['tax_references'][0]['carrier_vat_reference']);
        $this->assertNull($q['total_cny']);
        $this->assertFalse($q['eligible_for_ranking']);
        $eu['packages'][0]['vat_mode'] = 'ioss_confirmed';
        $this->assertEquals(0, $estimator->quoteDraftTransport($eu)['tax_references'][0]['carrier_vat_reference']);
        $eu['packages'][0]['declared_value'] = 150;
        $this->assertSame('declared_value_outside_rule', $estimator->quoteDraftTransport($eu)['reason']);
        $eu['packages'][0]['declared_value'] = 50;
        $this->assertSame('postal_rate_excluded', $estimator->quoteDraftTransport([...$eu, 'country' => 'ES', 'postal_code' => '07001'])['reason']);
        $this->assertSame('postal_rate_excluded', $estimator->quoteDraftTransport([...$eu, 'country' => 'PT', 'postal_code' => '9000'])['reason']);
        $ro = $estimator->quoteDraftTransport([...$eu, 'country' => 'RO', 'postal_code' => '010001']);
        $this->assertSame('draft_estimate', $ro['status']);
        $this->assertEquals(42, $ro['components'][0]['nonstandard_amount']);
        $small = [...$base, 'country' => 'SG', 'postal_code' => '238801', 'service' => 'sd_small'];
        $small['packages'][0]['weight_kg'] = 0.5001;
        $small['packages'][0]['declared_value'] = 50;
        $small['packages'][0]['declared_currency'] = 'SGD';
        $q = $estimator->quoteDraftTransport($small);
        $this->assertSame('draft_estimate', $q['status'], json_encode($q, JSON_UNESCAPED_UNICODE));
        $this->assertSame('actual_weight_scenario_only', $q['coverage']);
        $this->assertEquals(0.501, $q['components'][0]['billable_weight']);
        $this->assertEqualsWithDelta(25.6 + 0.501 * 46, $q['reference_native_totals']['CNY'], 0.000001);
        $this->assertSame('ddu_recipient_pays', $q['tax_references'][0]['scope']);
        $this->assertNull($q['tax_references'][0]['carrier_vat_reference']);
        $small['packages'][0]['weight_kg'] = 2;
        $this->assertSame('package_weight_outside_rule', $estimator->quoteDraftTransport($small)['reason']);
        $small['packages'][0]['weight_kg'] = 1;
        $small['packages'][0]['dimensions_cm'] = [60, 20, 11];
        $this->assertSame('package_dimensions_outside_rule', $estimator->quoteDraftTransport($small)['reason']);

        $this->assertDatabaseHas('logistics_rate_versions', ['id' => $id, 'status' => 'draft']);
        $this->assertDatabaseCount('order_cost_entries', 0);
    }

    public function test_real_supplier_files_are_preserved_as_drafts_when_local_sources_are_available(): void
    {
        $dir = getenv('BYL_RATE_SOURCE_DIR');
        if (! $dir || ! is_dir($dir)) {
            $this->markTestSkipped('Private original supplier files are not committed to Git.');
        }
        $this->assertSame('testing', app()->environment());
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $actor = $this->actor(['logistics.view', 'logistics.operate', 'system.permissions.manage']);
        $service = app(LogisticsRateDraftService::class);
        $expected = ['tianyun_de' => [34, 46, 0], 'speeda_us' => [29, 1854, 6944], 'speeda_sd' => [389, 875, 28332], 'territory_evidence' => [0, 0, 0]];
        $files = glob($dir.'/*.{xlsx,xls}', GLOB_BRACE);
        $this->assertCount(4, $files);
        foreach ($files as $path) {
            $file = new UploadedFile($path, basename($path), null, null, true);
            $preview = $service->preview($file);
            $this->assertSame($expected[$preview['book_key']], [$preview['component_count'], $preview['band_count'], $preview['zone_count']]);
            $this->assertFalse($preview['approval_allowed']);
            $effective = ['tianyun_de' => '2025-05-05', 'speeda_us' => '2026-05-01', 'speeda_sd' => '2026-11-23', 'territory_evidence' => null][$preview['book_key']];
            $id = $service->save($file, $preview['sha256'], $preview['previous_version_id'], $effective, $actor->id)['version_id'];
            $this->assertDatabaseHas('logistics_rate_versions', ['id' => $id, 'status' => 'draft']);
            $again = $service->preview($file);
            $this->assertSame(0, $again['counts']['changed']);
            $this->assertSame(0, $again['counts']['added']);
            $this->assertSame(0, $again['counts']['removed']);
            $this->assertTrue($service->save($file, $again['sha256'], $again['previous_version_id'], null, $actor->id)['duplicate']);
        }
        $this->assertDatabaseCount('logistics_rate_source_files', 4);
        $this->assertDatabaseCount('logistics_rate_versions', 4);
        $this->assertDatabaseCount('logistics_rate_components', 452);
        $this->assertDatabaseCount('logistics_rate_bands', 2775);
        $this->assertDatabaseCount('logistics_rate_zones', 35276);
        $this->assertSame(0, DB::table('logistics_rate_versions')->where('status', 'approved')->count());
        $international = DB::table('logistics_rate_components')->where('component_key', 'de.dhl.international.fr')->first();
        $this->assertSame('review_required', json_decode($international->rule_spec, true)['basis']);
        $frBand = DB::table('logistics_rate_bands')->where('component_id', $international->id)->first();
        $this->assertEqualsWithDelta(0.5345, (float) $frBand->per_weight_amount, 0.000001);
        $this->assertEqualsWithDelta(8.0205, (float) $frBand->fixed_amount, 0.000001);
        $this->assertStringContainsString('0.001', json_decode($frBand->raw_values, true)['formula_header']);
        $us = DB::table('logistics_rate_components')->where('service', 'sd_standard_special')->where('destination_country', 'US')->first();
        $usBand = DB::table('logistics_rate_bands')->where('component_id', $us->id)->orderBy('sequence')->first();
        $this->assertEqualsWithDelta(134, (float) $usBand->per_weight_amount, 0.000001);
        $this->assertEqualsWithDelta(27, (float) $usBand->fixed_amount, 0.000001);
        $this->assertSame(8000, json_decode($us->rule_spec, true)['dim_divisor']);
        $za = DB::table('logistics_rate_components')->where('service', 'sd_standard_general')->where('destination_country', 'ZA')->first();
        $zaRule = json_decode($za->rule_spec, true);
        $this->assertSame(6000, $zaRule['dim_divisor']);
        $this->assertCount(3, $zaRule['rounding_tiers']);
        $this->assertDatabaseHas('logistics_rate_components', ['warehouse_code' => 'US-NY', 'carrier' => 'USPS', 'service' => 'ground_advantage']);
        $this->assertDatabaseHas('logistics_rate_components', ['warehouse_code' => 'SPEEDA-US-LA', 'carrier' => 'USPS', 'service' => 'ground_advantage']);
        $this->assertSame(0, DB::table('logistics_rate_components')->where('warehouse_code', 'US-LA')->count());
        $this->assertDatabaseHas('logistics_rate_zones', ['service' => 'evidence.au_zone_a', 'postal_start' => '0200', 'zone_label' => '澳大利亚-2区', 'review_status' => 'needs_review']);
        $this->assertDatabaseHas('logistics_rate_zones', ['service' => 'evidence.us_island', 'postal_start' => '00602', 'review_status' => 'needs_review']);
        $this->assertSame('rate_version_not_approved', app(FulfillmentPlanCostEstimator::class)->quoteVersioned([...$this->request((int) $us->version_id), 'warehouse_code' => 'FACTORY', 'carrier' => 'SPEEDA', 'service' => 'sd_standard_special', 'country' => 'US', 'postal_code' => '10001'])['reason']);
        $estimator = app(FulfillmentPlanCostEstimator::class);
        $request = [...$this->request((int) $us->version_id, ['weight_kg' => 0.08, 'dimensions_cm' => [16, 11, 2], 'item_count' => 1]),
            'warehouse_code' => 'FACTORY', 'carrier' => 'SPEEDA', 'service' => 'sd_standard_special', 'country' => 'US', 'postal_code' => '10001', 'as_of' => '2026-11-23'];
        $trial = $estimator->quoteDraftTransport($request);
        $this->assertSame('draft_estimate', $trial['status']);
        $this->assertNull($trial['total_cny']);
        foreach (['sd_economy_battery' => 'A108', 'sd_standard_general' => 'A390', 'sd_economy_general' => 'A119'] as $restrictedService => $cell) {
            $restricted = DB::table('logistics_rate_components')->where('service', $restrictedService)->where('destination_country', 'US')->first();
            $this->assertSame($cell, json_decode($restricted->rule_spec, true)['catalog_restriction_source_cell']);
            $blocked = $estimator->quoteDraftTransport([...$request, 'service' => $restrictedService]);
            $this->assertSame('supplier_catalog_restriction', $blocked['reason']);
            $this->assertNull($blocked['total_cny']);
        }

        $this->assertEqualsWithDelta(37.72, $trial['reference_native_totals']['CNY'], 0.000001);
        $this->assertSame('C3:E3', $trial['components'][0]['source_cells']);
        $zaTrial = $estimator->quoteDraftTransport([...$request, 'service' => 'sd_standard_general', 'country' => 'ZA', 'postal_code' => '8001',
            'packages' => [['weight_kg' => 2.001, 'weight_basis' => 'measured_packaged', 'dimensions_cm' => [20, 15, 10], 'item_count' => 1, 'eligibility' => 'confirmed']]]);
        $this->assertSame('draft_estimate', $zaTrial['status']);
        $this->assertEqualsWithDelta(2.5, $zaTrial['components'][0]['billable_weight'], 0.000001);
        $this->assertDatabaseHas('logistics_rate_versions', ['id' => $us->version_id, 'status' => 'draft']);

    }
}
