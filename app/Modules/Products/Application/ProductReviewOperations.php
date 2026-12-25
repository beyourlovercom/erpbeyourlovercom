<?php
namespace App\Modules\Products\Application;

use App\Modules\Products\Application\Contracts\WooCommerceReviewReader;
use App\Modules\Products\Infrastructure\Models\ProductReviewRecord;
use App\Modules\Products\Infrastructure\Models\ProductReviewOperation;
use App\Modules\Products\Infrastructure\Models\ProductReviewPublication;
use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * A durable, non-PII intent receipt shared by publish/evidence/trash/restore.
 * Remote mutations happen ONLY after the initiating transaction commits.
 * An unknown or interrupted intent is queried, never re-sent.
 */
final class ProductReviewOperations {
    public function __construct(private readonly WooCommerceReviewReader $gateway) {}
    public static function active(int $reviewId):bool {
        return ProductReviewOperation::query()->where('product_review_record_id',$reviewId)->whereIn('status',['inflight','unknown','conflict'])->exists();
    }
    private function version(ProductReviewRecord $r,?string $priorDeletion=null):string {
        return hash('sha256',json_encode([
            (int)$r->id,(int)$r->product_id,$r->connection_key,(int)$r->remote_product_id,
            $r->source_key,$r->canonical_source_key,$r->original_hash,$r->observed_hash,
            $r->audit_status,hash('sha256',(string)$r->audit_note),$r->audited_by,
            $r->audited_at?->toIso8601String(),$r->verified_order_id,$r->republish_consent,
            $priorDeletion??$r->deletion_status,
        ],JSON_THROW_ON_ERROR));
    }
    private function audit(ProductReviewOperation $op,string $event,array $facts=[]):void {
        DB::table('product_review_audit_events')->insert([
            'product_review_record_id'=>$op->product_review_record_id,'actor_id'=>$op->actor_id,
            'event'=>$event,'facts'=>json_encode(['operation_id'=>$op->id,'kind'=>$op->kind]+$facts,JSON_THROW_ON_ERROR),'created_at'=>now(),
        ]);
    }
    /** @return array{operation:ProductReviewOperation,payload:?array}|null */
    public function begin(int $reviewId,string $kind,User $actor,callable $prepare,?int $jobId=null,array $auditFacts=[]):?array {
        if(!in_array($kind,['publish','evidence','trash','restore'],true))throw new RuntimeException('Invalid operation');
        return DB::transaction(function()use($reviewId,$kind,$actor,$prepare,$jobId,$auditFacts){
            $review=ProductReviewRecord::query()->lockForUpdate()->findOrFail($reviewId);
            $job=$jobId?ProductReviewPublication::query()->lockForUpdate()->findOrFail($jobId):null;
            if($job&&(int)$job->product_review_record_id!==$reviewId)throw new RuntimeException('Publication identity changed');
            $active=ProductReviewOperation::query()->where('product_review_record_id',$reviewId)->whereIn('status',['inflight','unknown','conflict'])->lockForUpdate()->first();
            if($active){
                if($active->kind!==$kind||($jobId&&(int)$active->publication_id!==$jobId)||$active->status==='conflict')
                    throw ValidationException::withMessages(['operation'=>'已有待核对操作；禁止重复写入']);
                if($active->status==='inflight'&&$active->updated_at->gt(now()->subMinutes(5)))return null;
                // Reconcile using the original proof; no new request payload exists.
                $active->update(['status'=>'unknown']);
                return ['operation'=>$active,'payload'=>null];
            }
            if($job&&$job->status!=='planned')return null; // legacy unknown must never be replayed
            if(!$actor->is_active||!$actor->can('sync.operate')||!($actor->can('products.operate')||$actor->can('marketing.operate')))
                throw ValidationException::withMessages(['operation'=>'操作权限已失效']);
            $payload=$prepare($review);
            $version=$this->version($review);
            $payload['operation_kind']=$kind;
            $payload['review_version']=$version;
            $payload['source_key']=$review->source_key; // preserve old source key/remote id
            $payload['canonical_source_key']=$review->canonical_source_key??$review->source_key;
            $semantic=hash('sha256',json_encode($payload,JSON_THROW_ON_ERROR));
            $done=ProductReviewOperation::query()->where('product_review_record_id',$reviewId)->where('kind',$kind)->where('semantic_sha256',$semantic)->where('status','completed')->first();
            if($done)return ['operation'=>$done,'payload'=>null];
            $id=(string)Str::uuid();
            $payload['operation_id']=$id;
            $hash=hash('sha256',json_encode($payload,JSON_THROW_ON_ERROR));
            $payload['request_sha256']=$hash;
            $facts=array_intersect_key($payload,array_flip(['product_id','source_key','canonical_source_key','content_sha256','source_sha256','order_id','reason','evidence_sha256','expected_previous_status','trash_operation_id','prior_restore_operation_id','rating','reviewed_at']));
            $facts['remote_review_id']=$review->remote_review_id?(int)$review->remote_review_id:null;
            $op=ProductReviewOperation::create(['id'=>$id,'product_review_record_id'=>$reviewId,'publication_id'=>$jobId,'actor_id'=>$actor->id,'kind'=>$kind,'status'=>'inflight','review_version'=>$version,'request_sha256'=>$hash,'semantic_sha256'=>$semantic,'facts'=>$facts]);
            if($job)$job->update(['status'=>'processing']);
            $this->audit($op,'operation_started',$auditFacts);
            return ['operation'=>$op,'payload'=>$payload];
        });
    }
    public function perform(array $intent):bool {
        $op=$intent['operation'];$payload=$intent['payload'];
        if($op->status==='completed')return true;
        try {
            if(DB::transactionLevel()!==0&&!app()->environment('testing'))throw new RuntimeException('Must commit intent before provider access');
            $response=$payload===null?$this->gateway->reviewOperationReceipt($op->id):match($op->kind){
                'publish'=>$this->gateway->publishSourceReview($payload),
                'evidence'=>$this->gateway->syncReviewEvidence((int)$op->facts['remote_review_id'],$payload),
                'trash'=>$this->gateway->trashReview((int)$op->facts['remote_review_id'],$payload),
                'restore'=>$this->gateway->restoreReview((int)$op->facts['remote_review_id'],$payload),
            };
            if(isset($intent['expected_remote_id'])&&(int)($response['id']??0)!==(int)$intent['expected_remote_id'])throw new RuntimeException('Pulled remote ID differs from receipt');
            return $this->complete($op,$response);
        }catch(\Throwable){$this->unknown($op);return false;}
    }
    private function complete(ProductReviewOperation $op,array $response):bool {
        foreach(['operation_id'=>$op->id,'operation_kind'=>$op->kind,'review_version'=>$op->review_version,'request_sha256'=>$op->request_sha256] as $k=>$val)
            if(($response[$k]??null)!==$val)throw new RuntimeException('Operation receipt identity mismatch');
        $proofKeys=['product_id','source_key','canonical_source_key','content_sha256','source_sha256','order_id'];
        if(array_key_exists('expected_previous_status',$op->facts))$proofKeys=array_merge($proofKeys,['expected_previous_status','trash_operation_id','prior_restore_operation_id','rating','reviewed_at','evidence_sha256']);
        foreach(array_intersect_key($op->facts,array_flip($proofKeys)) as $k=>$val)
            if(($response[$k]??null)!==$val)throw new RuntimeException('Operation receipt proof mismatch');
        $remote=(int)($response['id']??0);
        if($remote<1||($op->facts['remote_review_id']!==null&&$remote!==(int)$op->facts['remote_review_id']))throw new RuntimeException('Remote id mismatch');
        if(($op->kind==='publish'&&($response['status']??null)!=='approved')||($op->kind==='trash'&&($response['status']??null)!=='trash')||($op->kind==='restore'&&($response['status']??null)!==($op->facts['expected_previous_status']??null))||($op->kind==='evidence'&&($response['evidence_verified']??false)!==true))throw new RuntimeException('Remote result not verified');
        $published=null;
        if($op->kind==='publish'&&isset($response['published_at'])){
            if(!is_string($response['published_at'])||!preg_match('/T.*(?:Z|[+-][0-9]{2}:[0-9]{2})$/D',$response['published_at']))throw new RuntimeException('Publication timestamp missing timezone');
            $published=Carbon::parse($response['published_at'])->utc();
            if($published->gt(now()->addMinutes(5)))throw new RuntimeException('Publication timestamp is in the future');
        }
        return DB::transaction(function()use($op,$response,$remote,$published){
            $review=ProductReviewRecord::query()->lockForUpdate()->findOrFail($op->product_review_record_id);
            $locked=ProductReviewOperation::query()->lockForUpdate()->findOrFail($op->id);
            if($locked->status==='completed')return true;
            if($locked->status==='conflict')return false;
            $priorDeletion=$locked->kind==='trash'&&$review->deletion_status==='unknown'&&$review->deletion_reason===($locked->facts['reason']??null)?'active':null;
            if($locked->kind==='restore'&&$review->deletion_status==='unknown'&&$review->remote_status==='trash')$priorDeletion='deleted';
            $receipt=['id'=>$remote,'status'=>$response['status']??null,'actual_published_at'=>$published?->toIso8601String(),'operation_id'=>$locked->id,'request_sha256'=>$locked->request_sha256]+array_intersect_key($response,array_flip(['expected_previous_status','trash_operation_id','prior_restore_operation_id','rating','reviewed_at','evidence_sha256']));
            $factConflict=(isset($locked->facts['content_sha256'])&&!hash_equals($locked->facts['content_sha256'],hash('sha256',$review->original_content)))
                ||(isset($locked->facts['rating'])&&(int)$review->rating!==$locked->facts['rating'])
                ||(isset($locked->facts['reviewed_at'])&&$review->reviewed_at?->toIso8601String()!==$locked->facts['reviewed_at']);
            if($factConflict||!hash_equals($locked->review_version,$this->version($review,$priorDeletion))||
                ($review->remote_review_id&&(int)$review->remote_review_id!==$remote)||
                ProductReviewRecord::query()->where('connection_key',$review->connection_key)->where('remote_review_id',$remote)->where('id','!=',$review->id)->exists()){
                $locked->update(['status'=>'conflict','receipt'=>$receipt]);
                if($locked->publication_id)ProductReviewPublication::query()->whereKey($locked->publication_id)->update(['status'=>'unknown','error_code'=>'OPERATION_CONFLICT']);
                if($locked->kind==='trash'&&$review->deletion_status==='active')$review->update(['deletion_status'=>'unknown','deletion_reason'=>$locked->facts['reason']]);
                if($locked->kind==='restore'&&$review->deletion_status==='deleted')$review->update(['deletion_status'=>'unknown']);
                $this->audit($locked,'operation_conflict');return false;
            }
            if($locked->kind==='publish'){
                $review->update(['remote_review_id'=>$remote,'remote_status'=>'approved','actual_published_at'=>$published,'evidence_synced_at'=>now()]);
                ProductReviewPublication::query()->whereKey($locked->publication_id)->update(['status'=>'completed','remote_review_id'=>$remote,'completed_at'=>now(),'error_code'=>null]);
            }elseif($locked->kind==='evidence'){
                $review->update(['evidence_synced_at'=>now()]);
            }elseif($locked->kind==='restore'){
                $review->update(['deletion_status'=>'active','deleted_at'=>null,'deletion_reason'=>null,'remote_status'=>$response['status']]);
            }else{
                ProductReviewPublication::query()->where('product_review_record_id',$review->id)->where('status','planned')->update(['status'=>'cancelled','error_code'=>'REVIEW_DELETED']);
                $review->update(['deletion_status'=>'deleted','deleted_at'=>now(),'deletion_reason'=>$locked->facts['reason'],'remote_status'=>'trash']);
            }
            $locked->update(['status'=>'completed','receipt'=>$receipt]);
            $this->audit($locked,'operation_completed',['remote_review_id'=>$remote,'confirmed_at'=>now()->toIso8601String()]);
            return true;
        });
    }
    private function unknown(ProductReviewOperation $op):void {
        DB::transaction(function()use($op){
            $r=ProductReviewRecord::query()->lockForUpdate()->findOrFail($op->product_review_record_id);
            $locked=ProductReviewOperation::query()->lockForUpdate()->findOrFail($op->id);
            if(in_array($locked->status,['completed','conflict'],true))return;
            $first=$locked->status!=='unknown';
            $locked->update(['status'=>'unknown']);$locked->touch();
            if($locked->publication_id)ProductReviewPublication::query()->whereKey($locked->publication_id)->update(['status'=>'unknown','error_code'=>'RECONCILE_BEFORE_RETRY']);
            if($locked->kind==='trash'&&$r->deletion_status==='active')$r->update(['deletion_status'=>'unknown','deletion_reason'=>$locked->facts['reason']]);
            if($locked->kind==='restore'&&$r->deletion_status==='deleted')$r->update(['deletion_status'=>'unknown']);
            if($first)$this->audit($locked,'operation_unknown');
        });
    }
    public function reconcilePulledReview(int $reviewId,int $remoteId):bool {
        $op=ProductReviewOperation::query()->where('product_review_record_id',$reviewId)->where('kind','publish')->where(function($q){
            $q->where('status','unknown')->orWhere(fn($q)=>$q->where('status','inflight')->where('updated_at','<=',now()->subMinutes(5)));
        })->first();
        if(!$op)return false;
        return $this->perform(['operation'=>$op,'payload'=>null,'expected_remote_id'=>$remoteId]);
    }
    public function reconcilePending(int $limit=50,?string $kind=null):int {
        $ops=ProductReviewOperation::query()->whereIn('status',['inflight','unknown'])->when($kind,fn($q)=>$q->where('kind',$kind))->where('updated_at','<=',now()->subMinutes(5))->orderBy('updated_at')->limit($limit)->get();
        $n=0;
        foreach($ops as $op){
            // Only a read of the durable provider result; never a second remote write.
            if($this->perform(['operation'=>$op,'payload'=>null]))$n++;
        }
        return $n;
    }
}
