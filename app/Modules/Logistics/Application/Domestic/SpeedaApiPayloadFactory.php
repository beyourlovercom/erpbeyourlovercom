<?php

namespace App\Modules\Logistics\Application\Domestic;

use App\Modules\Logistics\Application\OverseaFiles\WarehouseOrderReference;
use App\Modules\Logistics\Application\WarehouseFinalSkuResolver;
use App\Modules\Logistics\Infrastructure\Models\Carrier;
use App\Modules\Logistics\Infrastructure\Models\WarehouseDispatchState;
use App\Modules\Logistics\Infrastructure\Speeda\HualeiGateway;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Support\Countries\CountryStandard;
use App\Support\Countries\UsStateStandard;
use RuntimeException;

final class SpeedaApiPayloadFactory
{
    public function __construct(
        private readonly DomesticDispatchEligibility $eligibility,
        private readonly WarehouseOrderReference $references,
        private readonly WarehouseFinalSkuResolver $skus,
        private readonly HualeiGateway $gateway,
    ) {}

    /** Use current canonical carrier selection, never a request-supplied carrier or channel. */
    public function verifiedService(Order $order): string
    {
        $shipment = $order->shipment;
        if ($shipment?->carrier !== '4PX' || strtoupper((string) $shipment?->warehouse?->code) !== 'FACTORY') {
            throw new RuntimeException('SPEEDA_CARRIER_OR_WAREHOUSE_MISMATCH');
        }
        $carrier = Carrier::query()->where('name', '4PX')->where('is_active', true)->first();
        if (! $carrier || blank($shipment->service)) {
            throw new RuntimeException('SPEEDA_SERVICE_NOT_SELECTED');
        }
        $q = $carrier->services()->where('is_active', true)->where('service_value', $shipment->service);
        if ($shipment->carrier_service_id !== null) {
            $q->whereKey($shipment->carrier_service_id);
        }
        $matches = $q->limit(2)->get();
        if ($matches->count() !== 1 || $matches[0]->service_value !== $shipment->service) {
            throw new RuntimeException('SPEEDA_SERVICE_NOT_VERIFIED');
        }

        return $matches[0]->service_value;
    }

    /** Preview only: declaration facts must come from an approved business source, not sale price guesses. */
    public function prepare(int $orderId, array $declarations, string $dutyType, int $pieces): array
    {
        $order = Order::query()->with(['shipment.warehouse', 'address', 'items.product', 'externalReferences'])->findOrFail($orderId);
        $service = $this->verifiedService($order);
        $shipment = $order->shipment;
        if (filled($shipment->tracking_number)
            || WarehouseDispatchState::query()->where('shipment_id', $shipment->id)->exists()) {
            throw new RuntimeException('SPEEDA_EXISTING_DISPATCH_RECONCILE_FIRST');
        }
        if ($this->eligibility->blockers($order) !== []) {
            throw new RuntimeException('SPEEDA_DOMESTIC_DISPATCH_BLOCKED');
        }
        if (! in_array($dutyType, ['DDU', 'DDP'], true) || $pieces < 1 || $pieces > 100) {
            throw new RuntimeException('SPEEDA_PARCEL_POLICY_REQUIRED');
        }
        $a = $order->address;
        $country = CountryStandard::resolve($a?->country);
        $payload = [
            'trade_type' => 'ZYXT', 'order_customerinvoicecode' => $this->references->warehouse($order),
            'order_piece' => (string) $pieces, 'cargo_type' => 'P', 'duty_type' => $dutyType,
            'consignee_name' => trim((string) $a?->recipient_name),
            'consignee_address' => trim((string) $a?->address_line_1.' '.(string) $a?->address_line_2),
            'consignee_telephone' => trim((string) $a?->phone),
            'country' => $country, 'consignee_city' => trim((string) $a?->city),
            'consignee_state' => trim((string) (UsStateStandard::forAddress($country, $a?->province_state))),
            'consignee_postcode' => trim((string) $a?->postal_code),
            'consignee_email' => trim((string) $a?->email),
        ];
        foreach (['consignee_name', 'consignee_address', 'consignee_telephone', 'country', 'consignee_city'] as $required) {
            if (blank($payload[$required])) {
                throw new RuntimeException('SPEEDA_RECIPIENT_REQUIRED');
            }
        }
        // Reuse the exact current Excel tax-evidence contract, never infer IOSS.
        $taxId = SpeedaOutboundExporter::verifiedShipperTaxId($order);
        if ($taxId !== null) {
            $payload['shipper_taxnotype'] = 'IOSS';
            $payload['shipper_taxno'] = $taxId;
        }
        if ($order->items->isEmpty() || count($declarations) !== $order->items->count()) {
            throw new RuntimeException('SPEEDA_DECLARATIONS_REQUIRED');
        }
        $payload['orderInvoiceParam'] = [];
        foreach ($order->items as $item) {
            $d = $declarations[$item->id] ?? null;
            $title = trim((string) ($d['title'] ?? ''));
            $amount = (string) ($d['total_amount'] ?? '');
            $currency = (string) ($d['currency'] ?? '');
            if (! is_array($d) || ! preg_match('/[A-Za-z]/', $title) || preg_match('/[^\x20-\x7e]/', $title)
                || ! preg_match('/^[0-9]+(?:\.[0-9]{1,4})?$/D', $amount) || (float) $amount <= 0
                || ! preg_match('/^[A-Z]{3}$/D', $currency) || (int) $item->quantity < 1 || ! $item->product_id) {
                throw new RuntimeException('SPEEDA_DECLARATION_INVALID');
            }
            $sku = $this->skus->forShipment($shipment, $item);
            $invoice = [
                'invoice_title' => $title, 'invoice_amount' => $amount,
                'invoice_currency' => $currency, 'invoice_pcs' => (string) $item->quantity,
                'sku_code' => $sku,
            ];
            // Optional declaration facts must be explicit or come from this product's ERP record.
            $weight = $d['unit_weight_kg'] ?? $item->product?->weight_kg;
            if (is_numeric($weight) && (float) $weight > 0) {
                $invoice['invoice_weight'] = (string) $weight;
            }
            $hs = trim((string) ($item->product?->hs_code ?? ''));
            if ($hs !== '') {
                $invoice['hs_code'] = $hs;
            }
            $chineseTitle = trim((string) ($d['chinese_title'] ?? ''));
            if ($chineseTitle !== '') {
                $invoice['sku'] = $chineseTitle;
            }
            $payload['orderInvoiceParam'][] = $invoice;
        }
        // Query only after local validation. No importing or enabling remote channels.
        $payload['product_id'] = $this->gateway->productId($service);

        return $payload;
    }
}
