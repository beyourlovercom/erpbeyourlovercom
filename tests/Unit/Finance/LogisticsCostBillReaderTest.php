<?php
namespace Tests\Unit\Finance;

use App\Modules\Finance\Application\LogisticsCostBillReader;
use PHPUnit\Framework\TestCase;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

final class LogisticsCostBillReaderTest extends TestCase
{
    public function test_multiple_sheets_with_shifted_headers_and_totals():void
    {
        $book=new Spreadsheet;
        $first=$book->getActiveSheet();$first->setTitle('万宇运通');
        $first->fromArray([['月结账单'],['发货日期','国家','订单号','部门','出货数量','货代名称','追踪单号','金额'],[46328,'US','C1-007','B站007',2,'速达','4PXTEST01',100],[46325,'US','KOL1-007','B站007',1,'速达','WYTEST01',50],[null,null,null,null,null,null,null,150]]);
        $second=$book->createSheet()->setTitle('京东');
        $second->fromArray([['运单号','揽收时间','费用类型','结算金额','部门'],['JD01','2026-11-17','快递运费',11.2,'007'],['JD01','2026-11-17','包装费',2,'007'],[null,null,null,13.2]]);
        $third=$book->createSheet()->setTitle('东翔');
        $third->fromArray([['发货日期','FBA号','部门','追踪单号','总价','走货渠道','备注'],[46325,'US-SM','B站007',"SHIP01\nSHIP02",707.2,'以星海卡','拦截及贴标'],[null,null,null,null,707.2]]);
        $p=tempnam(sys_get_temp_dir(),'lc-xlsx-');
        try {
            (new Xlsx($book))->save($p);
            $result=(new LogisticsCostBillReader)->read($p);
            self::assertCount(3,$result['sheets']);self::assertCount(5,$result['rows']);self::assertSame([],$result['issues']);
            self::assertSame(87040,array_sum(array_column($result['rows'],'amount_fen')));
            self::assertSame('4PX',$result['rows'][0]['channel']);self::assertSame('WY',$result['rows'][1]['channel']);
            self::assertSame('other',$result['rows'][4]['kind']);
            self::assertNotSame($result['rows'][2]['fee_type'],$result['rows'][3]['fee_type']);
        } finally {unlink($p);$book->disconnectWorksheets();}
    }

    public function test_non007_is_explicit_and_total_mismatch_is_not_silently_accepted():void
    {
        $r=(new LogisticsCostBillReader)->parseSheet('旭达',[1=>['A'=>'发货日期','B'=>'追踪单号','C'=>'部门','D'=>'金额','E'=>'订单号'],2=>['A'=>46325,'B'=>'TEST01','C'=>'B站日本','D'=>38,'E'=>'C1'],3=>['D'=>40]]);
        self::assertFalse($r['rows'][0]['in_scope']);
        self::assertSame('TOTAL_MISMATCH',$r['issues'][0]['code']);
    }
    public function test_missing_tracking_and_fractional_cent_are_preserved():void
    {
        $r=(new LogisticsCostBillReader)->parseSheet('跨越',[
            1=>['A'=>'寄件日期','B'=>'单 号','C'=>'部门','D'=>'应付金额（元）','E'=>'订单号'],
            2=>['A'=>'2026-10-09','B'=>'X1','C'=>'007','D'=>'96.836'],
            3=>['A'=>'2026-10-10','C'=>'007','D'=>'51.431','E'=>'C1'],
            4=>['D'=>'148.267'],
        ]);
        self::assertCount(2,$r['rows']);self::assertSame(14827,$r['summary']['total_fen']);
        self::assertSame([],$r['issues']);self::assertSame('MISSING_IDENTITY',$r['warnings'][0]['code']);
        self::assertFalse($r['rows'][1]['identity_verified']);
        self::assertSame(14827,array_sum(array_column($r['rows'],'amount_fen')));
    }
    public function test_legacy_alias_and_exact_sheet_copy():void
    {
        $book=new Spreadsheet;
        foreach(['南美小包','纬狮'] as $i=>$name){
            $sh=$i?$book->createSheet():$book->getActiveSheet();$sh->setTitle($name);
            $sh->fromArray([['下单时间','运单编号','业务单号','部门','应付金额','订单号','货代名称'],['2026-06-05','WYTEST01',null,'B站-007',100,'C1-007','纬狮']]);
        }
        // Use the canonical tracking alias only, not a second ambiguous identity column.
        foreach($book->getWorksheetIterator() as $sh)$sh->setCellValue('C1','备注');
        $p=tempnam(sys_get_temp_dir(),'lc-copy-');
        try{(new Xlsx($book))->save($p);$r=(new LogisticsCostBillReader)->read($p);self::assertCount(1,$r['rows']);self::assertSame(10000,$r['rows'][0]['amount_fen']);self::assertTrue($r['rows'][0]['in_scope']);self::assertSame('EXACT_DUPLICATE_SHEET',$r['warnings'][0]['code']);}
        finally{unlink($p);$book->disconnectWorksheets();}
    }
}
