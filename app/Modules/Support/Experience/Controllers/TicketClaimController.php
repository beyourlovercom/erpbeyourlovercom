<?php

namespace App\Modules\Support\Experience\Controllers;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Support\Application\TicketOS\ClaimLedger;
use App\Modules\Support\Infrastructure\Models\SupportTicket;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class TicketClaimController
{
    private function actor(Request $request,bool $write=false): User
    {
        abort_unless(config('ticket_os.enabled'),404);
        $actor=$request->user();
        abort_unless($actor instanceof User && ClaimLedger::allows($actor,$write),403);
        return $actor;
    }

    public function index(Request $request):Response
    {
        $actor=$this->actor($request);
        $f=$request->validate([
            'kind'=>['nullable',Rule::in(['factory','logistics'])],
            'state'=>['nullable',Rule::in(['draft','ready','submitted','acknowledged','disputed','confirmed','partial','settled','rejected'])],
            'q'=>['nullable','string','max:150'],
            'overdue'=>['nullable','boolean'],
            'warehouse_id'=>['nullable','integer','min:1'],
        ]);
        $q=DB::table('support_claims as c')->join('orders as o','o.id','=','c.root_order_id')
            ->where('o.order_kind','customer')->whereNull('o.deleted_at')
            ->when(!$actor->can('system.permissions.manage'),fn($q)=>$q->whereNull('o.archived_at'));
        if(!empty($f['kind']))$q->where('c.kind',$f['kind']);
        if(!empty($f['state']))$q->where('c.state',$f['state']);
        if(!empty($f['warehouse_id']))$q->where('c.warehouse_id',$f['warehouse_id']);
        if(!empty($f['overdue']))$q->whereDate('c.deadline','<',now('Asia/Shanghai')->toDateString())->whereNotIn('c.state',['settled','rejected']);
        if(filled($f['q']??null))$q->where(fn($x)=>$x->where('c.counterparty_name','like','%'.$f['q'].'%')->orWhere('o.erp_order_id','like','%'.$f['q'].'%'));
        $rows=$q->select(['c.id','c.kind','c.counterparty_name','c.state','c.currency','c.requested_minor','c.confirmed_minor','c.received_minor','c.deadline','o.erp_order_id as root_number'])->orderByDesc('c.id')->paginate(30)->withQueryString();
        return Inertia::render('Customers/Support/Claims',['claims'=>$rows,'filters'=>$f,'today'=>now('Asia/Shanghai')->toDateString()]);
    }

    public function show(Request $request,int $claim,ClaimLedger $ledger):Response
    {
        $actor=$this->actor($request);
        $c=$ledger->claim($actor,$claim);
        $snapshot=json_decode($c->identity_snapshot,true,512,JSON_THROW_ON_ERROR);
        // Keep private evidence internal; do not expose hashes or unrelated finance records.
        $fields=['id','root_order_id','support_ticket_id','kind','counterparty_name','state','currency','net_minor','requested_minor','confirmed_minor','received_minor','other_recovery_minor','responsibility_bps','deadline','evidence_reference'];
        $view=array_intersect_key((array)$c,array_flip($fields));
        return Inertia::render('Customers/Support/ClaimDetail',[
            'claim'=>$view,'identity'=>$snapshot,
            'costs'=>DB::table('support_claim_costs')->where('claim_id',$claim)->orderBy('id')->get()->map(fn($r)=>['id'=>$r->id,'amount_minor'=>$r->amount_minor,'currency'=>$r->currency,'source'=>json_decode($r->source_snapshot,true,512,JSON_THROW_ON_ERROR)]),
            'events'=>DB::table('support_claim_events')->where('claim_id',$claim)->orderByDesc('id')->get(['id','event_type','from_state','to_state','amount_minor','receipt_reference','receipt_method','occurred_on','evidence_reference','actor_id','reverses_event_id']),
            'candidates'=>$c->state==='draft'?$ledger->candidates($actor,$c):[],
            'canOperate'=>ClaimLedger::allows($actor,true),'canReverse'=>ClaimLedger::allows($actor,true)&&$actor->can('system.permissions.manage'),'today'=>now('Asia/Shanghai')->toDateString(),
        ]);
    }

    public function store(Request $request,SupportTicket $ticket,ClaimLedger $ledger):RedirectResponse
    {
        $actor=$this->actor($request,true);
        try {$id=$ledger->create($actor,$ticket,$request->all());}
        catch(UniqueConstraintViolationException){abort(409,'该追偿身份已存在，请刷新后查看原记录。');}
        return redirect()->route('ticket-os.claims.show',$id);
    }

    public function event(Request $request,int $claim,ClaimLedger $ledger):RedirectResponse
    {
        $actor=$this->actor($request,true);
        try {$ledger->event($actor,$claim,$request->all());}
        catch(UniqueConstraintViolationException){abort(409,'费用、凭证或操作编号已登记，请核对原记录。');}
        return redirect()->route('ticket-os.claims.show',$claim);
    }
}
