<?php

namespace App\Modules\Logistics\Application;

use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class UspsZoneChartSyncService
{
    private const ENDPOINT = 'https://postcalc.usps.com/DomesticZoneChart/GetZoneChart';

    /**
     * One-time/manual import of the current official USPS zone chart into the existing
     * versioned rate-zone table. This service does not schedule or repeat itself.
     */
    public function sync(int $versionId, string $shippingDate): array
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $shippingDate)
            || ! checkdate((int) substr($shippingDate, 5, 2), (int) substr($shippingDate, 8, 2), (int) substr($shippingDate, 0, 4))) {
            throw new RuntimeException('USPS 分区日期格式无效');
        }

        $version = DB::table('logistics_rate_versions as v')
            ->join('logistics_rate_books as b', 'b.id', '=', 'v.book_id')
            ->where('v.id', $versionId)
            ->select('v.*', 'b.key as book_key')
            ->first();
        if (! $version || $version->book_key !== 'usps_public_20261004' || $version->status !== 'draft') {
            throw new RuntimeException('仅允许同步至 USPS 官方费率草稿版本');
        }

        $warehouses = DB::table('warehouses')->where('country_code', 'US')->where('is_active', true)
            ->orderBy('code')->get(['code', 'postal_code']);
        $eligible = [];
        $skipped = [];
        foreach ($warehouses as $warehouse) {
            $zip = trim((string) $warehouse->postal_code);
            if (! preg_match('/^\d{5}$/D', $zip)) {
                $skipped[] = ['warehouse_code' => $warehouse->code, 'reason' => 'origin_zip_missing_or_invalid'];
                continue;
            }
            $eligible[] = ['warehouse_code' => $warehouse->code, 'origin_zip' => $zip, 'origin_prefix' => substr($zip, 0, 3)];
        }
        if ($eligible === []) {
            throw new RuntimeException('没有具备有效美国始发 ZIP 的启用仓库');
        }

        $charts = [];
        foreach (array_unique(array_column($eligible, 'origin_prefix')) as $prefix) {
            $response = Http::acceptJson()->withHeaders([
                'User-Agent' => 'BYL-ERP1-LogisticsRateCenter/1.0',
                'X-Requested-With' => 'XMLHttpRequest',
                'Referer' => 'https://postcalc.usps.com/DomesticZoneChart',
            ])->timeout(25)->get(self::ENDPOINT, [
                'zipCode3Digit' => $prefix,
                'shippingDate' => date('m/d/Y', strtotime($shippingDate)),
            ]);
            if (! $response->successful()) {
                throw new RuntimeException('USPS 官方分区服务暂不可用：HTTP '.$response->status());
            }
            $data = $response->json();
            if (! is_array($data) || ($data['ZIPCodeError'] ?? '') !== '' || ($data['ShippingDateError'] ?? '') !== ''
                || ($data['PageError'] ?? '') !== '') {
                throw new RuntimeException('USPS 官方分区返回错误：'.(string) ($data['PageError'] ?? '响应格式无效'));
            }
            $effective = DateTimeImmutable::createFromFormat('!F j, Y', (string) ($data['EffectiveDate'] ?? ''));
            if (! $effective || $effective->format('Y-m-d') > $shippingDate) {
                throw new RuntimeException('USPS 分区生效日期缺失或晚于试算日期');
            }
            $charts[$prefix] = ['effective_date' => $effective->format('Y-m-d'), ...$this->parseChart($data, $prefix)];
        }

        $effectiveDates = array_values(array_unique(array_column($charts, 'effective_date')));
        if (count($effectiveDates) !== 1) {
            throw new RuntimeException('USPS 各始发分区返回的生效日期不一致');
        }
        $effectiveDate = $effectiveDates[0];
        $probeDate = (new DateTimeImmutable($shippingDate))->modify('+31 days');
        $probeResponse = Http::acceptJson()->withHeaders([
            'User-Agent' => 'BYL-ERP1-LogisticsRateCenter/1.0',
            'X-Requested-With' => 'XMLHttpRequest',
            'Referer' => 'https://postcalc.usps.com/DomesticZoneChart',
        ])->timeout(25)->get(self::ENDPOINT, [
            'zipCode3Digit' => array_key_first($charts),
            'shippingDate' => $probeDate->format('m/d/Y'),
        ]);
        if (! $probeResponse->successful()) {
            throw new RuntimeException('无法核实 USPS 分区表有效期：HTTP '.$probeResponse->status());
        }
        $probe = $probeResponse->json();
        $validUntil = $shippingDate;
        $rangeError = (string) ($probe['ShippingDateError'] ?? '');
        if (preg_match('/between (\d{2}\/\d{2}\/\d{4}) and (\d{2}\/\d{2}\/\d{4})/i', $rangeError, $range)) {
            $end = DateTimeImmutable::createFromFormat('!m/d/Y', $range[2]);
            if ($end) {
                $validUntil = $end->format('Y-m-d');
            }
        } elseif (($probe['ShippingDateError'] ?? '') === '' && ($probe['PageError'] ?? '') === '') {
            $probeEffective = DateTimeImmutable::createFromFormat('!F j, Y', (string) ($probe['EffectiveDate'] ?? ''));
            if ($probeEffective && $probeEffective->format('Y-m-d') > $effectiveDate) {
                $validUntil = $probeEffective->modify('-1 day')->format('Y-m-d');
            } else {
                $validUntil = $probeDate->format('Y-m-d');
            }
        }
        if ($validUntil < $shippingDate) {
            throw new RuntimeException('USPS 分区表有效期早于本次试算日期');
        }
        $records = [];
        foreach ($eligible as $warehouse) {
            foreach ($charts[$warehouse['origin_prefix']]['zones'] as $zone) {
                $records[] = [
                    'version_id' => $versionId,
                    'zone_key' => 'usps.'.strtolower($warehouse['warehouse_code']).'.'.$zone['service'].'.'.$zone['postal_match_type'].'.'.$zone['postal_start'].'-'.$zone['postal_end'],
                    'warehouse_code' => $warehouse['warehouse_code'],
                    'carrier' => 'USPS',
                    'service' => $zone['service'],
                    'destination_country' => 'US',
                    'postal_match_type' => $zone['postal_match_type'],
                    'postal_start' => $zone['postal_start'],
                    'postal_end' => $zone['postal_end'],
                    'zone_label' => $zone['zone_label'],
                    'review_status' => 'verified',
                    'source_sheet' => 'USPS Zone Chart '.$effectiveDate,
                    'source_cells' => 'GetZoneChart/'.$warehouse['origin_prefix'].'/'.$zone['source_cell'],
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }
        }

        $warehouseCodes = array_column($eligible, 'warehouse_code');
        DB::transaction(function () use ($versionId, $warehouseCodes, $records, $effectiveDate, $validUntil, $eligible, $skipped): void {
            $locked = DB::table('logistics_rate_versions')->where('id', $versionId)->lockForUpdate()->first();
            if (! $locked || $locked->status !== 'draft') {
                throw new RuntimeException('USPS 费率版本状态已变化，未写入分区');
            }
            DB::table('logistics_rate_zones')->where('version_id', $versionId)->where('carrier', 'USPS')
                ->whereIn('warehouse_code', $warehouseCodes)->delete();
            foreach (array_chunk($records, 500) as $chunk) {
                DB::table('logistics_rate_zones')->insert($chunk);
            }
            $notes = json_decode($locked->notes ?? '[]', true);
            if (! is_array($notes)) {
                $notes = [];
            }
            $notes['usps_zone_chart_sync'] = [
                'source' => self::ENDPOINT,
                'effective_date' => $effectiveDate,
                'valid_until' => $validUntil,
                'retrieved_at' => now()->toIso8601String(),
                'warehouses' => $eligible,
                'skipped_warehouses' => $skipped,
                'zone_rows' => count($records),
            ];
            DB::table('logistics_rate_versions')->where('id', $versionId)->update([
                'notes' => json_encode($notes, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'updated_at' => now(),
            ]);
        });

        return [
            'version_id' => $versionId,
            'source' => self::ENDPOINT,
            'effective_date' => $effectiveDate,
            'valid_until' => $validUntil,
            'warehouse_count' => count($eligible),
            'zone_count' => count($records),
            'warehouses' => $eligible,
            'skipped_warehouses' => $skipped,
        ];
    }

    private function parseChart(array $data, string $originPrefix): array
    {
        $zones = [];
        foreach (['Column0', 'Column1', 'Column2', 'Column3'] as $column) {
            if (! is_array($data[$column] ?? null)) {
                throw new RuntimeException('USPS 分区表缺少 '.$column);
            }
            foreach ($data[$column] as $index => $cell) {
                $zipCodes = is_array($cell) ? trim((string) ($cell['ZipCodes'] ?? '')) : '';
                if (preg_match('/^(\d{3})(?:---(\d{3}))?$/D', $zipCodes, $zip)) {
                    $start = $zip[1];
                    $end = $zip[2] ?? $start;
                    $matchType = $start === $end ? 'prefix' : 'range';
                } elseif (preg_match('/^(\d{5})$/D', $zipCodes, $zip)) {
                    // USPS occasionally places a five-digit general exception in Column0–3,
                    // rather than in the separate Zip5Digit array.
                    $start = $end = $zip[1];
                    $matchType = 'exact';
                } else {
                    throw new RuntimeException('USPS 三位/五位邮编分区格式异常');
                }
                if (! preg_match('/^([1-9])[*+]*$/D', trim((string) ($cell['Zone'] ?? '')), $zone)) {
                    throw new RuntimeException('USPS 分区标签超出当前费率 Zone 1–9');
                }
                if (strcmp($start, $end) > 0) {
                    throw new RuntimeException('USPS 邮编区间逆序');
                }
                $zones[] = [
                    'service' => '*',
                    'postal_match_type' => $matchType,
                    'postal_start' => $start,
                    'postal_end' => $end,
                    'zone_label' => $zone[1],
                    'source_cell' => $column.':'.$index,
                ];
            }
        }
        $base = array_values(array_filter($zones, fn ($row) => strlen($row['postal_start']) === 3));
        usort($base, fn ($a, $b) => strcmp($a['postal_start'], $b['postal_start']));
        $lastEnd = null;
        foreach ($base as $row) {
            if ($lastEnd !== null && strcmp($row['postal_start'], $lastEnd) <= 0) {
                throw new RuntimeException('USPS 三位邮编分区存在重叠');
            }
            $lastEnd = $row['postal_end'];
        }

        foreach ($data['Zip5Digit'] ?? [] as $index => $cell) {
            if (! is_array($cell) || ! preg_match('/^(\d{5})(?:---(\d{5}))?$/D', trim((string) ($cell['ZipCodes'] ?? '')), $zip)) {
                throw new RuntimeException('USPS 五位邮编例外格式异常');
            }
            if (! preg_match('/^([1-9])$/D', trim((string) ($cell['Zone'] ?? '')), $zone)) {
                throw new RuntimeException('USPS 五位邮编例外分区异常');
            }
            $mailService = trim((string) ($cell['MailService'] ?? ''));
            if ($mailService === '') {
                $service = '*';
            } elseif (stripos($mailService, 'Priority Mail') !== false) {
                $service = 'priority';
            } elseif (stripos($mailService, 'Ground Advantage') !== false && stripos($mailService, '< 16 oz') !== false) {
                $service = 'ground_advantage_under_16oz';
            } else {
                throw new RuntimeException('USPS 五位邮编出现未识别的服务例外：'.$mailService);
            }
            $start = $zip[1];
            $end = $zip[2] ?? $start;
            if (strcmp($start, $end) > 0) {
                throw new RuntimeException('USPS 五位邮编例外区间逆序');
            }
            $zones[] = [
                'service' => $service,
                'postal_match_type' => $start === $end ? 'exact' : 'range',
                'postal_start' => $start,
                'postal_end' => $end,
                'zone_label' => $zone[1],
                'source_cell' => 'Zip5Digit:'.$index,
            ];
        }

        return ['zones' => $zones];
    }
}
