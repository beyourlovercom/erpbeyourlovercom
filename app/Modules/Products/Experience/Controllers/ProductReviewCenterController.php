<?php
namespace App\Modules\Products\Experience\Controllers;
use App\Modules\Products\Application\ProductReviewCenterService;
use App\Modules\Products\Infrastructure\Models\ProductExternalReference;
use App\Modules\Products\Infrastructure\Models\ProductReviewRecord;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;
final class ProductReviewCenterController {
    public function __construct(private readonly ProductReviewCenterService $service) {}
    public function index(Request $request): Response {
        $data=$request->validate(['product_id'=>['nullable','integer','exists:products,id'],'status'=>['nullable','in:pending,verified_source,rejected,conflict,deleted,delete_unknown']]);
        $rows=ProductReviewRecord::query()->with('product:id,sku,name')
            ->when($data['product_id']??null,fn($q,$id)=>$q->where('product_id',$id))
            ->when(($data['status']??null)==='deleted',fn($q)=>$q->where('deletion_status','deleted'),fn($q)=>$q->when(($data['status']??null)==='delete_unknown',fn($q)=>$q->where('deletion_status','unknown'),fn($q)=>$q->whereIn('deletion_status',['active','unknown'])->when($data['status']??null,fn($q,$status)=>$q->where('audit_status',$status))))
            ->orderByDesc('reviewed_at')->orderByDesc('id')->paginate(25)->withQueryString();
        $products=ProductExternalReference::query()->where(['provider'=>'woocommerce','connection_key'=>(string)config('services.woocommerce.connection_key','beyourlover.com'),'reference_type'=>'product'])->with('product:id,sku,name')->get()->pluck('product')->filter()->unique('id')->sortBy('sku')->values();
        return Inertia::render('Products/ReviewCenter',['reviews'=>$rows,'products'=>$products,'filters'=>$data,'routeBase'=>$request->is('marketing/*')?'/marketing/reviews':'/products/review-center','canPull'=>$request->user()->can('sync.operate'),'canLinkOrder'=>$request->user()->can('orders.view'),'publicationJobs'=>\App\Modules\Products\Infrastructure\Models\ProductReviewPublication::query()->with('review:id,product_id,reviewer_alias,remote_review_id')->whereHas('review',fn($q)=>$q->when($data['product_id']??null,fn($q,$id)=>$q->where('product_id',$id)))->orderBy('scheduled_at')->limit(50)->get(),'canDeleteRemote'=>$request->user()->can('sync.operate') && (bool)config('services.woocommerce.review_delete_enabled',false),'canSyncEvidence'=>$request->user()->can('sync.operate') && (bool)config('services.woocommerce.review_evidence_write', false)]);
    }
    public function productReviews(Request $request, int $productId): \Illuminate\Http\JsonResponse {
        abort_unless($request->user()->can('products.operate') || $request->user()->can('marketing.operate'),403);
        abort_unless(\App\Modules\Products\Infrastructure\Models\Product::find($productId),404);
        return response()->json(ProductReviewRecord::query()->where('product_id',$productId)->where('deletion_status','!=','deleted')->orderByDesc('reviewed_at')->orderByDesc('id')->paginate(20));
    }
    public function pull(Request $request): RedirectResponse {
        $data=$request->validate(['product_id'=>['required','integer','exists:products,id'],'page'=>['required','integer','min:1','max:500']]);
        $result=$this->service->pull((int)$data['product_id'],(int)$data['page'],$request->user());
        return back()->with('success','读取完成：新增 '.$result['created'].'，已存在 '.$result['unchanged'].'，冲突 '.$result['conflict'].'，无效 '.$result['invalid'].'。未修改官网。');
    }
    public function draft(Request $request): RedirectResponse {
        $data=$request->validate(['product_id'=>['required','integer','exists:products,id'],'source_reference'=>['required','string','max:500'],'source_system'=>['sometimes','required','regex:/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,63}$/D'],'source_account'=>['sometimes','required','string','max:150'],'review_timezone'=>['sometimes','required','timezone'],'reviewer_name'=>['nullable','string','max:150'],'reviewer_email'=>['nullable','email','max:254'],'original_content'=>['required','string','max:30000'],'rating'=>['required','integer','between:1,5'],'reviewed_at'=>['required','date','before_or_equal:now'],'republish_consent'=>['nullable','boolean']]);
        $this->service->draft($data,$request->user());
        return back()->with('success','已保存来源草稿，尚未修改官网。');
    }
    public function template(): \Symfony\Component\HttpFoundation\StreamedResponse {
        return response()->streamDownload(function(){ $f=fopen('php://output','w'); fwrite($f,"\xEF\xBB\xBF"); fputcsv($f,\App\Modules\Products\Application\ProductReviewImportTemplate::HEADER,',',chr(34),''); fclose($f); },'BYL-review-import-template-V2.3.1.csv',['Content-Type'=>'text/csv; charset=UTF-8']);
    }
    public function importDrafts(Request $request): RedirectResponse {
        $request->validate(['csv'=>['required','file','max:2048'],'confirmed'=>['required','accepted']]);
        $file=fopen($request->file('csv')->getRealPath(),'rb');
        if (!$file) throw \Illuminate\Validation\ValidationException::withMessages(['csv'=>'无法读取文件']);
        try {
            $header=fgetcsv($file,0,',','"','');
            $template=app(\App\Modules\Products\Application\ProductReviewImportTemplate::class);
            if(is_array($header)&&isset($header[0]))$header[0]=preg_replace('/^\xEF\xBB\xBF/','',$header[0]);
            if(!in_array($header,[$template::HEADER,$template::V23_HEADER,$template::BASE,$template::LEGACY],true))throw \Illuminate\Validation\ValidationException::withMessages(['csv'=>'请使用官网下载的评价模板 CSV']);
            $required=$header;$legacy=$header===$template::LEGACY;
            $rows=[];$line=1;
            while(($row=fgetcsv($file,0,',','"',''))!==false){
                $line++;
                if($row===[null])continue;
                if(count($rows)>=200||count($row)!==count($required))throw \Illuminate\Validation\ValidationException::withMessages(['csv'=>'第 '.$line.' 行列数或批量上限异常']);
                $rows[]=$template->normalize(array_combine($required,$row),$line,$legacy);
            }
            if(!$rows)throw \Illuminate\Validation\ValidationException::withMessages(['csv'=>'CSV 无资料']);
        } finally {fclose($file);}
        \Illuminate\Support\Facades\DB::transaction(function() use($rows,$request){foreach($rows as $r)$this->service->draft($r,$request->user());});
        return back()->with('success','已处理 '.count($rows).' 条来源草稿（重复来源不重复建档）；全部待人工审核，未发布。');
    }
    public function plan(Request $request): RedirectResponse {
        $data=$request->validate(['product_id'=>['nullable','integer','exists:products,id']]);
        $ids=isset($data['product_id'])?[(int)$data['product_id']]:ProductReviewRecord::query()->where('source_type','manual_source')->where('deletion_status','active')->where('audit_status','verified_source')->where('republish_consent',true)->whereNull('remote_review_id')->distinct()->pluck('product_id')->all();
        $count=0;
        foreach($ids as $id) $count+=count(app(\App\Modules\Products\Application\ProductReviewPublicationPlanner::class)->schedule((int)$id,$request->user()));
        return back()->with('success','排程已保存：'.$count.' 条；排程不等于已发布，官网提交由独立开关控制。');
    }
    public function destroy(Request $request,ProductReviewRecord $record): RedirectResponse {
        $data=$request->validate(['reason'=>['required','in:duplicate,spam,privacy_request,wrong_product,source_invalid,policy_violation'],'note'=>['required','string','min:10','max:2000'],'confirmed'=>['required','accepted']]);
        $ok=$this->service->deleteReview($record,$data['reason'],$data['note'],$request->user());
        return $ok?back()->with('success','评价已归档，已发布评价已核实移入官网回收站。'):back()->withErrors(['delete'=>'官网回执未确认，ERP保留记录与删除待核状态；请勿重复删除。']);
    }
    public function restore(Request $request,ProductReviewRecord $record): RedirectResponse {
        $data=$request->validate(['note'=>['required','string','min:10','max:2000'],'confirmed'=>['required','accepted']]);
        $ok=$this->service->restoreReview($record,$data['note'],$request->user());
        return $ok?back()->with('success','原官网评价状态已核实恢复，原文、评分及 ID 保持不变。'):back()->withErrors(['restore'=>'官网恢复回执未确认，禁止重复提交；后台仅查询原回执。']);
    }
    public function syncEvidence(Request $request, ProductReviewRecord $record): RedirectResponse {
        $request->validate(['confirmed'=>['required','accepted']]);
        $this->service->syncExistingEvidence($record,$request->user());
        return back()->with('success','现有官网评价证据已增量同步；正文、评分和发布状态未改变。');
    }
    public function review(Request $request, ProductReviewRecord $record): RedirectResponse {
        $data=$request->validate(['decision'=>['required','in:verified_source,rejected,pending'],'note'=>['required','string','min:10','max:2000'],'order_id'=>['nullable','integer','exists:orders,id']]);
        $this->service->review($record,$data['decision'],$data['note'],isset($data['order_id'])?(int)$data['order_id']:null,$request->user());
        return back()->with('success','已保存审核证据，官网原文与状态未修改。');
    }
}
