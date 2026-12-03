<?php

namespace App\Modules\B2b\Experience\Controllers;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\B2b\Application\OriginalXlsxPriceExport;
use App\Modules\B2b\Application\PriceBookService;
use App\Modules\B2b\Application\PriceListReader;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductParameterSubmission;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class SourceWorkbookController
{
    private function guard(Request $r, bool $write = false): void
    {
        abort_unless($r->user()->can('b2b.view') && (! $write || $r->user()->can('b2b.operate')), 403);
    }

    private function row(int $id): object
    {
        return DB::table('b2b_source_workbooks')->where('id', $id)->first() ?? abort(404);
    }

    private function summary(object $row): array
    {
        $preview = json_decode($row->preview, true, flags: JSON_THROW_ON_ERROR);

        return ['id' => $row->id, 'brand' => $row->brand, 'filename' => $row->filename, 'extension' => $row->extension,
            'sha256' => $row->sha256, 'size_bytes' => $row->size_bytes, 'created_at' => $row->created_at,
            'rows' => count($preview['rows']), 'matched' => count(array_filter($preview['rows'], fn ($r) => $r['product_id'] !== null)),
            'issues' => count($preview['issues'])];
    }

    public function index(Request $r)
    {
        $this->guard($r);

        return response()->json(['versions' => DB::table('b2b_source_workbooks')->orderByDesc('id')->limit(100)->get()->map(fn ($v) => $this->summary($v))])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $r, PriceListReader $reader, PriceBookService $prices)
    {
        $this->guard($r, true);
        $d = $r->validate(['brand' => 'required|in:BYL,MOMONII', 'file' => 'required|file|extensions:xls,xlsx|max:40960']);
        $file = $d['file'];
        $preview = $reader->read($file);
        $extension = strtolower($file->getClientOriginalExtension());
        $filename = mb_substr(basename(str_replace('\\', '/', $file->getClientOriginalName())), 0, 255);
        $filename = preg_replace('/[\x00-\x1F\x7F]/u', '', $filename);
        $existing = DB::table('b2b_source_workbooks')->where('brand', $d['brand'])->where('sha256', $preview['sha256'])->first();
        if ($existing) {
            return response()->json(['version' => $this->summary($existing)]);
        }
        $path = 'b2b-source-workbooks/'.Str::uuid().'.'.$extension;
        $disk = Storage::disk('local');
        $stream = fopen($file->getRealPath(), 'rb');
        try {
            abort_unless($stream && $disk->put($path, $stream), 500, '原件保存失败。');
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
        try {
            $id = DB::transaction(function () use ($r, $d, $file, $preview, $extension, $filename, $path, $prices) {
                $id = DB::table('b2b_source_workbooks')->insertGetId(['brand' => $d['brand'], 'filename' => $filename, 'extension' => $extension,
                    'sha256' => $preview['sha256'], 'size_bytes' => $file->getSize(), 'storage_path' => $path,
                    'preview' => json_encode($preview, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'uploaded_by' => $r->user()->id, 'created_at' => now(), 'updated_at' => now()]);
                $book = DB::table('b2b_price_books')->where('identity_key', 'standard')->firstOrFail();
                $prices->record($r->user(), 'source_workbook_uploaded', $book->id, null, ['source_version_id' => $id, 'brand' => $d['brand'], 'sha256' => $preview['sha256']]);

                return $id;
            });
        } catch (\Throwable $e) {
            $disk->delete($path);
            throw $e;
        }

        return response()->json(['version' => $this->summary($this->row($id))], 201);
    }

    public function show(Request $r, int $version)
    {
        $this->guard($r);
        $v = $this->row($version);

        return response()->json(['version' => $this->summary($v), 'preview' => json_decode($v->preview, true, flags: JSON_THROW_ON_ERROR)])->header('Cache-Control', 'private, no-store');
    }

    public function download(Request $r, int $version)
    {
        $this->guard($r);
        $v = $this->row($version);
        $disk = Storage::disk('local');
        abort_unless($disk->exists($v->storage_path) && hash_file('sha256', $disk->path($v->storage_path)) === $v->sha256, 409, '原始文件完整性检查失败。');

        return $disk->download($v->storage_path, $v->filename, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function downloadUpdated(Request $r, int $version, PriceBookService $prices, OriginalXlsxPriceExport $exporter)
    {
        $this->guard($r);
        $v = $this->row($version);
        abort_unless($v->extension === 'xlsx', 422, 'XLS 原格式保真尚未验收，暂仅支持下载原件。');
        $disk = Storage::disk('local');
        abort_unless($disk->exists($v->storage_path) && hash_file('sha256', $disk->path($v->storage_path)) === $v->sha256, 409);
        $book = DB::table('b2b_price_books')->where('identity_key', 'standard')->firstOrFail();
        $approved = $prices->revision($book);
        abort_unless($approved, 409, '尚无已审核标准价表。');
        $current = collect($approved->payload['rows'])->keyBy('product_id');
        $preview = json_decode($v->preview, true, flags: JSON_THROW_ON_ERROR);
        $updates = [];
        foreach ($preview['rows'] as $source) {
            if (! $source['product_id']) {
                continue;
            }
            $row = $current->get($source['product_id']);
            if (! $row || mb_strtolower($row['sku']) !== mb_strtolower($source['sku'])) {
                continue;
            }
            if (! Product::query()->businessCatalog()->where('is_active', true)->whereKey($row['product_id'])->where('sku', $row['sku'])->exists()) {
                continue;
            }
            foreach (['msrp', 'wholesale_price', 'distributor_price'] as $field) {
                if ($row[$field] === $source[$field]) {
                    continue;
                }
                abort_unless(isset($source['price_cells'][$field]), 409, '旧原件版本缺少坐标，请上传新版本。');
                $updates[$source['source_sheet']][$source['price_cells'][$field]] = $row[$field];
            }
        }
        $path = tempnam(sys_get_temp_dir(), 'erp-b2b-xlsx-');
        abort_unless($path, 500);
        try {
            if ($updates) {
                $exporter->write($disk->path($v->storage_path), $path, $updates);
            } else {
                abort_unless(copy($disk->path($v->storage_path), $path), 500);
            }

            return response()->download($path, $v->filename, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'])->deleteFileAfterSend(true);
        } catch (\Throwable $e) {
            @unlink($path);
            throw $e;
        }
    }

    public function submit(Request $r, int $version, PriceBookService $prices)
    {
        $this->guard($r, true);
        $v = $this->row($version);
        $input = $r->validate(['base_revision_id' => 'present|nullable|integer|min:1', 'rows' => 'required|array|min:1|max:500', 'rows.*.index' => 'required|integer|min:0|distinct', 'rows.*.product_id' => 'required|integer|min:1|distinct', 'include_parameters' => 'sometimes|boolean']);
        $preview = json_decode($v->preview, true, flags: JSON_THROW_ON_ERROR);
        $book = DB::table('b2b_price_books')->where('identity_key', 'standard')->firstOrFail();
        $approved = $prices->revision($book);
        abort_unless((string) $approved?->id === (string) $input['base_revision_id'], 409, '标准价表已更新，请刷新。');
        $rows = collect($approved?->payload['rows'] ?? [])->keyBy('product_id');
        $includeParameters = (bool) ($input['include_parameters'] ?? false);
        abort_if($includeParameters && ! $r->user()->can('products.operate'), 403);
        $measurements = [];

        foreach ($input['rows'] as $selection) {
            $source = $preview['rows'][$selection['index']] ?? abort(422, '原件行不存在。');
            $p = Product::query()->businessCatalog()->where('is_active', true)->findOrFail($selection['product_id']);
            abort_unless($source['product_id'] === (int) $p->id && mb_strtolower($source['sku']) === mb_strtolower($p->sku), 422, '仅允许当前唯一精确匹配的商品；其他行需要人工映射审核。');
            $previous = $rows->get($p->id, []);
            $row = array_intersect_key($source, array_flip(['msrp', 'wholesale_price', 'distributor_price', 'specifications', 'features']));
            foreach (['specifications', 'features'] as $field) {
                if (empty($row[$field]) && isset($previous[$field])) {
                    $row[$field] = $previous[$field];
                }
            }
            $rows->put($p->id, array_merge($previous, $row, ['product_id' => $p->id]));
            if ($includeParameters && ! empty($source['measurement_candidates'])) {
                $measurements[$p->id] = $source['measurement_candidates'];
            }

        }
        $revision = DB::transaction(function () use ($r, $prices, $book, $input, $rows, $version, $measurements) {
            $rev = $prices->submit($r->user(), $book->id, ['base_revision_id' => $input['base_revision_id'], 'currency' => 'USD', 'rows' => $rows->values()->all(), 'warehouse_ids' => []]);
            $prices->record($r->user(), 'source_workbook_submitted', $book->id, null, ['source_version_id' => $version, 'revision_id' => $rev, 'selections' => $input['rows']]);

            foreach ($measurements as $productId => $fields) {
                $record = ProductParameterSubmission::query()->create([
                    'product_id' => $productId, 'task_id' => null, 'created_by' => $r->user()->id,
                    'status' => 'submitted', 'measurements' => $fields, 'accessories' => [],
                    'notes' => 'B2B 原件参数候选 · 文件版本 '.$version.' · 价表审核版本 '.$rev,
                    'submitted_at' => now(),
                ]);
                app(AuditRecorder::class)->record(AuditActor::user($r->user(), AuditSource::Web),
                    'product.parameter_submission.submitted', ProductParameterSubmission::class, $record->id,
                    after: ['product_id' => $productId, 'fields' => array_keys($fields)],
                    reason: 'b2b_source_workbook_review_submission');
            }

            return $rev;
        });

        return response()->json(['revision_id' => $revision], 201);
    }
}
