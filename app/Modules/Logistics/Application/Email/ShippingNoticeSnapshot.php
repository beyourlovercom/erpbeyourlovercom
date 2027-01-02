<?php

namespace App\Modules\Logistics\Application\Email;

use App\Modules\Logistics\Application\OverseaShipmentCompletion;
use App\Modules\Logistics\Application\OverseaWarehouseReviewService;
use App\Modules\Logistics\Infrastructure\Models\Shipment;
use App\Modules\Orders\Application\OrderKind;
use App\Modules\Orders\Infrastructure\Models\Order;
use DomainException;
use Illuminate\Support\Facades\DB;

final class ShippingNoticeSnapshot
{
    /** Only the physically distinct fulfillment's rows; never whole split root. */
    public static function forShipment(Shipment $shipment): array
    {
        $order = Order::query()->withTrashed()->with(['items.sourceProduct', 'items.product', 'address', 'financials', 'externalReferences', 'kol', 'customer'])->find($shipment->order_id);
        if (! $order || $order->activeFulfillmentChildren()->exists()) {
            throw new DomainException('PACKAGE_IDENTITY_UNVERIFIED');
        }
        $root = $order->fulfillment_parent_id ? Order::query()->withTrashed()->with(['address', 'financials', 'externalReferences', 'kol', 'customer'])->find($order->fulfillment_parent_id) : $order;
        if (! $root || ! in_array($root->order_kind, [OrderKind::Customer, OrderKind::KolFulfillment], true)
            || $order->fulfillment_role === Order::SUPERSEDED_FULFILLMENT_ROLE
            || self::blocked($root) || self::blocked($order)
            || $order->externalReferences->contains('provider', 'historical_logistics') || $root->externalReferences->contains('provider', 'historical_logistics')
            || ! in_array((string) $shipment->shipment_status, ['pending', 'shipped', 'completed'], true)) {
            throw new DomainException('ORDER_NOT_ELIGIBLE');
        }
        // One root identity. An explicit recipient on a KOL order may not
        // contradict the linked influencer's actual contact address.
        $address = trim((string) $root->address?->email);
        if ($root->order_kind === OrderKind::KolFulfillment) {
            if (! $root->kol_id || ! $root->kol || $root->kol->archived_at !== null) {
                throw new DomainException('RECIPIENT_UNVERIFIED');
            }
            $known = trim((string) $root->kol->contact_email);
            if ($address !== '' && strcasecmp($address, $known) !== 0) {
                throw new DomainException('RECIPIENT_CONFLICT');
            }
            $recipient = $address !== '' ? $address : $known;
        } else {
            if ($root->kol_id) {
                throw new DomainException('ORDER_NOT_ELIGIBLE');
            }
            if ($root->source_type?->value === 'woocommerce') {
                $refs = $root->externalReferences->where('provider', 'woocommerce')->where('connection_key', (string) config('services.woocommerce.connection_key', 'beyourlover.com'))->values();
                if ($refs->count() !== 1 || ! ctype_digit((string) $refs->first()->reference)) {
                    throw new DomainException('ORDER_IDENTITY_UNVERIFIED');
                }
            }
            // Order-bound address is authoritative. Do not guess from a mutable
            // customer directory if the actual order recipient is absent.
            $recipient = $address;
        }
        if (! filter_var($recipient, FILTER_VALIDATE_EMAIL) || strlen($recipient) > 254) {
            throw new DomainException('RECIPIENT_UNVERIFIED');
        }
        $recipient = strtolower($recipient);
        $number = ltrim(trim((string) ($root->external_order_number ?: ($root->erp_order_id ?: $root->internal_order_number))), '#');
        if (! preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:\/\-]{0,127}\z/D', $number)) {
            throw new DomainException('ORDER_NUMBER_UNVERIFIED');
        }
        $tracking = trim((string) $shipment->tracking_number);
        $carrier = trim((string) $shipment->carrier);
        $warehouse = $shipment->warehouse()->first();
        $domestic = $warehouse && ($warehouse->is_domestic || strtoupper(trim((string) $warehouse->code)) === 'FACTORY');
        if (! $warehouse || (! $domestic && OverseaWarehouseReviewService::canonicalWarehouseCode($warehouse->code) === null)
            || ! self::clean($carrier, 120)) {
            throw new DomainException('CARRIER_UNVERIFIED');
        }
        $link = ShippingNoticeTracking::link($carrier, $tracking, $domestic);
        if (! $link) {
            throw new DomainException('TRACKING_INVALID');
        }
        $items = [];
        foreach ($order->items->sortBy('id') as $row) {
            if ((int) $row->quantity <= 0) {
                continue;
            }
            // Prefer actual purchased/source SKU, never a warehouse final SKU.
            $sku = trim((string) ($row->source_sku ?: $row->sku));
            if (! self::clean($sku, 180)) {
                throw new DomainException('PACKAGE_ITEMS_UNVERIFIED');
            }
            $name = trim((string) ($row->source_product_summary ?: $row->product_summary));
            // A canonical website product title is an exact source backup, not
            // a generated translation or warehouse/customs material name.
            if (! self::english($name)) {
                $sourceProductId = $row->fulfillmentSourceProductId();
                $p = $sourceProductId === (int) $row->sourceProduct?->id ? $row->sourceProduct : ($sourceProductId === (int) $row->product?->id ? $row->product : null);
                $title = trim((string) $p?->name);
                $name = $p?->woocommerce_product_id && self::english($title) ? $title : $sku;
            }
            $items[] = ['name' => $name, 'sku' => $sku, 'quantity' => (int) $row->quantity, 'id' => (int) $row->id];
        }
        if (! $items || count($items) > 200) {
            throw new DomainException('PACKAGE_ITEMS_UNVERIFIED');
        }
        $key = (string) config('app.key');
        if ($key === '') {
            throw new DomainException('IDENTITY_KEY_UNAVAILABLE');
        }
        $rootId = (int) $root->id;
        $generation = self::generation($shipment);
        $data = ['root_order_id' => $rootId, 'fulfillment_order_id' => (int) $order->id, 'shipment_id' => (int) $shipment->id, 'generation' => $generation,
            'warehouse_id' => (int) $warehouse->id, 'recipient' => $recipient, 'order_number' => '#'.$number,
            'carrier_name' => $link['carrier_name'], 'actual_carrier' => $carrier, 'tracking_number' => $tracking, 'tracking_url' => $link['tracking_url'], 'items' => $items];
        $data['fingerprint'] = hash_hmac('sha256', json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $key);
        // Same tracking number under one root is one physical carrier package;
        // correction/replay never causes a second notice for that number.
        $data['package_instance'] = hash_hmac('sha256', $shipment->id.'|'.$generation, $key);
        $data['package_key'] = hash_hmac('sha256', $rootId.'|'.strtoupper($tracking), $key);

        // Append scope classification after the legacy package fingerprint so
        // existing receipt identity hashes remain unchanged.
        $data['order_type'] = $root->order_kind->value;
        $data['logistics_channel'] = ShippingNoticeScope::channel($carrier, $tracking);

        return $data;
    }

    /** A genuinely explicit prior physical reshipment is a new package;
     * ordinary tracking corrections/reopened drafts never create generations. */
    public static function generation(Shipment $shipment): int
    {
        $resets = DB::table('audit_records')->where('entity_id', (string) $shipment->id)
            ->whereIn('action', ['shipment.reshipped', 'logistics.review_decided'])->orderByDesc('id')->get(['id', 'before', 'after']);
        foreach ($resets as $r) {
            $before = json_decode($r->before ?? '{}', true);
            $after = json_decode($r->after ?? '{}', true);
            if (filled($before['shipped_at'] ?? null) && ($after['shipment_status'] ?? null) === 'pending' && blank($after['tracking_number'] ?? null)) {
                return (int) $r->id;
            }
        }

        return 0;
    }

    private static function blocked(Order $o): bool
    {
        return OverseaShipmentCompletion::blocksTerminal($o) || $o->fulfillment_role === Order::SUPERSEDED_FULFILLMENT_ROLE
            || in_array($o->workflow_status, ['returned', 'out_of_stock'], true)
            || (float) ($o->financials?->refund_amount ?? 0) > 0;
    }

    private static function clean(string $s, int $max): bool
    {
        return $s !== '' && mb_strlen($s) <= $max && ! preg_match('/[\x00-\x1F\x7F]/u', $s);
    }

    private static function english(string $s): bool
    {
        return self::clean($s, 300) && preg_match('/[A-Za-z]/', $s) && ! preg_match('/[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}]/u', $s);
    }
}
