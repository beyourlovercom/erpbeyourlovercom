<?php

namespace App\Modules\Support\Application\TicketOS;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

final class TicketReportWorkbook
{
    private const STATES=['draft'=>'待核定','ready'=>'待提交','submitted'=>'已提交','acknowledged'=>'已受理','disputed'=>'异议/审核中','confirmed'=>'已确认','partial'=>'部分赔付','settled'=>'已结清','rejected'=>'拒赔'];
    private const CATEGORIES=['charging'=>'充电故障','function'=>'功能故障','structure'=>'结构问题','appearance'=>'外观问题','packaging'=>'包装问题','wrong_item'=>'错发','missing_item'=>'漏发','lost'=>'物流丢件','transport_damage'=>'运输损坏','usage'=>'使用问题','other'=>'其他'];
    private const RESPONSIBILITIES=['unconfirmed'=>'待判定','factory'=>'工厂','warehouse'=>'仓库','carrier'=>'承运商','operations'=>'运营','customer'=>'客户','other'=>'其他'];

    private function sheet(Spreadsheet $w,string $name,array $headers,iterable $rows,bool $first=false):void
    {
        $s=$first?$w->getActiveSheet():$w->createSheet();
        $s->setTitle($name);
        $this->row($s,1,$headers);
        $last=Coordinate::stringFromColumnIndex(count($headers));
        $s->getStyle('A1:'.$last.'1')->applyFromArray(['font'=>['bold'=>true,'color'=>['rgb'=>'FFFFFF']],'fill'=>['fillType'=>'solid','startColor'=>['rgb'=>'34465D']],'alignment'=>['wrapText'=>true]]);
        $n=2;foreach($rows as $r)$this->row($s,$n++,$r);
        $s->freezePane('B2');$s->setAutoFilter('A1:'.$last.max(2,$n-1));$s->getRowDimension(1)->setRowHeight(30);
        foreach(range(1,count($headers)) as $i)$s->getColumnDimensionByColumn($i)->setWidth($i===1?22:21);
    }

    private function row(Worksheet $s,int $n,array $values):void
    {
        foreach(array_values($values) as $i=>$v){
            if($v===null)continue;
            $cell=Coordinate::stringFromColumnIndex($i+1).$n;
            $numeric=is_int($v)||is_float($v);
            $s->setCellValueExplicit($cell,$numeric?$v:(string)$v,$numeric?DataType::TYPE_NUMERIC:DataType::TYPE_STRING);
            if(is_float($v))$s->getStyle($cell)->getNumberFormat()->setFormatCode('0.00');
        }
    }

    /** Only known structured identifier characters, never arbitrary evidence text. */
    private function identifier(mixed $v):?string
    {
        if($v===null)return null;
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9_.\-\/ ]{0,99}$/D',(string)$v)?(string)$v:'待人工核对';
    }

    private function amount(array $r,string $key):?float
    {
        return $r['currency']==='UNVERIFIED'||$r['currency']===null?null:((int)$r[$key])/100.0;
    }

    public function operations(array $data):Spreadsheet
    {
        $w=new Spreadsheet;
        $p=$data['period'];
        $this->sheet($w,'工单概览',['指标','数值'],[
            ['统计开始',$p['from']],['统计结束',$p['to']],['时区','北京时间'],['新增工单',$data['summary']['new']],['发生解决的工单数',$data['summary']['resolved']],
            ['发生关闭的工单数',$data['summary']['closed']],['发生重开的工单数',$data['summary']['reopened']],['归因记录数',$data['summary']['diagnoses']],
            ['口径','按ERP登记时间；解决时长为创建至该次解决；非首次响应时长。'],['质量口径','归因事件和工单数，不是实际销量故障率。'],
        ],true);
        $this->sheet($w,'员工处理',['员工','操作涉及工单','创建次数','解决次数','关闭次数','重开次数','内部备注次数','归因次数','平均解决小时'],
            array_map(fn($r)=>[$r['name'],$r['handled'],$r['created'],$r['resolved'],$r['closed'],$r['reopened'],$r['notes'],$r['diagnoses'],$r['avg_resolution_hours']],$data['staff']));
        $this->sheet($w,'产品质量',['SKU','问题分类','责任方','归因记录数','涉及工单数'],
            array_map(fn($r)=>[$r['sku']??'未定位',self::CATEGORIES[$r['category']]??'其他',self::RESPONSIBILITIES[$r['responsibility']]??'待判定',$r['events'],$r['tickets']],$data['quality']));
        $this->sheet($w,'新增工单',['工单号','创建时间 UTC','优先级'],array_map(fn($r)=>['TKT-'.str_pad((string)$r['id'],8,'0',STR_PAD_LEFT),$r['opened_at'],$r['priority']],$data['new_tickets']));
        if(!empty($data['sales_cohort']))$this->sheet($w,'付费销售批次质量',['SKU','确认付费件数','商品行数','最新归因为工厂质量的商品行','受影响商品行比例 %','核实故障件数','件数未知行','已登记故障件率 %（非完整故障率）'],array_map(fn($r)=>[$r['sku'],$r['paid_units'],$r['paid_lines'],$r['factory_issue_lines'],$r['affected_line_pct'],$r['verified_defective_units'],$r['unknown_defect_lines'],$r['verified_defect_pct']],$data['sales_cohort']));
        return $w;
    }

    public function claims(array $data,bool $external=false):Spreadsheet
    {
        $w=new Spreadsheet;$p=$data['period'];
        $this->sheet($w,'对账说明',['项目','内容'],[
            ['统计开始',$p['from']],['统计结束',$p['to']],['统计口径','北京时间 / ERP登记日期'],['对象类型',$data['kind']==='factory'?'工厂':($data['kind']==='logistics'?'原发货仓库':'内部全部')],
            ['对象编号',$data['target_id']],['文件类型',$external?'指定对象复核清单，不代表已发送或付款':'内部追偿对账'],
            ['状态说明','待提交=费用核定，尚未提交；待核定不进入外部表。'],['余额口径','期初已确认未赔+本期确认-本期登记赔付=期末已确认未赔。未确认金额单列。'],
            ['币种','各币种独立，不做汇总换汇。'],['快照编号',$data['snapshot_id']??'实时重算'],['快照校验',$external?null:($data['snapshot_sha256']??null)],
            ['登记口径','实际发生日期可与ERP登记日期不同；本期余额以登记日期为准。'],
            ['质量说明',$external?'只导出结构化分类；具体证据另经人工隐私核对。':'根因说明仅供内部核对。'],
        ],true);
        $fields=['opening_confirmed_due','opening_unconfirmed','period_prepared','period_submitted','period_confirmed','period_received','cash_received','offset_received','ending_confirmed_due','ending_unconfirmed'];
        $this->sheet($w,'分币种汇总',['币种','追偿记录数','期初已确认未赔','期初待确认','本期核定','本期已提交','本期确认','本期登记赔付','现金到账','货款抵扣','期末已确认未赔','期末待确认'],
            array_map(fn($r)=>[$r['currency'],$r['count'],...array_map(fn($k)=>$this->amount($r,$k),$fields)],$data['totals']));
        $header=['追偿编号','对象','原订单','补发单','SKU','问题分类','原承运商','原快递单号','截止日','期末状态','币种','历史结转','申请金额','确认金额','累计赔付','期初已确认未赔','本期确认','本期登记赔付','期末已确认未赔','期末待确认'];
        if(!$external)$header=[...$header,'工单编号','净损失','责任比例基点','内部根因说明'];
        $project=function(array $r)use($external){
            $values=['CLM-'.$r['id'],$r['target'],$external?$this->identifier($r['root_number']):$r['root_number'],$external?$this->identifier($r['replacement_number']):$r['replacement_number'],
                $external?$this->identifier($r['sku']):$r['sku'],$r['kind']==='logistics'?'物流丢件':(self::CATEGORIES[$r['category']]??'其他'),
                $external?$this->identifier($r['carrier']):$r['carrier'],$external?$this->identifier($r['tracking']):$r['tracking'],$r['deadline'],self::STATES[$r['state']]??'待核实',$r['currency'],$r['carry']?'是':'否',
                ...array_map(fn($k)=>$this->amount($r,$k),['requested','confirmed','received','opening_confirmed_due','period_confirmed','period_received','ending_confirmed_due','ending_unconfirmed'])];
            return $external?$values:[...$values,'TKT-'.str_pad((string)$r['ticket_id'],8,'0',STR_PAD_LEFT),$this->amount($r,'net_loss'),$r['responsibility_bps'],$r['root_cause']];
        };
        $this->sheet($w,'追偿明细',$header,array_map($project,$data['rows']));
        $groups=[];
        foreach($data['rows'] as $r){
            $category=$r['kind']==='logistics'?($this->identifier($r['carrier'])??'待核实'):(self::CATEGORIES[$r['category']]??'其他');
            $key=json_encode([$r['kind'],$r['target_id'],$category,$r['currency']]);
            $groups[$key]??=['target'=>$r['target'],'category'=>$category,'currency'=>$r['currency'],'count'=>0,'requested'=>0,'confirmed'=>0,'period_received'=>0,'ending_confirmed_due'=>0];
            $groups[$key]['count']++;
            foreach(['requested','confirmed','period_received','ending_confirmed_due'] as $f)$groups[$key][$f]+=$r[$f];
        }
        $this->sheet($w,'对象与问题汇总',['追偿对象','承运商或质量分类','币种','记录数','申请金额','确认金额','本期登记赔付','期末已确认未赔'],
            array_map(fn($r)=>[$r['target'],$r['category'],$r['currency'],$r['count'],...array_map(fn($k)=>$this->amount($r,$k),['requested','confirmed','period_received','ending_confirmed_due'])],array_values($groups)));
        $this->sheet($w,'历史未结',$header,array_map($project,array_values(array_filter($data['rows'],fn($r)=>$r['carry']&&!in_array($r['state'],['settled','rejected'],true)))));
        if(!$external){
            $this->sheet($w,'本期赔付流水',['追偿编号','币种','金额','方式','实际发生日','登记时间 UTC'],array_map(fn($r)=>['CLM-'.$r['claim_id'],$r['currency'],$r['amount_minor']/100.0,$r['method']==='purchase_offset'?'货款抵扣':'现金到账',$r['occurred_on'],$r['recorded_at']],$data['receipts']));
        }
        return $w;
    }

    public function download(Spreadsheet $w,string $filename)
    {
        return response()->streamDownload(function()use($w){try{(new Xlsx($w))->save('php://output');}finally{$w->disconnectWorksheets();}},$filename,
            ['Content-Type'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','Cache-Control'=>'private,no-store']);
    }
}
