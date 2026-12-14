<?php

namespace App\Modules\Logistics\Infrastructure\ShipOut;

use App\Modules\Logistics\Application\ShipOut\MorePlusRestockWriteClaim;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Application integration only. No scheduler, generic URL, or replay.
 * Production access requires the separately authorized exact V2 canary and durable claim.
 */
final class MorePlusRestockWriteTransport
{
    public function __construct(private MorePlusRestockWriteClaim $claims) {}

    public function send(int $claimId, string $token): array
    {
        $r = $this->claims->consume($claimId, $token);
        try {
            $row = json_decode($r->payload, true, 512, JSON_THROW_ON_ERROR);
            $warehouse = '1265864414750314497';
            if ((string) config('shipout.production_warehouse_id') !== $warehouse || ! config('shipout.production_client_org_id')) {
                throw new RuntimeException('MP_RESTOCK_WRITE_SCOPE');
            }
            $path = match ($r->kind) {
                'sku' => '/open-api/oms/product/batchCreate',
                'inbound' => '/open-api/oms/inbound/saveOmsInboundOrder',
                default => throw new RuntimeException('MP_RESTOCK_WRITE_SCOPE')
            };
            if ($r->kind === 'sku') {
                if (($row['omsSku'] ?? null) !== $r->identity || ($row['warehouseIds'] ?? null) !== [$warehouse] || (isset($row['skuId']) || isset($row['aliases']))) {
                    throw new RuntimeException('MP_RESTOCK_WRITE_SCOPE');
                }
            } elseif (($row['warehouseId'] ?? null) !== $warehouse || ($row['inboundBizUniqueNO'] ?? null) !== $r->identity || ($row['sid'] ?? null) !== 1 || ! is_array($row['packages'] ?? null) || ! $row['packages']) {
                throw new RuntimeException('MP_RESTOCK_WRITE_SCOPE');
            }
            $key = trim((string) config('shipout.production_app_key'));
            $secret = trim((string) config('shipout.production_app_secret'));
            $bearer = trim((string) config('shipout.production_bearer'));
            if (str_starts_with(strtolower($bearer), 'bearer ')) {
                $bearer = trim(substr($bearer, 7));
            }
            if ($key === '' || $secret === '' || $bearer === '') {
                throw new RuntimeException('MP_RESTOCK_WRITE_CONFIGURATION');
            }
            $ts = (string) now()->getTimestampMs();
            $response = Http::acceptJson()->withOptions(['allow_redirects' => false, 'verify' => true])
                ->withHeaders(['Authorization' => 'bearer '.$bearer, 'appKey' => $key, 'timestamp' => $ts, 'version' => '1.0.0', 'sign' => ShipOutSignature::sign($path, $ts, $secret)])
                ->connectTimeout(5)->timeout(20)->post('https://open.shipout.com/api'.$path, [$row]);
            if ($response->status() !== 200) {
                throw new RuntimeException('MP_RESTOCK_WRITE_UNCERTAIN');
            }
            $body = $response->json();
            if (! is_array($body) || ! array_is_list($body) || count($body) !== 1 || ($body[0]['result'] ?? null) !== 'OK' || ! is_array($body[0]['data'] ?? null)) {
                throw new RuntimeException('MP_RESTOCK_WRITE_UNCERTAIN');
            }
            $d = $body[0]['data'];
            if ($r->kind === 'sku') {
                if (($d['omsSku'] ?? null) !== $r->identity || ! is_string($d['skuId'] ?? null) || ! preg_match('/^[0-9]{1,30}$/D', $d['skuId'])) {
                    throw new RuntimeException('MP_RESTOCK_WRITE_UNCERTAIN');
                }
                $ack = ['omsSku' => $d['omsSku'], 'skuId' => $d['skuId']];
            } else {
                if (($d['status'] ?? null) !== 1 || ($d['sid'] ?? null) !== 1 || ($d['inboundBizUniqueNO'] ?? null) !== $r->identity
                    || ! is_string($d['inboundingId'] ?? null) || ! preg_match('/^[0-9]{1,30}$/D', $d['inboundingId'])
                    || ! is_string($d['inboundOrderNO'] ?? null) || ! preg_match('/^[A-Za-z0-9-]{1,80}$/D', $d['inboundOrderNO'])
                    || ! is_array($d['packageDetail'] ?? null)) {
                    throw new RuntimeException('MP_RESTOCK_WRITE_UNCERTAIN');
                }
                $ack = array_intersect_key($d, array_flip(['sid', 'status', 'inboundBizUniqueNO', 'inboundingId', 'inboundOrderNO', 'caseCount', 'skuCount']));
                $ack['packageDetail'] = array_map(fn ($p) => ['packageCode' => $p['packageCode'] ?? null, 'caseName' => $p['caseName'] ?? null, 'quantity' => $p['quantity'] ?? null,
                    'cartonMark' => array_map(fn ($m) => ['cartonLabelNO' => $m['cartonLabelNO'] ?? null], $p['cartonMark'] ?? [])], $d['packageDetail']);
                if (strlen(json_encode($ack, JSON_THROW_ON_ERROR)) > 1024 * 1024) {
                    throw new RuntimeException('MP_RESTOCK_WRITE_UNCERTAIN');
                }
            }
            $this->claims->record($claimId, 'acknowledged', $ack);

            return ['state' => 'acknowledged', 'receipt' => $ack];
        } catch (\Throwable) {
            $this->claims->record($claimId, 'uncertain');
            throw new RuntimeException('MP_RESTOCK_WRITE_UNCERTAIN');
        }
    }
}
