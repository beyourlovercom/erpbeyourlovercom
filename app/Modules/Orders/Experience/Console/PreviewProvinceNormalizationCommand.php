<?php

namespace App\Modules\Orders\Experience\Console;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Orders\Application\OrderManualFieldProtection;
use App\Modules\Orders\Application\OrderStatus;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Support\Countries\ProvinceStandard;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class PreviewProvinceNormalizationCommand extends Command
{
    protected $signature = 'orders:preview-province-normalization
        {--order-id= : Restrict to one ERP internal ID}
        {--apply : Apply only an exact reviewed unallocated-order plan}
        {--expect-plan= : SHA256 of the reviewed candidate plan}';

    protected $description = 'Preview or safely repair recognized province codes on unallocated pending Woo orders';

    public function handle(OrderManualFieldProtection $protection, AuditRecorder $audit): int
    {
        $counts = ['scanned' => 0, 'recognized' => 0, 'manual_protected' => 0, 'allocated_or_shipment' => 0, 'eligible' => 0];
        $countries = [];
        $targets = [];
        $query = $this->scope()->with(['address:id,order_id,country,province_state'])
            ->withExists(['fulfillmentAllocation', 'shipment', 'fulfillmentChildren']);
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
            $name = $this->candidate($address->country, $raw);
            if ($name === null) {
                continue;
            }
            $counts['recognized']++;
            $protected = $protection->forOrder($order);
            if (isset($protected['address.province_state']) || isset($protected['address.country'])) {
                $counts['manual_protected']++;
            } elseif ($order->fulfillment_allocation_exists || $order->shipment_exists || $order->fulfillment_children_exists
                || $order->fulfillment_parent_id || $order->fulfillment_origin_id || $order->allocation_frozen) {
                $counts['allocated_or_shipment']++;
            } else {
                $counts['eligible']++;
                $countries[$address->country] = ($countries[$address->country] ?? 0) + 1;
                $targets[] = [(int) $order->id, (int) $address->id, $address->country, $raw, $name];
            }
        }
        ksort($countries);
        $plan = hash('sha256', json_encode($targets, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $summary = ['mode' => $this->option('apply') ? 'apply' : 'read_only', ...$counts,
            'eligible_by_country' => $countries, 'plan_sha256' => $plan];
        if (! $this->option('apply')) {
            $this->line(json_encode($summary, JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }
        if (! hash_equals($plan, (string) $this->option('expect-plan'))) {
            $this->error('Candidate plan changed or was not approved; no writes.');

            return self::FAILURE;
        }
        // All-or-nothing, lock in deterministic ID order. Any drift aborts the whole batch.
        DB::transaction(function () use ($targets, $protection, $audit): void {
            foreach ($targets as [$orderId, $addressId, $country, $raw, $name]) {
                $order = $this->scope()->whereKey($orderId)->lockForUpdate()->first();
                if (! $order || $order->allocation_frozen || $order->fulfillment_parent_id || $order->fulfillment_origin_id
                    || $order->shipment()->exists() || $order->fulfillmentAllocation()->exists() || $order->fulfillmentChildren()->exists()) {
                    throw new RuntimeException('Fulfillment scope changed; transaction rolled back.');
                }
                $address = $order->address()->lockForUpdate()->first();
                $protected = $protection->forOrder($order);
                if (! $address || (int) $address->id !== $addressId || $address->country !== $country
                    || $address->getRawOriginal('province_state') !== $raw
                    || isset($protected['address.province_state']) || isset($protected['address.country'])
                    || $this->candidate($country, $raw) !== $name) {
                    throw new RuntimeException('Address protection or value changed; transaction rolled back.');
                }
                $address->province_state = $name;
                $address->save();
                $audit->record(AuditActor::system(AuditSource::InternalSystem), 'order.province_normalized', Order::class, $orderId,
                    before: ['country' => $country, 'province_state' => $raw],
                    after: ['country' => $country, 'province_state' => $name], reason: 'global_address_standard_v1');
            }
        });
        $this->line(json_encode([...$summary, 'applied' => count($targets)], JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }

    private function scope()
    {
        return Order::query()->where('order_status', OrderStatus::PendingShipment->value)
            ->whereNull('archived_at')->whereNull('operational_archived_at')
            ->whereHas('externalReferences', fn ($query) => $query->where('provider', 'woocommerce'));
    }

    private function candidate(?string $country, ?string $raw): ?string
    {
        if ($raw === null || ! preg_match('/^[A-Z0-9-]{1,12}$/D', trim($raw))) {
            return null;
        }
        $name = ProvinceStandard::forAddress($country, $raw);
        $code = ProvinceStandard::code($country, $name);
        $key = trim($raw);
        if ($country === 'DE' && preg_match('/^[A-Z]{2}$/D', $key)) {
            $key = 'DE-'.$key;
        }

        return $name !== $raw && $code === $key ? $name : null;
    }
}
