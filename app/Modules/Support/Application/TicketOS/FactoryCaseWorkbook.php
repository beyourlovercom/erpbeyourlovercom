<?php

namespace App\Modules\Support\Application\TicketOS;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;

final class FactoryCaseWorkbook
{
    public function build(string $date, string $platform, string $number, string $product, string $sku, int $quantity, string $details): Spreadsheet
    {
        $book = new Spreadsheet();
        $book->getDefaultStyle()->getFont()->setName('Microsoft YaHei')->setSize(10);
        $sheet = $book->getActiveSheet()->setTitle(substr($date,0,4).'年');
        $sheet->fromArray(['日期','平台','订单号','购买产品','SKU','补货数量','问题明细','处理方式','寄回单号','处理进度','处理结果']);
        foreach (['A'=>$date,'B'=>$platform,'C'=>$number,'D'=>$product,'E'=>$sku,'G'=>$details,'H'=>'工厂补货'] as $column=>$value) {
            $sheet->setCellValueExplicit($column.'2',$value,DataType::TYPE_STRING);
        }
        $sheet->setCellValueExplicit('F2',$quantity,DataType::TYPE_NUMERIC);
        $sheet->getStyle('A1:K2')->applyFromArray([
            'alignment'=>['horizontal'=>Alignment::HORIZONTAL_CENTER,'vertical'=>Alignment::VERTICAL_CENTER,'wrapText'=>true],
            'borders'=>['allBorders'=>['borderStyle'=>Border::BORDER_THIN]],
        ]);
        $sheet->getStyle('A1:K1')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('FBE5D6');
        $sheet->getRowDimension(1)->setRowHeight(30.75);
        foreach (['A'=>14,'B'=>16,'C'=>26,'D'=>28,'E'=>18,'F'=>12,'G'=>50,'H'=>16,'I'=>22,'J'=>16,'K'=>24] as $column=>$width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }
        $sheet->setAutoFilter('A1:K2');
        return $book;
    }
}
