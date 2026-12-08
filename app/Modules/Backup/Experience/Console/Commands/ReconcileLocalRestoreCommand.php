<?php

namespace App\Modules\Backup\Experience\Console\Commands;

use App\Modules\Backup\Application\InterruptedRestoreRecovery;
use App\Modules\Backup\Application\RestoreFailure;
use Illuminate\Console\Command;

/** Host-local reconciliation: registered only in the existing synthetic environment. */
final class ReconcileLocalRestoreCommand extends Command
{
    protected $signature = 'backup:local-restore-reconcile {run}';
    protected $description = 'Reconcile an interrupted isolated synthetic restore at a verified safe boundary.';

    public function handle(InterruptedRestoreRecovery $recovery): int
    {
        try {
            $this->line($recovery->recover((string) $this->argument('run')));
            return self::SUCCESS;
        } catch (RestoreFailure $e) {
            $this->error($e->reasonCode);
            return self::FAILURE;
        } catch (\Throwable) {
            $this->error('restore_reconciliation_failed');
            return self::FAILURE;
        }
    }
}

