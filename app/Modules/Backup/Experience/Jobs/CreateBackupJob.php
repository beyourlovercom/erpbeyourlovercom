<?php

namespace App\Modules\Backup\Experience\Jobs;

use App\Modules\Backup\Application\BackupEngineService;
use App\Modules\Backup\Application\BackupState;
use App\Modules\Backup\Application\Contracts\BackupRepository;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

final class CreateBackupJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    public int $tries = 1;
    public int $timeout = 3600;
    public function __construct(public readonly int $runId) {}
    public function handle(BackupEngineService $engine, BackupRepository $repository): void
    {
        $run = $repository->findRun($this->runId);
        if ($run === null || ! self::isRunnable($run->state)) return;
        try {
            $engine->execute($run);
        } catch (\Throwable $e) {
            if (($run->metadata['origin'] ?? null) !== 'manual_full') throw $e;
            $this->markManualFailure($repository);
            throw new \RuntimeException('Manual full backup execution failed.');
        }
    }

    public function failed(?\Throwable $exception): void
    {
        $this->markManualFailure(app(BackupRepository::class));
    }

    private function markManualFailure(BackupRepository $repository): void
    {
        $run = $repository->findRun($this->runId);
        if ($run && ($run->metadata['origin'] ?? null) === 'manual_full'
            && in_array($run->state, [BackupState::Queued, BackupState::Dumping, BackupState::Packaging, BackupState::Checksumming, BackupState::Encrypting], true)) {
            $repository->updateRun($run->id, ['state' => BackupState::Failed, 'error_code' => 'backup_failed', 'error_message' => 'Backup execution failed.', 'completed_at' => now()]);
        }
    }

    public static function isRunnable(BackupState $state): bool
    {
        return $state === BackupState::Queued;
    }
}
