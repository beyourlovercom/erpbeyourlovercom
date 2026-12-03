<?php

namespace App\Modules\Orders\Application\Amazon;

use App\Modules\Logistics\Application\OverseaFiles\ProviderXlsxTableReader;
use App\Modules\Orders\Application\OrderOmsBatchImport;
use Illuminate\Http\UploadedFile;
use InvalidArgumentException;

final class AmazonFbmAdapter
{
    public function __construct(
        private readonly AmazonFbmReport $report,
        private readonly ProviderXlsxTableReader $reader,
    ) {}

    public static function enabled(): bool
    {
        return app()->environment('local', 'testing') && config('amazon_fbm.dev_enabled') === true;
    }

    public function read(UploadedFile $file): array
    {
        $extension = strtolower($file->getClientOriginalExtension());
        if ($file->getSize() > AmazonFbmReport::MAX_BYTES) {
            throw new InvalidArgumentException('Amazon 文件超过 5 MB。');
        }
        if ($extension === 'xlsx') {
            $parsed = $this->reader->read($file);

            return $this->report->parseRows($parsed['headers'], $parsed['rows']);
        }

        return $this->report->parseText((string) file_get_contents($file->getRealPath()), $extension);
    }

    /** Map only explicitly confirmed partner settlement terms, never Amazon retail price. */
    public function mappedRows(UploadedFile $file, array $mapping): array
    {
        $orders = $this->read($file);
        $bySku = [];
        foreach ($mapping as $entry) {
            if (! is_array($entry)) {
                throw new InvalidArgumentException('Amazon SKU 映射格式无效。');
            }
            $source = $entry['source_sku'] ?? null;
            $sku = $entry['erp_sku'] ?? null;
            $price = $entry['unit_price'] ?? null;
            $currency = $entry['currency'] ?? null;
            if (! is_string($source) || $source === '' || mb_strlen($source) > 128
                || ! is_string($sku) || trim($sku) === '' || mb_strlen($sku) > 128
                || ! is_string($price) || ! preg_match('/^(?:0|[1-9][0-9]{0,7})(?:\.[0-9]{1,2})?$/D', $price)
                || ! is_string($currency) || ! preg_match('/^[A-Z]{3}$/D', $currency)
                || isset($bySku[$source])) {
                throw new InvalidArgumentException('Amazon SKU 映射、结算单价或币种无效；单价必须明确确认。');
            }
            $bySku[$source] = ['sku' => trim($sku), 'unit_price' => $price, 'currency' => $currency];
        }
        $rows = [];
        $provenance = [];
        $used = [];
        foreach ($orders as $order) {
            foreach ($order['items'] as $item) {
                $source = $item['source_sku'];
                $terms = $bySku[$source] ?? null;
                if (! $terms) {
                    throw new InvalidArgumentException('第 '.$item['row'].' 行缺少明确的 SKU 映射及结算价格。');
                }
                $used[$source] = true;
                $entry = [
                    'external_order_number' => $order['external_order_number'],
                    'order_date' => $order['order_date'],
                    ...$order['address'],
                    'currency' => $terms['currency'],
                    'order_note' => '',
                    'sku' => $terms['sku'],
                    'quantity' => (string) $item['quantity'],
                    'unit_price' => $terms['unit_price'],
                ];
                $rows[] = ['row' => $item['row'], 'cells' => array_map(static fn ($key) => $entry[$key] ?? '', OrderOmsBatchImport::FIELDS)];
                $provenance[$item['row']] = [
                    'amazon_order_item_id' => $item['amazon_order_item_id'],
                    'amazon_source_sku' => $source,
                    'amazon_imported_quantity' => $item['quantity'],
                ];
            }
        }
        if (count($used) !== count($bySku)) {
            throw new InvalidArgumentException('SKU 映射包含当前文件不存在的商品，请重新读取文件。');
        }

        return ['headers' => OrderOmsBatchImport::FIELDS, 'rows' => $rows, 'provenance' => $provenance];
    }
}
