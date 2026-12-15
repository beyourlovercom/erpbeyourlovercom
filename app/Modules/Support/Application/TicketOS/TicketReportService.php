<?php

namespace App\Modules\Support\Application\TicketOS;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Support\Infrastructure\Models\SupportTicket;
use Illuminate\Support\Facades\DB;

/** Read-only projections. Historical balances use recorded timestamps, not today's state. */
final class TicketReportService
{
    public const LIMIT=3000;
    public const STATES=['draft','ready','submitted','acknowledged','disputed','confirmed','partial','settled','rejected'];

    private function bounded($query,int $limit=self::LIMIT)
    {
        $rows=$query->limit($limit+1)->get();
        abort_if($rows->count()>$limit,422,'报表超过安全行数上限，请缩小日期或追偿对象范围；未截断导出。');
        return $rows;
    }

    public function operations(User $actor,TicketReportPeriod $p):array
    {
        return DB::transaction(fn()=>$this->readOperations($actor,$p));
    }

    private function readOperations(User $actor,TicketReportPeriod $p):array
    {
        abort_unless(TicketWorkbenchAccess::allows($actor),403);
        // Current Support workbench authority, no mail or financial data.
        $new=$this->bounded(DB::table('support_tickets')->where('opened_at','>=',$p->startUtc)->where('opened_at','<',$p->endUtc)
            ->orderBy('id')->select(['id','opened_at','priority']));
        $audits=$this->bounded(DB::table('audit_records as a')->join('support_tickets as t','t.id','=',DB::raw('a.entity_id'))
            ->where('a.entity_type',SupportTicket::class)->whereIn('a.action',['support_ticket.created','support_ticket.status_changed','support_ticket.note_added','support_ticket.diagnosis_added'])
            ->where('a.created_at','>=',$p->startUtc)->where('a.created_at','<',$p->endUtc)->orderBy('a.id')
            ->select(['a.id','a.actor_id','a.action','a.entity_id','a.before','a.after','a.created_at','t.opened_at']),12000);
        $staff=[];$resolved=[];$closed=[];$reopened=[];
        foreach($audits as $a){
            $id=(int)$a->entity_id;$u=(string)($a->actor_id??0);$after=json_decode($a->after??'{}',true)??[];
            $staff[$u]??=['user_id'=>(int)$u,'created'=>0,'resolved'=>0,'closed'=>0,'reopened'=>0,'notes'=>0,'diagnoses'=>0,'handled'=>[],'resolution_seconds'=>[]];
            $s=&$staff[$u];$s['handled'][$id]=true;
            $action=$a->action;
            if($action==='support_ticket.created')$s['created']++;
            if($action==='support_ticket.note_added')$s['notes']++;
            if($action==='support_ticket.diagnosis_added')$s['diagnoses']++;
            if($action==='support_ticket.status_changed'){
                $status=$after['status']??null;
                if($status==='resolved'){ $s['resolved']++;$resolved[$id]=true;
                    if($a->opened_at && strtotime($a->created_at)>=strtotime($a->opened_at))$s['resolution_seconds'][]=strtotime($a->created_at)-strtotime($a->opened_at);
                }
                if($status==='closed'){$s['closed']++;$closed[$id]=true;}
                $old=json_decode($a->before??'{}',true)['status']??null;
                if(in_array($old,['resolved','closed'],true)&&in_array($status,['open','waiting_customer','waiting_internal'],true)){$s['reopened']++;$reopened[$id]=true;}
            }
            unset($s);
        }
        $names=DB::table('users')->whereIn('id',array_keys($staff))->pluck('name','id');
        foreach($staff as &$s){$s['name']=$names[$s['user_id']]??'系统 / 已移除账号';$s['handled']=count($s['handled']);
            $s['avg_resolution_hours']=count($s['resolution_seconds'])?round(array_sum($s['resolution_seconds'])/count($s['resolution_seconds'])/3600,2):null;
            unset($s['resolution_seconds']);}
        unset($s);
        $quality=$this->bounded(DB::table('support_ticket_diagnoses as d')->join('support_tickets as t','t.id','=','d.support_ticket_id')
            ->leftJoin('order_items as i','i.id','=','d.order_item_id')->leftJoin('orders as o','o.id','=','i.order_id')->leftJoin('orders as root','root.id','=','o.fulfillment_parent_id')
            ->where('d.created_at','>=',$p->startUtc)->where('d.created_at','<',$p->endUtc)
            ->where(function($q)use($actor){$q->whereNull('d.order_item_id')->orWhere(function($q)use($actor){
                $q->whereNull('o.deleted_at')->where(fn($x)=>$x->where(fn($z)=>$z->whereNull('o.fulfillment_parent_id')->where('o.order_kind','customer'))
                    ->orWhere(fn($z)=>$z->whereNotNull('o.fulfillment_parent_id')->where('root.order_kind','customer')->whereNull('root.deleted_at')))
                    ->when(!$actor->can('system.permissions.manage'),fn($x)=>$x->whereNull('o.archived_at')->whereNull('root.archived_at'));
            });})->orderBy('d.id')->select(['d.id','d.support_ticket_id','i.sku','d.category','d.responsibility','d.created_at']));
        $groups=[];
        foreach($quality as $r){$key=json_encode([$r->sku,$r->category,$r->responsibility]);$groups[$key]??=['sku'=>$r->sku,'category'=>$r->category,'responsibility'=>$r->responsibility,'events'=>0,'tickets'=>[]];$groups[$key]['events']++;$groups[$key]['tickets'][$r->support_ticket_id]=true;}
        foreach($groups as &$g)$g['tickets']=count($g['tickets']);unset($g);
        return ['period'=>$p->metadata(),'summary'=>['new'=>$new->count(),'resolved'=>count($resolved),'closed'=>count($closed),'reopened'=>count($reopened),'diagnoses'=>$quality->count()],
            'staff'=>array_values($staff),'quality'=>array_values($groups),'sales_cohort'=>app(PaidSalesCohort::class)->read($actor,$p),'new_tickets'=>$new->map(fn($r)=>(array)$r)->all()];
    }

    public function claims(User $actor,TicketReportPeriod $p,string $kind='all',?int $target=null):array
    {
        return DB::transaction(fn()=>$this->readClaims($actor,$p,$kind,$target));
    }

    private function readClaims(User $actor,TicketReportPeriod $p,string $kind,?int $target):array
    {
        abort_unless(ClaimLedger::allows($actor),403);
        abort_unless(in_array($kind,['all','factory','logistics'],true),422);
        abort_if($target!==null&&$kind==='all',422,'请选择工厂或仓库类型。');
        $q=DB::table('support_claims as c')->join('orders as o','o.id','=','c.root_order_id')
            ->where('o.order_kind','customer')->whereNull('o.deleted_at')->where('c.created_at','<',$p->endUtc)
            ->when(!$actor->can('system.permissions.manage'),fn($q)=>$q->whereNull('o.archived_at'));
        if($kind!=='all')$q->where('c.kind',$kind);
        if($target!==null)$q->where($kind==='factory'?'c.company_id':'c.warehouse_id',$target);
        // Exclude claims terminal before start, unless later activity exists. Draft carry is retained internally.
        $q->where(function($q)use($p){$q->whereNotIn('c.state',['settled','rejected'])
            ->orWhere('c.created_at','>=',$p->startUtc)->orWhereExists(fn($e)=>$e->selectRaw('1')->from('support_claim_events as e')->whereColumn('e.claim_id','c.id')->where('e.created_at','>=',$p->startUtc));});
        $claims=$this->bounded($q->orderBy('c.id')->select('c.*'));
        $events=$this->bounded(DB::table('support_claim_events')->whereIn('claim_id',$claims->pluck('id'))->where('created_at','<',$p->endUtc)->orderBy('id')->select(['id','claim_id','event_type','to_state','amount_minor','receipt_method','occurred_on','created_at']),30000)->groupBy('claim_id');
        $diagnoses=DB::table('support_ticket_diagnoses')->whereIn('id',$claims->pluck('diagnosis_id')->filter())->get(['id','category','root_cause'])->keyBy('id');
        $rows=[];$totals=[];$receipts=[];
        foreach($claims as $c){
            $before=$this->at($c,$events->get($c->id,collect()),$p->startUtc);
            $after=$this->at($c,$events->get($c->id,collect()),$p->endUtc);
            $inPeriod=$events->get($c->id,collect())->filter(fn($e)=>$e->created_at>=$p->startUtc);
            if(in_array($before['state'],['settled','rejected'],true)&&$inPeriod->isEmpty())continue;
            $identity=json_decode($c->identity_snapshot,true,512,JSON_THROW_ON_ERROR);
            $category=$diagnoses->get($c->diagnosis_id)?->category;
            $currency=$after['currency'];
            $r=['id'=>(int)$c->id,'ticket_id'=>(int)$c->support_ticket_id,'kind'=>$c->kind,'target_id'=>(int)($c->kind==='factory'?$c->company_id:$c->warehouse_id),'target'=>$c->counterparty_name,
                'root_number'=>$identity['root_number']??null,'replacement_number'=>$identity['replacement_number']??null,'sku'=>$identity['sku']??null,'category'=>$category,
                'root_cause'=>$diagnoses->get($c->diagnosis_id)?->root_cause,'tracking'=>$identity['original_tracking_number']??null,'carrier'=>$identity['original_carrier']??null,
                'deadline'=>$c->deadline,'created_at'=>$c->created_at,'state'=>$after['state'],'currency'=>$currency,'carry'=>$c->created_at<$p->startUtc,
                'opening_confirmed_due'=>$before['due'],'opening_unconfirmed'=>$before['pending'],'period_prepared'=>$after['requested']-$before['requested'],
                'period_submitted'=>$after['submitted']-$before['submitted'],'period_confirmed'=>$after['confirmed']-$before['confirmed'],'period_received'=>$after['received']-$before['received'],
                'net_loss'=>$currency?(int)$c->net_minor:0,'responsibility_bps'=>$currency?(int)$c->responsibility_bps:null,'requested'=>$after['requested'],'confirmed'=>$after['confirmed'],'received'=>$after['received'],'ending_confirmed_due'=>$after['due'],'ending_unconfirmed'=>$after['pending'],
                'cash_received'=>0,'offset_received'=>0];
            foreach($inPeriod as $e)if(in_array($e->event_type,['receive','reverse_receipt'],true)){
                $signed=(int)$e->amount_minor*($e->event_type==='reverse_receipt'?-1:1);
                $r[$e->receipt_method==='purchase_offset'?'offset_received':'cash_received']+=$signed;
                $receipts[]=['claim_id'=>(int)$c->id,'currency'=>$currency,'amount_minor'=>$signed,'method'=>$e->receipt_method,'occurred_on'=>$e->occurred_on,'recorded_at'=>$e->created_at];
            }
            $rows[]=$r;
        }
        return ['period'=>$p->metadata(),'kind'=>$kind,'target_id'=>$target,'rows'=>$rows,'totals'=>$this->totals($rows),'receipts'=>$receipts];
    }

    public function targets(User $actor):array
    {
        abort_unless(ClaimLedger::allows($actor),403);
        $q=DB::table('support_claims as c')->join('orders as o','o.id','=','c.root_order_id')
            ->where('o.order_kind','customer')->whereNull('o.deleted_at')
            ->when(!$actor->can('system.permissions.manage'),fn($q)=>$q->whereNull('o.archived_at'))
            ->select(['c.kind','c.company_id','c.warehouse_id','c.counterparty_name'])->distinct()->orderBy('c.counterparty_name');
        return $this->bounded($q,1000)->map(fn($r)=>['kind'=>$r->kind,'id'=>(int)($r->kind==='factory'?$r->company_id:$r->warehouse_id),'name'=>$r->counterparty_name])->unique(fn($r)=>$r['kind'].':'.$r['id'])->values()->all();
    }

    /** Replays immutable events using when recorded in ERP. Current frozen requested amount is only exposed after prepare. */
    private function at(object $c,$events,string $exclusive):array
    {
        $state=$c->created_at<$exclusive?'draft':'not_created';$requested=0;$submitted=0;$confirmed=0;$received=0;$currency=null;
        foreach($events as $e){
            if($e->created_at>=$exclusive)continue;
            $state=$e->to_state;
            if($e->event_type==='prepare'){$requested=(int)$c->requested_minor;$currency=$c->currency;}
            if($e->event_type==='submit')$submitted=$requested;
            if($e->event_type==='confirm')$confirmed=(int)$e->amount_minor;
            if($e->event_type==='receive')$received+=(int)$e->amount_minor;
            if($e->event_type==='reverse_receipt')$received-=(int)$e->amount_minor;
        }
        $pending=in_array($state,['ready','submitted','acknowledged','disputed'],true)?$requested:0;
        return compact('state','currency','requested','submitted','confirmed','received','pending')+['due'=>$confirmed-$received];
    }

    public function totals(array $rows):array
    {
        $out=[];
        $fields=['opening_confirmed_due','opening_unconfirmed','period_prepared','period_submitted','period_confirmed','period_received','requested','confirmed','received','ending_confirmed_due','ending_unconfirmed','cash_received','offset_received'];
        foreach($rows as $r){
            $key=$r['currency']??'UNVERIFIED';$out[$key]??=['currency'=>$key,'count'=>0]+array_fill_keys($fields,0);
            $out[$key]['count']++;
            foreach($fields as $f)$out[$key][$f]+=$r[$f];
        }
        ksort($out);return array_values($out);
    }
}
