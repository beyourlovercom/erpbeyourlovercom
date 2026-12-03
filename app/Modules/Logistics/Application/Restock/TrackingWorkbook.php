<?php
namespace App\Modules\Logistics\Application\Restock;

use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use RuntimeException;
use ZipArchive;

final class TrackingWorkbook
{
    public function parse(string $path): array
    {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) throw new RuntimeException('不是有效的 XLSX 文件');
        try {
            $total = 0;
            if ($zip->numFiles > 200) throw new RuntimeException('工作簿文件过多');
            for ($i=0; $i<$zip->numFiles; $i++) $total += $zip->statIndex($i)['size'];
            if ($total > 25*1024*1024) throw new RuntimeException('工作簿解压后过大');
        } finally { $zip->close(); }
        $reader = new Xlsx();
        $reader->setReadDataOnly(true);
        $info = $reader->listWorksheetInfo($path);
        if (count($info)>12) throw new RuntimeException('工作表过多');
        foreach ($info as $sheet) {
            if ($sheet['totalRows']>3000 || $sheet['totalColumns']>100) throw new RuntimeException('工作表超出导入范围');
        }
        $book = $reader->load($path);
        try {
            $matches = [];
            foreach ($book->getAllSheets() as $sheet) {
                if ($this->text($sheet->getCell('A1')->getValue())==='提货日期'
                    && $this->text($sheet->getCell('F1')->getValue())==='中文品名'
                    && $this->text($sheet->getCell('J1')->getValue())==='实际出货数量'
                    && $this->text($sheet->getCell('L1')->getValue())==='追踪单号'
                    && $this->text($sheet->getCell('M1')->getValue())==='实际到达时间') $matches[]=$sheet;
            }
            if (count($matches)!==1) throw new RuntimeException('未找到唯一的007运单跟踪表（A–N列）');
            $sheet=$matches[0]; $batches=[]; $batch=null;
            foreach (['B'=>'国家','C'=>'FBA号','D'=>'站点','E'=>'部门','G'=>'产品数量','H'=>'箱数','I'=>'总箱数','K'=>'走货渠道'] as $col=>$label) {
                if (preg_replace('/\s+/u','',$this->text($sheet->getCell($col.'1')->getValue()))!==$label) throw new RuntimeException('列头不匹配：'.$col);
            }
            for ($r=2;$r<=$sheet->getHighestDataRow();$r++) {
                $v=[];
                foreach (range('A','N') as $c) {
                    $cell=$sheet->getCell($c.$r);
                    if ($cell->getDataType()===DataType::TYPE_FORMULA) throw new RuntimeException("第{$r}行含公式，请上传值版本");
                    $v[$c]=$cell->getValue();
                }
                if (!array_filter($v,fn($x)=>$x!==null&&$x!=='')) continue;
                if ($this->text($v['A'])!=='') {
                    if ($batch!==null) $batches[]=$this->finish($batch);
                    $ship=$this->date($v['A'],$r);
                    $arrived=$this->text($v['M'])!==''?$this->date($v['M'],$r):'';
                    if ($arrived!=='' && $arrived<$ship) throw new RuntimeException("第{$r}行到仓早于提货");
                    $tracking=$this->text($v['L']);
                    $warehouse=$this->text($v['C']);
                    if ($tracking===''||$warehouse===''||$this->text($v['K'])==='') throw new RuntimeException("第{$r}行缺少运单、目的仓或渠道");
                    $batch=['row'=>$r,'ship'=>$ship,'country'=>$this->text($v['B']),'warehouse'=>$warehouse,'site'=>$this->text($v['D']),'department'=>$this->text($v['E']),
                        'boxes'=>$this->integer($v['I'],$r),'qty'=>$this->integer($v['J'],$r),'channelRaw'=>$this->text($v['K']),
                        'tracking'=>$tracking,'arrived'=>$arrived,'remark'=>$this->text($v['N']),'items'=>[]];
                } elseif (array_filter(array_intersect_key($v,array_flip(['B','C','D','E','I','J','K','L','M','N'])),fn($x)=>$x!==null&&$x!=='')) {
                    throw new RuntimeException("第{$r}行存在未归属的批次字段");
                }
                if ($batch===null||$this->text($v['F'])==='') throw new RuntimeException("第{$r}行缺少批次或产品品名");
                $batch['items'][]=['row'=>$r,'name'=>$this->text($v['F']),'qty'=>$this->integer($v['G'],$r),'boxes'=>$this->text($v['H'])===''?null:$this->integer($v['H'],$r)];
            }
            if ($batch!==null) $batches[]=$this->finish($batch);
            if (!$batches) throw new RuntimeException('没有发货记录');
            return $batches;
        } finally { $book->disconnectWorksheets(); }
    }
    private function finish(array $b): array
    {
        if ($b['qty']<=0 || array_sum(array_column($b['items'],'qty'))!==$b['qty'] || array_sum(array_column($b['items'],'boxes'))!==$b['boxes'])
            throw new RuntimeException('第'.$b['row'].'行批次数量或箱数与明细合计不一致');
        return $b;
    }
    private function text(mixed $x): string {return trim((string)($x??''));}
    private function integer(mixed $v,int $r): int
    {
        if (!is_numeric($v)||!is_finite((float)$v)||(float)$v<0||(float)$v>10000000||floor((float)$v)!==(float)$v) throw new RuntimeException("第{$r}行数量或箱数不是有效非负整数");
        return (int)$v;
    }
    private function date(mixed $v,int $r): string
    {
        if (is_numeric($v) && (float)$v>=20000 && (float)$v<=80000) $date=Date::excelToDateTimeObject((float)$v)->format('Y-m-d');
        else { $s=str_replace('/','-',$this->text($v)); $d=\DateTimeImmutable::createFromFormat('!Y-m-d',$s); if (!$d||$d->format('Y-m-d')!==$s) throw new RuntimeException("第{$r}行日期无效"); $date=$s; }
        if ($date>now()->toDateString()) throw new RuntimeException("第{$r}行实际日期晚于今天");
        return $date;
    }
}
