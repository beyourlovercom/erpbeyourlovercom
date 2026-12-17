<?php

namespace App\Modules\Support\Application\TicketOS;

use App\Modules\Identity\Application\DealerAccountAccess;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Orders\Application\OrderKind;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Support\Infrastructure\Models\SupportTicket;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

final class LostParcelRegister
{
    public const TABLE = 'ticket_os_lost_parcels';

    public function actor(?User $actor, bool $write = false): User
    {
        abort_unless(config('ticket_os.simple_operations_enabled'), 404);
        abort_unless(TicketWorkbenchAccess::allows($actor) && !DealerAccountAccess::external($actor)
            && $actor->can('logistics.view'), 403);
        abort_if($write && !$actor->can('customers.operate'), 403);
        return $actor;
    }

    public function rows(User $actor): Builder
    {
        return DB::table(self::TABLE)
            ->join('orders', 'orders.id', '=', self::TABLE.'.order_id')
            ->where('orders.order_kind', OrderKind::Customer->value)
            ->when(!$actor->can('system.permissions.manage'), fn (Builder $q) => $q->whereNull('orders.archived_at'));
    }

    public function register(User $actor, int $ticketId, string $orderNumber, string $trackingNumber): void
    {
        try {
            DB::transaction(function () use ($actor, $ticketId, $orderNumber, $trackingNumber): void {
                $ticket = SupportTicket::query()->lockForUpdate()->findOrFail($ticketId);
                $checkedOrderNumber = trim($orderNumber);
                $orderIds = DB::table('support_ticket_order_links')->where('support_ticket_id', $ticketId)->pluck('order_id');
                $orders = Order::query()->whereIn('id', $orderIds)
                    ->where('customer_id', $ticket->customer_id)->where('order_kind', OrderKind::Customer->value)
                    ->where('external_order_number', $checkedOrderNumber)->limit(2)->lockForUpdate()->get();
                abort_unless($orders->count() === 1, 422, '工单必须已关联一个具有该完整客户订单号的原始订单。');
                $order = $orders->first();
                abort_unless($order->external_order_number === $checkedOrderNumber && TicketWorkbenchAccess::orderAllowed($actor, $order), 422, '无法确认该客户订单。');
                $shipment = $order->shipment()->lockForUpdate()->first();
                $key = $this->key($trackingNumber);
                abort_unless($shipment && $shipment->warehouse_id && $shipment->shipped_at
                    && $key !== '' && $key === $this->key((string) $shipment->tracking_number), 422, '运单须匹配该订单已发货的原始运单，并有明确发货仓。');
                $otherTrackings = $order->shipmentAttempts()->whereNotNull('shipped_at')->whereNotNull('tracking_number')
                    ->limit(51)->pluck('tracking_number');
                abort_if($otherTrackings->count() > 50 || $otherTrackings->contains(fn ($t) => $this->key($t) !== $key), 422, '存在不同历史运单，请先核实原始丢件运单。');
                $existing = DB::table(self::TABLE)->where('shipment_id', $shipment->id)->lockForUpdate()->first();
                if ($existing) {
                    abort_unless((int) $existing->support_ticket_id === $ticketId
                        && hash_equals($existing->tracking_key, $key), 409, '该运单已登记，请使用原记录。');
                    return;
                }
                DB::table(self::TABLE)->insert([
                    'support_ticket_id' => $ticketId, 'order_id' => $order->id, 'shipment_id' => $shipment->id,
                    'warehouse_id' => $shipment->warehouse_id, 'order_number' => $order->external_order_number,
                    'tracking_number' => $shipment->tracking_number, 'tracking_key' => $key, 'status' => 'open',
                    'recorded_by' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            abort(409, '该运单已登记，请使用原记录。');
        }
    }

    public function complete(User $actor, int $id): void
    {
        $row = $this->rows($actor)->where(self::TABLE.'.id', $id)->first([self::TABLE.'.id']);
        abort_unless($row, 404);
        DB::table(self::TABLE)->where('id', $id)->where('status', 'open')->update([
            'status' => 'completed', 'completed_by' => $actor->id, 'completed_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function key(string $tracking): string
    {
        $normalized = strtoupper(preg_replace('/[\s-]+/u', '', trim($tracking)) ?? '');
        return $normalized === '' ? '' : hash('sha256', $normalized);
    }
}
