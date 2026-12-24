<?php

namespace App\Modules\Logistics\Application;

use App\Modules\Logistics\Application\Wlwy\CanadaOutboundBatch;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Support\Facades\DB;

/** Proof limited to a local, unsubmitted fulfillment. No remote cancellation is inferred. */
final class UnsubmittedFulfillmentEvidence
{
    public static function hasNoExternalClaim(Order $order): bool
    {
        $id = (int) $order->id;
        if (filled($order->shipment?->tracking_number) || $order->shipment?->shipped_at !== null
            || DB::table('inventory_reservations')->where('order_id', $id)->where('status', 'committed')->exists()
            || $order->shipmentAttempts()->exists() || $order->externalReferences()->where('provider', 'historical_logistics')->exists()
            || ParentFulfillmentReallocationService::requiresFreshIdentity($order)
            || $order->operationalMarkers()->where('marker', AllocationDispatchFence::MANUAL_TAKEOVER)->exists()) {
            return false;
        }
        foreach (['shipout_dispatch_attempts', 'shipout_oms_readbacks', 'shipout_retry_preparations', 'xlwms_dispatch_attempts',
            'warehouse_dispatch_states', 'xlwms_web_draft_attempts'] as $table) {
            if (DB::table($table)->where('order_id', $id)->exists()) {
                return false;
            }
        }
        if (DB::table('xlwms_reshipments')->where('original_order_id', $id)->exists()) {
            return false;
        }

        // Terminal local skips are retained, not treated as remote receipts.
        // NY/DE require the absence of any actual attempt above; CA additionally
        // retains exact provider ID and tracking evidence checks.
        foreach ([
            ['shipout_production_batch_items', 'shipout_production_batches', 'skipped', true],
            ['xlwms_ny_dispatch_batch_items', 'xlwms_ny_dispatch_batches', 'skipped', false],
            ['xlwms_de_dispatch_batch_items', 'xlwms_de_dispatch_batches', 'skipped', false],
            ['wlwy_ca_batch_items', 'wlwy_ca_batches', 'blocked', true],
        ] as [$items, $batches, $safeStatus, $hasProviderId]) {
            $rows = DB::table($items.' as item')->leftJoin($batches.' as batch', 'batch.id', '=', 'item.batch_id')
                ->where('item.order_id', $id)->get(['item.*', 'batch.status as batch_status', 'batch.dry_run as batch_dry_run']);
            foreach ($rows as $row) {
                if (! in_array($row->batch_status, ['completed', 'completed_partial'], true)) {
                    return false;
                }
                if ((bool) $row->batch_dry_run && $row->status === 'simulated') {
                    continue;
                }
                if ((bool) $row->batch_dry_run || $row->status !== $safeStatus
                    || ($hasProviderId && filled($row->provider_order_id ?? null))) {
                    return false;
                }
                if ($items === 'wlwy_ca_batch_items' && (! CanadaOutboundBatch::isPreCreateFailureCode($row->result_code)
                    || $row->tracking_checked_at !== null || (bool) $row->dry_run)) {
                    return false;
                }
            }
        }

        return true;
    }
}
