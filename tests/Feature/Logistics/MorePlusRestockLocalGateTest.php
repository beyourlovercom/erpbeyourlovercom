<?php

namespace Tests\Feature\Logistics;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Inventory\Application\IndependentRestock\Supply;
use App\Modules\Inventory\Application\WarehouseRestockDocumentJobService;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Logistics\Application\ShipOut\MorePlusRestockContract;
use App\Modules\Logistics\Application\ShipOut\MorePlusRestockWriteClaim;
use App\Modules\Logistics\Infrastructure\ShipOut\MorePlusRestockWriteTransport;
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

    private function enableWriteFixture(): void
    {
        $this->app->instance('env', 'production');
        config(['shipout.production_restock_workspace_enabled' => true, 'shipout.production_restock_write_enabled' => true,
            'shipout.production_restock_canary_order_id' => $this->id, 'shipout.production_warehouse_id' => '1265864414750314497',
            'shipout.production_client_org_id' => 'SYNTHETIC-ORG']);
    }

    public function test_write_claim_default_off(): void
    {
        $this->expectExceptionMessage('MP_RESTOCK_WRITE_DISABLED');
        try {
            app(MorePlusRestockWriteClaim::class)->claim($this->id, hash('sha256', $this->snapshot), 'sku', 'TEST-A', [], $this->operator->id);
        } finally {
            $this->assertDatabaseCount('moreplus_restock_write_claims', 0);
            Http::assertNothingSent();
        }
    }

    public function test_claim_can_be_consumed_once_and_blocks_cancel(): void
    {
        $this->enableWriteFixture();
        $svc = app(MorePlusRestockWriteClaim::class);
        $c = $svc->claim($this->id, hash('sha256', $this->snapshot), 'inbound', 'TEST-ONLY-RESTOCK', ['sid' => 1], $this->operator->id);
        $svc->consume($c['id'], $c['token']);
        $this->assertDatabaseHas('moreplus_restock_write_claims', ['id' => $c['id'], 'status' => 'sent_once']);
        $svc->record($c['id'], 'uncertain');
        try {
            $svc->consume($c['id'], $c['token']);
            self::fail('must never consume twice');
        } catch (\RuntimeException $e) {
            self::assertSame('MP_RESTOCK_WRITE_ALREADY_CLAIMED', $e->getMessage());
        }
        try {
            app(Supply::class)->cancel($this->id, 2, $this->operator);
            self::fail('must preserve claim');
        } catch (HttpException $e) {
            self::assertSame(409, $e->getStatusCode());
        }
        $this->assertDatabaseHas('independent_restock_orders', ['id' => $this->id, 'status' => 'final']);
        $this->expectExceptionMessage('MP_RESTOCK_WRITE_ALREADY_CLAIMED');
        try {
            $svc->claim($this->id, hash('sha256', $this->snapshot), 'inbound', 'TEST-ONLY-RESTOCK', ['sid' => 1], $this->operator->id);
        } finally {
            $this->assertDatabaseCount('moreplus_restock_write_claims', 1);
            Http::assertNothingSent();
        }
    }

    public function test_transport_configuration_failure_is_uncertain_and_never_egresses(): void
    {
        $this->enableWriteFixture();
        config(['shipout.production_app_key' => '', 'shipout.production_app_secret' => '', 'shipout.production_bearer' => '']);
        $claims = app(MorePlusRestockWriteClaim::class);
        $c = $claims->claim($this->id, hash('sha256', $this->snapshot), 'sku', 'TEST-A',
            ['omsSku' => 'TEST-A', 'warehouseIds' => ['1265864414750314497']], $this->operator->id);
        $this->expectExceptionMessage('MP_RESTOCK_WRITE_UNCERTAIN');
        try {
            app(MorePlusRestockWriteTransport::class)->send($c['id'], $c['token']);
        } finally {
            $this->assertDatabaseHas('moreplus_restock_write_claims', ['id' => $c['id'], 'status' => 'uncertain']);
            Http::assertNothingSent();
        }
    }

    public function test_mocked_sku_acknowledgement_is_not_review_or_retry(): void
    {
        $this->enableWriteFixture();
        // Entire HTTP layer is faked, test database only. Never uses a live credential.
        config(['shipout.production_app_key' => 'fixture', 'shipout.production_app_secret' => 'fixture', 'shipout.production_bearer' => 'fixture']);
        Http::fake(['https://open.shipout.com/api/open-api/oms/product/batchCreate' => Http::response([['result' => 'OK', 'data' => ['omsSku' => 'TEST-A', 'skuId' => '90001']]])]);
        $claims = app(MorePlusRestockWriteClaim::class);
        $payload = ['omsSku' => 'TEST-A', 'warehouseIds' => ['1265864414750314497']];
        $c = $claims->claim($this->id, hash('sha256', $this->snapshot), 'sku', 'TEST-A', $payload, $this->operator->id);
        $t = app(MorePlusRestockWriteTransport::class);
        $r = $t->send($c['id'], $c['token']);
        self::assertSame(['omsSku' => 'TEST-A', 'skuId' => '90001'], $r['receipt']);
        $this->assertDatabaseHas('moreplus_restock_write_claims', ['id' => $c['id'], 'status' => 'acknowledged']);
        $this->assertDatabaseCount('moreplus_restock_inbounds', 0);
        Http::assertSent(fn ($r) => $r->method() === 'POST' && $r->data() === [$payload]);
        $this->expectExceptionMessage('MP_RESTOCK_WRITE_ALREADY_CLAIMED');
        try {
            $t->send($c['id'], $c['token']);
        } finally {
            Http::assertSentCount(1);
        }
    }

    public function test_mocked_inbound_acknowledgement_never_creates_verified_binding(): void
    {
        $this->enableWriteFixture();
        config(['shipout.production_app_key' => 'fixture', 'shipout.production_app_secret' => 'fixture', 'shipout.production_bearer' => 'fixture']);
        $body = MorePlusRestockContract::payload(json_decode($this->snapshot, true, 512, JSON_THROW_ON_ERROR), '1265864414750314497', ['TEST-A' => '90001']);
        Http::fake(['https://open.shipout.com/api/open-api/oms/inbound/saveOmsInboundOrder' => Http::response([['result' => 'OK', 'data' => [
            'status' => 1, 'sid' => 1, 'inboundBizUniqueNO' => 'TEST-ONLY-RESTOCK', 'inboundingId' => '90002', 'inboundOrderNO' => 'IB-TEST-1', 'caseCount' => 1, 'skuCount' => 7,
            'packageDetail' => [['packageCode' => 'BOX-1', 'caseName' => 'TEST-CASE-1', 'quantity' => 1, 'cartonMark' => [['cartonLabelNO' => 'TEST-PACK-1']]]],
        ]]])]);
        $claims = app(MorePlusRestockWriteClaim::class);
        $c = $claims->claim($this->id, hash('sha256', $this->snapshot), 'inbound', 'TEST-ONLY-RESTOCK', $body, $this->operator->id);
        $r = app(MorePlusRestockWriteTransport::class)->send($c['id'], $c['token']);
        self::assertSame('IB-TEST-1', $r['receipt']['inboundOrderNO']);
        self::assertSame('TEST-PACK-1', $r['receipt']['packageDetail'][0]['cartonMark'][0]['cartonLabelNO']);
        $this->assertDatabaseCount('moreplus_restock_inbounds', 0);
        $this->assertDatabaseCount('warehouse_inventory', 0);
        Http::assertSent(fn ($r) => $r->method() === 'POST' && $r->data() === json_decode(json_encode([$body], JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR));
        Http::assertSentCount(1);
    }
}
