<?php

namespace App\Modules\Support\Application\TicketOS;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Orders\Application\KolOrderAccessScope;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Support\Infrastructure\Models\SupportTicket;
use Illuminate\Support\Facades\DB;

/** Internal service. No route or menu exposed until full resource-scope review. */
final class TicketOrderLinkService
{
    public function __construct(private readonly AuditRecorder $audit) {}

    public function link(User $actor, SupportTicket $ticket, Order $order): int
    {
        abort_unless(TicketWorkbenchAccess::allows($actor) && $actor->can('customers.operate'), 403);

        return DB::transaction(function () use ($actor, $ticket, $order): int {
            $ticket = SupportTicket::query()->lockForUpdate()->findOrFail($ticket->id);
            $order = Order::query()->findOrFail($order->id);
            abort_unless(TicketWorkbenchAccess::orderAllowed($actor, $order), 404);
            KolOrderAccessScope::authorize($actor, $order);
            $root = (int) ($order->fulfillment_parent_id ?? $order->id);

            $query = DB::table('support_ticket_order_links')->where('support_ticket_id', $ticket->id);
            $existing = (clone $query)->where('order_id', $order->id)->value('id');
            if ($existing !== null) return (int) $existing;

            if ($ticket->customer_id !== null) {
                abort_unless($order->customer_id !== null && (int) $ticket->customer_id === (int) $order->customer_id,
                    422, '工单与订单不属于同一客户。');
            } else {
                // A guest ticket is anchored by an order family, never by guest contact data.
                $linkedRoots = (clone $query)->join('orders as linked_orders', 'linked_orders.id', '=', 'support_ticket_order_links.order_id')
                    ->selectRaw('DISTINCT COALESCE(linked_orders.fulfillment_parent_id, linked_orders.id) as root_id')->pluck('root_id');
                abort_unless($linkedRoots->isEmpty() || ($linkedRoots->count() === 1 && (int) $linkedRoots->first() === $root),
                    422, '只能关联同一个原始订单及其履约子单。');
                // The first link of an order-only ticket is always its canonical root.
                abort_if($linkedRoots->isEmpty() && (int) $order->id !== $root, 422, '请先从原始订单创建或关联工单。');
            }

            $id = DB::table('support_ticket_order_links')->insertGetId([
                'support_ticket_id' => $ticket->id, 'order_id' => $order->id, 'linked_by' => $actor->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record(AuditActor::user($actor, AuditSource::Web), 'support_ticket.order_linked', SupportTicket::class, $ticket->id,
                after: ['link_id' => $id, 'order_id' => $order->id], reason: 'ticket_os.explicit_order_link');

            return (int) $id;
        });
    }
}
