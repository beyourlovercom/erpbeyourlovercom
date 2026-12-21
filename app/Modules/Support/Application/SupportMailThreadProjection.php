<?php

namespace App\Modules\Support\Application;

use App\Modules\Identity\Application\SupportTriageAccess;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Support\Application\TicketOS\TicketWorkbenchAccess;
use App\Modules\Support\Infrastructure\Models\SupportTicket;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Opaque reply-chain evidence only. Matching must never make an unverified header authoritative. */
final class SupportMailThreadProjection
{
    public function enabled(): bool
    {
        return config('support_triage.thread_suggestions') === true
            && Schema::hasColumn('support_mail_index', 'thread_projected_at')
            && Schema::hasColumn('support_mail_index', 'thread_conflicted');
    }

    public function accept(array $rows): array
    {
        $ids = array_column($rows, 'id');
        return DB::transaction(function () use ($ids, $rows) {
            $table = DB::table('support_mail_index');
            $indexed = (clone $table)->whereIn('id', $ids)->where('direction', 'inbox')->orderBy('id')->lockForUpdate()
                ->get(['id', 'thread_parent_id', 'thread_projected_at', 'thread_conflicted'])->keyBy('id');
            // ACK only after the existing v1 index recorded every child, so the producer can safely retry.
            abort_unless($indexed->count() === count($ids), 409, '邮件索引尚未全部到达，请重试。');
            foreach ($rows as $row) {
                $id = $row['id'];
                $parent = $row['parent_id'];
                $old = $indexed[$id];
                if ($old->thread_projected_at !== null) {
                    if (!$old->thread_conflicted && $old->thread_parent_id !== $parent) {
                        (clone $table)->where('id', $id)->update(['thread_conflicted' => true]);
                    }
                    continue;
                }
                (clone $table)->where('id', $id)->update(['thread_parent_id' => $parent, 'thread_projected_at' => now()]);
            }
            return ['version' => 2, 'accepted' => $ids];
        });
    }

    public function suggestionFor(User $actor, string $mailbox, string $id, bool $confirm = false): ?array
    {
        if (!$this->enabled() || !app(SupportMailTimeline::class)->availableTo($actor)
            || $mailbox !== SupportTriageAccess::mailbox() || !Schema::hasTable('support_ticket_order_links')) return null;
        $mail = DB::table('support_mail_index')->where('id', $id)->where('direction', 'inbox')
            ->first(['thread_parent_id', 'thread_conflicted', 'received_at', 'subject', 'revision']);
        if (!$mail || !$mail->thread_parent_id || $mail->thread_conflicted) return null;
        $parentQuery = DB::table('support_mail_index')->where('id', $mail->thread_parent_id)->where('direction', 'inbox')
            ->where('received_at', '<=', $mail->received_at);
        if ($confirm) $parentQuery->lockForUpdate();
        $parent = $parentQuery->first(['id', 'thread_conflicted']);
        if (!$parent || $parent->thread_conflicted) return null;
        $links = DB::table('mail_business_links')->where('mailbox', $mailbox);
        // Any former manual unlink is a durable veto. Existing links belong to the manual workflow.
        if ((clone $links)->where('message', $id)->where('object_type', 'support_ticket')->exists()) return null;
        $parentLinks = (clone $links)->where('message', $parent->id)->where('object_type', 'support_ticket')
            ->whereNull('removed_at')->orderBy('id');
        if ($confirm) $parentLinks->lockForUpdate();
        $parentRows = $parentLinks->limit(1001)->pluck('object_id');
        if ($parentRows->count() > 1000) return null;
        $tickets = $parentRows->unique()->values();
        if ($tickets->count() !== 1) return null;
        $ticket = SupportTicket::query()->whereKey($tickets->first())
            ->whereIn('status', CustomerSupportProjection::PENDING_STATUSES)->first();
        if (!$ticket) return null;
        $orderIds = DB::table('support_ticket_order_links')->where('support_ticket_id', $ticket->id)->distinct()->limit(2)->pluck('order_id');
        if ($orderIds->count() !== 1) return null;
        $order = Order::query()->whereKey($orderIds->first())->first();
        if (!$order || $order->fulfillment_parent_id || $order->archived_at || !$order->external_order_number
            || !TicketWorkbenchAccess::orderAllowed($actor, $order)
            || ($ticket->customer_id !== null && (int)$ticket->customer_id !== (int)$order->customer_id)
            || !$this->canonicalUnique($order)) return null;
        $otherOrders = (clone $links)->where('message', $id)->where('object_type', 'order')->whereNull('removed_at')
            ->where('object_id', '<>', $order->id)->exists();
        if ($otherOrders) return null;
        preg_match_all('/(?<![A-Za-z0-9#])#([A-Za-z0-9][A-Za-z0-9-]{3,59})(?![A-Za-z0-9_-])/', (string) $mail->subject, $claimed);
        foreach ($claimed[1] as $claimedNumber) {
            if ($claimedNumber !== (string)$order->external_order_number && $claimedNumber !== (string)$order->erp_order_id) return null;
        }
        return [
            'orderNumber' => $order->external_order_number, 'basis' => 'existing_reply_chain', 'automatic' => false,
            'revision' => (int)$mail->revision, 'canConfirm' => $actor->hasPermission('customers.operate'),
            'requiresChoice' => false, 'truncated' => false,
            'candidates' => [['id'=>$ticket->id, 'ticketNumber'=>$ticket->ticket_number, 'subject'=>$ticket->subject,
                'status'=>$ticket->status, 'url'=>'/ticket-os/'.$ticket->id]],
        ];
    }

    /** Exact subject reference is untrusted: present choices, never create or write a link. */
    public function orderSuggestionsFor(User $actor, string $mailbox, string $id): ?array
    {
        if (!$this->enabled() || $mailbox !== SupportTriageAccess::mailbox()
            || !app(SupportMailTimeline::class)->availableTo($actor)
            || !Schema::hasTable('support_ticket_order_links')) return null;
        $mail = DB::table('support_mail_index')->where('id', $id)->where('direction', 'inbox')
            ->first(['subject', 'thread_conflicted', 'revision']);
        if (!$mail || $mail->thread_conflicted) return null;

        // Keep the complete token; no substring, fuzzy, or suffix-stripping match.
        preg_match_all('/(?<![A-Za-z0-9#])#([A-Za-z0-9][A-Za-z0-9-]{3,59})(?![A-Za-z0-9_-])/', (string) $mail->subject, $found);
        $numbers = array_values(array_unique($found[1]));
        if (count($numbers) !== 1) return null;
        $number = $numbers[0];

        $links = DB::table('mail_business_links')->where('mailbox', $mailbox)->where('message', $id);
        // Manual additions and revocations always win, including after replay.
        if ((clone $links)->where('object_type', 'support_ticket')->exists()) return null;
        $orders = Order::query()->where(fn ($q) => $q->where('external_order_number', $number)->orWhere('erp_order_id', $number))
            ->where('order_kind', \App\Modules\Orders\Application\OrderKind::Customer->value)
            ->whereNull('archived_at')->whereNull('fulfillment_parent_id')->limit(2)->get();
        if ($orders->count() !== 1) return null;
        $order = $orders->first();
        if (!$order->external_order_number || ($order->external_order_number !== $number && $order->erp_order_id !== $number)
            || !TicketWorkbenchAccess::orderAllowed($actor, $order) || !$this->canonicalUnique($order)
            || (clone $links)->where('object_type', 'order')->whereNull('removed_at')->where('object_id', '<>', $order->id)->exists()) return null;

        $relations = DB::table('support_ticket_order_links');
        $candidates = SupportTicket::query()
            ->whereIn('id', (clone $relations)->where('order_id', $order->id)->select('support_ticket_id'))
            // A mail reference to one order must not expose an unrelated order through the ticket.
            ->whereNotIn('id', (clone $relations)->where('order_id', '<>', $order->id)->select('support_ticket_id'))
            ->where(function ($query) use ($order) {
                $query->whereNull('customer_id');
                if ($order->customer_id !== null) $query->orWhere('customer_id', $order->customer_id);
            })
            ->whereIn('status', CustomerSupportProjection::PENDING_STATUSES)
            ->orderByDesc('id')->limit(21)->get();
        if ($candidates->isEmpty()) return null;

        return [
            'orderNumber' => $order->external_order_number, 'basis' => 'exact_order_number', 'automatic' => false,
            'revision' => (int) $mail->revision, 'canConfirm' => $actor->hasPermission('customers.operate'),
            'requiresChoice' => $candidates->count() > 1, 'truncated' => $candidates->count() > 20,
            'candidates' => $candidates->take(20)->map(fn (SupportTicket $ticket) => [
                'id' => $ticket->id, 'ticketNumber' => $ticket->ticket_number, 'subject'=>$ticket->subject, 'status' => $ticket->status,
                'url' => '/ticket-os/'.$ticket->id,
            ])->values()->all(),
        ];
    }

    private function canonicalUnique(Order $order): bool
    {
        return Order::query()->where('external_order_number',$order->external_order_number)
            ->where('order_kind',\App\Modules\Orders\Application\OrderKind::Customer->value)
            ->whereNull('archived_at')->whereNull('fulfillment_parent_id')->limit(2)->pluck('id')->count() === 1;
    }

    /** Prefer an explicit archive reply-chain, otherwise an exact stored order identifier. */
    public function suggestionsFor(User $actor, string $mailbox, string $id, bool $confirm = false): ?array
    {
        if (!$this->enabled() || $mailbox !== SupportTriageAccess::mailbox()
            || !app(SupportMailTimeline::class)->availableTo($actor)) return null;
        $mail = DB::table('support_mail_index')->where('id',$id)->where('direction','inbox')
            ->first(['thread_parent_id','thread_conflicted']);
        if (!$mail || $mail->thread_conflicted) return null;
        // Do not fall back to a potentially conflicting subject if a thread parent exists.
        return $mail->thread_parent_id
            ? $this->suggestionFor($actor,$mailbox,$id,$confirm)
            : $this->orderSuggestionsFor($actor,$mailbox,$id);
    }
}
