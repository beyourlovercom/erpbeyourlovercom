<?php

namespace App\Modules\Inventory\Application\WarehouseCost;

use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use ZipArchive;

/** The two observed HECGJ/B站007 settlement layouts. Never read other tenants as ours. */
final class TianyunDeBillFileReader
{
    public const PARSER_VERSION='tianyun-de-bill-v1';
    private const GROUP='B站007';
    private const CLIENT='HECGJ(9109021)';

    public function read(string $path): array
    {
        if(!is_file($path)||strtolower(pathinfo($path,PATHINFO_EXTENSION))!=='xlsx'||filesize($path)>16*1024*1024)throw new InvalidArgumentException('德国账单必须为不超过16MB的 XLSX。');
        $zip=new ZipArchive;
        if($zip->open($path)!==true)throw new InvalidArgumentException('德国账单 XLSX 无效。');
        try {
            $bytes=0;
            if($zip->numFiles>240)throw new InvalidArgumentException('德国账单文件结构超限。');
            for($i=0;$i<$zip->numFiles;$i++){
                $entry=$zip->statIndex($i);$name=str_replace(chr(92),'/',(string)$entry['name']);$bytes+=(int)$entry['size'];
                if(str_starts_with($name,'/')||in_array('..',explode('/',$name),true)||$bytes>64*1024*1024)throw new InvalidArgumentException('德国账单文件结构超限。');
            }
        }finally{$zip->close();}
        $reader=new Xlsx;$reader->setReadDataOnly(true);
        $names=$reader->listWorksheetNames($path);
        $old=in_array('产品库存仓租明细',$names,true);$new=in_array('代发产品库存仓租明细',$names,true);
        if($old===$new)throw new InvalidArgumentException('德国账单仓租格式未识别或存在歧义。');
        $stockName=$old?'产品库存仓租明细':'代发产品库存仓租明细';
        $required=['汇总登记表','费用合计','出库费用',$stockName];
        foreach($required as $name)if(!in_array($name,$names,true))throw new InvalidArgumentException('德国账单缺工作表：'.$name);
        $reader->setLoadSheetsOnly($required);
        $book=$reader->load($path);
        try{
            $summary=$book->getSheetByName('费用合计');$out=$book->getSheetByName('出库费用');$stock=$book->getSheetByName($stockName);$register=$book->getSheetByName('汇总登记表');
            foreach([$summary,$out,$stock,$register] as $sheet)if($sheet->getHighestDataRow()>50000)throw new InvalidArgumentException('德国账单行数超限。');
            $header=$this->headers($out);
            $groupColumn=$old?'组别':'项目';
            $requiredOut=[$groupColumn,'参考单号','费用单据号','OMS单据号','物流跟踪号','币种','基础运费','燃油附加费','出仓处理费','额外附加费','总金额','总产品数','仓库',$old?'退件费':'快递袋'];
            foreach($requiredOut as $h)if(!isset($header[$h]))throw new InvalidArgumentException('德国出库账单缺列：'.$h);
            $rows=[];$transactionSeen=[];$months=[];$outbound='0.0000';$extras='0.0000';$allOutbound='0.0000';$outboundFooter=null;
            for($i=2;$i<=$out->getHighestDataRow();$i++){
                $val=fn($name)=>$this->value($out,$header[$name].$i);
                $tx=$val('费用单据号');$group=$val($groupColumn);$total=$val('总金额');
                if($tx===''){
                    if($total!==''){$v=$this->money($total);if($outboundFooter!==null)throw new InvalidArgumentException('德国出库合计行不唯一。');$outboundFooter=$v;}
                    continue;
                }
                if(isset($transactionSeen[$tx]))throw new InvalidArgumentException('德国账单存在重复费用单据：'.$tx);
                $transactionSeen[$tx]=true;
                if($group===''||$val('仓库')!=='德国仓(Hannover)'||$val('币种')!=='EUR')throw new InvalidArgumentException('德国出库费用业务组、仓库或币种不明确。');
                $date=$this->transactionDate($tx);$months[substr($date,0,7)]=true;
                $shipping=bcadd($this->money($val('基础运费')),$this->money($val('燃油附加费')),4);
                $handling=$this->money($val('出仓处理费'));
                if(!$old)$handling=bcadd($handling,$this->money($val('快递袋')),4);
                $other=$this->money($val('额外附加费'));
                if($old)$other=bcadd($other,$this->money($val('退件费')),4);
                $amount=$this->money($total);
                if(bccomp(bcadd(bcadd($shipping,$handling,4),$other,4),$amount,4)!==0)throw new InvalidArgumentException('德国出库费用分项与合计不一致：'.$tx);
                $allOutbound=bcadd($allOutbound,$amount,4);
                if($group!==self::GROUP)continue;
                $outbound=bcadd($outbound,$amount,4);$extras=bcadd($extras,$other,4);
                $tracking=$val('物流跟踪号');$ref=$val('参考单号');$oms=$val('OMS单据号');$qty=$val('总产品数');
                if(!ctype_digit($qty)&&!($qty===''&&bccomp($shipping,'0',4)===0&&bccomp($handling,'0',4)===0))throw new InvalidArgumentException('德国出库数量不明确：'.$tx);
                $raw=['business_group'=>$group,'fee_document'=>$tx,'order_reference'=>$ref,'tracking'=>$tracking,'shipping'=>$shipping,'handling'=>$handling,'other'=>$other,'total'=>$amount];
                foreach(['shipping'=>$shipping,'parcel_outbound'=>$handling,'other'=>$other] as $cat=>$fee){
                    if(bccomp($fee,'0',4)===0&&($cat==='other'||$qty===''))continue;
                    $rows[]=$this->row($cat,'出库费用',$i,$tx,$date,$fee,$raw,$ref,$tracking,$oms,(int)$qty);
                }
            }
            if($outboundFooter===null||bccomp($outboundFooter,$allOutbound,4)!==0)throw new InvalidArgumentException('德国出库工作表合计不一致。');
            // In both observed stock layouts AB is an unnamed business-group marker.
            // Validate named monetary columns and require a group on every nonzero SKU charge.
            $sh=$this->headers($stock);
            foreach(['Transaction No./费用单据号','Client/客户','Warehouse/仓库','Charge Date/计费时间','Storage fee/仓租金额','Currency/币种'] as $h)if(!isset($sh[$h]))throw new InvalidArgumentException('德国仓租缺列：'.$h);
            if($this->value($stock,'AB1')!=='')throw new InvalidArgumentException('德国仓租业务组列格式变化。');
            $storage='0.0000';$storageCurrencies=[];
            for($i=2;$i<=$stock->getHighestDataRow();$i++){
                $tx=$this->value($stock,$sh['Transaction No./费用单据号'].$i);
                foreach([$this->value($stock,'H'.$i),$this->value($stock,$sh['Currency/币种'].$i)] as $currency)if($tx!==''&&$currency!=='')$storageCurrencies[$tx][$currency]=true;
            }
            for($i=2;$i<=$stock->getHighestDataRow();$i++){
                $v=fn($h)=>$this->value($stock,$sh[$h].$i);
                $fee=$this->money($v('Storage fee/仓租金额'));if(bccomp($fee,'0',4)===0)continue;
                $group=$this->value($stock,'AB'.$i);
                if(!in_array($group,[self::GROUP,'恩宇达','飞跃组'],true))throw new InvalidArgumentException('德国仓租非零费用业务组未识别。');
                $tx=$v('Transaction No./费用单据号');$storageDate=$this->transactionDate($tx);$date=substr($v('Charge Date/计费时间'),0,10);
                if($v('Client/客户')!==self::CLIENT||$v('Warehouse/仓库')!=='德国仓(Hannover)')throw new InvalidArgumentException('德国仓租客户或仓库不一致。');
                // Currency is a vertically merged cell; the original transaction
                // currency (H) is checked separately on its first populated row.
                $currency=$v('Currency/币种');$billCurrency=$this->value($stock,'H'.$i);
                if(($currency!==''&&$currency!=='EUR')||($billCurrency!==''&&$billCurrency!=='EUR'))throw new InvalidArgumentException('德国仓租币种不一致。');
                if(array_keys($storageCurrencies[$tx]??[])!==['EUR']||$this->value($stock,'N'.$i)!==$storageDate||!in_array($date,[$storageDate,date('Y-m-d',strtotime($storageDate.' +1 day'))],true))throw new InvalidArgumentException('德国仓租实际计费日或币种不一致。');
                $months[substr($date,0,7)]=true;
                if($group!==self::GROUP)continue;
                $storage=bcadd($storage,$fee,4);
                $rows[]=$this->row('storage',$stockName,$i,$tx,$date,$fee,['business_group'=>$group,'sku'=>$this->value($stock,'J'.$i),'storage_amount'=>$fee,'currency'=>'EUR']);
            }
            if(count($months)!==1)throw new InvalidArgumentException('德国账单计费周期不唯一。');
            $month=array_key_first($months);$period=str_replace('-','',$month).'01~'.substr($month,5,2).date('t',strtotime($month.'-01'));
            $periodFound=false;for($i=2;$i<=$register->getHighestDataRow();$i++)if($this->value($register,'A'.$i)===$period)$periodFound=true;
            if(!$periodFound)throw new InvalidArgumentException('德国账单登记表未找到对应计费周期。');
            $otherSummary=[];
            if($old){
                $expectedOut=null;$expectedStorage=null;
                for($i=2;$i<=$summary->getHighestDataRow();$i++){
                    if($this->value($summary,'C'.$i)!==self::GROUP)continue;
                    $label=$this->value($summary,'A'.$i);$amount=$this->money($this->value($summary,'B'.$i));
                    if($label==='出库费'){if($expectedOut!==null)throw new InvalidArgumentException('德国出库汇总重复。');$expectedOut=$amount;}
                    elseif($label==='仓储费'){if($expectedStorage!==null)throw new InvalidArgumentException('德国仓租汇总重复。');$expectedStorage=$amount;}
                    elseif(str_contains($label,'到账差额'))$otherSummary['到账差额']=$amount;
                    else throw new InvalidArgumentException('德国账单未知费用汇总：'.$label);
                }
                $expectedTotal=null;
            }else{
                $h=$this->headers($summary);foreach(['项目','代发仓储费','中转仓储费','出库','其他-退货上架','到账差额','合计'] as $name)if(!isset($h[$name]))throw new InvalidArgumentException('德国账单汇总缺列：'.$name);
                $matches=[];for($i=2;$i<=$summary->getHighestDataRow();$i++)if($this->value($summary,$h['项目'].$i)===self::GROUP)$matches[]=$i;
                if(count($matches)!==1)throw new InvalidArgumentException('德国账单 B站007 汇总不唯一。');
                $i=$matches[0];$a=fn($n)=>$this->money($this->value($summary,$h[$n].$i));
                if(bccomp($a('中转仓储费'),'0',4)!==0)throw new InvalidArgumentException('德国账单中转仓租需单独适配。');
                $expectedOut=$a('出库');$expectedStorage=$a('代发仓储费');$expectedTotal=$a('合计');
                $otherSummary=['退货上架'=>$a('其他-退货上架'),'到账差额'=>$a('到账差额')];
            }
            if($expectedOut===null||$expectedStorage===null||bccomp($expectedOut,$outbound,4)!==0||bccomp($expectedStorage,$storage,4)!==0)throw new InvalidArgumentException('德国 B站007 账单明细与汇总不一致。');
            $totals=['shipping'=>'0.0000','parcel_outbound'=>'0.0000','storage'=>'0.0000','core_total'=>'0.0000','other_invoice'=>$extras,'subtotal'=>'0.0000','total'=>'0.0000'];
            $counts=['shipping'=>0,'parcel_outbound'=>0,'storage'=>0,'other'=>0,'total'=>count($rows)];$periods=[];
            foreach($rows as $r){
                $cat=$r['category'];$counts[$cat]++;
                if($cat!=='other')$totals[$cat]=bcadd($totals[$cat],$r['charge_amount'],4);
                $day=$r['charged_on'];$periods[$cat]??=['start'=>$day,'end'=>$day];$periods[$cat]['start']=min($periods[$cat]['start'],$day);$periods[$cat]['end']=max($periods[$cat]['end'],$day);
            }
            $totals['core_total']=bcadd(bcadd($totals['shipping'],$totals['parcel_outbound'],4),$storage,4);
            foreach($otherSummary as $fee)$totals['other_invoice']=bcadd($totals['other_invoice'],$fee,4);
            $totals['total']=$totals['subtotal']=bcadd($totals['core_total'],$totals['other_invoice'],4);
            if($expectedTotal!==null&&bccomp($expectedTotal,$totals['total'],4)!==0)throw new InvalidArgumentException('德国账单 B站007 应付合计不一致。');
            return ['invoice'=>['invoice_number'=>'settlement:HECGJ:B007:'.$month,'client_name'=>self::CLIENT.' / '.self::GROUP,'invoice_date'=>null,'currency'=>'EUR',
                'other_categories'=>['逐票额外附加/退件费'=>$extras]+$otherSummary,'summary_categories'=>['出库'=>$outbound,'仓储'=>$storage]+$otherSummary],
                'totals'=>$totals,'counts'=>$counts,'periods'=>$periods,'rows'=>$rows];
        }finally{$book->disconnectWorksheets();}
    }

    private function row(string $category,string $sheet,int $line,string $tx,string $date,string $amount,array $raw,?string $ref=null,?string $tracking=null,?string $oms=null,int $qty=0):array
    {
        return ['category'=>$category,'source_sheet'=>$sheet,'source_row_number'=>$line,'transaction_number'=>$tx,'outbound_order_number'=>$oms,'source_order_reference'=>$ref,'tracking_number'=>$tracking,'charged_on'=>$date,'quantity'=>$qty,'charge_item_name'=>$category,'charge_amount'=>$amount,'raw_data'=>$raw];
    }
    private function headers(Worksheet $s):array{
        $h=[];foreach($s->getRowIterator(1,1) as $row){foreach($row->getCellIterator() as $cell){$label=trim((string)$cell->getValue());if($label!==''){if(isset($h[$label]))continue;$h[$label]=$cell->getColumn();}}}return $h;
    }
    private function value(Worksheet $sheet,string $cell):string{
        $c=$sheet->getCell($cell);$v=$c->isFormula()?$c->getOldCalculatedValue():$c->getValue();
        if($c->isFormula()&&$v===null)throw new InvalidArgumentException('德国账单公式缺少原始缓存值：'.$cell);
        return trim((string)$v);
    }
    private function money(string $v):string{
        if($v==='')return '0.0000';
        if(!is_numeric($v)||!is_finite((float)$v)||(float)$v<0||abs((float)$v)>10000000)throw new InvalidArgumentException('德国账单金额无效。');
        return number_format((float)$v,4,'.','');
    }
    private function transactionDate(string $v):string{
        if(!preg_match('/^TR#(\d{4})(\d{2})(\d{2})\d+$/D',$v,$m)||!checkdate((int)$m[2],(int)$m[3],(int)$m[1]))throw new InvalidArgumentException('德国费用单据日期无法验证。');
        return $m[1].'-'.$m[2].'-'.$m[3];
    }
}
