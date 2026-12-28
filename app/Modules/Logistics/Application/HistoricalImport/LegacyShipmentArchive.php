<?php

namespace App\Modules\Logistics\Application\HistoricalImport;

use App\Modules\Identity\Application\DealerAccountAccess;
use App\Modules\Kol\Application\KolScope;
use App\Modules\Orders\Application\KolOrderAccessScope;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Historical evidence only. Every write is confined to the two archive tables. */
final class LegacyShipmentArchive
{
    public const BATCHES = 'logistics_legacy_archive_batches';
    public const ROWS = 'logistics_legacy_archive_rows';
    private const FIELDS = [
        'order_no' => 'source_order_no', 'tracking' => 'source_tracking_raw',
        'status' => 'source_status_raw', 'warehouse' => 'source_warehouse_raw',
        'carrier' => 'source_carrier_raw', 'input_time' => 'source_input_time_raw',
        'sku' => 'source_sku_raw', 'quantity' => 'source_quantity_raw',
    ];

    public function __construct(private readonly HistoricalShipmentXlsxReader $reader) {}

    public static function available(): bool
    {
        return Schema::hasTable(self::BATCHES) && Schema::hasTable(self::ROWS);
    }

    public static function canView($user): bool
    {
        return $user && $user->is_active && ! DealerAccountAccess::external($user)
            && ! KolOrderAccessScope::isKolOnly($user)
            && ($user->can('logistics.view') || $user->can('system.permissions.manage'));
    }

    public static function canManage($user): bool
    {
        return self::canView($user) && $user->can('logistics.operate')
            && $user->can('system.permissions.manage');
    }

    private function guard($user, string $gate): void
    {
        abort_unless(self::available() && self::canManage($user), 403);
        abort_unless(config('logistics.legacy_archive_'.$gate.'_enabled', false), 403, '历史档案写入开关尚未授权。');
    }

    private static function key($value): string
    {
        $str = strtoupper(trim((string) $value));
        return in_array($str, ['', '-', '--', '/', '0', 'NA', 'N/A', 'NONE', 'NULL', '无', '待定', '未填写'], true) ? '' : $str;
    }

    private static function hash(array $data): string
    {
        return hash('sha256', json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /** Exact aliases and exact tracking only; never join based on fuzzy strings or one-sided evidence. */
    private function catalog(): array
    {
        $aliases = []; $tracking = []; $visible = []; $kolPairs = [];
        $activeKols = array_fill_keys(DB::table('kols')->whereNull('archived_at')->pluck('id')->map(fn ($id) => (int) $id)->all(), true);
        $add = static function (array &$index, $key, $id): void {
            $k = self::key($key);
            if ($k !== '') $index[$k][(int) $id] = true;
        };
        foreach (DB::table('orders')->select('id', 'erp_order_id', 'internal_order_number', 'external_order_number', 'deleted_at', 'archived_at', 'fulfillment_parent_id', 'kol_id', 'order_kind')->cursor() as $order) {
            $visible[(int) $order->id] = ['active' => $order->deleted_at === null && $order->archived_at === null, 'parent' => (int) $order->fulfillment_parent_id, 'kol_id' => (int) $order->kol_id, 'kind' => (string) $order->order_kind];
            foreach (['erp_order_id', 'internal_order_number', 'external_order_number'] as $field) $add($aliases, $order->$field, $order->id);
        }
        foreach (DB::table('order_external_references')->select('order_id', 'reference')->cursor() as $ref) $add($aliases, $ref->reference, $ref->order_id);
        foreach ([['logistics_historical_order_materialization_rows','logistics_historical_order_materialization_batches','materialization_batch_id'], ['logistics_historical_rescue_order_projection_rows','logistics_historical_rescue_order_projection_batches','projection_batch_id']] as [$rows,$batches,$fk]) {
            foreach (DB::table($rows.' as hr')->join($batches.' as hb','hb.id','=','hr.'.$fk)->where('hb.status','applied')->whereNotNull('hr.order_id')->select('hr.order_id','hr.source_order_no')->cursor() as $r) $add($aliases,$r->source_order_no,$r->order_id);
        }
        foreach (['shipments', 'shipment_attempts'] as $table)
            foreach (DB::table($table)->select('order_id', 'tracking_number')->cursor() as $r) $add($tracking, $r->tracking_number, $r->order_id);
        foreach ($visible as $id => $status) {
            if (! $status['active'] || ($status['parent'] && ! ($visible[$status['parent']]['active'] ?? false))) unset($visible[$id]);
        }
        // The separately verified historical KOL ledger is an exact pair source, never a fuzzy identity index.
        if (Schema::hasTable('kol_historical_collaboration_archives')) {
            foreach (DB::table('kol_historical_collaboration_archives')->select('kol_id', 'order_number', 'tracking_number')->cursor() as $row) {
                $o = self::key($row->order_number); $t = self::key($row->tracking_number); $kid = (int) $row->kol_id;
                if ($o !== '' && preg_match('/^[A-Z0-9][A-Z0-9-]{7,63}$/D', $t) && isset($activeKols[$kid]))
                    $kolPairs[self::hash([$o, $t])][$kid] = true;
            }
        }
        return [$aliases, $tracking, $visible, $kolPairs, $activeKols];
    }

    private function classify(array $row, array $catalog): array
    {
        [$aliases, $tracking, $visible, $kolPairs, $activeKols] = $catalog;
        $order = self::key($row['source_order_no']);
        $track = self::key($row['source_tracking_raw']);
        $ids = array_keys($aliases[$order] ?? []); $tids = array_keys($tracking[$track] ?? []);
        $link = null;
        if ($track === '' && $order === '') $kind = 'missing_order_and_tracking';
        elseif ($track === '') $kind = 'missing_tracking';
        elseif ($order === '') $kind = 'missing_order';
        elseif (! preg_match('/^[A-Z0-9][A-Z0-9-]{7,63}$/D', $track)) $kind = 'tracking_requires_review';
        elseif (count($ids) === 1 && count($tids) === 1 && $ids[0] === $tids[0] && isset($visible[$ids[0]])) {
            $kind = 'exact_order_tracking'; $link = (int) $ids[0];
        } elseif (count($ids) === 1 && count($tids) === 0) $kind = 'order_only_review';
        elseif (count($ids) === 0 && count($tids) === 1) $kind = 'tracking_only_review';
        elseif (count($ids) === 0 && count($tids) === 0) $kind = 'unmatched';
        else $kind = 'identity_conflict';
        $historical = $order !== '' && preg_match('/^[A-Z0-9][A-Z0-9-]{7,63}$/D', $track)
            ? array_keys($kolPairs[self::hash([$order, $track])] ?? []) : [];
        $kolCandidates = array_fill_keys($historical, true); $kolLink = null; $kolKind = 'unmatched';
        $orderKol = null; $orderContradiction = false;
        // Even when only one side matches, independently known conflicting KOL facts must not be ignored.
        if ($historical !== []) foreach (array_unique(array_merge($ids, $tids)) as $candidate) {
            if (!isset($visible[$candidate])) continue;
            $o = $visible[$candidate]; $p = $o['parent'] ? ($visible[$o['parent']] ?? null) : null;
            foreach ([(int) $o['kol_id'], (int) ($p['kol_id'] ?? 0)] as $known) {
                if ($known && !in_array($known,$historical,true)) { $kolCandidates[$known] = true; $orderContradiction = true; }
            }
        }
        if ($link !== null) {
            $o = $visible[$link]; $parent = $o['parent'] ? ($visible[$o['parent']] ?? null) : null;
            $ko = (int) $o['kol_id']; $kp = (int) ($parent['kol_id'] ?? 0);
            foreach ([$ko, $kp] as $k) if ($k) $kolCandidates[$k] = true;
            $orderKol = $kp ?: $ko;
            $orderContradiction = $orderContradiction || ($kp && $ko && $kp !== $ko)
                || ($orderKol && !isset($activeKols[$orderKol]))
                || (!$orderKol && $historical !== [] && ($parent['kind'] ?? $o['kind']) !== 'kol_fulfillment');
        }
        if ($kind === 'identity_conflict' || count($kolCandidates) > 1 || $orderContradiction) {
            if ($kolCandidates !== []) $kolKind = 'identity_conflict';
        } elseif ($orderKol && isset($activeKols[$orderKol])) {
            $kolLink = $orderKol; $kolKind = 'exact_order_kol';
        } elseif (count($historical) === 1 && !in_array($kind, ['missing_order_and_tracking','missing_tracking','missing_order','tracking_requires_review','identity_conflict'], true)) {
            $kolLink = (int) $historical[0]; $kolKind = 'exact_history_kol';
        }
        return ['match_kind' => $kind, 'matched_order_id' => $link, 'order_candidates' => count($ids), 'tracking_candidates' => count($tids),
            'matched_kol_id' => $kolLink, 'kol_match_kind' => $kolKind, 'kol_candidates' => count($kolCandidates)];
    }

    private function committedEvidence(?int $excluded = null): array
    {
        $query = DB::table(self::ROWS.' as r')->join(self::BATCHES.' as b', 'b.id', '=', 'r.batch_id')->where('b.state', 'committed');
        if ($excluded !== null) $query->where('b.id', '!=', $excluded);
        return array_fill_keys($query->distinct()->pluck('r.evidence_hash')->all(), true);
    }

    private function prepare(array $rows, ?int $excluded = null, bool $evidenceOnly = false): array
    {
        usort($rows, fn ($a, $b) => (int) $a['source_row_number'] <=> (int) $b['source_row_number']);
        $catalog = $this->catalog();
        $seen = $this->committedEvidence($excluded);
        $out = []; $numbers = [];
        foreach ($rows as $r) {
            $n = (int) $r['source_row_number'];
            abort_if($n < 2 || isset($numbers[$n]), 422, '来源行号重复或无效。');
            $numbers[$n] = true;
            $raw = [];
            foreach (self::FIELDS as $source => $dest) {
                $value = $r[$source] ?? null;
                abort_if($value !== null && (! is_string($value) || strlen($value) > 8192), 422, '源字段过长，不进行截断。');
                $raw[$dest] = $value;
            }
            $hash = self::hash($raw);
            $duplicate = isset($seen[$hash]); $seen[$hash] = true;
            $match = $this->classify($raw, $catalog);
            if ($evidenceOnly) $match = array_replace($match, ['match_kind' => 'source_variant_review', 'matched_order_id' => null, 'matched_kol_id' => null, 'kol_match_kind' => 'source_variant_review']);
            $out[] = ['source_row_number' => $n, ...$raw, 'evidence_hash' => $hash, 'duplicate_evidence' => $duplicate, ...$match];
        }
        usort($out, fn ($a, $b) => $a['source_row_number'] <=> $b['source_row_number']);
        return $out;
    }

    public function preview(UploadedFile $file, $user, bool $evidenceOnly = false): int
    {
        $this->guard($user, 'preview');
        $path = $file->getRealPath();
        $sha = is_string($path) ? hash_file('sha256', $path) : false;
        abort_unless(is_string($sha), 422, '无法读取文件校验值。');
        $existing = DB::table(self::BATCHES)->where('source_sha256', $sha)->first();
        if ($existing) { abort_unless((bool) $existing->evidence_only === $evidenceOnly, 409, '该文件已有其他模式的批次。'); return (int) $existing->id; }
        $raw = $this->reader->parse($file);
        abort_if(count($raw) === 0 || count($raw) > 25000, 422, '历史档案行数不支持。');
        $rows = $this->prepare($raw, null, $evidenceOnly);
        return DB::transaction(function () use ($file, $sha, $rows, $user, $evidenceOnly): int {
            $existing = DB::table(self::BATCHES)->where('source_sha256', $sha)->lockForUpdate()->first();
            if ($existing) { abort_unless((bool) $existing->evidence_only === $evidenceOnly, 409, '该文件已有其他模式的批次。'); return (int) $existing->id; }
            $now = now();
            $id = DB::table(self::BATCHES)->insertGetId([
                'filename' => mb_substr(basename($file->getClientOriginalName()), 0, 250),
                'source_sha256' => $sha, 'manifest_sha256' => self::hash($rows),
                'state' => 'preview', 'row_count' => count($rows), 'evidence_only' => $evidenceOnly, 'created_by' => $user->getAuthIdentifier(),
                'created_at' => $now, 'updated_at' => $now,
            ]);
            foreach (array_chunk($rows, 150) as $chunk) DB::table(self::ROWS)->insert(array_map(fn ($r) => ['batch_id' => $id, ...$r, 'created_at' => $now, 'updated_at' => $now], $chunk));
            return $id;
        });
    }

    /** Commit is a state transition on the archive batch only. No order, shipment or event writes. */
    public function commit(int $id, string $sha, string $confirmation, $user): void
    {
        $this->guard($user, 'commit');
        DB::transaction(function () use ($id, $sha, $confirmation, $user): void {
            $batch = DB::table(self::BATCHES)->where('id', $id)->lockForUpdate()->first();
            abort_unless($batch, 404);
            abort_unless(hash_equals($batch->manifest_sha256, $sha) && $confirmation === 'ARCHIVE-'.substr($sha, 0, 12), 422, '审批校验值不匹配。');
            if ($batch->state === 'committed') return;
            abort_unless($batch->state === 'preview', 409, '该批次不可提交。');
            $raw = DB::table(self::ROWS)->where('batch_id', $id)->orderBy('source_row_number')->get()->map(function ($r) {
                $row = ['source_row_number' => (int) $r->source_row_number];
                foreach (self::FIELDS as $source => $dest) $row[$source] = $r->$dest;
                return $row;
            })->all();
            $fresh = $this->prepare($raw, $id, (bool) $batch->evidence_only);
            abort_unless(count($fresh) === (int) $batch->row_count && hash_equals(self::hash($fresh), $sha), 409, '源证据或 ERP 关联已变化，请重新生成预览。');
            DB::table(self::BATCHES)->where('id', $id)->where('state', 'preview')->update(['state' => 'committed', 'committed_by' => $user->getAuthIdentifier(), 'committed_at' => now(), 'updated_at' => now()]);
        });
    }

    public function refreshPreview(int $id, $user): void
    {
        $this->guard($user, 'preview');
        DB::transaction(function () use ($id): void {
            $batch = DB::table(self::BATCHES)->where('id', $id)->lockForUpdate()->first();
            abort_unless($batch, 404); abort_unless($batch->state === 'preview', 409);
            $raw = DB::table(self::ROWS)->where('batch_id', $id)->orderBy('source_row_number')->get()->map(function ($r) {
                $row = ['source_row_number' => (int) $r->source_row_number];
                foreach (self::FIELDS as $source => $dest) $row[$source] = $r->$dest;
                return $row;
            })->all();
            $fresh = $this->prepare($raw, $id, (bool) $batch->evidence_only);
            foreach ($fresh as $r) DB::table(self::ROWS)->where('batch_id', $id)->where('source_row_number', $r['source_row_number'])->update([...$r, 'updated_at' => now()]);
            DB::table(self::BATCHES)->where('id', $id)->update(['manifest_sha256' => self::hash($fresh), 'updated_at' => now()]);
        });
    }

    public function rollback(int $id, string $sha, string $confirmation, $user): void
    {
        $this->guard($user, 'commit');
        DB::transaction(function () use ($id, $sha, $confirmation, $user): void {
            $batch = DB::table(self::BATCHES)->where('id', $id)->lockForUpdate()->first();
            abort_unless($batch, 404);
            abort_unless(hash_equals($batch->manifest_sha256, $sha) && $confirmation === 'ROLLBACK-'.substr($sha, 0, 12), 422, '回滚审批校验值不匹配。');
            if ($batch->state === 'rolled_back') return;
            abort_unless($batch->state === 'committed', 409, '该批次未正式归档。');
            DB::table(self::BATCHES)->where('id', $id)->where('state', 'committed')->update(['state' => 'rolled_back', 'rolled_back_by' => $user->getAuthIdentifier(), 'rolled_back_at' => now(), 'updated_at' => now()]);
        });
    }

    private static function like(string $search): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
    }

    private static function fieldsFilter($q, string $search, array $columns): void
    {
        $like = self::like($search);
        $q->where(function ($sub) use ($columns, $like): void {
            foreach ($columns as $column) $sub->orWhereRaw("$column LIKE ? ESCAPE '!'", [$like]);
        });
    }

    /** Correlated search stays inside the already ACL-scoped canonical order query. */
    public static function addOrderSearch($q, $user, string $search): void
    {
        if (! self::available() || ! self::canView($user) || $search === '') return;
        $q->orWhereExists(function ($sub) use ($search): void {
            $sub->selectRaw('1')->from(self::ROWS.' as legacy')
                ->join(self::BATCHES.' as legacy_batch', 'legacy_batch.id', '=', 'legacy.batch_id')
                ->where('legacy_batch.state', 'committed')->where('legacy.match_kind', 'exact_order_tracking')
                ->whereColumn('legacy.matched_order_id', 'orders.id');
            self::fieldsFilter($sub, $search, ['legacy.source_order_no','legacy.source_tracking_raw','legacy.source_sku_raw']);
        });
    }

    private function browseQuery(string $search, $user, ?int $batch = null)
    {
        $q = DB::table(self::ROWS.' as r')->join(self::BATCHES.' as b', 'b.id', '=', 'r.batch_id')
            ->leftJoin('orders as o', 'o.id', '=', 'r.matched_order_id')
            ->leftJoin('orders as parent', 'parent.id', '=', 'o.fulfillment_parent_id')
            ->leftJoin('kols as k', 'k.id', '=', 'r.matched_kol_id');
        if ($batch === null) $q->where('b.state', 'committed'); else $q->where('b.id', $batch);
        if ($search !== '') $q->where(function ($sub) use ($search, $user): void {
            self::fieldsFilter($sub, $search, ['r.source_order_no','r.source_tracking_raw','r.source_sku_raw','r.source_warehouse_raw']);
            if ($user->can('orders.view')) $sub->orWhere(function ($linked) use ($search): void {
                $linked->where('r.match_kind','exact_order_tracking')->whereNotNull('o.id')->whereNull('o.deleted_at')->whereNull('o.archived_at')->whereNull('parent.deleted_at')->whereNull('parent.archived_at');
                $linked->where(function ($q) use ($search): void {
                    self::fieldsFilter($q, $search, ['o.erp_order_id','o.external_order_number','o.internal_order_number']);
                    if (filter_var($search, FILTER_VALIDATE_EMAIL)) {
                        $email = strtolower(trim($search));
                        $q->orWhereExists(fn ($a) => $a->selectRaw('1')->from('order_addresses as oa')
                            ->whereColumn('oa.order_id', 'o.id')->whereRaw('LOWER(TRIM(oa.email)) = ?', [$email]))
                          ->orWhereExists(fn ($c) => $c->selectRaw('1')->from('customers as c')
                            ->whereColumn('c.id', 'o.customer_id')->whereRaw('LOWER(TRIM(c.email)) = ?', [$email]));
                    }
                });
            });
            if ($user->can('kol.view') && filter_var($search, FILTER_VALIDATE_EMAIL)) {
                $sub->orWhere(function ($linked) use ($search, $user): void {
                    $linked->whereIn('r.kol_match_kind', ['exact_order_kol','exact_history_kol'])
                        ->whereNotNull('k.id')->whereNull('k.archived_at')->whereRaw('LOWER(TRIM(k.contact_email)) = ?', [strtolower(trim($search))]);
                    if (! KolScope::isAllScope($user)) $linked->where('k.owner_id', (int) $user->getAuthIdentifier());
                });
            }
        });
        return $q->select('r.*', 'b.filename', 'b.state as batch_state',
            'o.erp_order_id', 'o.internal_order_number', 'o.deleted_at as order_deleted_at', 'o.archived_at as order_archived_at',
            'parent.deleted_at as parent_deleted_at', 'parent.archived_at as parent_archived_at',
            'k.id as kol_record_id', 'k.display_name as kol_name', 'k.owner_id as kol_owner_id', 'k.archived_at as kol_archived_at');
    }

    private function projection($r, $user): array
    {
        $link = $r->match_kind === 'exact_order_tracking' && $r->matched_order_id && $user->can('orders.view')
            && ! $r->order_deleted_at && ! $r->order_archived_at && ! $r->parent_deleted_at && ! $r->parent_archived_at;
        $kolLink = $user->can('kol.view') && in_array($r->kol_match_kind, ['exact_order_kol','exact_history_kol'], true)
            && $r->kol_record_id && !$r->kol_archived_at
            && (KolScope::isAllScope($user) || (int) $r->kol_owner_id === (int) $user->getAuthIdentifier());
        return ['id' => (int) $r->id, 'source_row_number' => (int) $r->source_row_number, 'source_order_no' => $r->source_order_no,
            'source_tracking_raw' => $r->source_tracking_raw, 'source_status_raw' => $r->source_status_raw,
            'source_warehouse_raw' => $r->source_warehouse_raw, 'source_carrier_raw' => $r->source_carrier_raw,
            'source_input_time_raw' => $r->source_input_time_raw, 'source_sku_raw' => $r->source_sku_raw,
            'source_quantity_raw' => $r->source_quantity_raw, 'filename' => $r->filename, 'match_kind' => $r->match_kind,
            'duplicate_evidence' => (bool) $r->duplicate_evidence, 'batch_state' => $r->batch_state,
            'order_number' => $link ? ($r->erp_order_id ?: $r->internal_order_number ?: '#'.$r->matched_order_id) : null,
            'order_url' => $link ? '/orders/'.$r->matched_order_id : null,
            'kol_name' => $kolLink ? $r->kol_name : null,
            'kol_url' => $kolLink ? route('kol.library.show', ['kol' => $r->matched_kol_id], false) : null,
            'kol_match_kind' => $user->can('kol.view') && KolScope::isAllScope($user) ? $r->kol_match_kind : ($kolLink ? $r->kol_match_kind : null)];
    }

    public function browse($user, string $search, ?int $batch, int $perPage): array
    {
        abort_unless(self::available() && self::canView($user), 403);
        if ($batch !== null) abort_unless(self::canManage($user), 403);
        return $this->browseQuery($search, $user, $batch)->orderByDesc('r.id')->paginate($perPage)->withQueryString()
            ->through(fn ($r) => $this->projection($r, $user))->toArray();
    }

    public function masterResults($user, string $search): ?array
    {
        if (! self::available() || ! self::canView($user)) return null;
        if ($search === '') return ['total' => 0, 'rows' => []];
        $q = $this->browseQuery($search, $user);
        return ['total' => (clone $q)->count(), 'rows' => $q->orderByDesc('r.id')->limit(10)->get()->map(fn ($r) => $this->projection($r, $user))->all()];
    }

    public function batchSummary(int $batch, $user): array
    {
        abort_unless(self::canManage($user), 403);
        $b = DB::table(self::BATCHES)->where('id', $batch)->first();
        abort_unless($b, 404);
        return ['id' => (int) $b->id, 'filename' => $b->filename, 'state' => $b->state, 'source_sha256' => $b->source_sha256,
            'manifest_sha256' => $b->manifest_sha256, 'row_count' => (int) $b->row_count, 'evidence_only' => (bool) $b->evidence_only,
            'groups' => DB::table(self::ROWS)->where('batch_id', $batch)->select('match_kind', DB::raw('COUNT(*) as total'))->groupBy('match_kind')->pluck('total', 'match_kind')->all()];
    }
}
