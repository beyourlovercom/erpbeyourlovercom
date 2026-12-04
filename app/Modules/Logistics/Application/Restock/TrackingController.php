<?php
namespace App\Modules\Logistics\Application\Restock;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

final class TrackingController
{
    public function index(TrackingImport $imports) {
        return Inertia::render('SCM/Restock',['importedBatches'=>$imports->records(),'canImport'=>Gate::allows('logistics.operate'),'skuOptions'=>Gate::allows('logistics.operate')?app(TrackingSkuMatcher::class)->options():[],'warehouseLiveEnabled'=>app(InboundReadSync::class)->enabled()]);
    }
    public function preview(Request $r,TrackingWorkbook $parser,TrackingImport $imports) {
        $r->validate(['file'=>'required|file|mimes:xlsx|max:2048']);
        $file=$r->file('file');$path=$file->getRealPath();
        try {
            $incoming=$parser->parse($path);$hash=hash_file('sha256',$path);$p=$imports->preview($incoming,$hash);
            $token=(string)Str::uuid();
            $r->session()->put('scm_tracking_preview',['token'=>$token,'user'=>$r->user()->id,'incoming'=>$incoming,'hash'=>$hash,'name'=>$file->getClientOriginalName(),'original'=>base64_encode(file_get_contents($path)),'revision'=>$p['revision'],'expires'=>now()->addMinutes(20)->timestamp]);
            return response()->json(['token'=>$token,...$p]);
        }catch(\Throwable $e){report($e);throw ValidationException::withMessages(['file'=>$e instanceof \RuntimeException?$e->getMessage():'无法解析该工作簿，请核对文件格式']);}
    }
    public function apply(Request $r,TrackingImport $imports) {
        $r->validate(['token'=>'required|uuid']);$p=$r->session()->get('scm_tracking_preview');
        if(!$p||$p['token']!==$r->input('token')||$p['user']!==$r->user()->id||$p['expires']<now()->timestamp)throw ValidationException::withMessages(['file'=>'预览已失效，请重新上传']);
        try{$result=$imports->apply($p['incoming'],$p['hash'],$p['name'],$p['original'],$p['user'],$p['revision']);}
        catch(\RuntimeException $e){throw ValidationException::withMessages(['file'=>$e->getMessage()]);}
        $r->session()->forget('scm_tracking_preview');
        return response()->json(['result'=>$result,'records'=>$imports->records()]);
    }

    public function confirmMilestone(Request $r,string $batch,TrackingImport $imports) {
        $v=$r->validate(['node'=>'required|string|in:demand,purchase,label,pack,pickup,depart,port,customs,delivered,received,putaway,closed','date'=>'nullable|date_format:Y-m-d|before_or_equal:today','note'=>'nullable|string|max:2000','acknowledged'=>'accepted']);
        $node=$v['node'];$note=trim($v['note']??'');$date=$v['date']??null;
        if(in_array($node,['received','putaway'],true))throw ValidationException::withMessages(['node'=>'实际收货和上架只能由仓库 OpenAPI 核验']);
        if($node==='closed')$note='人工确认：已核对本批运输 SKU 与仓库实际上架数量一致。';
        elseif($note==='')throw ValidationException::withMessages(['note'=>'请填写物流凭证或确认备注']);
        if($node==='delivered'&&!$date)throw ValidationException::withMessages(['date'=>'请填写实际到仓日期']);
        \Illuminate\Support\Facades\DB::transaction(function()use($r,$batch,$node,$note,$date,$imports){
            $row=\Illuminate\Support\Facades\DB::table('scm_tracking_batches')->where('id',$batch)->lockForUpdate()->first();
            abort_unless($row,404);
            $raw=json_decode($row->evidence,true,512,JSON_THROW_ON_ERROR);
            $record=collect($imports->records())->firstWhere('id',$batch);
            if(isset($record['manualEvents'][$node]))return;
            if($record['historicallyCompleted']||isset($record['manualEvents']['closed']))throw ValidationException::withMessages(['node'=>'该备货已完成，不再修改进度']);
            if($node==='closed'&&!$record['canClose'])throw ValidationException::withMessages(['node'=>'须确认关联入库单、全部实收及上架、逐 SKU 数量一致且无破损后才能结案']);
            if($node==='closed'){
                $proof=collect($record['warehouseEvidence'])->firstWhere('kind','provider_match');
                $note.=' 入库单：'.$proof['reference'].'；数量：'.$proof['putaway'].'；仓库核验时间：'.$proof['checkedAt'];
                $date=now()->toDateString();
            }

            if($node==='port'&&!preg_match('/海|空|铁/u',$raw['channelRaw']))throw ValidationException::withMessages(['node'=>'该运输模板没有此节点']);
            if($date&&in_array($node,['depart','port','customs','delivered','received','putaway','closed'],true)&&$date<$raw['ship'])throw ValidationException::withMessages(['date'=>'实际日期不得早于提货日期']);
            if($node==='delivered'&&$raw['arrived']&&$date!==$raw['arrived'])throw ValidationException::withMessages(['date'=>'原表已有不同到仓日期，请通过原表复核']);
            $now=now();
            \Illuminate\Support\Facades\DB::table('scm_tracking_milestones')->insertOrIgnore(['batch_id'=>$batch,'node'=>$node,'actual_on'=>$date,'confirmed_by'=>$r->user()->id,'actor'=>$r->user()->name,'note'=>$note,'created_at'=>$now,'updated_at'=>$now]);
        });
        return response()->json(['records'=>$imports->records()]);
    }

    public function confirmSku(Request $r,TrackingImport $imports,TrackingSkuMatcher $matcher) {
        $v=$r->validate(['key'=>'required|string|size:64','product_id'=>'required|integer','note'=>'required|string|max:2000','acknowledged'=>'accepted']);
        $matcher->confirm($v['key'],(int)$v['product_id'],trim($v['note']),$r->user()->id);
        return response()->json(['records'=>$imports->records()]);
    }

    public function warehouseEvidence(string $batch,TrackingImport $imports) {
        $record=collect($imports->records())->firstWhere('id',$batch);
        abort_unless($record,404);
        // This isolated Dev route has no production credentials. It returns the
        // last real read-only observation, never represents a local read as a live API call.
        return response()->json(['evidence'=>$record['warehouseEvidence'],'live'=>false,'message'=>'展示最近一次仓库 API / ERP 只读核验凭证，本次未发出新的 API 请求。']);
    }

    public function bindInbound(Request $r,string $batch,TrackingImport $imports,InboundReadSync $sync) {
        $v=$r->validate(['warehouse'=>'required|in:US-LA,US-SM,DE,US-NY','reference'=>'required|string|max:80','note'=>'required|string|max:1000','acknowledged'=>'accepted']);
        $record=collect($imports->records())->firstWhere('id',$batch);abort_unless($record,404);
        $sync->bind($record,$v['warehouse'],trim($v['reference']),trim($v['note']),$r->user()->id);
        return response()->json(['record'=>collect($imports->records())->firstWhere('id',$batch)]);
    }
    public function syncInbound(Request $r,string $batch,TrackingImport $imports,InboundReadSync $sync) {
        $record=collect($imports->records())->firstWhere('id',$batch);abort_unless($record,404);
        $id=$sync->enqueue($record,$r->user()->id);
        if(app()->environment('production'))\App\Modules\Logistics\Experience\Jobs\ProcessScmInboundRead::dispatch($id);
        return response()->json(['job'=>$id],202);
    }
    public function syncInboundState(string $batch,string $job,TrackingImport $imports,InboundReadSync $sync) {
        return response()->json([...$sync->state($job,$batch),'record'=>collect($imports->records())->firstWhere('id',$batch)]);
    }
    public function claimInbound(Request $r,InboundReadSync $sync) {
        $sync->authorizeWorker($r);
        return response()->json(['job'=>$sync->claim()]);
    }
    public function finishInbound(Request $r,InboundReadSync $sync,TrackingImport $imports,WarehouseReceiptEvidence $evidence) {
        $sync->authorizeWorker($r);
        if(strlen($r->getContent())>250000)abort(413);
        $v=$r->validate(['id'=>'required|uuid','claim'=>'required|string|size:48','ok'=>'required|boolean','row'=>'nullable|array']);
        $sync->finish($v['id'],$v['claim'],$v['row']??null,(bool)$v['ok'],$imports,$evidence);
        return response()->json(['ok'=>true]);
    }

    public function appendNote(Request $r,string $batch,TrackingImport $imports,TrackingActivity $activity) {
        $v=$r->validate(['note'=>'required|string|max:2000']);
        $note=trim($v['note']);
        if($note==='')throw ValidationException::withMessages(['note'=>'请输入运输备注']);
        \Illuminate\Support\Facades\DB::transaction(function()use($r,$batch,$note,$activity){
            abort_unless(\Illuminate\Support\Facades\DB::table('scm_tracking_batches')->where('id',$batch)->lockForUpdate()->first(),404);
            $activity->append($batch,'note',$r->user()->id,$note);
        });
        return response()->json(['record'=>collect($imports->records())->firstWhere('id',$batch)]);
    }
}
