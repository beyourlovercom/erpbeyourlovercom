<?php

namespace App\Modules\Backup\Application;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use App\Modules\Backup\Infrastructure\LocalRestoreSource;

/** Candidate local workflow. All actual mutation remains test-target fenced. */
final readonly class LocalRestoreWorkflow
{
    public function __construct(private LocalRestoreUpload $upload, private LocalRestoreJournal $journal, private SyntheticRestoreTarget $target) {}

    public function stage(UploadedFile $file, int $actor, string $session): array
    {
        $target = $this->target->identity();
        return $this->upload->stage($file, $actor, hash('sha256', $session), $target);
    }

    public function approve(string $id, string $sha, int $actor, string $session): array
    {
        return $this->journal->exclusive(function () use ($id, $sha, $actor, $session) {
            $target = $this->target->identity();
            $this->journal->assertNoInterruptedRestore();
            $events = $this->journal->events($id);
            $last = end($events);
            if (($last['state'] ?? null) !== 'compatible' || ($last['actor'] ?? null) !== $actor
                || ! hash_equals((string) ($last['session'] ?? ''), hash('sha256', $session))
                || ! hash_equals((string) ($last['sha256'] ?? ''), $sha)
                || ! hash_equals((string) ($last['target'] ?? ''), $target)
                || ($last['expires_at'] ?? 0) < now()->timestamp) throw new RestoreFailure('restore_approval_invalid');
            $this->journal->append($id, ['state'=>'queued','actor'=>$actor,'sha256'=>$sha,'target'=>$target,
                'expires_at'=>now()->timestamp+300]);
            return ['id'=>$id,'state'=>'queued'];
        });
    }

    public function status(string $id, int $actor): array
    {
        $this->target->identity();
        $events = $this->journal->events($id);
        if (($events[0]['actor'] ?? null) !== $actor) throw new RestoreFailure('restore_operator_forbidden');
        $last = end($events);
        return ['id'=>$id,'state'=>$last['state'],'error'=>$last['error'] ?? null];
    }

    public function executeQueued(string $id): RestoreRunData
    {
        return $this->journal->exclusive(function () use ($id) {
            $target = $this->target->identity();
            $this->journal->assertNoInterruptedRestore($id);
            $events = $this->journal->events($id);
            $last = end($events);
            if (($last['state'] ?? null) !== 'queued' || ! hash_equals((string) ($last['target'] ?? ''), $target)) {
                throw new RestoreFailure('restore_approval_invalid');
            }
            $actor = User::find($last['actor'] ?? 0);
            if (! $actor || $actor->is_active !== true || ! $actor->can('backup.view') || ! $actor->can('backup.manage')
                || ! $actor->can('backup.restore') || ($last['expires_at'] ?? 0) < now()->timestamp) {
                $this->journal->append($id, ['state'=>'failed','error'=>'restore_approval_expired_or_revoked']);
                throw new RestoreFailure('restore_approval_expired_or_revoked');
            }
            $path = RestoreWorkspacePath::configured().'/incoming-'.$id.'/source.tar.zst.enc';
            $this->journal->append($id, ['state'=>'starting','target'=>$target]);
            // Bind local source for this orchestration only.
            $orchestrator = app()->makeWith(RestoreOrchestrator::class, ['source'=>new LocalRestoreSource]);
            $observer = function (RestoreRunData $run) use ($id, $target): void {
                // Check identity again before snapshot and before the destructive step.
                if (in_array($run->state, [RestoreState::Snapshotting, RestoreState::Restoring], true)
                    && ! hash_equals($target, $this->target->identity())) throw new RestoreFailure('restore_target_mismatch');
                $this->journal->append($id, ['state'=>$run->state->value,'run_uuid'=>$run->runUuid,
                    'metadata'=>$run->metadata,'error'=>$run->errorCode]);
            };
            return $orchestrator->execute(new RestoreRequest($path, $last['sha256'], RestoreMode::Full, $actor->id), $observer, true);
        });
    }
}

