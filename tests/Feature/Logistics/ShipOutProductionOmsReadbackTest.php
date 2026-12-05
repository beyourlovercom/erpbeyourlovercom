<?php

namespace Tests\Feature\Logistics;

use App\Modules\Logistics\Application\ShipOut\ShipOutProductionDispatchState;
use App\Modules\Logistics\Application\ShipOut\ShipOutProductionOmsReadbackService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class ShipOutProductionOmsReadbackTest extends TestCase
{
    use RefreshDatabase;

    private function attempt(int $id): object
    {
        DB::table('shipout_dispatch_attempts')->insert([
            'order_id' => $id, 'order_no' => 'R12-TEST-'.$id,
            'provider_warehouse_id' => ShipOutProductionDispatchState::MOREPLUS_PROVIDER_WAREHOUSE_ID,
            'payload_hash' => str_repeat('a', 64),
            'status' => 'acknowledged',
            'provider_order_id' => 'OMS-TEST-'.$id,
            'result_code' => 'ASYNC_ACCEPTED_QUERY_REQUIRED',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table('shipout_dispatch_attempts')->where('order_id', $id)->first();
    }

    /** @return array<string,mixed> */
    private function providerResult(int $id, int $code = 3): array
    {
        return [
            'order_id' => $id, 'attempt_status' => 'acknowledged',
            'provider_order_id' => 'OMS-TEST-'.$id,
            'provider_status' => $code,
            'reconciliation' => $code === 6
                ? 'PROVIDER_CANCELLED_OR_ABORTED_MANUAL_REVIEW'
                : 'ORDER_VISIBLE_MANUAL_REVIEW_ONLY',
            'provider_failure_code' => $code === 6 ? 'PROVIDER_DUPLICATE_ORDER' : null,
            'shipped' => false, 'tracking_apply' => false,
        ];
    }

    public function test_r2_readbacks_bind_attempt_and_do_not_quarantine_another_provider_reference(): void
    {
        $id = 8890;
        $attempt = $this->attempt($id);
        $now = now();
        DB::table('shipout_oms_readbacks')->insert([
            'order_id' => $id, 'dispatch_attempt_id' => null, 'provider_order_id' => 'OLDER-OMS',
            'provider_status' => 6, 'state' => 'cancelled', 'reason_code' => 'PROVIDER_CANCELLED_OTHER',
            'checked_at' => $now, 'created_at' => $now,
        ]);
        foreach (['OMS-TEST-'.$id, 'OLDER-OMS'] as $i => $provider) {
            $batch = '00000000-0000-4000-8000-00000000889'.$i;
            DB::table('shipout_production_batches')->insert([
                'id' => $batch, 'operator_user_id' => 1, 'status' => 'completed', 'dry_run' => false,
                'total' => 1, 'finished_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('shipout_production_batch_items')->insert([
                'batch_id' => $batch, 'order_id' => $id, 'order_no' => 'R12-TEST-'.$id.'-'.$i,
                'status' => 'oms_visible', 'provider_order_id' => $provider, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        $record = app(ShipOutProductionOmsReadbackService::class);
        $record->recordResult($id, $this->providerResult($id, 2));
        $this->assertDatabaseHas('shipout_oms_readbacks', ['order_id' => $id, 'dispatch_attempt_id' => $attempt->id,
            'provider_order_id' => 'OMS-TEST-'.$id, 'state' => 'warehouse_awaiting']);
        $record->recordResult($id, $this->providerResult($id, 6));
        $this->assertDatabaseHas('shipout_oms_readbacks', ['order_id' => $id, 'dispatch_attempt_id' => $attempt->id,
            'provider_order_id' => 'OMS-TEST-'.$id, 'state' => 'cancelled']);
        $this->assertDatabaseHas('shipout_production_batch_items', ['order_id' => $id, 'provider_order_id' => 'OMS-TEST-'.$id, 'status' => 'provider_cancelled']);
        $this->assertDatabaseHas('shipout_production_batch_items', ['order_id' => $id, 'provider_order_id' => 'OLDER-OMS', 'status' => 'oms_visible']);
        $this->assertDatabaseHas('shipout_production_batches', ['id' => '00000000-0000-4000-8000-000000008891', 'status' => 'completed']);
        $this->assertDatabaseHas('shipout_oms_readbacks', ['order_id' => $id, 'provider_order_id' => 'OLDER-OMS', 'state' => 'cancelled']);
    }

    public function test_ack_first_get_second_get_and_later_cancel_are_immutable_and_correctly_classified(): void
    {
        Http::preventStrayRequests();
        $id = 8801;
        $attempt = $this->attempt($id);
        $record = app(ShipOutProductionOmsReadbackService::class);

        $this->assertSame('oms_ack_pending', ShipOutProductionDispatchState::from($attempt)['status']);
        $record->recordResult($id, $this->providerResult($id));
        $first = DB::table('shipout_oms_readbacks')->where('order_id', $id)->latest('id')->first();
        $this->assertSame('visible', $first->state);
        $this->assertSame('oms_ack_pending', ShipOutProductionDispatchState::from($attempt, null, $first)['status']);

        DB::table('shipout_oms_readbacks')->where('id', $first->id)
            ->update(['checked_at' => now()->subMinutes(3)]);
        $record->recordResult($id, $this->providerResult($id));
        $second = DB::table('shipout_oms_readbacks')->where('order_id', $id)->latest('id')->first();
        $this->assertSame('confirmed', $second->state);
        $this->assertSame('oms_confirmed', ShipOutProductionDispatchState::from($attempt, null, $second)['status']);

        $record->recordResult($id, $this->providerResult($id, 6));
        $cancel = DB::table('shipout_oms_readbacks')->where('order_id', $id)->latest('id')->first();
        $this->assertSame('cancelled', $cancel->state);
        $this->assertSame('PROVIDER_DUPLICATE_ORDER', $cancel->reason_code);
        $this->assertSame('oms_quarantined', ShipOutProductionDispatchState::from($attempt, null, $cancel)['status']);

        // A later provider oscillation cannot automatically resurrect the
        // cancelled order; Dede must confirm in the original OMS.
        $record->recordResult($id, $this->providerResult($id));
        $last = DB::table('shipout_oms_readbacks')->where('order_id', $id)->latest('id')->first();
        $this->assertSame('cancelled', $last->state);
        $this->assertSame('PROVIDER_DUPLICATE_ORDER', $last->reason_code);
        $this->assertDatabaseCount('shipout_oms_readbacks', 4);
        $this->assertDatabaseHas('shipout_dispatch_attempts', [
            'order_id' => $id, 'status' => 'acknowledged',
            'provider_order_id' => 'OMS-TEST-'.$id,
        ]);
        $this->assertDatabaseCount('shipout_dispatch_attempts', 1);
        Http::assertNothingSent();
    }

    public function test_identical_confirmed_observations_are_bounded_without_erasing_transition_evidence(): void
    {
        $id = 8892;
        $this->attempt($id);
        $service = app(ShipOutProductionOmsReadbackService::class);
        $service->recordResult($id, $this->providerResult($id));
        DB::table('shipout_oms_readbacks')->where('order_id', $id)->update(['checked_at' => now()->subMinutes(3)]);
        $service->recordResult($id, $this->providerResult($id));
        $proof = DB::table('shipout_oms_readbacks')->where('order_id', $id)->latest('id')->first();
        $this->travel(5)->minutes();
        for ($i = 0; $i < 25; $i++) {
            $service->recordResult($id, $this->providerResult($id));
        }
        $this->assertDatabaseCount('shipout_oms_readbacks', 2);
        $latest = DB::table('shipout_oms_readbacks')->where('id', $proof->id)->first();
        $this->assertSame($proof->checked_at, $latest->checked_at);
        $this->assertSame(26, (int) $latest->observation_count);
        $this->assertNotNull($latest->last_observed_at);
        $service->recordResult($id, $this->providerResult($id, 6));
        $this->assertDatabaseCount('shipout_oms_readbacks', 3);
        $this->assertDatabaseHas('shipout_oms_readbacks', ['order_id' => $id, 'state' => 'cancelled']);
    }

    public function test_unverified_and_provider_id_change_are_never_success(): void
    {
        Http::preventStrayRequests();
        $id = 8802;
        $attempt = $this->attempt($id);
        $record = app(ShipOutProductionOmsReadbackService::class);
        $uncertain = $this->providerResult($id);
        $uncertain['provider_status'] = null;
        $uncertain['reconciliation'] = 'NOT_YET_VISIBLE_MANUAL_REVIEW';
        $record->recordResult($id, $uncertain);
        $snapshot = DB::table('shipout_oms_readbacks')->where('order_id', $id)->latest('id')->first();
        $this->assertSame('pending', $snapshot->state);
        $this->assertFalse(ShipOutProductionDispatchState::from($attempt, null, $snapshot)['is_oms_created']);

        $bad = $this->providerResult($id);
        $bad['provider_order_id'] = 'OTHER-OMS-ORDER';
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('SHIPOUT_R12_OMS_ID_MISMATCH');
        $record->recordResult($id, $bad);
        Http::assertNothingSent();
    }

    public function test_oms_periodic_command_is_disabled_in_dev_and_cannot_send(): void
    {
        Http::preventStrayRequests();
        config()->set('shipout.oms_reconciliation_enabled', true);
        $this->artisan('shipout:reconcile-oms --apply')
            ->assertExitCode(0);
        $this->assertDatabaseCount('shipout_oms_readbacks', 0);
        $this->assertDatabaseCount('shipout_dispatch_attempts', 0);
        Http::assertNothingSent();
    }

    public function test_draft_zero_stays_pending_even_after_two_readbacks(): void
    {
        $id = 8804;
        $attempt = $this->attempt($id);
        $observer = app(ShipOutProductionOmsReadbackService::class);
        $draft = $this->providerResult($id, 0);
        $observer->recordResult($id, $draft);
        DB::table('shipout_oms_readbacks')->where('order_id', $id)
            ->update(['checked_at' => now()->subMinutes(10)]);
        $observer->recordResult($id, $draft);
        $last = DB::table('shipout_oms_readbacks')->where('order_id', $id)->latest('id')->first();
        $this->assertSame('pending', $last->state);
        $this->assertSame('oms_ack_pending',
            ShipOutProductionDispatchState::from($attempt, null, $last)['status']);
    }

    public function test_unknown_numeric_code_is_unsafe_not_issued(): void
    {
        $id = 8805;
        $attempt = $this->attempt($id);
        app(ShipOutProductionOmsReadbackService::class)
            ->recordResult($id, $this->providerResult($id, 99));
        $last = DB::table('shipout_oms_readbacks')->where('order_id', $id)->latest('id')->first();
        $this->assertSame('unverified', $last->state);
        $this->assertSame('oms_quarantined',
            ShipOutProductionDispatchState::from($attempt, null, $last)['status']);
    }

    public function test_official_oms_status_two_is_warehouse_awaiting_and_ten_is_still_submitting(): void
    {
        Http::preventStrayRequests();
        $id = 8810;
        $attempt = $this->attempt($id);
        $observer = app(ShipOutProductionOmsReadbackService::class);
        $observer->recordResult($id, $this->providerResult($id, 10));
        $first = DB::table('shipout_oms_readbacks')->where('order_id', $id)->latest('id')->first();
        $this->assertSame('pending', $first->state);
        $this->assertSame('oms_ack_pending', ShipOutProductionDispatchState::from($attempt, null, $first)['status']);
        $observer->recordResult($id, $this->providerResult($id, 2));
        $second = DB::table('shipout_oms_readbacks')->where('order_id', $id)->latest('id')->first();
        $this->assertSame('warehouse_awaiting', $second->state);
        $this->assertSame('oms_warehouse_awaiting', ShipOutProductionDispatchState::from($attempt, null, $second)['status']);
        $this->assertTrue(ShipOutProductionDispatchState::from($attempt, null, $second)['is_oms_created']);
        $this->assertDatabaseCount('shipout_dispatch_attempts', 1);
        Http::assertNothingSent();
    }

    public function test_official_shipped_status_four_corrects_prior_unverified_without_modifying_submission(): void
    {
        Http::preventStrayRequests();
        $id = 8811;
        $attempt = $this->attempt($id);
        $observer = app(ShipOutProductionOmsReadbackService::class);
        DB::table('shipout_oms_readbacks')->insert([
            'order_id' => $id, 'provider_order_id' => 'OMS-TEST-'.$id,
            'provider_status' => 4, 'state' => 'unverified',
            'reason_code' => 'OMS_READBACK_UNRECOGNIZED_STATUS',
            'checked_at' => now()->subMinutes(10), 'created_at' => now()->subMinutes(10),
        ]);
        $observer->recordResult($id, $this->providerResult($id, 4));
        $latest = DB::table('shipout_oms_readbacks')->where('order_id', $id)->latest('id')->first();
        $this->assertSame(4, $latest->provider_status);
        $this->assertSame('provider_shipped', $latest->state);
        $this->assertNull($latest->reason_code);
        $projection = ShipOutProductionDispatchState::from($attempt, null, $latest);
        $this->assertSame('oms_shipped_pending_tracking', $projection['status']);
        $this->assertStringContainsString('Tracking 待回写', $projection['label']);
        $this->assertDatabaseCount('shipout_dispatch_attempts', 1);
        $this->assertDatabaseHas('shipout_dispatch_attempts', [
            'order_id' => $id, 'provider_order_id' => 'OMS-TEST-'.$id, 'status' => 'acknowledged',
        ]);
        Http::assertNothingSent();
    }

    public function test_late_cancel_after_completed_batch_is_moved_into_exception_without_resubmitting(): void
    {
        Http::preventStrayRequests();
        $id = 8820;
        $this->attempt($id);
        $batchId = '00000000-0000-4000-8000-000000000820';
        DB::table('shipout_production_batches')->insert([
            'id' => $batchId, 'operator_user_id' => 1,
            'status' => 'completed', 'dry_run' => false, 'total' => 1,
            'finished_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('shipout_production_batch_items')->insert([
            'batch_id' => $batchId, 'order_id' => $id,
            'order_no' => 'R12-TEST-'.$id, 'status' => 'oms_visible',
            'provider_order_id' => 'OMS-TEST-'.$id,
            'result_code' => 'OMS_VISIBLE_PENDING_REAL_FULFILLMENT',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $svc = app(ShipOutProductionOmsReadbackService::class);
        $svc->recordResult($id, $this->providerResult($id, 6));
        $this->assertDatabaseHas('shipout_production_batch_items', [
            'batch_id' => $batchId, 'order_id' => $id,
            'status' => 'provider_cancelled',
            'result_code' => 'PROVIDER_DUPLICATE_ORDER',
        ]);
        $this->assertDatabaseHas('shipout_production_batches', [
            'id' => $batchId, 'status' => 'completed_partial',
        ]);
        $this->assertDatabaseCount('shipout_dispatch_attempts', 1);
        $this->assertDatabaseHas('shipout_dispatch_attempts', [
            'order_id' => $id, 'status' => 'acknowledged',
        ]);
        $svc->recordResult($id, array_replace($this->providerResult($id, 6), ['provider_failure_code' => 'PROVIDER_ACCOUNT_BALANCE_INSUFFICIENT']));
        $this->assertDatabaseHas('shipout_production_batch_items', ['order_id' => $id, 'result_code' => 'PROVIDER_ACCOUNT_BALANCE_INSUFFICIENT']);
        $latest = DB::table('shipout_oms_readbacks')->where('order_id', $id)->latest('id')->first();
        $attempt = DB::table('shipout_dispatch_attempts')->where('order_id', $id)->first();
        $projection = ShipOutProductionDispatchState::warehouseDispatch($attempt, 'pending', null, $latest);
        $this->assertStringContainsString('余额或信用额度不足', $projection['label']);
        $this->assertTrue($projection['can_prepare_cancelled_retry']);
        $this->assertFalse(ShipOutProductionDispatchState::warehouseDispatch($attempt, 'shipped', null, $latest)['can_prepare_cancelled_retry']);
        $svc->recordResult($id, $this->providerResult($id, 3));
        $this->assertDatabaseHas('shipout_production_batch_items', [
            'order_id' => $id, 'status' => 'provider_cancelled',
        ]);
        Http::assertNothingSent();
    }

    public function test_unknown_status_after_completed_batch_requires_manual_review_without_new_post(): void
    {
        Http::preventStrayRequests();
        $id = 8821;
        $this->attempt($id);
        $batchId = '00000000-0000-4000-8000-000000000821';
        DB::table('shipout_production_batches')->insert([
            'id' => $batchId, 'operator_user_id' => 1,
            'status' => 'completed', 'dry_run' => false, 'total' => 1,
            'finished_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('shipout_production_batch_items')->insert([
            'batch_id' => $batchId, 'order_id' => $id,
            'order_no' => 'R12-TEST-'.$id, 'status' => 'oms_visible',
            'provider_order_id' => 'OMS-TEST-'.$id,
            'result_code' => 'OMS_VISIBLE_PENDING_REAL_FULFILLMENT',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        app(ShipOutProductionOmsReadbackService::class)->recordResult(
            $id, $this->providerResult($id, 99)
        );
        $this->assertDatabaseHas('shipout_production_batch_items', [
            'batch_id' => $batchId, 'order_id' => $id,
            'status' => 'needs_review',
            'result_code' => 'OMS_READBACK_UNAVAILABLE_MANUAL_CHECK',
        ]);
        $this->assertDatabaseHas('shipout_production_batches', [
            'id' => $batchId, 'status' => 'completed_partial',
        ]);
        $this->assertDatabaseCount('shipout_dispatch_attempts', 1);
        Http::assertNothingSent();
    }

    public function test_temporary_read_failure_recovers_only_matching_ack_and_batch(): void
    {
        Http::preventStrayRequests();
        $id = 8822;
        $attempt = $this->attempt($id);
        $batchId = '00000000-0000-4000-8000-000000000822';
        DB::table('shipout_production_batches')->insert([
            'id' => $batchId, 'operator_user_id' => 1,
            'status' => 'completed_partial', 'dry_run' => false, 'total' => 1,
            'finished_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('shipout_production_batch_items')->insert([
            'batch_id' => $batchId, 'order_id' => $id, 'order_no' => 'R12-TEST-'.$id,
            'status' => 'needs_review', 'provider_order_id' => 'OMS-TEST-'.$id,
            'result_code' => ShipOutProductionDispatchState::TEMPORARY_READBACK_ERROR,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $record = app(ShipOutProductionOmsReadbackService::class);
        $record->recordResult($id, $this->providerResult($id));
        $this->assertDatabaseHas('shipout_production_batch_items', ['order_id' => $id, 'status' => 'needs_review']);
        DB::table('shipout_oms_readbacks')->where('order_id', $id)->update(['checked_at' => now()->subMinutes(3)]);
        $record->recordResult($id, $this->providerResult($id));
        $last = DB::table('shipout_oms_readbacks')->where('order_id', $id)->latest('id')->first();
        $historical = (object) ['status' => 'needs_review', 'result_code' => ShipOutProductionDispatchState::TEMPORARY_READBACK_ERROR,
            'provider_order_id' => 'OMS-TEST-'.$id];
        $this->assertSame('oms_confirmed', ShipOutProductionDispatchState::from($attempt, $historical, $last)['status']);
        $historical->provider_order_id = 'WRONG-OMS';
        $this->assertSame('oms_quarantined', ShipOutProductionDispatchState::from($attempt, $historical, $last)['status']);
        $this->assertDatabaseHas('shipout_production_batch_items', ['order_id' => $id, 'status' => 'oms_visible']);
        $this->assertDatabaseHas('shipout_production_batches', ['id' => $batchId, 'status' => 'completed']);
        $this->assertDatabaseCount('shipout_dispatch_attempts', 1);
        $record->recordResult($id, $this->providerResult($id, 6));
        $this->assertDatabaseHas('shipout_production_batch_items', ['order_id' => $id, 'status' => 'provider_cancelled']);
        Http::assertNothingSent();
    }

    public function test_unknown_readback_is_quarantined_not_treated_as_confirmed(): void
    {
        $id = 8803;
        $attempt = $this->attempt($id);
        app(ShipOutProductionOmsReadbackService::class)->recordResult($id, [
            'attempt_status' => 'acknowledged',
            'provider_order_id' => 'OMS-TEST-'.$id,
            'provider_status' => null,
            'reconciliation' => 'OMS_ORDER_WITHOUT_ERP_LEDGER_MANUAL_REVIEW',
        ]);
        $last = DB::table('shipout_oms_readbacks')->where('order_id', $id)->latest('id')->first();
        $this->assertSame('unverified', $last->state);
        $this->assertSame('oms_quarantined', ShipOutProductionDispatchState::from($attempt, null, $last)['status']);
    }
}
