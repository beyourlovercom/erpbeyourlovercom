<?php
namespace App\Modules\Finance\Application;

use App\Modules\Audit\Application\{AuditActor,AuditService,AuditSource};
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB,Storage};
use Illuminate\Support\Str;
use RuntimeException;

final class BillingManagerArchive
{
    public function __construct(private readonly BillingOriginalValidator $validator,private readonly AuditService $audit){}
    private function slots(){return DB::table('warehouse_monthly_bills');}
    private function versions(){return DB::table('warehouse_monthly_bill_versions');}
    public function slot(int $warehouse,string $month):?object{return $this->slots()->where(['warehouse_id'=>$warehouse,'settlement_month'=>$month.'-01'])->first();}
    public function version(object $slot,int $id):object
    {
        $v=$this->versions()->where(['bill_id'=>$slot->id,'id'=>$id])->first();
        abort_unless($v,404);return $v;
    }
    public function verify(object $v):void
    {
        $disk=Storage::disk('billing_originals');
        abort_unless($disk->exists($v->storage_path)&&(int)$disk->size($v->storage_path)===(int)$v->size_bytes&&hash_file('sha256',$disk->path($v->storage_path))===$v->sha256,409,'原件缺失或指纹不一致，请核对归档。');
    }
    private function replay(object $slot,array $meta,array $data,Authenticatable $actor):?object
    {
        $old=$this->versions()->where(['bill_id'=>$slot->id,'request_id'=>$data['request_id']])->first();
        if($old){
            abort_unless($old->sha256===$meta['sha256']&&$old->original_name===$meta['original_name']&&(int)$old->version_no===(int)$data['generation']+1&&($old->restore_reason??null)===($data['restore_reason']??null)&&(bool)$old->cross_month_ack===(bool)($data['ack_cross_month']??false)&&$old->currency===$data['currency']&&bccomp((string)($old->declared_amount??0),(string)($data['declared_amount']??0),4)===0&&($old->declared_amount===null)===(!isset($data['declared_amount']))&&(int)$old->uploaded_by===(int)$actor->getAuthIdentifier(),409,'请求标识已用于不同账单。');
            return $old;
        }
        return null;
    }
    public function upload(Warehouse $w,string $month,UploadedFile $file,array $data,Authenticatable $actor,bool $manualArchive=false):array
    {
        // Only the permission-checked manual upload endpoint can archive workbook references.
        // Original bytes stay private, and the fee reader validates again before opening XLSX.
        $meta=$this->validator->inspect($file, allowWorkbookReferencesForArchive: $manualArchive);
        if(isset($data['expected_sha256']))abort_unless($meta['sha256']===$data['expected_sha256'],409,'Original fingerprint changed.');
        // Unpublished bytes receive a random immutable private path. Failed DB writes
        // leave isolated orphan objects for controlled reconciliation, never delete an ambiguous commit.
        $path='originals/'.Str::uuid().'.'.$meta['format'];
        $disk=Storage::disk('billing_originals');$stream=fopen($file->getRealPath(),'rb');
        try{if(!$disk->put($path,$stream))throw new RuntimeException('原件保存失败。');}finally{fclose($stream);}
        $this->verify((object)($meta+['storage_path'=>$path]));
        try{$result=DB::transaction(function()use($w,$month,$meta,$data,$actor,$path){
            if(isset($data['legacy_batch_id'])||isset($data['staging_reason'])){
                abort_unless((int)$data['generation']===0&&$actor->can('billing.review')&&$actor->can('accounting.view')&&$actor->can('analysis.view'),403);
                Warehouse::query()->whereIn('code',config('billing_manager.codes'))->orderBy('id')->lockForUpdate()->get(['id']);
                abort_if($this->versions()->where('sha256',$meta['sha256'])->exists(),409,'Original already archived; migration cannot replace or restore.');
                abort_if($this->slot($w->id,$month)?->current_version_id,409,'Staging cannot replace an existing current version.');
            }else Warehouse::query()->whereKey($w->id)->lockForUpdate()->firstOrFail();
            $key=['warehouse_id'=>$w->id,'settlement_month'=>$month.'-01'];
            $this->slots()->insertOrIgnore($key+['generation'=>0,'created_at'=>now(),'updated_at'=>now()]);
            $slot=$this->slots()->where($key)->lockForUpdate()->first();
            abort_unless($slot,409);
            if($replay=$this->replay($slot,$meta,$data,$actor)){$this->verify($replay);return ['id'=>$replay->id,'generation'=>$slot->generation,'current'=>(int)$slot->current_version_id===(int)$replay->id,'replayed'=>true,'used'=>false];}
            abort_unless((int)$slot->generation===(int)$data['generation'],409,'账单已有更新，请刷新页面。');
            if($slot->current_version_id){
                $current=$this->version($slot,(int)$slot->current_version_id);
                if($current->sha256===$meta['sha256']){
                    abort_unless($current->currency===$data['currency']&&($current->declared_amount===null)===(!isset($data['declared_amount']))&&bccomp((string)($current->declared_amount??0),(string)($data['declared_amount']??0),4)===0,409,'相同原件的申报信息有变化，请使用更正后的原件。');
                    $this->verify($current);
                    abort(409,'当前已归档相同原件，无需重复上传。');
                }
            }
            $restore=$this->versions()->where('bill_id',$slot->id)->where('sha256',$meta['sha256'])->exists();
            abort_if($restore&&blank($data['restore_reason']??null),409,'原件曾用于本月旧版本；如需恢复，请填写理由，新版仍需审核。');
            $cross=$this->versions()->join('warehouse_monthly_bills as b','b.id','=','warehouse_monthly_bill_versions.bill_id')->where('b.warehouse_id',$w->id)->where('b.settlement_month','!=',$month.'-01')->where('sha256',$meta['sha256'])->exists();
            abort_if($cross&&!($data['ack_cross_month']??false),409,'其他月份存在相同原件，请核对后确认。');
            abort_if($slot->generation>=30,422,'本月版本上限已到，请财务核实。');
            $generation=(int)$slot->generation+1;
            $id=$this->versions()->insertGetId($meta+['bill_id'=>$slot->id,'version_no'=>$generation,'request_id'=>$data['request_id'],'storage_path'=>$path,'currency'=>$data['currency'],'declared_amount'=>$data['declared_amount']??null,'uploaded_by'=>$actor->getAuthIdentifier(),'created_at'=>now(),'restore_reason'=>$data['restore_reason']??null,'cross_month_ack'=>(bool)($data['ack_cross_month']??false)]);
            $this->slots()->where('id',$slot->id)->update(['current_version_id'=>$id,'generation'=>$generation,'updated_at'=>now()]);
            $this->audit->record(AuditActor::user($actor,(isset($data['legacy_batch_id'])||isset($data['staging_reason']))?AuditSource::InternalSystem:AuditSource::Web),'billing.version.uploaded','warehouse_monthly_bill',$slot->id,['version_id'=>$slot->current_version_id],['version_id'=>$id,'generation'=>$generation,'sha256'=>$meta['sha256'],'cross_month_ack'=>$cross,'restore_reason'=>$data['restore_reason']??null,'legacy_batch_id'=>$data['legacy_batch_id']??null,'legacy_reason'=>$data['legacy_reason']??null,'staging_reason'=>$data['staging_reason']??null]);
            return ['id'=>$id,'generation'=>$generation,'current'=>true,'replayed'=>false,'used'=>true];
        },3);}catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){
            // A deliberate business rejection occurs before commit; this UUID is unused.
            $disk->delete($path);throw $e;
        }
        if(!$result['used'])$disk->delete($path);
        unset($result['used']);return $result;
    }
    public function approve(Warehouse $w,string $month,int $version,int $generation,Authenticatable $actor):void
    {
        DB::transaction(function()use($w,$month,$version,$generation,$actor){
            $slot=$this->slots()->where(['warehouse_id'=>$w->id,'settlement_month'=>$month.'-01'])->lockForUpdate()->first();
            abort_unless($slot&&(int)$slot->generation===$generation&&(int)$slot->current_version_id===$version,409,'账单已更新，请审核当前版本。');
            $v=$this->version($slot,$version);$this->verify($v);
            if($v->approved_at)return;
            $this->versions()->where('id',$version)->whereNull('approved_at')->update(['approved_at'=>now(),'approved_by'=>$actor->getAuthIdentifier()]);
            $this->audit->record(AuditActor::user($actor,AuditSource::Web),'billing.version.approved','warehouse_monthly_bill',$slot->id,null,['version_id'=>$version,'generation'=>$generation]);
        },3);
    }
    public function current(int $warehouse,string $month):?object
    {
        $s=$this->slot($warehouse,$month);
        return $s&&$s->current_version_id?$this->version($s,(int)$s->current_version_id):null;
    }
}
