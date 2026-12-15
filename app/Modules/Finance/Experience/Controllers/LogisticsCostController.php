<?php
namespace App\Modules\Finance\Experience\Controllers;

use App\Modules\Finance\Application\{LogisticsCostControl,LogisticsCostErpReader,LogisticsCostSnapshots,LogisticsCostWebsiteReader,LogisticsCostWarehouseBillReader,LogisticsCostChargeReconciliation};
use Illuminate\Http\Request;
use Inertia\Inertia;

final class LogisticsCostController
{
    public function __construct(private readonly LogisticsCostControl $cost,private readonly LogisticsCostErpReader $erp,private readonly LogisticsCostSnapshots $snapshots,private readonly LogisticsCostWebsiteReader $website,private readonly LogisticsCostWarehouseBillReader $warehouse,private readonly LogisticsCostChargeReconciliation $reconciliation,private readonly \App\Modules\Finance\Application\BillingManagerTrends $billingTrends){}

    private function month(Request $r):string
    {
        return $r->validate(['month'=>['nullable','regex:/^20\d{2}-(0[1-9]|1[0-2])$/D']])['month']??now('Asia/Shanghai')->format('Y-m');
    }

    private function report(string $month):array
    {
        $core=\App\Modules\Finance\Application\BillingManagerLegacyGuard::active();
        $finance=$core&&config('billing_manager.finance_enabled');
        $erp=$this->erp->month($month);$bill=$core?null:$this->snapshots->latest($month,'bill');$sales=$this->snapshots->latest($month,'website');
        $b=$this->snapshots->billProjection($bill,$month);$warehouse=$core?['fees'=>[],'details'=>[],'issues'=>[['code'=>'BILLING_MANAGER_EVIDENCE_PENDING']],'covered'=>[]]:$this->warehouse->month($month);$rateFen=$this->erp->fen('1000000','USD');
        $rate=$rateFen===null?null:bcdiv((string)$rateFen,'100000000',8);
        $a=$this->cost->summarize($erp['fees'],$erp['lines'],$erp['known_sales_fen'],$rate,$erp['coverage']);
        $billRows=[...$b['details'],...$warehouse['details']];$billIssues=[...$b['issues'],...$warehouse['issues']];
        $declaredMonth=$bill!==null&&($bill['payload']['declared_months']??[])===[$month];
        $coverage=$this->reconciliation->coverage($erp['details'],$billRows,$month,$erp['coverage']['units'],$declaredMonth,$billIssues);
        $br=$this->cost->summarize([...$b['fees'],...$warehouse['fees']],$erp['lines'],$sales['payload']['known_sales_fen']??null,$rate,['fees'=>$coverage['complete'],'units'=>$erp['coverage']['units'],'sales'=>$sales['payload']['complete']??false]);
        // Monthly differences require the same fully reconciled physical and charge cohort,
        // known amounts and both paid-cohort denominators.
        $comparable=$coverage['complete']&&!in_array(null,$this->cost->compare($a,$br),true);
        if($finance){
            $current=$this->billingTrends->company($month,$month,true)[$month];
            $br=$current['summary'];$billRows=$current['details'];$billIssues=$current['issues'];
            $warehouse['covered']=$current['covered'];$warehouse['details']=$billRows;$warehouse['issues']=$billIssues;
            $b['known_total_fen']=$current['known_total_fen'];
            $coverage=$this->reconciliation->coverage($erp['details'],$billRows,$month,$erp['coverage']['units'],$current['complete'],$billIssues);
            $comparable=$coverage['complete']&&!in_array(null,$this->cost->compare($a,$br),true);
        }
        return ['month'=>$month,'erp'=>$a,'bill'=>$br,'erpSalesKnown'=>$erp['known_sales_fen'],'erpSalesCount'=>$erp['sales_count'],'erpSalesMissing'=>$erp['sales_missing'],'dayProgress'=>now('Asia/Shanghai')->format('Y-m')===$month?['elapsed'=>now('Asia/Shanghai')->day,'days'=>now('Asia/Shanghai')->daysInMonth]:null,'site'=>$sales,'billVersion'=>$bill?array_diff_key($bill,['payload'=>true]):null,
            'erpRows'=>$erp['details'],'billRows'=>[...$b['details'],...$warehouse['details']],'warehouseCoverage'=>$warehouse['covered'],'erpIssues'=>$erp['issues'],'billIssues'=>[...$b['issues'],...$warehouse['issues']],'crossMonthFen'=>$b['cross_month_fen'],'billKnownTotal'=>$b['known_total_fen'],'rate'=>$rate,'comparable'=>$comparable,'billingManagerCore'=>$core,'billingManagerFinance'=>$finance,'billCoverage'=>$coverage,'chargeReconciliation'=>$this->reconciliation->compare($erp['details'],$billRows)];
    }

    public function index(Request $r)
    {
        $report=$this->report($this->month($r));
        if(($report['billingManagerFinance']??false)&&!($r->user()->can('billing.review')&&$r->user()->can('accounting.view'))){
            $report['billRows']=[];$report['chargeReconciliation']=['rows'=>[],'matched'=>0,'ambiguous'=>0,'conflicts'=>0];
        }
        return Inertia::render('Finance/LogisticsCostControl',['report'=>$report,'uploadOnly'=>false,'canPublish'=>!config('billing_manager.enabled')&&$r->user()->can('accounting.view'),'canUpload'=>!config('billing_manager.enabled')&&($r->user()->can('logistics.operate')||$r->user()->can('accounting.view'))]);
    }

    public function uploadPage(Request $r)
    {
        if(config('billing_manager.enabled'))return redirect('/accounting/billing-manager?month='.$this->month($r));
        return Inertia::render('Finance/LogisticsCostControl',['report'=>['month'=>$this->month($r)],'uploadOnly'=>true,'canPublish'=>false,'canUpload'=>true]);
    }

    public function upload(Request $r)
    {
        abort_if(config('billing_manager.enabled'),409,'请使用统一账单管理中心。');
        abort_unless($r->user()->can('logistics.operate')||($r->user()->can('analysis.view')&&$r->user()->can('accounting.view')),403);
        $month=$this->month($r);$r->validate(['bill'=>'required|file|mimes:xlsx|max:16384']);
        try{return response()->json($this->snapshots->upload($month,$r->file('bill'),$r->user()->id));}
        catch(\InvalidArgumentException $e){return response()->json(['message'=>$e->getMessage()],422);}
        catch(\Throwable $e){report($e);return response()->json(['message'=>'账单读取或归档失败；原已发布账单未改变。'],422);}
    }

    public function publish(Request $r,int $id)
    {
        abort_if(config('billing_manager.enabled'),409,'请使用统一账单管理中心。');
        $this->snapshots->publish($this->month($r),$id,$r->user()->id);
        return response()->json(['published'=>true]);
    }

    public function refreshSales(Request $r)
    {
        $month=$this->month($r);
        try{$data=$this->website->month($month);$this->snapshots->sales($month,$data,$r->user()->id);return response()->json($data);}
        catch(\Throwable $e){report($e);return response()->json(['message'=>'官网读取失败，保留原快照。'],503);}
    }

    public function trend(Request $r)
    {
        $month=$this->month($r);
        $source=$r->validate(['source'=>'required|in:erp,bill'])['source'];
        $start=\Carbon\CarbonImmutable::parse($month.'-01');
        $rows=[];
        if($source==='bill'&&config('billing_manager.enabled')&&config('billing_manager.finance_enabled')){
            $data=$this->billingTrends->company($start->subMonths(4)->format('Y-m'),$month);
            foreach($data as $m=>$r){$summary=$r['summary'];$rows[]=['month'=>$m,'ratio'=>$summary['ratio_percent'],'sales_fen'=>$summary['sales_fen'],'customer_fen'=>$summary['customer']['total_fen'],'known_sales_fen'=>$summary['sales_fen']];}
            return response()->json($rows);
        }
        foreach(range(4,0) as $offset){
            $m=$start->subMonths($offset)->format('Y-m');
            $report=$this->report($m);$summary=$report[$source];
            $rows[]=['month'=>$m,'ratio'=>$summary['ratio_percent'],'sales_fen'=>$summary['sales_fen'],'customer_fen'=>$summary['customer']['total_fen'],'known_sales_fen'=>$source==='erp'?$report['erpSalesKnown']:($report['site']['payload']['known_sales_fen']??null)];
        }
        return response()->json($rows);
    }

    public function drafts(Request $r)
    {
        abort_if(config('billing_manager.enabled'),409,'请使用统一账单管理中心。');
        $rows=\Illuminate\Support\Facades\DB::table('logistics_cost_snapshots')->where(['month'=>$this->month($r),'source'=>'bill','state'=>'draft'])->latest('id')->get(['id','original_name','created_at','payload']);
        return response()->json($rows->map(function($row){$p=json_decode($row->payload,true,512,JSON_THROW_ON_ERROR);return ['id'=>$row->id,'name'=>$row->original_name,'date'=>$row->created_at,'sheets'=>$p['sheets'],'issues'=>$p['issues'],'warnings'=>$p['warnings']??[]];}));
    }
}
