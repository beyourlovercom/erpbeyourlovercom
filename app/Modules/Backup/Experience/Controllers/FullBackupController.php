<?php

namespace App\Modules\Backup\Experience\Controllers;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Backup\Application\BackupArtifactData;
use App\Modules\Backup\Application\BackupEngineService;
use App\Modules\Backup\Application\BackupRunData;
use App\Modules\Backup\Application\BackupState;
use App\Modules\Backup\Application\BackupType;
use App\Modules\Backup\Application\ManifestBuilder;
use App\Modules\Backup\Application\Contracts\BackupRepository;
use App\Modules\Backup\Experience\Jobs\CreateBackupJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final readonly class FullBackupController
{
    public function __construct(private BackupRepository $repository) {}

    public function index(): JsonResponse
    {
        $this->requireEnabled();
        $runs = array_filter($this->repository->recentRuns(50), $this->isManualFull(...));
        return response()->json(['runs' => array_values(array_map($this->row(...), $runs))])
            ->header('Cache-Control', 'no-store, private');
    }

    public function create(Request $request, BackupEngineService $engine, AuditRecorder $audit, ManifestBuilder $manifest): JsonResponse
    {
        $this->requireEnabled();
        $encoded = config('backup.encryption.key');
        abort_unless(is_string($encoded) && strlen((string) base64_decode($encoded, true)) === 32, 503, '完整备份尚未配置。');
        abort_unless($manifest->gitSha() !== 'unknown', 503, '备份版本信息尚未配置。');
        $run = $engine->create(BackupType::Full, (int) $request->user()->id);
        try {
            $run = $this->repository->updateRun($run->id, ['metadata' => [...$run->metadata, 'origin' => 'manual_full']]);
            $audit->record(AuditActor::user($request->user(), AuditSource::Web), 'backup.full.requested', 'backup_run', $run->id);
            Bus::dispatch((new CreateBackupJob($run->id))->onConnection('backup_manual')->onQueue('backup-manual'));
        } catch (\Throwable) {
            $this->repository->updateRun($run->id, ['state' => BackupState::Failed, 'error_code' => 'backup_queue_failed', 'error_message' => 'Backup could not be queued.', 'completed_at' => now()]);
            return response()->json(['message' => '未确认备份任务已创建，请检查记录。'], 503);
        }
        return response()->json(['run' => $this->row($run)], 202)->header('Cache-Control', 'no-store, private');
    }

    public function download(Request $request, int $runId, AuditRecorder $audit): BinaryFileResponse
    {
        $this->requireEnabled();
        $run = $this->repository->findRun($runId);
        abort_unless($run && $this->isManualFull($run), 404);
        $artifact = $this->artifact($run);
        abort_unless($artifact !== null, 404);
        $path = $this->confinedFile($artifact);
        abort_unless($path !== null, 404);
        $checksum = hash_file('sha256', $path);
        abort_unless(is_string($checksum) && hash_equals($artifact->checksum, $checksum), 503, '备份文件校验失败。');
        $audit->record(AuditActor::user($request->user(), AuditSource::Web), 'backup.full.download', 'backup_run', $run->id,
            after: ['bytes' => $artifact->size, 'sha256' => $artifact->checksum]);
        return response()->download($path, basename($path), [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'no-store, private, no-transform',
            'X-Content-Type-Options' => 'nosniff',
            'X-Backup-SHA256' => $artifact->checksum,
        ]);
    }

    private function requireEnabled(): void
    {
        abort_unless(config('backup.manual.enabled') === true, 404);
    }

    private function isManualFull(BackupRunData $run): bool
    {
        return $run->backupType === BackupType::Full && ($run->metadata['origin'] ?? null) === 'manual_full';
    }

    private function artifact(BackupRunData $run): ?BackupArtifactData
    {
        if (! in_array($run->state, [BackupState::Ready, BackupState::Verified], true)) return null;
        $matches = array_values(array_filter($this->repository->artifactsForRun($run->id),
            fn (BackupArtifactData $a): bool => $a->runId === $run->id && $a->kind === 'encrypted' && $a->encrypted && $a->size > 0 && preg_match('/^[a-f0-9]{64}$/D', $a->checksum) === 1));
        return count($matches) === 1 ? $matches[0] : null;
    }

    private function confinedFile(BackupArtifactData $artifact): ?string
    {
        $configured = (string) config('backup.storage.workspace');
        $absolute = str_starts_with($configured, '/') || preg_match('~^[A-Za-z]:[\\\\/]~', $configured) === 1;
        $root = realpath($absolute ? $configured : base_path($configured));
        $path = realpath($artifact->path);
        if ($root === false || $path === false || dirname($path) !== $root || is_link($artifact->path) || ! is_file($path)
            || ! preg_match('/^byl-erp-full-\\d{8}-\\d{6}(?:-\\d+)?\\.tar\\.zst\\.enc$/D', basename($path))
            || filesize($path) !== $artifact->size) return null;
        return $path;
    }

    private function row(BackupRunData $run): array
    {
        $artifact = $this->artifact($run);
        $path = $artifact ? $this->confinedFile($artifact) : null;
        return ['id' => $run->id, 'state' => $run->state->value, 'createdAt' => $run->createdAt?->toIso8601String(),
            'filename' => $path ? basename($path) : null, 'size' => $path ? $artifact->size : null,
            'downloadable' => $path !== null, 'error' => $run->state === BackupState::Failed ? '备份失败，请检查配置及任务记录。' : null];
    }
}

