<?php

namespace App\Modules\Backup\Application;

use App\Modules\Backup\Application\Contracts\RestoreRollbackExecutor;
use Throwable;

/**
 * Reconcile a dead synthetic worker only after its restore/migration child
 * processes have finished (the persisted health-check boundary). Earlier
 * destructive interruptions remain blocked for host-level reconciliation.
 */
final readonly class InterruptedRestoreRecovery
{
    public function __construct(
        private LocalRestoreJournal $journal,
        private SyntheticRestoreTarget $target,
        private RestoreRollbackExecutor $rollback,
        private RestoreKeyPreflight $keys,
    ) {}

    public function recover(string $id): string
    {
        return $this->journal->exclusive(function () use ($id): string {
            $identity = $this->target->identity();
            $events = $this->journal->events($id);
            $last = end($events);
            $queued = array_values(array_filter($events, fn (array $event): bool => ($event['state'] ?? null) === 'queued'));
            $started = array_values(array_filter($events, fn (array $event): bool => ($event['state'] ?? null) === 'starting'));
            $snapshots = array_values(array_filter($events, fn (array $event): bool => ($event['state'] ?? null) === 'restoring'));
            if (count($queued) !== 1 || count($started) !== 1
                || ! hash_equals($identity, (string) ($queued[0]['target'] ?? ''))
                || ! hash_equals($identity, (string) ($started[0]['target'] ?? ''))) {
                throw new RestoreFailure('restore_reconciliation_target_mismatch');
            }
            $this->journal->assertNoInterruptedRestore($id);
            $state = $last['state'] ?? null;
            if (in_array($state, ['starting','downloading','verifying','decrypting','compatible'], true)
                && count($snapshots) === 0) {
                $this->journal->append($id, ['state'=>'failed','error'=>'restore_interrupted_before_mutation']);
                return 'failed';
            }
            // Do not assume a killed PHP process killed its mysql/tar child.
            // Only the recorded health-check boundary proves earlier calls returned.
            if ($state !== 'health_checking' || count($snapshots) !== 1) {
                throw new RestoreFailure('restore_interrupted_manual_reconciliation_required');
            }
            $event = $snapshots[0];
            $m = $event['metadata'] ?? [];
            $uuid = $m['pre_restore_snapshot_run_uuid'] ?? null;
            $runUuid = $event['run_uuid'] ?? null;
            if (! is_string($uuid) || preg_match('/^[a-f0-9-]{36}$/D', $uuid) !== 1
                || ! is_string($runUuid) || $runUuid !== ($last['run_uuid'] ?? null)) {
                throw new RestoreFailure('restore_snapshot_evidence_invalid');
            }
            $file = $m['pre_restore_snapshot_path'] ?? null;
            $sha = $m['pre_restore_snapshot_sha256'] ?? null;
            $size = $m['pre_restore_snapshot_size'] ?? null;
            $root = realpath(RestoreWorkspacePath::configured());
            $path = is_string($file) ? realpath($file) : false;
            if ($root === false || $path === false || is_link($file) || ! is_file($path)
                || ! RestoreWorkspacePath::contains($path, $root)
                || ! str_ends_with($path, '.tar.zst.enc')
                || ! is_int($size) || $size < 1 || filesize($path) !== $size
                || ! is_string($sha) || preg_match('/^[a-f0-9]{64}$/D', $sha) !== 1
                || ! hash_equals($sha, (string) hash_file('sha256', $path))) {
                throw new RestoreFailure('restore_snapshot_evidence_invalid');
            }
            $this->keys->assertConfigured();
            $snapshot = new BackupRunData(0, $uuid, BackupType::PreRestore, BackupState::Verified, metadata:[
                'pre_restore_artifact_path'=>$path,
                'pre_restore_artifact_size'=>$size,
                'pre_restore_artifact_sha256'=>$sha,
            ]);
            $this->journal->append($id, ['state'=>'reconciling','run_uuid'=>$runUuid,'target'=>$identity,'metadata'=>$m]);
            try {
                // Existing rollback executor independently authenticates and validates the snapshot.
                $this->rollback->rollback($snapshot, RestoreMode::Full);
                $this->journal->append($id, ['state'=>'rolled_back','run_uuid'=>$runUuid,'error'=>'restore_worker_interrupted']);
                return 'rolled_back';
            } catch (Throwable) {
                $this->journal->append($id, ['state'=>'failed','run_uuid'=>$runUuid,'error'=>'rollback_failed']);
                throw new RestoreFailure('rollback_failed');
            }
        });
    }
}

