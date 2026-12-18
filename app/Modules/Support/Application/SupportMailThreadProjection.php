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
            && Schema::hasColumn('support_mail_index', 'thread_projected_at');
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

    public function suggestionFor(User $actor, string $mailbox, string $id): ?array
    {
        if (!$this->enabled() || !app(SupportMailTimeline::class)->availableTo($actor)
            || $mailbox !== SupportTriageAccess::mailbox()) return null;
        $mail = DB::table('support_mail_index')->where('id', $id)->where('direction', 'inbox')
            ->first(['thread_parent_id', 'thread_conflicted', 'received_at', 'subject']);
        if (!$mail || !$mail->thread_parent_id || $mail->thread_conflicted) return null;
        $parent = DB::table('support_mail_index')->where('id', $mail->thread_parent_id)->where('direction', 'inbox')
            ->where('received_at', '<=', $mail->received_at)->first(['id', 'thread_conflicted']);
        if (!$parent || $parent->thread_conflicted) return null;
        $links = DB::table('mail_business_links')->where('mailbox', $mailbox);
        // Any former manual unlink is a durable veto. Existing links belong to the manual workflow.
        if ((clone $links)->where('message', $id)->where('object_type', 'support_ticket')->exists()) return null;
        $tickets = (clone $links)->where('message', $parent->id)->where('object_type', 'support_ticket')
            ->whereNull('removed_at')->distinct()->limit(2)->pluck('object_id');
        if ($tickets->count() !== 1) return null;
        $ticket = SupportTicket::query()->whereKey($tickets->first())
            ->whereIn('status', CustomerSupportProjection::PENDING_STATUSES)->first(['id','subject','status']);
        if (!$ticket) return null;
        $orderIds = DB::table('support_ticket_order_links')->where('support_ticket_id', $ticket->id)->distinct()->limit(2)->pluck('order_id');
        if ($orderIds->count() !== 1) return null;
        $order = Order::query()->whereKey($orderIds->first())->first();
        if (!$order || $order->fulfillment_parent_id || $order->archived_at || !TicketWorkbenchAccess::orderAllowed($actor, $order)) return null;
        $otherOrders = (clone $links)->where('message', $id)->where('object_type', 'order')->whereNull('removed_at')
            ->where('object_id', '<>', $order->id)->exists();
        if ($otherOrders) return null;
        preg_match_all('/#([A-Za-z0-9][A-Za-z0-9-]{3,59})/', (string) $mail->subject, $claimed);
        foreach ($claimed[1] as $claimedNumber) {
            if (strcasecmp($claimedNumber, (string) $order->external_order_number) !== 0) return null;
        }
        return [
            'ticketNumber' => $ticket->ticket_number, 'subject' => $ticket->subject, 'status' => $ticket->status,
            'url' => '/ticket-os/'.$ticket->id, 'basis' => 'existing_reply_chain', 'automatic' => false,
        ];
    }
}
