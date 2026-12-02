<?php

namespace Tests\Feature\Orders;

use App\Models\Role;
use App\Models\User;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class ShipmentNotificationTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/orders/collaboration/shipment-notifications';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite()->withHeader('Accept', 'application/json');
    }

    private function actor(array $permissions): User
    {
        $role = Role::create(['key' => 'notification-'.uniqid(), 'label' => 'Notification Test']);
        foreach ($permissions as $permission) {
            $role->permissions()->firstOrCreate(['key' => $permission], ['label' => $permission]);
        }
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);
        return $user;
    }

    private function order(string $number, ?string $tracking, ?int $partner = 1, string $status = 'pending_shipment'): Order
    {
        $order = Order::query()->create([
            'source_type' => $partner === null ? 'manual' : 'collaboration',
            'order_kind' => 'customer', 'collaboration_partner_id' => $partner,
            'internal_order_number' => $number, 'external_order_number' => 'SOURCE-'.$number,
            'erp_order_id' => $number, 'order_date' => '2026-11-25',
            'order_status' => $status, 'currency' => 'USD',
        ]);
        $order->shipment()->create(['shipment_status' => 'pending', 'carrier' => 'USPS', 'tracking_number' => $tracking]);
        return $order;
    }

    public function test_notification_cycle_count_partner_export_audit_and_status_independence(): void
    {
        $actor = $this->actor(['orders.view', 'orders.edit', 'customers.view']);
        $a = $this->order('CY10001-007', '00123456');
        $b = $this->order('CY10002-007', '01234567', 1, 'shipped');
        $other = $this->order('AJ10003-007', 'OTHER-TRACK', 2);
        $this->order('CY10004-007', null);
        $this->order('CY10005-007', '   ');
        $this->order('CY10006-007', 'CANCELLED', 1, 'cancelled');
        $archived = $this->order('CY10007-007', 'ARCHIVED');
        $archived->update(['operational_archived_at' => now()]);
        $trashed = $this->order('CY10008-007', 'TRASHED');
        $trashed->delete();
        $this->order('REGULAR-001', 'NONPARTNER', null);

        $this->actingAs($actor)->get('/orders/collaboration?view=unnotified&partner_id=1')
            ->assertOk()->assertInertia(fn (Assert $p) => $p->component('Orders/Index')
                ->where('orders.total', 2)->where('collaborationUnnotifiedCount', 2)
                ->where('canManageShipmentNotifications', true)
                ->where('orders.data.0.shipment_notification_status', '未通知'));
        $this->get('/orders/collaboration?view=unnotified')
            ->assertOk()->assertInertia(fn (Assert $p) => $p->where('orders.total', 3)->where('collaborationUnnotifiedCount', 3));
        $csv = $this->get('/orders/collaboration/export?view=unnotified&partner_id=1&'.http_build_query(['order_ids' => [$a->id, $b->id]]))
            ->assertOk()->streamedContent();
        $this->assertStringContainsString('00123456', $csv);
        $this->assertStringNotContainsString('OTHER-TRACK', $csv);
        $this->assertNull($a->fresh()->shipment_notified_at);

        $this->patchJson(self::URL, ['order_ids' => [$a->id, $b->id], 'notified' => true])
            ->assertOk()->assertJsonPath('changed', 2);
        $a->refresh(); $b->refresh();
        $this->assertNotNull($a->shipment_notified_at);
        $this->assertSame($actor->id, $a->shipment_notified_by);
        $this->assertSame('pending_shipment', $a->order_status->value);
        $this->assertSame('shipped', $b->order_status->value);
        $this->assertSame('pending', $a->shipment->shipment_status);
        $this->assertSame('00123456', $a->shipment->tracking_number);
        $this->assertNull($other->fresh()->shipment_notified_at);
        $markedAt = $a->shipment_notified_at->toIso8601String();
        $this->assertDatabaseHas('audit_records', ['action' => 'order.shipment_notified', 'entity_id' => (string) $a->id, 'actor_id' => (string) $actor->id]);
        $this->patchJson(self::URL, ['order_ids' => [$a->id], 'notified' => true])
            ->assertOk()->assertJsonPath('changed', 0);
        $this->assertSame($markedAt, $a->fresh()->shipment_notified_at->toIso8601String());
        $this->get('/orders/collaboration?view=unnotified&partner_id=1')
            ->assertOk()->assertInertia(fn (Assert $p) => $p->where('orders.total', 0)->where('collaborationUnnotifiedCount', 0));

        $a->shipment()->update(['tracking_number' => 'NEWTRACK']);
        $this->assertNotNull($a->fresh()->shipment_notified_at);
        $this->patchJson(self::URL, ['order_ids' => [$a->id], 'notified' => false])
            ->assertOk()->assertJsonPath('changed', 1);
        $this->assertNull($a->fresh()->shipment_notified_at);
        $this->assertNull($a->fresh()->shipment_notified_by);
        $this->assertDatabaseHas('audit_records', ['action' => 'order.shipment_notification_revoked', 'entity_id' => (string) $a->id]);
        $this->patchJson(self::URL, ['order_ids' => [$a->id], 'notified' => false])
            ->assertOk()->assertJsonPath('changed', 0);
        $this->get('/orders/collaboration?view=unnotified&partner_id=1')
            ->assertOk()->assertInertia(fn (Assert $p) => $p->where('orders.total', 1)->where('collaborationUnnotifiedCount', 1));
    }

    public function test_collaboration_root_uses_active_child_tracking_everywhere(): void
    {
        $actor = $this->actor(['orders.view', 'orders.edit', 'customers.view']);
        $root = $this->order('CY30001-007', null);
        $child = function (Order $parent, string $suffix, string $tracking, string $role = 'original', string $status = 'pending_shipment'): Order {
            $order = $this->order($parent->erp_order_id.$suffix, $tracking, null, $status);
            $order->forceFill(['order_kind' => 'fulfillment_derived', 'fulfillment_parent_id' => $parent->id,
                'fulfillment_role' => $role, 'fulfillment_suffix' => $suffix])->save();
            return $order;
        };
        $a = $child($root, 'A', '00123456');
        $b = $child($root, 'B', '00987654');
        $b->shipment()->update(['carrier' => 'DHL']);
        $child($root, 'C', '00123456', 'replacement');
        $child($root, 'D', 'SUPERSEDED', 'superseded_original');
        $child($root, 'E', 'CANCELLED', 'original', 'cancelled');
        $archived = $child($root, 'F', 'ARCHIVED');
        $archived->forceFill(['operational_archived_at' => now()])->save();
        $child($root, 'G', 'TRASHED')->delete();
        $empty = $this->order('CY30002-007', null);
        $child($empty, 'A', '   ');
        $child($empty, 'B', 'OLD', 'superseded_original');

        $this->actingAs($actor)->get('/orders/collaboration?view=unnotified&partner_id=1')
            ->assertOk()->assertInertia(fn (Assert $p) => $p->where('orders.total', 1)
                ->where('collaborationUnnotifiedCount', 1)
                ->where('orders.data.0.erp_order_id', $root->erp_order_id)
                ->where('orders.data.0.collaboration_tracking.tracking_number', '00123456 / 00987654')
                ->where('orders.data.0.collaboration_tracking.carrier', 'USPS / DHL')
                ->where('orders.data.0.shipment_notification_status', '未通知')
                ->where('orders.data.0.shipment.tracking_number', null));
        config(['order_field_registry.pilot' => true]);
        $this->get('/orders/collaboration?view=unnotified&order_fields=of__shipments__tracking_number,of__shipments__carrier')
            ->assertOk()->assertInertia(fn (Assert $p) => $p
                ->where('orderFields.values.'.$root->id.'.of__shipments__tracking_number', '00123456 / 00987654')
                ->where('orderFields.values.'.$root->id.'.of__shipments__carrier', 'USPS / DHL'));
        foreach (['search=00987654', 'grid_tracking=00987654', 'grid_carrier=DHL'] as $filter) {
            $this->get('/orders/collaboration?'.$filter)->assertOk()
                ->assertInertia(fn (Assert $p) => $p->where('orders.total', 1)->where('orders.data.0.id', $root->id));
        }
        $this->get('/orders/collaboration?grid_carrier=USPS')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('orders.total', 2));
        $this->get('/customers/orders/'.$root->id)->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('order.shipment_notification_status', '未通知'));
        $csv = $this->get('/orders/collaboration/export?'.http_build_query(['order_ids' => [$root->id]]))->assertOk()->streamedContent();
        $this->assertStringContainsString('00123456 / 00987654', $csv);
        $this->assertStringContainsString('USPS / DHL', $csv);
        $filteredCsv = $this->get('/orders/collaboration/export?grid_tracking=00987654')->assertOk()->streamedContent();
        $this->assertStringContainsString($root->erp_order_id, $filteredCsv);
        $this->assertStringNotContainsString($empty->erp_order_id, $filteredCsv);
        foreach (['SUPERSEDED', 'CANCELLED', 'ARCHIVED', 'TRASHED'] as $invalid) {
            $this->assertStringNotContainsString($invalid, $csv);
        }
        $this->patchJson(self::URL, ['order_ids' => [$root->id, $empty->id], 'notified' => true])->assertUnprocessable();
        $this->assertNull($root->fresh()->shipment_notified_at);
        $this->patchJson(self::URL, ['order_ids' => [$root->id], 'notified' => true])->assertOk()->assertJsonPath('changed', 1);
        $this->assertNotNull($root->fresh()->shipment_notified_at);
        $this->assertNull($a->fresh()->shipment_notified_at);
        $this->assertNull($root->fresh()->shipment->tracking_number);
        $this->assertSame('00123456', $a->fresh()->shipment->tracking_number);
        $this->get('/orders/collaboration?view=unnotified')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('orders.total', 0)->where('collaborationUnnotifiedCount', 0));
        $this->patchJson(self::URL, ['order_ids' => [$root->id], 'notified' => false])->assertOk()->assertJsonPath('changed', 1);
    }

    public function test_unauthorized_or_invalid_batches_do_not_partially_write(): void
    {
        $operator = $this->actor(['orders.view', 'orders.edit', 'customers.view']);
        $viewer = $this->actor(['orders.view']);
        $kol = $this->actor(['orders.view', 'orders.edit', 'kol.view']);
        $valid = $this->order('CY20001-007', 'TRACK');
        $pending = $this->order('CY20002-007', null);
        $outside = $this->order('REGULAR-002', 'TRACK', null);
        $cancelled = $this->order('CY20003-007', 'TRACK', 1, 'cancelled');
        $archived = $this->order('CY20004-007', 'TRACK');
        $archived->update(['operational_archived_at' => now()]);
        foreach ([$viewer, $kol] as $actor) {
            $this->actingAs($actor)->patchJson(self::URL, ['order_ids' => [$valid->id], 'notified' => true])->assertForbidden();
        }
        $this->actingAs($operator);
        foreach ([$pending->id, $outside->id, $cancelled->id, $archived->id, 99999999, $valid->id] as $invalid) {
            $this->patchJson(self::URL, ['order_ids' => [$valid->id, $invalid], 'notified' => true])->assertUnprocessable();
            $this->assertNull($valid->fresh()->shipment_notified_at);
        }
        $this->patchJson(self::URL, ['order_ids' => [], 'notified' => true])->assertUnprocessable();
        $this->assertDatabaseMissing('audit_records', ['action' => 'order.shipment_notified']);
    }
}
