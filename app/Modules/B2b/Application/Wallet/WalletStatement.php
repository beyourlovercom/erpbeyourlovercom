<?php

namespace App\Modules\B2b\Application\Wallet;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

final class WalletStatement
{
    /** No private bank data, access credentials, internal costs or recipient contact fields. */
    public function download(array $data)
    {
        $book = new Spreadsheet;
        $summary = $book->getActiveSheet();
        $summary->setTitle('Summary');
        $this->fill($summary, ['Field', 'Value'], [
            ['Customer', $data['company']], ['Currency', 'USD'], ['Statement time UTC', $data['as_of']],
            ['Account balance', $data['balances']['posted_cents'] / 100], ['Reserved', $data['balances']['reserved_cents'] / 100], ['Available', $data['balances']['available_cents'] / 100],
            ['Ledger entries', $data['entries']->count()], ['Orders', $data['orders']->count()], ['Packages', $data['packages']->count()],
        ]);
        $ledger = $book->createSheet()->setTitle('Ledger');
        $running = 0;
        $this->fill($ledger, ['Entry', 'Date UTC', 'Type', 'ERP order', 'Amount USD', 'Balance USD'], (function () use ($data, &$running) {
            foreach ($data['entries'] as $r) {
                $running += (int) $r->amount_cents;
                yield [(int) $r->id, $r->created_at, $r->kind, $r->erp_order_id ?? '', (int) $r->amount_cents / 100, $running / 100];
            }
        })(), [5, 6]);
        $orders = $book->createSheet()->setTitle('Orders');
        $this->fill($orders, ['ERP order', 'Customer reference', 'Created', 'Qty', 'Product USD', 'Shipping USD', 'Shipping basis', 'Reserved USD', 'State'], (function () use ($data) {
            foreach ($data['orders'] as $r) {
                yield [$r->erp_order_id, $r->external_order_number, $r->created_at, (int) $r->quantity, (int) $r->product_cents / 100, (int) $r->freight_cents / 100, $r->freight_source, (int) $r->reserved_cents / 100, $r->state];
            }
        })(), [5, 6, 8]);
        $packages = $book->createSheet()->setTitle('Shipments');
        $this->fill($packages, ['ERP order', 'Fulfillment order', 'Tracking', 'Shipped at', 'Qty', 'Product USD', 'Shipping USD', 'Shipping basis', 'Original currency', 'Original freight', 'FX to USD', 'FX date'], (function () use ($data) {
            foreach ($data['packages'] as $r) {
                $e = json_decode($r->freight_evidence ?? 'null', true);
                yield [$r->erp_order_id, $r->fulfillment_order, $r->tracking_number, $r->shipped_at, (int) $r->quantity, (int) $r->product_cents / 100, (int) $r->freight_cents / 100, $r->freight_source, $e['currency'] ?? '', isset($e['shipping']) ? (float) $e['shipping'] : '', isset($e['fx']['source_to_usd_rate']) ? (float) $e['fx']['source_to_usd_rate'] : ($e && ($e['currency'] ?? null) === 'USD' ? 1 : ''), $e['fx']['source_exchange_rate_date'] ?? ''];
            }
        })(), [6, 7]);

        return response()->streamDownload(function () use ($book) {
            try {
                (new Xlsx($book))->save('php://output');
            } finally {
                $book->disconnectWorksheets();
            }
        }, 'Dropshipping-Statement-'.now('UTC')->format('Ymd-His').'.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function fill(Worksheet $sheet, array $headers, iterable $rows, array $money = []): void
    {
        $sheet->fromArray($headers, null, 'A1');
        $n = 2;
        foreach ($rows as $row) {
            foreach (array_values($row) as $i => $value) {
                $cell = Coordinate::stringFromColumnIndex($i + 1).$n;
                $sheet->setCellValueExplicit($cell, is_numeric($value) && (is_int($value) || is_float($value)) ? $value : (string) $value, is_int($value) || is_float($value) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
            }
            $n++;
        }
        $last = Coordinate::stringFromColumnIndex(count($headers));
        $sheet->getStyle("A1:{$last}1")->getFont()->setBold(true);
        $sheet->freezePane('A2');
        $sheet->setAutoFilter("A1:{$last}".max(1, $n - 1));
        foreach (range(1, count($headers)) as $i) {
            $sheet->getColumnDimensionByColumn($i)->setWidth($i === 1 ? 27 : 25);
        }
        foreach ($money as $i) {
            $col = Coordinate::stringFromColumnIndex($i);
            if ($n > 2) {
                $sheet->getStyle($col.'2:'.$col.($n - 1))->getNumberFormat()->setFormatCode('0.00');
            }
        }
    }
}
