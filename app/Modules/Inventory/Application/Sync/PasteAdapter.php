<?php

namespace App\Modules\Inventory\Application\Sync;

/**
 * Parses tab-separated paste input (copy from spreadsheet).
 * Minimum required columns: SKU, Qty. All other known columns are mapped if present.
 * A selected target warehouse is mandatory; raw warehouse column is reference only.
 */
final class PasteAdapter
{
    /** @return NormalizedRow[] */
    public function parse(string $text): array
    {
        $lines = preg_split('/\r?\n/', trim($text));
        if (count($lines) < 2) return [];

        $headers = array_map('trim', explode("\t", array_shift($lines)));
        $colMap   = RowNormalizer::mapHeaders($headers);

        if (!isset($colMap['sku']) || !isset($colMap['quantity'])) return [];

        $rows = [];
        foreach ($lines as $i => $line) {
            if (trim($line) === '') continue;
            $cells = array_map('trim', explode("\t", $line));
            $get   = fn (string $key) => isset($colMap[$key]) ? ($cells[$colMap[$key]] ?? null) : null;

            $rows[] = RowNormalizer::mappedRow($i + 2, $get);
        }
        return $rows;
    }
}
