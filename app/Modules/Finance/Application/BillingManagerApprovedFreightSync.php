<?php
namespace App\Modules\Finance\Application;

use App\Models\User;
use App\Modules\Audit\Application\{AuditActor,AuditSource};
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Inventory\Infrastructure\WarehouseCost\{WarehouseBillImportService,HistoricalWarehouseBillOrderPreview};
use App\Modules\Logistics\Infrastructure\Models\Shipment;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Support\Facades\{DB,Storage};

final class BillingManagerApprovedFreightSync
{
    public function __construct(private readonly BillingManagerArchive $archive,private readonly WarehouseBillImportService $import,private readonly HistoricalWarehouseBillOrderPreview $matcher,private readonly LogisticsCostErpReader $owners,private readonly OrderAnalysisService $analysis,private readonly AuditRecorder $audit){}
    private function scope(User $actor,string $code,string $month):Warehouse
    {
        abort_unless(in_array($code,['US-LA','US-NY'],true)&&preg_match('/^2026-(0[1-9]|1[0-2])$/D',$month)&&config('billing_manager.enabled')&&config('billing_manager.finance_enabled')&&$actor->is_active&&$actor->can('billing.review')&&$actor->can('accounting.view')&&$actor->can('analysis.view'),403);
        return Warehouse::query()->where('code',$code)->sole();
    }
    public function preview(User $actor,string $code,string $month,int $versionId):array
    {
        $w=$this->scope($actor,$code,$month);$v=$this->archive->current($w->id,$month);
        abort_unless($v&&(int)$v->id===$versionId&&$v->currency==='USD',409,'current_bill_version_required');
        $this->archive->verify($v);$provider=$code==='US-LA'?'moreplus':'speeda-us-ny';$path=Storage::disk('billing_originals')->path($v->storage_path);
        app(BillingOriginalValidator::class)->inspect(new \Illuminate\Http\UploadedFile($path,'archived.xlsx',null,null,true),$provider==='moreplus');
        $bill=$this->import->preview($path,$w,$provider);$period=$bill['periods']['shipping']??null;
        abort_unless($bill['source_checksum']===$v->sha256&&$period&&substr($period['start'],0,7)===$month&&substr($period['end'],0,7)===$month,409,'settlement_scope_mismatch');
        $groups=collect($this->matcher->preview([$bill])['groups']);
        $priorOrders=collect($this->matcher->applied()['groups'])->where('source_checksum','!=',$bill['source_checksum'])->pluck('order_id')->filter()->map(fn($id)=>(int)$id)->flip();
        $plan=[];
        foreach($groups as $g){
            $r=collect($g['source_rows'])->where('category','shipping')->values();
            if($r->isEmpty())continue;
            $base=['order_id'=>$g['order_id'],'shipment_id'=>$g['shipment_id'],'archive_id'=>null,'source_hashes'=>$r->pluck('row_hash')->sort()->values()->all(),'tracking'=>$g['tracking'],'amount'=>$g['shipping'],'charged_on'=>$r->max('charged_on'),'decision'=>'review','reason'=>$g['reason'],'owner'=>null,'cost_before'=>null,'shipment_before'=>null,'order_post'=>false];
            if($r->count()!==1||bccomp($g['shipping'],'0',4)<0||$g['tracking']===''){$plan[]=$base;continue;}
            $order=$g['order_id']?Order::query()->find($g['order_id']):null;
            if(!$order){$plan[]=$base;continue;}
            $owner=$this->owners->owner($order);$base['owner']=$owner;
            if(!in_array($owner,['customer','kol'],true)||$order->trashed()){$plan[]=$base;continue;}
            $ss=Shipment::query()->where('order_id',$order->id)->get();
            $family=$order->fulfillment_parent_id!==null||$order->fulfillmentChildren()->exists();
            $receipt=\Illuminate\Support\Facades\Schema::hasTable('warehouse_approved_freight_receipts')?DB::table('warehouse_approved_freight_receipts')->where('row_hash',$base['source_hashes'][0])->first():null;
            if($receipt){
                if((int)$receipt->version_id!==$versionId||(int)$receipt->order_id!==$order->id||bccomp((string)$receipt->native_amount,$base['amount'],4)!==0){$base['reason']='existing_source_receipt_conflict';}
                else{$base['decision']='skip';$base['reason']='already_posted';}
                $plan[]=$base;continue;
            }
            $direct=$g['match_status']==='shipment_match'&&$g['shipment_id'];
            $shipment=$direct?$ss->firstWhere('id',$g['shipment_id']):null;
            if($direct&&$shipment&&(int)$shipment->warehouse_id===$w->id){
                $existing=$shipment->billingEvidence()->first();
                if($existing){$base['reason']='existing_actual_shipment_cost';$plan[]=$base;continue;}
                $base['decision']='ready';$base['reason']='exact_tracking_warehouse_reference';
                $base['shipment_before']=['id'=>$shipment->id,'warehouse_id'=>$shipment->warehouse_id,'tracking'=>$shipment->tracking_number,'status'=>$shipment->shipment_status,'shipped_at'=>$shipment->shipped_at?->toIso8601String()];
            }elseif(in_array($g['reason'],['existing_shipment_without_matching_tracking','unique_order_reference_no_shipment'],true)){
                $archives=DB::table('logistics_legacy_archive_rows as a')->join('logistics_legacy_archive_batches as b','b.id','=','a.batch_id')->where('a.source_tracking_raw',$g['tracking'])->where('b.state','committed')->get(['a.id','a.source_warehouse_raw','a.source_order_no','a.matched_order_id','a.source_status_raw']);
                $a=$archives->count()===1?$archives->first():null;
                if(!$a||$a->source_status_raw!=='2.2 Shared 已经通知单号'||$a->source_warehouse_raw!==($code==='US-LA'?'USA 美西仓':'美东仓')||!in_array(strtoupper(trim((string)$a->source_order_no)),$g['order_references'],true)||($a->matched_order_id!==null&&(int)$a->matched_order_id!==$order->id)||$family||$ss->count()>1||!$ss->every(fn($s)=>(int)$s->warehouse_id===$w->id&&trim((string)$s->tracking_number)==='')){
                    $base['reason']='historical_exact_identity_not_proven';$plan[]=$base;continue;}
                $base['archive_id']=$a->id;$base['shipment_id']=null;$base['reason']='exact_historical_bill_archive_order';$base['decision']='ready';
            }else{$plan[]=$base;continue;}
            // A single exact shipping fee may become the actual cost only when the order has no other package scope.
            $existing=$order->costEntries()->where('cost_type','last_mile_cost')->first();
            $base['cost_before']=$existing?->toArray();
            $single=!$family&&$ss->count()<=1&&!DB::table('shipment_attempts')->where('order_id',$order->id)->exists()&&$groups->where('order_id',$order->id)->count()===1&&!$priorOrders->has($order->id);
            $replaceable=!$existing||((string)$existing->provenance==='estimated_reference'&&(string)$existing->status==='estimated'&&$existing->confirmed_by===null&&(string)$existing->currency==='USD'&&$existing->exchange_rate===null&&$existing->base_amount===null&&$existing->exchange_rate_date===null&&$existing->exchange_rate_source===null);
            $base['order_post']=$owner==='customer'&&($order->order_status?->value??(string)$order->order_status)!=='cancelled'&&$single&&$replaceable&&$order->currency==='USD'&&$order->financials()->where('currency','USD')->exists()&&!$order->externalReferences()->where('provider','historical_logistics')->exists();
            if($base['archive_id']&&!$base['order_post']){$base['decision']='review';$base['reason']='historical_order_cost_scope_not_complete';}
            $plan[]=$base;
        }
        usort($plan,fn($a,$b)=>strcmp($a['source_hashes'][0],$b['source_hashes'][0]));
        $identity=[$code,$month,$versionId,$bill['source_checksum'],$bill['plan_checksum'],$plan];
        $summary=[];foreach($plan as $p){$k=$p['decision'];$summary[$k]??=['rows'=>0,'native'=>'0.0000','order_posts'=>0,'shipment_evidence'=>0];$summary[$k]['rows']++;$summary[$k]['native']=bcadd($summary[$k]['native'],$p['amount'],4);$summary[$k]['order_posts']+=(int)$p['order_post'];$summary[$k]['shipment_evidence']+=(int)($p['decision']==='ready'&&$p['shipment_id']!==null);}
        return ['warehouse'=>$code,'month'=>$month,'version_id'=>$versionId,'source_checksum'=>$bill['source_checksum'],'import_plan'=>$bill['plan_checksum'],'plan_checksum'=>hash('sha256',json_encode($identity,JSON_THROW_ON_ERROR)),'invoice'=>$bill['invoice_number'],'currency'=>'USD','invoice_total'=>$bill['invoice_total'],'shipping_total'=>$bill['shipping_total'],'storage_total'=>$bill['storage_total'],'handling_total'=>$bill['parcel_outbound_total'],'counts'=>$bill['counts'],'monthly'=>$bill['monthly'],'summary'=>$summary,'rows'=>$plan];
    }
    public function apply(User $actor,string $code,string $month,int $versionId,string $expectedPlan):array
    {
        $w=$this->scope($actor,$code,$month);
        return DB::transaction(function()use($actor,$w,$code,$month,$versionId,$expectedPlan){
            Warehouse::query()->whereKey($w->id)->lockForUpdate()->firstOrFail();
            $slot=$this->archive->slot($w->id,$month);abort_unless($slot&&(int)$slot->current_version_id===$versionId,409);
            $p=$this->preview($actor,$code,$month,$versionId);abort_unless(hash_equals($p['plan_checksum'],$expectedPlan),409,'approved_freight_stale_plan');
            $this->archive->approve($w,$month,$versionId,(int)$slot->generation,$actor);
            $batch=$this->import->applyApprovedCurrent($w,$month,$versionId,$p['source_checksum'],$p['import_plan'],$actor);
            $fresh=$this->preview($actor,$code,$month,$versionId);abort_unless(hash_equals($fresh['plan_checksum'],$expectedPlan),409,'approved_freight_plan_changed');
            $batchId=$batch['batch_id'];$written=0;$costs=0;$evidence=0;$roots=[];
            foreach($p['rows'] as $row){if($row['decision']!=='ready')continue;
                $order=Order::query()->whereKey($row['order_id'])->lockForUpdate()->firstOrFail();
                $source=DB::table('warehouse_bill_import_rows')->where('batch_id',$batchId)->where('row_hash',$row['source_hashes'][0])->where('category','shipping')->sole();
                abort_unless(bccomp((string)$source->charge_amount,$row['amount'],4)===0,409);
                $receiptId=DB::table('warehouse_approved_freight_receipts')->insertGetId(['version_id'=>$versionId,'batch_id'=>$batchId,'source_row_id'=>$source->id,'row_hash'=>$source->row_hash,'order_id'=>$order->id,'shipment_id'=>$row['shipment_id'],'archive_row_id'=>$row['archive_id'],'native_amount'=>$row['amount'],'currency'=>'USD','created_at'=>now(),'updated_at'=>now()]);
                if($row['shipment_id']){
                    $shipment=Shipment::query()->whereKey($row['shipment_id'])->lockForUpdate()->firstOrFail();
                    abort_unless((int)$shipment->order_id===$order->id&&(int)$shipment->warehouse_id===$w->id&&strtoupper(trim((string)$shipment->tracking_number))===$row['tracking']&&!$shipment->billingEvidence()->exists(),409,'shipment_identity_or_cost_changed');
                    $billRow=$shipment->billingEvidence()->create(['actual_cost'=>$row['amount'],'currency'=>'USD','billing_document_number'=>$p['invoice'],'provider_reference'=>$source->transaction_number,'data_source'=>'billing_manager_approved_freight','billed_at'=>$row['charged_on'],'raw_evidence'=>['billing_manager_version_id'=>$versionId,'warehouse_bill_batch_id'=>$batchId,'warehouse_bill_row_ids'=>[$source->id],'row_hashes'=>[$source->row_hash],'source_checksum'=>$p['source_checksum'],'category'=>'shipping']]);
                    DB::table('warehouse_approved_freight_receipts')->where('id',$receiptId)->update(['shipment_billing_id'=>$billRow->id]);$evidence++;
                    if($order->fulfillment_parent_id)$roots[]=(int)$order->fulfillment_parent_id;
                }
                if($row['order_post']){
                    $current=$order->costEntries()->where('cost_type','last_mile_cost')->lockForUpdate()->first();
                    abort_unless(($current?->toArray())===$row['cost_before'],409,'order_cost_changed');
                    $amount=DecimalMoney::round($row['amount']);
                    $ref='billing-manager-approved-freight:v1:'.$source->row_hash;
                    $values=['cost_type'=>'last_mile_cost','amount'=>$amount,'currency'=>'USD','provenance'=>'provider_import','status'=>'confirmed','source_reference'=>$ref,'source_at'=>$row['charged_on'],'effective_at'=>now(),'confirmed_by'=>$actor->id,'note'=>'Approved warehouse invoice freight only'];
                    if($current){$current->fill($values)->save();$entry=$current;}else $entry=$order->costEntries()->create($values);
                    DB::table('warehouse_approved_freight_receipts')->where('id',$receiptId)->update(['order_cost_id'=>$entry->id,'previous_cost'=>json_encode($row['cost_before'],JSON_THROW_ON_ERROR)]);
                    $this->analysis->refreshCompleteness($order,preserveReconciled:false);$costs++;
                }
                $written++;
            }
            // Parent aggregate requires its own exact full-package preview; retain physical evidence without guessing.
            $rootResults=[];
            $this->audit->record(AuditActor::user($actor,AuditSource::InternalSystem),'billing.approved_freight.synced','warehouse_monthly_bill',$slot->id,after:['version'=>$versionId,'batch'=>$batchId,'plan'=>$expectedPlan,'receipt_count'=>$written,'order_cost_count'=>$costs,'shipment_billing_count'=>$evidence,'root_orders'=>$rootResults,'root_candidates'=>array_values(array_unique($roots))],reason:'owner_approved_exact_invoice_freight_only');
            return ['batch_id'=>$batchId,'receipts'=>$written,'order_costs'=>$costs,'shipment_billing'=>$evidence,'root_orders'=>$rootResults,'root_candidates'=>array_values(array_unique($roots)),'summary'=>$p['summary']];
        },3);
    }
}

