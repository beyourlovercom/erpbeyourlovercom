<?php

namespace App\Modules\Orders\Application;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Support\Application\TicketOS\TicketWorkbenchAccess;
use App\Modules\Support\Infrastructure\Models\SupportTicket;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Read-only, bounded projection for the shared ERP order drawer. Caller retains showAny's ACL. */
final class OrderQuickViewProjection
{
    public function for(User $actor, Order $order, string $statusLabel, string $sourceLabel, ?Order $authority = null): array
    {
        $derived = $order->order_kind === OrderKind::FulfillmentDerived;
        $customerOrder = ($authority ?? $order)->order_kind === OrderKind::Customer;
        // The existing order-cost detail is protected by analysis.view; no accounting facts
        // are inferred from shipment status, Woo status or a price calculation.
        $financeAllowed = ! $derived && $customerOrder && $actor->can('analysis.view')
            && ! $order->externalReferences()->where('provider', 'historical_logistics')->exists();
        // Customer email is already available to authorized customer-order operators;
        // KOL only sees the contact details of its own authorized order, not customer email.
        $contactAllowed = $customerOrder ? $actor->can('customers.view') : $actor->can('kol.view');
        $addressColumns = ['id','order_id','country','province_state'];
        if ($contactAllowed) $addressColumns = [...$addressColumns, 'recipient_name','phone','city','address_line_1','address_line_2','postal_code', ...($customerOrder ? ['email'] : [])];
        $order->loadMissing([
            'shipment:id,order_id,warehouse_id,carrier,service,tracking_number,shipped_at',
            'shipment.warehouse:id,name',
            'address:'.implode(',', $addressColumns),
        ]);
        if ($financeAllowed) $order->loadMissing('financials:id,order_id,currency,merchandise_list_amount,discount_amount,shipping_revenue,tax_collected,amount_paid,refund_amount,paid_at');
        if ($contactAllowed && $customerOrder) $order->loadMissing('customer:id,name,email');
        $currency = preg_match('/^[A-Z]{3}$/D', (string) $order->currency) ? (string) $order->currency : null;
        $financials = $financeAllowed ? $order->financials : null;
        $facts = $financials && $currency !== null && strtoupper((string) $financials->currency) === $currency
            ? $financials : null;
        $columns = ['sku', 'source_sku', 'final_sku', 'product_summary', 'quantity'];
        if ($financeAllowed) $columns[] = 'line_revenue';
        $items = $order->items()->orderBy('id')->limit(51)->get($columns);
        $address = $order->address;
        $tickets = [];
        $ticketsMore = false;
        if (TicketWorkbenchAccess::orderAllowed($actor, $order) && Schema::hasTable('support_ticket_order_links')) {
            $ids = DB::table('support_ticket_order_links')->where('order_id', $order->id)->distinct()->orderBy('support_ticket_id')
                ->limit(11)->pluck('support_ticket_id');
            $ticketsMore = $ids->count() > 10;
            $tickets = SupportTicket::query()->whereIn('id', $ids->take(10))->orderBy('id')->get()
                ->map(fn (SupportTicket $ticket) => ['id' => (int) $ticket->id, 'number' => $ticket->ticket_number, 'status' => $ticket->status])->all();
        }
        return [
            'number' => $derived ? ($order->erp_order_id ?: $order->internal_order_number) : ($order->external_order_number ?: ($order->erp_order_id ?: $order->internal_order_number)),
            'date' => $order->order_date?->format('Y-m-d'),
            'status' => $order->order_status->value,
            'status_label' => $statusLabel,
            'source' => $order->source_type->value,
            'source_label' => $sourceLabel,
            'country' => $address?->country,
            'region' => $address?->province_state,
            'warehouse' => $order->shipment?->warehouse?->name,
            'carrier' => $order->shipment?->carrier,
            'service' => $order->shipment?->service,
            'tracking' => $order->shipment?->tracking_number,
            'shipped_at' => $order->shipment?->shipped_at?->toIso8601String(),
            'currency' => $currency,
            'payment' => $facts?->paid_at ? (((float) ($facts->refund_amount ?? 0)) > 0 ? 'paid_with_refund' : 'paid') : null,
            'items' => $items->take(50)->map(fn ($item) => [
                'sku' => $item->final_sku ?: ($item->sku ?: $item->source_sku),
                'summary' => (string) $item->product_summary,
                'quantity' => (int) $item->quantity,
                ...($financeAllowed ? ['subtotal' => $currency ? $item->line_revenue : null] : []),
            ])->values(),
            'more' => $items->count() > 50,
            'amounts' => $financeAllowed ? [
                'subtotal' => $facts?->merchandise_list_amount,
                'discount' => $facts?->discount_amount,
                'shipping' => $facts?->shipping_revenue,
                'tax' => $facts?->tax_collected,
                'paid' => $facts?->amount_paid,
            ] : null,
            'contact' => $contactAllowed ? [
                'name' => ($customerOrder ? $order->customer?->name : null) ?: $address?->recipient_name,
                'email' => $customerOrder ? ($address?->email ?: $order->customer?->email) : null,
                'recipient' => $address?->recipient_name,
                'address' => $address ? array_values(array_filter([
                    $address->address_line_1, $address->address_line_2, $address->city,
                    $address->province_state, $address->postal_code, $address->country,
                ], fn ($value) => filled($value))) : [],
                'phone' => $address?->phone,
            ] : null,
            'tickets' => $tickets,
            'tickets_more' => $ticketsMore,
        ];
    }
}
