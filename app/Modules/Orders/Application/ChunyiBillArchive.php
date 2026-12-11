<?php

namespace App\Modules\Orders\Application;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;

final class ChunyiBillArchive
{
    public function listing(): array
    {
        return DB::table('chunyi_bill_archives')->orderByDesc('billing_month')->orderByDesc('id')->get(['id', 'billing_month', 'original_name', 'row_count', 'duplicate_count', 'created_at'])->all();
    }

    public function upload(UploadedFile $file, string $month, int $actor): array
    {
        abort_unless($file->isValid() && $file->getSize() <= 8 * 1024 * 1024, 422);
        $path = $file->getRealPath();
        $hash = hash_file('sha256', $path);
        $existing = DB::table('chunyi_bill_archives')->where('source_hash', $hash)->first();
        if ($existing) {
            abort_unless($existing->billing_month === $month, 409, '相同原件已归档至其他账期。');

            return ['id' => $existing->id, 'duplicate' => true, 'row_count' => $existing->row_count];
        }
        // Bound expanded workbook size; reject external links and macros.
        $zip = new \ZipArchive;
        abort_unless($zip->open($path) === true, 422, '不是有效的 XLSX。');
        try {
            $expanded = 0;
            abort_if($zip->numFiles > 500, 422);
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $e = $zip->statIndex($i);
                $expanded += (int) $e['size'];
                abort_if($expanded > 64 * 1024 * 1024 || preg_match('~(?:externalLinks/|vbaProject)~i', $e['name']), 422, '不支持外部链接或过大的工作簿。');
            }
        } finally {
            $zip->close();
        }
        $reader = IOFactory::createReader('Xlsx');
        $book = $reader->load($path);
        try {
            abort_unless($book->getSheetByName('2026年007-春意跨部门结算单') || collect($book->getSheetNames())->contains(fn ($n) => str_contains($n, '春意跨部门结算单')), 422, '缺少春意结算首页。');
            $cover = collect($book->getAllSheets())->first(fn ($s) => str_contains($s->getTitle(), '春意跨部门结算单'));
            abort_if(str_contains((string) $cover->getCell('B4')->getValue(), '复核稿') || str_ends_with((string) $cover->getCell('G5')->getValue(), '-DRAFT'), 422, 'ERP 试算稿不能作为历史已结算原件归档。');
            $detail = collect($book->getAllSheets())->first(fn ($s) => str_contains($s->getTitle(), '财务订单明细'));
            abort_unless($detail && $detail->getHighestDataRow() <= 10002, 422, '缺少财务订单明细或行数超限。');
            $headers = $detail->rangeToArray('A1:W1', null, false, false)[0];
            $order = array_search('订单号', $headers, true);
            $track = array_search('运单编码', $headers, true);
            $qty = array_search('数量', $headers, true);
            $sku = array_search('sku', $headers, true);
            abort_if($order === false || $track === false || $qty === false || $sku === false, 422, '账单明细列不匹配。');
            $rows = [];
            for ($i = 2; $i <= $detail->getHighestDataRow(); $i++) {
                $c = $detail->getCell([$order + 1, $i]);
                $raw = $c->getValue();
                if ($raw === null || trim((string) $raw) === '') {
                    continue;
                }
                // Totals have no SKU/quantity. Never guess long numeric identifiers.
                $n = $detail->getCell([$qty + 1, $i])->getValue();
                $p = $detail->getCell([$sku + 1, $i])->getValue();
                if (blank($p) || ! is_numeric($n) || (float) $n <= 0) {
                    continue;
                }
                abort_unless($c->getDataType() === DataType::TYPE_STRING, 422, '订单号必须是原始文本，避免 Excel 长编号精度丢失。第 '.$i.' 行');
                $o = trim((string) $raw);
                $tc = $detail->getCell([$track + 1, $i]);
                $t = trim((string) $tc->getValue());
                abort_unless(preg_match('/^[A-Za-z0-9._-]{1,128}$/D', $o) && ($t === '' || ($tc->getDataType() === DataType::TYPE_STRING && preg_match('/^[A-Za-z0-9._-]{1,128}$/D', $t))), 422, '订单号或运单号无法精确识别，第 '.$i.' 行。');
                $rows[] = ['source_row' => $i, 'order_no' => $o, 'tracking_no' => $t ?: null];
            }
            abort_unless(count($rows) > 0, 422, '没有可归档订单。');
        } finally {
            $book->disconnectWorksheets();
        }

        return DB::transaction(function () use ($file, $hash, $month, $actor, $rows) {
            // Serialize all archive submissions for the same canonical partner.
            DB::table('order_collaboration_partners')->where('code', 'CHUNYI')->lockForUpdate()->firstOrFail();
            $existing = DB::table('chunyi_bill_archives')->where('source_hash', $hash)->lockForUpdate()->first();
            if ($existing) {
                abort_unless($existing->billing_month === $month, 409);

                return ['id' => $existing->id, 'duplicate' => true, 'row_count' => $existing->row_count];
            }
            $orders = [];
            $tracks = [];
            $duplicates = 0;
            $prior = DB::table('chunyi_bill_archive_rows')->where(function ($q) use ($rows) {
                $q->whereIn('order_no', array_unique(array_column($rows, 'order_no')))->orWhereIn('tracking_no', array_values(array_filter(array_unique(array_column($rows, 'tracking_no')))));
            })->get(['order_no', 'tracking_no']);
            foreach ($prior as $r) {
                $orders[$r->order_no] = true;
                if ($r->tracking_no) {
                    $tracks[$r->tracking_no] = true;
                }
            }
            foreach ($rows as $r) {
                if (isset($orders[$r['order_no']]) || ($r['tracking_no'] && isset($tracks[$r['tracking_no']]))) {
                    $duplicates++;
                }
                $orders[$r['order_no']] = true;
                if ($r['tracking_no']) {
                    $tracks[$r['tracking_no']] = true;
                }
            }
            $disk = Storage::disk('local');
            $key = 'chunyi-bill-archives/'.$hash.'.xlsx';
            if (! $disk->exists($key)) {
                abort_unless($disk->putFileAs('chunyi-bill-archives', $file, $hash.'.xlsx'), 503);
            }
            abort_unless(hash_equals($hash, hash_file('sha256', $disk->path($key))), 409);
            $id = DB::table('chunyi_bill_archives')->insertGetId(['billing_month' => $month, 'source_hash' => $hash, 'original_name' => mb_substr(basename($file->getClientOriginalName()), 0, 255), 'row_count' => count($rows), 'duplicate_count' => $duplicates, 'uploaded_by' => $actor, 'created_at' => now(), 'updated_at' => now()]);
            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('chunyi_bill_archive_rows')->insert(array_map(fn ($r) => ['archive_id' => $id, ...$r], $chunk));
            }

            return ['id' => $id, 'duplicate' => false, 'row_count' => count($rows), 'duplicate_count' => $duplicates];
        }, 3);
    }

    public function matches(?string $order, ?string $tracking): array
    {
        if (blank($order) && blank($tracking)) {
            return [];
        }

        return DB::table('chunyi_bill_archive_rows as r')->join('chunyi_bill_archives as a', 'a.id', '=', 'r.archive_id')->where(function ($q) use ($order, $tracking) {
            if (filled($order)) {
                $q->orWhere('r.order_no', trim($order));
            }
            if (filled($tracking)) {
                $q->orWhere('r.tracking_no', trim($tracking));
            }
        })->orderBy('a.billing_month')->distinct()->pluck('a.billing_month')->all();
    }

    public function download(int $id)
    {
        $a = DB::table('chunyi_bill_archives')->where('id', $id)->firstOrFail();
        $disk = Storage::disk('local');
        $key = 'chunyi-bill-archives/'.$a->source_hash.'.xlsx';
        abort_unless($disk->exists($key) && hash_equals($a->source_hash,hash_file('sha256',$disk->path($key))),409);

        return $disk->download($key,$a->original_name,['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
