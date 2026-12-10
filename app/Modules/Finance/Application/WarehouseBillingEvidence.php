<?php

namespace App\Modules\Finance\Application;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/** Whitelist only operational/fee evidence; never persist customer PII. */
final class WarehouseBillingEvidence
{
    public static function identity(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }
        $s = trim((string) $value);

        return preg_match('/^[A-Za-z0-9._-]{1,100}$/D', $s) ? $s : null;
    }

    public static function money(mixed $value): ?string
    {
        if (! is_string($value) && ! is_float($value) && ! is_int($value)) {
            return null;
        }
        $s = (string) $value;

        return preg_match('/^\d{1,8}(?:\.\d{1,4})?$/D', $s) ? bcadd($s, '0', 4) : null;
    }

    public static function dateTime(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $d = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));

        return $d && $d->format('Y-m-d H:i:s') === $value ? $value : null;
    }

    public static function projectOrder(array $raw): array
    {
        $id = self::identity($raw['orderId'] ?? null);
        $no = self::identity($raw['orderNO'] ?? null);
        $status = $raw['status'] ?? null;
        $list = $raw['shipmentList'] ?? [];
        if (! $id || ! $no || ! is_int($status) || ! is_array($list) || ! array_is_list($list)) {
            throw new RuntimeException('BILLING_API_ORDER_UNTRUSTED');
        }
        $shipments = [];
        foreach ($list as $s) {
            if (! is_array($s)) {
                throw new RuntimeException('BILLING_API_SHIPMENT_UNTRUSTED');
            }
            $fees = $s['feesDetail'] ?? null;
            if (is_string($fees)) {
                $fees = json_decode($fees, true);
            }
            $fees = is_array($fees) ? $fees : [];
            $tracking = self::identity($s['trackingNumber'] ?? null);
            $outbound = self::identity($s['outboundNO'] ?? null);
            $shipment = self::identity($s['shipmentId'] ?? null);
            $warehouseMatches = (string) ($s['warehouseId'] ?? '') === '1265864414750314497';
            $date = self::dateTime($s['shippedTime'] ?? null);
            $rate = self::money($s['shippingRate'] ?? null);
            $fee = self::money($fees['shippingCharge'] ?? null);
            $handling = self::money($fees['fulfillCharge'] ?? null);
            $total = self::money($s['rate'] ?? null);
            $state = $warehouseMatches && $tracking && $outbound && $shipment
                ? ($status === 4 && ($s['outboundStatus'] ?? null) === 4 && $date ? 'shipped' :
                    (in_array($status, [2, 3], true) && in_array($s['outboundStatus'] ?? null, [0, 2, 3], true) && ! $date ? 'labelled' : 'unverified'))
                : 'unverified';
            $shipping = $rate !== null && $fee !== null && bccomp($rate, $fee, 4) === 0 && bccomp($rate, '0', 4) > 0 ? $rate : null;
            $items = [];
            foreach (is_array($s['productList'] ?? null) ? $s['productList'] : [] as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $sku = self::identity($item['omsSku'] ?? null);
                $qty = $item['qty'] ?? null;
                if ($sku && is_numeric($qty) && (int) $qty == $qty && $qty > 0 && $qty <= 100000) {
                    $items[] = ['sku' => $sku, 'qty' => (int) $qty];
                }
            }
            $shipments[] = ['shipment_id' => $shipment, 'tracking' => $tracking, 'outbound' => $outbound, 'state' => $state,
                'shipped_at' => $date, 'carrier_id' => self::identity($s['carrierId'] ?? null), 'items' => $items,
                'shipping_rate' => $rate, 'shipping_charge' => $fee, 'shipping' => $shipping,
                'handling' => $handling, 'rate' => $total, 'outbound_status' => is_int($s['outboundStatus'] ?? null) ? $s['outboundStatus'] : null,
                'label_status' => is_int($s['labelStatus'] ?? null) ? $s['labelStatus'] : null];
        }

        return ['id' => $id, 'order_no' => $no, 'status' => $status, 'created_at' => self::dateTime($raw['orderDate'] ?? null), 'shipments' => $shipments];
    }
}
