<?php

namespace App\Modules\Inventory\Application\IndependentRestock;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/** Two-sheet document layout from the 2026-12-07 MorePlus template. No mutable master-data reads. */
final class RestockWorkbook
{
    public function build(array $payload, int $version): Spreadsheet
    {
        $book = new Spreadsheet();
        $book->getDefaultStyle()->getFont()->setName('Arial')->setSize(11);
        $pi = $book->getActiveSheet()->setTitle('PI');
        $pl = $book->createSheet()->setTitle(strtoupper((string) ($payload['warehouse']['country_code'] ?? '')) === 'US' ? 'PL-美国仓' : 'PL');
        $this->layout($pi, 'Proforma Invoice', ['A'=>10,'B'=>19.25,'C'=>19.25,'D'=>42.4,'E'=>11.75,'F'=>11.75,'G'=>11.75,'H'=>19,'I'=>17], ['Item','SKU','代码','Description','QTY','每箱个数','箱数','单个产品包装尺寸','单个产品毛重'], false);
        $this->layout($pl, 'Packing List', ['A'=>13,'B'=>19,'C'=>42,'D'=>10,'E'=>12,'F'=>13,'G'=>13,'H'=>11,'I'=>11,'J'=>11,'K'=>13], ['Carton# 箱号','SKU','Description 品名','Boxes 箱数','Qua 每箱数量','QTY 整体数量','G.W 毛重KG','长CM','宽CM','高CM','体积CBM'], true);
        $this->text($pi, 'A2', 'PI No:');
        $this->text($pi, 'B2', ($payload['reference'] ?? '').'-V'.$version);
        $this->text($pi, 'A3', 'Date:');
        $this->text($pi, 'B3', $payload['document_date'] ?? null);
        $this->text($pl, 'A3', ($payload['reference'] ?? '').'-V'.$version);

        $lines = [];
        foreach ($payload['lines'] ?? [] as $line) $lines[(int) $line['product_id']] = $line;
        $allocated = $boxesBySku = [];
        $plRow = 5;
        $allWeights = $allVolumes = true;
        foreach ($payload['cartons'] ?? [] as $box) {
            $first = $plRow;
            foreach ($box['lines'] as $entry) {
                $id = (int) $entry['product_id'];
                $line = $lines[$id];
                $qty = (int) $entry['qty'];
                $allocated[$id] = ($allocated[$id] ?? 0) + $qty;
                $boxesBySku[$id][(int) $box['carton_no']] = true;
                $this->text($pl, 'B'.$plRow, $line['warehouse_sku'] ?? $line['sku'] ?? null);
                $this->text($pl, 'C'.$plRow, $line['description'] ?? null);
                $pl->setCellValue('E'.$plRow, $qty);
                $pl->setCellValue('F'.$plRow, $qty);
                $plRow++;
            }
            if ($plRow === $first) continue;
            $pl->setCellValue('A'.$first, (int) $box['carton_no']);
            $pl->setCellValue('D'.$first, 1);
            $w = $this->positive($box['weight_kg'] ?? null);
            $dims = array_map(fn ($k) => $this->positive($box[$k] ?? null), ['length_cm','width_cm','height_cm']);
            $this->number($pl, 'G'.$first, $w);
            foreach (['H','I','J'] as $i => $col) $this->number($pl, $col.$first, $dims[$i]);
            if (in_array(null, $dims, true)) $allVolumes = false;
            else $pl->setCellValue('K'.$first, '=H'.$first.'*I'.$first.'*J'.$first.'/1000000');
            if ($w === null) $allWeights = false;
            if ($plRow > $first + 1) {
                foreach (['A','D','G','H','I','J','K'] as $col) $pl->mergeCells($col.$first.':'.$col.($plRow-1));
            }
        }

        $piRow = 5;
        $unassigned = 0;
        $overallocated = false;
        $fallbackSku = false;
        foreach ($lines as $id => $line) {
            $actual = (int) $line['actual_qty'];
            $packed = $allocated[$id] ?? 0;
            $pi->setCellValue('A'.$piRow, $piRow-4);
            $this->text($pi, 'B'.$piRow, $line['sku'] ?? null);
            $this->text($pi, 'C'.$piRow, $line['code'] ?? null);
            $this->text($pi, 'D'.$piRow, $line['description'] ?? null);
            $pi->setCellValue('E'.$piRow, $actual);
            $this->number($pi, 'F'.$piRow, $this->positive($line['units_per_carton'] ?? null));
            if ($packed === $actual && $packed > 0) $pi->setCellValue('G'.$piRow, count($boxesBySku[$id]));
            $this->text($pi, 'H'.$piRow, $line['unit_dimensions_cm'] ?? null);
            $this->number($pi, 'I'.$piRow, $this->positive($line['unit_gross_kg'] ?? null));
            if ($actual > $packed) {
                $unassigned += $actual-$packed;
                $this->text($pl, 'B'.$plRow, $line['warehouse_sku'] ?? $line['sku'] ?? null);
                $this->text($pl, 'C'.$plRow, $line['description'] ?? null);
                $pl->setCellValue('F'.$plRow, $actual-$packed);
                $plRow++;
            }
            if ($packed > $actual) $overallocated = true;
            if (!($line['warehouse_sku_verified'] ?? false)) $fallbackSku = true;
            $piRow++;
        }
        $this->table($pi, 'I', $piRow);
        $this->table($pl, 'K', $plRow);
        $this->text($pi, 'D'.$piRow, 'Total');
        $this->text($pl, 'C'.$plRow, 'Total');
        if ($piRow > 5) $pi->setCellValue('E'.$piRow, '=SUM(E5:E'.($piRow-1).')');
        if ($plRow > 5) {
            if (!empty($payload['cartons'])) $pl->setCellValue('D'.$plRow, '=SUM(D5:D'.($plRow-1).')');
            $pl->setCellValue('F'.$plRow, '=SUM(F5:F'.($plRow-1).')');
            if (!empty($payload['cartons']) && $unassigned === 0 && $allWeights) $pl->setCellValue('G'.$plRow, '=SUM(G5:G'.($plRow-1).')');
            if (!empty($payload['cartons']) && $unassigned === 0 && $allVolumes) $pl->setCellValue('K'.$plRow, '=SUM(K5:K'.($plRow-1).')');
        }
        if (!empty($payload['cartons'])) $pi->setCellValue('G'.$piRow, "='".$pl->getTitle()."'!D".$plRow);
        $pi->getStyle('I5:I'.$piRow)->getNumberFormat()->setFormatCode('0.000');
        $pl->getStyle('G5:G'.$plRow)->getNumberFormat()->setFormatCode('0.000');
        $pl->getStyle('K5:K'.$plRow)->getNumberFormat()->setFormatCode('0.0000');
        $this->text($pi, 'A'.($piRow+2), '收件地址');
        $pi->mergeCells('B'.($piRow+2).':I'.($piRow+2));
        $this->text($pi, 'B'.($piRow+2), implode(', ', array_filter([$payload['warehouse']['name'] ?? null,$payload['warehouse']['address'] ?? null])) ?: null);
        $pi->getStyle('B'.($piRow+2))->getAlignment()->setWrapText(true);
        $pi->getRowDimension($piRow+2)->setRowHeight(32);
        $pi->mergeCells('A'.($piRow+4).':I'.($piRow+4));
        $this->text($pi, 'A'.($piRow+4), 'Thank you for your business!');
        $notes = ['V'.$version.($version === 1 ? ' 初始备货需求版' : ' 最终工厂校对版'), '拼箱按真实箱号计一次；PI各SKU箱数不可直接相加。'];
        if ($unassigned > 0) $notes[] = '待补装箱数量 '.$unassigned.'；空箱号不代表零箱。';
        if ($overallocated) $notes[] = '装箱数量超出需求，请人工核对。';
        if ($fallbackSku) $notes[] = '缺少已验证仓库SKU映射的产品暂使用ERP SKU，请人工核实。';
        $pl->mergeCells('A'.($plRow+2).':K'.($plRow+2));
        $this->text($pl, 'A'.($plRow+2), implode(' ', $notes));
        $pl->getStyle('A'.($plRow+2))->getAlignment()->setWrapText(true);
        $pl->getRowDimension($plRow+2)->setRowHeight(42);
        $book->setActiveSheetIndex(0);
        return $book;
    }

    public function output(array $payload, int $version): void
    {
        $book = $this->build($payload, $version);
        try {
            (new Xlsx($book))->save('php://output');
        } finally {
            $book->disconnectWorksheets();
        }
    }

    private function layout(Worksheet $sheet, string $title, array $widths, array $headers, bool $twoRows): void
    {
        $last = array_key_last($widths);
        $sheet->mergeCells('A1:'.$last.($twoRows ? '2' : '1'));
        $this->text($sheet, 'A1', $title);
        $sheet->getStyle('A1')->getFont()->setSize(20)->setBold(true);
        $sheet->getStyle('A1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER);
        $sheet->getRowDimension(1)->setRowHeight(28);
        foreach ($widths as $column => $width) $sheet->getColumnDimension($column)->setWidth($width);
        $sheet->fromArray($headers, null, 'A4');
        $sheet->getRowDimension(4)->setRowHeight(32);
        $sheet->freezePane('A5');
        $sheet->getPageSetup()->setFitToWidth(1)->setFitToHeight(0);
        $sheet->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd(1, 4);
    }

    private function table(Worksheet $sheet, string $last, int $totalRow): void
    {
        $sheet->getStyle('A4:'.$last.$totalRow)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
        $sheet->getStyle('A4:'.$last.$totalRow)->getAlignment()->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);
        $sheet->getStyle('A4:'.$last.'4')->getFont()->setBold(true);
        $sheet->getStyle('A'.$totalRow.':'.$last.$totalRow)->getFont()->setBold(true);
        for ($row=5; $row<$totalRow; $row++) $sheet->getRowDimension($row)->setRowHeight(32);
    }

    private function text(Worksheet $sheet, string $cell, mixed $value): void
    {
        if ($value !== null && $value !== '') $sheet->setCellValueExplicit($cell, (string) $value, DataType::TYPE_STRING);
    }

    private function number(Worksheet $sheet, string $cell, ?float $value): void
    {
        if ($value !== null) $sheet->setCellValue($cell, $value);
    }

    private function positive(mixed $value): ?float
    {
        return is_numeric($value) && (float) $value > 0 ? (float) $value : null;
    }
}
