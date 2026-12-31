<?php

namespace Tests\Feature\Logistics;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Identity\Application\MailSignatureService;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Kol\Infrastructure\Models\Kol;
use App\Modules\Logistics\Application\Email\ShippingEmailCenter;
use App\Modules\Logistics\Application\Email\ShippingMailPrivateTransport;
use App\Modules\Logistics\Application\Email\ShippingMailTransport;
use App\Modules\Logistics\Application\Email\ShippingNoticeSnapshot;
use App\Modules\Logistics\Application\Email\ShippingNoticeTemplate;
use App\Modules\Logistics\Application\Email\ShippingNoticeTracking;
use App\Modules\Logistics\Infrastructure\Models\Shipment;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Products\Infrastructure\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ShippingEmailCenterTest extends TestCase
{
    use RefreshDatabase;

    private function activate(): ShippingEmailCenter
    {
        config(['shipping_email.enabled' => true, 'shipping_email.sender_identity_verified' => true, 'shipping_email.verified_senders' => ['shipping@beyourlover.com'], 'shipping_email.duplicate_channels_reviewed' => true, 'shipping_mail_transport.enabled' => true]);
        $center = app(ShippingEmailCenter::class);
        $center->save([...ShippingNoticeTemplate::defaults(), 'enabled' => true], User::factory()->create()->id);

        return $center;
    }

    private function fixture(string $carrier = 'USPS', string $number = '9400111899561234567890', bool $domestic = false): Order
    {
        $warehouse = Warehouse::query()->firstOrCreate(['code' => $domestic ? '007' : 'US-AMZ'], ['slug' => $domestic ? '007' : 'us-amz', 'name' => 'Synthetic warehouse', 'type' => 'warehouse', 'is_active' => true, 'priority' => 10, 'is_domestic' => $domestic]);
        $order = Order::query()->create(['internal_order_number' => 'INT-'.uniqid(), 'erp_order_id' => 'ERP-'.uniqid(), 'source_type' => 'manual_other', 'order_kind' => 'customer', 'external_order_number' => 'WEB-'.uniqid(), 'order_date' => now()->toDateString(), 'order_status' => 'pending_shipment']);
        $order->address()->create(['recipient_name' => 'Synthetic Recipient', 'email' => 'fixture@example.test', 'phone' => '+15550100', 'country' => 'US', 'province_state' => 'CA', 'city' => 'City', 'address_line_1' => '1 Main St', 'postal_code' => '90001']);
        $order->items()->create(['product_summary' => 'Product & <Example>', 'sku' => 'SKU-1', 'quantity' => 2, 'unit_price' => '10.00', 'line_revenue' => '20.00']);
        $order->shipment()->create(['shipment_status' => 'pending', 'warehouse_id' => $warehouse->id, 'warehouse_selection_source' => 'manual', 'carrier' => $carrier, 'tracking_number' => $number]);

        return $order->fresh(['shipment', 'address', 'items']);
    }

    private function record(Order $order, ShippingEmailCenter $center, string $action = 'shipment.us_ny_oms_tracking_staged'): void
    {
        $s = $order->shipment()->firstOrFail();
        $marker = $center->auditMarker($s, 'fixture_authoritative');
        app(AuditRecorder::class)->record(AuditActor::system(AuditSource::InternalSystem), $action, Shipment::class, $s->id, ['tracking_number' => null], ['tracking_number' => $s->tracking_number, ...$marker], 'fixture');
    }

    private function actor(array $permissions): User
    {
        $role = Role::create(['key' => 'shipping-test-'.uniqid(), 'label' => 'Synthetic']);
        foreach ($permissions as $p) {
            $role->permissions()->attach(Permission::firstOrCreate(['key' => $p], ['label' => $p]));
        }
        $u = User::factory()->create(['is_active' => true]);
        $u->roles()->attach($role);

        return $u;
    }

    public function test_defaults_and_safe_preview_and_admin_settings(): void
    {
        $d = ShippingNoticeTemplate::defaults();
        self::assertSame($d, ShippingNoticeTemplate::validate($d));
        $this->actingAs($this->actor(['module.marketing']))->postJson('/marketing/emails/erp/shipping/preview', [...$d, 'mode' => 'domestic'])->assertForbidden();
        $this->actingAs($this->actor(['system.permissions.manage']))->postJson('/marketing/emails/erp/shipping/preview', [...$d, 'mode' => 'domestic'])->assertOk()->assertJsonPath('simulated', true)->assertJsonPath('from', 'shipping@beyourlover.com')->assertJsonPath('reply_to', 'support@beyourlover.com')->assertJsonMissing(['to' => 'preview@example.invalid']);
        $this->patchJson('/marketing/emails/erp/shipping/settings', [...$d, 'enabled' => true])->assertUnprocessable();
        $this->patchJson('/marketing/emails/erp/shipping/settings', [...$d, 'enabled' => false])->assertOk()->assertJsonPath('settings.enabled', false);
        $this->assertDatabaseCount('shipping_email_tasks', 0);
        $this->postJson('/marketing/emails/erp/shipping/preview', [...$d, 'mode' => 'usps', 'html' => $d['html'].'<img src="https://example.test/pixel">'])->assertUnprocessable();
    }

    public function test_existing_authorized_sender_selection_is_saved_off_and_not_automatic_permission(): void
    {
        $d = ShippingNoticeTemplate::defaults();
        $actor = $this->actor(['system.permissions.manage']);
        $manual = \Mockery::mock(app(MailSignatureService::class));
        $manual->shouldReceive('targets')->andReturn([['sender' => 'andy@beyourlover.com', 'canSend' => true], ['sender' => 'onlyread@beyourlover.com', 'canSend' => false], ['sender' => 'outside@example.test', 'canSend' => true]]);
        $this->app->instance(MailSignatureService::class, $manual);
        $this->actingAs($actor);
        $this->patchJson('/marketing/emails/erp/shipping/settings', [...$d, 'sender' => 'andy@beyourlover.com', 'enabled' => false])->assertOk()->assertJsonPath('settings.sender', 'andy@beyourlover.com')->assertJsonPath('settings.runtime_ready', false);
        $this->assertDatabaseHas('shipping_email_settings', ['sender' => 'andy@beyourlover.com', 'enabled' => false]);
        $this->postJson('/marketing/emails/erp/shipping/preview', [...$d, 'sender' => 'andy@beyourlover.com', 'mode' => 'usps'])->assertOk()->assertJsonPath('from', 'andy@beyourlover.com')->assertJsonPath('reply_to', 'support@beyourlover.com');
        foreach (['onlyread@beyourlover.com', 'unlisted@beyourlover.com', 'outside@example.test', "andy@beyourlover.com\r\nBcc:"] as $invalid) {
            $this->patchJson('/marketing/emails/erp/shipping/settings', [...$d, 'sender' => $invalid, 'enabled' => false])->assertUnprocessable();
        }
        $this->patchJson('/marketing/emails/erp/shipping/settings', [...$d, 'sender' => 'andy@beyourlover.com', 'enabled' => true])->assertUnprocessable();
        $this->assertDatabaseCount('shipping_email_tasks', 0);
    }

    public function test_sender_epoch_change_preserves_prior_receipts_and_only_verified_new_sender_can_enable(): void
    {
        $center = $this->activate();
        $actor = $this->actor(['system.permissions.manage']);
        $d = ShippingNoticeTemplate::defaults();
        config(['shipping_email.verified_senders' => ['shipping@beyourlover.com', 'andy@beyourlover.com']]);
        $o = $this->fixture();
        $this->record($o, $center);
        $center->materialize();
        $this->actingAs($actor)->patchJson('/marketing/emails/erp/shipping/settings', [...$d, 'sender' => 'andy@beyourlover.com', 'enabled' => true])->assertUnprocessable();
        $this->patchJson('/marketing/emails/erp/shipping/settings', [...$d, 'sender' => 'andy@beyourlover.com', 'enabled' => false])->assertOk();
        $this->assertDatabaseHas('shipping_email_tasks', ['sender' => 'shipping@beyourlover.com', 'status' => 'cancelled', 'transport_version' => 2]);
        $this->patchJson('/marketing/emails/erp/shipping/settings', [...$d, 'sender' => 'andy@beyourlover.com', 'enabled' => true])->assertOk()->assertJsonPath('settings.runtime_ready', true);
        $new = $this->fixture(number: '1234567890123456789012');
        $this->record($new, $center);
        $center->materialize();
        $this->assertDatabaseHas('shipping_email_tasks', ['sender' => 'andy@beyourlover.com', 'status' => 'pending', 'transport_version' => 2]);
        $this->assertDatabaseCount('shipping_email_tasks', 2);
        $migration = require database_path('migrations/2026_12_31_120000_add_sender_identity_to_shipping_email_center.php');
        try {
            $migration->down();
            self::fail('selected sender/receipt cannot be discarded');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Retain selected sender', $e->getMessage());
        }
        self::assertSame(2, DB::table('shipping_email_tasks')->count());

    }

    public function test_selected_sender_is_bound_at_event_and_late_old_receipt_never_changes_identity(): void
    {
        $center = $this->activate();
        $actor = $this->actor(['system.permissions.manage']);
        $d = ShippingNoticeTemplate::defaults();
        config(['shipping_email.verified_senders' => ['shipping@beyourlover.com', 'andy@beyourlover.com']]);
        $o = $this->fixture();
        $this->record($o, $center);
        $transport = new class implements ShippingMailTransport
        {
            public array $submits = [];

            public array $receipts = [];

            public function submit(array $payload, string $key): array
            {
                $this->submits[] = $payload['sender'];
                $receipt = ['state' => 'queued', 'idempotency_key' => $key, 'sender' => $payload['sender'], 'reply_to' => ShippingNoticeTemplate::REPLY_TO, 'request_hash' => ShippingMailPrivateTransport::requestHash($payload, $key)];
                $this->receipts[$key] = $receipt;

                return $payload['sender'] === 'andy@beyourlover.com' ? array_replace($receipt, ['sender' => 'shipping@beyourlover.com']) : $receipt;
            }

            public function status(string $key): array
            {
                return array_replace($this->receipts[$key], ['state' => 'accepted', 'accepted_at' => time()]);
            }
        };
        self::assertSame(1, $center->drain($transport)['attempts']);
        $this->assertDatabaseHas('shipping_email_tasks', ['sender' => 'shipping@beyourlover.com', 'status' => 'submitted']);
        $this->actingAs($actor)->patchJson('/marketing/emails/erp/shipping/settings', [...$d, 'sender' => 'andy@beyourlover.com', 'enabled' => false])->assertOk();
        $this->patchJson('/marketing/emails/erp/shipping/settings', [...$d, 'sender' => 'andy@beyourlover.com', 'enabled' => true])->assertOk();
        $next = $this->fixture(number: '94000000000000000000');
        $this->record($next, $center);
        self::assertSame(1, $center->drain($transport)['attempts']);
        $this->assertDatabaseHas('shipping_email_tasks', ['sender' => 'shipping@beyourlover.com', 'status' => 'accepted']);
        $this->assertDatabaseHas('shipping_email_tasks', ['sender' => 'andy@beyourlover.com', 'status' => 'uncertain', 'result_code' => 'RECEIPT_IDENTITY_MISMATCH']);
        $center->drain($transport);
        $this->assertDatabaseHas('shipping_email_tasks', ['sender' => 'andy@beyourlover.com', 'status' => 'accepted']);
        self::assertSame(['shipping@beyourlover.com', 'andy@beyourlover.com'], $transport->submits);
    }

    public function test_tracking_defaults_and_html_escapes_snapshot(): void
    {
        foreach (['TESTABC123', 'MOCK123456', 'N/A', 'abc', 'DEMO123456'] as $n) {
            self::assertFalse(ShippingNoticeTracking::valid($n));
        }
        self::assertSame('https://t.17track.net/en#nums=AB%2B123%2F456', ShippingNoticeTracking::link('4PX', 'AB+123/456', true)['tracking_url']);
        foreach (['USPS', 'DHL', 'UPS', 'FedEx', 'Royal Mail', 'Canada Post'] as $carrier) {
            self::assertStringNotContainsString('17track.net', ShippingNoticeTracking::link($carrier, 'AB123456789', false)['tracking_url'], $carrier);
        }
        self::assertSame('https://t.17track.net/en#nums=AB123456789', ShippingNoticeTracking::link('Unknown Carrier', 'AB123456789', false)['tracking_url']);
        $s = ShippingNoticeSnapshot::forShipment($this->fixture()->shipment);
        $p = ShippingNoticeTemplate::render(ShippingNoticeTemplate::defaults(), $s);
        self::assertStringContainsString('Product &amp; &lt;Example&gt;', $p['html']);
        self::assertStringContainsString('SKU-1', $p['html']);
        self::assertStringNotContainsString('Your order has shipped', $p['html']);
        self::assertSame('fixture@example.test', $p['to']);
    }

    public function test_committed_epoch_and_one_package_and_uncertain_readback(): void
    {
        $order = $this->fixture();
        $off = app(ShippingEmailCenter::class);
        $this->record($order, $off);
        self::assertSame(0, $off->materialize());
        $center = $this->activate();
        DB::beginTransaction();
        $this->record($order, $center);
        DB::rollBack();
        self::assertSame(0, $center->materialize());
        $this->record($order, $center);
        $this->record($order, $center);
        self::assertSame(2, $center->materialize());
        $this->assertDatabaseHas('shipping_email_tasks', ['status' => 'skipped', 'result_code' => 'PACKAGE_ALREADY_REGISTERED']);
        $transport = new class implements ShippingMailTransport
        {
            public int $sends = 0;

            public ?array $receipt = null;

            public bool $ready = false;

            public function submit(array $payload, string $key): array
            {
                $this->sends++;
                $this->receipt = ['state' => 'accepted', 'idempotency_key' => $key, 'sender' => ShippingNoticeTemplate::FROM, 'reply_to' => ShippingNoticeTemplate::REPLY_TO, 'request_hash' => ShippingMailPrivateTransport::requestHash($payload, $key), 'accepted_at' => time()];

                return ['state' => 'unavailable'];
            }

            public function status(string $key): array
            {
                return $this->ready ? $this->receipt : ['state' => 'unavailable'];
            }
        };
        self::assertSame(1, $center->drain($transport)['attempts']);
        self::assertSame(1, $transport->sends);
        $this->assertDatabaseHas('shipping_email_tasks', ['status' => 'uncertain']);
        $transport->ready = true;
        $center->drain($transport);
        $center->drain($transport);
        self::assertSame(1, $transport->sends);
        $this->assertDatabaseHas('shipping_email_tasks', ['status' => 'accepted', 'result_code' => 'SMTP_ACCEPTED']);
        self::assertSame('pending', $order->shipment()->first()->shipment_status);
    }

    public function test_kol_exact_contact_and_split_package_items_only(): void
    {
        $root = $this->fixture();
        $child = $this->fixture(number: '9400111899569876543210');
        $kol = Kol::create(['display_name' => 'Synthetic Influencer', 'contact_email' => 'kol@example.test', 'status' => 'active']);
        $root->update(['order_kind' => 'kol_fulfillment', 'kol_id' => $kol->id]);
        $root->address()->update(['email' => null]);
        $child->update(['order_kind' => 'fulfillment_derived', 'fulfillment_parent_id' => $root->id, 'fulfillment_role' => 'original']);
        $child->items()->update(['product_summary' => 'Only Child Product', 'sku' => 'CHILD-SKU']);
        $data = ShippingNoticeSnapshot::forShipment($child->shipment()->first());
        self::assertSame('kol@example.test', $data['recipient']);
        self::assertSame($root->id, $data['root_order_id']);
        self::assertSame(['CHILD-SKU'], array_column($data['items'], 'sku'));
        $payload = ShippingNoticeTemplate::render(ShippingNoticeTemplate::defaults(), $data);
        self::assertStringContainsString('Only Child Product', $payload['html']);
        self::assertStringNotContainsString('SKU-1', $payload['html']);
        $root->address()->update(['email' => 'different@example.test']);
        try {
            ShippingNoticeSnapshot::forShipment($child->shipment()->first());
            self::fail('conflicting recipient');
        } catch (\DomainException $e) {
            self::assertSame('RECIPIENT_CONFLICT', $e->getMessage());
        }
    }

    public function test_large_batch_is_paced_and_same_shipment_correction_does_not_resend(): void
    {
        $center = $this->activate();
        $orders = [];
        for ($i = 0; $i < 46; $i++) {
            $orders[] = $order = $this->fixture(number: '940011189956'.str_pad((string) $i, 10, '0', STR_PAD_LEFT));
            $this->record($order, $center);
        }
        self::assertSame(46, $center->materialize());
        $transport = new class implements ShippingMailTransport
        {
            public int $submits = 0;

            public array $receipts = [];

            public bool $accepted = false;

            public function submit(array $payload, string $key): array
            {
                $this->submits++;

                return $this->receipts[$key] = ['state' => 'queued', 'idempotency_key' => $key, 'sender' => ShippingNoticeTemplate::FROM, 'reply_to' => ShippingNoticeTemplate::REPLY_TO, 'request_hash' => ShippingMailPrivateTransport::requestHash($payload, $key)];
            }

            public function status(string $key): array
            {
                return $this->accepted ? array_replace($this->receipts[$key], ['state' => 'accepted', 'accepted_at' => time()]) : $this->receipts[$key];
            }
        };
        self::assertSame(1, $center->drain($transport)['attempts']);
        self::assertSame(0, $center->drain($transport)['attempts']);
        self::assertSame(45, DB::table('shipping_email_tasks')->where('status', 'pending')->count());
        $transport->accepted = true;
        self::assertSame(1, $center->drain($transport)['attempts']);
        $orders[0]->shipment()->update(['tracking_number' => '9400111899569999999999']);
        $this->record($orders[0], $center);
        self::assertSame(1, $center->materialize());
        $this->assertDatabaseHas('shipping_email_tasks', ['shipment_id' => $orders[0]->shipment->id, 'status' => 'skipped', 'result_code' => 'PACKAGE_ALREADY_REGISTERED']);
        for ($i = 0; $i < 45; $i++) {
            $center->drain($transport);
        }
        self::assertSame(46, $transport->submits);
        self::assertSame(46, DB::table('shipping_email_tasks')->where('status', 'accepted')->count());
    }

    public function test_distinct_explicit_physical_reshipment_and_invalid_prior_number(): void
    {
        $center = $this->activate();
        $order = $this->fixture();
        $this->record($order, $center);
        $center->materialize();
        $shipment = $order->shipment()->first();
        $old = ShippingNoticeSnapshot::forShipment($shipment);
        app(AuditRecorder::class)->record(AuditActor::system(AuditSource::InternalSystem), 'shipment.reshipped', Shipment::class, $shipment->id,
            ['tracking_number' => $shipment->tracking_number, 'shipped_at' => now()->toIso8601String(), 'shipment_status' => 'exception'], ['tracking_number' => null, 'shipment_status' => 'pending'], 'fixture_physical_reship');
        $shipment->update(['tracking_number' => '9400111899567777777777']);
        $new = ShippingNoticeSnapshot::forShipment($shipment->fresh());
        self::assertNotSame($old['package_instance'], $new['package_instance']);
        $this->record($order, $center);
        self::assertSame(1, $center->materialize());
        self::assertSame(2, DB::table('shipping_email_tasks')->whereNotNull('dispatch_key')->count());
        $invalid = $this->fixture(number: 'TEST123456');
        $this->record($invalid, $center);
        $center->materialize();
        $invalid->shipment()->update(['tracking_number' => '9400111899568888888888']);
        self::assertNotEmpty($center->auditMarker($invalid->shipment()->first(), 'manual_confirm_ship'));
        $migration = require database_path('migrations/2026_12_31_090000_create_shipping_email_center.php');
        try {
            $migration->down();
            self::fail('must retain populated receipts');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('evidence is populated', $e->getMessage());
        }
        self::assertSame(3, DB::table('shipping_email_tasks')->count());
    }

    public function test_exact_woocommerce_identity_and_unbound_outbound_title_does_not_leak(): void
    {
        $order = $this->fixture();
        $order->update(['source_type' => 'woocommerce', 'external_order_number' => 'C43210']);
        $order->externalReferences()->create(['provider' => 'woocommerce', 'connection_key' => config('services.woocommerce.connection_key'), 'reference' => '43210', 'provider_modified_at' => now()]);
        $outbound = Product::create(['sku' => 'OUTBOUND', 'name' => 'Wrong Outbound Title', 'woocommerce_product_id' => 88001, 'product_type' => 'simple', 'is_active' => true]);
        $order->items()->update(['source_sku' => 'ACTUAL-SOURCE', 'source_product_summary' => '原始中文名字', 'resolved_fulfillment_sku' => 'OUTBOUND', 'product_id' => $outbound->id]);
        $s = ShippingNoticeSnapshot::forShipment($order->shipment()->first());
        self::assertSame('#C43210', $s['order_number']);
        self::assertSame('ACTUAL-SOURCE', $s['items'][0]['name']);
        self::assertSame('ACTUAL-SOURCE', $s['items'][0]['sku']);
        $order->externalReferences()->delete();
        try {
            ShippingNoticeSnapshot::forShipment($order->shipment()->first());
            self::fail('unverified website order');
        } catch (\DomainException $e) {
            self::assertSame('ORDER_IDENTITY_UNVERIFIED', $e->getMessage());
        }
    }

    public function test_changed_recipient_and_placeholder_no_attempt(): void
    {
        $center = $this->activate();
        $order = $this->fixture();
        $this->record($order, $center);
        $order->address()->update(['email' => 'changed@example.test']);
        $this->record($this->fixture(number: 'TEST123456'), $center);
        $transport = \Mockery::mock(ShippingMailTransport::class);
        $transport->shouldNotReceive('submit');
        $transport->shouldNotReceive('status');
        self::assertSame(0, $center->drain($transport)['attempts']);
        $this->assertDatabaseHas('shipping_email_tasks', ['status' => 'skipped', 'result_code' => 'PACKAGE_OR_RECIPIENT_CHANGED']);
        $this->assertDatabaseHas('shipping_email_tasks', ['status' => 'skipped', 'result_code' => 'TRACKING_INVALID']);
    }
}
