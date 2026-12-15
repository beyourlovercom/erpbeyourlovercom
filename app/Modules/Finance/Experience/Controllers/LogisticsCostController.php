<?php
namespace App\Modules\Finance\Experience\Controllers;

use App\Modules\Finance\Application\{LogisticsCostControl,LogisticsCostErpReader,LogisticsCostSnapshots,LogisticsCostWebsiteReader};
use Illuminate\Http\Request;
use Inertia\Inertia;

final class LogisticsCostController
{
    public function __construct(private readonly LogisticsCostControl $cost,private readonly LogisticsCostErpReader $erp,private readonly LogisticsCostSnapshots $snapshots,private readonly LogisticsCostWebsiteReader $website){}

    private function month(Request $r):string
    {
        return $r->validate(['month'=>['nullable','regex:/^20\d{2}-(0[1-9]|1[0-2])$/D']])['month']??now('Asia/Shanghai')->format('Y-m');
    }

    private function report(string $month):array
    {
        $erp=$this->erp->month($month);$bill=$this->snapshots->latest($month,'bill');$sales=$this->snapshots->latest($month,'website');
        $b=$this->snapshots->billProjection($bill,$month);$rateFen=$this->erp->fen('1000000','USD');
        $rate=$rateFen===null?null:bcdiv((string)$rateFen,'100000000',8);
        $a=$this->cost->summarize($erp['fees'],$erp['lines'],$erp['known_sales_fen'],$rate,$erp['coverage']);
        $br=$this->cost->summarize($b['fees'],$erp['lines'],$sales['payload']['known_sales_fen']??null,$rate,['fees'=>false,'units'=>$erp['coverage']['units'],'sales'=>$sales['payload']['complete']??false]);
        // A uses shipped date, B uses invoice settlement month. Differences are deliberately not confirmed.
        return ['month'=>$month,'erp'=>$a,'bill'=>$br,'erpSalesKnown'=>$erp['known_sales_fen'],'erpSalesCount'=>$erp['sales_count'],'erpSalesMissing'=>$erp['sales_missing'],'site'=>$sales,'billVersion'=>$bill?array_diff_key($bill,['payload'=>true]):null,
            'erpRows'=>$erp['details'],'billRows'=>$b['details'],'erpIssues'=>$erp['issues'],'billIssues'=>$b['issues'],'crossMonthFen'=>$b['cross_month_fen'],'billKnownTotal'=>$b['known_total_fen'],'rate'=>$rate,'comparable'=>false];
    }

    public function index(Request $r)
    {
        return Inertia::render('Finance/LogisticsCostControl',['report'=>$this->report($this->month($r)),'uploadOnly'=>false,'canPublish'=>$r->user()->can('accounting.view'),'canUpload'=>$r->user()->can('logistics.operate')||$r->user()->can('accounting.view')]);
    }

    public function uploadPage(Request $r)
    {
        return Inertia::render('Finance/LogisticsCostControl',['report'=>['month'=>$this->month($r)],'uploadOnly'=>true,'canPublish'=>false,'canUpload'=>true]);
    }

    public function upload(Request $r)
    {
        abort_unless($r->user()->can('logistics.operate')||($r->user()->can('analysis.view')&&$r->user()->can('accounting.view')),403);
        $month=$this->month($r);$r->validate(['bill'=>'required|file|mimes:xlsx|max:16384']);
        try{return response()->json($this->snapshots->upload($month,$r->file('bill'),$r->user()->id));}
        catch(\InvalidArgumentException $e){return response()->json(['message'=>$e->getMessage()],422);}
        catch(\Throwable $e){report($e);return response()->json(['message'=>'账单读取或归档失败；原已发布账单未改变。'],422);}
    }

    public function publish(Request $r,int $id)
    {
        $this->snapshots->publish($this->month($r),$id,$r->user()->id);
        return response()->json(['published'=>true]);
    }

    public function refreshSales(Request $r)
    {
        $month=$this->month($r);
        try{$data=$this->website->month($month);$this->snapshots->sales($month,$data,$r->user()->id);return response()->json($data);}
        catch(\Throwable $e){report($e);return response()->json(['message'=>'官网读取失败，保留原快照。'],503);}
    }

    public function drafts(Request $r)
    {
        $rows=\Illuminate\Support\Facades\DB::table('logistics_cost_snapshots')->where(['month'=>$this->month($r),'source'=>'bill','state'=>'draft'])->latest('id')->get(['id','original_name','created_at','payload']);
        return response()->json($rows->map(function($row){$p=json_decode($row->payload,true,512,JSON_THROW_ON_ERROR);return ['id'=>$row->id,'name'=>$row->original_name,'date'=>$row->created_at,'sheets'=>$p['sheets'],'issues'=>$p['issues']];}));
    }
}
