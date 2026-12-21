<?php

namespace App\Modules\Support\Application;

use App\Modules\Identity\Application\SupportTriageAccess;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Orders\Application\KolOrderAccessScope;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Support\Application\TicketOS\TicketWorkbenchAccess;
use App\Modules\Support\Infrastructure\Models\SupportTicket;
use Illuminate\Support\Facades\DB;

final class SupportMailTicketPreview
{
    public function __construct(private readonly SupportMailTicketLinks $links, private readonly SupportMailTimeline $timeline) {}

    private function allowed(User $actor, string $mailbox): bool
    {
        return $mailbox===SupportTriageAccess::mailbox() && SupportTriageAccess::allows($actor)
            && $this->timeline->availableTo($actor);
    }

    /** Obtain real association state only after caller authorized this mail detail. */
    public function snapshot(User $actor, string $mailbox, string $message): ?array
    {
        if (!$this->allowed($actor,$mailbox)) return null;
        return DB::transaction(function () use ($actor,$mailbox,$message) {
            $row=DB::table('support_mail_index')->where('id',$message)->where('direction','inbox')->first();
            if (!$row) return null;
            $active=$this->links->run($actor,$mailbox,$message,['op'=>'list']);
            $visible=$this->timeline->viewableTicketIds($actor,array_map(fn($t)=>(int)$t['id'],$active));
            $tickets=array_values(array_map(fn($t)=>array_intersect_key($t,array_flip(['id','number','subject','status','url','mailCount'])),
                array_filter($active,fn($t)=>in_array((int)$t['id'],$visible,true))));
            $restricted=count($tickets)!==count($active);
            $manual=!$restricted && $actor->hasPermission('customers.operate');
            $suggestions=!$restricted && app(SupportMailThreadProjection::class)->enabled();
            return ['tickets'=>$tickets,'revision'=>(int)$row->revision,
                'restricted'=>$restricted,'manualLinksEnabled'=>$manual,'manualCreateEnabled'=>$manual && SupportMailManualTicket::allowed($actor,$mailbox),
                'suggestionsEnabled'=>$suggestions,'canManageTickets'=>$suggestions && $manual,
                'suggestion'=>$suggestions && !$tickets ? app(SupportMailThreadProjection::class)->suggestionsFor($actor,$mailbox,$message) : null];
        });
    }

    /** Preview only an active link of the currently authorized Support inbox message. */
    public function detail(User $actor,string $mailbox,string $message,int $id): array
    {
        abort_unless($this->allowed($actor,$mailbox),403);
        abort_unless(DB::table('support_mail_index')->where('id',$message)->where('direction','inbox')->exists(),404);
        abort_unless(DB::table('mail_business_links')->where(['mailbox'=>$mailbox,'message'=>$message,'object_type'=>'support_ticket','object_id'=>$id])
            ->whereNull('removed_at')->exists(),403);
        abort_unless(in_array($id,$this->timeline->viewableTicketIds($actor,[$id]),true),403);
        $ticket=SupportTicket::query()->with('assignee:id,name')->findOrFail($id);
        $ids=DB::table('support_ticket_order_links')->where('support_ticket_id',$id)->pluck('order_id')->unique();
        $orders=Order::query()->with('fulfillmentParent')->whereIn('id',$ids)->get();
        abort_unless($ids->isNotEmpty() && $orders->count()===$ids->count(),403);
        foreach ($orders as $order) {
            abort_unless(TicketWorkbenchAccess::orderAllowed($actor,$order),403);
            KolOrderAccessScope::authorize($actor,$order);
        }
        $notes=DB::table('support_ticket_notes')->where('support_ticket_id',$id)->orderByDesc('id')->limit(3)->get(['body','created_at'])
            ->map(fn($note)=>['text'=>mb_substr((string)$note->body,0,500),'date'=>$note->created_at])->all();
        $timeline=$this->timeline->detail($actor,$id,true);
        return ['id'=>$id,'number'=>$ticket->ticket_number,'subject'=>$ticket->subject,'status'=>$ticket->status,
            'priority'=>$ticket->priority,'assignee'=>$ticket->assignee?->name,
            'orders'=>$orders->map(fn($order)=>['id'=>(int)$order->id,'number'=>$order->external_order_number ?: ($order->erp_order_id ?: $order->internal_order_number)])->values()->all(),
            'notes'=>$notes,
            'conversation'=>$timeline ? array_intersect_key($timeline,array_flip(['total','inboundTotal','acceptedReplyTotal','waiting'])) : null,
            'url'=>route('ticket-os.show',$ticket,false)];
    }
}
