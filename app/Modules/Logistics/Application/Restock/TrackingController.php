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
        return Inertia::render('SCM/Restock',['importedBatches'=>$imports->records(),'canImport'=>Gate::allows('logistics.operate')]);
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
}
