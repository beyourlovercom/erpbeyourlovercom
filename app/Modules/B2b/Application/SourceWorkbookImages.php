<?php

namespace App\Modules\B2b\Application;

use DOMDocument;
use DOMXPath;
use GdImage;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\OLERead;
use PhpOffice\PhpSpreadsheet\Worksheet\MemoryDrawing;
use ZipArchive;

final class SourceWorkbookImages
{
    private function xpath(ZipArchive $zip, string $name): ?DOMXPath
    {
        $stat = $zip->statName($name, ZipArchive::FL_NOCASE);
        if (! $stat || $stat['size'] > 2 * 1024 * 1024) {
            return null;
        }
        $xml = $zip->getFromName($stat['name']);
        $doc = new DOMDocument;
        if (! $xml || stripos($xml, '<!DOCTYPE') !== false || ! $doc->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return null;
        }

        return new DOMXPath($doc);
    }

    private function wpsMap(ZipArchive $zip): array
    {
        $rels = $this->xpath($zip, 'xl/_rels/cellimages.xml.rels');
        $pics = $this->xpath($zip, 'xl/cellimages.xml');
        if (! $rels || ! $pics) {
            return [];
        }
        $targets = [];
        foreach ($rels->query('//*[local-name()="Relationship"]') as $rel) {
            $path = $rel->getAttribute('Target');
            if ($rel->getAttribute('TargetMode') === 'External' || ! preg_match('~^media/[A-Za-z0-9_.-]+\.(?:png|jpe?g|webp)$~iD', $path) || str_contains($path, '..')) {
                continue;
            }
            $targets[$rel->getAttribute('Id')] = 'xl/'.$path;
        }
        $map = [];
        foreach ($pics->query('//*[local-name()="pic"]') as $pic) {
            $id = $pics->query('.//*[local-name()="cNvPr"]', $pic)->item(0)?->getAttribute('name');
            $ref = $pics->query('.//*[local-name()="blip"]', $pic)->item(0)?->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'embed');
            if ($id && isset($targets[$ref])) {
                $map[$id] = $targets[$ref];
            }
        }

        return $map;
    }

    private function fromZip(ZipArchive $zip, string $path): ?GdImage
    {
        $stat = $zip->statName($path);
        if (! $stat || $stat['size'] > 12 * 1024 * 1024) {
            return null;
        }
        $data = $zip->getFromName($path);
        if (! $data) {
            return null;
        }
        $info = @getimagesizefromstring($data);
        if (! $info || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true) || $info[0] * $info[1] > 12000000) {
            return null;
        }

        return @imagecreatefromstring($data) ?: null;
    }

    /** Return private, re-encoded thumbnail metadata indexed by exact sheet and source row. */
    public function extract(string $source, string $extension, string $prefix, array $rows): array
    {
        $wanted = [];
        foreach ($rows as $row) {
            $wanted[$row['source_sheet']][$row['source_row']] = true;
        }
        $zip = new ZipArchive;
        $temp = null;
        $workbook = null;
        $result = [];
        $count = 0;
        try {
            if ($extension === 'xls') {
                $ole = new OLERead;
                $ole->read($source);
                // PhpSpreadsheet's OLE reader exposes the stream by index, not custom WPS stream name.
                $props = (new \ReflectionProperty($ole, 'props'))->getValue($ole);
                foreach ($props as $index => $prop) {
                    if ($prop['name'] !== 'ETCellImageData' || $prop['size'] > 40 * 1024 * 1024) {
                        continue;
                    }
                    $temp = tempnam(sys_get_temp_dir(), 'b2b-wps-');
                    if ($temp === false) {
                        throw new \RuntimeException('Private temporary file unavailable');
                    }
                    file_put_contents($temp, substr($ole->getStream($index), 0, $prop['size']));
                    break;
                }
                unset($ole,$props);
            }
            $zipOpen = $zip->open($extension === 'xlsx' ? $source : ($temp ?? '/nonexistent-b2b-image-stream')) === true;
            $map = $zipOpen ? $this->wpsMap($zip) : [];
            $reader = IOFactory::createReader($extension === 'xls' ? 'Xls' : 'Xlsx');
            $reader->setAllowExternalImages(false);
            $workbook = $reader->load($source);
            $save = function (string $sheet, int $row, string $cell, ?GdImage $image) use (&$result, &$count, $prefix): void {
                if (! $image || $count >= 300 || count($result[$sheet][$row] ?? []) >= 8) {
                    return;
                }
                $w = imagesx($image);
                $h = imagesy($image);
                if (! $w || ! $h || $w * $h > 12000000) {
                    return;
                }
                $scale = min(1, 320 / max($w, $h));
                $nw = max(1, (int) round($w * $scale));
                $nh = max(1, (int) round($h * $scale));
                $thumb = imagecreatetruecolor($nw, $nh);
                imagefill($thumb, 0, 0, imagecolorallocate($thumb, 255, 255, 255));
                imagecopyresampled($thumb, $image, 0, 0, 0, 0, $nw, $nh, $w, $h);
                ob_start();
                imagejpeg($thumb, null, 83);
                $bytes = ob_get_clean();
                $id = (string) ++$count;
                if (! Storage::disk('local')->put($prefix.'/'.$id.'.jpg', $bytes)) {
                    throw new \RuntimeException('Thumbnail storage failed');
                }
                $result[$sheet][$row][] = ['id' => $id, 'cell' => $cell];
            };
            foreach ($workbook->getWorksheetIterator() as $sheet) {
                $name = $sheet->getTitle();
                foreach ($sheet->getDrawingCollection() as $d) {
                    $cell = $d->getCoordinates();
                    if (! preg_match('/^([CD])([1-9][0-9]*)$/D', $cell, $m) || ! isset($wanted[$name][(int) $m[2]])) {
                        continue;
                    }
                    $image = null;
                    if ($d instanceof MemoryDrawing) {
                        $image = $d->getImageResource();
                    } elseif ($zipOpen && $extension === 'xlsx' && str_starts_with($d->getPath(), 'zip://') && preg_match('~#(xl/media/[A-Za-z0-9_.-]+)$~D', $d->getPath(), $match)) {
                        $image = $this->fromZip($zip, $match[1]);
                    }
                    $save($name, (int) $m[2], $cell, $image);
                }
                if ($zipOpen) {
                    foreach (array_keys($wanted[$name] ?? []) as $row) {
                        foreach (['C', 'D'] as $col) {
                            $cell = $col.$row;
                            if (! $sheet->cellExists($cell)) {
                                continue;
                            }
                            $formula = $sheet->getCell($cell)->getValue();
                            if (is_string($formula) && preg_match('/^=(?:_xlfn\.)?DISPIMG\("(ID_[A-Za-z0-9]+)",\s*1\)$/D', $formula, $m) && isset($map[$m[1]])) {
                                $save($name, $row, $cell, $this->fromZip($zip, $map[$m[1]]));
                            }
                        }
                    }
                }
            }

            return $result;
        } finally {
            if ($workbook) {
                $workbook->disconnectWorksheets();
            }
            if (isset($zipOpen) && $zipOpen) {
                $zip->close();
            }
            if ($temp) {
                @unlink($temp);
            }
        }
    }
}
