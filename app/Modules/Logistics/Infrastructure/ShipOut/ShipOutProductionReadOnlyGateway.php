<?php

namespace App\Modules\Logistics\Infrastructure\ShipOut;

use App\Modules\Finance\Application\WarehouseBillingEvidence;
use App\Modules\Logistics\Application\ShipOut\MorePlusRestockContract;
use App\Modules\Logistics\Application\ShipOut\ShipOutFailureReason;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * R9 production read-only transport. GET plus separately gated official carton PDF retrieval; no create/update/cancel.
 * Completely separate from sandbox ShipOutReadOnlyGateway.
 */
final class ShipOutProductionReadOnlyGateway
{
    private const BASE = 'https://open.shipout.com/api';

    private const WAREHOUSES = '/open-api/oms/info/warehouse/list';

    private const PRODUCTS = '/open-api/oms/product/queryList';

    private const STOCK = '/open-api/oms/stock/list';

    private const ORDER_LIST = '/open-api/oms/order/queryListV2';

    private const ORDER_DETAIL = '/open-api/oms/order/query';

    private const INBOUND_LIST = '/open-api/oms/inbound/list';

    private const CARTON_MARK = '/open-api/oms/inbound/cartonMark';

    /** @return list<array{warehouseId:string,warehouseName:string}> */
    public function warehouses(): array
    {
        $data = $this->get(self::WAREHOUSES, [])['data'] ?? null;
        if (! is_array($data) || ! array_is_list($data)) {
            throw new RuntimeException('SHIPOUT_PROD_WAREHOUSE_UNTRUSTED');
        }
        $seen = [];
        $result = [];
        foreach ($data as $row) {
            $id = is_array($row) ? trim((string) ($row['warehouseId'] ?? '')) : '';
            if ($id === '' || isset($seen[$id])) {
                throw new RuntimeException('SHIPOUT_PROD_WAREHOUSE_UNTRUSTED');
            }
            $seen[$id] = true;
            $result[] = ['warehouseId' => $id, 'warehouseName' => (string) ($row['warehouseName'] ?? '')];
        }

        return $result;
    }

    /** Read only; exact inbound number and configured production warehouse. */
    public function inboundByReference(string $reference): array
    {
        $warehouseId = trim((string) config('shipout.production_warehouse_id'));
        if ($warehouseId === '' || ! preg_match('/^[A-Za-z0-9-]{1,80}$/D', $reference)) {
            throw new RuntimeException('SHIPOUT_INBOUND_SCOPE_INVALID');
        }
        $page = $this->page(self::INBOUND_LIST, ['warehouseId' => $warehouseId, 'inboundOrderNO' => $reference, 'curPageNo' => 1, 'pageSize' => 10], 1, 10);
        if ($page['total'] !== count($page['records']) || $page['total'] > 1) {
            throw new RuntimeException('SHIPOUT_INBOUND_IDENTITY_AMBIGUOUS');
        }
        foreach ($page['records'] as $row) {
            if ((string) ($row['warehouseId'] ?? '') !== $warehouseId || (string) ($row['inboundOrderNO'] ?? '') !== $reference) {
                throw new RuntimeException('SHIPOUT_INBOUND_IDENTITY_MISMATCH');
            }
        }

        return $page;
    }

    /** Exact business reference, independent of display inbound number. No write. */
    public function inboundByBusinessReference(string $reference): array
    {
        $warehouseId = trim((string) config('shipout.production_warehouse_id'));
        if ($warehouseId === '' || ! config('shipout.production_client_org_id') || ! preg_match('/^[A-Za-z0-9._-]{1,50}$/D', $reference)) {
            throw new RuntimeException('SHIPOUT_INBOUND_SCOPE_INVALID');
        }
        $page = $this->page(self::INBOUND_LIST, ['warehouseId' => $warehouseId, 'inboundBizUniqueNOs' => $reference, 'curPageNo' => 1, 'pageSize' => 10], 1, 10);
        if ($page['total'] !== count($page['records']) || $page['total'] > 1) {
            throw new RuntimeException('SHIPOUT_INBOUND_IDENTITY_AMBIGUOUS');
        }
        foreach ($page['records'] as $row) {
            if (($row['warehouseId'] ?? null) !== $warehouseId || ($row['inboundBizUniqueNO'] ?? null) !== $reference) {
                throw new RuntimeException('SHIPOUT_INBOUND_IDENTITY_MISMATCH');
            }
        }

        return $page;
    }

    /** Document retrieval only. Existing inbound identity is re-read before fetching.
     * Disabled until official endpoint acceptance; never creates or edits an inbound.
     */
    public function cartonMarkByReference(string $reference, string $inboundId): string
    {
        if (! config('shipout.production_carton_read_enabled', false)) {
            throw new RuntimeException('SHIPOUT_CARTON_READ_DISABLED');
        }
        if (! preg_match('/^[0-9]{1,30}$/D', $inboundId) || ! config('shipout.production_client_org_id')) {
            throw new RuntimeException('SHIPOUT_CARTON_SCOPE_INVALID');
        }
        $rows = $this->inboundByReference($reference)['records'];
        if (count($rows) !== 1 || (string) ($rows[0]['inboundingId'] ?? '') !== $inboundId
            || ! in_array((string) ($rows[0]['status'] ?? ''), ['2', '4', '6'], true)) {
            throw new RuntimeException('SHIPOUT_CARTON_IDENTITY_MISMATCH');
        }

        return MorePlusRestockContract::officialPdf(
            $this->request(self::CARTON_MARK, ['inboundId' => $inboundId], true)
        );
    }

    /** @return array{records:list<array<string,mixed>>,total:int} */
    public function products(int $page = 1, int $size = 100, bool $restockEvidence = false): array
    {
        $data = $this->page(self::PRODUCTS, ['curPageNo' => $page, 'pageSize' => $size], $page, $size);
        $seen = [];
        $rows = [];
        foreach ($data['records'] as $row) {
            $sku = is_array($row) ? trim((string) ($row['omsSku'] ?? '')) : '';
            if ($sku === '' || isset($seen[$sku])) {
                throw new RuntimeException('SHIPOUT_PROD_PRODUCT_UNTRUSTED');
            }
            $seen[$sku] = true;
            $rows[] = [
                'omsSku' => $sku,
                'skuId' => (string) ($row['skuId'] ?? ''),
                'status' => $row['status'] ?? null,
                'warehouseIds' => $row['warehouseIds'] ?? [],
            ];
            if ($restockEvidence) {
                $org = (string) config('shipout.production_client_org_id');
                $warehouse = (string) config('shipout.production_warehouse_id');
                $audits = collect(is_array($row['wmsSkus'] ?? null) ? $row['wmsSkus'] : [])
                    ->filter(fn ($a) => is_array($a) && ($a['warehouseId'] ?? null) === $warehouse && ($a['omsSku'] ?? null) === $sku)->values();
                $rows[array_key_last($rows)]['warehouse_approved'] = $org !== '' && ($row['orgId'] ?? null) === $org
                    && count($audits) === 1 && (string) ($audits[0]['auditStatus'] ?? '') === '2';
            }
        }

        return ['records' => $rows, 'total' => $data['total']];
    }

    /**
     * R10-B duplicate detection only. Never returns recipient or address data.
     * All nonmatching or malformed order rows fail closed.
     *
     * @return array{records:list<array{orderNO:string,orderId:string,status:int|null}>,total:int}
     */
    public function orderPage(string $warehouseId, string $orderNo, int $page = 1, int $size = 10): array
    {
        $configured = trim((string) config('shipout.production_warehouse_id', ''));
        $organization = trim((string) config('shipout.production_client_org_id', ''));
        if ($configured === '' || $organization === '' || $warehouseId !== $configured
            || preg_match('/^[A-Za-z0-9._\-]{1,60}$/D', $orderNo) !== 1) {
            throw new RuntimeException('SHIPOUT_PROD_ORDER_IDENTITY_UNBOUND');
        }
        $data = $this->page(self::ORDER_LIST, [
            'warehouseId' => $warehouseId, 'orderNO' => $orderNo,
            'version' => 'v2', 'curPageNo' => $page, 'pageSize' => $size,
        ], $page, $size);
        $rows = [];
        $seen = [];
        foreach ($data['records'] as $record) {
            $rowOrderNo = is_array($record) ? trim((string) ($record['orderNO'] ?? '')) : '';
            $orderId = is_array($record) ? trim((string) ($record['orderId'] ?? '')) : '';
            if ($rowOrderNo !== $orderNo || $orderId === '' || isset($seen[$orderId])
                || (isset($record['warehouseId']) && (string) $record['warehouseId'] !== $warehouseId)) {
                throw new RuntimeException('SHIPOUT_PROD_ORDER_ROW_UNTRUSTED');
            }
            $seen[$orderId] = true;
            $status = $record['status'] ?? null;
            $result = [
                'orderNO' => $orderNo,
                'orderId' => $orderId,
                'status' => is_int($status) ? $status : null,
            ];
            if (in_array($status, [6, 11], true)) {
                // Never expose arbitrary provider cancelReason text; may contain
                // customer data, account identifiers, or untrusted content.
                $result['cancel_category'] = ShipOutFailureReason::classify($record['cancelReason'] ?? null);
            }
            $rows[] = $result;
        }

        return ['records' => $rows, 'total' => $data['total']];
    }

    /** Fresh signed detail proof for an explicitly selected cancelled, unshipped order. */
    public function assertCancelledUnshipped(string $warehouseId, string $orderId, string $orderNo): void
    {
        if ($warehouseId !== trim((string) config('shipout.production_warehouse_id', ''))
            || trim((string) config('shipout.production_client_org_id', '')) === ''
            || ! preg_match('/^[A-Za-z0-9._-]{1,60}$/D', $orderNo)
            || ! preg_match('/^[A-Za-z0-9._-]{3,100}$/D', $orderId)) {
            throw new RuntimeException('SHIPOUT_RETRY_IDENTITY_UNBOUND');
        }
        $data = $this->get(self::ORDER_DETAIL, [
            'orderId' => $orderId, 'warehouseId' => $warehouseId, 'version' => 'v2',
        ])['data'] ?? null;
        if (! is_array($data) || (string) ($data['orderId'] ?? '') !== $orderId
            || ($data['orderNO'] ?? '') !== $orderNo
            || (isset($data['warehouseId']) && (string) $data['warehouseId'] !== $warehouseId)
            || ($data['status'] ?? null) !== 6
            || ! is_array($data['orderShipments'] ?? null) || ! array_is_list($data['orderShipments'])) {
            throw new RuntimeException('SHIPOUT_RETRY_CANCEL_NOT_VERIFIED');
        }
        foreach ($data['orderShipments'] as $shipment) {
            if (! is_array($shipment) || ($shipment['outboundStatus'] ?? null) !== 0
                || filled($shipment['shippedTime'] ?? null) || filled($shipment['trackingNumber'] ?? null)) {
                throw new RuntimeException('SHIPOUT_RETRY_OUTBOUND_EVIDENCE');
            }
            $packages = $shipment['packageList'] ?? [];
            if (! is_array($packages)) {
                throw new RuntimeException('SHIPOUT_RETRY_OUTBOUND_EVIDENCE');
            }
            foreach ($packages as $package) {
                if (! is_array($package) || filled($package['trackingNumber'] ?? null)
                    || filled($package['shippedTime'] ?? null)) {
                    throw new RuntimeException('SHIPOUT_RETRY_OUTBOUND_EVIDENCE');
                }
            }
        }
    }

    /**
     * GET-only proof for a previously submitted order's actual physical
     * outbound shipment. All untrusted full provider PII is discarded.
     *
     * @return array{outbound_reference:string,shipped_time_utc:string}
     */
    public function discoverTracking(string $warehouseId, string $providerOrderId, string $orderNo): array
    {
        return $this->verifiedShippedEvidenceInternal($warehouseId, $providerOrderId, $orderNo, null, true);
    }

    public function verifiedShippedEvidence(
        string $warehouseId, string $providerOrderId,
        string $orderNo, string $expectedTracking,
    ): array {
        if (preg_match('/\A(?:92|93|94)[0-9]{20}\z/D', $expectedTracking) !== 1) {
            throw new RuntimeException('SHIPOUT_PROD_OUTBOUND_IDENTITY_UNBOUND');
        }
        $proof = $this->verifiedShippedEvidenceInternal($warehouseId, $providerOrderId, $orderNo, $expectedTracking);
        unset($proof['tracking_number']);

        return $proof;
    }

    private function verifiedShippedEvidenceInternal(
        string $warehouseId, string $providerOrderId, string $orderNo, ?string $expectedTracking, bool $allowProcessing = false,
    ): array {
        if ($warehouseId !== trim((string) config('shipout.production_warehouse_id', ''))
            || trim((string) config('shipout.production_client_org_id', '')) === ''
            || preg_match('/\A[A-Za-z0-9._\-]{1,60}\z/D', $orderNo) !== 1
            || preg_match('/\A[A-Za-z0-9._\-]{3,100}\z/D', $providerOrderId) !== 1
        ) {
            throw new RuntimeException('SHIPOUT_PROD_OUTBOUND_IDENTITY_UNBOUND');
        }

        $data = $this->get(self::ORDER_DETAIL, [
            'orderId' => $providerOrderId,
            'warehouseId' => $warehouseId,
            'version' => 'v2',
        ])['data'] ?? null;

        if (! is_array($data)
            || (string) ($data['orderId'] ?? '') !== $providerOrderId
            || (string) ($data['orderNO'] ?? '') !== $orderNo
            || (isset($data['warehouseId']) && (string) $data['warehouseId'] !== $warehouseId)
            || ! in_array($data['status'] ?? null, $allowProcessing ? [2, 3, 4] : [4], true)
            || ! is_array($data['orderShipments'] ?? null)
            || count($data['orderShipments']) !== 1) {
            throw new RuntimeException('SHIPOUT_PROD_OUTBOUND_NOT_VERIFIED');
        }

        $shipped = $data['orderShipments'][0];
        if (! is_array($shipped)
            || (($data['status'] ?? null) === 4 && ($shipped['outboundStatus'] ?? null) !== 4)
            || preg_match('/\A(?:92|93|94)[0-9]{20}\z/D', trim((string) ($shipped['trackingNumber'] ?? ''))) !== 1
            || ($expectedTracking !== null && trim((string) ($shipped['trackingNumber'] ?? '')) !== $expectedTracking)
            || ! is_array($shipped['packageList'] ?? null)
            || count($shipped['packageList']) < 1) {
            throw new RuntimeException('SHIPOUT_PROD_OUTBOUND_NOT_VERIFIED');
        }

        $tracking = trim((string) $shipped['trackingNumber']);
        // Both discovered and already-saved tracking must match every package.
        foreach ($shipped['packageList'] as $package) {
            if (! is_array($package) || trim((string) ($package['trackingNumber'] ?? '')) !== $tracking) {
                throw new RuntimeException('SHIPOUT_PROD_OUTBOUND_NOT_VERIFIED');
            }
        }
        if ($allowProcessing && $data['status'] !== 4) {
            // A label while processing is not physical outbound evidence.
            return ['tracking_number' => $tracking];
        }

        $reference = trim((string) ($shipped['outboundNO'] ?? ''));
        $time = trim((string) ($shipped['shippedTime'] ?? ''));
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $time, new \DateTimeZone('UTC'));
        if (! preg_match('/\A[A-Za-z0-9][A-Za-z0-9._\-]{2,89}\z/D', $reference)
            || ! $parsed || $parsed->format('Y-m-d H:i:s') !== $time
            || $parsed->getTimestamp() > now()->getTimestamp() + 60) {
            throw new RuntimeException('SHIPOUT_PROD_OUTBOUND_PROOF_INVALID');
        }

        return ['outbound_reference' => $reference, 'shipped_time_utc' => $time, 'tracking_number' => trim((string) $shipped['trackingNumber'])];
    }

    /**
     * R9 INTERNAL ONLY: bounded, fully paginated warehouse history.
     *
     * Returned rows contain provider recipient fields: DO NOT return them to
     * HTTP controllers, persist in audits, logs, exceptions or job payloads.
     * Only ShipOutProductionDuplicateRiskGuard may consume this method.
     *
     * @return array{records:list<array<string,mixed>>,total:int}
     */
    public function contentRiskHistoryPage(int $page, int $size = 100): array
    {
        if (! app()->environment('production')) {
            throw new RuntimeException('SHIPOUT_R9_HISTORY_ENV_DENIED');
        }
        $warehouse = trim((string) config('shipout.production_warehouse_id', ''));
        $organization = trim((string) config('shipout.production_client_org_id', ''));
        if ($warehouse !== '1265864414750314497' || $organization !== '57893') {
            throw new RuntimeException('SHIPOUT_R9_HISTORY_IDENTITY_UNVERIFIED');
        }

        // No orderNO filter. Query the whole bounded warehouse history, not
        // just this ERP order's provider reference (which misses content dupes).
        return $this->page(self::ORDER_LIST, [
            'warehouseId' => $warehouse,
            'version' => 'v2',
            'curPageNo' => $page,
            'pageSize' => $size,
        ], $page, $size);
    }

    /** Finance projection of the same authorized history scope; no recipient data returned. */
    public function billingHistoryPage(int $page, int $size = 100): array
    {
        if (! app()->environment('production') || ! config('warehouse_billing.moreplus_sync_enabled')
            || config('shipout.production_warehouse_id') !== '1265864414750314497'
            || config('shipout.production_client_org_id') !== '57893'
            || $page < 1 || $size < 1 || $size > 100) {
            throw new RuntimeException('BILLING_API_SCOPE_DENIED');
        }
        $raw = $this->page(self::ORDER_LIST, ['warehouseId' => config('shipout.production_warehouse_id'),
            'version' => 'v2', 'curPageNo' => $page, 'pageSize' => $size], $page, $size);

        return ['total' => $raw['total'], 'records' => array_map(
            [WarehouseBillingEvidence::class, 'projectOrder'], $raw['records'])];
    }

    /** @return array{records:list<array<string,mixed>>,total:int} */
    public function stock(int $page = 1, int $size = 100, bool $includePhysical = false): array
    {
        $warehouse = trim((string) config('shipout.production_warehouse_id', ''));
        $organization = trim((string) config('shipout.production_client_org_id', ''));
        if ($warehouse === '' || $organization === '') {
            throw new RuntimeException('SHIPOUT_PROD_IDENTITY_UNBOUND');
        }
        $data = $this->page(self::STOCK, [
            'clientOrgId' => $organization, 'warehouseId' => $warehouse,
            'curPageNo' => $page, 'pageSize' => $size,
        ], $page, $size);
        $seen = [];
        $rows = [];
        foreach ($data['records'] as $row) {
            $sku = is_array($row) ? trim((string) ($row['omsSku'] ?? '')) : '';
            if ($sku === '' || isset($seen[$sku])
                || (string) ($row['warehouseId'] ?? '') !== $warehouse
                || ! is_int($row['availableQuantity'] ?? null)
                || $row['availableQuantity'] < 0) {
                throw new RuntimeException('SHIPOUT_PROD_STOCK_UNTRUSTED');
            }
            $seen[$sku] = true;
            $record = [
                'omsSku' => $sku,
                'warehouseId' => $warehouse,
                'availableQuantity' => $row['availableQuantity'],
            ];
            // Preserve the original R9 public stock() projection by default.
            // The warehouse inventory bridge explicitly opts into physical stock.
            if ($includePhysical) {
                $record['standardQuantity'] = is_int($row['standardQuantity'] ?? null) && $row['standardQuantity'] >= 0 ? $row['standardQuantity'] : null;
                $record['outboundingQuantity'] = is_int($row['outboundingQuantity'] ?? null) && $row['outboundingQuantity'] >= 0 ? $row['outboundingQuantity'] : null;
            }
            $rows[] = $record;
        }

        return ['records' => $rows, 'total' => $data['total']];
    }

    /** @return array{records:list<array<string,mixed>>,total:int} */
    private function page(string $path, array $query, int $page, int $size): array
    {
        if ($page < 1 || $size < 1 || $size > 100) {
            throw new RuntimeException('SHIPOUT_PROD_PAGE_INVALID');
        }
        $data = $this->get($path, $query)['data'] ?? null;
        $total = is_array($data) ? ($data['total'] ?? null) : null;
        if (! is_array($data) || ! is_array($data['records'] ?? null)
            || ! array_is_list($data['records'])
            || ! ((is_int($total) && $total >= 0)
                || (is_string($total) && preg_match('/^(0|[1-9][0-9]*)$/', $total) === 1))) {
            throw new RuntimeException('SHIPOUT_PROD_PAGE_UNTRUSTED');
        }
        $total = (int) $total;
        if (count($data['records']) > $size || count($data['records']) > $total
            || ($total > 0 && $page <= (int) ceil($total / $size) && $data['records'] === [])) {
            throw new RuntimeException('SHIPOUT_PROD_PAGE_INCOMPLETE');
        }

        return ['records' => $data['records'], 'total' => $total];
    }

    /** @return array<string,mixed> */
    private function get(string $path, array $query): array
    {
        return $this->request($path, $query, false);
    }

    private function request(string $path, array $query, bool $cartonPost): array
    {
        if (! app()->environment('production')) {
            throw new RuntimeException('SHIPOUT_PROD_ENVIRONMENT_DENIED');
        }
        if (! (bool) config('shipout.production_read_enabled', false)) {
            throw new RuntimeException('SHIPOUT_PROD_READ_DISABLED');
        }
        if ($cartonPost ? ($path !== self::CARTON_MARK || ! config('shipout.production_carton_read_enabled', false)) : ! in_array($path, [self::WAREHOUSES, self::PRODUCTS, self::STOCK, self::ORDER_LIST, self::ORDER_DETAIL, self::INBOUND_LIST], true)) {
            throw new RuntimeException('SHIPOUT_PROD_PATH_DENIED');
        }
        $key = trim((string) config('shipout.production_app_key', ''));
        $secret = trim((string) config('shipout.production_app_secret', ''));
        $token = trim((string) config('shipout.production_bearer', ''));
        if (str_starts_with(strtolower($token), 'bearer ')) {
            $token = trim(substr($token, 7));
        }
        if ($key === '' || $secret === '' || $token === '') {
            throw new RuntimeException('SHIPOUT_PROD_CREDENTIAL_MISSING');
        }
        $timestamp = (string) now()->getTimestampMs();
        try {
            $request = Http::acceptJson()
                ->withOptions(['allow_redirects' => false, 'verify' => true])
                ->withHeaders([
                    'Authorization' => 'bearer '.$token, 'appKey' => $key,
                    'timestamp' => $timestamp, 'version' => '1.0.0',
                    'sign' => ShipOutSignature::sign($path, $timestamp, $secret),
                ])
                ->connectTimeout(5)->timeout(15);
            $response = $cartonPost
                ? $request->withQueryParameters($query)->post(self::BASE.$path)
                : $request->get(self::BASE.$path, $query);
        } catch (\Throwable) {
            throw new RuntimeException('SHIPOUT_PROD_TRANSPORT_UNCERTAIN');
        }
        if ($response->status() !== 200) {
            throw new RuntimeException('SHIPOUT_PROD_HTTP_REJECTED');
        }
        $body = $response->json();
        if (! is_array($body) || ($body['result'] ?? null) !== 'OK') {
            throw new RuntimeException('SHIPOUT_PROD_BUSINESS_REJECTED');
        }

        return $body;
    }
}
