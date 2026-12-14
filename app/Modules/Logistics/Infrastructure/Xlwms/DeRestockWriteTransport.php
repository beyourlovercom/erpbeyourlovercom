<?php

namespace App\Modules\Logistics\Infrastructure\Xlwms;

use App\Modules\Logistics\Application\Xlwms\DeRestockWriteClaim;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Isolated candidate: exact canary claim, two fixed operations, no retry. */
final class DeRestockWriteTransport
{
    public function __construct(private DeRestockWriteClaim $claims) {}

    public function send(int $claimId, string $token): array
    {
        $r = $this->claims->consume($claimId, $token);
        try {
            $o = DB::table('independent_restock_orders')->find($r->order_id);
            if (! $o || ! DB::table('warehouses')->where('id', $o->warehouse_id)->where('code', 'DE')->exists()) {
                throw new RuntimeException('DE_RESTOCK_SCOPE');
            }
            $c = WarehouseOpenApiConnection::query()->where('warehouse_id', $o->warehouse_id)->where('provider', 'xlwms')->where('oms_warehouse_code', 'Hannover')->sole();
            $payload = json_decode($r->payload, true, 512, JSON_THROW_ON_ERROR);
            $path = match ($r->kind) {
                'sku' => 'product/batchCreateV2','inbound' => 'inboundOrder/create',default => throw new RuntimeException('DE_RESTOCK_SCOPE')
            };
            if ($r->kind === 'sku') {
                if (($payload['sku'] ?? null) !== $r->identity || array_diff(array_keys($payload), ['sku', 'productName', 'sizeUnit', 'weightUnit', 'length', 'width', 'height', 'weight', 'dangerousCargo'])) {
                    throw new RuntimeException('DE_RESTOCK_SCOPE');
                }
                $data = [$payload];
            } else {
                if (($payload['whCode'] ?? null) !== 'Hannover' || ($payload['thirdOrderNo'] ?? null) !== $r->identity || ($payload['referOrderNo'] ?? null) !== $r->identity || ($payload['inboundType'] ?? null) !== 1 || ($payload['forecastType'] ?? null) !== 1 || ($payload['isSubmit'] ?? null) !== 1 || ($payload['arrivalMode'] ?? null) !== 2 || empty($payload['boxTypeList'])) {
                    throw new RuntimeException('DE_RESTOCK_SCOPE');
                }
                $data = $payload;
            }
            $key = trim((string) $c->app_key_encrypted);
            $secret = (string) $c->app_secret_encrypted;
            if ($key === '' || $secret === '') {
                throw new RuntimeException('DE_RESTOCK_CONFIGURATION');
            }
            $ts = (string) time();
            $data = XlwmsSignature::normalize($data);
            $response = Http::acceptJson()->asJson()->withOptions(['allow_redirects' => false, 'verify' => config('xlwms.ca_bundle') ?: true])->connectTimeout(5)->timeout(20)
                ->post('https://api.xlwms.com/openapi/v1/'.$path.'?authcode='.XlwmsSignature::sign($key, $secret, $ts, $data), ['appKey' => $key, 'reqTime' => $ts, 'data' => $data]);
            $j = $response->json();
            if ($response->status() !== 200 || ! is_array($j) || (int) ($j['code'] ?? 0) !== 200 || ! is_array($j['data'] ?? null) || ! array_is_list($j['data']) || count($j['data']) !== 1 || ($j['data'][0]['success'] ?? null) !== true) {
                throw new RuntimeException('DE_RESTOCK_WRITE_UNCERTAIN');
            }
            $a = $j['data'][0];
            if ($r->kind === 'sku') {
                if (($a['sku'] ?? null) !== $r->identity) {
                    throw new RuntimeException('DE_RESTOCK_WRITE_UNCERTAIN');
                }
                $ack = ['sku' => $a['sku']];
            } else {
                if (($a['thirdOrderNo'] ?? null) !== $r->identity || ! is_string($a['orderNo'] ?? null) || ! preg_match('/^[A-Za-z0-9-]{1,80}$/D', $a['orderNo'])) {
                    throw new RuntimeException('DE_RESTOCK_WRITE_UNCERTAIN');
                }
                $ack = ['thirdOrderNo' => $a['thirdOrderNo'], 'inbound_no' => $a['orderNo']];
            }
            $this->claims->record($claimId, 'acknowledged', $ack);

            return ['state' => 'acknowledged', 'receipt' => $ack, 'verified' => false];
        } catch (\Throwable) {
            $this->claims->record($claimId, 'uncertain');
            throw new RuntimeException('DE_RESTOCK_WRITE_UNCERTAIN');
        }
    }
}
