<?php

namespace App\Modules\Inventory\Infrastructure\WarehouseCost;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Read-only matching of canonical warehouse bill previews, independent of
 * Shipment existence. Evidence is NOT a complete order cost or a posting.
 */
final class HistoricalWarehouseBillOrderPreview
{
    /**
     * @param list<array<string,mixed>> $bills WarehouseBillImportService::preview results
     * @return array<string,mixed>
     */
    public function preview(array $bills): array
    {
        $orders = DB::table('orders')->get(['id','erp_order_id','internal_order_number','external_order_number','order_kind','currency','routing_warehouse_code','fulfillment_parent_id','deleted_at'])->keyBy('id');
        $refs = [];
        foreach ($orders as $order) {
            foreach ([$order->erp_order_id,$order->internal_order_number,$order->external_order_number] as $ref) {
                foreach ($this->keys($ref) as $key) $refs[$key][(int)$order->id] = true;
            }
        }
        $historical = DB::table('order_external_references')->where('provider','historical_logistics')->pluck('order_id')->flip();
        $shipments = DB::table('shipments')->get(['id','order_id','warehouse_id','tracking_number']);
        $byOrder = $shipments->groupBy('order_id');
        $byTracking = $shipments->filter(fn($s)=>$this->tracking($s->tracking_number)!=='')->groupBy(fn($s)=>$this->tracking($s->tracking_number));
        $children = $orders->whereNotNull('fulfillment_parent_id')->groupBy('fulfillment_parent_id');
        $costs = DB::table('order_cost_entries')->whereIn('cost_type',['last_mile_cost','overseas_handling_cost'])->orderBy('id')->get(['order_id','cost_type','amount','currency','provenance','status','source_reference'])->groupBy('order_id');
        $knownBatches = DB::table('warehouse_bill_import_batches')->get(['id','provider','warehouse_id','invoice_number','source_checksum']);
        $warehouseCodes = DB::table('warehouses')->pluck('code','id');
        $priorTracking=DB::table('warehouse_bill_import_rows as r')->join('warehouse_bill_import_batches as b','b.id','=','r.batch_id')
            ->whereIn('r.category',['shipping','parcel_outbound'])->whereNotNull('r.tracking_number')
            ->get(['r.tracking_number','b.source_checksum'])->groupBy(fn($r)=>$this->tracking($r->tracking_number));
        $results = [];
        $invoiceIdentities = [];
        $trackIdentities = [];
        foreach ($bills as $bill) {
            $provider = $bill['provider'];
            if (!in_array($provider,['moreplus','speeda-us-ny','tianyun-de','domestic-b007'],true)) throw new InvalidArgumentException('Unsupported historical bill preview provider.');
            $warehouseId = (int)$bill['warehouse_id'];
            $warehouseCode = strtoupper((string)($warehouseCodes[$warehouseId]??''));
            if ($warehouseCode !== (match($provider){'moreplus'=>'US-LA','speeda-us-ny'=>'US-NY','tianyun-de'=>'DE','domestic-b007'=>'FACTORY'})) throw new InvalidArgumentException('Historical bill provider warehouse mismatch.');
            $checksum = (string)$bill['source_checksum'];
            $invoice = trim((string)$bill['invoice_number']);
            $currency = strtoupper(trim((string)$bill['currency']));
            if (!preg_match('/^[a-f0-9]{64}$/D',$checksum) || $invoice==='' || $currency!==(match($provider){'tianyun-de'=>'EUR','domestic-b007'=>'CNY',default=>'USD'})) throw new InvalidArgumentException('Historical bill identity invalid.');
            $invoiceKey=$provider.':'.$warehouseId.':'.$invoice;
            $invoiceIdentities[$invoiceKey][$checksum]=true;
            foreach ($knownBatches as $prior) {
                if ($prior->provider===$provider && (int)$prior->warehouse_id===$warehouseId && $prior->invoice_number===$invoice) $invoiceIdentities[$invoiceKey][$prior->source_checksum]=true;
            }
            $groups=[];
            foreach ($bill['rows'] as $row) {
                if (!in_array($row['category'],['shipping','parcel_outbound','other'],true)) continue;
                $tracking=$this->tracking($row['tracking_number']??null);
                $key=$tracking!==''?$tracking:'missing:'.($provider==='domestic-b007'?$row['row_hash']:($row['transaction_number']??$row['row_hash']));
                $groups[$key][]=$row;
            }
            foreach ($groups as $group) {
                $row=$group[0];
                $tracking=$this->tracking($row['tracking_number']??null);
                $sourceRefs=array_values(array_unique(array_filter(array_map(fn($r)=>strtoupper(trim((string)($r['source_order_reference']??''))),$group))));
                sort($sourceRefs,SORT_STRING);
                $ids=[];
                foreach ($sourceRefs as $ref) foreach ($this->keys($ref) as $key) $ids+=$refs[$key]??[];
                $orderIds=array_keys($ids);
                $ts=$byTracking->get($tracking,collect());
                $amounts=['shipping'=>'0.0000','parcel_outbound'=>'0.0000','other'=>'0.0000'];
                $hashes=[];$evidence=[];$transactions=[];
                foreach ($group as $line) {
                    $category=$line['category'];
                    $amounts[$category]=bcadd($amounts[$category],(string)$line['charge_amount'],4);
                    $hashes[]=$line['row_hash'];
                    $transactions[$category][]=(string)($line['transaction_number']??'');
                    $evidence[]=['category'=>$category,'source_sheet'=>$line['source_sheet'],'source_row_number'=>$line['source_row_number'],'row_hash'=>$line['row_hash'],'transaction_number'=>$line['transaction_number']??null,'charged_on'=>$line['charged_on'],'amount'=>$line['charge_amount']];
                }
                sort($hashes,SORT_STRING);
                ksort($transactions,SORT_STRING);
                usort($evidence,fn($a,$b)=>strcmp($a['row_hash'],$b['row_hash']));
                $orderId=null;$shipmentId=null;$status='unmatched';$reason='order_reference_missing_or_unmatched';
                if ($tracking==='') {$status='review';$reason='tracking_missing';if(count($orderIds)===1)$orderId=(int)$orderIds[0];}
                elseif ($ts->count()>1) {$status='review';$reason='ambiguous_identity';}
                elseif ($ts->count()===1) {
                    $shipment=$ts->first();$shipmentId=(int)$shipment->id;$orderId=(int)$shipment->order_id;
                    if ((int)$shipment->warehouse_id!==$warehouseId) {$status='review';$reason='warehouse_mismatch';}
                    elseif (!$this->referencesAgreeWithShipment($sourceRefs,$refs,$orders,$orderId)) {$status='review';$reason='reference_tracking_conflict';}
                    else {$status='shipment_match';$reason='tracking_and_warehouse_match';}
                } elseif (count($sourceRefs)>1||count($orderIds)>1) {$status='review';$reason='ambiguous_identity';}
                elseif (count($orderIds)===1) {
                    $orderId=(int)$orderIds[0];$order=$orders[$orderId];$existing=$byOrder->get($orderId,collect());
                    $route=strtoupper(trim((string)$order->routing_warehouse_code));
                    if ($existing->isNotEmpty()) {$status='review';$reason='existing_shipment_without_matching_tracking';}
                    elseif ($route!==''&&$route!==$warehouseCode) {$status='review';$reason='routing_warehouse_conflict';}
                    elseif ($children->has($orderId)||$order->fulfillment_parent_id!==null) {$status='review';$reason='fulfillment_family_scope_unverified';}
                    else {$status='order_only';$reason='unique_order_reference_no_shipment';}
                }
                $identityMatch=$status==='shipment_match';
                if ($tracking!=='' && $priorTracking->get($tracking,collect())->contains(fn($r)=>$r->source_checksum!==$checksum)) {
                    $status='review';$reason='prior_bill_tracking_conflict';
                }
                $order=$orderId!==null?$orders->get($orderId):null;
                if ($orderId!==null&&(!$order||$order->deleted_at!==null)) {$identityMatch=false;$status='review';$reason='order_deleted_or_missing';}
                if (!isset($transactions['shipping']) || bccomp($amounts['other'],'0',4)!==0 || count($hashes)!==count(array_unique($hashes))||collect($transactions)->contains(fn($tx)=>in_array('',$tx,true)||count($tx)!==count(array_unique($tx)))||bccomp($amounts['shipping'],'0',4)<0||bccomp($amounts['parcel_outbound'],'0',4)<0) {
                    $status='review';$reason='bill_charge_scope_unverified';
                }
                $accountingRoot=$order;
                if ($order&&$order->order_kind==='fulfillment_derived'&&$order->fulfillment_parent_id!==null) {
                    $accountingRoot=$orders->get($order->fulfillment_parent_id);
                }
                $scope=$order===null?'unresolved':($accountingRoot&&$accountingRoot->order_kind==='customer'
                    &&$accountingRoot->deleted_at===null&&!$historical->has($orderId)&&!$historical->has($accountingRoot->id)
                    ?'customer_accounting':'historical_or_collaboration');
                $existingCosts=$orderId!==null?$costs->get($orderId,collect())->map(fn($c)=>(array)$c)->values()->all():[];
                $record=['provider'=>$provider,'warehouse_code'=>$warehouseCode,'warehouse_id'=>$warehouseId,'invoice'=>$invoice,'source_checksum'=>$checksum,'currency'=>$currency,'tracking'=>$tracking,'order_references'=>$sourceRefs,'order_id'=>$orderId,'shipment_id'=>$shipmentId,'reference_order_id'=>count($orderIds)===1?(int)$orderIds[0]:null,'identity_match'=>$identityMatch,'match_status'=>$status,'reason'=>$reason,'accounting_scope'=>$scope,'order_currency'=>$order->currency??null,'shipping'=>$amounts['shipping'],'handling'=>$amounts['parcel_outbound'],'other'=>$amounts['other'],'fee_categories'=>array_keys($transactions),'known_charge_total'=>bcadd(bcadd($amounts['shipping'],$amounts['parcel_outbound'],4),$amounts['other'],4),'existing_costs'=>$existingCosts,'source_rows'=>$evidence,'eligible_for_posting'=>false,'posting_blocker'=>'requires_complete_fee_scope_and_exact_approval','evidence_key'=>hash('sha256',json_encode([$provider,$warehouseId,$invoice,$checksum,$hashes],JSON_THROW_ON_ERROR))];
                $index=count($results);$results[]=$record;
                if($tracking!=='')$trackIdentities[$tracking][]=$index;
            }
        }
        foreach ($results as &$r) {
            $id=$r['provider'].':'.$r['warehouse_id'].':'.$r['invoice'];
            // Use provider/warehouse identity rather than any filename or date guess.
            if(count($invoiceIdentities[$id]??[])>1){$r['match_status']='review';$r['reason']='invoice_source_conflict';}
        }
        unset($r);
        foreach ($trackIdentities as $indices) if(count($indices)>1) foreach($indices as $i){$results[$i]['match_status']='review';$results[$i]['reason']='multiple_bill_groups_same_tracking';}
        usort($results,fn($a,$b)=>strcmp($a['evidence_key'],$b['evidence_key']));
        $summary=collect($results)->groupBy('provider')->map(fn($g)=>$g->groupBy('match_status')->map(fn($h)=>['groups'=>$h->count(),'known_charge_total'=>$h->reduce(fn($sum,$r)=>bcadd($sum,$r['known_charge_total'],4),'0.0000')]))->all();
        return ['mode'=>'dry_run','summary'=>$summary,'groups'=>$results,'plan_checksum'=>hash('sha256',json_encode($results,JSON_THROW_ON_ERROR))];
    }

    /** Rebuild the candidate ONLY from immutable, applied canonical bill rows. */
    public function applied(): array
    {
        $bills=[];
        $batches=\App\Modules\Inventory\Infrastructure\Models\WarehouseBillImportBatch::query()
            ->where('status','applied')->whereIn('provider',['moreplus','speeda-us-ny','tianyun-de','domestic-b007'])->with('rows')->orderBy('id')->get();
        foreach ($batches as $batch) {
            $rows=[];
            foreach ($batch->rows as $row) {
                if (!in_array($row->category,['shipping','parcel_outbound','other'],true)) continue;
                $raw=(array)$row->normalized_data;
                $normalized=[];
                foreach (['category','source_sheet','source_row_number','transaction_number','outbound_order_number','source_order_reference','tracking_number','charged_on','quantity','charge_item_name','charge_amount'] as $key) {
                    if (!array_key_exists($key,$raw)) throw new InvalidArgumentException('Missing immutable bill row field.');
                    $normalized[$key]=$raw[$key];
                }
                $hash=hash('sha256',json_encode(['source_checksum'=>(string)$batch->source_checksum,'normalized'=>$normalized],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
                if (!hash_equals((string)$row->row_hash,$hash)
                    || (string)$row->category!==$normalized['category']
                    || bccomp((string)$row->charge_amount,(string)$normalized['charge_amount'],4)!==0
                    || (string)$row->tracking_number!==(string)$normalized['tracking_number']) throw new InvalidArgumentException('Immutable bill row evidence mismatch.');
                $rows[]=$normalized+['row_hash'=>$hash];
            }
            if (count($rows)!==(int)$batch->total_rows-(int)$batch->storage_rows) throw new InvalidArgumentException('Incomplete imported bill fee rows.');
            foreach (['shipping'=>$batch->shipping_total,'parcel_outbound'=>$batch->parcel_outbound_total] as $category=>$total) {
                $actual=collect($rows)->where('category',$category)->reduce(fn($sum,$r)=>bcadd($sum,(string)$r['charge_amount'],4),'0.0000');
                if(bccomp($actual,(string)$total,4)!==0) throw new InvalidArgumentException('Imported bill fee total mismatch.');
            }
            $bills[]=['provider'=>$batch->provider,'warehouse_id'=>$batch->warehouse_id,'invoice_number'=>$batch->invoice_number,
                'source_checksum'=>$batch->source_checksum,'currency'=>$batch->currency,'rows'=>$rows];
        }
        return $this->preview($bills);
    }

    /** An exact, unique tracking number identifies the shipment owner. A bill
     * may name that child or its actual parent, never a different sibling.
     * Shared external references are permitted only within this same family.
     */
    private function referencesAgreeWithShipment(array $sourceRefs, array $refs, $orders, int $orderId): bool
    {
        $owner=$orders->get($orderId);
        if (!$owner) return false;
        $parentId=$owner->fulfillment_parent_id===null?$orderId:(int)$owner->fulfillment_parent_id;
        foreach ($sourceRefs as $ref) {
            $matches=[];
            foreach ($this->keys($ref) as $key) $matches+=$refs[$key]??[];
            if (!isset($matches[$orderId])&&!isset($matches[$parentId])) return false;
            foreach (array_keys($matches) as $id) {
                $candidate=$orders->get($id);
                if (!$candidate||((int)$id!==$parentId&&(int)$candidate->fulfillment_parent_id!==$parentId)) return false;
            }
        }
        return true;
    }

    private function tracking(?string $value): string
    {
        return strtoupper(preg_replace('/\s+/','',trim((string)$value))??'');
    }

    /** Preserve suffixes; never collapse a child/reship reference to its root. */
    private function keys(?string $value): array
    {
        $value=strtoupper(trim((string)$value));
        if($value==='')return [];
        $keys=['exact:'.$value];
        if(preg_match('/^007-\d{4}-((?:C|KOL|K)\d+)(?:-007)?([A-Z](?:-\d+)?|-\d+)?$/D',$value,$m)
            ||preg_match('/^((?:C|KOL|K)\d+)(?:-007)?([A-Z](?:-\d+)?|-\d+)?$/D',$value,$m)) $keys[]='canonical:'.$m[1].($m[2]??'');
        return $keys;
    }
}
