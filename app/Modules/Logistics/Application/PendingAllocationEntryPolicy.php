<?php

namespace App\Modules\Logistics\Application;

use App\Modules\Orders\Application\WooCommerceStatus;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Database\Eloquent\Builder;

final class PendingAllocationEntryPolicy
{
    /** Woo statuses remain fully synchronized; this gates pending allocation only. */
    public function constrain(Builder $query): Builder
    {
        return $query->whereDoesntHave('originalFulfillmentChildren')->where(function (Builder $payment): void {
            $payment->where('order_kind', '!=', 'customer')
                ->orWhere(function (Builder $nonWoo): void {
                    $nonWoo->where('source_type', '!=', 'woocommerce')
                        ->whereDoesntHave('externalReferences', fn (Builder $reference) => $reference->where('provider', 'woocommerce'));
                })->orWhereHas('financials', fn (Builder $financial) => $financial
                ->whereIn('provider_order_status', WooCommerceStatus::PAID_STATUSES)->whereNotNull('paid_at'));
        })->where(function (Builder $eligible): void {
            // Staff may return a paid completed order for review, but cannot
            // override the payment evidence required for Woo customer orders.
            $eligible->where('workflow_status', 'pending_allocation')
                ->orWhere(function (Builder $ordinary): void {
                    // KOL fulfillment orders require no manager approval or date cutoff.
                    $ordinary->where('order_kind', 'kol_fulfillment')
                        ->orWhere('fulfillment_role', 'replacement')
                        ->orWhere(function (Builder $customer): void {
                            $customer->where('order_kind', 'customer')
                                ->where(function (Builder $sources): void {
                                    $sources->where(function (Builder $woo): void {
                                        $woo->where('source_type', 'woocommerce')
                                            ->whereHas('financials', fn (Builder $financial) => $financial->where('provider_order_status', 'processing'));
                                    })->orWhereIn('source_type', ['manual', 'manual_other', 'collaboration']);
                                });
                        });
                });
        });
    }

    /** Read-only list preview: evaluate the same SQL policy once for the page. */
    public function eligibleIdsForPreview(array $ids): array
    {
        return $ids === [] ? [] : $this->constrain(Order::query())->whereKey($ids)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    public function allows(Order $order): bool
    {
        return $this->constrain(Order::query())->whereKey($order->getKey())->exists();
    }

    public function assertAllowed(Order $order): void
    {
        abort_unless($this->allows($order), 409, '订单未达到待分仓准入条件。');
    }
}
