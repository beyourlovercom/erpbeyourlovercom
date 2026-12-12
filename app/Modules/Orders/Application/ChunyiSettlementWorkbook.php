<?php

namespace App\Modules\Orders\Application;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

final class ChunyiSettlementWorkbook
{
    private function put(Worksheet $s, string $cell, mixed $v): void
    {
        if ($v !== null) {
            $s->setCellValueExplicit($cell, $v, is_int($v) || is_float($v) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
        }
    }

    private function row(Worksheet $s, int $n, array $values): void
    {
        foreach ($values as $i => $v) {
            $this->put($s, Coordinate::stringFromColumnIndex($i + 1).$n, $v);
        }
    }

    private function header(Worksheet $s, string $range): void
    {
        $s->getStyle($range)->applyFromArray(['font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']], 'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => '34465D']], 'alignment' => ['vertical' => 'center', 'wrapText' => true]]);
    }

    public function downloadGoodsReview(array $d, string $prefix)
    {
        $w = new Spreadsheet;
        $s = $w->getActiveSheet()->setTitle('商品金额复核');
        $this->row($s, 1, [$d['partner'].' · '.$d['month'].' · '.$d['timezone']]);
        $this->row($s, 2, ['尾程、操作费和应付总额尚未确认；仅供商品金额复核，非付款通知。']);
        $this->row($s, 4, ['ERP订单', '来源订单', 'SKU', '数量', '出库时间 UTC', '商品金额 USD', '尾程', '操作费', '应付总额']);
        $this->header($s, 'A4:I4');
        $n = 5;
        foreach ($d['rows'] as $r) {
            $this->row($s, $n++, [$r['erp_order_id'], $r['external_order_number'], $r['sku'], $r['quantity'], $r['shipped_at'], $r['goods_cents'] / 100, '待确认', '待确认', '待确认']);
        }
        $this->row($s, $n, ['商品金额小计', null, null, null, null, $d['totals']['goods_cents'] / 100]);
        $s->getStyle('F5:F'.$n)->getNumberFormat()->setFormatCode('0.00');
        foreach (range(1, 9) as $i) {
            $s->getColumnDimensionByColumn($i)->setWidth($i === 3 ? 35 : 25);
        }
        $s->freezePane('C5');
        $review = $w->createSheet()->setTitle('待复核');
        $this->row($review, 1, ['ERP订单', '出库时间 UTC', '原因']);
        $this->header($review, 'A1:C1');
        foreach ($d['review'] as $i => $r) {
            $this->row($review, $i + 2, [$r['erp_order_id'], $r['shipped_at'], $r['reason']]);
        }
        $w->setActiveSheetIndex(0);

        return response()->streamDownload(function () use ($w) {
            try {
                (new Xlsx($w))->save('php://output');
            } finally {
                $w->disconnectWorksheets();
            }
        }, $prefix.'-'.$d['month'].'-settlement-review.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Cache-Control' => 'private,no-store']);
    }

    public function download(array $d)
    {
        $w = new Spreadsheet;
        $s = $w->getActiveSheet();
        $s->setTitle(substr($d['month'], 0, 4).'年007-春意跨部门结算单');
        $detail = $w->createSheet()->setTitle((int) substr($d['month'], 5, 2).'月财务订单明细');
        $log = $w->createSheet()->setTitle('仓库发货明细');
        $detailName = $detail->getTitle();
        $t = $d['totals'];
        $this->row($detail, 1, ['日期', 'sku', '品名', '订单号', '数量', '收件人', '电话号码', '地址', '地址2', '城市', '州', '邮编', '国家', '备注', '发货日期', '发货仓', '运单编码', '货本单价', '尾程运费', '暂估尾程运费', '货本', '操作费', '合计应收']);
        $this->header($detail, 'A1:W1');
        $n = 2;
        foreach ($d['rows'] as $r) {
            $a = $r['address'] ?? [];
            foreach ($r['lines'] as $j => $item) {
                $remark = $j === 0 ? implode('；', array_filter(['ERP '.$r['erp_order_id'], $r['fee_source'] === 'moreplus_api_provisional' ? 'API 待核销' : ($r['fee_source'] === 'estimated' ? '暂估 $12/单' : '正式账单'), $r['operation_review'] ? '多件操作费需复核' : '', $r['operation_revision'] ? '操作费调整：'.$r['operation_revision']['reason'] : ''])) : '同单其他商品行，尾程和操作费仅在首行计入';
                $this->row($detail, $n, [$r['order_date'], $item['sku'], $item['name'], $r['external_order_number'], $item['qty'], $a['recipient_name'] ?? null, $a['phone'] ?? null, $a['address_line_1'] ?? null, $a['address_line_2'] ?? null, $a['city'] ?? null, $a['province_state'] ?? null, $a['postal_code'] ?? null, $a['country'] ?? null, $remark, $r['shipped_at'], $r['warehouse'], $r['tracking_number'], $item['unit_cents'] / 100, $j === 0 && ($r['actual_cents'] !== null || $r['api_cents'] !== null) ? ($r['actual_cents'] ?? $r['api_cents']) / 100 : null, $j === 0 ? $r['estimate_cents'] / 100 : null, null, $j === 0 ? $r['operation_cents'] / 100 : null, null]);
                $detail->setCellValue('U'.$n, '=ROUND(E'.$n.'*R'.$n.',2)');
                $detail->setCellValue('W'.$n, '=SUM(S'.$n.':V'.$n.')');
                $n++;
            }
        }
        $last = max(2, $n - 1);
        $this->put($detail, 'A'.$n, '合计');
        foreach (['E', 'S', 'T', 'U', 'V', 'W'] as $c) {
            $detail->setCellValue($c.$n, $n === 2 ? '=0' : '=SUM('.$c.'2:'.$c.$last.')');
        }
        $detail->getStyle('A'.$n.':W'.$n)->getFont()->setBold(true);
        $detail->getStyle('R2:W'.$n)->getNumberFormat()->setFormatCode('0.00');
        $detail->freezePane('E2');
        $detail->setAutoFilter('A1:W'.$last);
        foreach (range(1, 23) as $i) {
            $detail->getColumnDimensionByColumn($i)->setWidth(in_array($i, [4, 7, 8, 9, 14, 17], true) ? 32 : ($i === 5 ? 9 : 18));
        }
        // Original invoice cell structure, but correct the historical third-party BILL TO.
        foreach (['B3' => 'BeYourLover', 'B4' => '007 · 春意跨部门结算单（复核稿）', 'B5' => 'BILL TO', 'B6' => '春意', 'B8' => 'Billing Address: 待核实', 'B9' => 'Email: support@beyourlover.com', 'F5' => 'INVOICE #', 'G5' => 'CY-'.$d['month'].'-DRAFT', 'F6' => 'INVOICE DATE', 'G6' => $d['as_of'], 'F7' => 'DUE DATE', 'F8' => 'BILLING PERIOD', 'G8' => $d['month'].' '.$d['timezone'], 'B12' => 'TRANSACTION TYPE', 'E12' => 'QTY', 'F12' => 'PAID AMOUNT', 'G12' => 'TOTAL AMOUNT'] as $c => $v) {
            $this->put($s, $c, $v);
        }
        $s->mergeCells('B3:E3');
        $s->mergeCells('B4:E4');
        $s->mergeCells('B6:E7');
        $s->mergeCells('B8:E8');
        $s->mergeCells('B9:E9');
        $s->getStyle('B3')->getFont()->setSize(24)->setBold(true);
        $s->getStyle('B4')->getFont()->setSize(13)->setBold(true);
        $labels = [13 => 'Cost price 货本', 14 => 'Parcel Outbound 操作费', 15 => 'Freight Outbound 预估尾程', 16 => 'Return', 17 => 'Work Order', 18 => 'Storage', 19 => 'Shipping 物流尾程（含 API 暂定）', 20 => 'Other'];
        $sumRow = fn ($col) => "='".$detailName."'!".$col.$n;
        foreach ($labels as $i => $label) {
            $s->mergeCells('B'.$i.':D'.$i);
            $this->put($s, 'B'.$i, $label);
        }
        $s->setCellValue('E13', $sumRow('E'));
        $this->put($s, 'E14', $t['orders']);
        $this->put($s, 'F14', '按明细');
        $this->put($s, 'E15', $t['estimated_count']);
        $this->put($s, 'F15', 12);
        $this->put($s, 'E19', $t['confirmed_count'] + $t['api_count']);
        foreach ([13 => 'U', 14 => 'V', 15 => 'T', 19 => 'S'] as $i => $col) {
            $s->setCellValue('G'.$i, $sumRow($col));
        }
        foreach ([16, 17, 18, 20, 23, 24, 26] as $i) {
            $this->put($s, 'G'.$i, 0);
        }
        foreach ([22 => 'SUBTOTAL', 23 => 'DISCOUNT', 24 => 'TAX', 25 => 'TOTAL', 26 => 'PAID AMOUNT', 27 => 'AMOUNT DUE'] as $i => $label) {
            $this->put($s, 'F'.$i, $label);
        }
        $s->setCellValue('G22', '=SUM(G13:G20)');
        $s->setCellValue('G25', '=G22-G23+G24');
        $s->setCellValue('G27', '=G25-G26');
        $this->put($s, 'B23', 'NOTES');
        $s->mergeCells('B24:E27');
        $this->put($s, 'B24', '复核稿；实际运费优先，API 待核销，缺失暂估 USD 12/单。操作费为试算参数；折扣、税费、付款未确认，零仅为试算占位。');
        $s->getStyle('B24:E27')->getAlignment()->setWrapText(true)->setVertical('top');
        $this->put($s, 'B29', 'ERP 最早订单：'.($d['earliest_order'] ?? '无').'；待核包裹：'.$t['review_count'].'；多件操作费待核：'.$t['multi_item_count']);
        $s->mergeCells('B29:G30');
        $s->getStyle('B29:G30')->getAlignment()->setWrapText(true);
        $this->put($s, 'B32', '正式尾程 USD '.number_format($t['actual_cents'] / 100, 2).'；API 暂定 USD '.number_format($t['api_cents'] / 100, 2).'；UTC 出库范围 '.$d['from_utc'].' 至 '.$d['to_utc_exclusive'].'（不含）');
        $s->mergeCells('B32:G34');
        $s->getStyle('B32:G34')->getAlignment()->setWrapText(true);
        $this->header($s, 'B12:G12');
        $this->header($s, 'F27:G27');
        $s->getStyle('G13:G27')->getNumberFormat()->setFormatCode('0.00');
        $s->getStyle('G27')->getFont()->setSize(16)->setBold(true);
        foreach (['A' => 3, 'B' => 25, 'C' => 10, 'D' => 10, 'E' => 12, 'F' => 22, 'G' => 30] as $c => $width) {
            $s->getColumnDimension($c)->setWidth($width);
        }
        $s->getRowDimension(3)->setRowHeight(34);
        $s->getRowDimension(12)->setRowHeight(30);
        // Keep 7-month bilingual warehouse column structure; unreturned fields are blank.
        $this->put($log, 'A1', 'Billing Cycle: '.$d['month'].' / '.$d['timezone'].' — ERP evidence, not warehouse original');
        $this->put($log, 'E1', 'Client Name: 春意');
        $this->row($log, 5, ['Outbound Order #', 'Transaction #', 'Transaction Amount', 'Amount Due', 'SKU', 'Qty', 'Order #', 'State', 'Charge Item Name', 'Charge Amount', 'Transaction Date', 'Tracking #', 'Request Via', 'Ship Via', 'Package Weight', 'Weight MassUnit', 'Package Dimension', 'TR Create Time', 'Payment Status', 'Billing Status', 'ERP Order', 'Fee Source', 'API shipping USD', 'Handling (internal, not charged)', 'Review', 'Billing document', 'Provider reference', 'API run', 'Original currency']);
        $this->row($log, 6, ['出库单', '交易#', '交易金额', '待付金额', 'SKU', '数量', '订单号', '洲', '计费项名称', '计费项费用', '费用日期', '追踪单号', '实际请求物流服务', '实际发货', '包裹重量', '重量单位', '包裹尺寸', '交易创建时间', '支付状态', '结账状态', 'ERP订单号', '费用来源', 'API尾程', '仓库操作及包材（内部）', '复核', '账单编号', '仓库凭证', 'API快照编号', '原币种']);
        $this->header($log, 'A5:AC6');
        $k = 7;
        foreach ($d['rows'] as $r) {
            $e = $r['bill_evidence'] ?? [];
            $api = $r['api_evidence'] ?? [];
            $this->row($log, $k++, [null, null, null, null, $r['sku'], $r['quantity'], $r['external_order_number'], $r['address']['province_state'] ?? null, '尾程运费', ($r['actual_cents'] ?? $r['api_cents'] ?? $r['estimate_cents']) / 100, $r['observed_at'], $r['tracking_number'], null, $r['carrier'], null, null, null, null, null, $r['fee_source'] === 'confirmed_bill' ? '正式费用证据' : '待核销', $r['erp_order_id'], $r['fee_source'], isset($api['shipping']) ? (float) $api['shipping'] : null, isset($e['handling']) ? (float) $e['handling'] : null, $r['operation_review'] ? '多件操作费需核对' : null, $r['bill_reference'], $r['provider_reference'], $api['run_id'] ?? null, $e['currency'] ?? null]);
        }
        foreach ($d['review'] as $r) {
            $this->row($log, $k++, [null, null, null, null, null, null, $r['external_order_number'], null, null, null, $r['shipped_at'], $r['tracking_number'], null, $r['carrier'], null, null, null, null, null, '待复核（未计费）', $r['erp_order_id'], 'excluded', null, null, $r['reason']]);
        }
        $log->freezePane('G7');
        $log->setAutoFilter('A6:AC'.max(7, $k - 1));
        foreach (range(1, 29) as $i) {
            $log->getColumnDimensionByColumn($i)->setWidth(in_array($i, [7, 12, 25], true) ? 34 : 20);
        }
        $log->getStyle('J7:J'.max(7, $k - 1))->getNumberFormat()->setFormatCode('0.00');
        $w->setActiveSheetIndex(0);

        return response()->streamDownload(function () use ($w) {
            try {
                (new Xlsx($w))->save('php://output');
            } finally {
                $w->disconnectWorksheets();
            }
        }, 'CY-'.$d['month'].'-settlement-review.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Cache-Control' => 'private, no-store']);
    }
}
