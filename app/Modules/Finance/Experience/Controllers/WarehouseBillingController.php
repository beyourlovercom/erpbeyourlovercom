<?php

namespace App\Modules\Finance\Experience\Controllers;

use App\Modules\Finance\Application\WarehouseBillingCenter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

final class WarehouseBillingController
{
    public function __construct(private readonly WarehouseBillingCenter $billing) {}

    private function filters(Request $r): array
    {
        $d = $r->validate(['month' => ['nullable', 'regex:/^20\d{2}-(0[1-9]|1[0-2])$/D'], 'invoice_month' => ['nullable', 'regex:/^20\d{2}-(0[1-9]|1[0-2])$/D'], 'invoice' => 'nullable|integer|min:1', 'run' => 'nullable|integer|min:1']);
        $month = $d['month'] ?? now('UTC')->format('Y-m');

        return [$month, $d['invoice_month'] ?? $month, $d['invoice'] ?? null, isset($d['run']) ? (int) $d['run'] : null];
    }

    public function index(Request $r)
    {
        abort_if(config('billing_manager.enabled')&&!request()->user()->can('billing.review'),403);
        [$month,$invoiceMonth,$invoice,$run] = $this->filters($r);
        $w = $this->billing->warehouse();
        $report = $this->billing->month($w->id, $month, $run);
        $comparison = $invoice ? $this->billing->reconcile($w->id, $month, (int) $invoice, $report['run'] ? (int) $report['run']->id : 0) : null;
        $report['row_count'] = count($report['rows']);
        $report['rows'] = array_slice($report['rows'], 0, 500);
        if ($comparison) {
            $comparison['row_count'] = count($comparison['rows']);
            $comparison['rows'] = array_slice($comparison['rows'], 0, 1000);
        }

        return Inertia::render('Finance/WarehouseBilling', ['warehouse' => ['id' => $w->id, 'name' => $w->name, 'code' => $w->code],
            'report' => $report, 'invoiceMonth' => $invoiceMonth, 'invoices' => $this->billing->invoices($w->id, $invoiceMonth),
            'comparison' => $comparison, 'selectedRun' => $run, 'runs' => DB::table('warehouse_api_cost_runs')->where('warehouse_id', $w->id)->latest('id')->limit(30)->get(['id', 'observed_at']), 'canWrite' => !config('billing_manager.enabled') && $r->user()->can('accounting.view'),
            'syncEnabled' => config('warehouse_billing.moreplus_sync_enabled')]);
    }

    public function sync(Request $r)
    {
        abort_unless($r->user()->can('accounting.view'), 403);
        abort_unless(config('warehouse_billing.moreplus_sync_enabled'), 409, '仓库费用 API 同步尚未启用');
        try {
            return response()->json($this->billing->sync());
        } catch (\Throwable $e) {
            return response()->json(['message' => '同步未完成，原快照保留。', 'code' => 'BILLING_SYNC_FAILED'], 503);
        }
    }

    public function upload(Request $r)
    {
        abort_if(config('billing_manager.enabled'),409,'请使用统一账单管理中心。');
        abort_unless($r->user()->can('accounting.view'), 403);
        $r->validate(['bill' => 'required|file|mimes:xlsx|max:16384']);
        try {
            return response()->json(['id' => $this->billing->archive($r->file('bill'), $r->user()->id)], 201);
        } catch (\Throwable $e) {
            return response()->json(['message' => '账单格式、身份或金额校验失败；未归档。'], 422);
        }
    }

    public function original(int $invoice)
    {
        abort_if(config('billing_manager.enabled')&&!request()->user()->can('billing.review'),403);
        $file = $this->billing->invoice($this->billing->warehouse()->id, $invoice);
        $disk = Storage::disk('local');
        abort_unless($disk->exists($file->storage_path) && hash_equals($file->source_hash, hash_file('sha256', $disk->path($file->storage_path))), 409);

        return $disk->download($file->storage_path, $file->original_name, ['Cache-Control' => 'private, no-store']);
    }

    public function export(Request $r)
    {
        abort_if(config('billing_manager.enabled')&&!request()->user()->can('billing.review'),403);
        [$month,,$invoice,$run] = $this->filters($r);
        $w = $this->billing->warehouse();
        $report = $this->billing->month($w->id, $month, $run);
        $book = new Spreadsheet;
        $book->getActiveSheet()->setTitle('Invoice');
        $this->write($book->getActiveSheet(), ['Transaction Type', 'API known amount (USD)', 'Coverage'], [
            ['Shipping', $report['shipping'], 'OMS shippedTime month; not final invoice'],
            ['Parcel Outbound', $report['handling'], 'Positive fulfillCharge only; packaging breakdown unavailable'],
            ['Storage', null, 'Not available from order API'],
            ['API known subtotal', $report['known_total'], 'Not an amount due or official invoice'],
        ], [1]);
        $common = ['Outbound Order #', 'Transaction #', 'Transaction Amount', 'Amount Due', 'SKU', 'Qty', 'Charge Item Name', 'Charge Amount', 'Order #'];
        $extra = ['API Shipped Time (UTC)', 'Carrier ID', 'Observed At (UTC)', 'API Run ID', 'API Evidence State'];
        foreach (['Parcel Outbound' => 'handling', 'Shipping' => 'shipping'] as $name => $field) {
            $s = $book->createSheet()->setTitle($name);
            $rows = [];
            $headers = $field === 'shipping'
                ? [...$common, 'Transaction Date', 'Tracking #', 'Request Via', 'Ship Via', 'Package Weight', 'Weight MassUnit', 'Package Dimension', 'TR Create Time', 'Payment Status', 'Billing Status', ...$extra]
                : [...$common, 'Weight LB', 'Tracking #', 'Transaction Date', 'TR Create Time', 'PackingMaterial Amount', 'Payment Status', 'Billing Status', ...$extra];
            foreach ($report['rows'] as $row) {
                if ($row['state'] !== 'shipped') {
                    continue;
                }
                $amount = $row[$field];
                if ($amount === null || bccomp($amount, '0', 4) <= 0) {
                    $amount = null;
                }
                $base = [$row['outbound'], null, null, null, implode(', ', array_column($row['items'], 'sku')), array_sum(array_column($row['items'], 'qty')) ?: null, $field === 'shipping' ? 'shipping (API)' : 'fulfillCharge (API)', $amount, $row['order_no'], null, $row['tracking']];
                $empty = array_fill(0, $field === 'shipping' ? 8 : 5, null);
                $rows[] = [...$base, ...$empty, $row['shipped_at'], $row['carrier_id'], $row['observed_at'], $row['run_id'], $amount === null ? 'unconfirmed' : 'API provisional'];
            }
            $this->write($s, $headers, $rows, [5, 7]);
        }
        $this->write($book->createSheet(2)->setTitle('Storage'), ['Transaction #', 'Transaction Amount', 'Amount Due', 'Storage Date', 'Charge Item Name', 'Charge Amount', 'TR Create Time', 'Payment Status', 'Billing Status', 'Coverage'], [[null, null, null, null, 'Storage', null, null, null, null, 'API unavailable; use original invoice']], [1, 2, 5]);
        $this->write($book->createSheet()->setTitle('Coverage'), ['Field', 'Value'], [
            ['Warehouse', $w->code], ['Business month', $month], ['Date basis', $report['date_basis']], ['Coverage', $report['coverage']],
            ['Latest API run', $report['run']?->id], ['API observed at', $report['run']?->observed_at], ['Visible orders in latest scan', $report['run']?->order_count],
            ['Shipped rows', $report['shipped_count']], ['Positive shipping rows', $report['shipping_count']], ['Positive handling rows', $report['handling_count']],
            ['Currency', 'USD per existing warehouse invoices; API does not explicitly return currency'],
            ['Warning', 'Historical and storage coverage not certified. Blank is unknown, not zero. No official payment or transaction identity inferred.'],
        ], []);
        if ($invoice) {
            $c = $this->billing->reconcile($w->id, $month, (int) $invoice, $report['run'] ? (int) $report['run']->id : 0);
            $rows = array_map(fn ($r) => [$r['category'], $r['tracking'], $r['outbound'], implode(', ', $r['transactions']), implode(', ', $r['charge_dates']), $r['api_shipped_at'], $r['bill'], $r['api'], $r['difference'], $r['status']], $c['rows']);
            $this->write($book->createSheet()->setTitle('Reconciliation'), ['Category', 'Tracking #', 'Outbound Order #', 'Bill Transactions', 'Charge Dates', 'API Shipped At', 'Invoice USD', 'API USD', 'Difference USD', 'Status'], $rows, [6, 7, 8]);
        }
        $book->setActiveSheetIndex(0);

        return response()->streamDownload(function () use ($book) {
            try {
                (new Xlsx($book))->save('php://output');
            } finally {
                $book->disconnectWorksheets();
            }
        }, 'MorePlus-'.$month.'-API-reconciliation.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Cache-Control' => 'private, no-store']);
    }

    private function write($sheet, array $headers, array $rows, array $numeric): void
    {
        $sheet->fromArray($headers, null, 'A1');
        foreach ($rows as $j => $row) {
            foreach ($row as $i => $value) {
                if ($value === null) {
                    continue;
                }
                $cell = Coordinate::stringFromColumnIndex($i + 1).($j + 2);
                if (in_array($i, $numeric, true) && is_numeric($value)) {
                    $sheet->setCellValueExplicit($cell, (float) $value, DataType::TYPE_NUMERIC);
                    $sheet->getStyle($cell)->getNumberFormat()->setFormatCode('0.0000');
                } else {
                    $sheet->setCellValueExplicit($cell, (string) $value, DataType::TYPE_STRING);
                }
            }
        }
        $last = Coordinate::stringFromColumnIndex(count($headers));
        $sheet->getStyle("A1:{$last}1")->getFont()->setBold(true);
        $sheet->getStyle("A1:{$last}1")->getFill()->setFillType('solid')->getStartColor()->setRGB('DFE9F2');
        $sheet->freezePane('B2');
        $sheet->setAutoFilter("A1:{$last}".(count($rows) + 1));
        foreach (range(1, count($headers)) as $i) {
            $sheet->getColumnDimensionByColumn($i)->setWidth($i === 2 ? 28 : 25);
        }
    }
}
