<?php

namespace App\Modules\Orders\Application;

use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Database\Eloquent\Builder;

/** Read-only business-order projection; never copy package data to the root. */
final class CollaborationShipmentTracking
{
    public static function valid(Builder $shipment): Builder
    {
        return $shipment->whereNotNull('tracking_number')
            ->whereRaw("TRIM(REPLACE(REPLACE(REPLACE(tracking_number, CHAR(9), ''), CHAR(10), ''), CHAR(13), '')) <> ''");
    }

    /** Apply the same root/active-package predicate to counts, filters and searches. */
    public static function whereMatching(Builder $orders, ?callable $match = null): Builder
    {
        $shipment = static function (Builder $query) use ($match): void {
            self::valid($query);
            if ($match !== null) {
                $match($query);
            }
        };

        return $orders->where(fn (Builder $family) => $family
            ->whereHas('shipment', $shipment)
            ->orWhereHas('collaborationTrackingChildren.shipment', $shipment));
    }

    public static function whereCarrier(Builder $orders, string $value): Builder
    {
        $match = fn (Builder $shipment) => $shipment->where('carrier', 'like', "%{$value}%");

        return $orders->where(fn (Builder $family) => $family
            ->where(fn (Builder $tracked) => self::whereMatching($tracked, $match))
            ->orWhere(fn (Builder $untracked) => $untracked
                ->whereDoesntHave('shipment', fn (Builder $shipment) => self::valid($shipment))
                ->whereDoesntHave('collaborationTrackingChildren.shipment', fn (Builder $shipment) => self::valid($shipment))
                ->whereHas('shipment', $match)));
    }

    public static function forOrder(Order $order): array
    {
        $order->loadMissing(['shipment', 'collaborationTrackingChildren.shipment']);
        $shipments = collect([$order->shipment])->concat($order->collaborationTrackingChildren->pluck('shipment'));
        return self::fromShipments($shipments, $order->shipment?->carrier);
    }

    /** Caller holds the root lock; lock eligible child identities and shipment rows before validation. */
    public static function lockedForOrder(Order $order): array
    {
        $children = $order->collaborationTrackingChildren()->lockForUpdate()->get();
        $shipments = collect([$order->shipment()->lockForUpdate()->first()]);
        foreach ($children as $child) {
            $shipments->push($child->shipment()->lockForUpdate()->first());
        }

        return self::fromShipments($shipments, $shipments->first()?->carrier);
    }

    private static function fromShipments(iterable $shipments, ?string $fallbackCarrier): array
    {
        $numbers = [];
        $carriers = [];
        foreach ($shipments as $shipment) {
            $number = trim((string) $shipment?->tracking_number, " \t\r\n");
            if ($number === '') {
                continue;
            }
            $numbers[] = $number;
            if (filled($shipment->carrier)) {
                $carriers[] = $shipment->carrier;
            }
        }
        $numbers = array_values(array_unique($numbers));
        $carriers = array_values(array_unique($carriers));

        return [
            'tracking_numbers' => $numbers,
            'carriers' => $carriers,
            'tracking_number' => $numbers === [] ? null : implode(' / ', $numbers),
            'carrier' => $carriers === [] ? ($numbers === [] ? $fallbackCarrier : null) : implode(' / ', $carriers),
        ];
    }
}
