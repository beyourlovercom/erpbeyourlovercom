<?php

namespace App\Modules\Orders\Application\Amazon;

use InvalidArgumentException;

/**
 * Parse the seller-fulfilled unshipped report without creating orders or
 * inferring values that Amazon did not provide.
 */
final class AmazonFbmReport
{
    // Amazon SP-API Unshipped Orders Report, (optional sales-channel column is accepted on import).
    public const TEMPLATE_HEADERS = [
        'order-id', 'order-item-id', 'purchase-date', 'payments-date', 'reporting-date',
        'promise-date', 'days-past-promise', 'buyer-email', 'buyer-phone-number', 'sku',
        'product-name', 'quantity-purchased', 'quantity-shipped', 'quantity-to-ship',
        'ship-service-level', 'recipient-name', 'recipient-company-name', 'ship-address-1',
        'ship-address-2', 'ship-address-3', 'ship-city', 'ship-state', 'ship-postal-code',
        'ship-country', 'is-business-order', 'purchase-order-number', 'price-designation',
        'is-prime',
    ];

    public function template(): string
    {
        return implode("\t", self::TEMPLATE_HEADERS)."\r\n";
    }

    public const REQUIRED = [
        'order-id', 'order-item-id', 'purchase-date', 'sku', 'quantity-to-ship',
        'recipient-name', 'ship-address-1', 'ship-city', 'ship-country',
    ];

    public const MAX_BYTES = 5 * 1024 * 1024;

    public const MAX_ROWS = 2000;

    public const MAX_ORDERS = 200;

    public function parseText(string $content, string $extension): array
    {
        if (strlen($content) > self::MAX_BYTES) {
            throw new InvalidArgumentException('Amazon 文件超过 5 MB。');
        }
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);
        if (! mb_check_encoding($content, 'UTF-8') || str_contains($content, "\0")) {
            throw new InvalidArgumentException('Amazon 文件必须为 UTF-8 文本，请保留原始报表。');
        }
        $separator = match (strtolower($extension)) {
            'txt', 'tsv' => "\t",
            'csv' => ',',
            default => throw new InvalidArgumentException('不支持该 Amazon 文本文件格式。'),
        };
        $stream = fopen('php://temp', 'w+');
        try {
            fwrite($stream, $content);
            rewind($stream);
            $headers = fgetcsv($stream, 0, $separator, '"', '');
            if ($headers === false) {
                throw new InvalidArgumentException('Amazon 文件没有表头。');
            }
            $rows = [];
            $row = 1;
            while (($cells = fgetcsv($stream, 0, $separator, '"', '')) !== false) {
                $row++;
                if ($row > self::MAX_ROWS + 1) {
                    throw new InvalidArgumentException('Amazon 文件最多 2000 个商品行。');
                }
                $rows[] = ['row' => $row, 'cells' => $cells];
            }

            return $this->parseRows($headers, $rows);
        } finally {
            fclose($stream);
        }
    }

    /**
     * Also accepts the existing ProviderXlsxTableReader header/row contract.
     *
     * @param  list<string|null>  $headers
     * @param  list<array{row:int,cells:list<string|null>}>  $rows
     */
    public function parseRows(array $headers, array $rows): array
    {
        $headers = array_map(static fn ($v) => strtolower(trim((string) $v)), $headers);
        if (count($headers) > 200 || count($headers) !== count(array_unique($headers))) {
            throw new InvalidArgumentException('Amazon 表头重复或字段数量超限。');
        }
        $missing = array_diff(self::REQUIRED, $headers);
        if ($missing !== []) {
            throw new InvalidArgumentException('缺少 Amazon 待发货字段：'.implode(', ', $missing));
        }
        if (count($rows) > self::MAX_ROWS) {
            throw new InvalidArgumentException('Amazon 文件最多 2000 个商品行。');
        }
        $orders = [];
        $seen = [];
        foreach ($rows as $raw) {
            $row = $raw['row'];
            $cells = array_map(static fn ($v) => trim((string) $v), $raw['cells']);
            if (implode('', $cells) === '') {
                continue;
            }
            if (count($cells) > count($headers)) {
                throw new InvalidArgumentException("第 {$row} 行列数超过表头。");
            }
            $entry = array_combine($headers, array_pad($cells, count($headers), ''));
            foreach (self::REQUIRED as $key) {
                if ($entry[$key] === '') {
                    throw new InvalidArgumentException("第 {$row} 行缺少 {$key}。");
                }
            }
            $number = $entry['order-id'];
            $itemId = $entry['order-item-id'];
            if (! preg_match('/^[A-Z0-9]+-[0-9]{7}-[0-9]{7}$/D', $number)
                || ! preg_match('/^[A-Za-z0-9]{1,64}$/D', $itemId)) {
                throw new InvalidArgumentException("第 {$row} 行 Amazon 订单或商品行编号无效，请使用原始文件。");
            }
            if (isset($seen[$number][$itemId])) {
                throw new InvalidArgumentException("第 {$row} 行重复 Amazon 商品行编号。");
            }
            $seen[$number][$itemId] = true;
            $qty = $entry['quantity-to-ship'];
            if (! preg_match('/^[1-9][0-9]{0,4}$/D', $qty)) {
                throw new InvalidArgumentException("第 {$row} 行 quantity-to-ship 必须为正整数。");
            }
            $purchased = $entry['quantity-purchased'] ?? '';
            $shipped = $entry['quantity-shipped'] ?? '';
            if (($purchased !== '' && ! preg_match('/^[1-9][0-9]{0,4}$/D', $purchased))
                || ($shipped !== '' && ! preg_match('/^(?:0|[1-9][0-9]{0,4})$/D', $shipped))
                || ($purchased !== '' && (int) $qty > (int) $purchased)
                || ($purchased !== '' && $shipped !== '' && (int) $purchased - (int) $shipped !== (int) $qty)) {
                throw new InvalidArgumentException("第 {$row} 行购买、已发和待发数量不一致，请核对 Amazon 原始报表。");
            }
            $date = $entry['purchase-date'];
            if (! preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})(?:[T ].*)?$/D', $date, $parts)
                || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                throw new InvalidArgumentException("第 {$row} 行 purchase-date 日期无效。");
            }
            $address = [
                'recipient_name' => $entry['recipient-name'],
                'phone' => ($entry['ship-phone-number'] ?? '') ?: ($entry['buyer-phone-number'] ?? ''),
                'country' => strtoupper($entry['ship-country']),
                'province_state' => $entry['ship-state'] ?? '',
                'city' => $entry['ship-city'],
                'address_line_1' => $entry['ship-address-1'],
                'address_line_2' => implode(' ', array_filter([$entry['ship-address-2'] ?? '', $entry['ship-address-3'] ?? ''], static fn ($v) => $v !== '')),
                'postal_code' => $entry['ship-postal-code'] ?? '',
            ];
            if (! preg_match('/^[A-Z]{2}$/D', $address['country'])) {
                throw new InvalidArgumentException("第 {$row} 行 ship-country 不是两位国家代码。");
            }
            $date = substr($date, 0, 10);
            if (! isset($orders[$number])) {
                $orders[$number] = ['external_order_number' => $number, 'order_date' => $date, 'address' => $address, 'items' => []];
            } elseif ($orders[$number]['address'] !== $address || $orders[$number]['order_date'] !== $date) {
                throw new InvalidArgumentException("第 {$row} 行同一 Amazon 订单的收件资料或日期不一致。");
            }
            if (count($orders[$number]['items']) >= 100 || count($orders) > self::MAX_ORDERS) {
                throw new InvalidArgumentException('Amazon 文件最多 200 单，每单最多 100 个商品行。');
            }
            // The actionable report may omit price; preserve only observed evidence.
            $orders[$number]['items'][] = [
                'row' => $row,
                'amazon_order_item_id' => $itemId,
                'source_sku' => $entry['sku'],
                'quantity' => (int) $qty,
                'reported_item_price' => ($entry['item-price'] ?? '') !== '' ? $entry['item-price'] : null,
                'reported_currency' => ($entry['currency'] ?? '') !== '' ? $entry['currency'] : null,
            ];
        }
        if ($orders === []) {
            throw new InvalidArgumentException('Amazon 文件没有待发货商品行。');
        }

        return array_values($orders);
    }
}
