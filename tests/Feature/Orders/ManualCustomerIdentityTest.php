<?php

namespace Tests\Feature\Orders;

use App\Modules\Audit\Infrastructure\Models\AuditRecord;
use App\Modules\Identity\Application\RolePreset;
use App\Modules\Identity\Infrastructure\Models\Permission;
use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Kol\Infrastructure\Models\Kol;
use App\Modules\Orders\Application\Inbound\NormalizedInboundOrder;
use App\Modules\Orders\Application\OrderIdentityService;
use App\Modules\Orders\Application\OrderService;
use App\Modules\Orders\Application\WooCommerceAdminOrderLink;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Products\Infrastructure\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

final class ManualCustomerIdentityTest extends TestCase
{
    use RefreshDatabase;

    private function staff(RolePreset $preset = RolePreset::Operations): User
    {
        $role = Role::firstOrCreate(['key' => $preset->roleKey()], ['label' => $preset->label()]);
        foreach ($preset->permissions() as $key) {
            $role->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['key' => $key], ['label' => $key])->id]);
        }
        $staff = User::factory()->create(['is_active' => true]);
        $staff->roles()->attach($role);

        return $staff;
    }

    private function payload(): array
    {
        $product = Product::firstOrCreate(['sku' => 'SYN-MANUAL-NUMBER'], ['source_type' => 'manual', 'name' => 'Synthetic product', 'is_active' => true]);

        return [
            'external_order_number' => 'CUS-SYNTHETIC', 'order_date' => '2026-12-29', 'currency' => 'USD',
            'recipient_name' => 'Synthetic recipient', 'country' => 'US',
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '10.00']],
        ];
    }

    private function existing(array $attributes): Order
    {
        return Order::create([
            'internal_order_number' => 'SYN-'.fake()->unique()->bothify('????????'),
            'source_type' => 'woocommerce', 'order_kind' => 'customer',
            'order_date' => '2026-12-28', 'order_status' => 'pending_shipment', 'currency' => 'USD',
            ...$attributes,
        ]);
    }

    public function test_manual_customer_route_uses_visible_website_number_without_claiming_woo_identity(): void
    {
        $this->withoutVite();
        $actor = $this->staff();
        $identity = app(OrderIdentityService::class);
        $identity->updatePrefix('custom', null);
        $sequence = $identity->setting()->next_customer_number;

        $this->actingAs($actor)->get('/customers/orders/create')->assertOk();
        $this->post('/customers/orders', [
            ...$this->payload(), 'original_customer_order_number' => '47281',
            'external_order_number' => 'FORGED-EXTERNAL', 'erp_order_id' => 'FORGED-ID',
            'source_type' => 'woocommerce', 'provider_reference' => '47281',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $order = Order::sole();
        self::assertSame('C47281-007', $order->erp_order_id);
        self::assertSame('47281', $order->external_order_number);
        self::assertSame('manual', $order->source_type->value);
        self::assertSame('customer', $order->order_kind->value);
        self::assertSame($sequence, $identity->setting()->next_customer_number);
        self::assertFalse($order->externalReferences()->exists());
        self::assertNull(app(WooCommerceAdminOrderLink::class)->forOrder($order));
        $audit = AuditRecord::where('action', 'order.created')->where('entity_id', (string) $order->id)->sole();
        self::assertSame('C47281-007', $audit->after['erp_order_id']);
        self::assertSame('47281', $audit->after['external_order_number']);
        $this->get('/customers/orders/'.$order->id)->assertOk()->assertInertia(fn ($page) => $page
            ->where('order.erp_order_id', 'C47281-007')->where('order.external_order_number', '47281'));
        foreach (['47281', 'C47281-007'] as $term) {
            $this->get('/customers/orders?search='.$term)->assertOk()->assertInertia(fn ($page) => $page
                ->where('orders.total', 1)->where('orders.data.0.id', $order->id));
        }
        $this->post('/customers/orders', [...$this->payload(), 'original_customer_order_number' => '47281'])
            ->assertSessionHasErrors('original_customer_order_number');
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_blank_number_preserves_manual_fallback_and_leading_zeroes_are_lossless(): void
    {
        $this->actingAs($this->staff());
        $identity = app(OrderIdentityService::class);
        $sequence = (int) $identity->setting()->next_customer_number;
        $this->post('/customers/orders', [...$this->payload(), 'original_customer_order_number' => ''])
            ->assertRedirect()->assertSessionHasNoErrors();
        $legacy = Order::where('external_order_number', 'CUS-SYNTHETIC')->sole();
        self::assertSame('007erp-1229-c'.$sequence, $legacy->erp_order_id);
        $this->post('/customers/orders', [...$this->payload(), 'original_customer_order_number' => '0047281'])
            ->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame('C0047281-007', Order::where('external_order_number', '0047281')->sole()->erp_order_id);
        self::assertEquals($sequence + 1, $identity->setting()->next_customer_number);
    }

    public function test_invalid_original_numbers_are_rejected_before_order_creation(): void
    {
        $this->actingAs($this->staff());
        $payload = $this->payload();
        foreach (['#47281', 'C47281-007', '4e5', '-47281', '000', '１２３４５', str_repeat('1', 51), ['47281']] as $value) {
            $this->post('/customers/orders', [...$payload, 'original_customer_order_number' => $value])
                ->assertSessionHasErrors('original_customer_order_number');
        }
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_current_legacy_archived_and_deleted_identity_conflicts_are_not_reused(): void
    {
        $this->actingAs($this->staff());
        $payload = $this->payload();
        $this->existing(['erp_order_id' => 'C47281-007', 'external_order_number' => 'another-value']);
        $this->existing(['erp_order_id' => '007erp-1228-c2', 'external_order_number' => '#47282-gift', 'operational_archived_at' => now()]);
        $this->existing(['erp_order_id' => 'C47283-007', 'external_order_number' => '47283'])->delete();
        $this->existing(['erp_order_id' => '007erp-1228-c4', 'external_order_number' => '47284', 'source_type' => 'manual']);
        $fallback = $this->existing(['erp_order_id' => '007erp-1228-c5', 'external_order_number' => 'WC-OTHER']);
        $fallback->externalReferences()->create(['provider' => 'woocommerce', 'connection_key' => 'example.test', 'reference' => '47285']);
        $other = $this->existing(['erp_order_id' => 'C472860-007', 'external_order_number' => '472860-other']);
        // A provider ID is not the visible order number when a legitimate visible value exists.
        $other->externalReferences()->create(['provider' => 'woocommerce', 'connection_key' => 'example.test', 'reference' => '47286']);
        foreach (['47281', '47282', '47283', '47284', '47285'] as $number) {
            $this->post('/customers/orders', [...$payload, 'original_customer_order_number' => $number])
                ->assertSessionHasErrors('original_customer_order_number');
        }
        $this->assertDatabaseCount('orders', 6);
        $this->post('/customers/orders', [...$payload, 'original_customer_order_number' => '47286'])
            ->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame('C47286-007', Order::where('external_order_number', '47286')->sole()->erp_order_id);
        self::assertSame('C472860-007', $other->fresh()->erp_order_id);
    }

    public function test_original_number_is_not_an_authorization_bypass_or_kol_identity_option(): void
    {
        $creator = $this->staff(RolePreset::KolSpecialist);
        $kol = Kol::create(['display_name' => 'Synthetic KOL', 'owner_id' => $creator->id, 'status' => 'active', 'relationship_stage' => 'cooperating']);
        $payload = [...$this->payload(), 'original_customer_order_number' => '47281'];
        $this->actingAs($creator)->post('/customers/orders', $payload)->assertForbidden();
        $this->post('/kol/orders', [...$payload, 'kol_id' => $kol->id, 'contact_user_id' => $creator->id])
            ->assertSessionHasErrors('original_customer_order_number');
        $this->assertDatabaseCount('orders', 0);
        $this->post('/kol/orders', [...$payload, 'original_customer_order_number' => '', 'kol_id' => $kol->id, 'contact_user_id' => $creator->id])
            ->assertRedirect()->assertSessionHasNoErrors();
        $order = Order::sole();
        self::assertSame('kol_fulfillment', $order->order_kind->value);
        self::assertMatchesRegularExpression('/^K[0-9]{8,}-007$/D', $order->erp_order_id);
    }

    public function test_later_woo_sync_cannot_silently_overwrite_or_relink_manual_order(): void
    {
        $actor = $this->staff();
        $this->actingAs($actor)->post('/customers/orders', [...$this->payload(), 'original_customer_order_number' => '47281'])
            ->assertSessionHasNoErrors();
        $manual = Order::sole();
        $incoming = new NormalizedInboundOrder(
            provider: 'woocommerce', connectionKey: 'example.test', reference: '50123',
            externalOrderNumber: '47281', orderDate: '2026-12-29', providerModifiedAt: '2026-12-29T00:00:01',
            currency: 'USD', orderStatus: 'pending_shipment', orderNote: null, address: [], items: [],
        );
        try {
            app(OrderService::class)->upsertInbound($incoming, $actor);
            self::fail('A new Woo source cannot silently adopt a manual order identity.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('identity already exists', $e->getMessage());
        }
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('order_external_references', 0);
        self::assertSame('manual', $manual->fresh()->source_type->value);
        self::assertSame('C47281-007', $manual->fresh()->erp_order_id);
    }
}
