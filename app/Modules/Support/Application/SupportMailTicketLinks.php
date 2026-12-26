<?php

namespace App\Modules\Support\Application;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Orders\Application\KolOrderAccessScope;
use App\Modules\Orders\Application\OrderKind;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Support\Infrastructure\Models\SupportTicket;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Associates projected Support mail without editing or exposing email on tickets. */
final class SupportMailTicketLinks
{
    /** Caller authorizes exact Vita and locks the mail index row with a revision check. */
    public function run(User $user, string $mailbox, string $message, array $input): array
    {
        abort_unless($user->hasPermission('customers.view'), 403);
        $targets = SupportTicket::query()->with('customer:id,name');
        $scope = compact('mailbox', 'message') + ['object_type' => 'support_ticket'];
        $links = DB::table('mail_business_links')->where($scope)->whereNull('removed_at');
        $op = $input['op'];
        if (in_array($op, ['search', 'add', 'replace'], true)) {
            abort_unless($user->can('orders.view'), 403);
            $rawTerm=trim($input['query'] ?? '');
            $term = ltrim($rawTerm, '#');
            $ticketNumber=$op==='search' && preg_match('/^#([1-9][0-9]{0,9})$/D',$rawTerm,$ticketMatch) ? (int)$ticketMatch[1] : null;
            $canonical="COALESCE(NULLIF(orders.external_order_number,''),orders.erp_order_id)";
            abort_if($term === '', 422, '请输入订单号。');
            abort_unless(config('ticket_os.enabled') && config('ticket_os.support_mail_integration_enabled')
                && Schema::hasTable('support_ticket_order_links'), 503, '订单与工单的关联尚未启用。');
            $orders = Order::query()->whereNull('archived_at')->whereNull('fulfillment_parent_id')
                ->where('order_kind', OrderKind::Customer->value)
                ->where(KolOrderAccessScope::scopeFilters($user, []));
            if ($op === 'search') {
                // Search is read-only. Return the canonical order number for the
                // chosen candidate; writes still re-check the exact order.
                $eligible = $orders->join('support_ticket_order_links as ticket_order', 'ticket_order.order_id', '=', 'orders.id')
                    ->whereColumn('ticket_order.support_ticket_id', 'support_tickets.id')
                    ->where(fn ($query) => $query->whereNull('support_tickets.customer_id')
                        ->orWhereColumn('support_tickets.customer_id', 'orders.customer_id'))
                    ->whereRaw($canonical." IS NOT NULL AND ".$canonical." <> ''");
                $eligible->where(function ($query) use ($term,$ticketNumber,$canonical): void {
                    if (strlen($term) >= 3) {
                        $escaped = strtr(strtolower($term), ['!' => '!!', '%' => '!%', '_' => '!_']);
                        $query->where(fn($q)=>$q->whereRaw("LOWER(orders.external_order_number) LIKE ? ESCAPE '!'", ['%'.$escaped.'%'])
                            ->orWhereRaw("LOWER(orders.erp_order_id) LIKE ? ESCAPE '!'", ['%'.$escaped.'%']));
                    } else {
                        $query->where(fn($q)=>$q->where('orders.external_order_number',$term)->orWhere('orders.erp_order_id',$term));
                    }
                    if ($ticketNumber!==null && config('ticket_os.public_ticket_numbers_enabled')) {
                        $query->orWhere('support_tickets.public_ticket_number',$ticketNumber);
                    }
                });
                $targets->select('support_tickets.*')
                    ->addSelect(['matched_order_number' => (clone $eligible)->selectRaw($canonical)
                        ->orderByRaw('CASE WHEN LOWER('.$canonical.') = ? THEN 0 ELSE 1 END', [strtolower($term)])
                        ->orderByDesc('orders.id')->limit(1)])
                    ->whereExists((clone $eligible)->select('orders.id'));
            } else {
                $matches = $orders->whereRaw($canonical.' = ?',[$term])->limit(2)->get();
                abort_if($matches->count() > 1, 422, '订单号不唯一，请核对原订单。');
                abort_if($matches->isEmpty(), 404);
                $order = $matches->first();
                KolOrderAccessScope::authorize($user, $order);
                $targets->whereIn('id', DB::table('support_ticket_order_links')
                    ->where('order_id', $order->id)->select('support_ticket_id'));
                $targets->where(function ($query) use ($order): void {
                    $query->whereNull('customer_id');
                    if ($order->customer_id !== null) $query->orWhere('customer_id', $order->customer_id);
                });
            }
        }
        if ($op === 'search') {
            $targets->limit(20);
        } else {
            if (in_array($op, ['add', 'remove', 'replace'], true)) {
                abort_unless($user->hasPermission('customers.operate'), 403);
                $ids = $input['ids'];
                $selected = (clone $targets)->whereKey($ids)->orderBy('id')->lockForUpdate()->get();
                abort_unless($selected->count() === count($ids), 404);
                if (($input['candidate_only'] ?? false) === true) {
                    abort_unless(count($ids) === 1 && $selected->every(fn ($ticket) => in_array($ticket->status, CustomerSupportProjection::PENDING_STATUSES, true)),
                        409, '候选工单已完结。');
                    // The existing ticket-order service serializes mutations on the same ticket row.
                    $currentOrders=DB::table('support_ticket_order_links')->where('support_ticket_id',$selected->first()->id)
                        ->lockForUpdate()->pluck('order_id')->unique()->values();
                    abort_unless($currentOrders->count() === 1 && (int)$currentOrders->first() === (int)$order->id,
                        409, '候选工单订单已改变。');
                }
                if ($op === 'replace') {
                    abort_unless(count($ids) === 1, 422, '一次只能改派到一个工单。');
                    $existing = (clone $links)->distinct()->pluck('object_id');
                    abort_unless($existing->count() === 1, 409, '没有唯一原工单；请刷新或逐条解除后再关联。');
                    if ((int) $existing->first() !== $selected->first()->id) {
                        (clone $links)->update(['removed_by' => $user->id, 'removed_at' => now()]);
                    }
                }
                foreach ($selected as $ticket) {
                    $link = (clone $links)->where('object_id', $ticket->id);
                    if ($op === 'remove') {
                        $link->update(['removed_by' => $user->id, 'removed_at' => now()]);
                    } elseif (!$link->exists()) {
                        DB::table('mail_business_links')->insert($scope + [
                            'object_id' => $ticket->id, 'actor_id' => $user->id, 'linked_at' => now(),
                        ]);
                    }
                }
            }
            $targets->whereIn('id', $links->select('object_id'));
        }
        $tickets = $targets->orderByDesc('id')->get();
        $projection = app(SupportMailTimeline::class);
        $viewable = $projection->viewableTicketIds($user, $tickets->modelKeys());
        $counts = $projection->counts($user, $mailbox, $viewable);
        return $tickets->map(fn (SupportTicket $ticket) => [
            'id' => $ticket->id,
            'number' => $ticket->ticket_number,
            'customer' => $ticket->customer?->name,
            'date' => $ticket->opened_at?->format('Y-m-d'),
            'status' => $ticket->status,
            'url' => $ticket->customer_id !== null
                ? route('customers.support-tickets.show', [$ticket->customer_id, $ticket->id])
                : route('ticket-os.show', $ticket),
        ] + ($op === 'search' ? ['orderNumber' => $ticket->getAttribute('matched_order_number')] : [])
            + (in_array($ticket->id, $viewable, true)
            ? ['subject' => $ticket->subject, 'mailCount' => (int) ($counts[$ticket->id] ?? 0)]
            : []))->all();
    }
}
