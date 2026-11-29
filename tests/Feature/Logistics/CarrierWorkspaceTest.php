<?php

namespace Tests\Feature\Logistics;

use App\Models\Role;
use App\Models\User;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Logistics\Application\CarrierServiceCatalog;
use App\Modules\Logistics\Infrastructure\Models\Carrier;
use App\Modules\Logistics\Infrastructure\Models\CarrierService;
use App\Modules\Logistics\Infrastructure\Models\Shipment;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class CarrierWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_carrier_index_uses_master_data_and_shipment_history_only_for_statistics(): void
    {
        $user = $this->userWith(['logistics.view']);
        $this->shipment($user, 'DHL', 'DHL-1', 2.500, 18.50, 'USD', 'delivered');
        $this->shipment($user, 'UAT Carrier', 'UAT-1', 1.000, 5.00, 'USD', null);

        $this->assertSame(12, Carrier::query()->count());

        $this->actingAs($user)->get('/logistics/carriers')->assertInertia(
            fn (Assert $page) => $page
                ->component('Logistics/Carriers/Index')
                ->has('carriers', 12)
                ->where('carriers.0.name', '4PX')
                ->where('carriers.0.display_name', '速达')
                ->where('carriers.0.shipment_count', 0)
                ->where('carriers.1.name', 'DHL')
                ->where('carriers.1.shipment_count', 1)
                ->where('carriers.8.name', 'POSTNL international')
                ->where('carriers.8.display_name', 'POSTNL / 佰事达')
                ->where('carriers.9.name', 'Weship')
                ->where('carriers.9.display_name', '纬狮')
                ->where('carriers.10.name', 'KingTrans')
                ->where('carriers.10.display_name', 'KingTrans / 唐歌')
                ->where('canOperate', false)
        );

        $this->actingAs($user)->get('/logistics/carriers/DHL')->assertInertia(
            fn (Assert $page) => $page
                ->component('Logistics/Carriers/Show')
                ->where('carrier', 'DHL')
                ->where('carrierDisplayName', 'DHL / 敦豪')
                ->where('carrierMaster.name_en', 'DHL')
                ->where('carrierMaster.name_zh', '敦豪')
                ->has('carrierMaster.services', 3)
                ->where('canEditCarrier', false)
                ->where('summary.shipment_count', 1)
                ->where('summary.delivered_count', 1)
                ->where('shipments.total', 1)
                ->where('shipments.data.0.erp_order_id', '007-UAT-DHL-1')
                ->where('shipments.data.0.order_url', fn ($value) => is_string($value) && str_starts_with($value, '/customers/orders/'))
                ->missing('shipments.data.0.external_order_number')
                ->missing('shipments.data.0.internal_order_number')
        );

        $this->actingAs($user)->get('/logistics/carriers/4PX')->assertInertia(
            fn (Assert $page) => $page
                ->where('carrier', '4PX')
                ->where('summary.shipment_count', 0)
                ->where('shipments.total', 0)
        );
    }

    public function test_registry_carrier_ledger_preserves_carrier_and_role_scope(): void
    {
        config()->set('order_field_registry.pilot', true);
        $user = $this->userWith(['orders.view', 'logistics.view']);
        $one = $this->shipment($user, 'DHL', 'DHL-REGISTRY', 1.0, 2.0, 'USD', null);
        $other = $this->shipment($user, '4PX', '4PX-REGISTRY', 1.0, 2.0, 'USD', null);
        $one->order->update(['order_note' => 'Synthetic carrier ledger']);
        $this->actingAs($user)->get('/logistics/carriers/DHL?order_fields=of__orders__order_note,of__shipment_carrier_billing__actual_cost')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('orderRegistryPilotEnabled', true)
                ->where('shipments.total', 1)
                ->where('shipments.data.0.order_id', $one->order_id)
                ->where('orderFields.values.'.$one->order_id.'.of__orders__order_note', 'Synthetic carrier ledger')
                ->missing('orderFields.values.'.$one->order_id.'.of__shipment_carrier_billing__actual_cost')
                ->missing('orderFields.values.'.$other->order_id));
    }

    public function test_historical_logistics_shipments_do_not_pollute_carrier_workspace(): void
    {
        $user = $this->userWith(['logistics.view']);
        $shipment = $this->shipment($user, 'DHL', 'DHL-HIST', 1.000, 9.00, 'USD', 'delivered');
        $shipment->order->externalReferences()->create([
            'provider' => 'historical_logistics',
            'connection_key' => 'historical:test',
            'reference' => 'KOL-HIST-CARRIER',
        ]);

        $this->actingAs($user)->get('/logistics/carriers/DHL')->assertInertia(fn (Assert $page) => $page
            ->where('summary.shipment_count', 0)
            ->where('shipments.total', 0));
    }

    public function test_operator_can_add_carrier_and_it_immediately_becomes_a_fulfillment_option(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);

        $this->actingAs($user)->post('/logistics/carriers', ['name' => 'UniUni'])
            ->assertRedirect('/logistics/carriers');

        $this->assertDatabaseHas('logistics_carriers', ['name' => 'UniUni', 'is_active' => 1]);

        // The /logistics entry now redirects to Wait Stock. Verify the
        // canonical carrier catalog instead of expecting the legacy homepage.
        $this->assertContains(
            'UniUni',
            array_column(app(CarrierServiceCatalog::class)->options(), 'value'),
        );
    }

    public function test_inline_create_returns_a_selectable_carrier_with_default_service(): void
    {
        $user = $this->userWith(['logistics.view', 'logistics.operate']);

        $this->actingAs($user)->postJson('/logistics/carriers', [
            'name' => '德邦物流', 'name_en' => 'Deppon Logistics',
        ])->assertCreated()
            ->assertJsonPath('carrier.value', '德邦物流')
            ->assertJsonPath('carrier.label', '德邦物流')
            ->assertJsonPath('carrier.default_service_value', '默认')
            ->assertJsonPath('carrier.services.0.value', '默认');

        $carrier = Carrier::query()->where('name', '德邦物流')->with('defaultService')->firstOrFail();
        $this->assertDatabaseHas('logistics_carrier_services', [
            'carrier_id' => $carrier->id,
            'service_key' => 'default',
            'service_value' => '默认',
            'is_active' => 1,
        ]);
        self::assertSame('默认', $carrier->defaultService?->service_value);
        self::assertSame('Deppon Logistics', $carrier->name_en);
        self::assertSame('默认', app(CarrierServiceCatalog::class)->resolve('德邦物流', '默认')?->service_value);
    }

    public function test_inline_create_rejects_case_insensitive_duplicates_and_unauthorized_writes(): void
    {
        $operator = $this->userWith(['logistics.view', 'logistics.operate']);
        $this->actingAs($operator)->postJson('/logistics/carriers', ['name' => 'Deppon'])->assertCreated();

        $this->actingAs($operator)->postJson('/logistics/carriers', ['name' => 'deppon'])
            ->assertUnprocessable()->assertJsonValidationErrors('name');

        $readonly = $this->userWith(['logistics.view']);
        $this->actingAs($readonly)->postJson('/logistics/carriers', ['name' => 'DeniedCarrier'])
            ->assertForbidden();

        self::assertSame(1, Carrier::query()->whereRaw('LOWER(name) = ?', ['deppon'])->count());
        self::assertSame(0, Carrier::query()->where('name', 'DeniedCarrier')->count());
        self::assertSame(1, CarrierService::query()->whereHas('carrier', fn ($q) => $q->where('name', 'Deppon'))->count());
    }

    public function test_billing_extension_keeps_cost_and_raw_evidence_without_copying_shipment_identity(): void
    {
        $user = $this->userWith(['logistics.view']);
        $shipment = $this->shipment($user, 'DHL', 'DHL-EVIDENCE', 4.125, 33.75, 'USD', 'exception');

        $this->assertDatabaseHas('shipment_carrier_billing', [
            'shipment_id' => $shipment->id,
            'billing_document_number' => 'BILL-DHL-EVIDENCE',
            'data_source' => 'carrier_bill',
        ]);
        $this->assertFalse(Schema::hasColumn('shipment_carrier_billing', 'order_id'));
        $this->assertFalse(Schema::hasColumn('shipment_carrier_billing', 'tracking_number'));
        $this->assertFalse(Schema::hasColumn('shipment_carrier_billing', 'shipment_status'));

        $this->actingAs($user)->get('/logistics/carriers/DHL')->assertInertia(
            fn (Assert $page) => $page
                ->where('shipments.data.0.erp_order_id', fn ($value): bool => is_string($value) && str_starts_with($value, '007-'))
                ->where('shipments.data.0.tracking_number', 'DHL-EVIDENCE')
                ->where('shipments.data.0.billing_document_number', 'BILL-DHL-EVIDENCE')
                ->where('shipments.data.0.raw_evidence.discount_amount', 3.25)
        );
    }

    public function test_carrier_workspace_requires_logistics_view_permission(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $this->actingAs($user)->get('/logistics/carriers')->assertForbidden();
        $this->actingAs($user)->get('/logistics/carriers/DHL')->assertForbidden();
        $this->actingAs($user)->post('/logistics/carriers', ['name' => 'Blocked Carrier'])->assertForbidden();
    }

    private function shipment(User $user, string $carrier, string $tracking, float $weight, float $cost, string $currency, ?string $deliveryStatus): Shipment
    {
        $warehouse = Warehouse::query()->where('is_active', true)->orderBy('priority')->firstOrFail();
        $order = Order::query()->create([
            'internal_order_number' => 'ERP-'.$tracking,
            'erp_order_id' => '007-0908-c'.substr(md5($tracking), 0, 8),
            'source_type' => 'manual',
            'order_kind' => 'customer',
            'external_order_number' => 'ORDER-'.$tracking,
            'erp_order_id' => '007-UAT-'.$tracking,
            'order_date' => '2026-08-28',
            'owner_id' => $user->id,
            'order_status' => 'shipped',
            'currency' => $currency,
        ]);
        $order->address()->create(['recipient_name' => 'Receiver '.$tracking, 'country' => 'US']);
        $order->items()->create(['product_summary' => 'Carrier Test Product', 'sku' => 'SKU-'.$tracking, 'quantity' => 1, 'unit_price' => '10.00', 'line_revenue' => '10.00']);

        $shipment = $order->shipment()->create([
            'warehouse_id' => $warehouse->id,
            'shipment_status' => 'shipped',
            'carrier' => $carrier,
            'service' => 'Express',
            'tracking_number' => $tracking,
            'shipped_at' => now(),
            'handled_by' => $user->id,
        ]);
        $shipment->billingEvidence()->create([
            'chargeable_weight_kg' => $weight,
            'actual_cost' => $cost,
            'currency' => $currency,
            'billing_document_number' => 'BILL-'.$tracking,
            'delivery_status' => $deliveryStatus,
            'data_source' => 'carrier_bill',
            'raw_evidence' => ['discount_amount' => 3.25, 'provider_field' => 'preserved'],
        ]);

        return $shipment;
    }

    private function userWith(array $permissions): User
    {
        $role = Role::create(['key' => 'carrier-'.uniqid(), 'label' => 'Carrier Workspace']);
        foreach ($permissions as $permission) {
            $role->permissions()->firstOrCreate(['key' => $permission], ['label' => $permission]);
        }
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);

        return $user;
    }
}
