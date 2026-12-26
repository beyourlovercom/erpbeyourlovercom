<?php

namespace App\Modules\Support\Application;

use App\Modules\Identity\Application\SupportTriageAccess;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Support\Application\TicketOS\TicketWorkbenchAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Read-only projection of active links, inbox index and explicitly observed reply receipts. */
final class SupportMailTimeline
{
    public function availableTo(User $actor): bool
    {
        return config('ticket_os.support_mail_integration_enabled')
            && TicketWorkbenchAccess::allows($actor)
            && SupportTriageAccess::allows($actor)
            && Schema::hasTable('support_mail_index')
            && Schema::hasTable('mail_business_links');
    }

    private function active(string $mailbox): Builder
    {
        return DB::table('mail_business_links as links')
            ->join('support_mail_index as mail', 'mail.id', '=', 'links.message')
            ->where('links.mailbox', $mailbox)->where('links.object_type', 'support_ticket')
            ->whereNull('links.removed_at')->where('mail.direction', 'inbox');
    }

    private function explicitUnboundIds(User $actor, array $ids): array
    {
        if (!$this->availableTo($actor)) return [];
        return DB::table('support_tickets')->whereIn('id',$ids)->whereNull('customer_id')
            ->where('source_provider','support_mail_unbound')
            ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('support_ticket_order_links')->whereColumn('support_ticket_id','support_tickets.id'))
            ->whereIn('id',$this->active(SupportTriageAccess::mailbox())->select('links.object_id'))
            ->pluck('id')->map(fn($id)=>(int)$id)->all();
    }

    public function viewableTicketIds(User $actor, array $ids): array
    {
        if ($ids === [] || !$this->availableTo($actor) || !Schema::hasTable('support_ticket_order_links')) return [];
        $links = DB::table('support_ticket_order_links')->whereIn('support_ticket_id', $ids)
            ->get(['support_ticket_id', 'order_id'])->groupBy('support_ticket_id');
        $orders = Order::query()->with('fulfillmentParent')->whereIn('id', $links->flatten(1)->pluck('order_id')->unique())
            ->get()->keyBy('id');
        $bound = $links->filter(fn ($group) => $group->every(fn ($link) => isset($orders[$link->order_id])
            && TicketWorkbenchAccess::orderAllowed($actor, $orders[$link->order_id])))
            ->keys()->map(fn ($id) => (int) $id)->all();
        return array_values(array_unique([...$bound,...$this->explicitUnboundIds($actor,$ids)]));
    }

    private function accepted(User $actor, string $mailbox): ?Builder
    {
        if (!app(SupportReplyReceipts::class)->enabledFor($actor, $mailbox)) return null;
        return $this->active($mailbox)->join('support_reply_receipts as reply', function ($join): void {
            $join->on('reply.mailbox', '=', 'links.mailbox')->on('reply.source_message_id', '=', 'mail.id');
        })->where('reply.actor_id', $actor->id)->whereNotNull('reply.accepted_at')
            ->whereColumn('reply.accepted_at', '>=', 'mail.received_at');
    }

    public function counts(User $actor, string $mailbox, array $tickets): array
    {
        if ($tickets === [] || !$this->availableTo($actor) || $mailbox !== SupportTriageAccess::mailbox()) return [];
        $counts = $this->active($mailbox)->whereIn('links.object_id', $tickets)->groupBy('links.object_id')
            ->selectRaw('links.object_id, count(distinct mail.id) as count')->pluck('count', 'object_id')->all();
        $accepted = $this->accepted($actor, $mailbox);
        if ($accepted) {
            foreach ($accepted->whereIn('links.object_id', $tickets)->groupBy('links.object_id')
                ->selectRaw('links.object_id, count(distinct reply.job_id) as count')->pluck('count', 'object_id') as $ticket => $count) {
                $counts[$ticket] = (int) ($counts[$ticket] ?? 0) + (int) $count;
            }
        }
        return $counts;
    }

    public function detail(User $actor, int $ticket, bool $hasVisibleOrder): ?array
    {
        if (!$this->availableTo($actor) || (!$hasVisibleOrder && !in_array($ticket,$this->explicitUnboundIds($actor,[$ticket]),true))) return null;
        $mailbox = SupportTriageAccess::mailbox();
        $query = $this->active($mailbox)->where('links.object_id', $ticket);
        $inboundTotal = (clone $query)->distinct()->count('mail.id');
        $inbound = $query->select(['mail.id', 'mail.subject', 'mail.received_at', 'mail.direction'])
            ->distinct()->orderByDesc('mail.received_at')->orderByDesc('mail.id')->limit(50)
            ->get()->map(fn ($row) => ['id' => $row->id, 'subject' => $row->subject,
                'receivedAt' => (int) $row->received_at, 'direction' => $row->direction,
                'url' => route('mail.workspace.show', ['mailbox'=>$mailbox,'message'=>$row->id])])->all();
        $accepted = $this->accepted($actor, $mailbox);
        $acceptedTotal = 0;
        $outbound = [];
        if ($accepted) {
            $accepted->where('links.object_id', $ticket);
            $acceptedTotal = (clone $accepted)->distinct()->count('reply.job_id');
            $outbound = $accepted->select(['reply.job_id', 'reply.source_message_id', 'reply.actor_id', 'reply.accepted_at', 'mail.subject'])
                ->distinct()->orderByDesc('reply.accepted_at')->orderByDesc('reply.job_id')->limit(50)->get()
                ->map(fn ($row) => ['id' => 'reply:'.$row->job_id, 'sourceId' => $row->source_message_id,
                    'actorId' => (int) $row->actor_id, 'subject' => $row->subject,
                    'receivedAt' => (int) $row->accepted_at, 'direction' => 'sent',
                    'url' => route('mail.workspace.show', ['mailbox'=>$mailbox,'message'=>$row->source_message_id])])->all();
        }
        $entries = array_merge($inbound, $outbound);
        usort($entries, static fn ($a, $b) => ($b['receivedAt'] <=> $a['receivedAt'])
            ?: (($a['direction'] === 'sent') <=> ($b['direction'] === 'sent')) ?: strcmp($b['id'], $a['id']));
        $latest = $entries[0]['direction'] ?? null;
        // Historical outbound messages have no reliable reply source. Do not infer that
        // silence means no reply; show the evidence boundary in the UI.
        $waiting = $latest === 'sent' ? 'customer_reply_unconfirmed'
            : ($latest === 'inbox' ? ($acceptedTotal > 0 ? 'newer_customer_mail' : 'reply_history_unknown') : 'unknown');
        return ['total' => $inboundTotal + $acceptedTotal, 'inboundTotal' => $inboundTotal,
            'acceptedReplyTotal' => $acceptedTotal, 'waiting' => $waiting,
            'entries' => array_slice($entries, 0, 50)];
    }
}
