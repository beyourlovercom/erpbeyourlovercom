<?php

namespace App\Modules\Logistics\Application\ShipOut;

use App\Modules\Logistics\Application\OverseaFiles\WarehouseOrderReference;
use App\Modules\Logistics\Application\WarehouseFinalSkuResolver;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Products\Application\VerifiedOmsProductIdentityResolver;
use App\Support\Countries\UsStateStandard;
use RuntimeException;

/**
 * Pure DTO from an existing Dede-approved, US-LA ERP order. Not a dispatch action.
 * Reuses authoritative ERP OrderAddress, OrderItem, Product OS alias and warehouse identity.
 */
final class ShipOutOutboundPayloadFactory
{
    public function __construct(
        private readonly WarehouseOrderReference $references,
        private readonly VerifiedOmsProductIdentityResolver $identity,
        private readonly WarehouseFinalSkuResolver $finalSkus,
    ) {}

    /** @return array<string,mixed> */
    public function fromApprovedOrder(
        Order $order, string $providerWarehouseId, string $shipDate,
        string $mode = '9', ?array $label = null, ?array $allowedModesOverride = null
    ): array
    {
        $payment = app(\App\Modules\Logistics\Application\FulfillmentPaymentGate::class)->evaluateDispatch($order);
        if (! $payment['allowed']) {
            throw new RuntimeException(strtoupper($payment['reason_code']));
        }
        $order->loadMissing(['shipment.warehouse', 'shipment.overseaReview', 'address', 'items']);
        $shipment = $order->shipment;
        $review = $shipment?->overseaReview;

        if ($order->originalFulfillmentChildren()->exists()
            || $order->order_status?->value !== 'pending_shipment'
            || $shipment?->shipment_status !== 'pending' || $shipment?->shipped_at !== null
            || strcasecmp(trim((string) ($shipment?->warehouse?->code ?? '')), 'US-LA') !== 0
            || $review?->status !== 'approved'
            || (int) $review->reviewed_warehouse_id !== (int) $shipment->warehouse_id
            || ! $review->reviewed_by || ! $review->reviewed_at
            || $shipment->carrier !== 'USPS'
            || trim((string) ($shipment->tracking_number ?? '')) !== ''
            || trim($providerWarehouseId) === '') {
            throw new RuntimeException('SHIPOUT_ERP_APPROVAL_OR_WAREHOUSE_BLOCKED');
        }
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $shipDate)) {
            throw new RuntimeException('SHIPOUT_SHIP_DATE_INVALID');
        }
        $a = $order->address;
        if (! $a || \App\Support\Countries\CountryStandard::resolve($a->country) !== 'US') {
            throw new RuntimeException('SHIPOUT_US_ONLY_FIRST_RELEASE');
        }
        $map = [
            'name' => $a->recipient_name, 'phone' => $a->phone,
            'addressLine1' => $a->address_line_1, 'city' => $a->city,
            'stateCode' => $a->province_state, 'zipCode' => $a->postal_code,
        ];
        foreach ($map as $field => $value) {
            if (trim((string) $value) === '') {
                throw new RuntimeException('SHIPOUT_RECIPIENT_MISSING_'.$field);
            }
        }
        $items = $order->items;
        if ($items->isEmpty()) {
            throw new RuntimeException('SHIPOUT_NO_ITEMS');
        }
        $seen = [];
        $productList = [];
        foreach ($items as $item) {
            $sku = $this->finalSkus->forShipment($shipment, $item, legacyCanonical: true);
            $qty = (int) $item->quantity;
            if ($sku === '' || $qty <= 0 || ! $item->product_id) {
                throw new RuntimeException('SHIPOUT_ITEM_INVALID');
            }
            $identity = $this->identity->resolve($sku);
            $mapped = $this->finalSkus->mapped((int) $item->product_id, (int) $shipment->warehouse_id);
            $verifiedIdentity = ($identity['status'] ?? null) === 'resolved'
                && (int) ($identity['product_id'] ?? 0) === (int) $item->product_id;
            if (! $verifiedIdentity && ($mapped === null || strcasecmp($mapped, $sku) !== 0)) {
                throw new RuntimeException('SHIPOUT_SKU_NOT_VERIFIED');
            }
            if (isset($seen[$sku])) {
                throw new RuntimeException('SHIPOUT_DUPLICATE_SKU_REQUIRES_AGGREGATION');
            }
            $seen[$sku] = true;
            $productList[] = ['omsSku' => $sku, 'qty' => $qty];
        }
        try {
            $reference = trim($this->references->warehouse($order));
        } catch (\DomainException $e) {
            throw new \RuntimeException('SHIPOUT_ORDER_REFERENCE_INVALID', 0, $e);
        }
        if ($reference === '' || mb_strlen($reference) > 60) {
            throw new RuntimeException('SHIPOUT_ORDER_REFERENCE_INVALID');
        }

        // Explicit Production mode policy never inherits Sandbox settings.
        $allowedModes = $allowedModesOverride ?? array_map('trim', explode(',', (string) config('shipout.sandbox_enabled_modes', '9')));
        if (! in_array($mode, $allowedModes, true) || ! in_array($mode, ['6', '9', '10'], true)) {
            throw new RuntimeException('SHIPOUT_SHIPPING_MODE_NOT_ENABLED');
        }
        $group = trim((string) config('shipout.sandbox_service_group_id', ''));
        if ($mode === '10' && preg_match('/^[1-9][0-9]{8,24}$/', $group) !== 1) {
            throw new RuntimeException('SHIPOUT_SERVICE_GROUP_NOT_VERIFIED');
        }
        // sysServiceId=10 represents selecting an existing warehouse channel.
        // Its serviceGroupId must come from a verified, bound warehouse lookup,
        // not arbitrary browser input or the carrierId from mode 9.
        if ($mode === '6' && (! is_array($label)
            || empty($label['pdf_b64']) || empty($label['tracking_number'])
            || ! in_array((int)($label['carrier_id'] ?? 0), [1,2,3,4], true))) {
            throw new RuntimeException('SHIPOUT_LABEL_TOKEN_INVALID');
        }
        $outboundInfo = match ($mode) {
            '6' => [
                'sysServiceId'=>'6',
                'trackingNumber'=>$label['tracking_number'],
                'shipmentOutboundLabel'=>[
                    'base64'=>$label['pdf_b64'], 'labelSource'=>'OWN_CHANNEL',
                ],
            ],
            '10' => ['sysServiceId'=>'10', 'serviceGroupId'=>$group],
            default => ['sysServiceId'=>'9'],
        };

        return [[
            'sid' => 1,
            'orderNo' => $reference,
            'warehouseId' => $providerWarehouseId,
            'orderSummary' => ['orderDate' => $order->order_date?->format('Y-m-d 00:00:00') ?? now()->format('Y-m-d H:i:s')],
            'toAddress' => [
                'name' => trim((string) $a->recipient_name),
                'phone' => trim((string) $a->phone),
                'email' => trim((string) $a->email),
                'company' => trim((string) $a->company),
                'addressLine1' => trim((string) $a->address_line_1),
                'addressLine2' => trim((string) $a->address_line_2),
                'city' => trim((string) $a->city),
                'stateCode' => UsStateStandard::resolve($a->province_state) ?? strtoupper(trim((string) $a->province_state)),
                'zipCode' => trim((string) $a->postal_code),
                'countryCode' => 'US',
            ],
            'shipmentForms' => [[
                'shippingInfo' => [
                    // sysServiceId=9 (warehouse selects service) requires
                    // carrierId=9. Verified with real ShipOut Sandbox ERR.
                    'shipmentSid' => '1', 'carrierId' => $mode === '6' ? (int)$label['carrier_id'] : ($mode === '10' ? 1 : 9),
                    'shipDate' => $shipDate.' 00:00:00', 'signatureType' => 4,
                ],
                'outboundInfo' => $outboundInfo,
                'productList' => $productList,
            ]],
        ]];
    }
}
