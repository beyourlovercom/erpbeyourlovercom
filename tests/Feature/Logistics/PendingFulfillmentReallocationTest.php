<?php

namespace Tests\Feature\Logistics;

use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Orders\Application\OrderWarehouseRouting;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Products\Infrastructure\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PendingFulfillmentReallocationTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_pending_child_can_move_after_sibling_has_shipped_and_parent_snapshot_is_updated(): void
    {
        $user = $this->userWith(['orders.view', 'orders.edit', 'logistics.operate']);
        [$parent, $a, $b, $target] = $this->splitScenario();
        $aBefore = $a->shipment()->firstOrFail()->only(['warehouse_id', 'shipment_status', 'tracking_number', 'shipped_at']);
        $url = '/logistics/orders/'.$b->id.'/reallocate-pending-fulfillment';
        $this->actingAs($user)->postJson($url, ['warehouse_id' => $target->id])
            ->assertStatus(422);
        $this->assertNotSame($target->id, $b->shipment()->value('warehouse_id'));

        $this->actingAs($user)->postJson($url, [
            'warehouse_id' => $target->id,
            'note' => 'A already shipped; move only B.',
            'stock_exception_acknowledged' => true,
        ])->assertOk()
            ->assertJsonPath('status', 'reallocated')
            ->assertJsonPath('suffix', 'B')
            ->assertJsonPath('warehouse_id', $target->id);

        $a->refresh();
        $b->refresh();
        $this->assertSame($aBefore['warehouse_id'], $a->shipment()->value('warehouse_id'));
        $this->assertSame($aBefore['shipment_status'], $a->shipment()->value('shipment_status'));
        $this->assertSame($aBefore['tracking_number'], $a->shipment()->value('tracking_number'));
        $this->assertSame($target->id, $b->shipment()->value('warehouse_id'));
        $this->assertSame('pending', $b->shipment()->value('shipment_status'));
        $this->assertNull($b->shipment()->value('tracking_number'));

        $allocation = $parent->fulfillmentAllocation()->firstOrFail();
        $snapshot = $allocation->plan_snapshot;
        $this->assertSame('US-NY', $snapshot['segments'][1]['source_code']);
        $this->assertSame($target->id, $snapshot['segments'][1]['warehouse_id']);
        $this->assertSame('B', $snapshot['derived_orders'][1]['suffix']);
        $this->assertSame($target->id, $snapshot['derived_orders'][1]['warehouse_id']);
        $this->assertSame('partial_pending_fulfillment_reallocated', $snapshot['execution_status']);
        $this->assertSame('unknown', $snapshot['stock_exception_reallocations'][0]['warnings'][0]['reason']);
        $this->assertSame($user->id, $snapshot['stock_exception_reallocations'][0]['actor_id']);
        $this->assertStringStartsWith('partial:', $allocation->selected_plan_key);
    }

    public function test_cost_review_child_change_is_held_reject_preserves_sibling_and_approval_applies_once(): void
    {
        $user=$this->userWith(['orders.view','orders.edit','logistics.operate']);
        [$parent,$a,$b,$target]=$this->splitScenario();
        $admin=User::factory()->create(['is_active'=>true]);
        $admin->roles()->attach(Role::query()->firstOrCreate(['key'=>'role_preset_administrator'],['label'=>'管理员']));
        config(['allocation_cost_review.integration_ready'=>true]);
        $this->actingAs($admin)->patchJson('/logistics/allocation-cost-review/settings',['enabled'=>true,'threshold_usd'=>20,'expected_revision'=>0])->assertOk();
        $old=$b->shipment()->value('warehouse_id');
        $aBefore=\App\Modules\Inventory\Infrastructure\UsNyStockClock::utc(fn()=> $a->shipment()->firstOrFail()->getAttributes());
        $url='/logistics/orders/'.$b->id.'/reallocate-pending-fulfillment';
        $payload=['warehouse_id'=>$target->id,'stock_exception_acknowledged'=>true,'note'=>'调整 B 仓库'];
        $this->actingAs($user)->postJson($url,$payload)->assertOk()->assertJsonPath('status','cost_review_pending');
        $this->assertSame($old,$b->shipment()->value('warehouse_id'));
        $row=$b->fresh()->fulfillmentAllocation;
        $this->assertContains('partial_reallocation',$row->plan_snapshot['cost_review']['reasons']);
        $this->assertTrue(\App\Modules\Logistics\Application\AllocationCostReviewHold::blocks($b));
        $this->assertFalse(\App\Modules\Logistics\Application\AllocationCostReviewHold::blocks($a));
        $this->assertContains('分仓费用待管理员审核，暂不可导出发货',app(\App\Modules\Logistics\Application\Domestic\DomesticDispatchEligibility::class)->blockers($b));
        $files=app(\App\Modules\Logistics\Application\OverseaFiles\OverseaOutboundFileService::class);
        foreach(['us-ny','us-moreplus','us-3sm','de-tianyun','ca'] as $warehouse) {
            try {
                $files->export($warehouse,[$b->shipment()->firstOrFail()]);
                $this->fail('Held child exported: '.$warehouse);
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                $this->assertSame(409,$e->getStatusCode());
                $this->assertStringContainsString('费用审核未放行',$e->getMessage());
            }
        }
        try {
            DB::transaction(fn()=> \App\Modules\Logistics\Application\AllocationDispatchFence::lock($b->id,\App\Modules\Logistics\Application\AllocationDispatchFence::revision($b)));
            $this->fail('Held child claimed for dispatch.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(409,$e->getStatusCode());
            $this->assertStringContainsString('费用审核未放行',$e->getMessage());
        }

        $decide='/logistics/allocation-cost-review/'.$b->id.'/decide';
        $fingerprint=$row->plan_snapshot['cost_review']['fingerprint'];
        $this->postJson($decide,['decision'=>'approve','note'=>'无权','fingerprint'=>$fingerprint])->assertForbidden();
        $this->actingAs($admin)->getJson('/logistics/allocation-cost-review/'.$b->id.'/alternatives?fingerprint='.$fingerprint)->assertOk();
        $this->postJson($decide,['decision'=>'reject','note'=>'需进一步降低费用','fingerprint'=>$fingerprint])->assertOk()->assertJsonPath('status','cost_review_child_returned');
        $this->assertTrue(\App\Modules\Logistics\Application\AllocationCostReviewHold::blocks($b));
        $this->assertSame($old,$b->shipment()->value('warehouse_id'));
        $this->actingAs($user)->postJson($url,$payload)->assertOk()->assertJsonPath('status','cost_review_pending');
        $newFingerprint=$b->fresh()->fulfillmentAllocation->plan_snapshot['cost_review']['fingerprint'];
        $this->assertNotSame($fingerprint,$newFingerprint);
        $this->actingAs($admin)->postJson($decide,['decision'=>'approve','note'=>'确认新的实际仓','fingerprint'=>$fingerprint])->assertStatus(409);
        $this->postJson($decide,['decision'=>'approve','note'=>'确认新的实际仓','fingerprint'=>$newFingerprint])->assertOk()->assertJsonPath('status','submitted');
        $this->assertFalse(\App\Modules\Logistics\Application\AllocationCostReviewHold::blocks($b));
        $this->assertSame($target->id,$b->shipment()->value('warehouse_id'));
        $this->assertSame($aBefore,\App\Modules\Inventory\Infrastructure\UsNyStockClock::utc(fn()=> $a->shipment()->firstOrFail()->getAttributes()));
        $this->assertSame('US-NY',$parent->fresh()->fulfillmentAllocation->plan_snapshot['segments'][1]['source_code']);
        $this->postJson($decide,['decision'=>'approve','note'=>'重复','fingerprint'=>$newFingerprint])->assertStatus(409);
    }

    public function test_reallocation_to_factory_clears_overseas_carrier_and_service(): void
    {
        $user = $this->userWith(['orders.view', 'orders.edit', 'logistics.operate']);
        [, , $pending] = $this->splitScenario();
        $overseas = Warehouse::query()->where('code', 'US-NY')->firstOrFail();
        $factory = Warehouse::query()->where('code', 'FACTORY')->firstOrFail();
        $pending->shipment()->update([
            'warehouse_id' => $overseas->id, 'carrier' => 'USPS',
            'service' => 'USPS Priority Mail', 'carrier_selection_source' => 'automatic',
        ]);

        $this->actingAs($user)->postJson(
            '/logistics/orders/'.$pending->id.'/reallocate-pending-fulfillment',
            ['warehouse_id' => $factory->id, 'stock_exception_acknowledged' => true],
        )->assertOk();
        $this->assertDatabaseHas('shipments', [
            'order_id' => $pending->id, 'warehouse_id' => $factory->id,
            'carrier' => null, 'service' => null, 'carrier_selection_source' => null,
        ]);
    }

    public function test_shipped_child_cannot_be_reallocated(): void
    {
        $user = $this->userWith(['orders.view', 'orders.edit', 'logistics.operate']);
        [, $a, , $target] = $this->splitScenario();

        $this->actingAs($user)->postJson('/logistics/orders/'.$a->id.'/reallocate-pending-fulfillment', [
            'warehouse_id' => $target->id,
        ])->assertStatus(409);
    }

    public function test_pending_child_with_xlwms_attempt_cannot_be_reallocated_even_without_tracking(): void
    {
        $user = $this->userWith(['orders.view', 'orders.edit', 'logistics.operate']);
        [$parent, $a, $b, $target] = $this->splitScenario();
        $before = $b->shipment()->firstOrFail()->getAttributes();
        DB::table('xlwms_dispatch_attempts')->insert([
            'order_id' => $b->id, 'warehouse_id' => $before['warehouse_id'],
            'third_order_no' => 'SYNTHETIC-UNCERTAIN', 'state' => 'uncertain',
            'request_fingerprint' => str_repeat('0', 64), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($user)->postJson('/logistics/orders/'.$b->id.'/reallocate-pending-fulfillment', [
            'warehouse_id' => $target->id, 'stock_exception_acknowledged' => true,
        ])->assertStatus(409);
        $this->assertSame($before, $b->shipment()->firstOrFail()->getAttributes());
        $this->assertSame('submitted', $parent->fulfillmentAllocation()->firstOrFail()->status);
    }

    public function test_pending_child_requires_a_started_sibling_otherwise_full_reallocation_is_used(): void
    {
        $user = $this->userWith(['orders.view', 'orders.edit', 'logistics.operate']);
        [, $a, $b, $target] = $this->splitScenario();
        $a->shipment()->update(['shipment_status' => 'pending', 'tracking_number' => null, 'shipped_at' => null]);
        $a->forceFill(['order_status' => 'pending_shipment'])->save();

        $this->actingAs($user)->postJson('/logistics/orders/'.$b->id.'/reallocate-pending-fulfillment', [
            'warehouse_id' => $target->id,
        ])->assertStatus(409);
    }

    public function test_reactivated_unshipped_split_child_can_select_legacy_moreplus_and_other_active_warehouses(): void
    {
        $user = $this->userWith(['orders.view', 'orders.edit', 'logistics.operate']);
        [$parent, $a, $b, $ny] = $this->splitScenario();
        $la = Warehouse::query()->where('code', 'US-LA')->firstOrFail();
        $la->forceFill(['code' => 'us-la'])->save();
        $a->shipment()->update([
            'shipment_status' => 'pending', 'tracking_number' => null, 'shipped_at' => null,
        ]);
        $a->forceFill(['order_status' => 'pending_shipment'])->save();
        $siblingWarehouseId = (int) $b->shipment()->value('warehouse_id');

        $this->actingAs($user)->patchJson('/orders/'.$a->id.'/workflow-status', [
            'workflow_status' => 'pending_allocation', 'expected_workflow_revision' => 0,
        ])->assertOk();
        $this->assertDatabaseHas('orders', [
            'id' => $a->id, 'workflow_status' => 'pending_allocation',
            'routing_warehouse_code' => 'UNASSIGNED',
        ]);
        $this->assertNull($a->shipment()->value('warehouse_id'));

        foreach ([['code' => 'US-NY', 'id' => $ny->id], ['code' => 'US-LA', 'id' => $la->id]] as $target) {
            $options = collect(app(OrderWarehouseRouting::class)->options())->pluck('code')->all();
            $this->assertContains($target['code'], $options);

            $a->refresh();
            $this->actingAs($user)->patchJson('/orders/'.$a->id.'/warehouse-route', [
                'warehouse_code' => $target['code'],
                'expected_routing_revision' => (int) $a->routing_revision,
            ])->assertStatus(422)->assertJsonValidationErrors('stock_exception_acknowledged');
            $this->assertNull($a->shipment()->value('warehouse_id'));

            $this->actingAs($user)->patchJson('/orders/'.$a->id.'/warehouse-route', [
                'warehouse_code' => $target['code'],
                'expected_routing_revision' => (int) $a->routing_revision,
                'stock_exception_acknowledged' => true,
            ])->assertOk()->assertJsonPath('routing_warehouse.code', $target['code']);

            $this->assertDatabaseHas('orders', [
                'id' => $a->id, 'routing_warehouse_code' => $target['code'],
                'workflow_status' => 'pending_review',
            ]);
            $this->assertSame((int) $target['id'], (int) $a->shipment()->value('warehouse_id'));
            $this->assertSame($siblingWarehouseId, (int) $b->shipment()->value('warehouse_id'));
            $allocation = $parent->fulfillmentAllocation()->firstOrFail();
            $this->assertSame($target['code'], $allocation->plan_snapshot['segments'][0]['source_code']);
            $this->assertSame($target['code'], $allocation->plan_snapshot['derived_orders'][0]['warehouse_code']);

            if ($target['code'] !== 'US-LA') {
                $this->actingAs($user)->patchJson('/orders/'.$a->id.'/workflow-status', [
                    'workflow_status' => 'pending_allocation',
                    'expected_workflow_revision' => (int) $a->fresh()->workflow_revision,
                ])->assertOk();
            }
        }
    }

    public function test_reactivated_sending_split_child_without_physical_warehouse_can_be_assigned(): void
    {
        $user = $this->userWith(['orders.view', 'orders.edit', 'logistics.operate']);
        [, $a, $b, $ny] = $this->splitScenario();
        $a->shipment()->update([
            'shipment_status' => 'pending', 'tracking_number' => null, 'shipped_at' => null,
            'warehouse_id' => null, 'carrier' => null, 'service' => null,
        ]);
        $a->forceFill([
            'order_status' => 'pending_shipment', 'workflow_status' => 'sending',
            'routing_warehouse_code' => 'UNASSIGNED',
        ])->save();
        $originalSiblingWarehouse = (int) $b->shipment()->value('warehouse_id');

        $this->actingAs($user)->patchJson('/orders/'.$a->id.'/warehouse-route', [
            'warehouse_code' => 'US-NY',
            'expected_routing_revision' => 0,
            'stock_exception_acknowledged' => true,
        ])->assertOk()->assertJsonPath('routing_warehouse.code', 'US-NY');
        $this->assertSame((int) $ny->id, (int) $a->shipment()->value('warehouse_id'));
        $this->assertSame('sending', $a->fresh()->workflow_status);
        $this->assertSame($originalSiblingWarehouse, (int) $b->shipment()->value('warehouse_id'));
    }

    public function test_shipped_split_child_is_still_blocked_by_route_dropdown(): void
    {
        $user = $this->userWith(['orders.view', 'orders.edit', 'logistics.operate']);
        [, $shipped] = $this->splitScenario();
        $this->actingAs($user)->patchJson('/orders/'.$shipped->id.'/warehouse-route', [
            'warehouse_code' => 'US-NY',
            'expected_routing_revision' => 0,
        ])->assertStatus(409);
    }

    private function splitScenario(): array
    {
        $productA = Product::query()->create(['sku' => 'PARTIAL-A', 'name' => 'Partial A', 'product_type' => 'simple']);
        $productB = Product::query()->create(['sku' => 'PARTIAL-B', 'name' => 'Partial B', 'product_type' => 'simple']);
        $la = Warehouse::query()->updateOrCreate(['code' => 'US-LA'], ['slug' => 'partial-la', 'name' => '美西 MorePlus 仓', 'country_code' => 'US', 'is_active' => true]);
        $factory = Warehouse::query()->updateOrCreate(['code' => 'FACTORY'], ['slug' => 'partial-factory', 'name' => '国内工厂', 'country_code' => 'CN', 'is_active' => true]);
        $ny = Warehouse::query()->updateOrCreate(['code' => 'US-NY'], ['slug' => 'partial-ny', 'name' => '美东纽约仓', 'country_code' => 'US', 'is_active' => true]);

        $parent = Order::query()->create([
            'internal_order_number' => 'PARTIAL-ROOT-'.uniqid(),
            'erp_order_id' => '007-0919-cPARTIAL'.random_int(100, 999),
            'source_type' => 'manual', 'order_kind' => 'customer', 'external_order_number' => 'PARTIAL-BIZ-'.uniqid(),
            'order_date' => '2026-09-19', 'order_status' => 'pending_shipment', 'currency' => 'USD',
        ]);
        $parent->address()->create(['recipient_name' => 'Partial Customer', 'country' => 'US', 'province_state' => 'NY', 'city' => 'New York', 'address_line_1' => '100 Partial St', 'postal_code' => '10001']);
        $itemA = $parent->items()->create(['product_id' => $productA->id, 'product_summary' => $productA->name, 'sku' => $productA->sku, 'quantity' => 1, 'unit_price' => '20.00', 'line_revenue' => '20.00']);
        $itemB = $parent->items()->create(['product_id' => $productB->id, 'product_summary' => $productB->name, 'sku' => $productB->sku, 'quantity' => 2, 'unit_price' => '30.00', 'line_revenue' => '60.00']);

        $a = $this->child($parent, 'A', $itemA, $la, 'shipped', 'TRACK-A');
        $b = $this->child($parent, 'B', $itemB, $factory, 'pending', null);

        $parent->fulfillmentAllocation()->create([
            'status' => 'submitted', 'decision_source' => 'manual', 'selected_plan_key' => 'manual:original',
            'plan_snapshot' => [
                'plan_key' => 'manual:original', 'plan_type' => 'split', 'is_split' => true, 'shipment_count' => 2,
                'segments' => [
                    ['source_code' => 'US-LA', 'warehouse_id' => $la->id, 'warehouse_name' => $la->name, 'carrier' => 'USPS', 'service' => 'Ground', 'items' => [['order_item_id' => $itemA->id, 'quantity' => 1]]],
                    ['source_code' => 'FACTORY', 'warehouse_id' => $factory->id, 'warehouse_name' => $factory->name, 'carrier' => '4PX', 'service' => '普通', 'items' => [['order_item_id' => $itemB->id, 'quantity' => 2]]],
                ],
                'derived_orders' => [
                    ['order_id' => $a->id, 'suffix' => 'A', 'warehouse_id' => $la->id, 'warehouse_code' => 'US-LA', 'warehouse_name' => $la->name, 'carrier' => 'USPS', 'service' => 'Ground'],
                    ['order_id' => $b->id, 'suffix' => 'B', 'warehouse_id' => $factory->id, 'warehouse_code' => 'FACTORY', 'warehouse_name' => $factory->name, 'carrier' => '4PX', 'service' => '普通'],
                ],
            ],
            'manual_assignments' => [
                ['order_item_id' => $itemA->id, 'source_code' => 'US-LA', 'carrier' => 'USPS', 'service' => 'Ground'],
                ['order_item_id' => $itemB->id, 'source_code' => 'FACTORY', 'carrier' => '4PX', 'service' => '普通'],
            ],
        ]);

        return [$parent->fresh(), $a->fresh(), $b->fresh(), $ny];
    }

    private function child(Order $parent, string $suffix, $sourceItem, Warehouse $warehouse, string $status, ?string $tracking): Order
    {
        $child = Order::query()->create([
            'fulfillment_parent_id' => $parent->id, 'fulfillment_suffix' => $suffix, 'fulfillment_role' => 'original',
            'internal_order_number' => 'FULF-'.$parent->id.'-'.$suffix, 'erp_order_id' => $parent->erp_order_id.$suffix,
            'source_type' => 'manual_other', 'order_kind' => 'fulfillment_derived', 'order_date' => $parent->order_date,
            'order_status' => $status === 'shipped' ? 'shipped' : 'pending_shipment', 'currency' => 'USD',
        ]);
        $child->items()->create([
            'product_id' => $sourceItem->product_id, 'product_summary' => $sourceItem->product_summary, 'sku' => $sourceItem->sku,
            'source_sku' => $sourceItem->sku, 'resolved_fulfillment_sku' => $sourceItem->sku,
            'quantity' => $sourceItem->quantity, 'unit_price' => $sourceItem->unit_price, 'line_revenue' => $sourceItem->line_revenue,
        ]);
        $child->shipment()->create([
            'shipment_status' => $status, 'warehouse_id' => $warehouse->id, 'warehouse_selection_source' => 'allocation',
            'carrier' => $status === 'shipped' ? 'USPS' : '4PX', 'service' => $status === 'shipped' ? 'Ground' : '普通',
            'tracking_number' => $tracking, 'shipped_at' => $tracking ? now() : null,
        ]);

        return $child;
    }

    private function userWith(array $permissions): User
    {
        $role = Role::query()->create(['key' => 'partial-reallocation-'.uniqid(), 'label' => 'Partial Reallocation']);
        foreach ($permissions as $permission) {
            $role->permissions()->firstOrCreate(['key' => $permission], ['label' => $permission]);
        }
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);

        return $user;
    }
}
