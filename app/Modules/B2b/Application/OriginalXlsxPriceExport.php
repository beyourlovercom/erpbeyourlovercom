<?php

namespace App\Modules\B2b\Application;

use DOMDocument;
use DOMXPath;
use Illuminate\Validation\ValidationException;
use ZipArchive;

final class OriginalXlsxPriceExport
{
    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['file' => $message]);
    }

    private function xml(ZipArchive $zip, string $path): DOMXPath
    {
        $xml = $zip->getFromName($path);
        $doc = new DOMDocument;
        if ($xml === false || str_contains($xml, '<!DOCTYPE') || ! $doc->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            $this->fail('原始工作簿 XML 无效。');
        }

        return new DOMXPath($doc);
    }

    public function write(string $source, string $target, array $updates): void
    {
        if (! copy($source, $target)) {
            $this->fail('原件复制失败。');
        }
        $zip = new ZipArchive;
        if ($zip->open($target) !== true) {
            $this->fail('原件不是有效 XLSX。');
        }
        try {
            $workbook = $this->xml($zip, 'xl/workbook.xml');
            $rels = $this->xml($zip, 'xl/_rels/workbook.xml.rels');
            $paths = [];
            foreach ($workbook->query('//*[local-name()="sheets"]/*[local-name()="sheet"]') as $sheet) {
                $rid = $sheet->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
                foreach ($rels->query('//*[local-name()="Relationship"]') as $rel) {
                    if ($rel->getAttribute('Id') !== $rid) {
                        continue;
                    }
                    $t = $rel->getAttribute('Target');
                    $path = str_starts_with($t, '/') ? ltrim($t, '/') : 'xl/'.$t;
                    if ($rel->getAttribute('TargetMode') === 'External' || ! preg_match('~^xl/worksheets/[A-Za-z0-9_.-]+\.xml$~D', $path) || str_contains($path, '..')) {
                        $this->fail('工作表路径无法安全保留。');
                    }
                    $paths[$sheet->getAttribute('name')] = $path;
                }
            }
            foreach ($updates as $name => $cells) {
                $path = $paths[$name] ?? null;
                $xml = $path ? $zip->getFromName($path) : false;
                if ($xml === false) {
                    $this->fail('原始工作表已变化。');
                }
                // Only replace the numeric value bytes of a verified existing price cell.
                // All style, formula, relationship, WPS image and other package parts remain unchanged.
                foreach ($cells as $coordinate => $value) {
                    if (! preg_match('/^[A-Z]{1,3}[1-9][0-9]{0,3}$/D', $coordinate) || ! preg_match('/^(?:0|[1-9][0-9]{0,7})\.[0-9]{2}$/D', $value)) {
                        $this->fail('价格坐标或数值无效。');
                    }
                    $pattern = '~(<c\b(?=[^>]*\br="'.preg_quote($coordinate, '~').'")[^>]*>)(.*?)(</c>)~s';
                    $xml = preg_replace_callback($pattern, function ($m) use ($value) {
                        if (preg_match('/\bt="(?!n")/', $m[1]) || preg_match('/<f(?:\s|>)/', $m[2]) || ! preg_match('~^\s*<v>[-+]?\d+(?:\.\d+)?(?:[Ee][-+]?\d+)?</v>\s*$~D', $m[2])) {
                            $this->fail('原价格单元格并非普通数字，无法保证原格式。');
                        }

                        return $m[1].preg_replace('~<v>[^<]+</v>~', '<v>'.$value.'</v>', $m[2]).$m[3];
                    }, $xml, -1, $count);
                    if ($count !== 1 || $xml === null) {
                        $this->fail('无法唯一定位原始价格单元格。');
                    }
                }
                if (! $zip->addFromString($path, $xml)) {
                    $this->fail('工作表更新失败。');
                }
            }
        } finally {
            $zip->close();
        }
    }
}
