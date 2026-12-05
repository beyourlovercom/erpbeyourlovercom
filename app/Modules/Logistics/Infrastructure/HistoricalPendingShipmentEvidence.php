<?php

namespace App\Modules\Logistics\Infrastructure;

use App\Modules\Inventory\Infrastructure\WarehouseCost\HistoricalWarehouseBillOrderPreview;
use App\Modules\Orders\Application\OrderManualFieldProtection;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Explicit historical status reconciliation only. Never used by live dispatch. */
final class HistoricalPendingShipmentEvidence
{
    public function groups(): Collection
    {
        return collect(app(HistoricalWarehouseBillOrderPreview::class)->applied()['groups'])->keyBy('evidence_key');
    }

    public function reason(Order $order, array $candidate, Collection $groups, bool $locked): ?string
    {
        $e=$candidate['evidence']??[];
        $g=$groups->get($e['bill_evidence_key']??'');
        $x=$e['warehouse_detail']??[];
        $provider=$g['provider']??null;
        $date=(string)($e['shipped_at']??'');
        $tracking=strtoupper(trim((string)($e['tracking_number']??'')));
        $refs=array_map(fn($v)=>strtoupper(trim((string)$v)),[$x['referOrderNo']??'', $x['thirdOrderNo']??'', $x['platformOrderNo']??'']);
        if (!$g || !in_array($provider,['speeda-us-ny','tianyun-de'],true)
            || $g['match_status']!=='order_only' || (int)$g['order_id']!==$order->id
            || $g['source_checksum']!==($e['source_checksum']??null)
            || (int)$g['warehouse_id']!==(int)($e['warehouse_id']??0)
            || $g['tracking']!==$tracking || $tracking===''
            || (int)($x['status']??0)!==3 || ($x['whCode']??null)!==($provider==='speeda-us-ny'?'US01':'Hannover')
            || strtoupper(trim((string)($x['logisticsTrackNo']??'')))!==$tracking
            || !array_intersect($g['order_references'],$refs)
            || !preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date)
            || substr((string)($x['outboundTime']??''),0,10)!==$date
            || collect($g['source_rows'])->pluck('charged_on')->unique()->values()->all()!==[$date]) return 'historical_bill_or_outbound_evidence_mismatch';
        $oms=trim((string)($x['outboundOrderNo']??''));
        $sourceOms=DB::table('warehouse_bill_import_rows')->whereIn('row_hash',collect($g['source_rows'])->pluck('row_hash'))->pluck('outbound_order_number')->filter()->unique()->values()->all();
        if ($oms===''||$sourceOms!==[$oms]) return 'historical_outbound_identity_mismatch';
        $carrier=strtolower((string)($x['logisticsCarrier']??''));
        $channel=$x['logisticsChannel']??'';
        $service=$provider==='speeda-us-ny'
            ? ($carrier==='usps'&&$channel==='USPS-NJ'&&(string)($x['logisticsChannelApiServiceCode']??'')==='5241'?'USPS-NJ(USPS-NJ)':null)
            : ($carrier==='dhl'?( ['DHL PAKET DOMESTIC'=>'DHL PAKET DOMESTIC','DHL PAKET International N'=>'DHL PAKET International'][$channel]??null):null);
        if (!$service||$service!==($e['service']??null)||strtoupper($carrier)!==($e['carrier']??null)) return 'historical_carrier_service_mismatch';
        $financial=$order->financials(); if($locked)$financial->lockForUpdate();
        if($financial->first()?->provider_order_status!=='completed'||$order->source_type?->value!=='woocommerce')return 'historical_website_completed_evidence_missing';
        if($order->fulfillment_parent_id!==null||$order->fulfillmentChildren()->withTrashed()->exists()||$order->isOperationallyArchived()||$order->archived_at!==null||$order->allocation_frozen
            ||filled($order->workflow_status)||filled($order->routing_warehouse_code)||$order->operationalMarkers()->exists()
            ||$order->fulfillmentAllocation()->exists()||$order->manualSync()->exists()||$order->procurementOrder()->exists()
            ||$order->overseaWarehouseReview()->exists()||$order->logisticsReview()->exists()
            ||isset(app(OrderManualFieldProtection::class)->forOrder($order)['order.order_status']))return 'historical_order_has_operational_state';
        foreach(['inventory_reservations','warehouse_dispatch_states','shipout_dispatch_attempts','xlwms_dispatch_attempts','xlwms_de_dispatch_batch_items','xlwms_ny_dispatch_batch_items'] as $table){
            $q=DB::table($table)->where('order_id',$order->id);if($locked)$q->lockForUpdate();
            if($q->exists())return 'historical_order_has_dispatch_or_reservation';
        }
        if(DB::table('sync_outbox')->where('aggregate_type','order')->where('aggregate_id',$order->id)->whereNotIn('status',['completed','succeeded','success','cancelled','failed'])->exists())return 'historical_order_has_pending_sync';
        return null;
    }
}
