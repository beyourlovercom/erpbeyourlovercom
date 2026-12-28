<?php

namespace Tests\Feature\Logistics;

use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Inventory\Infrastructure\Models\WarehouseInventory;
use App\Modules\Inventory\Infrastructure\UsNyStockClock;
use App\Modules\Logistics\Application\AllocationCostReviewHold;
use App\Modules\Logistics\Application\AllocationDispatchFence;
use App\Modules\Logistics\Application\Domestic\DomesticDispatchEligibility;
use App\Modules\Logistics\Application\FulfillmentAllocationSubmissionService;
use App\Modules\Logistics\Application\OverseaFiles\OverseaOutboundFileService;
use App\Modules\Logistics\Application\PendingFulfillmentReallocationService;
use App\Modules\Orders\Application\OrderWarehouseRouting;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductWarehouseSku;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class PendingFulfillmentReallocationTest extends TestCase
{
    use RefreshDatabase;

    public function test_replacement_returns_to_allocation_and_routes_independently_of_original_family(): void
    {
        $user = $this->userWith(['orders.view', 'orders.edit', 'logistics.view', 'logistics.operate']);
        [$parent, $a, $b, $ny] = $this->splitScenario();
        $parent->forceFill(['order_status' => 'completed'])->save();
        $parentBefore = $parent->fresh()->getAttributes();
        $allocationBefore = $parent->fulfillmentAllocation()->firstOrFail()->getAttributes();
        $aBefore = $a->shipment()->firstOrFail()->getAttributes();
        $bBefore = $b->shipment()->firstOrFail()->getAttributes();
        $replacement = $this->child($parent, 'R1', $parent->items()->firstOrFail(), $ny, 'pending', null);
        $replacement->forceFill(['fulfillment_role' => 'replacement', 'workflow_status' => 'exception'])->save();
        $replacement->items()->update(['unit_price' => '0.00', 'line_revenue' => '0.00']);
        $replacement->address()->create($parent->address->only(['recipient_name','country','province_state','city','address_line_1','postal_code']));
        $this->actingAs($user)->patchJson('/orders/'.$replacement->id.'/workflow-status', [
            'workflow_status' => 'pending_allocation', 'expected_workflow_revision' => 0,
        ])->assertOk()->assertJsonPath('workflow_status.code', 'pending_allocation');
        $replacement->refresh();
        $this->withoutVite();
        config(['inertia.testing.ensure_pages_exist' => false]);
        $this->get('/logistics/wait-stock?global_grid=1&search='.$replacement->erp_order_id)->assertOk()
            ->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page->where('orders.total', 1)
                ->where('orders.data.0.id', $replacement->id)
                ->where('orders.data.0.replacement_manual_route', true)
                ->where('orders.data.0.order_url', '/customers/orders/'.$replacement->id));
        $this->assertSame('pending_allocation', app(\App\Modules\Orders\Application\OrderProgressResolver::class)->resolve($replacement));
        $this->assertSame(1, app(\App\Modules\Logistics\Application\LogisticsStatusSummary::class)->pendingAllocationQuery()->whereKey($replacement->id)->count());
        $this->assertSame(0, app(\App\Modules\Orders\Application\OrderProgressQuery::class)->applyPhase(Order::query(), 'exception')->whereKey($replacement->id)->count());
        $this->patchJson('/orders/'.$replacement->id.'/workflow-status', [
            'workflow_status' => 'sending', 'expected_workflow_revision' => (int) $replacement->workflow_revision,
        ])->assertStatus(409);
        $replacement->forceFill(['workflow_status' => 'sending'])->save();
        $this->assertSame('pending_allocation', app(\App\Modules\Orders\Application\OrderProgressResolver::class)->resolve($replacement->fresh()));
        $this->assertSame(1, app(\App\Modules\Orders\Application\OrderProgressQuery::class)->pendingAllocation(Order::query())->whereKey($replacement->id)->count());
        $this->assertSame(0, app(\App\Modules\Orders\Application\OrderProgressQuery::class)->readyForShipment(Order::query())->whereKey($replacement->id)->count());
        $this->patchJson('/orders/'.$replacement->id.'/warehouse-route', [
            'warehouse_code' => 'US-NY', 'expected_routing_revision' => (int) $replacement->routing_revision,
            'stock_exception_acknowledged' => true,
        ])->assertOk()->assertJsonPath('routing_warehouse.code', 'US-NY');
        $replacement->refresh();
        $this->assertSame('pending_review', $replacement->workflow_status);
        $this->assertSame((int) $ny->id, (int) $replacement->shipment->warehouse_id);
        $this->assertSame('R1', $replacement->fulfillment_suffix);
        $this->assertSame($parentBefore, $parent->fresh()->getAttributes());
        $this->assertSame($allocationBefore, $parent->fulfillmentAllocation()->firstOrFail()->getAttributes());
        $this->assertSame($aBefore, $a->shipment()->firstOrFail()->getAttributes());
        $this->assertSame($bBefore, $b->shipment()->firstOrFail()->getAttributes());
        $replacement->shipment()->update(['tracking_number' => 'DO-NOT-RESET']);
        $this->patchJson('/orders/'.$replacement->id.'/workflow-status', [
            'workflow_status' => 'pending_allocation', 'expected_workflow_revision' => (int) $replacement->workflow_revision,
        ])->assertStatus(409);
        $this->patchJson('/orders/'.$replacement->id.'/warehouse-route', [
            'warehouse_code' => 'FACTORY', 'expected_routing_revision' => (int) $replacement->routing_revision,
            'stock_exception_acknowledged' => true,
        ])->assertStatus(409);
        $this->assertSame('DO-NOT-RESET', $replacement->shipment()->value('tracking_number'));
    }

    public function test_replacement_cost_review_keeps_original_allocation_and_applies_only_after_approval(): void
    {
        $user = $this->userWith(['orders.view', 'orders.edit', 'logistics.view', 'logistics.operate']);
        $admin = User::factory()->create(['is_active' => true]);
        $admin->roles()->attach(Role::query()->firstOrCreate(['key' => 'role_preset_administrator'], ['label' => '管理员']));
        [$parent, $a, $b, $ny] = $this->splitScenario();
        $before = $parent->fulfillmentAllocation()->firstOrFail()->getAttributes();
        $replacement = $this->child($parent, 'R2', $parent->items()->firstOrFail(), $ny, 'pending', null);
        $replacement->forceFill(['fulfillment_role' => 'replacement', 'workflow_status' => 'exception'])->save();
        $replacement->items()->update(['unit_price' => '0.00', 'line_revenue' => '0.00']);
        $replacement->address()->create($parent->address->only(['recipient_name','country','province_state','city','address_line_1','postal_code']));
        $this->actingAs($user)->patchJson('/orders/'.$replacement->id.'/workflow-status', [
            'workflow_status' => 'pending_allocation', 'expected_workflow_revision' => 0,
        ])->assertOk();
        $parent->forceFill(['source_type' => 'website', 'order_kind' => 'customer'])->save();
        config(['allocation_cost_review.integration_ready' => true]);
        $this->actingAs($admin)->patchJson('/logistics/allocation-cost-review/settings', ['enabled' => true, 'threshold_usd' => 20, 'expected_revision' => 0])->assertOk();
        Http::fake();
        $url = '/orders/'.$replacement->id.'/warehouse-route';
        $payload = ['warehouse_code' => 'US-NY', 'expected_routing_revision' => (int) $replacement->fresh()->routing_revision, 'stock_exception_acknowledged' => true];
        $this->actingAs($user)->patchJson($url, $payload)->assertOk()->assertJsonPath('routing_warehouse.cost_review_pending', true);
        $this->assertNull($replacement->shipment()->value('warehouse_id'));
        $this->assertTrue(AllocationCostReviewHold::blocks($replacement));
        $fingerprint = $replacement->fresh()->fulfillmentAllocation->plan_snapshot['cost_review']['fingerprint'];
        $this->actingAs($admin)->postJson('/logistics/allocation-cost-review/'.$replacement->id.'/decide', [
            'decision' => 'approve', 'note' => '补发费用已审核', 'fingerprint' => $fingerprint,
        ])->assertOk()->assertJsonPath('status', 'submitted');
        $this->assertSame((int) $ny->id, (int) $replacement->shipment()->value('warehouse_id'));
        $this->assertSame('pending_review', $replacement->fresh()->workflow_status);
        $this->assertSame($before, $parent->fulfillmentAllocation()->firstOrFail()->getAttributes());
        Http::assertNotSent(fn ($request) => $request->method() === 'POST');
    }

    public function test_only_pending_child_can_move_after_sibling_has_shipped_and_parent_snapshot_is_updated(): void
    {
        $user = $this->userWith(['orders.view', 'orders.edit', 'logistics.operate']);
        [$parent, $a, $b, $target] = $this->splitScenario();
        $aBefore = $a->shipment()->firstOrFail()->only(['warehouse_id', 'shipment_status', 'tracking_number', 'shipped_at']);
        $url = '/logistics/orders/'.$b->id.'/reallocate-pending-fulfillment';
        $this->actingAs($user)->postJson($url, [
            'warehouse_id' => $target->id,
            'note' => 'A already shipped; move only B.',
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
        $this->assertSame('provider_stock_unknown', $snapshot['stock_exception_reallocations'][0]['warnings'][0]['reason']);
        $this->assertSame($user->id, $snapshot['stock_exception_reallocations'][0]['actor_id']);
        $this->assertStringStartsWith('partial:', $allocation->selected_plan_key);
    }

    public function test_staff_unsubmitted_transfer_preserves_identity_across_six_warehouse_sources_and_targets(): void
    {
        $operator = $this->userWith(['orders.view', 'logistics.view', 'logistics.operate']);
        $viewer = $this->userWith(['orders.view', 'logistics.view']);
        Http::preventStrayRequests();
        Http::fake();
        $codes = ['US-LA', 'US-NY', 'US-SM', 'DE', 'CA', 'FACTORY'];
        foreach ($codes as $index => $sourceCode) {
            [$parent, $a, $b] = $this->splitScenario();
            $source = Warehouse::query()->firstOrCreate(['code' => $sourceCode], ['slug' => strtolower($sourceCode), 'name' => $sourceCode, 'is_active' => true]);
            $targetCode = $codes[($index + 1) % count($codes)];
            $target = Warehouse::query()->firstOrCreate(['code' => $targetCode], ['slug' => strtolower($targetCode), 'name' => $targetCode, 'is_active' => true]);
            $b->shipment()->update(['warehouse_id' => $source->id]);
            $b->forceFill(['routing_warehouse_code' => $sourceCode, 'workflow_status' => 'sending'])->save();
            $allocation = $parent->fulfillmentAllocation;
            $snapshot = $allocation->plan_snapshot;
            $snapshot['segments'][1]['source_code'] = $sourceCode;
            $snapshot['segments'][1]['warehouse_id'] = $source->id;
            $snapshot['derived_orders'][1]['warehouse_id'] = $source->id;
            $snapshot['derived_orders'][1]['warehouse_code'] = $sourceCode;
            $allocation->update(['plan_snapshot' => $snapshot]);
            if ($sourceCode === 'US-LA') {
                $bid = $this->historicalSkippedBatch($b, $operator);
            }
            $before = $a->shipment()->firstOrFail()->getAttributes();
            $payload = ['warehouse_id' => $target->id, 'expected_workflow_revision' => (int) $b->workflow_revision,
                'expected_routing_revision' => (int) $b->routing_revision, 'confirmed' => true, 'note' => '核实未建单，员工调整发货仓'];
            $url = '/logistics/orders/'.$b->id.'/transfer-unsubmitted-fulfillment';
            $this->actingAs($viewer)->postJson($url, $payload)->assertForbidden();
            $this->actingAs($operator)->postJson($url, $payload)->assertOk()
                ->assertJsonPath('status', 'reallocated')->assertJsonPath('order_id', $b->id)
                ->assertJsonPath('warehouse_id', $target->id)->assertJsonPath('provider_post', false);
            $this->assertSame($parent->id, $b->fresh()->fulfillment_parent_id);
            $this->assertSame('B', $b->fresh()->fulfillment_suffix);
            $this->assertSame('pending_review', $b->fresh()->workflow_status);
            $this->assertSame($targetCode, $b->fresh()->routing_warehouse_code);
            $this->assertSame($before, $a->shipment()->firstOrFail()->getAttributes());
            $this->assertSame($targetCode, $parent->fresh()->fulfillmentAllocation->plan_snapshot['segments'][1]['source_code']);
            if ($sourceCode === 'US-LA') {
                $this->assertDatabaseHas('shipout_production_batch_items', ['batch_id' => $bid, 'status' => 'skipped']);
            }
        }
        $this->assertDatabaseCount('xlwms_dispatch_attempts', 0);
        $this->assertDatabaseCount('shipout_dispatch_attempts', 0);
        Http::assertNothingSent();
    }

    public function test_staff_transfer_cannot_use_historical_unknown_attempt_or_bypass_cost_review(): void
    {
        $operator = $this->userWith(['orders.view', 'logistics.view', 'logistics.operate']);
        $admin = User::factory()->create(['is_active' => true]);
        $admin->roles()->attach(Role::query()->firstOrCreate(['key' => 'role_preset_administrator'], ['label' => '管理员']));
        [$parent, $a, $b, $target] = $this->splitScenario();
        $parent->forceFill(['source_type' => 'website', 'order_kind' => 'customer'])->save();
        config(['allocation_cost_review.integration_ready' => true]);
        $this->actingAs($admin)->patchJson('/logistics/allocation-cost-review/settings', ['enabled' => true, 'threshold_usd' => 20, 'expected_revision' => 0])->assertOk();
        $url = '/logistics/orders/'.$b->id.'/transfer-unsubmitted-fulfillment';
        $payload = ['warehouse_id' => $target->id, 'expected_workflow_revision' => (int) $b->workflow_revision,
            'expected_routing_revision' => (int) $b->routing_revision, 'confirmed' => true, 'note' => '核实后申请改仓'];
        $original = $b->shipment()->value('warehouse_id');
        Http::fake();
        $this->actingAs($operator)->postJson($url, $payload)->assertOk()->assertJsonPath('status', 'cost_review_pending');
        $this->assertSame($original, $b->shipment()->value('warehouse_id'));
        $this->assertTrue(AllocationCostReviewHold::blocks($b));
        $record = $b->fresh()->fulfillmentAllocation;
        $fingerprint = $record->plan_snapshot['cost_review']['fingerprint'];
        $this->assertTrue($record->plan_snapshot['cost_review']['unsubmitted_staff_transfer']);
        DB::table('xlwms_dispatch_attempts')->insert(['order_id' => $b->id, 'warehouse_id' => $original,
            'third_order_no' => 'UNKNOWN-'.$b->id, 'state' => 'uncertain_manual_reconcile',
            'request_fingerprint' => str_repeat('f', 64), 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($admin)->postJson('/logistics/allocation-cost-review/'.$b->id.'/decide', [
            'decision' => 'approve', 'note' => '审批', 'fingerprint' => $fingerprint,
        ])->assertConflict();
        $this->assertSame($original, $b->shipment()->value('warehouse_id'));
        $this->assertTrue(AllocationCostReviewHold::blocks($b));
        $this->assertDatabaseHas('xlwms_dispatch_attempts', ['order_id' => $b->id, 'state' => 'uncertain_manual_reconcile']);
        // Cost quote may fetch a reference FX rate; no provider write is allowed.
        Http::assertNotSent(fn ($request) => $request->method() === 'POST');
    }

    public function test_staff_transfer_cost_approval_applies_original_child_once(): void
    {
        $operator = $this->userWith(['orders.view', 'logistics.view', 'logistics.operate']);
        $admin = User::factory()->create(['is_active' => true]);
        $admin->roles()->attach(Role::query()->firstOrCreate(['key' => 'role_preset_administrator'], ['label' => '管理员']));
        [$parent, $a, $b, $target] = $this->splitScenario();
        $parent->forceFill(['source_type' => 'website', 'order_kind' => 'customer'])->save();
        config(['allocation_cost_review.integration_ready' => true]);
        $this->actingAs($admin)->patchJson('/logistics/allocation-cost-review/settings', ['enabled' => true, 'threshold_usd' => 20, 'expected_revision' => 0])->assertOk();
        Http::fake();
        $old = $b->shipment()->value('warehouse_id');
        $before = UsNyStockClock::utc(fn () => $a->shipment()->firstOrFail()->getAttributes());
        $payload = ['warehouse_id' => $target->id, 'expected_workflow_revision' => (int) $b->workflow_revision,
            'expected_routing_revision' => (int) $b->routing_revision, 'confirmed' => true, 'note' => '核实未建单后改仓'];
        $this->actingAs($operator)->postJson('/logistics/orders/'.$b->id.'/transfer-unsubmitted-fulfillment', $payload)
            ->assertOk()->assertJsonPath('status', 'cost_review_pending');
        $this->assertSame($old, $b->shipment()->value('warehouse_id'));
        $fingerprint = $b->fresh()->fulfillmentAllocation->plan_snapshot['cost_review']['fingerprint'];
        $decide = '/logistics/allocation-cost-review/'.$b->id.'/decide';
        $this->actingAs($admin)->postJson($decide, ['decision' => 'approve', 'fingerprint' => $fingerprint])
            ->assertOk()->assertJsonPath('status', 'submitted');
        $this->assertSame($target->id, $b->shipment()->value('warehouse_id'));
        $this->assertSame($parent->id, $b->fresh()->fulfillment_parent_id);
        $this->assertSame('B', $b->fresh()->fulfillment_suffix);
        $this->assertSame($before, UsNyStockClock::utc(fn () => $a->shipment()->firstOrFail()->getAttributes()));
        $this->assertFalse(AllocationCostReviewHold::blocks($b));
        $this->postJson($decide, ['decision' => 'approve', 'note' => '重复', 'fingerprint' => $fingerprint])->assertConflict();
        Http::assertNotSent(fn ($request) => $request->method() === 'POST');
    }

    public function test_cost_review_child_change_is_held_reject_preserves_sibling_and_approval_applies_once(): void
    {
        $user = $this->userWith(['orders.view', 'orders.edit', 'logistics.operate']);
        [$parent,$a,$b,$target] = $this->splitScenario();
        $admin = User::factory()->create(['is_active' => true]);
        $admin->roles()->attach(Role::query()->firstOrCreate(['key' => 'role_preset_administrator'], ['label' => '管理员']));
        $parent->forceFill(['source_type' => 'website', 'order_kind' => 'customer'])->save();
        config(['allocation_cost_review.integration_ready' => true]);
        $this->actingAs($admin)->patchJson('/logistics/allocation-cost-review/settings', ['enabled' => true, 'threshold_usd' => 20, 'expected_revision' => 0])->assertOk();
        $old = $b->shipment()->value('warehouse_id');
        $aBefore = UsNyStockClock::utc(fn () => $a->shipment()->firstOrFail()->getAttributes());
        $url = '/logistics/orders/'.$b->id.'/reallocate-pending-fulfillment';
        $payload = ['warehouse_id' => $target->id, 'stock_exception_acknowledged' => true, 'note' => '调整 B 仓库'];
        $this->actingAs($user)->postJson($url, $payload)->assertOk()->assertJsonPath('status', 'cost_review_pending');
        $this->assertSame($old, $b->shipment()->value('warehouse_id'));
        $row = $b->fresh()->fulfillmentAllocation;
        $this->assertContains('partial_reallocation', $row->plan_snapshot['cost_review']['reasons']);
        $this->assertTrue(AllocationCostReviewHold::blocks($b));
        $this->assertFalse(AllocationCostReviewHold::blocks($a));
        $this->assertContains('分仓费用待管理员审核，暂不可导出发货', app(DomesticDispatchEligibility::class)->blockers($b));
        $files = app(OverseaOutboundFileService::class);
        foreach (['us-ny', 'us-moreplus', 'us-3sm', 'de-tianyun', 'ca'] as $warehouse) {
            try {
                $files->export($warehouse, [$b->shipment()->firstOrFail()]);
                $this->fail('Held child exported: '.$warehouse);
            } catch (HttpException $e) {
                $this->assertSame(409, $e->getStatusCode());
                $this->assertStringContainsString('费用审核未放行', $e->getMessage());
            }
        }
        try {
            DB::transaction(fn () => AllocationDispatchFence::lock($b->id, AllocationDispatchFence::revision($b)));
            $this->fail('Held child claimed for dispatch.');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
            $this->assertStringContainsString('费用审核未放行', $e->getMessage());
        }

        $decide = '/logistics/allocation-cost-review/'.$b->id.'/decide';
        $fingerprint = $row->plan_snapshot['cost_review']['fingerprint'];
        $this->postJson($decide, ['decision' => 'approve', 'note' => '无权', 'fingerprint' => $fingerprint])->assertForbidden();
        $this->actingAs($admin)->getJson('/logistics/allocation-cost-review/'.$b->id.'/alternatives?fingerprint='.$fingerprint)->assertOk();
        $this->getJson('/logistics/allocation-cost-review/'.$b->id.'/context?fingerprint='.$fingerprint)->assertOk()
            ->assertJsonPath('order.id', $b->id)->assertJsonPath('order.items.0.review_selection.source_code', $target->code)
            ->assertJsonPath('order.can_edit_items', false);
        $this->assertSame($old, $b->shipment()->value('warehouse_id'));

        $this->postJson($decide, ['decision' => 'reject', 'note' => '需进一步降低费用', 'fingerprint' => $fingerprint])->assertOk()->assertJsonPath('status', 'cost_review_child_returned');
        $this->assertTrue(AllocationCostReviewHold::blocks($b));
        $this->assertSame($old, $b->shipment()->value('warehouse_id'));
        $this->actingAs($user)->postJson($url, $payload)->assertOk()->assertJsonPath('status', 'cost_review_pending');
        $newFingerprint = $b->fresh()->fulfillmentAllocation->plan_snapshot['cost_review']['fingerprint'];
        $this->assertNotSame($fingerprint, $newFingerprint);
        $this->actingAs($admin)->postJson($decide, ['decision' => 'approve', 'note' => '确认新的实际仓', 'fingerprint' => $fingerprint])->assertStatus(409);
        // Simulate a legacy submitted estimate that predates a pricing-engine change.
        $pendingReview = $b->fresh()->fulfillmentAllocation;
        $legacy = $pendingReview->plan_snapshot;
        $legacy['cost_confirmation']['total_cny'] = 999;
        $pendingReview->forceFill(['plan_snapshot' => $legacy])->save();
        $this->postJson($decide, ['decision' => 'approve', 'note' => '确认新的实际仓', 'fingerprint' => $newFingerprint])->assertOk()->assertJsonPath('status', 'submitted');
        $approved = $b->fresh()->fulfillmentAllocation->plan_snapshot;
        $this->assertEquals(999, $approved['cost_confirmation']['total_cny']);
        $this->assertContains('total_cny', $approved['cost_review']['approval_price_evidence']['changed_fields']);
        $this->assertFalse(AllocationCostReviewHold::blocks($b));
        $this->assertSame($target->id, $b->shipment()->value('warehouse_id'));
        $this->assertSame($aBefore, UsNyStockClock::utc(fn () => $a->shipment()->firstOrFail()->getAttributes()));
        $this->assertSame('US-NY', $parent->fresh()->fulfillmentAllocation->plan_snapshot['segments'][1]['source_code']);
        $this->postJson($decide, ['decision' => 'approve', 'note' => '重复', 'fingerprint' => $newFingerprint])->assertStatus(409);
    }

    public function test_excluded_root_child_uses_full_reallocation_without_new_cost_hold(): void
    {
        $user = $this->userWith(['orders.view', 'orders.edit', 'logistics.operate']);
        [$parent, $shipped, $pending, $target] = $this->splitScenario();
        $parent->forceFill(['source_type' => 'collaboration', 'collaboration_partner_id' =>
            \App\Modules\Orders\Infrastructure\Models\OrderCollaborationPartner::where('code', 'CHUNYI')->firstOrFail()->id])->save();
        config(['allocation_cost_review.integration_ready' => true]);
        DB::table('allocation_cost_review_settings')->where('id', 1)->update(['enabled' => true]);
        $before = $shipped->shipment()->value('warehouse_id');
        $this->actingAs($user)->postJson('/logistics/orders/'.$pending->id.'/reallocate-pending-fulfillment',
            ['warehouse_id' => $target->id, 'stock_exception_acknowledged' => true])->assertOk();
        $this->assertSame($target->id, $pending->shipment()->value('warehouse_id'));
        $this->assertSame($before, $shipped->shipment()->value('warehouse_id'));
        $this->assertDatabaseMissing('fulfillment_allocations', ['order_id' => $pending->id, 'status' => 'cost_review_pending']);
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

    private function cancelledOnlyChildFixture(): array
    {
        [$parent, $a, $b, $ny] = $this->splitScenario();
        $b->items()->delete();
        $b->shipment()->delete();
        $b->forceDelete();
        $allocation = $parent->fulfillmentAllocation;
        $snapshot = $allocation->plan_snapshot;
        $snapshot['segments'] = [$snapshot['segments'][0]];
        $snapshot['derived_orders'] = [$snapshot['derived_orders'][0]];
        $snapshot['shipment_count'] = 1;
        $snapshot['is_split'] = false;
        $snapshot['plan_type'] = 'single';
        $allocation->update(['plan_snapshot' => $snapshot, 'manual_assignments' => [$allocation->manual_assignments[0]]]);
        $a->shipment()->update(['shipment_status' => 'pending', 'tracking_number' => null, 'shipped_at' => null]);
        $a->forceFill(['order_status' => 'pending_shipment', 'workflow_status' => 'sending', 'routing_warehouse_code' => 'US-LA'])->save();
        $product = $a->items()->firstOrFail()->product_id;
        ProductWarehouseSku::query()->create([
            'product_id' => $product, 'warehouse_id' => $ny->id, 'sku' => 'PARTIAL-A', 'is_active' => true, 'verified_at' => now(),
        ]);
        UsNyStockClock::utc(fn () => WarehouseInventory::query()->create([
            'warehouse_id' => $ny->id, 'product_id' => $product, 'quantity_on_hand' => 10, 'quantity_available' => 10,
            'quantity_reserved' => 0, 'provider_available_quantity' => 10, 'provider_stock_synced_at' => now(),
        ]));
        $wh = '1265864414750314497';
        foreach ([$parent, $a] as $o) {
            DB::table('shipout_dispatch_attempts')->insert([
                'order_id' => $o->id, 'order_no' => 'R-NY-'.$o->id, 'provider_warehouse_id' => $wh,
                'payload_hash' => str_repeat('a', 64), 'status' => 'acknowledged', 'provider_order_id' => 'OMS-'.$o->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        config(['xlwms.us_ny_inventory_physical_apply_enabled' => true, 'shipout.production_read_enabled' => true,
            'shipout.production_warehouse_id' => $wh, 'shipout.production_client_org_id' => 'synthetic-org',
            'shipout.production_app_key' => 'synthetic-key', 'shipout.production_app_secret' => 'synthetic-secret',
            'shipout.production_bearer' => 'synthetic-token', 'shipout.production_retry_enabled' => false]);

        return [$parent->fresh(), $a->fresh(), $ny, $wh];
    }

    private function fakeCancelledOnlyChildOms(Order $parent, Order $a, string $wh, bool $childCancelled = true, int $rounds = 1): void
    {
        $this->app->instance('env', 'production');
        $sequence = Http::sequence();
        for ($round = 0; $round < $rounds; $round++) {
            foreach ([$parent, $a] as $o) {
                $detail = ['orderId' => 'OMS-'.$o->id, 'orderNO' => 'R-NY-'.$o->id, 'warehouseId' => $wh,
                    'status' => $o->id === $a->id && ! $childCancelled ? 3 : 6,
                    'orderShipments' => [['outboundStatus' => 0, 'trackingNumber' => null]], 'cancelReason' => 'EzeeShip error'];
                $sequence->push(['result' => 'OK', 'data' => $detail])
                    ->push(['result' => 'OK', 'data' => ['total' => 1, 'records' => [$detail]]]);
            }
        }
        Http::preventStrayRequests();
        Http::fake(['https://open.shipout.com/api/*' => $sequence]);
    }

    private function historicalSkippedBatch(Order $order, User $user, string $batchStatus = 'completed_partial', ?string $providerId = null): string
    {
        $batchId = (string) Str::uuid();
        DB::table('shipout_production_batches')->insert([
            'id' => $batchId, 'operator_user_id' => $user->id, 'status' => $batchStatus,
            'dry_run' => false, 'total' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('shipout_production_batch_items')->insert([
            'batch_id' => $batchId, 'order_id' => $order->id, 'order_no' => $order->erp_order_id,
            'status' => 'skipped', 'result_code' => 'SHIPOUT_R10_US_ADDRESS_INVALID',
            'provider_order_id' => $providerId, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $batchId;
    }

    public function test_old_skip_with_unresolved_batch_or_provider_id_does_not_authorize_transfer(): void
    {
        $user = $this->userWith(['orders.view', 'orders.edit', 'logistics.operate']);
        [$parent, $a, $ny, $wh] = $this->cancelledOnlyChildFixture();
        $bid = $this->historicalSkippedBatch($parent, $user, 'running');
        $original = $a->shipment()->firstOrFail()->getAttributes();
        Http::preventStrayRequests();
        Http::fake();
        $service = app(PendingFulfillmentReallocationService::class);
        foreach (['running', 'provider_id', 'orphan_batch'] as $condition) {
            if ($condition === 'provider_id') {
                DB::table('shipout_production_batches')->where('id', $bid)->update(['status' => 'completed_partial']);
                DB::table('shipout_production_batch_items')->where('batch_id', $bid)->update(['provider_order_id' => 'UNRESOLVED-OMS']);
            } elseif ($condition === 'orphan_batch') {
                DB::table('shipout_production_batches')->where('id', $bid)->delete();
                DB::table('shipout_production_batch_items')->where('batch_id', $bid)->update(['provider_order_id' => null]);
            }
            try {
                $service->reallocateCancelledMorePlusToNy($a, $user, (int) $a->routing_revision, (int) $a->workflow_revision, 'Test verified transfer');
                $this->fail('Unresolved batch cannot authorize transfer');
            } catch (HttpException $e) {
                $this->assertSame(409, $e->getStatusCode());
                $this->assertStringContainsString('原仓仍有未核实的批次', $e->getMessage());
            }
        }
        $this->assertSame($original, $a->shipment()->firstOrFail()->getAttributes());
        $this->assertDatabaseCount('inventory_reservations', 0);
        $this->assertSame(2, DB::table('shipout_dispatch_attempts')->where('active_slot', 1)->count());
        Http::assertNothingSent();
    }

    public function test_cancelled_moreplus_only_child_moves_to_ny_without_replacing_order_or_erasing_oms(): void
    {
        $user = $this->userWith(['orders.view', 'orders.edit', 'logistics.operate']);
        [$parent, $a, $ny, $wh] = $this->cancelledOnlyChildFixture();
        $a->operationalMarkers()->create(['marker' => 'warehouse_manual_takeover', 'marked_by' => $user->id, 'marked_at' => now()]);
        $bid = $this->historicalSkippedBatch($parent, $user);
        $batchBefore = (array) DB::table('shipout_production_batch_items')->where('batch_id', $bid)->first();
        $before = DB::table('shipout_dispatch_attempts')->orderBy('id')->get();
        $old = $this->app['env'];
        try {
            $this->fakeCancelledOnlyChildOms($parent, $a, $wh);
            $updated = app(PendingFulfillmentReallocationService::class)
                ->reallocateCancelledMorePlusToNy($a, $user, (int) $a->routing_revision, (int) $a->workflow_revision, 'Authorized test handoff');
        } finally {
            $this->app->instance('env', $old);
        }
        $this->assertSame($a->id, $updated->id);
        $this->assertSame($a->erp_order_id, $updated->erp_order_id);
        $this->assertSame($parent->id, $updated->fulfillment_parent_id);
        $this->assertSame('A', $updated->fulfillment_suffix);
        $this->assertSame('pending_review', $updated->workflow_status);
        $this->assertSame($ny->id, $updated->shipment->warehouse_id);
        $this->assertSame('pending', $updated->shipment->overseaReview->status);
        $this->assertSame($ny->id, $parent->fresh()->fulfillmentAllocation->plan_snapshot['derived_orders'][0]['warehouse_id']);
        $this->assertSame(1, $parent->activeFulfillmentChildren()->count());
        $this->assertDatabaseCount('shipout_dispatch_attempts', 2);
        $this->assertSame($batchBefore, (array) DB::table('shipout_production_batch_items')->where('batch_id', $bid)->first());
        foreach ($before as $attempt) {
            $this->assertDatabaseHas('shipout_dispatch_attempts', ['id' => $attempt->id, 'provider_order_id' => $attempt->provider_order_id,
                'payload_hash' => $attempt->payload_hash, 'status' => 'acknowledged', 'active_slot' => null]);
        }
        $this->assertDatabaseMissing('inventory_reservations', ['order_id' => $a->id, 'warehouse_id' => $ny->id, 'status' => 'reserved']);
        $this->assertFalse($a->operationalMarkers()->where('marker', 'warehouse_manual_takeover')->exists());
        $this->assertDatabaseCount('shipout_retry_preparations', 0);
        Http::assertSentCount(4);
        Http::assertNotSent(fn ($r) => $r->method() === 'POST');
    }

    public function test_staff_can_request_verified_cancelled_transfer_from_exception_workbench(): void
    {
        $user = $this->userWith(['orders.view', 'logistics.view', 'logistics.operate']);
        $viewer = $this->userWith(['orders.view', 'logistics.view']);
        [$parent, $a, $ny, $wh] = $this->cancelledOnlyChildFixture();
        $this->historicalSkippedBatch($parent, $user);
        $url = '/logistics/orders/'.$a->id.'/transfer-cancelled-moreplus-to-ny';
        $data = ['expected_workflow_revision' => (int) $a->workflow_revision,
            'expected_routing_revision' => (int) $a->routing_revision, 'confirmed' => true];
        Http::fake();
        $this->actingAs($viewer)->postJson($url, $data)->assertForbidden();
        $this->actingAs($user)->postJson($url, array_replace($data, ['confirmed' => false]))->assertUnprocessable();
        $this->actingAs($user)->postJson($url, array_replace($data, ['expected_routing_revision' => (int) $a->routing_revision + 1]))->assertConflict();
        Http::assertNothingSent();
        $old = $this->app['env'];
        // Reset the HTTP fake before registering the deterministic signed GET sequence.
        Http::swap(new Factory);
        try {
            $this->fakeCancelledOnlyChildOms($parent, $a, $wh);
            $token = Str::random(40);
            $this->actingAs($user)->withSession(['_token' => $token])->withHeader('X-CSRF-TOKEN', $token)
                ->postJson($url, $data)->assertOk()
                ->assertJsonPath('status', 'reallocated')->assertJsonPath('order_id', $a->id)
                ->assertJsonPath('warehouse_id', $ny->id)->assertJsonPath('provider_post', false);
        } finally {
            $this->app->instance('env', $old);
        }
        $this->assertSame('A', $a->fresh()->fulfillment_suffix);
        $this->assertSame($parent->id, $a->fresh()->fulfillment_parent_id);
        Http::assertSentCount(4);
        Http::assertNotSent(fn ($r) => $r->method() === 'POST');
    }

    public function test_cancelled_moreplus_handoff_respects_enabled_cost_review_and_rechecks_on_approval(): void
    {
        $user = $this->userWith(['orders.view', 'orders.edit', 'logistics.operate']);
        $admin = $this->userWith(['orders.view', 'orders.edit', 'logistics.operate']);
        $admin->roles()->attach(Role::query()->firstOrCreate(['key' => 'role_preset_administrator'], ['label' => '管理员']));
        [$parent, $a, $ny, $wh] = $this->cancelledOnlyChildFixture();
        $parent->forceFill(['source_type' => 'website', 'order_kind' => 'customer'])->save();
        config(['allocation_cost_review.integration_ready' => true]);
        $this->actingAs($admin)->patchJson('/logistics/allocation-cost-review/settings', ['enabled' => true, 'threshold_usd' => 20, 'expected_revision' => 0])->assertOk();
        $oldWarehouse = $a->shipment->warehouse_id;
        $old = $this->app['env'];
        try {
            $this->fakeCancelledOnlyChildOms($parent, $a, $wh, true, 2);
            $staged = app(PendingFulfillmentReallocationService::class)->reallocateCancelledMorePlusToNy($a, $user,
                (int) $a->routing_revision, (int) $a->workflow_revision, 'Authorized test handoff');
            $this->assertSame('cost_review_pending', $staged->fulfillmentAllocation->status);
            $this->assertSame($oldWarehouse, $a->fresh()->shipment->warehouse_id);
            $this->assertDatabaseCount('inventory_reservations', 0);
            $this->assertSame(2, DB::table('shipout_dispatch_attempts')->where('active_slot', 1)->count());
            $this->assertTrue(AllocationCostReviewHold::blocks($a));
            $fingerprint = $staged->fulfillmentAllocation->plan_snapshot['cost_review']['fingerprint'];
            $result = app(FulfillmentAllocationSubmissionService::class)
                ->decideCostReview($a, $admin, 'approve', 'Authorized test approval', $fingerprint, null);
            $this->assertSame('submitted', $result->status);
            $this->assertSame('approved', $result->plan_snapshot['cost_review']['state']);
            $this->assertSame($ny->id, $a->fresh()->shipment->warehouse_id);
            $this->assertSame('pending_review', $a->fresh()->workflow_status);
            $this->assertSame(0, DB::table('shipout_dispatch_attempts')->where('active_slot', 1)->count());
            $this->assertDatabaseMissing('inventory_reservations', ['order_id' => $a->id, 'warehouse_id' => $ny->id, 'status' => 'reserved']);
            $this->assertFalse(AllocationCostReviewHold::blocks($a));
            Http::assertNotSent(fn ($r) => $r->method() === 'POST');
        } finally {
            $this->app->instance('env', $old);
        }
    }

    public function test_cancelled_moreplus_handoff_rejects_unverified_child_and_preserves_all_history(): void
    {
        $user = $this->userWith(['orders.view', 'orders.edit', 'logistics.operate']);
        [$parent, $a, $ny, $wh] = $this->cancelledOnlyChildFixture();
        $before = $a->shipment()->firstOrFail()->getAttributes();
        $old = $this->app['env'];
        try {
            $this->fakeCancelledOnlyChildOms($parent, $a, $wh, false);
            app(PendingFulfillmentReallocationService::class)
                ->reallocateCancelledMorePlusToNy($a, $user, (int) $a->routing_revision, (int) $a->workflow_revision, 'Authorized test handoff');
            $this->fail('Unconfirmed cancellation must not reallocate');
        } catch (\RuntimeException $e) {
            $this->assertSame('SHIPOUT_RETRY_CANCEL_NOT_VERIFIED', $e->getMessage());
        } finally {
            $this->app->instance('env', $old);
        }
        $this->assertSame($before, $a->shipment()->firstOrFail()->getAttributes());
        $this->assertDatabaseCount('inventory_reservations', 0);
        $this->assertSame(2, DB::table('shipout_dispatch_attempts')->where('active_slot', 1)->count());
        Http::assertNotSent(fn ($r) => $r->method() === 'POST');
    }

    private function splitScenario(): array
    {
        $productA = Product::query()->firstOrCreate(['sku' => 'PARTIAL-A'], ['name' => 'Partial A', 'product_type' => 'simple']);
        $productB = Product::query()->firstOrCreate(['sku' => 'PARTIAL-B'], ['name' => 'Partial B', 'product_type' => 'simple']);
        $la = Warehouse::query()->updateOrCreate(['code' => 'US-LA'], ['slug' => 'partial-la', 'name' => '美西 MorePlus 仓', 'country_code' => 'US', 'is_active' => true]);
        $factory = Warehouse::query()->updateOrCreate(['code' => 'FACTORY'], ['slug' => 'partial-factory', 'name' => '国内工厂', 'country_code' => 'CN', 'is_active' => true]);
        $ny = Warehouse::query()->updateOrCreate(['code' => 'US-NY'], ['slug' => 'partial-ny', 'name' => '美东纽约仓', 'country_code' => 'US', 'is_active' => true]);

        $parent = Order::query()->create([
            'internal_order_number' => 'PARTIAL-ROOT-'.uniqid(),
            'erp_order_id' => '007-0919-cPARTIAL'.uniqid(),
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
