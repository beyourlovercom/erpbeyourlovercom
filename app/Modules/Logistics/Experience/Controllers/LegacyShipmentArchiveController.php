<?php

namespace App\Modules\Logistics\Experience\Controllers;

use App\Modules\Logistics\Application\HistoricalImport\LegacyShipmentArchive;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class LegacyShipmentArchiveController
{
    public function __construct(private readonly LegacyShipmentArchive $archive) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        abort_unless(LegacyShipmentArchive::available() && LegacyShipmentArchive::canView($user), 403);
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'batch' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', Rule::in([20, 50, 100])],
        ]);
        $search = trim((string) ($data['q'] ?? ''));
        $batch = isset($data['batch']) ? (int) $data['batch'] : null;
        $manage = LegacyShipmentArchive::canManage($user);
        abort_if($batch !== null && ! $manage, 403);
        $summary = $batch !== null ? $this->archive->batchSummary($batch, $user) : null;
        $batches = $manage ? DB::table(LegacyShipmentArchive::BATCHES)->orderByDesc('id')->limit(30)
            ->get(['id', 'filename', 'state', 'row_count', 'created_at'])->all() : [];
        return Inertia::render('Logistics/LegacyArchive', [
            'rows' => $this->archive->browse($user, $search, $batch, (int) ($data['per_page'] ?? 50)),
            'filters' => ['q' => $search, 'batch' => $batch, 'per_page' => (int) ($data['per_page'] ?? 50)],
            'batch' => $summary, 'batches' => $batches, 'canManage' => $manage,
            'previewEnabled' => $manage && config('logistics.legacy_archive_preview_enabled', false),
            'commitEnabled' => $manage && config('logistics.legacy_archive_commit_enabled', false),
        ]);
    }

    public function preview(Request $request): RedirectResponse
    {
        abort_unless(LegacyShipmentArchive::canManage($request->user()), 403);
        $request->validate(['file' => ['required', 'file', 'mimes:xlsx', 'max:65536'], 'evidence_only' => ['sometimes','boolean']]);
        $id = $this->archive->preview($request->file('file'), $request->user(), $request->boolean('evidence_only'));
        return redirect()->route('logistics.legacy-archive', ['batch' => $id]);
    }

    public function refresh(Request $request, int $batch): RedirectResponse
    {
        $this->archive->refreshPreview($batch, $request->user());
        return redirect()->route('logistics.legacy-archive', ['batch' => $batch]);
    }

    public function commit(Request $request, int $batch): RedirectResponse
    {
        $data = $request->validate(['manifest_sha256' => ['required','regex:/^[a-f0-9]{64}$/D'], 'confirmation' => ['required','string','max:40']]);
        $this->archive->commit($batch, $data['manifest_sha256'], $data['confirmation'], $request->user());
        return redirect()->route('logistics.legacy-archive', ['batch' => $batch])->with('success', '历史档案已归档，不触发发货。');
    }

    public function rollback(Request $request, int $batch): RedirectResponse
    {
        $data = $request->validate(['manifest_sha256' => ['required','regex:/^[a-f0-9]{64}$/D'], 'confirmation' => ['required','string','max:40']]);
        $this->archive->rollback($batch, $data['manifest_sha256'], $data['confirmation'], $request->user());
        return redirect()->route('logistics.legacy-archive', ['batch' => $batch])->with('success', '该归档批次已撤回，原始历史证据保留。');
    }
}
