<?php

namespace App\Modules\Orders\Experience\Controllers;

use App\Modules\Orders\Application\ChunyiMonthlySettlement;
use App\Modules\Orders\Application\KolOrderAccessScope;
use Illuminate\Http\Request;
use Inertia\Inertia;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

final class ChunyiAccountingController
{
    public function __construct(private readonly ChunyiMonthlySettlement $settlement) {}

    private function report(Request $r): array
    {
        abort_if(KolOrderAccessScope::isKolOnly($r->user()), 403);
        $d = $r->validate(['month' => 'nullable|date_format:Y-m', 'timezone' => 'nullable|in:UTC,Asia/Shanghai', 'estimate' => 'nullable|numeric|min:0|max:10000', 'operation' => 'nullable|numeric|min:0|max:10000']);

        return $this->settlement->report($d['month'] ?? now('UTC')->subMonthNoOverflow()->format('Y-m'), $d['timezone'] ?? 'UTC', (int) round((float) ($d['estimate'] ?? 12) * 100), (int) round((float) ($d['operation'] ?? 1) * 100));
    }

    public function index(Request $r)
    {
        return Inertia::render('Orders/ChunyiAccounting', ['report' => $this->report($r)]);
    }

    public function export(Request $r)
    {
        $d = $this->report($r);
        $w = new Spreadsheet;
        $s = $w->getActiveSheet();
        $s->setTitle('跨部门结算单');
        $t = $d['totals'];
        $this->fill($s, ['费用项目', '金额 USD', '说明'], [
            ['结算单', '春意 · '.$d['month'], '复核试算，非正式收款凭证'],
            ['账期时区', $d['timezone'], '发货日期归属月份'],
            ['读取时间 UTC', $d['as_of'], '实时查询，未封账'],
            ['ERP最早订单', $d['earliest_order'], '可能缺少历史资料'],
            ['已计费订单数', $t['orders'], '待复核另列'],
            ['商品货本', $t['goods_cents'] / 100, '历史订单单价'],
            ['正式账单尾程', $t['actual_cents'] / 100, '已核销 '.$t['confirmed_count'].' 单'],
            ['API尾程', $t['api_cents'] / 100, '暂定 '.$t['api_count'].' 单'],
            ['暂估尾程', $t['estimate_cents'] / 100, '暂估 '.$t['estimated_count'].' 单'],
            ['操作费', $t['operation_cents'] / 100, '试算输入，未确认费率'],
            ['合计应收（试算）', $t['total_cents'] / 100, '未确认折扣、付款及税费不计入'],
            ['待复核包裹', $t['review_count'], '拆单/补发/异常未计入'],
        ]);
        $s = $w->createSheet()->setTitle('财务订单明细');
        $this->fill($s, ['ERP订单号', '原始订单号', '下单日期', 'SKU', '品名', '数量', '发货日期 UTC', '发货仓', '物流商', '运单编码', '货本单价', '货本金额', '已核销尾程', 'API尾程', '暂估尾程', '操作费', '合计应收（试算）', '费用来源', '凭证观察 UTC'],
            array_map(fn ($r) => [$r['erp_order_id'], $r['external_order_number'], $r['order_date'], $r['sku'], $r['name'], $r['quantity'], $r['shipped_at'], $r['warehouse'], $r['carrier'], $r['tracking_number'], $r['unit_cents'] === null ? null : $r['unit_cents'] / 100, $r['goods_cents'] / 100, $r['actual_cents'] === null ? null : $r['actual_cents'] / 100, $r['api_cents'] === null ? null : $r['api_cents'] / 100, $r['estimate_cents'] / 100, $r['operation_cents'] / 100, $r['total_cents'] / 100, $r['fee_source'], $r['observed_at']], $d['rows']), [11, 12, 13, 14, 15, 16, 17]);
        $s = $w->createSheet()->setTitle('物流费用');
        $this->fill($s, ['ERP订单号', 'Shipment ID', '发货仓', '物流商', '运单编码', '正式账单', 'API费用', '暂估', '费用来源', '观察时间 UTC'],
            array_map(fn ($r) => [$r['erp_order_id'], $r['shipment_id'], $r['warehouse'], $r['carrier'], $r['tracking_number'], $r['actual_cents'] === null ? null : $r['actual_cents'] / 100, $r['api_cents'] === null ? null : $r['api_cents'] / 100, $r['estimate_cents'] / 100, $r['fee_source'], $r['observed_at']], $d['rows']), [6, 7, 8]);
        $s = $w->createSheet()->setTitle('待核对');
        $this->fill($s, ['ERP订单号', 'Shipment ID', '发货时间 UTC', '物流商', '运单', '复核说明'],
            array_map(fn ($r) => [$r['erp_order_id'], $r['shipment_id'], $r['shipped_at'], $r['carrier'], $r['tracking_number'], $r['reason']], $d['review']));

        return response()->streamDownload(function () use ($w) {
            try {
                (new Xlsx($w))->save('php://output');
            } finally {
                $w->disconnectWorksheets();
            }
        }, 'CY-'.$d['month'].'-settlement-review.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Cache-Control' => 'private, no-store']);
    }

    private function fill($s, array $headers, array $rows, array $money = []): void
    {
        $s->fromArray($headers, null, 'A1');
        $n = 2;
        foreach ($rows as $row) {
            foreach ($row as $i => $v) {
                if ($v === null) {
                    continue;
                }$cell = Coordinate::stringFromColumnIndex($i + 1).$n;
                $s->setCellValueExplicit($cell, $v, is_int($v) || is_float($v) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
            }
            $n++;
        }
        $last = Coordinate::stringFromColumnIndex(count($headers));
        $s->freezePane('A2');
        $s->getStyle("A1:{$last}1")->getFont()->setBold(true);
        foreach (range(1, count($headers)) as $i) {
            $s->getColumnDimensionByColumn($i)->setWidth($i === 1 ? 26 : 24);
        }
        foreach ($money as $i) {
            $col = Coordinate::stringFromColumnIndex($i);
            if ($n > 2) {
                $s->getStyle($col.'2:'.$col.($n - 1))->getNumberFormat()->setFormatCode('0.00');
            }
        }
    }
}
