<?php

namespace Tests\Feature\Orders;

use App\Models\Role;
use App\Models\User;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Orders\Infrastructure\Models\OrderCollaborationPartner;
use App\Modules\Products\Infrastructure\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

final class AmazonFbmBridgeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite()->withHeader('Accept', 'application/json');
        config(['amazon_fbm.dev_enabled' => true]);
        Product::query()->create(['sku' => 'MF414A', 'name' => 'Synthetic Product']);
    }

    private function actor(array $permissions): User
    {
        $role = Role::create(['key' => 'amazon-'.uniqid(), 'label' => 'Amazon test']);
        foreach ($permissions as $permission) {
            $role->permissions()->firstOrCreate(['key' => $permission], ['label' => $permission]);
        }
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);

        return $user;
    }

    private function payload(): array
    {
        $headers = ['order-id', 'order-item-id', 'purchase-date', 'sku', 'quantity-to-ship', 'recipient-name', 'ship-address-1', 'ship-city', 'ship-country', 'ship-state', 'ship-postal-code', 'ship-phone-number', 'item-price'];
        $first = ['111-1234567-0123456', '00012345678901', '2026-12-01T12:00:00Z', 'SELLER-A', '2', 'Synthetic Buyer', '1 Test St', 'Boston', 'US', 'MA', '02108', '5550100', '99.00'];
        $second = $first;
        $second[1] = '00012345678902';
        $second[4] = '1';
        $content = implode("\t", $headers)."\r\n".implode("\t", $first)."\r\n".implode("\t", $second)."\r\n";

        return [
            'file' => UploadedFile::fake()->createWithContent('synthetic.txt', $content),
            'source_format' => 'amazon_fbm',
            'import_type' => 'collaboration',
            'partner_id' => OrderCollaborationPartner::query()->where('code', 'AMAZON_JENNY')->firstOrFail()->id,
            'amazon_mapping' => json_encode([['source_sku' => 'SELLER-A', 'erp_sku' => 'MF414A', 'unit_price' => '20.50', 'currency' => 'USD']]),
        ];
    }

    public function test_import_preview_commit_and_actual_shipment_export(): void
    {
        $this->actingAs($this->actor(['orders.view', 'orders.create', 'orders.import']));
        $data = $this->payload();
        $this->postJson('/orders/oms/import/amazon-fields', $data)->assertOk()
            ->assertJsonPath('order_count', 1)->assertJsonPath('mapping.0.source_sku', 'SELLER-A')
            ->assertJsonPath('mapping.0.unit_price', '');
        $preview = $this->postJson('/orders/oms/import/preview', $data)->assertOk()->json();
        $this->assertSame([], $preview['errors']);
        $this->assertSame(1, $preview['count']);
        $this->assertSame(2, $preview['row_count']);
        $this->assertDatabaseCount('orders', 0);
        $tampered = json_encode([['source_sku' => 'SELLER-A', 'erp_sku' => 'MF414A', 'unit_price' => '1.00', 'currency' => 'USD']]);
        $this->postJson('/orders/oms/import/confirm', [...$data, 'token' => $preview['token'], 'confirm' => 1, 'amazon_mapping' => $tampered])->assertUnprocessable();
        $this->assertDatabaseCount('orders', 0);
        $this->postJson('/orders/oms/import/confirm', [...$data, 'token' => $preview['token'], 'confirm' => 1])->assertOk()->assertJsonPath('created', 1);
        $order = Order::query()->firstOrFail();
        $this->assertSame('111-1234567-0123456', $order->external_order_number);
        $this->assertSame('02108', $order->address->postal_code);
        $this->assertCount(2, $order->items);
        $this->assertSame('00012345678901', $order->items[0]->amazon_order_item_id);
        $this->assertSame('SELLER-A', $order->items[0]->amazon_source_sku);
        $this->assertSame(2, $order->items[0]->amazon_imported_quantity);
        $this->assertEquals(20.50, $order->items[0]->unit_price);
        $this->assertDatabaseHas('order_external_references', ['order_id' => $order->id, 'provider' => 'amazon_fbm']);
        $this->postJson('/orders/oms/import/confirm', [...$data, 'token' => $preview['token'], 'confirm' => 1])->assertUnprocessable();
        $this->assertDatabaseCount('orders', 1);
        $url = '/orders/collaboration/amazon-shipment-export?order_ids[]='.$order->id;
        $this->getJson($url)->assertUnprocessable();
        $order->shipment()->updateOrCreate([], ['shipment_status' => 'shipped', 'carrier' => 'USPS', 'service' => 'Priority Mail', 'tracking_number' => '00000123', 'shipped_at' => now()]);
        $response = $this->getJson($url)->assertOk();
        $this->assertStringContainsString("111-1234567-0123456\t00012345678901\t2\t", $response->getContent());
        $this->assertStringContainsString("111-1234567-0123456\t00012345678902\t1\t", $response->getContent());
        $this->assertStringContainsString("\t00000123\t", $response->getContent());
        $this->assertNull($order->fresh()->shipment_notified_at);
        $order->items()->first()->update(['quantity' => 9]);
        $this->getJson($url)->assertUnprocessable();
    }

    public function test_feature_gate_and_permissions(): void
    {
        $this->actingAs($this->actor(['orders.view']));
        $this->postJson('/orders/oms/import/amazon-fields', $this->payload())->assertForbidden();
        $this->actingAs($this->actor(['orders.view', 'orders.create', 'orders.import']));
        config(['amazon_fbm.dev_enabled' => false]);
        $this->postJson('/orders/oms/import/amazon-fields', $this->payload())->assertNotFound();
        $this->postJson('/orders/oms/import/preview', $this->payload())->assertNotFound();
        $this->getJson('/orders/collaboration/amazon-shipment-export?order_ids[]=1')->assertNotFound();
    }

    public function test_missing_settlement_price_and_unknown_sku_are_blocked(): void
    {
        $this->actingAs($this->actor(['orders.view', 'orders.create', 'orders.import']));
        $data = $this->payload();
        $mapping = json_encode([['source_sku' => 'SELLER-A', 'erp_sku' => 'MF414A', 'unit_price' => '', 'currency' => 'USD']]);
        $this->postJson('/orders/oms/import/preview', [...$data, 'amazon_mapping' => $mapping])->assertUnprocessable();
        $mapping = json_encode([['source_sku' => 'SELLER-A', 'erp_sku' => 'UNKNOWN-SKU', 'unit_price' => '20.50', 'currency' => 'USD']]);
        $preview = $this->postJson('/orders/oms/import/preview', [...$data, 'amazon_mapping' => $mapping])->assertOk()->json();
        $this->assertNotEmpty($preview['errors']);
        $this->assertNull($preview['token']);
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_amazon_template_download_and_development_gate(): void
    {
        $this->actingAs($this->actor(['orders.view', 'orders.create', 'orders.import']));
        $response = $this->get('/orders/oms/import/template?source_format=amazon_fbm')->assertOk();
        $response->assertHeader('Content-Disposition', 'attachment; filename="Amazon-FBM-Unshipped-Orders-Template.txt"');
        $this->assertCount(28, explode("\t", trim($response->getContent())));
        $this->assertStringContainsString("quantity-to-ship\t", $response->getContent());
        config(['amazon_fbm.dev_enabled' => false]);
        $this->get('/orders/oms/import/template?source_format=amazon_fbm')->assertNotFound();
    }
}
