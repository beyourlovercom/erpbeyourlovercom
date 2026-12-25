<?php
namespace App\Modules\Products\Application;
use App\Modules\Products\Application\Contracts\WooCommerceReviewReader;
use App\Modules\Products\Infrastructure\Models\ProductExternalReference;
use App\Modules\Products\Infrastructure\Models\ProductReviewRecord;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

final class ProductReviewCenterService {
    public function __construct(private readonly WooCommerceReviewReader $reader) {}
    private function mapping(int $productId): ProductExternalReference {
        $refs=ProductExternalReference::query()->where(['product_id'=>$productId,'provider'=>'woocommerce','connection_key'=>(string) config('services.woocommerce.connection_key','beyourlover.com'),'reference_type'=>'product'])->get();
        if ($refs->count()!==1 || !ctype_digit((string)$refs->first()->reference) || (int)$refs->first()->reference<=0) throw ValidationException::withMessages(['product_id'=>'需要唯一已核验的 WooCommerce 商品映射']);
        return $refs->first();
    }
    private function alias(string $name): string { $name=trim(strip_tags($name)); return preg_match('/^[\p{L}\p{N}]/u',$name,$m)?$m[0].'***':'A***'; }
    private function digest(?string $email): ?string { return $email && filter_var(trim($email), FILTER_VALIDATE_EMAIL)?hash_hmac('sha256',strtolower(trim($email)),(string)config('app.key')):null; }
    private function audit(ProductReviewRecord $r, ?User $actor, string $event, array $facts=[]): void {
        DB::table('product_review_audit_events')->insert(['product_review_record_id'=>$r->id,'actor_id'=>$actor?->id,'event'=>$event,'facts'=>json_encode($facts,JSON_THROW_ON_ERROR),'created_at'=>now()]);
    }
    private function date(?string $s): ?Carbon { if (!$s) return null; try{return Carbon::parse($s,'UTC')->utc();}catch(\Throwable){return null;} }
    public function pull(int $productId,int $page,User $actor): array {
        $mapping=$this->mapping($productId);
        $remote=(int)$mapping->reference;
        $rows=$this->reader->reviewsForProduct($remote,$page);
        $counts=['created'=>0,'unchanged'=>0,'conflict'=>0,'invalid'=>0];$recovery=[];
        foreach ($rows as $row) {
            if(!is_array($row) || !isset($row['id'],$row['product_id'],$row['review']) || (int)$row['id']<1 || (int)$row['product_id']!==$remote || !is_string($row['review'])) {$counts['invalid']++;continue;}
            $id=(int)$row['id'];$rating=is_numeric($row['rating']??null)?(int)$row['rating']:null;
            if ($rating!==null && ($rating<0||$rating>5)) {$counts['invalid']++;continue;}
            $date=$this->date(is_string($row['date_created_gmt']??null)?$row['date_created_gmt']:null);
            $alias=$this->alias(is_string($row['reviewer']??null)?$row['reviewer']:'');
            $email=$this->digest(is_string($row['reviewer_email']??null)?$row['reviewer_email']:null);
            $hash=hash('sha256',json_encode([$remote,$row['review'],$rating,$date?->toIso8601String(),$alias,$email],JSON_THROW_ON_ERROR));
            $source=hash('sha256','woo|'.$mapping->connection_key.'|'.$id);
            $state=substr((string)($row['status']??'unknown'),0,32);
            DB::transaction(function() use($mapping,$productId,$remote,$id,$row,$rating,$date,$alias,$email,$hash,$source,$state,$actor,&$counts,&$recovery) {
                $record=ProductReviewRecord::query()->where('connection_key',$mapping->connection_key)->where('remote_review_id',$id)->lockForUpdate()->first()??ProductReviewRecord::query()->where('source_key',$source)->lockForUpdate()->first();
                if (!$record) {
                    $providerSource=$row['source_key']??null;
                    $manual=ProductReviewRecord::query()->where('connection_key',$mapping->connection_key)->where('source_type','manual_source');
                    if(is_string($providerSource)&&preg_match('/^[a-f0-9]{64}$/D',$providerSource)){
                        $linked=(clone $manual)->where(function($q)use($providerSource){$q->where('source_key',$providerSource)->orWhere('canonical_source_key',$providerSource);})->lockForUpdate()->first();
                        if($linked){
                            // Exact source key plus body/rating/product only nominates the original.
                            // Bind only after matching the original operation's read-only receipt.
                            if((int)$linked->product_id===$productId&&(int)$linked->remote_product_id===$remote&&$linked->original_content===$row['review']&&$linked->rating===$rating&&!$linked->remote_review_id){
                                if(!array_key_exists($linked->id,$recovery))$recovery[$linked->id]=$id;
                                elseif($recovery[$linked->id]!==$id)$recovery[$linked->id]=null;
                            }
                            $counts['conflict']++;return;
                        }
                    }
                    $pending=(clone $manual)->where('remote_product_id',$remote)->where('original_content',$row['review'])->where('rating',$rating)->whereNull('remote_review_id')->get();
                    foreach($pending as $candidate)if(ProductReviewOperations::active((int)$candidate->id)){$counts['conflict']++;return;}
                    $record=ProductReviewRecord::create(['product_id'=>$productId,'connection_key'=>$mapping->connection_key,'remote_product_id'=>$remote,'remote_review_id'=>$id,'source_type'=>'woo','source_key'=>$source,'source_reference'=>'woo:'.$id,'reviewer_alias'=>$alias,'reviewer_email_digest'=>$email,'original_content'=>$row['review'],'rating'=>$rating,'reviewed_at'=>$date,'original_hash'=>$hash,'observed_hash'=>$hash,'remote_status'=>$state,'last_observed_at'=>now()]);
                    $this->audit($record,$actor,'pulled',['remote_review_id'=>$id]);$counts['created']++;return;
                }
                if(ProductReviewOperations::active((int)$record->id)){$counts['conflict']++;return;}
                if ($record->deletion_status==='deleted') {if($state!=='trash'){$record->update(['deletion_status'=>'unknown','remote_status'=>$state]);$this->audit($record,$actor,'external_restore_detected');$counts['conflict']++;}else{$counts['unchanged']++;}return;}
                $originalDate=is_string($row['reviewed_at']??null)?$this->date($row['reviewed_at']):null;
                $same=$record->source_type==='manual_source'?$record->original_content===$row['review']&&$record->rating===$rating&&(!$originalDate||$record->reviewed_at?->toIso8601String()===$originalDate->toIso8601String()):$record->original_hash===$hash;
                if ($record->product_id!==$productId || $record->remote_product_id!==$remote || !$same) {
                    $record->update(['observed_hash'=>$hash,'audit_status'=>'conflict','last_observed_at'=>now()]);
                    $this->audit($record,$actor,'source_conflict',['observed_hash'=>$hash]);$counts['conflict']++;return;
                }
                $record->update(['remote_status'=>$state,'last_observed_at'=>now()]);$counts['unchanged']++;
            });
        }
        foreach($recovery as $reviewId=>$remoteId){
            if($remoteId&&app(ProductReviewOperations::class)->reconcilePulledReview((int)$reviewId,(int)$remoteId)){
                $counts['conflict']--; $counts['unchanged']++;
            }
        }
        return $counts;
    }
    private function sourceIdentity(array $data,string $connection): array {
        $reference=trim((string)($data['source_reference']??''));
        $system=strtolower(trim((string)($data['source_system']??'manual')));
        $account=trim((string)($data['source_account']??'legacy'));
        if(!preg_match('/^[a-z0-9][a-z0-9_.-]{0,63}$/D',$system)||$account===''||mb_strlen($account)>150||$reference===''||mb_strlen($reference)>500)
            throw ValidationException::withMessages(['source_reference'=>'需填写来源系统、账户和稳定原评价编号']);
        $provisional=str_starts_with($reference,'legacy-csv:');
        $canonical=$provisional?null:hash('sha256',json_encode([$connection,$system,$account,$reference],JSON_THROW_ON_ERROR));
        return [$reference,$system,$account,$canonical];
    }
    public function draft(array $data, User $actor): ProductReviewRecord {
        $mapping=$this->mapping((int)$data['product_id']);
        [$reference,$system,$account,$canonical]=$this->sourceIdentity($data,$mapping->connection_key);
        $timezone=(string)($data['review_timezone']??'UTC');
        $rawDate=$data['reviewed_at']??null;
        if(!is_string($rawDate)||!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}(?:[T ][0-9]{2}:[0-9]{2}(?::[0-9]{2}(?:\.[0-9]+)?)?(?:Z|[+-][0-9]{2}:[0-9]{2})?)?$/D',$rawDate))throw ValidationException::withMessages(['reviewed_at'=>'必须提供原评价的明确日期，不使用当前时间']);
        $parsed=date_parse($rawDate);
        if($parsed['error_count']||$parsed['warning_count']||!checkdate($parsed['month'],$parsed['day'],$parsed['year']))throw ValidationException::withMessages(['reviewed_at'=>'原评价日期无效']);
        try{new \DateTimeZone($timezone);$date=Carbon::parse($rawDate,$timezone)->utc();}catch(\Throwable){throw ValidationException::withMessages(['reviewed_at'=>'原评价时间或时区无效']);}
        if($date->isFuture())throw ValidationException::withMessages(['reviewed_at'=>'原评价时间不能晚于当前时间']);
        $key=$canonical??hash('sha256','manual-provisional|'.$mapping->connection_key.'|'.$mapping->reference.'|'.$reference);
        $hashData=[$data['original_content'],(int)$data['rating'],$date->toIso8601String(),$this->alias($data['reviewer_name']??''),$this->digest($data['reviewer_email']??null),$data['original_title']??null,$data['source_product_url']??null,$data['source_picture_urls']??[]];
        $hash=hash('sha256',json_encode($hashData,JSON_THROW_ON_ERROR));
        $legacyHash=hash('sha256',json_encode([$data['original_content'],$data['rating'],$data['reviewed_at'],$this->alias($data['reviewer_name']??''),$this->digest($data['reviewer_email']??null),$data['original_title']??null,$data['source_product_url']??null,$data['source_picture_urls']??[]],JSON_THROW_ON_ERROR));
        return DB::transaction(function() use($mapping,$data,$actor,$key,$hash,$legacyHash,$reference,$system,$account,$canonical,$date,$timezone) {
            $existing=ProductReviewRecord::query()->where('source_key',$key)->when($canonical,fn($q)=>$q->orWhere('canonical_source_key',$canonical))->lockForUpdate()->first();
            if(!$existing&&$canonical){
                $old=ProductReviewRecord::query()->where('connection_key',$mapping->connection_key)->where('source_type','manual_source')->where('source_reference',$reference)->whereNull('canonical_source_key')->lockForUpdate()->limit(2)->get();
                if($old->count()>1||($old->count()===1&&($system!=='manual'||$account!=='legacy')))
                    throw ValidationException::withMessages(['source_reference'=>'历史来源身份不唯一或未核定，须人工复核，不重复建档']);
                $existing=$old->first();
            }
            $consent=$canonical!==null&&(bool)($data['republish_consent']??false);
            if(!$existing){
                $fields=['product_id'=>(int)$data['product_id'],'connection_key'=>$mapping->connection_key,'remote_product_id'=>(int)$mapping->reference,'source_type'=>'manual_source','republish_consent'=>$consent,'reviewer_email_private'=>$consent?($data['reviewer_email']??null):null,'source_key'=>$key,'canonical_source_key'=>$canonical,'source_system'=>$system,'source_account'=>$account,'review_timezone'=>$timezone,'source_reference'=>$reference,'reviewer_alias'=>$this->alias($data['reviewer_name']??''),'reviewer_email_digest'=>$this->digest($data['reviewer_email']??null),'original_content'=>$data['original_content'],'original_title'=>$data['original_title']??null,'source_product_url'=>$data['source_product_url']??null,'source_picture_urls'=>$data['source_picture_urls']??[],'rating'=>$data['rating'],'reviewed_at'=>$date,'original_hash'=>$hash,'observed_hash'=>$hash,'remote_status'=>null,'audit_status'=>'pending'];
                $existing=ProductReviewRecord::query()->createOrFirst($canonical?['canonical_source_key'=>$canonical]:['source_key'=>$key],$fields);
                if($existing->wasRecentlyCreated){$this->audit($existing,$actor,'draft_created');return $existing;}
            }
            if((int)$existing->product_id!==(int)$data['product_id']||(int)$existing->remote_product_id!==(int)$mapping->reference||$existing->connection_key!==$mapping->connection_key||!in_array($existing->original_hash,[$hash,$legacyHash],true))
                throw ValidationException::withMessages(['source_reference'=>'来源已归属不同商品或原文，须人工核实，不重复建档']);
            if($canonical&&!$existing->canonical_source_key){
                $existing->update(['canonical_source_key'=>$canonical,'source_system'=>$system,'source_account'=>$account,'review_timezone'=>$timezone]);
                $this->audit($existing,$actor,'source_identity_linked');
            }
            return $existing;
        });
    }
    public function review(ProductReviewRecord $record, string $decision, string $note, ?int $orderId, User $actor): void {
        DB::transaction(function() use($record,$decision,$note,$orderId,$actor) {
            $r=ProductReviewRecord::query()->lockForUpdate()->findOrFail($record->id);
            if(ProductReviewOperations::active((int)$r->id))throw ValidationException::withMessages(['decision'=>'存在未确认官网操作，先核对回执']);
            if ($r->deletion_status!=='active'||$r->audit_status==='conflict') throw ValidationException::withMessages(['decision'=>'网站原文已变更，先核对冲突']);
            if ($decision==='verified_source' && (str_starts_with($r->source_reference,'legacy-csv:')||$r->rating<1||$r->rating>5||!$r->reviewed_at||$r->reviewed_at->isFuture()||$r->original_hash!==$r->observed_hash||mb_strlen(trim($note))<10||trim(strip_tags($r->original_content))==='')) throw ValidationException::withMessages(['decision'=>'有效星级、时间和原文必须完整']);
            if ($orderId!==null && ($decision!=='verified_source' || !$actor->can('orders.view') || !$this->orderMatches($r,$orderId))) throw ValidationException::withMessages(['order_id'=>'未获得同一来源、同一买家、同一商品的实际已付款订单证据']);
            $before=$r->audit_status;
            $r->update(['audit_status'=>$decision,'audit_note'=>$note,'audited_by'=>$actor->id,'audited_at'=>now(),'verified_order_id'=>$orderId]);
            $this->audit($r,$actor,'source_reviewed',['before'=>$before,'after'=>$decision,'verified_order_id'=>$orderId]);
        });
    }
    public function syncExistingEvidence(ProductReviewRecord $record, User $actor): void {
        if (!config('services.woocommerce.review_evidence_write',false)) throw ValidationException::withMessages(['sync'=>'仅已授权测试环境可同步；当前未启用']);
        if (!$actor->can('sync.operate') || !($actor->can('products.operate') || $actor->can('marketing.operate'))) abort(403);
        $ops=app(ProductReviewOperations::class);
        $intent=$ops->begin((int)$record->id,'evidence',$actor,function(ProductReviewRecord $r)use($actor){
            $mapping=$this->mapping((int)$r->product_id);
            if ($r->deletion_status!=='active'||$r->audit_status!=='verified_source'||!$r->remote_review_id||$r->original_hash!==$r->observed_hash
                || $r->connection_key!==$mapping->connection_key||(int)$r->remote_product_id!==(int)$mapping->reference||!$r->reviewed_at) throw ValidationException::withMessages(['sync'=>'必须是已经核验且未冲突的现有官网评价']);
            $orderId=0;
            if ($r->verified_order_id) {
                if (!$actor->can('orders.view') || !$this->orderMatches($r,$r->verified_order_id)) throw ValidationException::withMessages(['sync'=>'购买证据失效']);
                $refs=Order::findOrFail($r->verified_order_id)->externalReferences()->where(['provider'=>'woocommerce','connection_key'=>$r->connection_key])->get();
                if ($refs->count()!==1||!ctype_digit((string)$refs->first()->reference)) throw ValidationException::withMessages(['sync'=>'订单身份不唯一']);
                $orderId=(int)$refs->first()->reference;
            }
            return ['product_id'=>(int)$r->remote_product_id,'content_sha256'=>hash('sha256',$r->original_content),'source_sha256'=>hash('sha256',$r->source_reference.'|'.$r->audit_note),'rating'=>(int)$r->rating,'reviewed_at'=>$r->reviewed_at->toIso8601String(),'order_id'=>$orderId];
        });
        if(!$intent||!$ops->perform($intent))throw ValidationException::withMessages(['sync'=>'官网回执待核，不可重复提交']);
    }
    public function publicationPayload(ProductReviewRecord $r,User $actor):array {
        $mapping=$this->mapping((int)$r->product_id);
        if($r->deletion_status!=='active'||$r->source_type!=='manual_source'||$r->audit_status!=='verified_source'||!$r->republish_consent||$r->remote_review_id
            ||str_starts_with($r->source_reference,'legacy-csv:')||$r->original_hash!==$r->observed_hash||!$r->reviewed_at||$r->reviewed_at->isFuture()||$r->rating<1||$r->rating>5
            || $r->connection_key!==$mapping->connection_key || (int)$r->remote_product_id!==(int)$mapping->reference
            ||trim(strip_tags($r->original_content))===''||trim((string)$r->audit_note)==='')throw new \RuntimeException('Publication evidence no longer valid');
        $orderId=0;
        if($r->verified_order_id){
            if(!$actor->can('orders.view')||!$this->orderMatches($r,$r->verified_order_id))throw new \RuntimeException('Order proof no longer valid');
            $refs=Order::findOrFail($r->verified_order_id)->externalReferences()->where(['provider'=>'woocommerce','connection_key'=>$r->connection_key])->get();
            if($refs->count()!==1||!ctype_digit((string)$refs->first()->reference))throw new \RuntimeException('Order reference conflict');
            $orderId=(int)$refs->first()->reference;
        }
        return ['source_key'=>$r->source_key,'source_sha256'=>hash('sha256',$r->source_reference.'|'.$r->audit_note),'product_id'=>(int)$r->remote_product_id,
            'original_content'=>$r->original_content,'content_sha256'=>hash('sha256',$r->original_content),'rating'=>(int)$r->rating,'original_title'=>$r->original_title??'','picture_urls'=>$r->source_picture_urls??[],
            'reviewed_at'=>$r->reviewed_at->toIso8601String(),'reviewer_alias'=>$r->reviewer_alias,
            'reviewer_email'=>$r->reviewer_email_private??'','republish_consent'=>true,'order_id'=>$orderId];
    }
    public function deleteReview(ProductReviewRecord $record,string $reason,string $note,User $actor): bool {
        if(!($actor->can('marketing.operate')||$actor->can('products.operate')))abort(403);
        if(!in_array($reason,['duplicate','spam','privacy_request','wrong_product','source_invalid','policy_violation'],true)||mb_strlen(trim($note))<10)throw ValidationException::withMessages(['reason'=>'请记录真实删除依据，不按评分删除正常评价']);
        $record=$record->fresh();
        if($record->deletion_status==='deleted'){
            if(ProductReviewOperations::active((int)$record->id))throw ValidationException::withMessages(['operation'=>'存在未确认官网操作，先核对回执']);
            return true;
        }
        if($record->remote_review_id){
            if(!$actor->can('sync.operate'))abort(403);
            if(!config('services.woocommerce.review_delete_enabled',false))throw ValidationException::withMessages(['delete'=>'官网删除开关尚未授权启用']);
            $ops=app(ProductReviewOperations::class);
            $intent=$ops->begin((int)$record->id,'trash',$actor,function(ProductReviewRecord $r)use($reason,$note){
                if($r->deletion_status!=='active')throw ValidationException::withMessages(['delete'=>'上次同步待核，禁止重复删除']);
                $mapping=$this->mapping((int)$r->product_id);
                if($mapping->connection_key!==$r->connection_key||(int)$mapping->reference!==(int)$r->remote_product_id||$r->original_hash!==$r->observed_hash)throw ValidationException::withMessages(['delete'=>'网站评价或商品身份存在冲突，先核对']);
                $prior=match($r->remote_status){'approved'=>'approved','pending','hold'=>'pending',default=>null};
                if(!$prior||!$r->reviewed_at||!$r->rating)throw ValidationException::withMessages(['delete'=>'缺少原始审核状态、评分或日期，先只读核对']);
                $cycles=\App\Modules\Products\Infrastructure\Models\ProductReviewOperation::query()->where('product_review_record_id',$r->id)->where('status','completed')->whereIn('kind',['trash','restore'])->get();
                $restores=$cycles->where('kind','restore');$used=$cycles->where('kind','trash')->pluck('facts.prior_restore_operation_id')->filter()->all();
                $tips=$restores->reject(fn($op)=>in_array($op->id,$used,true))->values();
                if($restores->isNotEmpty()&&$tips->count()!==1)throw ValidationException::withMessages(['delete'=>'回收恢复生命周期冲突，先核对']);
                $last=$tips->first();
                return ['product_id'=>(int)$r->remote_product_id,'content_sha256'=>hash('sha256',$r->original_content),'reason'=>$reason,'evidence_sha256'=>hash('sha256',$note),'rating'=>(int)$r->rating,'reviewed_at'=>$r->reviewed_at->toIso8601String(),'expected_previous_status'=>$prior,'prior_restore_operation_id'=>$last?->id];
            },null,['reason'=>$reason,'note'=>$note]);
            return $intent!==null&&$ops->perform($intent);
        }
        return DB::transaction(function()use($record,$reason,$note,$actor){
            $r=ProductReviewRecord::query()->lockForUpdate()->findOrFail($record->id);
            if($r->deletion_status==='deleted')return true;
            if($r->deletion_status!=='active'||$r->remote_review_id||ProductReviewOperations::active((int)$r->id))throw ValidationException::withMessages(['delete'=>'上次操作未确认，请先核对官网状态']);
            $jobs=\App\Modules\Products\Infrastructure\Models\ProductReviewPublication::query()->where('product_review_record_id',$r->id);
            if((clone $jobs)->whereIn('status',['processing','unknown'])->exists())throw ValidationException::withMessages(['delete'=>'发布状态待核，不重复执行']);
            $jobs->where('status','planned')->update(['status'=>'cancelled','error_code'=>'REVIEW_DELETED']);
            $r->update(['deletion_status'=>'deleted','deleted_at'=>now(),'deletion_reason'=>$reason]);
            $this->audit($r,$actor,'review_trashed',['reason'=>$reason,'note'=>$note,'remote_review_id'=>null]);
            return true;
        });
    }
    public function restoreReview(ProductReviewRecord $record,string $note,User $actor):bool {
        if(!$actor->can('sync.operate')||!($actor->can('marketing.operate')||$actor->can('products.operate')))abort(403);
        if(!config('services.woocommerce.review_delete_enabled',false))throw ValidationException::withMessages(['restore'=>'官网回收及恢复开关尚未授权启用']);
        if(mb_strlen(trim($note))<10)throw ValidationException::withMessages(['restore'=>'请记录恢复依据']);
        $ops=app(ProductReviewOperations::class);
        $record=$record->fresh();
        if($record->deletion_status==='active'&&!ProductReviewOperations::active((int)$record->id)){
            // A second click after success is harmless; never restore a different generation.
            $prior=\App\Modules\Products\Infrastructure\Models\ProductReviewOperation::query()->where('product_review_record_id',$record->id)->where('status','completed')->where('kind','restore')->get();
            if($prior->contains(fn($op)=>($op->receipt['status']??null)===$record->remote_status&&(int)($op->receipt['id']??0)===(int)$record->remote_review_id))return true;
            throw ValidationException::withMessages(['restore'=>'当前评价未在已确认的官网回收站中']);
        }
        $intent=$ops->begin((int)$record->id,'restore',$actor,function(ProductReviewRecord $r)use($note){
            $mapping=$this->mapping((int)$r->product_id);
            if($r->deletion_status!=='deleted'||$r->remote_status!=='trash'||!$r->remote_review_id||!$r->reviewed_at||$r->audit_status==='conflict'||$r->original_hash!==$r->observed_hash
                ||$mapping->connection_key!==$r->connection_key||(int)$mapping->reference!==(int)$r->remote_product_id)throw ValidationException::withMessages(['restore'=>'仅能恢复身份一致、未冲突的官网回收记录']);
            $query=\App\Modules\Products\Infrastructure\Models\ProductReviewOperation::query()->where('product_review_record_id',$r->id)->where('status','completed');
            $used=(clone $query)->where('kind','restore')->get()->pluck('facts.trash_operation_id')->filter()->all();
            $trash=(clone $query)->where('kind','trash')->get()->filter(fn($op)=>array_key_exists('expected_previous_status',$op->facts)&&!in_array($op->id,$used,true))->values();
            if($trash->count()!==1)throw ValidationException::withMessages(['restore'=>'不存在唯一当前回收操作及原审核状态凭据']);
            $trash=$trash->first();$facts=$trash->facts;$receipt=$trash->receipt;
            $status=$facts['expected_previous_status'];
            if(!in_array($status,['approved','pending'],true)||($receipt['expected_previous_status']??null)!==$status||($receipt['status']??null)!=='trash'||(int)($receipt['id']??0)!==(int)$r->remote_review_id
                ||($facts['content_sha256']??null)!==hash('sha256',$r->original_content)||($facts['rating']??null)!==(int)$r->rating||($facts['reviewed_at']??null)!==$r->reviewed_at->toIso8601String()
                ||($facts['product_id']??null)!==(int)$r->remote_product_id||($facts['source_key']??null)!==$r->source_key)throw ValidationException::withMessages(['restore'=>'回收凭据不完整或原评价已变化，须人工复核']);
            return ['product_id'=>(int)$r->remote_product_id,'content_sha256'=>hash('sha256',$r->original_content),'rating'=>(int)$r->rating,'reviewed_at'=>$r->reviewed_at->toIso8601String(),'reason'=>'restore_'.$status,'evidence_sha256'=>hash('sha256',$note),'expected_previous_status'=>$status,'trash_operation_id'=>$trash->id];
        },null,['note'=>$note]);
        return $intent!==null&&$ops->perform($intent);
    }
    private function orderMatches(ProductReviewRecord $record,int $orderId): bool {
        if (!$record->reviewer_email_digest||!$record->reviewed_at) return false;
        $order=Order::query()->whereKey($orderId)->whereNull('fulfillment_parent_id')->where('order_kind','customer')->whereHas('externalReferences',fn($q)=>$q->where(['provider'=>'woocommerce','connection_key'=>$record->connection_key]))->with(['financials','address','customer','items'])->first();
        if (!$order || !$order->financials?->paid_at || !$order->financials->payment_transaction_id || $order->financials->paid_at->gt($record->reviewed_at) || (float)$order->financials->amount_paid<=0 || (float)$order->financials->refund_amount>0) return false;
        $emails=[$order->address?->email,$order->customer?->email];
        if (!collect($emails)->contains(fn($email)=>$this->digest($email)===$record->reviewer_email_digest)) return false;
        return $order->items->contains(fn($i)=>(int)$i->fulfillmentSourceProductId()===(int)$record->product_id && (int)$i->quantity>0);
    }
}
