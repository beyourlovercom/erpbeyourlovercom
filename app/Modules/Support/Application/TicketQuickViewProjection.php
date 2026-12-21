<?php
namespace App\Modules\Support\Application;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Support\Infrastructure\Models\SupportTicket;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Projection common to authorized Mail and report callers. Callers retain their own access checks. */
final class TicketQuickViewProjection
{
    public function __construct(private readonly SupportMailTimeline $timeline) {}

    public function detail(User $actor, SupportTicket $ticket, Collection $orders, bool $allowNotes, bool $allowMail): array
    {
        $id=(int)$ticket->id;
        $notes=$allowNotes?DB::table('support_ticket_notes')->where('support_ticket_id',$id)->orderByDesc('id')->limit(3)->get(['body','created_at'])
            ->map(fn($note)=>['text'=>mb_substr((string)$note->body,0,500),'date'=>$note->created_at])->all():[];
        $timeline=$allowMail?$this->timeline->detail($actor,$id,$orders->isNotEmpty()):null;
        return ['id'=>$id,'number'=>$ticket->ticket_number,'subject'=>$ticket->subject,'status'=>$ticket->status,
            'priority'=>$ticket->priority,'assignee'=>$ticket->assignee?->name,
            'orders'=>$orders->map(fn($order)=>['id'=>(int)$order->id,'number'=>$order->external_order_number ?: ($order->erp_order_id ?: $order->internal_order_number)])->values()->all(),
            'notes'=>$notes,
            'conversation'=>$timeline?array_intersect_key($timeline,array_flip(['total','inboundTotal','acceptedReplyTotal','waiting'])):null,
            'url'=>route('ticket-os.show',$ticket,false)];
    }
}
