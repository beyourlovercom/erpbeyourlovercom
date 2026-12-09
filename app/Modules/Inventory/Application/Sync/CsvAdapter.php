<?php

namespace App\Modules\Inventory\Application\Sync;

use Illuminate\Http\UploadedFile;

final class CsvAdapter
{
    /** @return NormalizedRow[] */
    public function parse(UploadedFile $file): array
    {
        $handle = fopen($file->getRealPath(), 'r');
        if ($handle === false) return [];

        $rawHeaders = fgetcsv($handle);
        if ($rawHeaders === false || $rawHeaders === null) { fclose($handle); return []; }

        $headers = array_map('trim', $rawHeaders);
        $colMap  = RowNormalizer::mapHeaders($headers);

        if (!isset($colMap['sku']) || !isset($colMap['quantity'])) { fclose($handle); return []; }

        $rows = [];
        $rowNo = 2;
        while (($cells = fgetcsv($handle)) !== false) {
            if ($cells === null) continue;
            $cells = array_map('trim', $cells);
            $get   = fn (string $key) => isset($colMap[$key]) ? ($cells[$colMap[$key]] ?? null) : null;

            $rawSku     = $get('sku');
            $rawQty     = $get('quantity');

            if ($rawSku === null && $rawQty === null) { $rowNo++; continue; }

            $rows[] = RowNormalizer::mappedRow($rowNo, $get);
            $rowNo++;
        }
        fclose($handle);
        return $rows;
    }
}
