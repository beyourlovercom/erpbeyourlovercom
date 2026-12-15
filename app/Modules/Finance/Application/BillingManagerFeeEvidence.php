<?php
namespace App\Modules\Finance\Application;

use App\Modules\Audit\Application\{AuditActor,AuditService,AuditSource};
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;

/** Version-bound management evidence. This service owns no financial posting path. */
final class BillingManagerFeeEvidence
{
    public const CATEGORIES=['customer','kol','storage','inbound','sea','air','other'];
    public function __construct(private readonly BillingManagerArchive $archive,private readonly BillingManagerFeePreview $preview,private readonly FxReferenceSettingsService $fx,private readonly BillingManagerShipmentBridge $bridge,private readonly AuditService $audit){}
    public function current(int $warehouse,string $month):?object
    {
        $slot=$this->archive->slot($warehouse,$month);
        if(!$slot||!$slot->current_version_id)return null;
        $version=$this->archive->version($slot,(int)$slot->current_version_id);
        if(!$version->approved_at)return null;
        return DB::table('warehouse_bill_fee_evidence')->where('version_id',$version->id)->where('sha256',$version->sha256)->orderByDesc('revision')->first();
    }
    private function rate(string $currency):?array
    {
        $r=$this->fx->convertToCny([['currency'=>$currency,'revenue'=>'1']],true);
        if(!($r['available']??false)||($r['stale']??false))return null;
        $c=$r['conversions'][0]??null;
        if(!$c||($c['rate_to_cny']??0)<=0)return null;
        return ['currency'=>$currency,'rate'=>number_format((float)$c['rate_to_cny'],8,'.',''),'source'=>$c['source'],'reference_date'=>$r['reference_date']??null,'observed_at'=>now()->toIso8601String()];
    }
    private function fen(string $amount,array $rate):int
    {
        return (int)DecimalMoney::round(bcmul(bcmul($amount,$rate['rate'],8),'100',8),0);
    }
    private function chargeKeys(array $preview):array
    {
        $keys=[];
        foreach($preview['rows']??[] as $r){
            $domestic=isset($r['in_scope']);
            $category=$domestic?($r['fee_type']??null):($r['category']??null);
            $tracks=$domestic?($r['tracking']??[]):array_filter([$r['tracking_number']??null]);
            $tracks=array_values(array_unique(array_map(fn($t)=>strtoupper(trim((string)$t)),$tracks)));sort($tracks);
            $date=$domestic?($r['date']??null):($r['charged_on']??null);
            $amount=$domestic?($r['original_amount']??null):($r['charge_amount']??null);
            if(!$tracks||!$date||!$category||$amount===null)continue;
            $key=hash('sha256',json_encode([$tracks,$date,$category,bcadd((string)$amount,'0',4)],JSON_THROW_ON_ERROR));
            abort_if(isset($keys[$key]),422,'The same charge identity appears twice in this original; reconcile before verifying.');
            $keys[$key]=true;
        }
        return array_keys($keys);
    }
    public function verify(Warehouse $w,string $month,array $d,Authenticatable $actor):array
    {
        // Re-read immutable original and calculate outside the write lock. Final generation and revision
        // are checked in the transaction; late parser results cannot certify a replacement.
        $slot=$this->archive->slot($w->id,$month);abort_unless($slot&&(int)$slot->generation===(int)$d['generation']&&(int)$slot->current_version_id===(int)$d['version_id'],409,'账单已有更新。');
        $v=$this->archive->version($slot,(int)$d['version_id']);abort_unless($v->approved_at,409,'请先审核原件。');
        $p=$this->preview->read($w,$v,$month);
        abort_if(($p['issues']??[])!==[],422,'解析发现异常，须更正原件后核实。');
        abort_if(($p['currency']??$v->currency)!==$v->currency,422,'原件币种与归档币种不一致。');
        $amounts=[];$total='0';
        foreach(self::CATEGORIES as $key){
            $x=(string)($d['amounts'][$key]??'');
            abort_unless(preg_match('/^-?\d{1,10}(?:\.\d{1,4})?$/D',$x),422,'所有分类金额必须明确填写，确认无费用才填0。');
            $amounts[$key]=bcadd($x,'0',4);$total=bcadd($total,$x,4);
        }
        $originalTotal=(string)$d['original_total'];
        abort_unless(bccomp($total,$originalTotal,4)===0,422,'分类金额与原件核实合计不一致。');
        if($p['status']==='parsed'){
            if(isset($p['totals']['storage']))abort_if(bccomp((string)$p['totals']['storage'],$amounts['storage'],4)!==0,422,'Storage classification must agree with the original storage total.');
            // Compare the classified total to the actual invoice total, not a sum of unrounded core lines.
            // Any provider rounding difference must remain explicitly in the independently reviewed categories.
            abort_if(bccomp((string)$p['total_native'],$originalTotal,4)!==0,422,'核实合计与解析原件合计不一致。');
        }
        $bridge=$this->bridge->assess($w,$month,$p);
        if($bridge['complete']){
            if(bccomp($bridge['native']['customer'],$amounts['customer'],4)!==0||bccomp($bridge['native']['kol'],$amounts['kol'],4)!==0){
                // Additional fees may require explicit attribution; do not certify the physical bridge with different amounts.
                abort(422,'Customer/KOL classified amounts conflict with the matched physical charges. Reconcile extras before verification.');
            }
        }
        $usd=$bridge['complete']?$this->rate('USD'):null;
        $customerHead=$usd?$this->fen(bcmul((string)$bridge['customer_units'],LogisticsCostControl::HEAD_USD,4),$usd):null;
        $kolHead=$usd?$this->fen(bcmul((string)$bridge['kol_units'],LogisticsCostControl::HEAD_USD,4),$usd):null;
        $keys=$this->chargeKeys($p);
        $rate=$this->rate($v->currency);abort_unless($rate,422,'当前无可验证的人民币参考汇率。');
        $fen=[];foreach($amounts as $key=>$amount)$fen[$key]=$this->fen($amount,$rate);
        $fourpx=null;
        if($w->code==='FACTORY'&&isset($d['fourpx_native'])){
            $fourpx=$this->fen((string)$d['fourpx_native'],$rate);
            abort_if(bccomp((string)$d['fourpx_native'],'0',4)<0||$fourpx>$fen['customer']+$fen['kol'],422,'4PX金额须为客户及网红履约费的可证子集。');
        }
        // Actual fee is confirmed by finance from original + classification evidence.
        // Standard allocation remains null until the physical shipment/settlement bridge is proven.
        $payload=['kind'=>'finance_verified_original','original_total'=>$originalTotal,'native'=>$amounts,'cny_fen'=>$fen,'fx'=>$rate,'parser_status'=>$p['status'],'parser_provider'=>$p['provider']??null,'parser_version'=>$p['parser_version']??null,'row_count'=>count($p['rows']??[]),'periods'=>$p['periods']??null,'fourpx_native'=>$d['fourpx_native']??null,'reference'=>$d['reference'],'settlement_month'=>$month,'shipment_bridge'=>$bridge['complete']&&$usd?'verified':'pending','reason'=>$bridge['reason']??($usd?null:'HEAD_FX_UNAVAILABLE'),'physical_bridge'=>$bridge,'head_fx'=>$usd,'original_sha256'=>$v->sha256,'charge_keys'=>$keys];
        return DB::transaction(function()use($w,$month,$d,$actor,$v,$payload,$fen,$fourpx,$customerHead,$kolHead){
            // Serialize certification of the same original across all six warehouses.
            DB::table('warehouses')->whereIn('code',config('billing_manager.codes'))->orderBy('id')->lockForUpdate()->get(['id']);
            $s=DB::table('warehouse_monthly_bills')->where('id',$v->bill_id)->lockForUpdate()->first();
            abort_unless($s&&(int)$s->warehouse_id===(int)$w->id&&(int)$s->generation===(int)$d['generation']&&(int)$s->current_version_id===(int)$v->id,409,'账单已更换。');
            $current=$this->archive->version($s,(int)$v->id);abort_unless($current->approved_at&&$current->sha256===$v->sha256,409);
            $this->archive->verify($current);
            // Do not count the same original in two months, even if archive cross-month acknowledgement was allowed.
            $dup=DB::table('warehouse_monthly_bills as b')->join('warehouse_monthly_bill_versions as v','v.id','=','b.current_version_id')->join('warehouse_bill_fee_evidence as e','e.version_id','=','v.id')->where('v.sha256',$v->sha256)->where('b.id','!=',$s->id)->whereNotNull('v.approved_at')->exists();
            abort_if($dup,409,'该原件已在另一账期核实费用，需先财务解决重复归属。');
            // Detect exact repeated charge identities even if the workbook bytes changed.
            $latest=DB::table('warehouse_bill_fee_evidence')->selectRaw('MAX(id) as id')->groupBy('version_id');
            if($payload['charge_keys']!==[]){
                $currentOthers=DB::table('warehouse_monthly_bills as b')->join('warehouse_monthly_bill_versions as v','v.id','=','b.current_version_id')->join('warehouse_bill_fee_evidence as e','e.version_id','=','v.id')->where('b.id','!=',$s->id)->whereNotNull('v.approved_at')->whereIn('e.id',$latest)->select('e.payload')->cursor();
                $seen=array_fill_keys($payload['charge_keys'],true);
                foreach($currentOthers as $other){
                    $old=json_decode($other->payload,true,512,JSON_THROW_ON_ERROR);
                    foreach($old['charge_keys']??[] as $key)abort_if(isset($seen[$key]),409,'Repeated charge identity in another current bill; reconcile before verifying.');
                }
            }
            $last=DB::table('warehouse_bill_fee_evidence')->where('version_id',$v->id)->orderByDesc('revision')->first();
            abort_unless((int)($last->revision??0)===(int)$d['expected_revision'],409,'费用证据已更新，请刷新。');
            $revision=(int)($last->revision??0)+1;abort_if($revision>30,422,'费用核实修订上限。');
            $id=DB::table('warehouse_bill_fee_evidence')->insertGetId(['version_id'=>$v->id,'revision'=>$revision,'sha256'=>$v->sha256,'currency'=>$v->currency,'customer_fen'=>$fen['customer'],'kol_fen'=>$fen['kol'],'independent_fen'=>array_sum(array_intersect_key($fen,array_flip(['storage','inbound','sea','air','other']))),'customer_head_fen'=>$customerHead,'kol_head_fen'=>$kolHead,'fourpx_fen'=>$fourpx,'summary'=>json_encode(array_intersect_key($payload,array_flip(['native','cny_fen','fx','shipment_bridge','reason','head_fx']))+['customer_units'=>$payload['physical_bridge']['customer_units'],'kol_units'=>$payload['physical_bridge']['kol_units']],JSON_THROW_ON_ERROR),'payload'=>json_encode($payload,JSON_THROW_ON_ERROR),'verified_by'=>$actor->getAuthIdentifier(),'created_at'=>now()]);
            $this->audit->record(AuditActor::user($actor,AuditSource::Web),'billing.fees.verified','warehouse_monthly_bill',$s->id,['evidence_id'=>$last?->id],['evidence_id'=>$id,'version_id'=>$v->id,'revision'=>$revision,'sha256'=>$v->sha256]);
            return ['id'=>$id,'revision'=>$revision,'version_id'=>$v->id,'customer_fen'=>$fen['customer'],'kol_fen'=>$fen['kol'],'head_pending'=>$customerHead===null];
        },3);
    }
}
