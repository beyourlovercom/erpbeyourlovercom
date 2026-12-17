<?php
namespace App\Modules\Finance\Experience\Controllers;

use App\Modules\Finance\Application\{BillingManagerArchive,BillingManagerFeeEvidence,BillingManagerFeePreview,BillingManagerScope,BillingManagerTrends,BillingManagerShipmentBridge,HistoricalBillManagementObservation};
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use Illuminate\Http\Request;
use Inertia\Inertia;

final class BillingManagerFinanceController
{
    public function __construct(private readonly BillingManagerArchive $archive,private readonly BillingManagerScope $scope,private readonly BillingManagerFeePreview $preview,private readonly BillingManagerFeeEvidence $evidence,private readonly BillingManagerTrends $trends,private readonly BillingManagerShipmentBridge $bridge){}
    private function gate(Request $r):void
    {
        abort_unless(config('billing_manager.enabled')&&config('billing_manager.finance_enabled'),404);
        abort_unless($r->user()->is_active&&$r->user()->can('billing.review')&&$r->user()->can('accounting.view')&&$r->user()->can('analysis.view'),403);
    }
    private function month(string $month):string{abort_unless(preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/D',$month),404);return $month;}
    public function preview(Request $r,int $warehouse,string $month)
    {
        $this->gate($r);$month=$this->month($month);$w=$this->scope->warehouse($r->user(),$warehouse,'finance-review');
        $s=$this->archive->slot($w->id,$month);abort_unless($s&&$s->current_version_id,404);
        $v=$this->archive->version($s,(int)$s->current_version_id);
        try{$p=$this->preview->read($w,$v,$month);$bridge=$this->bridge->assess($w,$month,$p);}
        catch(\InvalidArgumentException $e){return response()->json(['message'=>'原件不能通过专业解析校验，请核对文件结构、合计及账期。'],422);}
        return response()->json(['preview'=>$p,'bridge'=>$bridge,'generation'=>$s->generation,'approved'=>(bool)$v->approved_at,'evidence'=>$this->evidence->current($w->id,$month)]);
    }
    public function verify(Request $r,int $warehouse,string $month)
    {
        $this->gate($r);$month=$this->month($month);$w=$this->scope->warehouse($r->user(),$warehouse,'finance-review');
        $money=['required','regex:/^-?\d{1,10}(?:\.\d{1,4})?$/D'];
        $rules=['version_id'=>'required|integer|min:1','generation'=>'required|integer|min:1','expected_revision'=>'required|integer|min:0','original_total'=>$money,'amounts'=>'required|array:customer,kol,storage,inbound,sea,air,other','reference'=>'required|string|min:8|max:2000','confirmed'=>'accepted','fourpx_native'=>['nullable','regex:/^-?\d{1,10}(?:\.\d{1,4})?$/D']];
        foreach(BillingManagerFeeEvidence::CATEGORIES as $key)$rules['amounts.'.$key]=$money;
        $d=$r->validate($rules);
        try{return response()->json($this->evidence->verify($w,$month,$d,$r->user()));}
        catch(\InvalidArgumentException $e){return response()->json(['message'=>'费用证据不能通过校验，请核对原件。'],422);}
    }
    public function syncPreview(Request $r,int $warehouse,string $month)
    {
        return $this->syncOrders($r,$warehouse,$month,false);
    }
    public function syncApply(Request $r,int $warehouse,string $month)
    {
        return $this->syncOrders($r,$warehouse,$month,true);
    }
    private function syncOrders(Request $r,int $warehouse,string $month,bool $apply)
    {
        $this->gate($r);$w=$this->scope->warehouse($r->user(),$warehouse,'finance-review');$month=$this->month($month);
        $d=$apply?$r->validate(['version_id'=>'required|integer|min:1','plan_checksum'=>'required|regex:/^[a-f0-9]{64}$/D']):[];
        try{return response()->json(app(\App\Modules\Finance\Application\BillingManagerApprovedOrderSync::class)->run($w->code,$month,$r->user(),$apply,isset($d['version_id'])?(int)$d['version_id']:null,$d['plan_checksum']??null));}
        catch(\RuntimeException $e){
            $message=match($e->getMessage()){
                'approved_bill_sync_legacy_source_pending'=>'当前原件尚未建立可核对的历史明细映射；原件审核不受影响。请先核对账单明细。',
                'approved_bill_sync_requires_current_approval'=>'请先审核当前原件。',
                'approved_bill_sync_no_exact_shipment','approved_bill_sync_no_conflict_free_shipment'=>'当前没有可明确匹配并且无费用冲突的运单，请核对未匹配明细。',
                'approved_bill_sync_explicit_plan_required','approved_bill_sync_stale_version','warehouse_bill_reconciliation_preflight_mismatch'=>'账单或运单数据已更新，请重新读取同步预览。',
                default=>'同步未完成，原有账单及费用记录保持不变，请核对当前原件及匹配证据。',
            };
            return response()->json(['message'=>$message],409);
        }
    }
    private function selection(Request $r):array
    {
        $this->gate($r);
        $d=$r->validate(['warehouse'=>'nullable|integer|min:1','year'=>'nullable|integer|between:2001,2099','mode'=>'nullable|in:actual,customer,assessment']);
        $warehouses=Warehouse::query()->whereIn('code',$this->scope->financeCodes($r->user()))->get(['id','code','name'])->sortBy(fn($w)=>array_search($w->code,config('billing_manager.codes'),true))->values();
        abort_if($warehouses->isEmpty(),404);
        $id=(int)($d['warehouse']??$warehouses->first()->id);
        $w=$this->scope->warehouse($r->user(),$id,'finance-review');
        return [$warehouses,$w,(int)($d['year']??now('Asia/Shanghai')->year),$d['mode']??'actual'];
    }
    public function index(Request $r, HistoricalBillManagementObservation $observation)
    {
        [$warehouses,$w,$year,$mode]=$this->selection($r);
        return Inertia::render('Finance/BillingManagerTrends',['warehouses'=>$warehouses,'warehouse'=>$w->only(['id','code','name']),'report'=>$this->trends->year($w->id,$year,$mode),'historicalObservation'=>$observation->year($w,$year)]);
    }
    public function refreshDomestic(Request $r)
    {
        $this->gate($r);
        $d=$r->validate(['year'=>'required|integer|between:2001,2099']);
        $w=Warehouse::query()->where('code','FACTORY')->sole();
        $this->scope->warehouse($r->user(),$w->id,'finance-review');
        $rows=app(\App\Modules\Finance\Application\DomesticBillClassificationSnapshot::class)->refresh($w,(int)$d['year'],$r->user(),true);
        return response()->json(['months'=>count($rows)]);
    }
    public function export(Request $r)
    {
        [, $w,$year,$mode]=$this->selection($r);
        $report=$this->trends->year($w->id,$year,$mode);
        // All exported text is controlled enum/date/numeric metadata, no arbitrary spreadsheet formulas.
        return response()->streamDownload(function()use($report,$w){
            $out=fopen('php://output','wb');fwrite($out,"\xEF\xBB\xBF");
            fputcsv($out,['warehouse','month','mode','state','currency','version','evidence_revision','customer_cny','kol_cny','customer_standard_head_cny','kol_standard_head_cny','independent_cny','selected_fee_cny','change_cny','change_percent','net_website_sales_cny','ratio_percent','change_pp','sales_snapshot_id','observed_at','declared_native','latest_sync_native','latest_sync_remaining_native','ratio_reason','domestic_observed_total_cny','domestic_customer_classified_cny','domestic_kol_classified_cny','domestic_unassigned_cny','domestic_independent_cny','domestic_fourpx_observed_cny','domestic_source_coded_customer_cny','domestic_source_coded_kol_cny','domestic_observed_customer_ratio','domestic_observed_at']);
            $money=fn($n)=>$n===null?'':bcdiv((string)$n,'100',2);
            foreach($report['rows'] as $r)fputcsv($out,[$w->code,$r['month'],$report['mode'],$r['state'],$r['currency']??'', $r['version_no']??'', $r['revision']??'', $money($r['customer_fen']),$money($r['kol_fen']),$money($r['head_fen']),$money($r['kol_head_fen']??null),$money($r['independent_fen']),$money($r['fee_fen']),$money($r['delta_fen']),$r['delta_percent']??'',$money($r['sales_fen']),$r['ratio_percent']??'',$r['delta_pp']??'',$r['sales_snapshot_id']??'',$r['sales_observed_at']??'',$r['declared_amount']??'',$r['sync_receipt']['matched_native']??'',$r['sync_receipt']['remaining_native']??'',$r['ratio_reason']??'', $money($r['domestic_observation']['total_fen']??null),$money($r['domestic_observation']['customer_fen']??null),$money($r['domestic_observation']['kol_fen']??null),$money($r['domestic_observation']['unassigned_fen']??null),$money($r['domestic_observation']['independent_fen']??null),$money($r['domestic_observation']['fourpx_fen']??null),$money($r['domestic_observation']['source_customer_fen']??null),$money($r['domestic_observation']['source_kol_fen']??null),$r['domestic_observation']['observed_customer_ratio']??'',$r['domestic_observation']['observed_at']??'']);
            fclose($out);
        },'warehouse-trends-'.$w->code.'-'.$year.'-'.$mode.'.csv',['Content-Type'=>'text/csv; charset=UTF-8','Cache-Control'=>'private, no-store']);
    }
}
