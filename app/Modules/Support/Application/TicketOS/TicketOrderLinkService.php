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

    public function verifyCustomerAndLink(User $actor,SupportTicket $ticket,Order $order,int $confirmedCustomerId,string $evidence):int
    {
        abort_unless(TicketWorkbenchAccess::allows($actor)&&$actor->can('customers.operate'),403);
        abort_if(blank($evidence)||mb_strlen($evidence)>1000,422,'请记录人工核对客户身份的依据。');
        return DB::transaction(function()use($actor,$ticket,$order,$confirmedCustomerId,$evidence):int{
            $ticket=SupportTicket::query()->lockForUpdate()->findOrFail($ticket->id);
            $order=Order::query()->findOrFail($order->id);
            abort_unless(TicketWorkbenchAccess::orderAllowed($actor,$order)&&$order->customer_id&&(int)$order->customer_id===$confirmedCustomerId,422,'订单与已核实客户不一致。');
            abort_unless(\App\Modules\Customers\Infrastructure\Models\Customer::query()->whereKey($confirmedCustomerId)->whereNull('archived_at')->exists(),422,'客户档案无效或已归档。');
            abort_unless($ticket->customer_id===null||(int)$ticket->customer_id===$confirmedCustomerId,409,'工单客户已变化，请刷新。');
            if($ticket->customer_id===null){
                abort_if(DB::table('support_ticket_order_links')->where('support_ticket_id',$ticket->id)->exists(),409,'历史工单关联异常，请核对。');
                $ticket->customer_id=$confirmedCustomerId;$ticket->save();
                $this->audit->record(AuditActor::user($actor,AuditSource::Web),'support_ticket.customer_verified',SupportTicket::class,$ticket->id,before:['customer_id'=>null],after:['customer_id'=>$confirmedCustomerId,'identity_evidence'=>$evidence],reason:'ticket_os.customer_identity_verified');
            }
            return $this->link($actor,$ticket,$order);
        });
    }

    public function link(User $actor, SupportTicket $ticket, Order $order): int
    {
        abort_unless($actor->is_active && $actor->can('customers.view') && $actor->can('customers.operate') && $actor->can('orders.view'), 403);

        return DB::transaction(function () use ($actor, $ticket, $order): int {
            $ticket = SupportTicket::query()->lockForUpdate()->findOrFail($ticket->id);
            $order = Order::query()->findOrFail($order->id);
            KolOrderAccessScope::authorize($actor, $order);
            abort_unless($ticket->customer_id !== null && $order->customer_id !== null
                && (int) $ticket->customer_id === (int) $order->customer_id, 422, '工单与订单客户不一致或尚未确认客户。');

            $query = DB::table('support_ticket_order_links')->where('support_ticket_id', $ticket->id)->where('order_id', $order->id);
            $existing = $query->value('id');
            if ($existing !== null) {
                return (int) $existing;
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
