<?php

namespace Tests\Feature\Logistics;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Inventory\Application\IndependentRestock\Supply;
use App\Modules\Inventory\Application\WarehouseRestockDocumentJobService;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Logistics\Application\Xlwms\DeRestockContract;
use App\Modules\Logistics\Application\Xlwms\DeRestockWriteClaim;
use App\Modules\Logistics\Infrastructure\Xlwms\DeRestockWriteTransport;
use App\Modules\Logistics\Infrastructure\Xlwms\WarehouseOpenApiConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** Local-only tests of DB gate and queue. No provider connection. */
final class DeRestockLocalGateTest extends TestCase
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
        $w = Warehouse::query()->where('code', 'DE')->sole();
        WarehouseOpenApiConnection::create(['warehouse_id' => $w->id, 'provider' => 'xlwms', 'oms_warehouse_code' => 'Hannover', 'app_key_encrypted' => 'fixture', 'app_secret_encrypted' => 'fixture']);
        DB::table('products')->insert(['id' => 101, 'sku' => 'TEST-A', 'name' => 'Fixture A', 'is_active' => true, 'has_battery' => false]);
        $s = ['reference' => 'TEST-ONLY-RESTOCK', 'warehouse_id' => $w->id, 'transport_mode' => 'sea', 'document_date' => '2026-12-12', 'warehouse' => ['country_code' => 'DE'], 'lines' => [
            ['product_id' => 101, 'sku' => 'TEST-A', 'warehouse_sku' => 'TEST-A', 'warehouse_sku_verified' => true, 'actual_qty' => 7]],
            'cartons' => [['carton_no' => 1, 'weight_kg' => 10, 'length_cm' => 50, 'width_cm' => 40, 'height_cm' => 30, 'lines' => [['product_id' => 101, 'qty' => 7]]]]];
        $this->snapshot = json_encode($s, JSON_THROW_ON_ERROR);
        $this->id = DB::table('independent_restock_orders')->insertGetId(['reference' => $s['reference'], 'warehouse_id' => $w->id, 'transport_mode' => 'sea', 'status' => 'final', 'current_revision' => 2, 'draft_payload' => $this->snapshot, 'created_by' => $this->operator->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('independent_restock_versions')->insert(['order_id' => $this->id, 'version' => 2, 'payload' => $this->snapshot, 'actor_id' => $this->operator->id, 'created_at' => now()]);
    }

    public function test_workspace_hidden_by_default_and_operator_permission(): void
    {
        config(['xlwms.de_restock_workspace_enabled' => false]);
        $base = '/logistics/independent-restock/'.$this->id.'/de-inbound';
        $this->getJson($base)->assertNotFound();
        config(['xlwms.de_restock_workspace_enabled' => true]);
        $this->getJson($base)->assertOk()->assertJsonPath('bound', false)->assertJsonPath('create_enabled', false);
        Gate::define('logistics.operate', fn () => false);
        $this->postJson($base.'/preview')->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_queue_refuses_missing_binding_even_if_preview_jobs_enabled(): void
    {
        config(['xlwms.de_restock_preview_jobs_enabled' => true]);
        $this->expectException(HttpException::class);
        try {
            app(WarehouseRestockDocumentJobService::class)->requestIndependentBlueLabels($this->id, $this->operator, ['TEST-A' => 'TEST-A'], false, true);
        } finally {
            $this->assertDatabaseCount('warehouse_restock_document_jobs', 0);
            Http::assertNothingSent();
        }
    }

    public function test_queue_uses_exact_erp_sku_after_local_fixture_binding(): void
    {
        config(['xlwms.de_restock_preview_jobs_enabled' => true]);
        // Synthetic local DB evidence only; do not treat as proof of provider access.
        $w = json_decode($this->snapshot, true)['warehouse_id'];
        $hash = hash('sha256', $this->snapshot);
        DB::table('de_restock_inbounds')->insert(['order_id' => $this->id, 'warehouse_id' => $w, 'reference' => 'TEST-ONLY-RESTOCK', 'inbound_no' => 'IB-TEST-1',
            'snapshot_hash' => $hash, 'payload_hash' => hash('sha256', '{}'), 'request_payload' => '{}', 'proof' => '{}', 'carton_sha256' => hash('sha256', 'fixture'), 'sku_sha256' => hash('sha256', 'fixture'),
            'carton_pdf_base64' => base64_encode('fixture'), 'sku_pdf_base64' => base64_encode('fixture'), 'operator_id' => $this->operator->id, 'created_at' => now(), 'updated_at' => now()]);
        $svc = app(WarehouseRestockDocumentJobService::class);
        $a = $svc->requestIndependentBlueLabels($this->id, $this->operator, ['TEST-A' => 'TEST-A'], false, true);
        $b = $svc->requestIndependentBlueLabels($this->id, $this->operator, ['TEST-A' => 'TEST-A'], false, true);
        self::assertSame($a['job']->reference, $b['job']->reference);
        self::assertFalse($b['created']);
        self::assertNull($svc->claimNext('legacy-worker'));
        $job = $svc->claimNext('bt94-worker', true);
        self::assertSame('TEST-A', $job->payload['items'][0]['label_sku']);
        self::assertArrayNotHasKey('barcode_contract', $job->payload);
        $this->assertDatabaseCount('warehouse_restock_document_jobs', 1);
        try {
            app(Supply::class)->cancel($this->id, 2, $this->operator);
            self::fail('bound order must not cancel');
        } catch (HttpException $e) {
            self::assertSame(409, $e->getStatusCode());
        }
        $this->assertDatabaseHas('independent_restock_orders', ['id' => $this->id, 'status' => 'final']);
        Http::assertNothingSent();
    }

    private function enableWrite(): void
    {
        $this->app->instance('env', 'production');
        config(['xlwms.de_restock_workspace_enabled' => true, 'xlwms.de_restock_write_enabled' => true, 'xlwms.de_restock_canary_order_id' => $this->id]);
    }

    public function test_write_default_off(): void
    {
        $this->expectExceptionMessage('DE_RESTOCK_WRITE_DISABLED');
        try {
            app(DeRestockWriteClaim::class)->claim($this->id, hash('sha256', $this->snapshot), 'sku', 'TEST-A', [], $this->operator->id);
        } finally {
            $this->assertDatabaseCount('de_restock_write_claims', 0);
            Http::assertNothingSent();
        }
    }

    public function test_mocked_sku_ack_is_not_approval_and_never_resends(): void
    {
        $this->enableWrite();
        Http::fake(['https://api.xlwms.com/openapi/v1/product/batchCreateV2*' => Http::response(['code' => 200, 'data' => [['success' => true, 'sku' => 'TEST-A']]])]);
        $s = app(DeRestockWriteClaim::class);
        $p = ['sku' => 'TEST-A', 'productName' => 'Fixture A', 'sizeUnit' => 'cm', 'weightUnit' => 'kg', 'length' => '10.000', 'width' => '10.000', 'height' => '10.000', 'weight' => '1.000', 'dangerousCargo' => 1];
        $c = $s->claim($this->id, hash('sha256', $this->snapshot), 'sku', 'TEST-A', $p, $this->operator->id);
        $t = app(DeRestockWriteTransport::class);
        $r = $t->send($c['id'], $c['token']);
        self::assertFalse($r['verified']);
        self::assertSame(['sku' => 'TEST-A'], $r['receipt']);
        $this->assertDatabaseHas('de_restock_write_claims', ['id' => $c['id'], 'status' => 'acknowledged']);
        $this->assertDatabaseCount('de_restock_inbounds', 0);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/product/batchCreateV2?') && ((array) $r['data'][0])['sku'] === 'TEST-A');
        $this->expectExceptionMessage('DE_RESTOCK_WRITE_ALREADY_CLAIMED');
        try {
            $t->send($c['id'], $c['token']);
        } finally {
            Http::assertSentCount(1);
        }
    }

    public function test_mocked_inbound_ack_requires_readback_and_cannot_cancel(): void
    {
        $this->enableWrite();
        Http::fake(['https://api.xlwms.com/openapi/v1/inboundOrder/create*' => Http::response(['code' => 200, 'data' => [['success' => true, 'thirdOrderNo' => 'TEST-ONLY-RESTOCK', 'orderNo' => 'IB-TEST-1']]])]);
        $s = app(DeRestockWriteClaim::class);
        $snapshot = json_decode($this->snapshot, true, 512, JSON_THROW_ON_ERROR);
        $p = DeRestockContract::payload($snapshot, $snapshot['warehouse_id'], ['TEST-A']);
        $p['isSubmit'] = 1;
        $c = $s->claim($this->id, hash('sha256', $this->snapshot), 'inbound', 'TEST-ONLY-RESTOCK', $p, $this->operator->id);
        $r = app(DeRestockWriteTransport::class)->send($c['id'], $c['token']);
        self::assertFalse($r['verified']);
        self::assertSame('IB-TEST-1', $r['receipt']['inbound_no']);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/inboundOrder/create?') && ((array) $r['data'])['isSubmit'] === 1);
        $this->assertDatabaseCount('de_restock_inbounds', 0);
        try {
            app(Supply::class)->cancel($this->id, 2, $this->operator);
            self::fail('claim blocks cancel');
        } catch (HttpException $e) {
            self::assertSame(409, $e->getStatusCode());
        }
        Http::assertSentCount(1);
    }

    public function test_http_200_with_failed_item_is_uncertain_and_never_retries(): void
    {
        $this->enableWrite();
        Http::fake(['https://api.xlwms.com/openapi/v1/product/batchCreateV2*' => Http::response(['code' => 200, 'data' => [['success' => false, 'sku' => 'TEST-A']]])]);
        $s = app(DeRestockWriteClaim::class);
        $c = $s->claim($this->id, hash('sha256', $this->snapshot), 'sku', 'TEST-A', ['sku' => 'TEST-A'], $this->operator->id);
        $t = app(DeRestockWriteTransport::class);
        try {
            $t->send($c['id'], $c['token']);
            self::fail('must reject item failure');
        } catch (\RuntimeException $e) {
            self::assertSame('DE_RESTOCK_WRITE_UNCERTAIN', $e->getMessage());
        }
        $this->assertDatabaseHas('de_restock_write_claims', ['id' => $c['id'], 'status' => 'uncertain']);
        $this->expectExceptionMessage('DE_RESTOCK_WRITE_ALREADY_CLAIMED');
        try {
            $t->send($c['id'],$c['token']);
        } finally {
            Http::assertSentCount(1);
        }
    }
}
