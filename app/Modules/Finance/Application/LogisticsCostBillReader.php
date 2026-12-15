<?php

namespace App\Modules\Finance\Application;

use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use ZipArchive;

/** Read every department worksheet, preserving charge provenance, never posting ledger entries. */
final class LogisticsCostBillReader
{
    public function read(string $path): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) throw new InvalidArgumentException('无法打开 XLSX。');
        try {
            $bytes = 0;
            if ($zip->numFiles > 300) throw new InvalidArgumentException('工作簿结构超限。');
            for ($i=0; $i<$zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $bytes += $stat['size'];
                if ($bytes > 96*1024*1024 || preg_match('~(^/|(?:^|/)\.\.(?:/|$))~', $stat['name'])) throw new InvalidArgumentException('工作簿结构不安全。');
            }
        } finally { $zip->close(); }
        $reader = new Xlsx;
        $reader->setReadDataOnly(true)->setReadEmptyCells(false)->setIgnoreRowsWithNoCells(true);
        $reader->setReadFilter(new class implements IReadFilter {
            public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
            {
                return $row <= 5001 && strlen($columnAddress) <= 2;
            }
        });
        $book = $reader->load($path);
        $result = ['sheets'=>[], 'rows'=>[], 'issues'=>[], 'warnings'=>[], 'declared_months'=>[], 'declared_month_numbers'=>[]];
        try {
            foreach ($book->getWorksheetIterator() as $sheet) {
                if ($sheet->getHighestDataRow() > 5000) throw new InvalidArgumentException('工作表行数超限。');
                $grid = $sheet->toArray(null, false, false, true);
                // Cached formula values are used rather than evaluating imported formulas.
                foreach ($sheet->getCoordinates() as $coordinate) {
                    $cell = $sheet->getCell($coordinate);
                    if ($cell->isFormula()) {
                        preg_match('/^([A-Z]+)(\d+)$/', $coordinate, $m);
                        $grid[(int)$m[2]][$m[1]] = $cell->getOldCalculatedValue() ?? '[MISSING_FORMULA_CACHE]';
                    }
                }
                $title=trim((string)($grid[1]['A']??''));
                if(preg_match('/(?:纳入月份[：:]\s*)?(20\d{2})[-年](0?[1-9]|1[0-2])(?:月|\b)/u',$title,$m)) {
                    $result['declared_months'][]=sprintf('%s-%02d',$m[1],(int)$m[2]);
                }
                if(preg_match('/(?<!\d)(0?[1-9]|1[0-2])月份?/u',$title,$m)) {
                    $result['declared_month_numbers'][]=(int)$m[1];
                }
                $parsed = $this->parseSheet($sheet->getTitle(), $grid);
                $result['sheets'][] = $parsed['summary'];
                array_push($result['rows'], ...$parsed['rows']);
                array_push($result['issues'], ...$parsed['issues']);
                array_push($result['warnings'], ...($parsed['warnings']??[]));
            }
        } finally { $book->disconnectWorksheets(); }
        $bySheet=[];foreach($result['rows'] as $r)if($r['in_scope'])$bySheet[$r['sheet']][]=$r;
        $seen=[];$removed=[];
        foreach($bySheet as $name=>$rows){
            $keys=[];foreach($rows as $r){
                if(!$r['tracking']||!$r['date']){$keys=[];break;}
                $keys[]=json_encode(array_diff_key($r,array_flip(['id','sheet','row','transaction'])),JSON_THROW_ON_ERROR);
            }
            if(!$keys||count(array_unique($keys))!==count($keys))continue;
            sort($keys);$hash=hash('sha256',json_encode($keys,JSON_THROW_ON_ERROR));
            if(isset($seen[$hash])){
                $prior=$bySheet[$seen[$hash]];$tx=[];foreach($prior as $r)$tx[json_encode(array_diff_key($r,array_flip(['id','sheet','row','transaction'])),JSON_THROW_ON_ERROR)]=$r['transaction'];
                $conflict=false;foreach($rows as $r){$k=json_encode(array_diff_key($r,array_flip(['id','sheet','row','transaction'])),JSON_THROW_ON_ERROR);if($r['transaction']!==''&&$tx[$k]!==''&&$r['transaction']!==$tx[$k])$conflict=true;}
                if(!$conflict){foreach($rows as $r)$removed[$r['id']]=true;$result['warnings'][]=['sheet'=>$name,'code'=>'EXACT_DUPLICATE_SHEET','duplicate_of'=>$seen[$hash],'rows'=>count($rows),'amount_fen'=>array_sum(array_column($rows,'amount_fen'))];}
            }else $seen[$hash]=$name;
        }
        $result['rows']=array_values(array_filter($result['rows'],fn($r)=>!isset($removed[$r['id']])));
        $result['declared_months']=array_values(array_unique($result['declared_months']));
        $result['declared_month_numbers']=array_values(array_unique($result['declared_month_numbers']));
        if (count($result['rows'])>20000) throw new InvalidArgumentException('账单总记录数超限。');
        if ($result['rows'] === []) throw new InvalidArgumentException('没有可识别的费用记录。');
        return $result;
    }

    /** Public to permit fixture tests without XLSX IO. */
    public function parseSheet(string $name, array $grid): array
    {
        $aliases = [
            'date'=>['发货日期','账单日期','寄件日期','揽收时间','下单时间','日期'],
            'tracking'=>['追踪单号','运单号','单号','运单编号','运单号码','业务单号'],
            'amount'=>['金额','总价','运费','应付金额（元）','结算金额','应付金额'],
            'order'=>['订单号'], 'warehouse'=>['FBA号'], 'department'=>['部门'],
            'country'=>['国家'], 'units'=>['出货数量'], 'fee'=>['费用类型'],
            'channel'=>['走货渠道','渠道名称'], 'carrier'=>['货代名称'], 'note'=>['备注'],'transaction'=>['单据编号','计费id','报关单号'],
        ];
        $map=[]; $header=0; $layoutWarning=false;
        foreach (array_slice($grid,0,10,true) as $n=>$cells) {
            $candidate=[];
            foreach ($cells as $column=>$value) {
                $v=preg_replace('/\s+/u','',trim((string)$value));
                foreach ($aliases as $key=>$names) if (in_array($v,$names,true)) $candidate[$key]=$column;
            }
            if(isset($candidate['date'],$candidate['tracking'],$candidate['amount'])){
                // July legacy bills carry the department in an unlabeled trailing column.
                // Only accept the known layout if EVERY amount-bearing identity row has the exact 007 label.
                $legacy=match($name){'京东'=>($candidate['amount']==='T'&&!isset($candidate['department']))?'U':null,'跨越'=>($candidate['amount']==='P'&&($candidate['department']??null)==='W')?'Y':null,default=>null};
                if($legacy){
                    $valid=0;$bad=0;foreach($grid as $ri=>$r){if($ri<=$n||!is_numeric($r[$candidate['amount']]??null)||trim((string)($r[$candidate['tracking']]??''))==='')continue;$valid++;if(!in_array(preg_replace('/\s+/u','',trim((string)($r[$legacy]??''))),['007','B站007','B站-007'],true))$bad++;}
                    if($valid&&$bad===0){$candidate['department']=$legacy;$layoutWarning=true;}
                }
                if(isset($candidate['department'])){$map=$candidate;$header=$n;break;}
            }
        }
        if (!$header) return ['summary'=>['sheet'=>$name,'count'=>0,'total_fen'=>0,'declared_fen'=>null],'rows'=>[],'issues'=>[['sheet'=>$name,'code'=>'UNKNOWN_HEADER']]];
        $rows=[]; $issues=[]; $warnings=$layoutWarning?[['sheet'=>$name,'code'=>'LEGACY_DEPARTMENT_COLUMN']]:[]; $sum=0; $exact='0'; $declared=null;
        foreach ($grid as $n=>$cells) {
            if ($n<=$header) continue;
            $get=fn($key)=>isset($map[$key])?trim((string)($cells[$map[$key]]??'')):'';
            $amount=$get('amount'); $track=$get('tracking'); $date=$get('date');
            if ($amount==='') continue;
            if (!preg_match('/^-?\d+(?:\.\d+)?$/D',$amount)) {
                $issues[]=['sheet'=>$name,'row'=>$n,'code'=>'INVALID_AMOUNT']; continue;
            }
            $fen=(int)DecimalMoney::round(bcmul($amount,'100',8),0);
            if ($track==='' && $date==='' && $get('order')==='' && $get('department')==='' && $get('warehouse')==='') {
                if ($declared!==null) $issues[]=['sheet'=>$name,'row'=>$n,'code'=>'MULTIPLE_TOTALS'];
                $declared=$fen; continue;
            }
            if ($track==='' || $date==='') { $warnings[]=['sheet'=>$name,'row'=>$n,'code'=>'MISSING_IDENTITY']; }
            $date=is_numeric($date)?Date::excelToDateTimeObject((float)$date)->format('Y-m-d'):substr($date,0,10);
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date) || !checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4))) { $warnings[]=['sheet'=>$name,'row'=>$n,'code'=>'INVALID_DATE']; $date=''; }
            // Allocate any fractional-cent rounding remainder deterministically in sheet order.
            $exact=bcadd($exact,$amount,8);
            $rounded=(int)DecimalMoney::round(bcmul($exact,'100',8),0);
            $fen=$rounded-$sum;
            $department=preg_replace('/\s+/u','',$get('department'));
            $order=$get('order'); $carrier=$get('carrier')?:$name; $channel=$get('channel'); $fee=$get('fee');
            $tracking=preg_split('/\s+/u',strtoupper($track),-1,PREG_SPLIT_NO_EMPTY);
            sort($tracking);
            $fourPx=count(array_filter($tracking,fn($t)=>str_starts_with($t,'4PX')))>0;
            $kind=$order!==''?'fulfillment':'other';
            // Explicit shipping/handling distinctions only. Unknown head-leg type stays separate.
            if ($get('warehouse')!=='') {
                $kind=preg_match('/拦截|贴标/u',$get('note'))?'other':(preg_match('/空运|UPS红单/u',$channel)?'air':(preg_match('/海运|海卡/u',$channel)?'sea':'other'));
            }
            $is007=in_array($department,['007','B站007','B站-007','B站－007'],true);
            $units=$get('units');
            $rows[]=['id'=>$name.':'.$n,'sheet'=>$name,'row'=>$n,'date'=>$date,'order'=>$order,'tracking'=>$tracking,'country'=>$get('country'),'department'=>$department,'in_scope'=>$is007,'kind'=>$kind,'carrier'=>$carrier,'channel'=>$fourPx?'4PX':(count(array_filter($tracking,fn($t)=>str_starts_with($t,'WY')))>0?'WY':($carrier==='速达'?'':$carrier)),'fee_type'=>$fee?:($kind==='fulfillment'?'shipping':$kind),'amount_fen'=>$fen,'original_amount'=>$amount,'identity_verified'=>$track!==''&&$date!=='','units'=>preg_match('/^\d+$/D',$units)?(int)$units:null,'warehouse'=>$get('warehouse'),'transaction'=>$get('transaction')];
            $sum+=$fen;
        }
        if ($declared!==null && $sum!==$declared) $issues[]=['sheet'=>$name,'code'=>'TOTAL_MISMATCH','difference_fen'=>$sum-$declared];
        return ['summary'=>['sheet'=>$name,'count'=>count($rows),'total_fen'=>$sum,'declared_fen'=>$declared],'rows'=>$rows,'issues'=>$issues,'warnings'=>$warnings];
    }
}
