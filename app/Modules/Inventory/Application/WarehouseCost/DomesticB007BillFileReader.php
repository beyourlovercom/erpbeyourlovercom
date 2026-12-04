<?php

namespace App\Modules\Inventory\Application\WarehouseCost;

use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use ZipArchive;

/**
 * B站007 monthly small-parcel worksheets only. Domestic express and overseas
 * replenishment sheets are NOT customer direct-delivery expenses.
 */
final class DomesticB007BillFileReader
{
    public const PARSER_VERSION='domestic-b007-bill-v1';
    private const SHEETS=['万宇运通'=>'速达','纬狮'=>'纬狮','唐歌'=>'唐歌','易境通'=>'佰事达','佰事达通'=>'佰事达'];

    public function read(string $path):array
    {
        if(!is_file($path)||strtolower(pathinfo($path,PATHINFO_EXTENSION))!=='xlsx'||filesize($path)>16*1024*1024)throw new InvalidArgumentException('国内账单必须为不超过16MB的 XLSX。');
        $zip=new ZipArchive;
        if($zip->open($path)!==true)throw new InvalidArgumentException('国内账单 XLSX 无效。');
        try{
            $bytes=0;if($zip->numFiles>240)throw new InvalidArgumentException('国内账单文件结构超限。');
            for($i=0;$i<$zip->numFiles;$i++){
                $e=$zip->statIndex($i);$n=str_replace(chr(92),'/',(string)$e['name']);$bytes+=(int)$e['size'];
                if(str_starts_with($n,'/')||in_array('..',explode('/',$n),true)||$bytes>64*1024*1024)throw new InvalidArgumentException('国内账单文件结构超限。');
            }
        }finally{$zip->close();}
        $reader=new Xlsx;$reader->setReadDataOnly(true)->setReadEmptyCells(false)->setIgnoreRowsWithNoCells(true);
        $names=$reader->listWorksheetNames($path);
        $small=array_values(array_intersect(array_keys(self::SHEETS),$names));
        if(!in_array('跨越',$names,true)||!in_array('万宇运通',$small,true)||!in_array('纬狮',$small,true)
            ||(in_array('易境通',$small,true)&&in_array('佰事达通',$small,true)))throw new InvalidArgumentException('国内小包账单工作表格式未识别。');
        $reader->setLoadSheetsOnly([...$small,'跨越']);
        $book=$reader->load($path);
        try{
            $stamp=$this->value($book->getSheetByName('跨越'),'A1');
            if(!preg_match('/纳入月份[：:]\s*(\d{4})-(0[1-9]|1[0-2])/u',$stamp,$m))throw new InvalidArgumentException('国内账单结算月份缺少明确来源。');
            $month=$m[1].'-'.$m[2];$rows=[];$total='0.0000';$summary=[];
            foreach($small as $name){
                $sheet=$book->getSheetByName($name);
                $header=['A'=>'发货日期','C'=>'订单号','E'=>'部门','G'=>'出货数量','H'=>'货代名称','I'=>'走货渠道','J'=>'单据编号','K'=>'追踪单号','L'=>'计费重','M'=>'金额'];
                foreach($header as $col=>$expected)if(preg_replace('/\s+/u','',$this->value($sheet,$col.'2'))!==$expected)throw new InvalidArgumentException('国内小包账单表头变化：'.$name.' '.$col);
                if(!preg_match('/^0?'.(int)$m[2].'月份/u',$this->value($sheet,'A1')))throw new InvalidArgumentException('国内小包工作表结算月份不一致：'.$name);
                $last=$sheet->getHighestDataRow();if($last>50000)throw new InvalidArgumentException('国内小包账单有效数据行超限。');
                $subtotal='0.0000';$footer=null;
                for($i=3;$i<=$last;$i++){
                    $ref=$this->value($sheet,'C'.$i);$amount=$this->value($sheet,'M'.$i);
                    if($ref===''){
                        if($amount==='')continue;
                        if($this->value($sheet,'A'.$i)!==''||$this->value($sheet,'E'.$i)!==''||$footer!==null)throw new InvalidArgumentException('国内小包账单缺订单号或存在重复汇总：'.$name.' #'.$i);
                        $footer=$this->money($amount);continue;
                    }
                    if($footer!==null||$amount===''||$this->value($sheet,'E'.$i)!=='B站007'||$this->value($sheet,'H'.$i)!==self::SHEETS[$name]||$this->value($sheet,'I'.$i)!=='小包')throw new InvalidArgumentException('国内小包账单业务归属或金额不明确：'.$name.' #'.$i);
                    $day=$this->day($this->value($sheet,'A'.$i));
                    $qty=$this->value($sheet,'G'.$i);
                    // Source quantity may describe the product rather than the parcel.
                    // Do not derive the number of parcels from it.
                    $quantity=ctype_digit($qty)?(int)$qty:0;
                    $trackingRaw=$this->value($sheet,'K'.$i);
                    $tracking=preg_match('/^[A-Za-z0-9-]{5,100}$/D',$trackingRaw)&&strcasecmp($trackingRaw,$ref)!==0?$trackingRaw:null;
                    $doc=$this->value($sheet,'J'.$i);if($doc==='')throw new InvalidArgumentException('国内小包费用单据编号缺失：'.$name.' #'.$i);
                    $fee=$this->money($amount);$subtotal=bcadd($subtotal,$fee,4);
                    $rows[]=['category'=>'shipping','source_sheet'=>$name,'source_row_number'=>$i,'transaction_number'=>$doc,
                        'outbound_order_number'=>null,'source_order_reference'=>$ref,'tracking_number'=>$tracking,'charged_on'=>$day,
                        'quantity'=>$quantity,'charge_item_name'=>'国内小包实际运输费','charge_amount'=>$fee,
                        'raw_data'=>['department'=>'B站007','carrier'=>self::SHEETS[$name],'billing_month'=>$month,'source_date_kind'=>'发货日期',
                            'raw_tracking'=>$trackingRaw,'reference'=>$ref,'billed_weight'=>$this->value($sheet,'L'.$i),'amount'=>$fee]];
                }
                if($footer===null||bccomp($subtotal,$footer,4)!==0)throw new InvalidArgumentException('国内小包工作表明细与汇总不一致：'.$name);
                $summary[$name]=$subtotal;$total=bcadd($total,$subtotal,4);
            }
            if(!$rows)throw new InvalidArgumentException('国内小包账单没有收费明细。');
            $days=array_column($rows,'charged_on');
            return ['invoice'=>['invoice_number'=>'settlement:B007:domestic-parcel:'.$month,'client_name'=>'B站007 国内小包（仅直发）','invoice_date'=>null,'currency'=>'CNY',
                'summary_categories'=>$summary,'other_categories'=>[]],
                'totals'=>['shipping'=>$total,'parcel_outbound'=>'0.0000','storage'=>'0.0000','core_total'=>$total,'other_invoice'=>'0.0000','subtotal'=>$total,'total'=>$total],
                'counts'=>['shipping'=>count($rows),'parcel_outbound'=>0,'storage'=>0,'total'=>count($rows)],
                'periods'=>['shipping'=>['start'=>min($days),'end'=>max($days)]],'rows'=>$rows];
        }finally{$book->disconnectWorksheets();}
    }
    private function value(Worksheet $s,string $cell):string{
        $c=$s->getCell($cell);$v=$c->isFormula()?$c->getOldCalculatedValue():$c->getValue();
        if($c->isFormula()&&$v===null)throw new InvalidArgumentException('国内账单公式没有原始缓存：'.$cell);
        return trim((string)$v);
    }
    private function money(string $v):string{
        if($v===''||!is_numeric($v)||!is_finite((float)$v)||(float)$v<0||abs((float)$v)>10000000)throw new InvalidArgumentException('国内账单金额无效。');
        return number_format((float)$v,4,'.','');
    }
    private function day(string $v):string{
        if(is_numeric($v)&&is_finite((float)$v)&&(float)$v>=36526&&(float)$v<=73050)return Date::excelToDateTimeObject((float)$v)->format('Y-m-d');
        if(preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$v,$m)&&checkdate((int)$m[2],(int)$m[3],(int)$m[1]))return $v;
        throw new InvalidArgumentException('国内小包发货日期未识别。');
    }
}
