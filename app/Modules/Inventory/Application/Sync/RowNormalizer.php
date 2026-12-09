<?php

namespace App\Modules\Inventory\Application\Sync;

final class RowNormalizer
{
    private const STATUS_MAP = [
        '正品'      => 'sellable',
        'sellable'  => 'sellable',
        '次品'      => 'defective',
        'defective' => 'defective',
    ];

    public static function normalizeStockStatus(?string $raw): ?string
    {
        if ($raw === null || trim($raw) === '') return null;
        foreach (self::STATUS_MAP as $label => $value) {
            if (mb_strtolower(trim($raw)) === mb_strtolower($label)) return $value;
        }
        return null;
    }

    public static function normalizeDate(?string $raw): ?string
    {
        if ($raw === null || trim($raw) === '') return null;
        $raw = trim($raw);
        foreach (['Y-m-d', 'Y/m/d', 'm/d/Y', 'd/m/Y'] as $fmt) {
            $dt = \DateTime::createFromFormat($fmt, $raw);
            if ($dt !== false) return $dt->format('Y-m-d');
        }
        $ts = strtotime($raw);
        return $ts !== false ? date('Y-m-d', $ts) : null;
    }

    public static function normalizeQuantity(?string $raw): ?int
    {
        if ($raw === null || trim($raw) === '') return null;
        $value = trim($raw);
        if (!preg_match('/^[+-]?\d+$/', $value)) return null;
        return (int) $value;
    }

    public static function normalizeSku(?string $raw): ?string
    {
        if ($raw === null) return null;
        $trimmed = trim($raw);
        return $trimmed !== '' ? $trimmed : null;
    }

    public static function mapHeaders(array $headers): array
    {
        $map = [];
        foreach ($headers as $idx => $h) {
            $norm = mb_strtolower(trim($h));
            match (true) {
                str_contains($norm, 'sku')                                         => $map['sku']           = $idx,
                str_contains($norm, 'qty') || str_contains($norm, '数量')          => $map['quantity']      = $idx,
                str_contains($norm, 'stock prop') || str_contains($norm, '库存属性')=> $map['stock_status']  = $idx,
                str_contains($norm, 'stock count') || str_contains($norm, '库存统计')=>$map['stock_count_at']= $idx,
                str_contains($norm, 'putaway') || str_contains($norm, '上架')       => $map['putaway_date']  = $idx,
                str_contains($norm, 'product') || str_contains($norm, '产品')       => $map['product_name']  = $idx,
                str_contains($norm, 'warehouse') || str_contains($norm, '仓库')     => $map['warehouse']     = $idx,
                str_contains($norm, 'dimension') || str_contains($norm, '尺寸')     => $map['dimension']     = $idx,
                str_contains($norm, 'volume') || str_contains($norm, '体积')        => $map['total_volume']  = $idx,
                default => null,
            };
        }
        return $map;
    }

    /** Normalize one mapped spreadsheet row, without changing adapter-specific row handling. */
    public static function mappedRow(int $rowNo, callable $get): NormalizedRow
    {
        $rawSku = $get('sku');
        $rawQty = $get('quantity');
        $rawStatus = $get('stock_status');
        $rawCnt = $get('stock_count_at');
        $rawPutaway = $get('putaway_date');

        return new NormalizedRow(
            sourceRowNo:   $rowNo,
            sku:           self::normalizeSku($rawSku),
            stockStatus:   ($rawStatus === null || trim((string) $rawStatus) === '') ? 'sellable' : self::normalizeStockStatus((string) $rawStatus),
            stockCountAt:  self::normalizeDate($rawCnt),
            putawayDate:   self::normalizeDate($rawPutaway),
            quantity:      self::normalizeQuantity($rawQty),
            rawProductName:   $get('product_name'),
            rawWarehouseName: $get('warehouse'),
            rawDimension:     $get('dimension'),
            rawTotalVolume:   $get('total_volume'),
            rawStockStatus:   $rawStatus,
            rawStockCountDate: $rawCnt !== null ? (string) $rawCnt : null,
            rawPutawayDate:    $rawPutaway !== null ? (string) $rawPutaway : null,
            rawQuantity:       $rawQty !== null ? (string) $rawQty : null,
        );
    }
}
