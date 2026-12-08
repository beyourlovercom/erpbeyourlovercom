<?php

namespace Tests\Unit\Inventory;

use App\Modules\Inventory\Application\IndependentRestock\Packing;
use App\Modules\Inventory\Application\IndependentRestock\RestockWorkbook;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\TestCase;

final class IndependentRestockWorkbookTest extends TestCase
{
    private function roundTrip(array $payload, int $version): \PhpOffice\PhpSpreadsheet\Spreadsheet
    {
        $path = tempnam(sys_get_temp_dir(), 'restock-test-');
        $book = (new RestockWorkbook())->build($payload, $version);
        try {
            (new Xlsx($book))->save($path);
            return IOFactory::load($path);
        } finally {
            $book->disconnectWorksheets();
            unlink($path);
        }
    }

    private function line(int $id, string $sku, int $qty, ?int $pack, string $rounding='exact'): array
    {
        return ['product_id'=>$id,'sku'=>$sku,'warehouse_sku'=>$sku,'requested_qty'=>$qty,'units_per_carton'=>$pack,'rounding'=>$rounding,
            'actual_qty'=>Packing::actual($qty,$pack,$rounding),'description'=>'Fixture '.$sku];
    }

    public function test_latest_template_columns_and_full_carton_totals_round_trip(): void
    {
        $lines=[$this->line(1,'MF414A',200,12,'up'),$this->line(2,'VA617A-Pink',100,24,'up'),$this->line(3,'VA617A-Green',150,24,'down')];
        $lines[0]['warehouse_sku']='MF414';
        $lines[0]['code']='1MF414A5C0160';
        $payload=['reference'=>'RTEST','document_date'=>'2026-12-08','warehouse'=>['country_code'=>'US'],'lines'=>$lines,'cartons'=>Packing::generate($lines)];
        $book=$this->roundTrip($payload,1);
        $pi=$book->getSheetByName('PI'); $pl=$book->getSheetByName('PL-美国仓');
        self::assertSame(['PI','PL-美国仓'],$book->getSheetNames());
        self::assertSame(['Item','SKU','代码','Description','QTY','每箱个数','箱数','单个产品包装尺寸','单个产品毛重'],$pi->rangeToArray('A4:I4')[0]);
        self::assertSame(['Carton# 箱号','SKU','Description 品名','Boxes 箱数','Qua 每箱数量','QTY 整体数量','G.W 毛重KG','长CM','宽CM','高CM','体积CBM'],$pl->rangeToArray('A4:K4')[0]);
        self::assertSame(204,$pi->getCell('E5')->getValue());
        self::assertSame(120,$pi->getCell('E6')->getValue());
        self::assertSame(144,$pi->getCell('E7')->getValue());
        self::assertSame('=SUM(E5:E7)',$pi->getCell('E8')->getValue());
        self::assertEquals(468,$pi->getCell('E8')->getCalculatedValue());
        self::assertEquals(28,$pi->getCell('G8')->getCalculatedValue());
        self::assertEquals(28,$pl->getCell('D33')->getCalculatedValue());
        self::assertEquals(468,$pl->getCell('F33')->getCalculatedValue());
        self::assertSame('MF414',$pl->getCell('B5')->getValue());
        self::assertNull($pi->getCell('C6')->getValue());
        self::assertNull($pi->getCell('I5')->getValue());
        self::assertNull($pl->getCell('G5')->getValue());
        self::assertNull($pl->getCell('K5')->getValue());
        $book->disconnectWorksheets();
    }

    public function test_four_sku_mixed_box_counted_once_and_missing_packing_keeps_quantity(): void
    {
        $lines=[$this->line(1,'A',3,null),$this->line(2,'B',4,null),$this->line(3,'C',5,null),$this->line(4,'D',2,null),$this->line(5,'=FORMULA',7,null)];
        $payload=['reference'=>'RTEST-MIX','warehouse'=>['country_code'=>'US'],'lines'=>$lines,'cartons'=>[['carton_no'=>1,'weight_kg'=>12.5,'length_cm'=>50,'width_cm'=>40,'height_cm'=>30,'lines'=>[['product_id'=>1,'qty'=>3],['product_id'=>2,'qty'=>4],['product_id'=>3,'qty'=>5],['product_id'=>4,'qty'=>2]]]]];
        $book=$this->roundTrip($payload,2);$pi=$book->getSheetByName('PI');$pl=$book->getSheetByName('PL-美国仓');
        self::assertEquals(21,$pi->getCell('E10')->getCalculatedValue());
        self::assertEquals(1,$pi->getCell('G10')->getCalculatedValue());
        self::assertEquals(1,$pl->getCell('D7')->getCalculatedValue());
        self::assertEquals(21,$pl->getCell('F7')->getCalculatedValue());
        self::assertSame(12.5,$pl->getCell('G5')->getValue());
        self::assertNull($pl->getCell('G6')->getValue());
        self::assertEqualsWithDelta(0.06,$pl->getCell('K5')->getCalculatedValue(),0.00001);
        self::assertNull($pl->getCell('A6')->getValue());
        self::assertNull($pl->getCell('E6')->getValue());
        self::assertSame(7,$pl->getCell('F6')->getValue());
        self::assertSame(DataType::TYPE_STRING,$pl->getCell('B6')->getDataType());
        self::assertSame('=FORMULA',$pl->getCell('B6')->getValue());
        self::assertSame('A × 3；B × 4；C × 5；D × 2',$pl->getCell('B5')->getValue());
        self::assertSame(14,$pl->getCell('F5')->getValue());
        self::assertArrayNotHasKey('A5:A8',$pl->getMergeCells());
        self::assertNull($pl->getCell('G7')->getValue());
        $book->disconnectWorksheets();
    }

    public function test_more_than_18_skus_and_unknown_cartons_do_not_block(): void
    {
        $lines=[];
        for($i=1;$i<=25;$i++)$lines[]=$this->line($i,'SKU-'.$i,1,null);
        $book=$this->roundTrip(['reference'=>'RTEST-LONG','lines'=>$lines,'cartons'=>[]],1);
        self::assertEquals(25,$book->getSheetByName('PI')->getCell('E30')->getCalculatedValue());
        self::assertNull($book->getSheetByName('PI')->getCell('G30')->getValue());
        self::assertEquals(25,$book->getSheetByName('PL')->getCell('F30')->getCalculatedValue());
        self::assertNull($book->getSheetByName('PL')->getCell('D30')->getValue());
        $book->disconnectWorksheets();
    }
}
