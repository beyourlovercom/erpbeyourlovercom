<?php

namespace App\Modules\Orders\Experience\Console;

use App\Modules\Orders\Application\OrderManualFieldProtection;
use App\Modules\Orders\Application\OrderStatus;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Support\Countries\ProvinceStandard;
use Illuminate\Console\Command;

final class PreviewProvinceNormalizationCommand extends Command
{
    protected $signature = 'orders:preview-province-normalization {--order-id= : Restrict to one ERP internal ID}';

    protected $description = 'Read-only inventory of pending Woo orders with a recognized legacy province code';

    public function handle(OrderManualFieldProtection $protection): int
    {
        $counts = ['scanned' => 0, 'recognized' => 0, 'manual_protected' => 0, 'allocated_or_shipment' => 0, 'eligible' => 0];
        $countries = [];
        $query = Order::query()->where('order_status', OrderStatus::PendingShipment->value)
            ->whereNull('archived_at')->whereNull('operational_archived_at')
            ->whereHas('externalReferences', fn ($query) => $query->where('provider', 'woocommerce'))
            ->with(['address:id,order_id,country,province_state'])
            ->withExists(['fulfillmentAllocation', 'shipment']);
        if ($this->option('order-id') !== null) {
            $id = (string) $this->option('order-id');
            if (! ctype_digit($id) || (int) $id < 1) {
                $this->error('Invalid order ID.');

                return self::INVALID;
            }
            $query->whereKey((int) $id);
        }
        foreach ($query->lazyById(100) as $order) {
            $counts['scanned']++;
            $address = $order->address;
            if ($address === null) {
                continue;
            }
            $raw = $address->getRawOriginal('province_state');
            // Historical inventory only expands exact short codes, not names or free text.
            if ($raw === null || ! preg_match('/^[A-Z0-9-]{1,12}$/D', trim($raw))) {
                continue;
            }
            $name = ProvinceStandard::forAddress($address->country, $raw);
            if ($name === $raw) {
                continue;
            }
            $counts['recognized']++;
            $protected = $protection->forOrder($order);
            if (isset($protected['address.province_state']) || isset($protected['address.country'])) {
                $counts['manual_protected']++;
            } elseif ($order->fulfillment_allocation_exists || $order->shipment_exists) {
                $counts['allocated_or_shipment']++;
            } else {
                $counts['eligible']++;
                $countries[$address->country] = ($countries[$address->country] ?? 0) + 1;
            }
        }
        ksort($countries);
        $this->line(json_encode(['mode' => 'read_only', ...$counts, 'eligible_by_country' => $countries], JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
