<?php

namespace App\Modules\Orders\Application;

use App\Modules\Identity\Application\DealerWorkspaceRegistry;
use App\Modules\Inventory\Application\Contracts\InventoryAvailabilityReader;

final class ChunyiWorkspaceInventory
{
    private const WAREHOUSES = ['US-NY' => '美东纽约仓', 'US-LA' => 'MorePlus 仓'];

    public function __construct(private readonly ChunyiWorkspaceQuote $quotes, private readonly InventoryAvailabilityReader $inventory) {}

    public function current(): array
    {
        $quote = $this->quotes->current();
        $products = collect($quote['rows'])->unique('product_id')->values();
        $warehouses = collect($this->inventory->activeWarehouses())->keyBy(fn ($w) => strtoupper($w['code']));
        $allowed = self::WAREHOUSES;
        if (DealerWorkspaceRegistry::requestKey() === 'mtzn') {
            $allowed = $warehouses->filter(fn ($w) => in_array((int) $w['id'], $quote['warehouse_ids'] ?? [], true))->mapWithKeys(fn ($w) => [strtoupper($w['code']) => $w['name'] ?? $w['code']])->all();
        }
        $availability = $this->inventory->forProductIds($products->pluck('product_id')->map(fn ($id) => (int) $id)->all());
        $rows = $products->map(function ($product) use ($warehouses, $availability, $allowed) {
            $byWarehouse = collect($availability[$product['product_id']] ?? [])->keyBy('warehouse_id');
            $stock = [];
            foreach ($allowed as $code => $label) {
                $warehouse = $warehouses->get($code);
                $cell = $warehouse ? $byWarehouse->get($warehouse['id']) : null;
                $reason = $cell['stock_gate_reason'] ?? null;
                $known = $cell && ($cell['can_auto_allocate'] ?? false) && isset($cell['quantity_available'])
                    && ! in_array($reason, ['provider_sku_not_synced', 'oms_sku_not_confirmed', 'stock_age_or_reservation_gate'], true);
                $stock[$code] = $known ? max(0, (int) $cell['quantity_available']) : null;
            }

            return ['sku' => $product['sku'], 'name' => $product['name'], 'stock' => $stock,
                'total' => ! $stock || in_array(null, $stock, true) ? null : array_sum($stock)];
        })->all();

        return ['warehouses' => array_map(fn ($code, $label) => ['code' => $code, 'name' => $label], array_keys($allowed), array_values($allowed)),
            'rows' => $rows, 'quote_revision' => $quote['revision'], 'as_of' => now('UTC')->toIso8601String(), 'message' => $quote['message']];
    }
}
