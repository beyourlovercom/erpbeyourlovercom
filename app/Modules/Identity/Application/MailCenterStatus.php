<?php
namespace App\Modules\Identity\Application;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Support\Application\SupportMailTimeline;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Evidence is per authenticated actor, mailbox and opaque original mail ID. No subject matching. */
final class MailCenterStatus
{
    public function enabled(User $actor,string $mailbox): bool
    {
        return SupportTriageAccess::allows($actor) && SupportTriageAccess::mailbox()===$mailbox
            && Schema::hasTable('mail_center_action_receipts') && Schema::hasTable('mail_center_stars')&&Schema::hasTable('mail_center_action_intents');
    }
    private function opaque(mixed $id): bool {return is_string($id)&&preg_match('/^[a-f0-9]{32}$/D',$id)===1;}
    private function scope(User $actor,string $mailbox): array {return ['mailbox'=>$mailbox,'actor_id'=>$actor->id];}
    private function state(array $raw): ?string
    {
        $s=$raw['state']??$raw['status']??null;
        return match($s) {
            'submitted','queued','sending'=>'pending',
            'uncertain','unknown'=>'uncertain',
            'failed','rejected','blocked'=>'failed',
            'accepted'=>isset($raw['accepted_at'])&&is_int($raw['accepted_at'])&&$raw['accepted_at']>0&&$raw['accepted_at']<=4102444800?'accepted':'uncertain',
            default=>null,
        };
    }
    /** Exactly one ERP request may cross the provider POST boundary for an operation. */
    public function claim(User $actor,string $mailbox,string $key,?string $source,string $kind):bool
    {
        return $this->admit($actor,$mailbox,$key,$source,$kind)==='new';
    }
    private function intentScope(User $actor,string $mailbox,string $key): array
    {
        return $this->scope($actor,$mailbox)+['request_hash'=>hash('sha256',$key)];
    }
    private function validOperation(string $key,?string $source,string $kind): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{1,128}$/D',$key)===1
            && in_array($kind,['reply','forward','compose'],true)
            && ($kind==='compose' ? $source===null : $this->opaque($source));
    }
    public function admit(User $actor,string $mailbox,string $key,?string $source,string $kind):string
    {
        if(!$this->enabled($actor,$mailbox))return 'unavailable';
        if(!$this->validOperation($key,$source,$kind))return 'conflict';
        $scope=$this->intentScope($actor,$mailbox,$key);
        $inserted=DB::table('mail_center_action_intents')->insertOrIgnore($scope+['source_message_id'=>$source,'kind'=>$kind,'created_at'=>now()]);
        if($inserted===1)return 'new';
        $record=DB::table('mail_center_action_intents')->where($scope)->first();
        if($record&&$record->source_message_id===$source&&$record->kind==='cancelled')return 'cancelled';
        return $record && $record->source_message_id===$source && $record->kind===$kind ? 'existing' : 'conflict';
    }
    /** Positive evidence is exact, never inferred from a subject, recipient, timestamp or list absence. */
    public function operation(User $actor,string $mailbox,string $key,?string $source,string $kind,array $jobs,bool $complete):array
    {
        if(!$this->enabled($actor,$mailbox)||!$this->validOperation($key,$source,$kind))return ['state'=>'unknown'];
        $scope=$this->intentScope($actor,$mailbox,$key);
        $intent=DB::table('mail_center_action_intents')->where($scope)->first();
        if($intent&&($intent->source_message_id!==$source||!in_array($intent->kind,[$kind,'cancelled'],true)))return ['state'=>'unknown'];
        $matching=array_values(array_filter($jobs,fn($r)=>is_array($r)&&($r['request_hash']??null)===$scope['request_hash']));
        if(!$matching){
            // A bounded provider list cannot prove absence. An absent ERP claim only
            // permits explicit same-key retry, fenced by admit()'s unique insert.
            return ['state'=>$intent&&$intent->kind==='cancelled'&&$complete?'cancelled':(!$intent&&$complete?'not_claimed':'unknown')];
        }
        if(!$intent||$intent->kind==='cancelled')return ['state'=>'unknown'];
        $ids=[];$states=[];
        foreach($matching as $r){
            if(!$this->opaque($r['id']??null)||!array_key_exists('reply_to',$r)
                ||$r['reply_to']!==($kind==='reply'?$source:null)||!($state=$this->state($r)))return ['state'=>'unknown'];
            $ids[$r['id']]=true;
            $states[$state]=true;
        }
        if(count($ids)!==1||count($states)!==1)return ['state'=>'unknown'];
        $result=['id'=>array_key_first($ids),'state'=>array_key_first($states)];
        if($result['state']==='accepted'){
            $times=array_unique(array_column($matching,'accepted_at'));
            if(count($times)!==1)return ['state'=>'unknown'];
            $result['accepted_at']=$times[0];
        }
        return $result;
    }
    /** Fence an operation that never registered locally, before allowing an edited new draft.
     * A competing real admission wins the same unique key and cannot be cancelled here.
     */
    public function cancelUnclaimed(User $actor,string $mailbox,string $key,?string $source,string $kind,array $jobs,bool $complete): array
    {
        $state=$this->operation($actor,$mailbox,$key,$source,$kind,$jobs,$complete);
        if($state['state']!=='not_claimed')return $state;
        $inserted=DB::table('mail_center_action_intents')->insertOrIgnore(
            $this->intentScope($actor,$mailbox,$key)+['source_message_id'=>$source,'kind'=>'cancelled','created_at'=>now()]);
        return ['state'=>$inserted===1?'cancelled':'unknown'];
    }
    public function remember(User $actor,string $mailbox,string $source,string $kind,array $raw,bool $alreadyListed):void
    {
        if(!$this->enabled($actor,$mailbox)||!$this->opaque($source)||!$this->opaque($raw['id']??null)||!in_array($kind,['reply','forward'],true)||$alreadyListed)return;
        $state=$this->state($raw);if(!$state||!in_array($raw['state']??$raw['status']??null,['submitted','queued','sending'],true))return;
        // The exact source was authorized by the existing sender reply contract or by a signed read before forwarding.
        DB::table('mail_center_action_receipts')->insertOrIgnore($this->scope($actor,$mailbox)+[
            'job_id'=>$raw['id'],'source_message_id'=>$source,'kind'=>$kind,'state'=>$state,
            'accepted_at'=>$state==='accepted'?$raw['accepted_at']:null,'created_at'=>now(),
        ]);
    }
    /** Recover only the provider's exact idempotency hash, never a subject/recipient guess. */
    private function recover(User $actor,string $mailbox,array $raw,string $state):void
    {
        $hash=$raw['request_hash']??null;
        if(!is_string($hash)||!preg_match('/^[a-f0-9]{64}$/D',$hash)||!array_key_exists('reply_to',$raw))return;
        $scope=$this->scope($actor,$mailbox);
        $intent=DB::table('mail_center_action_intents')->where($scope)->where('request_hash',$hash)->where('created_at','>=',now()->subHours(48))->first();
        if(!$intent||!in_array($intent->kind,['reply','forward'],true)||!$this->opaque($intent->source_message_id))return;
        if(($intent->kind==='reply'&&$raw['reply_to']!==$intent->source_message_id)
            ||($intent->kind==='forward'&&$raw['reply_to']!==null))return;
        DB::table('mail_center_action_receipts')->insertOrIgnore($scope+[
            'job_id'=>$raw['id'],'source_message_id'=>$intent->source_message_id,'kind'=>$intent->kind,
            'state'=>$state,'accepted_at'=>$state==='accepted'?$raw['accepted_at']:null,'created_at'=>now(),
        ]);
    }
    public function observe(User $actor,string $mailbox,array $jobs):void
    {
        if(!$this->enabled($actor,$mailbox))return;
        foreach($jobs as $raw){
            if(!is_array($raw)||!$this->opaque($raw['id']??null))continue;
            $s=$this->state($raw);if(!$s)continue;
            // Lost POST responses can be recovered by exact provider identity, never a resend.
            $this->recover($actor,$mailbox,$raw,$s);
            // Never downgrade a confirmed accepted receipt; uncorrelated jobs cannot create records.
            DB::table('mail_center_action_receipts')->where($this->scope($actor,$mailbox))->where('job_id',$raw['id'])
                ->whereNull('accepted_at')->update(['state'=>$s,'accepted_at'=>$s==='accepted'?$raw['accepted_at']:null]);
        }
    }
    public function projectJobs(User $actor,string $mailbox,array $ids):array
    {
        if(!$this->enabled($actor,$mailbox))return [];
        $ids=array_values(array_unique(array_filter($ids,fn($id)=>$this->opaque($id))));
        if(!$ids)return [];
        return DB::table('mail_center_action_receipts')->where($this->scope($actor,$mailbox))
            ->whereIn('job_id',$ids)->whereIn('kind',['reply','forward'])->whereNotNull('accepted_at')->get()->mapWithKeys(fn($r)=>[
                $r->job_id=>[$r->kind==='reply'?'reply_accepted_at':'forward_accepted_at'=>(int)$r->accepted_at],
            ])->all();
    }
    public function star(User $actor,string $mailbox,string $id,bool $value):bool
    {
        abort_unless($this->enabled($actor,$mailbox)&&$this->opaque($id),403);
        $scope=$this->scope($actor,$mailbox)+['message'=>$id];
        if($value)DB::table('mail_center_stars')->insertOrIgnore($scope+['created_at'=>now()]);
        else DB::table('mail_center_stars')->where($scope)->delete();
        return DB::table('mail_center_stars')->where($scope)->exists();
    }
    private function links(User $actor,string $mailbox,?array $ids=null):array
    {
        $timeline=app(SupportMailTimeline::class);
        if(!$timeline->availableTo($actor))return [];
        $q=DB::table('mail_business_links')->where('mailbox',$mailbox)->where('object_type','support_ticket')->whereNull('removed_at');
        if($ids!==null)$q->whereIn('message',$ids);
        $links=$q->get(['message','object_id']);
        $visible=$timeline->viewableTicketIds($actor,$links->pluck('object_id')->map(fn($v)=>(int)$v)->unique()->values()->all());
        return $links->filter(fn($r)=>in_array((int)$r->object_id,$visible,true))->pluck('message')->unique()->values()->all();
    }
    public function project(User $actor,string $mailbox,array $ids):array
    {
        if(!$this->enabled($actor,$mailbox))return [];
        $ids=array_values(array_unique(array_filter($ids,fn($id)=>$this->opaque($id))));
        if(!$ids)return [];
        $scope=$this->scope($actor,$mailbox);
        $stars=DB::table('mail_center_stars')->where($scope)->whereIn('message',$ids)->pluck('message')->all();
        $links=$this->links($actor,$mailbox,$ids);
        $receipts=DB::table('mail_center_action_receipts')->where($scope)->whereIn('source_message_id',$ids)->get()->groupBy('source_message_id');
        $out=[];
        foreach($ids as $id){
            $jobs=$receipts->get($id,collect());
            $reply=$jobs->where('kind','reply')->whereNotNull('accepted_at')->max('accepted_at');
            $forward=$jobs->where('kind','forward')->whereNotNull('accepted_at')->max('accepted_at');
            $pending=$jobs->whereIn('state',['pending','uncertain'])->isNotEmpty();
            $failed=$jobs->where('state','failed')->isNotEmpty();
            $out[$id]=['reply_accepted_at'=>$reply?(int)$reply:null,'forward_accepted_at'=>$forward?(int)$forward:null,
                'send_pending'=>$pending,'send_failed'=>$failed,'starred'=>in_array($id,$stars,true),'ticket_linked'=>in_array($id,$links,true),
                'reply_unknown'=>$jobs->isEmpty()];
        }
        return $out;
    }
    public function filterIds(User $actor,string $mailbox,string $filter):array
    {
        abort_unless($this->enabled($actor,$mailbox),403);
        $scope=$this->scope($actor,$mailbox);
        if($filter==='star')return DB::table('mail_center_stars')->where($scope)->pluck('message')->all();
        if($filter==='ticket')return $this->links($actor,$mailbox);
        $q=DB::table('mail_center_action_receipts')->where($scope);
        match($filter){
            'replied'=>$q->where('kind','reply')->whereNotNull('accepted_at'),
            'forwarded'=>$q->where('kind','forward')->whereNotNull('accepted_at'),
            'pending'=>$q->whereIn('state',['pending','uncertain']),
            'failed'=>$q->where('state','failed'),
            default=>abort(422),
        };
        return $q->distinct()->pluck('source_message_id')->all();
    }
}
