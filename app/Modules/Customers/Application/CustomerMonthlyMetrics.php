<?php

namespace App\Modules\Customers\Application;

use Illuminate\Support\Facades\DB;

final class CustomerMonthlyMetrics
{
    /** @return array{total_customers:int,new_this_month:int,orders_this_month:int,revenue_this_month:array} */
    public function snapshot(): array
    {
        $now = now();
        $monthStart = $now->copy()->startOfMonth()->toDateString();
        $monthEnd = $now->copy()->endOfMonth()->toDateString();

        $totalCustomers = DB::table('customers')->whereNull('archived_at')->count();
        $newThisMonth = DB::table('customers')
            ->whereNull('archived_at')
            ->whereDate('created_at', '>=', $monthStart)
            ->whereDate('created_at', '<=', $monthEnd)
            ->count();
        $ordersThisMonth = DB::table('orders')
            ->where('order_kind', 'customer')
            ->whereNotNull('customer_id')
            ->whereDate('order_date', '>=', $monthStart)
            ->whereDate('order_date', '<=', $monthEnd)
            ->count();
        $revenueThisMonth = DB::table('orders')
            ->join('order_items', 'order_items.order_id', '=', 'orders.id')
            ->where('orders.order_kind', 'customer')
            ->whereNotNull('orders.customer_id')
            ->whereDate('orders.order_date', '>=', $monthStart)
            ->whereDate('orders.order_date', '<=', $monthEnd)
            ->selectRaw('COALESCE(orders.currency, \'USD\') as currency')
            ->selectRaw('COALESCE(SUM(order_items.line_revenue), 0) as revenue')
            ->groupBy('currency')
            ->orderBy('currency')
            ->get()
            ->map(fn (object $row): array => ['currency' => $row->currency, 'revenue' => (float) $row->revenue])
            ->values()->all();

        return [
            'total_customers' => $totalCustomers,
            'new_this_month' => $newThisMonth,
            'orders_this_month' => $ordersThisMonth,
            'revenue_this_month' => $revenueThisMonth,
        ];
    }
}
