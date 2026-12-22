<?php

namespace Tests\Feature\Orders;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditService;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\OrderAuditProjection;
use App\Modules\Audit\Application\OrderOperationOutcome;
use App\Modules\Audit\Infrastructure\Models\AuditRecord;
use App\Modules\NotificationCenter\Application\BusinessNotification;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Sync\Application\SyncRunService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use LogicException;
use Tests\TestCase;

final class OrderNoteAppendOnlyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_view_only_operator_can_append_without_order_edit_and_original_note_is_unchanged(): void
    {
        $owner = $this->userWith(['orders.view', 'customers.view']);
        $vita = $this->userWith(['orders.view', 'customers.view']);
        $order = $this->order($owner, 'customer', 'Old website note');
        Notification::fake();

        $this->actingAs($vita)->post("/customers/orders/{$order->id}/notes", ['body' => '  补充：库存已核实  '])->assertRedirect();

        $this->assertDatabaseHas('order_note_entries', [
            'order_id' => $order->id, 'author_user_id' => $vita->id,
            'author_name' => $vita->name, 'body' => '补充：库存已核实',
        ]);
        $this->assertSame('Old website note', $order->fresh()->order_note);
        $this->actingAs($owner)->get("/customers/orders/{$order->id}")->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Orders/Show')
                ->where('canAppendOrderNote', true)
                ->has('orderNotes', 1)
                ->where('orderNotes.0.body', '补充：库存已核实')
                ->where('audit.0.action', 'order.note_appended')
                ->where('audit.0.actor_id', $vita->id)
                ->where('audit.0.actor_name', $vita->name));
        $this->assertDatabaseHas('audit_records', ['entity_type' => Order::class, 'entity_id' => (string) $order->id, 'action' => 'order.note_appended']);
        Notification::assertSentTo($owner, BusinessNotification::class);
    }

    public function test_two_people_can_append_but_cannot_modify_or_delete_the_prior_entry(): void
    {
        $liang = $this->userWith(['orders.view', 'logistics.view']);
        $vita = $this->userWith(['orders.view', 'customers.view']);
        $order = $this->order($liang);
        $this->actingAs($liang)->post("/customers/orders/{$order->id}/notes", ['body' => 'Liang 原始内容'])->assertRedirect();
        $this->actingAs($vita)->post("/customers/orders/{$order->id}/notes", ['body' => 'Vita 后续更正'])->assertRedirect();

        $this->assertSame(['Liang 原始内容', 'Vita 后续更正'], $order->noteEntries()->pluck('body')->all());
        $first = $order->noteEntries()->firstOrFail();
        $this->expectException(LogicException::class);
        $first->update(['body' => '悄悄替换']);
    }

    public function test_users_cannot_delete_previous_entries_or_edit_legacy_note_through_order_patch(): void
    {
        $actor = $this->userWith(['orders.view', 'orders.edit', 'customers.view']);
        $order = $this->order($actor, 'customer', 'History');
        $this->actingAs($actor)->post("/customers/orders/{$order->id}/notes", ['body' => 'Protect me'])->assertRedirect();
        $entry = $order->noteEntries()->firstOrFail();
        $this->actingAs($actor)->delete("/customers/orders/{$order->id}/notes/{$entry->id}")->assertNotFound();
        foreach (['replace', '', null] as $replacement) {
            $this->actingAs($actor)->patch("/customers/orders/{$order->id}", ['order_note' => $replacement])
                ->assertSessionHasErrors('order_note');
        }
        $this->assertSame('History', $order->fresh()->order_note);
        $this->assertSame('Protect me', $entry->fresh()->body);
    }

    public function test_cannot_append_without_orders_view_or_to_an_archived_order(): void
    {
        $authorized = $this->userWith(['orders.view', 'customers.view']);
        $outsider = $this->userWith(['dashboard.view']);
        $order = $this->order($authorized);
        $this->actingAs($outsider)->post("/customers/orders/{$order->id}/notes", ['body' => 'No access'])->assertForbidden();
        $this->actingAs($authorized)->post("/customers/orders/{$order->id}/notes", ['body' => ' '])->assertSessionHasErrors('body');
        $order->forceFill(['operational_archived_at' => now()])->save();
        $this->actingAs($authorized)->post("/customers/orders/{$order->id}/notes", ['body' => 'Archived'])->assertStatus(409);
        $this->assertDatabaseCount('order_note_entries', 0);
    }

    public function test_kol_specialist_can_append_to_own_order_but_not_another_users_order(): void
    {
        $emma = $this->userWith(['orders.view', 'kol.view']);
        $hiko = $this->userWith(['orders.view', 'kol.view']);
        $own = $this->order($emma, 'kol_fulfillment');
        $foreign = $this->order($hiko, 'kol_fulfillment');
        $this->actingAs($emma)->post("/kol/orders/{$own->id}/notes", ['body' => '我的补充'])->assertRedirect();
        $this->actingAs($emma)->post("/kol/orders/{$foreign->id}/notes", ['body' => '越权'])->assertForbidden();
        $this->actingAs($emma)->post("/customers/orders/{$own->id}/notes", ['body' => '跨类别'])->assertNotFound();
        $this->assertDatabaseCount('order_note_entries', 1);
    }

    public function test_web_source_changes_cannot_overwrite_internal_note_entries(): void
    {
        $actor = $this->userWith(['orders.view', 'customers.view']);
        $order = $this->order($actor, 'customer', 'Source A');
        $this->actingAs($actor)->post("/customers/orders/{$order->id}/notes", ['body' => 'ERP internal note'])->assertRedirect();
        $order->update(['order_note' => 'Source B']);
        $this->assertSame('ERP internal note', $order->noteEntries()->firstOrFail()->body);
        $this->assertSame('Source B', $order->fresh()->order_note);
    }

    public function test_order_list_projects_only_latest_collaboration_note_with_legacy_fallback(): void
    {
        $actor = $this->userWith(['orders.view', 'customers.view']);
        $legacy = $this->order($actor, 'customer', '最初来源备注');
        $updated = $this->order($actor, 'customer', '旧版备注');
        $this->actingAs($actor)->post("/customers/orders/{$updated->id}/notes", ['body' => '第一条新增'])->assertRedirect();
        $this->actingAs($actor)->post("/customers/orders/{$updated->id}/notes", ['body' => '最新：明天发货'])->assertRedirect();

        foreach (['/customers/orders', '/customers/orders?legacy_grid=1'] as $url) {
            $result = $this->actingAs($actor)->get($url)->assertOk();
            $result->assertInertia(fn (Assert $page) => $page
                ->where('orders.data.0.id', $updated->id)
                ->where('orders.data.0.latest_order_note', '最新：明天发货')
                ->where('orders.data.0.order_note', '旧版备注')
                ->where('orders.data.1.id', $legacy->id)
                ->where('orders.data.1.latest_order_note', '最初来源备注'));
        }
        $this->actingAs($actor)->get('/orders')->assertInertia(fn (Assert $page) => $page
            ->component('Orders/Master')
            ->where('orders.total', 2)
            ->missing('orders.data.0.latest_order_note')
            ->missing('orders.data.0.order_note'));
        $this->assertSame(2, $updated->noteEntries()->count());
    }

    public function test_order_audit_includes_shipment_actors_and_all_history_without_unrelated_id_collisions(): void
    {
        $viewer = $this->userWith(['orders.view', 'customers.view']);
        $liang = $this->userWith(['orders.view', 'logistics.view']);
        $order = $this->order($viewer);
        $other = $this->order($viewer);
        $shipment = $order->shipment()->create(['shipment_status' => 'pending']);
        $otherShipment = $other->shipment()->create(['shipment_status' => 'pending']);
        $audit = app(AuditService::class);
        $actor = AuditActor::user($liang, AuditSource::InternalSystem);
        $saved = $audit->record($actor, 'shipment.fulfillment_draft_saved', $shipment::class, $shipment->id);
        $unrelated = $audit->record($actor, 'shipment.marked_shipped', $otherShipment::class, $otherShipment->id);
        $unrelatedType = $audit->record($actor, 'test.unrelated', 'unrelated_entity', $order->id);
        for ($i = 0; $i < 32; $i++) {
            $audit->record($actor, 'order.updated', Order::class, $order->id);
        }
        $this->actingAs($viewer)->get("/customers/orders/{$order->id}")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Orders/Show')
                ->has('audit', 33)
                ->where('audit.32.id', $saved->id)
                ->where('audit.32.actor_id', $liang->id)
                ->where('audit.32.actor_name', $liang->name)
                ->where('audit.32.order_number', $order->erp_order_id));
        $records = app(OrderAuditProjection::class)->forOrder($order, $viewer);
        $this->assertNotContains($unrelated->id, array_column($records, 'id'));
        $this->assertNotContains($unrelatedType->id, array_column($records, 'id'));
        $this->assertDatabaseHas('audit_records', ['id' => $saved->id, 'source' => 'system']);
    }

    public function test_sync_result_evidence_and_batch_result_keep_actual_actor_and_scope(): void
    {
        $viewer = $this->userWith(['orders.view', 'customers.view']);
        $operator = $this->userWith(['orders.view', 'logistics.view']);
        $order = $this->order($viewer);
        $other = $this->order($viewer);
        $runs = app(SyncRunService::class);
        $run = $runs->start('tracking_selected', 2, $operator);
        $item = $runs->addItem($run, ['operation' => 'woocommerce.tracking_outbound', 'order_id' => $order->id]);
        $runs->finishFailed($item, 'provider_failed', 'TEST_FAILURE');
        $otherItem = $runs->addItem($run, ['operation' => 'woocommerce.tracking_outbound', 'order_id' => $other->id]);
        $runs->finishSucceeded($otherItem);
        $runs->complete($run, $operator);
        $request = Request::create('/logistics/china/batch-review', 'POST');
        $request->setUserResolver(fn () => $operator);
        app(OrderOperationOutcome::class)->recordBatch($request, [
            ['order_id' => $order->id, 'ok' => false],
            ['order_id' => $other->id, 'ok' => true],
        ], 'order.batch_domestic_review');

        $records = collect(app(OrderAuditProjection::class)->forOrder($order, $viewer));
        $sync = $records->firstWhere('action', 'sync.order_result');
        $batch = $records->firstWhere('action', 'order.batch_domestic_review');
        $this->assertSame('failed', $sync['outcome']);
        $this->assertSame($operator->id, $sync['actor_id']);
        $this->assertSame('not_completed', $batch['outcome']);
        $this->assertSame($operator->name, $batch['actor_name']);
        $this->assertSame(2, $records->count());
        $this->assertSame([$order->id], $records->pluck('order_id')->unique()->values()->all());
    }

    public function test_historical_shipment_timestamp_uses_verified_utc_writer_epoch_only(): void
    {
        $record = new AuditRecord;
        $record->forceFill([
            'entity_type' => 'App\\Modules\\Logistics\\Infrastructure\\Models\\Shipment',
            'action' => 'shipment.fulfillment_draft_saved',
            'created_at' => '2026-12-01 23:07:01',
            'audit_epoch' => strtotime('2026-12-02T07:07:01Z'),
        ]);
        $projection = OrderAuditProjection::class;
        $this->assertSame('verified_utc_writer', $projection::timeBasis($record));
        $this->assertSame('2026-12-02T07:07:01+00:00', $projection::auditTime($record));
        $record->forceFill(['action' => 'shipment.other_writer']);
        $this->assertSame('legacy_unverified', $projection::timeBasis($record));
        $record->forceFill(['after' => ['occurred_at_utc' => '2026-12-02T07:07:01+00:00']]);
        $this->assertSame('explicit_utc', $projection::timeBasis($record));
    }

    public function test_legacy_workflow_time_correlates_only_to_same_request_order_actor_and_raw_second(): void
    {
        $viewer = $this->userWith(['orders.view', 'customers.view']);
        $order = $this->order($viewer);
        $shipment = $order->shipment()->create(['shipment_status' => 'pending']);
        $requestId = (string) Str::uuid();
        $raw = '2026-12-21 22:34:06';
        $utc = '2026-12-22T06:34:06+00:00';
        $insert = fn (array $attrs) => DB::table('audit_records')->insertGetId(array_merge([
            'actor_id' => $viewer->id, 'source' => 'web', 'request_id' => $requestId,
            'action' => 'order.workflow_status_changed', 'entity_type' => Order::class,
            'entity_id' => (string) $order->id, 'created_at' => $raw,
            'after' => json_encode(['workflow_status' => 'pending_review']),
        ], $attrs));
        $anchor = $insert(['action' => 'shipment.fulfillment_draft_saved', 'entity_type' => $shipment::class,
            'entity_id' => (string) $shipment->id, 'after' => json_encode(['occurred_at_utc' => $utc])]);
        $workflow = $insert([]);
        $unrelated = $insert(['request_id' => (string) Str::uuid()]);
        $differentSecond = $insert(['created_at' => '2026-12-21 22:34:07']);
        $later = $insert(['created_at' => '2026-12-22 06:35:29', 'request_id' => (string) Str::uuid()]);
        $events = collect(app(OrderAuditProjection::class)->forOrder($order, $viewer));
        $this->assertSame($utc, $events->firstWhere('id', $workflow)['created_at']);
        $this->assertSame('request_correlated_utc', $events->firstWhere('id', $workflow)['time_basis']);
        $this->assertSame('legacy_unverified', $events->firstWhere('id', $unrelated)['time_basis']);
        $this->assertSame('legacy_unverified', $events->firstWhere('id', $differentSecond)['time_basis']);
        $this->assertSame([$later, $workflow, $anchor], $events->take(3)->pluck('id')->all());
        $this->assertSame($raw, DB::table('audit_records')->where('id', $workflow)->value('created_at'));
    }

    public function test_new_workflow_audit_has_explicit_utc_without_mutating_business_values(): void
    {
        $viewer = $this->userWith(['orders.view', 'customers.view']);
        $order = $this->order($viewer);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-22T06:34:06Z'));
        $record = app(AuditService::class)->record(AuditActor::user($viewer, AuditSource::Web),
            'order.workflow_status_changed', Order::class, $order->id,
            after: ['workflow_status' => 'pending_review']);
        $this->assertSame('pending_review', $record->after['workflow_status']);
        $this->assertSame('2026-12-22T06:34:06+00:00', $record->after['occurred_at_utc']);
        $this->assertSame('explicit_utc', OrderAuditProjection::timeBasis($record));
    }

    public function test_provider_ledger_displays_actual_order_state_and_initiator_not_as_shipment_actor(): void
    {
        $viewer = $this->userWith(['orders.view', 'customers.view']);
        $operator = $this->userWith(['logistics.view']);
        $order = $this->order($viewer);
        $other = $this->order($viewer);
        foreach ([[$order, false], [$order, true], [$other, false]] as [$target, $dryRun]) {
            $batch = (string) Str::uuid();
            DB::table('shipout_production_batches')->insert([
                'id' => $batch, 'operator_user_id' => $operator->id, 'status' => 'completed', 'dry_run' => $dryRun, 'total' => 1,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('shipout_production_batch_items')->insert([
                'batch_id' => $batch, 'order_id' => $target->id, 'order_no' => $target->erp_order_id,
                'status' => 'oms_visible', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $records = app(OrderAuditProjection::class)->forOrder($order, $viewer);
        $this->assertCount(1, $records);
        $this->assertSame('logistics.provider_batch_state.moreplus', $records[0]['action']);
        $this->assertSame('provider_oms_visible', $records[0]['outcome']);
        $this->assertNull($records[0]['actor_id']);
        $this->assertSame($operator->name, $records[0]['initiator_name']);
    }

    private function userWith(array $keys): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $role = Role::create(['key' => 'note_test_'.uniqid(), 'label' => 'Order Note Test']);
        foreach ($keys as $key) {
            $role->permissions()->attach(Permission::firstOrCreate(['key' => $key], ['label' => $key]));
        }
        $user->roles()->attach($role);

        return $user;
    }

    private function order(User $owner, string $kind = 'customer', ?string $note = null): Order
    {
        return Order::create([
            'internal_order_number' => 'NOTE-'.uniqid(),
            'erp_order_id' => '007-note-'.uniqid(),
            'source_type' => 'manual',
            'order_kind' => $kind,
            'external_order_number' => 'NOTE-UAT-'.uniqid(),
            'order_date' => '2026-11-13',
            'order_status' => 'pending_shipment',
            'order_note' => $note,
            'currency' => 'USD',
            'owner_id' => $owner->id,
        ]);
    }
}
