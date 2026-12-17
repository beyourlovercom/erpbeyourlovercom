<?php
namespace App\Modules\Finance\Experience\Controllers;

use App\Modules\Audit\Application\{AuditActor,AuditService,AuditSource};
use App\Modules\Finance\Application\{BillingManagerArchive,BillingManagerScope};
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Storage};
use Inertia\Inertia;

final class BillingManagerController
{
    public function __construct(private readonly BillingManagerArchive $archive,private readonly BillingManagerScope $scope,private readonly AuditService $audit){}
    private function gate(Request $r):void {abort_unless(config('billing_manager.enabled'),404);abort_unless($this->scope->codes($r->user())!==[],403);}
    private function month(string $month):string {abort_unless(preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/D',$month),404);return $month;}
    private function metadata(object $v):array {return ['id'=>$v->id,'version_no'=>$v->version_no,'original_name'=>$v->original_name,'sha256'=>$v->sha256,'size_bytes'=>$v->size_bytes,'currency'=>$v->currency,'declared_amount'=>$v->declared_amount,'uploaded_by'=>$v->uploaded_by,'created_at'=>$v->created_at,'approved_at'=>$v->approved_at,'approved_by'=>$v->approved_by,'restore_reason'=>$v->restore_reason,'cross_month_ack'=>(bool)$v->cross_month_ack];}
    public function index(Request $r)
    {
        $this->gate($r);
        $month=$this->month((string)$r->query('month',now('Asia/Shanghai')->format('Y-m')));$year=substr($month,0,4);
        $codes=$this->scope->codes($r->user());
        $warehouses=Warehouse::query()->whereIn('code',$codes)->get(['id','code','name'])->keyBy('code');
        $slots=DB::table('warehouse_monthly_bills as b')->join('warehouse_monthly_bill_versions as v',function($j){$j->on('v.id','=','b.current_version_id')->on('v.bill_id','=','b.id');})->whereIn('b.warehouse_id',$warehouses->pluck('id'))->whereBetween('b.settlement_month',[$year.'-01-01',$year.'-12-01'])->get(['b.warehouse_id','b.settlement_month','b.generation','v.id','v.version_no','v.approved_at','v.original_name','v.currency','v.declared_amount','v.created_at']);
        $rows=[];
        foreach($codes as $code){
            if(!$w=$warehouses->get($code))continue;
            $original=$this->scope->canOriginal($r->user(),$code);$upload=$this->scope->canUpload($r->user(),$code);
            $cells=[];
            for($i=1;$i<=12;$i++){
                $m=sprintf('%s-%02d',$year,$i);$s=$slots->first(fn($s)=>(int)$s->warehouse_id===(int)$w->id&&substr($s->settlement_month,0,7)===$m);
                $cell=['month'=>$m,'state'=>!$s?'empty':($s->approved_at?'approved':'pending'),'generation'=>$s?->generation??0];
                if($s&&$original)$cell+=['version_id'=>$s->id,'version_no'=>$s->version_no,'original_name'=>$s->original_name,'currency'=>$s->currency,'declared_amount'=>$s->declared_amount,'created_at'=>$s->created_at];
                $cells[]=$cell;
            }
            $rows[]=['id'=>$w->id,'code'=>$code,'name'=>$w->name,'canUpload'=>$upload,'canOriginal'=>$original,'cells'=>$cells];
        }
        return Inertia::render('Finance/BillingManager',['month'=>$month,'warehouses'=>$rows,'canViewRates'=>$r->user()->can('logistics.view'),'canReview'=>$this->scope->canReview($r->user()),'canFinance'=>$r->user()->can('analysis.view')&&$r->user()->can('accounting.view'),'canTrends'=>config('billing_manager.finance_enabled')&&$r->user()->can('billing.review')&&$r->user()->can('analysis.view')&&$r->user()->can('accounting.view')]);
    }
    public function detail(Request $r,int $warehouse,string $month)
    {
        $this->gate($r);$month=$this->month($month);$w=$this->scope->warehouse($r->user(),$warehouse,'original');
        $s=$this->archive->slot($w->id,$month);$v=$s&&$s->current_version_id?$this->archive->version($s,(int)$s->current_version_id):null;
        $history=$s?DB::table('warehouse_monthly_bill_versions')->where('bill_id',$s->id)->orderByDesc('version_no')->get()->map(fn($x)=>$this->metadata($x)):collect();
        return Inertia::render('Finance/BillingManagerReview',['warehouse'=>['id'=>$w->id,'name'=>$w->name,'code'=>$w->code],'month'=>$month,'generation'=>$s?->generation??0,'current'=>$v?$this->metadata($v):null,'history'=>$history,'canReview'=>$this->scope->canReview($r->user()),'canUpload'=>$this->scope->canUpload($r->user(),$w->code),'canVerifyFees'=>in_array($w->code,$this->scope->financeCodes($r->user()),true)&&config('billing_manager.finance_enabled')&&$r->user()->can('billing.review')&&$r->user()->can('analysis.view')&&$r->user()->can('accounting.view')]);
    }
    public function upload(Request $r,int $warehouse,string $month)
    {
        $this->gate($r);$month=$this->month($month);$w=$this->scope->warehouse($r->user(),$warehouse,'upload');
        $data=$r->validate(['bill'=>'required|file|max:16384','generation'=>'required|integer|min:0','request_id'=>'required|uuid','currency'=>'required|in:CNY,USD,EUR,CAD,GBP,JPY,AUD','declared_amount'=>['nullable','regex:/^-?\d{1,14}(?:\.\d{1,4})?$/D'],'ack_cross_month'=>'nullable|boolean','restore_reason'=>'nullable|string|max:500']);
        return response()->json($this->archive->upload($w,$month,$r->file('bill'),$data,$r->user(),manualArchive:true));
    }
    public function approve(Request $r,int $warehouse,string $month)
    {
        $this->gate($r);$month=$this->month($month);$w=$this->scope->warehouse($r->user(),$warehouse,'review');
        $d=$r->validate(['version_id'=>'required|integer|min:1','generation'=>'required|integer|min:1']);
        $this->archive->approve($w,$month,(int)$d['version_id'],(int)$d['generation'],$r->user());
        return response()->json(['approved'=>true]);
    }
    public function download(Request $r,int $warehouse,string $month,int $version)
    {
        $this->gate($r);$month=$this->month($month);$w=$this->scope->warehouse($r->user(),$warehouse,'original');
        $slot=$this->archive->slot($w->id,$month);abort_unless($slot,404);
        $v=$this->archive->version($slot,$version);$this->archive->verify($v);
        $this->audit->record(AuditActor::user($r->user(),AuditSource::Web),'billing.version.downloaded','warehouse_monthly_bill',$slot->id,null,['version_id'=>$v->id]);
        return Storage::disk('billing_originals')->download($v->storage_path,$v->original_name,['Content-Type'=>'application/octet-stream','X-Content-Type-Options'=>'nosniff','Cache-Control'=>'private, no-store']);
    }
}
