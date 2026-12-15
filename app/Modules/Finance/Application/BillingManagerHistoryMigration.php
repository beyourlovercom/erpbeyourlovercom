<?php

namespace App\Modules\Finance\Application;

use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Inventory\Infrastructure\WarehouseCost\WarehouseBillImportService;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/** Historical originals only. Never invoke legacy apply, reconciliation or financial posting. */
final class BillingManagerHistoryMigration
{
    public function __construct(private readonly WarehouseBillImportService $reader, private readonly BillingOriginalValidator $validator, private readonly BillingManagerArchive $archive) {}

    private function originals(): array
    {
        $paths=[];
        foreach(['warehouse-bill-originals','warehouse-billing-comparison'] as $directory){
            $root=storage_path('app/private/'.$directory);
            if(!is_dir($root)||is_link($root))continue;
            foreach(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root,\FilesystemIterator::SKIP_DOTS)) as $file){
                if(!$file->isFile()||$file->isLink()||strtolower($file->getExtension())!=='xlsx'||$file->getSize()>16*1024*1024)continue;
                $hash=hash_file('sha256',$file->getPathname());
                if($hash)$paths[$hash][]=$file->getPathname();
            }
        }
        foreach($paths as &$copies)sort($copies,SORT_STRING);
        return $paths;
    }

    private function month(array $preview):?string
    {
        if(preg_match('/^settlement:.*:(20\d{2}-(?:0[1-9]|1[0-2]))$/D',(string)$preview['invoice_number'],$m))return $m[1];
        $period=$preview['periods']['shipping']??null;
        if(!$period)return null;
        $first=substr($period['start'],0,7);$last=substr($period['end'],0,7);
        // A suggestion, never a settlement decision. The reviewed manifest is mandatory.
        return $first===$last?$first:null;
    }

    public function plan():array
    {
        $files=$this->originals();$result=[];
        foreach(DB::table('warehouse_bill_import_batches')->orderBy('id')->get() as $batch){
            $w=Warehouse::find($batch->warehouse_id);
            $row=['batch_id'=>(int)$batch->id,'warehouse_id'=>(int)$batch->warehouse_id,'warehouse'=>$w?->code,'provider'=>$batch->provider,'sha256'=>$batch->source_checksum,'filename'=>$batch->original_filename,'invoice'=>$batch->invoice_number,'currency'=>$batch->currency,'legacy_total'=>bcadd((string)$batch->invoice_total,'0',4),'legacy_rows'=>(int)$batch->total_rows,'suggested_month'=>null,'state'=>'ORIGINAL_MISSING'];
            $copies=$files[$batch->source_checksum]??[];$row['copies']=count($copies);
            if(!$w||!in_array($w->code,config('billing_manager.codes'),true)||$batch->status!=='applied'){$row['state']='LEGACY_SCOPE_UNVERIFIED';$result[]=$row;continue;}
            if(!$copies){$result[]=$row;continue;}
            try{
                $file=new UploadedFile($copies[0],$batch->original_filename,'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',null,true);
                $meta=$this->validator->inspect($file);
                $p=$this->reader->preview($copies[0],$w,$batch->provider);
                $sum='0';foreach($p['rows'] as $r)$sum=bcadd($sum,(string)$r['charge_amount'],4);
                $row+=['parsed_total'=>bcadd((string)$p['invoice_total'],'0',4),'row_total'=>$sum,'summary_delta'=>bcsub((string)$p['invoice_total'],$sum,4),'parsed_rows'=>(int)$p['counts']['total'],'periods'=>$p['periods'],'parser'=>$p['parser_version'],'legacy_plan_checksum'=>$batch->plan_checksum,'reparsed_plan_checksum'=>$p['plan_checksum']];
                $old=DB::table('warehouse_bill_import_rows')->where('batch_id',$batch->id)->orderBy('row_hash')->pluck('row_hash')->all();
                $new=array_column($p['rows'],'row_hash');sort($new,SORT_STRING);
                $row['row_hashes_match']=$old===$new;
                $row['plan_hash_matches']=$p['plan_checksum']===$batch->plan_checksum;
                $row['suggested_month']=$this->month($p);
                $row['state']='REVIEW_REQUIRED';
                if(!$row['row_hashes_match']||!$row['plan_hash_matches']||$meta['sha256']!==$batch->source_checksum||$p['currency']!==$batch->currency||$p['invoice_number']!==$batch->invoice_number||bccomp((string)$p['invoice_total'],(string)$batch->invoice_total,4)!==0||(int)$p['counts']['total']!==(int)$batch->total_rows)$row['state']='LEGACY_RECONCILIATION_DIFFERENCE';
                elseif(!$row['suggested_month'])$row['state']='SETTLEMENT_MONTH_UNRESOLVED';
                elseif($w->code==='FACTORY')$row['state']='DOMESTIC_MAPPING_REVIEW';
                // Existing matching bytes are evidence, not permission to restore or replace.
                $existing=DB::table('warehouse_monthly_bill_versions as v')->join('warehouse_monthly_bills as b','b.id','=','v.bill_id')->where('v.sha256',$batch->source_checksum)->get(['v.id','b.warehouse_id','b.settlement_month','b.current_version_id']);
                if($existing->isNotEmpty()&&in_array($row['state'],['REVIEW_REQUIRED','DOMESTIC_MAPPING_REVIEW'],true)){
                    $row['existing_versions']=$existing->map(fn($v)=>['id'=>(int)$v->id,'warehouse_id'=>(int)$v->warehouse_id,'month'=>substr($v->settlement_month,0,7),'current'=>(int)$v->id===(int)$v->current_version_id])->all();
                    $row['state']='ORIGINAL_ALREADY_ARCHIVED';
                }
            }catch(\Throwable $e){$row['state']='ORIGINAL_REVIEW_BLOCKED';$row['error_class']=get_class($e);}
            $result[]=$row;
        }
        return $result;
    }

    /** Explicitly reviewed rows only, one immutable original per vacant slot. */
    public function archiveApproved(array $decisions,Authenticatable $actor):array
    {
        abort_unless(config('billing_manager.enabled')&&$actor->is_active&&$actor->can('billing.review')&&$actor->can('accounting.view')&&$actor->can('analysis.view'),403);
        $plan=collect($this->plan())->keyBy('batch_id');$files=$this->originals();$slots=[];$selected=[];
        foreach($decisions as $d){
            abort_unless(is_array($d)&&isset($d['batch_id'],$d['sha256'],$d['month'],$d['reason'])&&is_int($d['batch_id'])&&is_string($d['sha256'])&&is_string($d['month'])&&is_string($d['reason'])&&mb_strlen(trim($d['reason']))>=8&&mb_strlen($d['reason'])<=500,422,'Invalid reviewed decision.');
            $r=$plan->get($d['batch_id']);
            abort_unless($r&&$r['sha256']===$d['sha256']&&$r['suggested_month']===$d['month'],409,'Historical decision no longer matches evidence.');
            $slot=$r['warehouse_id'].':'.$d['month'];
            abort_if(isset($slots[$slot]),409,'Multiple source documents for one slot require separate finance consolidation.');
            $slots[$slot]=true;
            $sameSlot=$plan->filter(fn($other)=>$other['batch_id']!==$r['batch_id']&&$other['warehouse_id']===$r['warehouse_id']&&$other['suggested_month']===$d['month']&&$other['sha256']!==$r['sha256']);
            abort_if($sameSlot->isNotEmpty(),409,'Another historical source occupies the suggested month; finance must consolidate before archive.');
            if($r['state']==='ORIGINAL_ALREADY_ARCHIVED'){
                $matching=collect($r['existing_versions'])->first(fn($v)=>$v['warehouse_id']===$r['warehouse_id']&&$v['month']===$d['month']);
                abort_unless($matching,409,'Original is archived in another slot.');
                $slotRecord=$this->archive->slot($r['warehouse_id'],$d['month']);
                $this->archive->verify($this->archive->version($slotRecord,$matching['id']));
                $selected[]=['status'=>'unchanged','row'=>$r,'decision'=>$d];continue;
            }
            abort_unless(in_array($r['state'],['REVIEW_REQUIRED','DOMESTIC_MAPPING_REVIEW'],true),409,'Historical original is not eligible.');
            abort_if($this->archive->slot($r['warehouse_id'],$d['month'])?->current_version_id,409,'Existing monthly record must never be replaced by migration.');
            $selected[]=['status'=>'archive','row'=>$r,'decision'=>$d];
        }
        $out=[];
        foreach($selected as $x){
            $r=$x['row'];$d=$x['decision'];
            if($x['status']==='unchanged'){$out[]=['batch_id'=>$r['batch_id'],'state'=>'UNCHANGED'];continue;}
            $path=$files[$r['sha256']][0]??null;
            abort_unless($path&&hash_file('sha256',$path)===$r['sha256'],409,'Original changed since review.');
            $file=new UploadedFile($path,$r['filename'],'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',null,true);
            $w=Warehouse::findOrFail($r['warehouse_id']);
            $id=(string)Uuid::uuid5(Uuid::NAMESPACE_URL,'byl:legacy-bill:'.$r['batch_id'].':'.$r['sha256'].':'.$d['month']);
            $v=$this->archive->upload($w,$d['month'],$file,['generation'=>0,'request_id'=>$id,'currency'=>$r['currency'],'declared_amount'=>$r['legacy_total'],'expected_sha256'=>$r['sha256'],'legacy_batch_id'=>$r['batch_id'],'legacy_reason'=>$d['reason']],$actor);
            $out[]=['batch_id'=>$r['batch_id'],'state'=>'ARCHIVED_PENDING','version_id'=>$v['id']];
        }
        return $out;
    }
}
