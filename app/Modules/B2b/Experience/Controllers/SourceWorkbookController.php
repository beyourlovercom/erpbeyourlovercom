<?php

namespace App\Modules\B2b\Experience\Controllers;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\B2b\Application\OriginalXlsPriceExport;
use App\Modules\B2b\Application\OriginalXlsxPriceExport;
use App\Modules\B2b\Application\PriceBookService;
use App\Modules\B2b\Application\PriceListReader;
use App\Modules\B2b\Application\SourceWorkbookImages;
use App\Modules\Products\Application\ProductService;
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

    private function resolvedPreview(object $version, bool $includeConflicts = true): array
    {
        $preview = json_decode($version->preview, true, flags: JSON_THROW_ON_ERROR);
        $mappings = DB::table('b2b_source_mappings')->where('source_version_id', $version->id)->get()->keyBy('row_index');
        // Original workbooks are immutable; resolve against the live catalogue on each read.
        $key = fn ($sku) => mb_strtolower(trim((string) $sku));
        $keys = collect($preview['rows'])->pluck('sku')->map($key)->unique()->values();
        $occupied = Product::query()->whereIn(DB::raw('LOWER(TRIM(sku))'), $keys)->pluck('sku')->map($key)->flip();
        $exact = Product::query()->businessCatalog()->where('is_active', true)
            ->whereIn(DB::raw('LOWER(TRIM(sku))'), $keys)->get(['id', 'sku', 'name'])->groupBy(fn ($p) => $key($p->sku));
        // Approved row mappings are durable evidence; reuse only earlier versions of the same brand.
        $history = [];
        $oldMappings = DB::table('b2b_source_mappings as m')
            ->join('b2b_source_workbooks as w', 'w.id', '=', 'm.source_version_id')
            ->where('w.brand', $version->brand)->where('w.id', '<', $version->id)
            ->where('m.state', 'approved')->get(['m.*', 'w.preview']);
        foreach ($oldMappings as $old) {
            $oldRow = json_decode($old->preview, true, flags: JSON_THROW_ON_ERROR)['rows'][$old->row_index] ?? null;
            if ($oldRow && $keys->contains($key($oldRow['sku']))) {
                $history[$key($oldRow['sku'])][] = $old;
            }
        }
        $productIds = $exact->flatten(1)->pluck('id')
            ->merge($mappings->where('state', 'approved')->pluck('product_id'))
            ->merge(collect($history)->flatten(1)->pluck('product_id'))->filter()->unique()->values();
        $products = Product::query()->businessCatalog()->where('is_active', true)->whereIn('id', $productIds)->get(['id', 'sku', 'name'])->keyBy('id');
        $plan = [];
        $historical = [];
        foreach ($preview['rows'] as $index => $source) {
            $mapping = $mappings->get($index);
            $matches = $exact->get($key($source['sku']), collect());
            $candidate = null;
            if ($mapping && $mapping->state === 'approved') {
                $p = $products->get($mapping->product_id);
                if ($p && $p->sku === $mapping->product_sku && ($matches->isEmpty() || ($matches->count() === 1 && $matches->first()->id === $p->id))) {
                    $candidate = $p;
                }
            } elseif (! $mapping) {
                if ($matches->count() === 1 && (! $source['product_id'] || $source['product_id'] === (int) $matches->first()->id)) {
                    $candidate = $matches->first();
                } elseif ($matches->isEmpty() && ! $source['product_id'] && ! $occupied->has($key($source['sku']))) {
                    $prior = collect($history[$key($source['sku'])] ?? []);
                    $identities = $prior->map(fn ($m) => $m->product_id.':'.$m->product_sku)->unique();
                    if ($identities->count() === 1) {
                        $m = $prior->first();
                        $p = $products->get($m->product_id);
                        if ($p && $p->sku === $m->product_sku) {
                            $candidate = $p;
                            $historical[$index] = $m;
                        }
                    }
                }
            }
            $plan[$index] = $candidate;
        }
        $counts = collect($plan)->filter()->countBy(fn ($p) => $p->id);
        $book = DB::table('b2b_price_books')->where('identity_key', 'standard')->firstOrFail();
        $revision = app(PriceBookService::class)->revision($book);
        $markup = $revision?->payload['terms']['dropshipping_markup'] ?? PriceBookService::DEFAULT_DROPSHIPPING_MARKUP;
        $published = collect();
        $measurements = collect();
        if ($includeConflicts) {
            $published = collect($revision?->payload['rows'] ?? [])->keyBy('product_id');
            $measurements = ProductParameterSubmission::query()->whereIn('product_id', $productIds)->where('status', 'approved')->orderByDesc('reviewed_at')->orderByDesc('id')->get(['product_id', 'measurements'])->groupBy('product_id');
        }
        $resolved = [];
        foreach ($preview['rows'] as $index => &$source) {
            $mapping = $mappings->get($index);
            $source['mapping'] = $mapping ? ['state' => $mapping->state, 'product_id' => $mapping->product_id, 'product_sku' => $mapping->product_sku, 'reason' => $mapping->reason, 'review_note' => $mapping->review_note] : null;
            $product = $plan[$index];
            if ($product && $counts->get($product->id) !== 1) {
                $product = null;
            }
            $source['can_create'] = ! $product && ! $mapping && ! $source['product_id']
                && ! $occupied->has($key($source['sku'])) && empty($history[$key($source['sku'])]);
            $source['match_method'] = $product ? (isset($historical[$index]) ? 'history' : ($mapping ? 'manual' : 'exact')) : null;
            $source['product_id'] = $product?->id;
            $source['name'] = $product?->name;
            $source['resolved_sku'] = $product?->sku;
            $source['dropshipping_price'] = PriceBookService::dropshippingPrice($source['distributor_price'], $markup);
            $priceRow = $product ? $published->get($product->id) : null;
            $source['approved_prices'] = $priceRow && PriceBookService::catalogueBrand($priceRow) === $version->brand ? array_intersect_key($priceRow, array_flip(['msrp', 'wholesale_price', 'distributor_price'])) : [];
            $source['parameter_conflicts'] = [];
            if ($includeConflicts && $product && ! empty($source['measurement_candidates'])) {
                $confirmed = [];
                foreach ($measurements->get($product->id, []) as $record) {
                    foreach ($record->measurements ?? [] as $field => $value) {
                        if ($value !== null && $value !== '') {
                            $confirmed[$field] ??= $value;
                        }
                    }
                }
                foreach ($source['measurement_candidates'] as $field => $value) {
                    if (isset($confirmed[$field]) && (string) $confirmed[$field] !== (string) $value) {
                        $source['parameter_conflicts'][$field] = ['current' => $confirmed[$field], 'incoming' => $value];
                    }
                }
            }
            if ($product) {
                $resolved[$source['source_sheet'].':'.$source['source_row']] = true;
            }
        }
        unset($source);
        $preview['issues'] = array_values(array_filter($preview['issues'], fn ($issue) => ! isset($resolved[$issue['sheet'].':'.$issue['row']])));

        foreach ($preview['rows'] as $source) {
            if (! $source['product_id'] && ! collect($preview['issues'])->contains(fn ($i) => $i['sheet'] === $source['source_sheet'] && $i['row'] === $source['source_row'])) {
                $preview['issues'][] = ['sheet' => $source['source_sheet'], 'row' => $source['source_row'], 'sku' => $source['sku'], 'reason' => '当前商品身份未唯一匹配，请人工核对。'];
            }
        }

        return $preview;
    }

    public function map(Request $r, int $version, PriceBookService $prices)
    {
        $this->guard($r, true);
        $d = $r->validate(['index' => 'required|integer|min:0', 'product_id' => 'required|integer|min:1', 'reason' => 'required|string|min:8|max:1000']);

        return DB::transaction(function () use ($r, $version, $d, $prices) {
            $v = DB::table('b2b_source_workbooks')->where('id', $version)->lockForUpdate()->first() ?? abort(404);
            $raw = json_decode($v->preview, true, flags: JSON_THROW_ON_ERROR);
            $source = $raw['rows'][$d['index']] ?? abort(422, '原件行不存在或价格无效。');
            $live = $this->resolvedPreview($v, false);
            abort_if($live['rows'][$d['index']]['product_id'], 422, '原件已有有效匹配，不允许另行映射。');
            $p = Product::query()->businessCatalog()->where('is_active', true)->findOrFail($d['product_id']);
            $exact = Product::query()->businessCatalog()->where('is_active', true)->whereRaw('LOWER(TRIM(sku)) = ?', [mb_strtolower(trim($source['sku']))])->pluck('id');
            abort_if($exact->isNotEmpty() && ($exact->count() !== 1 || (int) $exact->first() !== (int) $p->id), 422, '存在精确 SKU 或身份冲突，禁止映射至其他商品。');
            abort_if(collect($live['rows'])->contains(fn ($row) => $row['product_id'] === (int) $p->id), 422, '该产品已在本原件中精确匹配，禁止重复。');
            $existing = DB::table('b2b_source_mappings')->where('source_version_id', $version)->where('row_index', $d['index'])->first();
            abort_if($existing && $existing->state !== 'rejected', 409, '该行已有待审或已批准映射。');
            abort_if(DB::table('b2b_source_mappings')->where('source_version_id', $version)->where('product_id', $p->id)->where('row_index', '!=', $d['index'])->exists(), 409, '该产品已有其他原件行映射。');
            $values = ['product_id' => $p->id, 'product_sku' => $p->sku, 'state' => 'approved', 'reason' => $d['reason'], 'submitted_by' => $r->user()->id, 'reviewed_by' => $r->user()->id, 'review_note' => 'B2B 负责人直接确认', 'updated_at' => now()];
            if ($existing) {
                DB::table('b2b_source_mappings')->where('id', $existing->id)->update($values);
            } else {
                DB::table('b2b_source_mappings')->insert([...$values, 'source_version_id' => $version, 'row_index' => $d['index'], 'created_at' => now()]);
            }
            $book = DB::table('b2b_price_books')->where('identity_key', 'standard')->firstOrFail();
            $prices->record($r->user(), 'source_mapping_confirmed', $book->id, null, ['source_version_id' => $version, 'index' => $d['index'], 'product_id' => $p->id, 'reason' => $d['reason']]);

            return response()->json(['ok' => true], 201);
        });
    }

    public function createProduct(Request $r, int $version, ProductService $products, PriceBookService $prices)
    {
        $this->guard($r, true);
        abort_unless($r->user()->can('products.operate'), 403);
        $d = $r->validate(['index' => 'required|integer|min:0', 'name' => 'required|string|max:255']);

        return DB::transaction(function () use ($r, $version, $d, $products, $prices) {
            $v = DB::table('b2b_source_workbooks')->where('id', $version)->lockForUpdate()->first() ?? abort(404);
            $source = $this->resolvedPreview($v, false)['rows'][$d['index']] ?? abort(422);
            abort_unless($source['can_create'], 409, '已有商品或历史身份冲突，请先核对。');
            abort_if(trim($d['name']) === '', 422, '请填写商品名称。');
            $sku = trim($source['sku']);
            abort_if(Product::query()->whereRaw('LOWER(TRIM(sku)) = ?', [mb_strtolower($sku)])->exists(), 409, 'SKU 已存在，请重新匹配。');
            try {
                $p = $products->createManual(['sku' => $sku, 'name' => trim($d['name']), 'brand' => $v->brand === 'BYL' ? 'BEYOURLOVER' : 'MOMONII', 'is_active' => true]);
            } catch (\RuntimeException $e) {
                abort(422, $e->getMessage());
            }
            $book = DB::table('b2b_price_books')->where('identity_key', 'standard')->firstOrFail();
            $prices->record($r->user(), 'source_product_created', $book->id, null, ['source_version_id' => $version, 'index' => $d['index'], 'product_id' => $p->id, 'sku' => $sku]);

            return response()->json(['product_id' => $p->id], 201);
        });
    }

    public function reviewMapping(Request $r, int $version, PriceBookService $prices)
    {
        $this->guard($r, true);
        $d = $r->validate(['index' => 'required|integer|min:0', 'approve' => 'required|boolean', 'note' => 'required|string|max:1000']);

        return DB::transaction(function () use ($r, $version, $d, $prices) {
            DB::table('b2b_source_workbooks')->where('id', $version)->lockForUpdate()->firstOrFail();
            $m = DB::table('b2b_source_mappings')->where('source_version_id', $version)->where('row_index', $d['index'])->lockForUpdate()->first() ?? abort(404);
            abort_unless($m->state === 'pending', 409);
            if ($d['approve']) {
                abort_unless(Product::query()->businessCatalog()->where('is_active', true)->whereKey($m->product_id)->where('sku', $m->product_sku)->exists(), 409, '商品身份已变化。');
            }
            DB::table('b2b_source_mappings')->where('id', $m->id)->update(['state' => $d['approve'] ? 'approved' : 'rejected', 'reviewed_by' => $r->user()->id, 'review_note' => $d['note'], 'updated_at' => now()]);
            $book = DB::table('b2b_price_books')->where('identity_key', 'standard')->firstOrFail();
            $prices->record($r->user(), 'source_mapping_reviewed', $book->id, ['state' => $m->state], ['source_version_id' => $version, 'index' => $d['index'], 'product_id' => $m->product_id, 'approved' => $d['approve'], 'note' => $d['note']]);

            return response()->json(['ok' => true]);
        });
    }

    private function summary(object $row): array
    {
        $preview = $this->resolvedPreview($row, false);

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
            $images = app(SourceWorkbookImages::class)->extract($file->getRealPath(), $extension, $path.'.images', $preview['rows']);
            foreach ($preview['rows'] as &$row) {
                $row['images'] = $images[$row['source_sheet']][$row['source_row']] ?? [];
            }
            unset($row);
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
            $disk->deleteDirectory($path.'.images');
            throw $e;
        }

        return response()->json(['version' => $this->summary($this->row($id))], 201);
    }

    public function show(Request $r, int $version)
    {
        $this->guard($r);
        $v = $this->row($version);

        return response()->json(['version' => $this->summary($v), 'preview' => $this->resolvedPreview($v)])->header('Cache-Control', 'private, no-store');
    }

    public function image(Request $r, int $version, int $image)
    {
        $this->guard($r);
        $v = $this->row($version);
        $preview = json_decode($v->preview, true, flags: JSON_THROW_ON_ERROR);
        $known = collect($preview['rows'])->flatMap(fn ($row) => $row['images'] ?? [])->contains(fn ($item) => (string) $item['id'] === (string) $image);
        abort_unless($known, 404);
        $disk = Storage::disk('local');
        $path = $v->storage_path.'.images/'.$image.'.jpg';
        abort_unless($disk->exists($path), 404);

        return response($disk->get($path), 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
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
        abort_unless(in_array($v->extension, ['xls', 'xlsx'], true), 422);
        $disk = Storage::disk('local');
        abort_unless($disk->exists($v->storage_path) && hash_file('sha256', $disk->path($v->storage_path)) === $v->sha256, 409);
        $book = DB::table('b2b_price_books')->where('identity_key', 'standard')->firstOrFail();
        $approved = $prices->revision($book);
        abort_unless($approved, 409, '尚无已审核标准价表。');
        $current = collect($approved->payload['rows'])->keyBy('product_id');
        $preview = $this->resolvedPreview($v);
        $updates = [];
        foreach ($preview['rows'] as $source) {
            if (! $source['product_id']) {
                continue;
            }
            $row = $current->get($source['product_id']);
            if (! $row || $row['sku'] !== $source['resolved_sku'] || PriceBookService::catalogueBrand($row) !== $v->brand) {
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
                ($v->extension === 'xls' ? app(OriginalXlsPriceExport::class) : $exporter)->write($disk->path($v->storage_path), $path, $updates);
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
        $preview = $this->resolvedPreview($v);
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
            abort_unless($source['product_id'] === (int) $p->id && $source['resolved_sku'] === $p->sku, 422, '仅允许当前精确匹配或已确认的映射。');
            $previous = $rows->get($p->id, []);
            $row = array_intersect_key($source, array_flip(['msrp', 'wholesale_price', 'distributor_price', 'specifications', 'features']));
            foreach (['specifications', 'features'] as $field) {
                if (empty($row[$field]) && isset($previous[$field])) {
                    $row[$field] = $previous[$field];
                }
            }
            if (($previous['msrp_source'] ?? 'manual') === 'www') {
                $row['msrp'] = $previous['msrp'];
            }
            $rows->put($p->id, array_merge($previous, $row, ['product_id' => $p->id, 'catalogue_brand' => $v->brand]));
            if ($includeParameters && ! empty($source['measurement_candidates'])) {
                $measurements[$p->id] = $source['measurement_candidates'];
            }

        }
        $revision = DB::transaction(function () use ($r, $prices, $book, $input, $rows, $version, $measurements) {
            $rev = $prices->submit($r->user(), $book->id, ['base_revision_id' => $input['base_revision_id'], 'currency' => 'USD', 'rows' => $rows->values()->all(), 'warehouse_ids' => []]);
            $prices->record($r->user(), 'source_workbook_published', $book->id, null, ['source_version_id' => $version, 'revision_id' => $rev, 'selections' => $input['rows']]);

            foreach ($measurements as $productId => $fields) {
                $record = ProductParameterSubmission::query()->create([
                    'product_id' => $productId, 'task_id' => null, 'created_by' => $r->user()->id,
                    'status' => 'submitted', 'measurements' => $fields, 'accessories' => [],
                    'notes' => 'B2B 原件参数候选 · 文件版本 '.$version.' · 价表发布版本 '.$rev,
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
