<?php
namespace Tests\Feature;

use Tests\TestCase;
use App\Modules\Inventory\Application\WarehouseCost\DomesticB007BillFileReader;
use App\Modules\Inventory\Application\WarehouseCost\TianyunDeBillFileReader;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use InvalidArgumentException;

final class InventoryNewWarehouseBillProvidersTest extends TestCase
{
    private function workbook(array $sheets): string
    {
        $book=new Spreadsheet();
        $book->removeSheetByIndex(0);
        foreach($sheets as $name=>$cells){
            $s=$book->createSheet();$s->setTitle($name);
            foreach($cells as $address=>$value)$s->setCellValue($address,$value);
        }
        $path=tempnam(sys_get_temp_dir(),'bill-').'.xlsx';
        (new Xlsx($book))->save($path);$book->disconnectWorksheets();
        return $path;
    }
    public function test_domestic_scope_zero_and_ambiguous_tracking():void
    {
        $header=['A1'=>'9月份账单','A2'=>'发货日期','C2'=>'订单号','E2'=>'部门','G2'=>'出货数量','H2'=>'货代名称','I2'=>'走货渠道','J2'=>'单据编号','K2'=>'追踪单号','L2'=>'计费重','M2'=>'金额'];
        $make=fn($carrier,$fee,$tracking)=>$header+['A3'=>'2026-09-05','C3'=>'C123-007','E3'=>'B站007','G3'=>2,'H3'=>$carrier,'I3'=>'小包','J3'=>'DOC-'.$carrier,'K3'=>$tracking,'L3'=>1.2,'M3'=>$fee,'M4'=>$fee];
        $path=$this->workbook(['万宇运通'=>$make('速达',12.34,'TRACK12345'),'纬狮'=>$make('纬狮',0,"TRACK1\nTRACK2"),'跨越'=>['A1'=>'纳入月份：2026-09','M3'=>999]]);
        try{
            $data=(new DomesticB007BillFileReader())->read($path);
            $this->assertSame('12.3400',$data['totals']['total']);
            $this->assertSame('CNY',$data['invoice']['currency']);
            $this->assertSame(2,$data['counts']['shipping']);
            $this->assertSame('0.0000',$data['rows'][1]['charge_amount']);
            $this->assertNull($data['rows'][1]['tracking_number']);
            $this->assertSame("TRACK1\nTRACK2",$data['rows'][1]['raw_data']['raw_tracking']);
        }finally{unlink($path);}
    }
    public function test_germany_scope_and_charge_categories():void
    {
        $headers=['A1'=>'组别','B1'=>'参考单号','C1'=>'费用单据号','D1'=>'OMS单据号','E1'=>'物流跟踪号','F1'=>'币种','G1'=>'基础运费','H1'=>'燃油附加费','I1'=>'出仓处理费','J1'=>'额外附加费','K1'=>'总金额','L1'=>'总产品数','M1'=>'仓库','N1'=>'退件费'];
        $row=fn($n,$group,$tx,$fee)=>['A'.$n=>$group,'B'.$n=>'C123-007','C'.$n=>$tx,'D'.$n=>'OMS123','E'.$n=>'TRACK12345','F'.$n=>'EUR','G'.$n=>$fee,'H'.$n=>1,'I'.$n=>2,'J'.$n=>3,'K'.$n=>$fee+6,'L'.$n=>1,'M'.$n=>'德国仓(Hannover)','N'.$n=>0];
        $path=$this->workbook([
            '汇总登记表'=>['A2'=>'20260901~0930'],
            '费用合计'=>['A2'=>'出库费','B2'=>16,'C2'=>'B站007','A3'=>'仓储费','B3'=>4,'C3'=>'B站007','A4'=>'到账差额','B4'=>1,'C4'=>'B站007'],
            '出库费用'=>$headers+$row(2,'B站007','TR#20260901001001',10)+$row(3,'其他组','TR#20260901001002',100)+['K4'=>122],
            '产品库存仓租明细'=>['A1'=>'Transaction No./费用单据号','B1'=>'Client/客户','C1'=>'Warehouse/仓库','O1'=>'Charge Date/计费时间','Z1'=>'Storage fee/仓租金额','AA1'=>'Currency/币种','A2'=>'TR#20260831001001','B2'=>'HECGJ(9109021)','C2'=>'德国仓(Hannover)','H2'=>'EUR','J2'=>'SKU1','N2'=>'2026-08-31','O2'=>'2026-09-01','Z2'=>4,'AA2'=>'EUR','AB2'=>'B站007'],
        ]);
        try{
            $data=(new TianyunDeBillFileReader())->read($path);
            $this->assertSame('21.0000',$data['totals']['total']);
            $this->assertSame('11.0000',$data['totals']['shipping']);
            $this->assertSame('4.0000',$data['totals']['other_invoice']);
            $this->assertSame(4,$data['counts']['total']);
            $this->assertSame('2026-09-01',$data['rows'][3]['charged_on']);
        }finally{unlink($path);}
    }
}
