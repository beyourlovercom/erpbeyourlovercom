<?php

namespace App\Modules\B2b\Application;

use App\Modules\Products\Infrastructure\Models\Product;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use ZipArchive;

final class PriceListReader
{
    public function read(UploadedFile $file): array
    {
        $path = $file->getRealPath();
        $ext = strtolower($file->getClientOriginalExtension());
        if (! in_array($ext, ['xls', 'xlsx'], true) || ! $path || $file->getSize() > 40 * 1024 * 1024) {
            $this->invalid('仅支持 40MB 内的 XLS / XLSX。');
        }
        if ($ext === 'xlsx') {
            $zip = new ZipArchive;
            if ($zip->open($path) !== true) {
                $this->invalid('XLSX 文件无效。');
            }
            try {
                $size = 0;
                if ($zip->numFiles > 1500) {
                    $this->invalid('XLSX 文件条目过多。');
                }
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $entry = $zip->statIndex($i);
                    $size += (int) ($entry['size'] ?? 0);
                    if ($size > 160 * 1024 * 1024) {
                        $this->invalid('XLSX 解压大小超限。');
                    }
                }
            } finally {
                $zip->close();
            }
        }
        try {
            $reader = IOFactory::createReader($ext === 'xls' ? 'Xls' : 'Xlsx');
            $reader->setReadDataOnly(true);
            $reader->setReadEmptyCells(false);
            $info = $reader->listWorksheetInfo($path);
            if (count($info) > 12) {
                $this->invalid('工作表数量超限。');
            }
            foreach ($info as $sheet) {
                if ($sheet['totalRows'] > 3000 || $sheet['totalColumns'] > 80) {
                    $this->invalid('工作表尺寸超限，请仅保留价表数据。');
                }
            }
            $reader->setReadFilter(new class implements IReadFilter
            {
                public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
                {
                    return $row <= 3000 && Coordinate::columnIndexFromString($columnAddress) <= 80;
                }
            });
            $workbook = $reader->load($path);
            try {
                $rows = [];
                $issues = [];
                $seen = [];
                $duplicates = [];
                foreach ($workbook->getWorksheetIterator() as $sheet) {
                    $headers = null;
                    foreach ($sheet->getRowIterator() as $row) {
                        $number = $row->getRowIndex();
                        $cells = [];
                        $it = $row->getCellIterator();
                        $it->setIterateOnlyExistingCells(true);
                        foreach ($it as $cell) {
                            $v = $cell->getValue();
                            if (is_scalar($v)) {
                                $cells[Coordinate::columnIndexFromString($cell->getColumn())] = trim((string) $v);
                            }
                        }
                        $candidate = $this->headers($cells);
                        if ($candidate !== null) {
                            $headers = $candidate;

                            continue;
                        }
                        if (! $headers) {
                            continue;
                        }
                        $sourceSku = trim($cells[$headers['sku']] ?? '');
                        // Layout-only whitespace in original spreadsheets is not a SKU suffix.
                        // Keep punctuation, variant labels and all other identity characters.
                        $sku = trim(preg_replace('/\s+/u', ' ', $sourceSku) ?? $sourceSku);
                        $priceValues = array_map(fn ($f) => trim($cells[$headers[$f]] ?? ''), ['msrp', 'wholesale_price', 'distributor_price']);
                        if ($sku === '' && count(array_filter($priceValues, fn ($v) => $v !== '')) === 0) {
                            continue;
                        }
                        if ($sku === '' || ! preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._ -]{0,79}$/D', $sku) || count(array_filter($priceValues, fn ($v) => $v !== '')) !== 3) {
                            $issues[] = ['sheet' => $sheet->getTitle(), 'row' => $number, 'sku' => $sku, 'reason' => '缺少型号或三档价格，请检查原表。'];

                            continue;
                        }
                        $sku = trim($sku);
                        $key = mb_strtolower($sku);
                        if (isset($seen[$key])) {
                            $duplicates[$key] = true;
                            $issues[] = ['sheet' => $sheet->getTitle(), 'row' => $number, 'sku' => $sku, 'reason' => '型号重复，请人工核对。'];

                            continue;
                        }
                        $seen[$key] = true;
                        $prices = [];
                        foreach ($priceValues as $v) {
                            $v = trim(preg_replace('/^(?:USD|US\$|\$)\s*/i', '', $v));
                            if (! preg_match('/^(?:0|[1-9][0-9]{0,7})(?:\.[0-9]{1,2})?$/D', $v)) {
                                $prices = [];
                                break;
                            }
                            $prices[] = number_format((float) $v, 2, '.', '');
                        }
                        if (count($prices) !== 3) {
                            $issues[] = ['sheet' => $sheet->getTitle(), 'row' => $number, 'sku' => $sku, 'reason' => '价格格式无效，禁止公式或自动换算。'];

                            continue;
                        }
                        $rows[] = ['sku' => $sku, 'source_name' => mb_substr($cells[$headers['name'] ?? -1] ?? '', 0, 255), 'msrp' => $prices[0], 'wholesale_price' => $prices[1], 'distributor_price' => $prices[2],
                            'specifications' => mb_substr($cells[$headers['specifications'] ?? -1] ?? '', 0, 4000), 'features' => mb_substr($cells[$headers['features'] ?? -1] ?? '', 0, 4000),
                            'source_sheet' => $sheet->getTitle(), 'source_row' => $number, 'source_sku' => $sourceSku];
                        if (count($rows) + count($issues) > 1000) {
                            $this->invalid('单次导入最多1000个候选行。');
                        }
                    }
                }
            } finally {
                $workbook->disconnectWorksheets();
            }
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable) {
            $this->invalid('无法读取价表，请核对文件格式。');
        }
        $rows = array_values(array_filter($rows, fn ($r) => ! isset($duplicates[mb_strtolower($r['sku'])])));
        if (! $rows) {
            $this->invalid('未找到包含型号、MSRP、Wholesale Price、Distributor Price 的 USD 价表。');
        }
        $skus = array_map(fn ($r) => mb_strtolower($r['sku']), $rows);
        $products = Product::query()->businessCatalog()->where('is_active', true)->whereIn(DB::raw('LOWER(sku)'), $skus)->get(['id', 'sku', 'name', 'brand'])->groupBy(fn ($p) => mb_strtolower($p->sku));
        foreach ($rows as &$row) {
            $matches = $products->get(mb_strtolower($row['sku']));
            $p = $matches?->count() === 1 ? $matches->first() : null;
            $row['product_id'] = $p?->id;
            $row['name'] = $p?->name;
            $row['brand'] = $p?->brand;
            if (! $p) {
                $issues[] = ['sheet' => $row['source_sheet'], 'row' => $row['source_row'], 'sku' => $row['sku'], 'reason' => '未唯一匹配启用的 ERP SKU，不能导入。'];
            }
        }
        unset($row);

        return ['rows' => $rows, 'issues' => $issues, 'currency' => 'USD', 'sha256' => hash_file('sha256', $path)];
    }

    private function headers(array $cells): ?array
    {
        $out = [];
        foreach ($cells as $i => $raw) {
            $v = mb_strtolower(preg_replace('/\s+/u', ' ', trim($raw)));
            if (preg_match('/^(model( no\.?| number)?|sku|product (no\.?|number)|型号|产品型号|产品sku)$/u', $v)) {
                $out['sku'] = $i;
            } elseif (preg_match('/^msrp|recommend.*msrp|recommended.*retail/', $v) && preg_match('/us\$|usd|\(us\$\)/', $v)) {
                $out['msrp'] = $i;
            } elseif (str_contains($v, 'wholesale price') && preg_match('/us\$|usd/', $v)) {
                $out['wholesale_price'] = $i;
            } elseif (str_contains($v, 'distributor price') && preg_match('/us\$|usd/', $v)) {
                $out['distributor_price'] = $i;
            } elseif (in_array($v, ['name', 'product name', '产品名称'], true)) {
                $out['name'] = $i;
            } elseif (in_array($v, ['specifications', 'product specifications', '规格'], true)) {
                $out['specifications'] = $i;
            } elseif (in_array($v, ['features', 'key features', '产品特点'], true)) {
                $out['features'] = $i;
            }
        }

        return count(array_intersect(['sku', 'msrp', 'wholesale_price', 'distributor_price'], array_keys($out))) === 4 ? $out : null;
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['file' => $message]);
    }
}
