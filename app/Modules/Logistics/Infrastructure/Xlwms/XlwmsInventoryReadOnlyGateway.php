<?php

namespace App\Modules\Logistics\Infrastructure\Xlwms;

use App\Modules\Logistics\Application\Xlwms\DeRestockContract;
use App\Modules\Logistics\Application\Xlwms\XlwmsInventoryGateway;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Strict inventory and logistics-catalog read-only OMS adapter; no outbound operations. */
final class XlwmsInventoryReadOnlyGateway implements XlwmsInventoryGateway
{
    private const BASE_URL = 'https://api.xlwms.com/openapi/v1';

    private const ALLOWED_PATHS = ['product/pagelist', 'integratedInventory/pageOpen', 'logistics/channel/list', 'inboundOrder/pageList', 'inboundOrder/detail', 'inboundOrder/pageBoxSkuList', 'inboundOrder/printBoxMark', 'inboundOrder/printSkuBarcode'];

    public function productPage(WarehouseOpenApiConnection $connection, array $data): array
    {
        return $this->signedPost($connection, 'product/pagelist', $data);
    }

    public function integratedInventoryPage(WarehouseOpenApiConnection $connection, array $data): array
    {
        return $this->signedPost($connection, 'integratedInventory/pageOpen', $data);
    }

    /** Exact reference read only; returned row identity must be independently verified. */
    public function inboundByReference(WarehouseOpenApiConnection $connection, string $reference): array
    {
        if ($connection->provider !== 'xlwms' || ! preg_match('/^[A-Za-z0-9-]{1,80}$/D', $reference)) {
            throw new RuntimeException('OMS_INBOUND_SCOPE_INVALID');
        }

        return $this->signedPost($connection, 'inboundOrder/pageList', ['page' => 1, 'pageSize' => 10, 'referOrderNo' => $reference]);
    }

    /** Exact OMS inbound number, not referOrderNo; verified with production read-only response. */
    public function inboundDetail(WarehouseOpenApiConnection $connection, string $reference): ?array
    {
        if ($connection->provider !== 'xlwms' || ! preg_match('/^[A-Za-z0-9-]{1,80}$/D', $reference)) {
            throw new RuntimeException('OMS_INBOUND_SCOPE_INVALID');
        }
        $rows = $this->signedPost($connection, 'inboundOrder/detail', ['inboundOrderNoList' => [$reference]])['data'] ?? null;
        if (! is_array($rows) || ! array_is_list($rows) || count($rows) > 1) {
            throw new RuntimeException('OMS_INBOUND_RESPONSE_INVALID');
        }
        if (! $rows) {
            return null;
        }
        $r = $rows[0];
        if (($r['inboundOrderNo'] ?? null) !== $reference || ($r['whCode'] ?? null) !== $connection->oms_warehouse_code) {
            throw new RuntimeException('OMS_INBOUND_IDENTITY_MISMATCH');
        }

        return $r;
    }

    /** DE-only original-document reads, default OFF; no create, update or cancel. */
    private function deRestockDetail(WarehouseOpenApiConnection $connection, string $inboundNo): array
    {
        if (! config('xlwms.de_restock_documents_read_enabled', false) || $connection->provider !== 'xlwms' || $connection->oms_warehouse_code !== 'Hannover') {
            throw new RuntimeException('DE_RESTOCK_DOCUMENT_READ_DISABLED');
        }
        $r = $this->inboundDetail($connection, $inboundNo);
        if (! $r) {
            throw new RuntimeException('DE_RESTOCK_INBOUND_NOT_FOUND');
        }
        // Validate exact inbound identity and forecast mode before asking for a document.
        DeRestockContract::totals($r, $inboundNo);

        return $r;
    }

    /** Raw read-only page. Do not treat aggregate detail as per-carton proof. */
    public function deRestockBoxPage(WarehouseOpenApiConnection $connection, string $inboundNo, int $page = 1): array
    {
        $this->deRestockDetail($connection, $inboundNo);

        return $this->signedPost($connection, 'inboundOrder/pageBoxSkuList', DeRestockContract::boxPageRequest($inboundNo, $page));
    }

    /** Preserve original PDF bytes; caller must independently verify actual carton/quantity coverage. */
    public function deRestockCartonPdf(WarehouseOpenApiConnection $connection, string $inboundNo, int $count): string
    {
        $this->deRestockDetail($connection, $inboundNo);

        return DeRestockContract::originalPdf($this->signedPost($connection, 'inboundOrder/printBoxMark', DeRestockContract::cartonRequest($inboundNo, $count)));
    }

    /** The official endpoint expands SKU quantities into label copies. */
    public function deRestockSkuPdf(WarehouseOpenApiConnection $connection, string $inboundNo): string
    {
        $r = $this->deRestockDetail($connection, $inboundNo);
        $totals = DeRestockContract::totals($r, $inboundNo);

        return DeRestockContract::originalPdf($this->signedPost($connection, 'inboundOrder/printSkuBarcode', DeRestockContract::skuRequest($inboundNo, array_sum($totals['sku_totals']))));
    }

    /** @return array<string,mixed> */
    public function logisticsChannels(WarehouseOpenApiConnection $connection, string $omsWarehouseCode): array
    {
        if ($omsWarehouseCode === '') {
            throw new RuntimeException('OMS_WAREHOUSE_CODE_NOT_CONFIGURED');
        }

        return $this->signedPost($connection, 'logistics/channel/list', ['whCode' => $omsWarehouseCode]);
    }

    /** @return array<string,mixed> */
    private function signedPost(WarehouseOpenApiConnection $connection, string $path, array $data): array
    {
        if (! in_array($path, self::ALLOWED_PATHS, true)) {
            throw new RuntimeException('OMS_OPERATION_NOT_ALLOWLISTED');
        }
        $appKey = trim((string) $connection->app_key_encrypted);
        $secret = (string) $connection->app_secret_encrypted;
        if ($appKey === '' || $secret === '') {
            throw new RuntimeException('OMS_CREDENTIAL_NOT_CONFIGURED');
        }
        $reqTime = (string) time();
        $normalized = XlwmsSignature::normalize($data);
        $authcode = XlwmsSignature::sign($appKey, $secret, $reqTime, $normalized);
        try {
            $response = Http::acceptJson()->asJson()
                ->withOptions(['allow_redirects' => false, 'verify' => config('xlwms.ca_bundle') ?: true])
                ->connectTimeout(5)->timeout((int) config('xlwms.timeout_seconds', 15))
                ->post(self::BASE_URL.'/'.$path.'?authcode='.$authcode, [
                    'appKey' => $appKey, 'reqTime' => $reqTime, 'data' => $normalized,
                ]);
        } catch (\Throwable) {
            throw new RuntimeException('OMS_TRANSPORT_UNCERTAIN');
        }
        if ($response->status() !== 200) {
            throw new RuntimeException('OMS_HTTP_REJECTED');
        }
        $json = $response->json();
        if (! is_array($json) || (int) ($json['code'] ?? -1) !== 200) {
            throw new RuntimeException('OMS_BUSINESS_REJECTED');
        }

        return $json;
    }
}
