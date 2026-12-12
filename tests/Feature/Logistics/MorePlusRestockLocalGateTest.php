<?php

namespace Tests\Feature\Logistics;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Inventory\Application\WarehouseRestockDocumentJobService;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** Local-only tests of DB gate and queue. No provider connection. */
final class MorePlusRestockLocalGateTest extends TestCase
{
    use RefreshDatabase;

    private int $id;

    private User $operator;

    private string $snapshot;

    protected function setUp(): void
    {
        parent::setUp();
        self::assertSame('sqlite', DB::getDriverName());
        self::assertSame(':memory:', DB::connection()->getDatabaseName());
        Http::preventStrayRequests();
        Http::fake([]);
        $this->operator = User::factory()->create(['is_active' => true]);
        Gate::define('logistics.view', fn () => true);
        Gate::define('logistics.operate', fn () => true);
        $this->actingAs($this->operator);
        $w = Warehouse::query()->where('code', 'US-LA')->sole();
        DB::table('products')->insert(['id' => 101, 'sku' => 'TEST-A', 'name' => 'Fixture A', 'is_active' => true, 'has_battery' => false]);
        $s = ['reference' => 'TEST-ONLY-RESTOCK', 'warehouse_id' => $w->id, 'transport_mode' => 'sea', 'document_date' => '2026-12-12', 'warehouse' => ['country_code' => 'US'], 'lines' => [
            ['product_id' => 101, 'sku' => 'TEST-A', 'warehouse_sku' => 'TEST-A', 'warehouse_sku_verified' => true, 'actual_qty' => 7]],
            'cartons' => [['carton_no' => 1, 'weight_kg' => 10, 'length_cm' => 50, 'width_cm' => 40, 'height_cm' => 30, 'lines' => [['product_id' => 101, 'qty' => 7]]]]];
        $this->snapshot = json_encode($s, JSON_THROW_ON_ERROR);
        $this->id = DB::table('independent_restock_orders')->insertGetId(['reference' => $s['reference'], 'warehouse_id' => $w->id, 'transport_mode' => 'sea', 'status' => 'final', 'current_revision' => 2, 'draft_payload' => $this->snapshot, 'created_by' => $this->operator->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('independent_restock_versions')->insert(['order_id' => $this->id, 'version' => 2, 'payload' => $this->snapshot, 'actor_id' => $this->operator->id, 'created_at' => now()]);
    }

    public function test_workspace_hidden_by_default_and_operator_permission(): void
    {
        config(['shipout.production_restock_workspace_enabled' => false]);
        $base = '/logistics/independent-restock/'.$this->id.'/moreplus-inbound';
        $this->getJson($base)->assertNotFound();
        config(['shipout.production_restock_workspace_enabled' => true]);
        $this->getJson($base)->assertOk()->assertJsonPath('bound', false)->assertJsonPath('create_enabled', false);
        Gate::define('logistics.operate', fn () => false);
        $this->postJson($base.'/preview')->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_queue_refuses_missing_binding_even_if_preview_jobs_enabled(): void
    {
        config(['shipout.production_restock_preview_jobs_enabled' => true]);
        $this->expectException(HttpException::class);
        try {
            app(WarehouseRestockDocumentJobService::class)->requestIndependentBlueLabels($this->id, $this->operator, ['TEST-A' => 'TEST-A'], true);
        } finally {
            $this->assertDatabaseCount('warehouse_restock_document_jobs', 0);
            Http::assertNothingSent();
        }
    }

    public function test_queue_uses_exact_erp_sku_after_local_fixture_binding(): void
    {
        config(['shipout.production_restock_preview_jobs_enabled' => true]);
        // Synthetic local DB evidence only; do not treat as proof of provider access.
        $w = json_decode($this->snapshot, true)['warehouse_id'];
        $hash = hash('sha256', $this->snapshot);
        DB::table('moreplus_restock_inbounds')->insert(['order_id' => $this->id, 'warehouse_id' => $w, 'reference' => 'TEST-ONLY-RESTOCK', 'inbound_id' => '10001', 'inbound_no' => 'IB-TEST-1',
            'snapshot_hash' => $hash, 'payload_hash' => hash('sha256', '{}'), 'request_payload' => '{}', 'proof' => '{}', 'label_sha256' => hash('sha256', 'fixture'),
            'label_pdf_base64' => base64_encode('fixture'), 'operator_id' => $this->operator->id, 'created_at' => now(), 'updated_at' => now()]);
        $svc = app(WarehouseRestockDocumentJobService::class);
        $a = $svc->requestIndependentBlueLabels($this->id, $this->operator, ['TEST-A' => 'TEST-A'], true);
        $b = $svc->requestIndependentBlueLabels($this->id, $this->operator, ['TEST-A' => 'TEST-A'], true);
        self::assertSame($a['job']->reference, $b['job']->reference);
        self::assertFalse($b['created']);
        self::assertNull($svc->claimNext('legacy-worker'));
        $job = $svc->claimNext('bt94-worker', true);
        self::assertSame('TEST-A', $job->payload['items'][0]['label_sku']);
        self::assertArrayNotHasKey('barcode_contract', $job->payload);
        $this->assertDatabaseCount('warehouse_restock_document_jobs',1);
        Http::assertNothingSent();
    }
}
