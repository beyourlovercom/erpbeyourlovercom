<?php

namespace App\Modules\Inventory\Infrastructure\WarehouseCost;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Inventory\Infrastructure\Models\WarehouseBillImportBatch;
use App\Modules\Logistics\Infrastructure\Models\Shipment;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Canonical actual shipment evidence. Legacy batches remain scoped to DE/FACTORY; explicit shipment selection supports verified providers. */
final class ExactShipmentBillBridgeService
{
    public function __construct(private readonly HistoricalWarehouseBillOrderPreview $matcher, private readonly AuditRecorder $audit) {}

    public function preview(int $batchId, ?array $selectedShipmentIds = null): array
    {
        $batch=WarehouseBillImportBatch::query()->with(['warehouse','rows'])->findOrFail($batchId);
        $code=match($batch->provider){'tianyun-de'=>'DE','domestic-b007'=>'FACTORY','speeda-us-ny'=>$selectedShipmentIds!==null?'US-NY':null,'moreplus'=>$selectedShipmentIds!==null?'US-LA':null,default=>null};
        if(!$code||strtoupper((string)$batch->warehouse?->code)!==$code||$batch->status!=='applied')throw new RuntimeException('exact_bill_batch_scope_invalid');
        // Reuses immutable normalized row hashes and the cross-batch identity/conflict checks.
        $snapshot=$this->matcher->applied();
        $rowsByHash=$batch->rows->keyBy('row_hash');
        $groups=collect($snapshot['groups'])->filter(fn($g)=>$g['source_checksum']===$batch->source_checksum&&$g['provider']===$batch->provider&&$g['warehouse_id']===(int)$batch->warehouse_id);
        if ($selectedShipmentIds!==null) {
            $selectedShipmentIds=array_values(array_unique(array_map('intval',$selectedShipmentIds)));sort($selectedShipmentIds);
            $groups=$groups->whereIn('shipment_id',$selectedShipmentIds)->values();
            if (!$selectedShipmentIds||$groups->count()!==count($selectedShipmentIds)
                ||$groups->pluck('shipment_id')->unique()->count()!==count($selectedShipmentIds)) {
                throw new RuntimeException('exact_bill_batch_scope_invalid');
            }
        }
        $shipments=Shipment::query()->with(['billingEvidence','overseasHandlingEvidence'])->whereKey($groups->pluck('shipment_id')->filter()->unique()->all())->get()->keyBy('id');
        $plans=['shipping'=>[],'parcel_outbound'=>[],'other'=>[]];
        foreach($groups as $g){
            $shipment=$shipments->get($g['shipment_id']);
            foreach($g['fee_categories'] as $cat){
                $lines=collect($g['source_rows'])->where('category',$cat);
                $hashes=$lines->pluck('row_hash')->sort()->values()->all();
                $ids=array_map(fn($hash)=>(int)$rowsByHash->get($hash)->id,$hashes);sort($ids);
                $amount=$lines->reduce(fn($sum,$row)=>bcadd($sum,(string)$row['amount'],4),'0.0000');
                $source='warehouse_bill_bridge:'.$batch->provider;
                $existing=$cat==='shipping'?$shipment?->billingEvidence:($cat==='parcel_outbound'?$shipment?->overseasHandlingEvidence:null);
                $decision='review';$reason=$g['reason'];
                if($g['accounting_scope']==='historical_or_collaboration'&&$selectedShipmentIds===null){$decision='excluded';$reason='non_customer_order';}
                elseif($cat==='other'){$reason='bill_charge_scope_unverified';}
                elseif($g['match_status']==='shipment_match'&&$shipment&&($g['accounting_scope']==='customer_accounting'||$selectedShipmentIds!==null)){
                    if($selectedShipmentIds!==null&&($shipment->shipment_status!=='shipped'&&$shipment->shipment_status!=='delivered'&&$shipment->shipped_at===null)){$reason='shipment_not_confirmed';}
                    elseif($code==='FACTORY'&&$cat!=='shipping'){$reason='domestic_fee_category_invalid';}
                    elseif(!$existing){$decision='ready';$reason='tracking_exact';}
                    elseif($this->sameEvidence($existing,$batch,$cat,$ids,$hashes,$amount)){$decision='skip';$reason='already_applied';}
                    else{$reason='existing_billing_conflict';}
                }
                $plans[$cat][]=['tracking_number'=>$g['tracking']?:null,'source_order_references'=>$g['order_references'],'shipment_id'=>$g['shipment_id'],'order_id'=>$g['order_id'],
                    'source_row_ids'=>$ids,'row_hashes'=>$hashes,'amount'=>$amount,'currency'=>(string)$batch->currency,'billed_at'=>$lines->max('charged_on'),
                    'provider_references'=>$lines->pluck('transaction_number')->filter()->unique()->sort()->values()->all(),
                    'decision'=>$decision,'reason_code'=>$reason,'destination_id'=>$existing?->id,
                    'existing_fingerprint'=>$existing?hash('sha256',json_encode([$existing->actual_cost,$existing->currency,$existing->data_source,$existing->raw_evidence],JSON_THROW_ON_ERROR)):null];
            }
        }
        // If one fee category conflicts, do not write another category for the
        // same shipment and imply the full scope has been verified.
        $conflicts=collect(array_merge(...array_values($plans)))->where('decision','review')->pluck('shipment_id')->filter()->unique()->all();
        foreach($plans as &$items)foreach($items as &$p)if($p['decision']==='ready'&&in_array($p['shipment_id'],$conflicts,true)){$p['decision']='review';$p['reason_code']='related_shipment_fee_requires_review';}
        unset($items,$p);
        $summary=fn($items)=>['source_rows'=>array_sum(array_map(fn($p)=>count($p['source_row_ids']),$items)),'group_count'=>count($items)]+array_replace(['ready'=>0,'review'=>0,'excluded'=>0,'skip'=>0],array_count_values(array_column($items,'decision')));
        $identity=['exact-shipment-v1',$batchId,$batch->source_checksum,$batch->plan_checksum,$plans];
        if($selectedShipmentIds!==null)$identity[]=$selectedShipmentIds;
        $checksum=hash('sha256',json_encode($identity,JSON_THROW_ON_ERROR));
        return ['mode'=>'dry_run','provider'=>$batch->provider,'warehouse_bill_batch_id'=>$batchId,'warehouse_id'=>(int)$batch->warehouse_id,'source_checksum'=>$batch->source_checksum,
            'plan_checksum'=>$checksum,'apply_enabled'=>$this->applyEnabled(),'invoice_number'=>$batch->invoice_number,'currency'=>$batch->currency,'groups'=>$plans,'shipping'=>$summary($plans['shipping']),
            'parcel_outbound'=>$summary($plans['parcel_outbound']),'other'=>$summary($plans['other']),
            'storage'=>['ready_count'=>0,'review_count'=>0,'excluded_count'=>(int)$batch->storage_rows,'already_applied'=>false,'plan_checksum'=>null]];
    }

    public function applyExact(int $batchId,string $source,string $plan,?Authenticatable $actor=null,?array $selectedShipmentIds=null):array
    {
        \App\Modules\Finance\Application\BillingManagerLegacyGuard::batch($batchId);

        if(!$this->applyEnabled())throw new RuntimeException('historical_exact_shipment_bridge_production_apply_disabled');
        return $this->writeExact($batchId,$source,$plan,$actor,$selectedShipmentIds);
    }

    /** New authority: an approved, current, exact-original bill. Never re-enable legacy writers. */
    public function applyApprovedCurrent(int $warehouseId,string $month,int $versionId,int $batchId,string $source,string $plan,Authenticatable $actor,array $selectedShipmentIds):array
    {
        if(!config('billing_manager.enabled')||!config('billing_manager.finance_enabled')||!$actor->is_active||!$actor->can('billing.review')||!$actor->can('accounting.view')||!$actor->can('analysis.view')||!preg_match('/^2026-(0[1-9]|1[0-2])$/D',$month)||!$selectedShipmentIds)throw new RuntimeException('approved_bill_sync_scope_denied');
        return DB::transaction(function()use($warehouseId,$month,$versionId,$batchId,$source,$plan,$actor,$selectedShipmentIds){
            $warehouse=\App\Modules\Inventory\Infrastructure\Models\Warehouse::query()->whereKey($warehouseId)->lockForUpdate()->firstOrFail();
            $provider=['US-NY'=>'speeda-us-ny','US-LA'=>'moreplus'][$warehouse->code]??null;
            $slot=DB::table('warehouse_monthly_bills')->where('warehouse_id',$warehouseId)->where('settlement_month',$month.'-01')->lockForUpdate()->first();
            if(!$provider||!$slot||(int)$slot->current_version_id!==$versionId)throw new RuntimeException('approved_bill_sync_stale_version');
            $archive=app(\App\Modules\Finance\Application\BillingManagerArchive::class);
            $version=$archive->version($slot,$versionId);$archive->verify($version);
            if(!$version->approved_at||!$version->approved_by||!hash_equals($version->sha256,$source))throw new RuntimeException('approved_bill_sync_requires_current_approval');
            $batch=WarehouseBillImportBatch::query()->whereKey($batchId)->lockForUpdate()->firstOrFail();
            if((int)$batch->warehouse_id!==$warehouseId||$batch->provider!==$provider||$batch->status!=='applied'||!hash_equals($batch->source_checksum,$source)||$batch->currency!==$version->currency)throw new RuntimeException('approved_bill_sync_source_mismatch');
            // Exact original must correspond to this settlement; never approve a cross-month filing from the archive label alone.
            $path=\Illuminate\Support\Facades\Storage::disk('billing_originals')->path($version->storage_path);
            $parsed=app(WarehouseBillProviderRegistry::class)->get($provider)->read($path);
            $billingPeriod=$parsed['invoice']['billing_period']??null;
            $shippingPeriod=$parsed['periods']['shipping']??null;
            $period=$billingPeriod??$shippingPeriod;
            if(!$period||substr($period['start'],0,7)!==$month||substr($period['end'],0,7)!==$month)throw new RuntimeException('approved_bill_sync_settlement_mismatch');
            $ownerReader=app(\App\Modules\Finance\Application\LogisticsCostErpReader::class);
            $physical=Shipment::query()->whereKey($selectedShipmentIds)->with('order')->get();
            if($physical->count()!==count(array_unique($selectedShipmentIds))||!$physical->every(fn($shipment)=> (int)$shipment->warehouse_id===$warehouseId&&$shipment->shipped_at!==null&&$shipment->shipped_at->timezone('Asia/Shanghai')->year===2026&&in_array($ownerReader->owner($shipment->order),['customer','kol'],true)))throw new RuntimeException('approved_bill_sync_physical_owner_unverified');
            $r=$this->writeExact($batchId,$source,$plan,$actor,$selectedShipmentIds,['billing_manager_version_id'=>$versionId,'billing_manager_slot_id'=>(int)$slot->id,'settlement_month'=>$month]);
            $matched='0.0000';
            foreach(array_merge($r['groups']['shipping'],$r['groups']['parcel_outbound']) as $row)if(in_array($row['decision'],['ready','skip'],true))$matched=bcadd($matched,$row['amount'],4);
            $fulfillment=bcadd((string)$batch->shipping_total,(string)$batch->parcel_outbound_total,4);
            $this->audit->record(AuditActor::user($actor,AuditSource::InternalSystem),'billing.current_approved_orders_synced','warehouse_monthly_bill',(int)$slot->id,after:['version_id'=>$versionId,'batch_id'=>$batchId,'source_checksum'=>$source,'plan_checksum'=>$plan,'shipping_created'=>$r['shipping_created'],'handling_created'=>$r['handling_created'],'selected_shipments'=>count(array_unique($selectedShipmentIds)),'matched_native'=>$matched,'fulfillment_native'=>$fulfillment,'remaining_native'=>bcsub($fulfillment,$matched,4),'currency'=>$version->currency],reason:'owner_authorized_exact_original_sync');
            return $r;
        },3);
    }

    private function writeExact(int $batchId,string $source,string $plan,?Authenticatable $actor,?array $selectedShipmentIds,array $approval=[]):array
    {
        return DB::transaction(function()use($batchId,$source,$plan,$actor,$selectedShipmentIds,$approval){
            $batch=WarehouseBillImportBatch::query()->lockForUpdate()->findOrFail($batchId);
            $p=$this->preview($batchId,$selectedShipmentIds);
            if(!hash_equals($p['source_checksum'],$source)||!hash_equals($p['plan_checksum'],$plan))throw new RuntimeException('warehouse_bill_reconciliation_preflight_mismatch');
            if($approval&&($p['shipping']['review']+$p['parcel_outbound']['review']+$p['other']['review']>0))throw new RuntimeException('approved_bill_sync_selection_requires_review');
            $ids=collect(array_merge($p['groups']['shipping'],$p['groups']['parcel_outbound']))->where('decision','ready')->pluck('shipment_id')->unique()->sort()->values()->all();
            $lockedShipments=Shipment::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach(array_merge($p['groups']['shipping'],$p['groups']['parcel_outbound']) as $g){
                if($g['decision']!=='ready')continue;
                $locked=$lockedShipments->get($g['shipment_id']);
                if(!$locked||(int)$locked->warehouse_id!==(int)$batch->warehouse_id||(int)$locked->order_id!==(int)$g['order_id']||strtoupper(preg_replace('/\\s+/','',trim((string)$locked->tracking_number))??'')!==$g['tracking_number'])throw new RuntimeException('warehouse_bill_reconciliation_preflight_mismatch');
            }
            $fresh=$this->preview($batchId,$selectedShipmentIds);
            if(!hash_equals($plan,$fresh['plan_checksum']))throw new RuntimeException('warehouse_bill_reconciliation_preflight_mismatch');
            $created=['shipping'=>0,'parcel_outbound'=>0];
            foreach($created as $cat=>$_)foreach($fresh['groups'][$cat] as $g){
                if($g['decision']!=='ready')continue;
                $shipment=Shipment::query()->findOrFail($g['shipment_id']);
                $relation=$cat==='shipping'?$shipment->billingEvidence():$shipment->overseasHandlingEvidence();
                if($relation->lockForUpdate()->exists())throw new RuntimeException('exact_bill_concurrent_billing_conflict');
                $relation->create(['actual_cost'=>$g['amount'],'currency'=>$batch->currency,'billing_document_number'=>$batch->invoice_number,
                    'provider_reference'=>$g['provider_references'][0]??null,'data_source'=>'warehouse_bill_bridge:'.$batch->provider,'billed_at'=>$g['billed_at'],
                    'raw_evidence'=>['bridge_version'=>'exact-shipment-v1','warehouse_bill_batch_id'=>$batchId,'warehouse_bill_row_ids'=>$g['source_row_ids'],'row_hashes'=>$g['row_hashes'],'source_checksum'=>$source,'warehouse_bill_plan_checksum'=>$batch->plan_checksum,'category'=>$cat]+$approval]);
                $created[$cat]++;
            }
            $this->audit->record($actor?AuditActor::user($actor,AuditSource::Web):AuditActor::system(AuditSource::InternalSystem),'inventory.exact_shipment_bill_bridge.applied',WarehouseBillImportBatch::class,$batchId,
                after:['source_checksum'=>$source,'plan_checksum'=>$plan,'created'=>$created],reason:'exact_shipment_bill_evidence');
            return array_replace($fresh,['mode'=>'apply','shipping_created'=>$created['shipping'],'handling_created'=>$created['parcel_outbound']]);
        });
    }

    private function applyEnabled():bool
    {
        return app()->environment(['local','testing'])||(app()->environment('production')
            &&filter_var(getenv('ERP_WAREHOUSE_BILL_RECONCILIATION_WEB_APPLY_ENABLED')?:'false',FILTER_VALIDATE_BOOL)
            &&filter_var(getenv('ERP_HISTORICAL_EXACT_SHIPMENT_BRIDGE_PRODUCTION_APPLY_ENABLED')?:'false',FILTER_VALIDATE_BOOL));
    }

    private function sameEvidence($existing,WarehouseBillImportBatch $batch,string $cat,array $ids,array $hashes,string $amount):bool
    {
        $raw=(array)$existing->raw_evidence;$oldIds=array_map('intval',$raw['warehouse_bill_row_ids']??[]);sort($oldIds);$oldHashes=$raw['row_hashes']??[];sort($oldHashes);
        return bccomp((string)$existing->actual_cost,$amount,4)===0&&(string)$existing->currency===(string)$batch->currency
            &&(string)$existing->data_source==='warehouse_bill_bridge:'.$batch->provider&&(int)($raw['warehouse_bill_batch_id']??0)===(int)$batch->id
            &&($raw['source_checksum']??null)===$batch->source_checksum&&($raw['category']??null)===$cat&&$oldIds===$ids&&$oldHashes===$hashes;
    }
}
