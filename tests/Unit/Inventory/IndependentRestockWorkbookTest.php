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
        self::assertEquals(1,$pl->getCell('D10')->getCalculatedValue());
        self::assertEquals(14,$pl->getCell('E10')->getCalculatedValue());
        self::assertEquals(21,$pl->getCell('F10')->getCalculatedValue());
        self::assertEquals(12.5,$pl->getCell('G5')->getValue());
        self::assertNull($pl->getCell('G6')->getValue());
        self::assertEqualsWithDelta(0.06,$pl->getCell('K5')->getCalculatedValue(),0.00001);
        self::assertNull($pl->getCell('A9')->getValue());
        self::assertNull($pl->getCell('E9')->getValue());
        self::assertSame(7,$pl->getCell('F9')->getValue());
        self::assertSame(DataType::TYPE_STRING,$pl->getCell('B9')->getDataType());
        self::assertSame('=FORMULA',$pl->getCell('B9')->getValue());
        self::assertSame(['A','B','C','D'],array_column($pl->rangeToArray('B5:B8'),0));
        self::assertSame([3,4,5,2],array_map('intval',array_column($pl->rangeToArray('E5:E8'),0)));
        self::assertEquals(14,$pl->getCell('F5')->getCalculatedValue());
        foreach(['A','D','F','G','H','I','J','K'] as $col) self::assertArrayHasKey($col.'5:'.$col.'8',$pl->getMergeCells());
        self::assertNull($pl->getCell('G10')->getValue());
        $book->disconnectWorksheets();
    }

    public function test_canada_template_expands_21_sku_rows_without_repeating_carton_totals(): void
    {
        $groups=[
            [['SF036C'=>6],11.7,40.4,31.5,39.7],
            [['SF036C'=>6],11.7,40.4,31.5,39.7],
            [['SF036C'=>6],11.7,40.4,31.5,39.7],
            [['VA617A-GREEN'=>12,'TL278B'=>10,'TL278A'=>6],17.7,52.5,49,33.2],
            [['M2'=>5,'VX219A'=>2,'TW05C'=>2,'VA400A'=>2,'VP757A'=>3],14.8,54.5,41.6,36.4],
            [['VA617A'=>16,'VX723A'=>2,'VX607A'=>3],14.9,52.5,49,33.2],
            [['VA617A-PINK'=>15,'BY489A'=>100,'CL279B'=>2],17,52.5,49,33.2],
            [['MW520A'=>3],18.3,61,27,34],
            [['MW820A'=>1],9.5,36.5,30.3,22.2],
            [['MW820A'=>1],9.5,36.5,30.3,22.2],
            [['MW820A'=>1],9.5,36.5,30.3,22.2],
        ];
        $totals=[]; foreach($groups as [$items]) foreach($items as $sku=>$qty)$totals[$sku]=($totals[$sku]??0)+$qty;
        $lines=[];$ids=[];foreach($totals as $sku=>$qty){$id=count($lines)+1;$ids[$sku]=$id;$lines[]=$this->line($id,$sku,$qty,null);}
        $boxes=[];$volume=0;foreach($groups as $i=>[$items,$weight,$l,$w,$h]){
            $boxes[]=['carton_no'=>$i+1,'weight_kg'=>$weight,'length_cm'=>$l,'width_cm'=>$w,'height_cm'=>$h,
                'lines'=>array_map(fn($sku,$qty)=>['product_id'=>$ids[$sku],'qty'=>$qty],array_keys($items),array_values($items))];
            $volume+=$l*$w*$h/1000000;
        }
        $book=$this->roundTrip(['reference'=>'CA-TEMPLATE','warehouse'=>['name'=>'CA','country_code'=>'CA','address'=>"2301 Royal Windsor Dr #6\nTT / 647 9966387\nMississauga, ON, L5J1K5\nCA"],'lines'=>$lines,'cartons'=>$boxes],2);
        $pl=$book->getSheetByName('PL-加拿大仓');$pi=$book->getSheetByName('PI');
        self::assertSame('Total',$pl->getCell('C26')->getValue());
        self::assertEquals(11,$pl->getCell('D26')->getCalculatedValue());
        self::assertEquals(204,$pl->getCell('E26')->getCalculatedValue());
        self::assertEquals(204,$pl->getCell('F26')->getCalculatedValue());
        self::assertEqualsWithDelta(146.3,$pl->getCell('G26')->getCalculatedValue(),0.00001);
        self::assertEqualsWithDelta($volume,$pl->getCell('K26')->getCalculatedValue(),0.00001);
        foreach([[8,10],[11,15],[16,18],[19,21]] as [$a,$b])foreach(['A','D','F','G','H','I','J','K'] as $c)self::assertArrayHasKey($c.$a.':'.$c.$b,$pl->getMergeCells());
        self::assertSame('TL278A',$pl->getCell('B10')->getValue());
        self::assertSame(6,$pl->getCell('E10')->getValue());
        self::assertEquals(28,$pl->getCell('F8')->getCalculatedValue());
        self::assertEquals(204,$pi->getCell('E22')->getCalculatedValue());
        self::assertEquals(11,$pi->getCell('G22')->getCalculatedValue());
        self::assertStringContainsString('L5J1K5',$pi->getCell('B24')->getValue());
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
