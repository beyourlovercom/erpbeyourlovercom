<?php

namespace App\Modules\Backup\Experience\Console\Commands;

use App\Modules\Backup\Application\LocalRestoreWorkflow;
use App\Modules\Backup\Application\InterruptedRestoreRecovery;
use App\Modules\Backup\Application\LocalRestoreJournal;
use App\Modules\Backup\Application\SyntheticRestoreTarget;
use App\Modules\Backup\Application\RestoreFailure;
use App\Modules\Backup\Application\RestoreState;
use Illuminate\Console\Command;

/** Host-local synthetic worker. Consumes an existing single-use approved run only. */
final class RunLocalRestoreOnceCommand extends Command
{
    protected $signature = 'backup:local-restore-once {run?} {--wait=0 : Seconds to wait for an approved queued run}';
    protected $description = 'Consume an approved isolated synthetic local restore run.';

    public function handle(LocalRestoreWorkflow $workflow, LocalRestoreJournal $journal, SyntheticRestoreTarget $target, InterruptedRestoreRecovery $recovery): int
    {
        try {
            $target->identity();
            $id = $this->argument('run');
            $deadline = microtime(true) + max(0, min(120, (int) $this->option('wait')));
            while ($id === null) {
                $interrupted = $journal->interruptedId();
                if ($interrupted !== null) {
                    $this->line($recovery->recover($interrupted));
                    return self::SUCCESS;
                }
                $id = $journal->queuedId();
                if ($id !== null) break;
                $journal->assertNoInterruptedRestore();
                if (microtime(true) >= $deadline) return self::SUCCESS;
                usleep(500000);
            }
            $run = $workflow->executeQueued((string) $id);
            $this->line($run->state->value.($run->errorCode ? ':'.$run->errorCode : ''));
            return $run->state === RestoreState::Completed ? self::SUCCESS : self::FAILURE;
        } catch (RestoreFailure $e) {
            $this->error($e->reasonCode);
            return self::FAILURE;
        } catch (\Throwable) {
            $this->error('restore_worker_failed');
            return self::FAILURE;
        }
    }
}

