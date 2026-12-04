<?php

namespace App\Modules\Orders\Application\Amazon;

use InvalidArgumentException;

/**
 * Candidate Seller Central TSV serializer. Calling service must prove actual
 * handover, order-item lineage, authorized seller and quantity allocation.
 * This does not mark orders shipped/notified or upload to Amazon.
 */
final class AmazonShipmentConfirmation
{
    public const HEADERS = [
        'order-id', 'order-item-id', 'quantity', 'ship-date', 'carrier-code',
        'carrier-name', 'tracking-number', 'ship-method',
    ];

    /** @param list<array<string,string|int>> $rows */
    public function encode(array $rows): string
    {
        if ($rows === [] || count($rows) > 2000) {
            throw new InvalidArgumentException('发货文件需要 1–2000 个已核实商品发货行。');
        }
        $lines = [implode("\t", self::HEADERS)];
        $seen = [];
        foreach ($rows as $i => $row) {
            $n = $i + 1;
            $cells = [];
            foreach (self::HEADERS as $key) {
                $value = (string) ($row[$key] ?? '');
                if (preg_match('/[\x00-\x1F\x7F]/', $value)
                    || preg_match('/^\s*[=+@-]/u', $value)) {
                    throw new InvalidArgumentException("发货行 {$n} 的 {$key} 含不安全字符。");
                }
                if ($value === '' && $key !== 'carrier-name') {
                    throw new InvalidArgumentException("发货行 {$n} 缺少 {$key}。");
                }
                $cells[$key] = $value;
            }
            if (! preg_match('/^[A-Z0-9]+-[0-9]{7}-[0-9]{7}$/D', $cells['order-id'])
                || ! preg_match('/^[A-Za-z0-9]{1,64}$/D', $cells['order-item-id'])
                || ! preg_match('/^[1-9][0-9]{0,4}$/D', $cells['quantity'])
                || ! preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $cells['ship-date'], $date)
                || ! checkdate((int) $date[2], (int) $date[3], (int) $date[1])) {
                throw new InvalidArgumentException("发货行 {$n} 的订单编号、商品行、数量或发货日期无效。");
            }
            $key = implode('|', [$cells['order-id'], $cells['order-item-id'], $cells['tracking-number']]);
            if (isset($seen[$key])) {
                throw new InvalidArgumentException("发货行 {$n} 重复同一订单商品和包裹。");
            }
            $seen[$key] = true;
            $lines[] = implode("\t", $cells);
        }

        return implode("\r\n", $lines)."\r\n";
    }
}
