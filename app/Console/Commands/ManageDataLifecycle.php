<?php

namespace App\Console\Commands;

use App\Modules\Backup\Application\DatabaseLifecycleHealth;
use App\Modules\Backup\Application\DataLifecycleArchiveStore;
use App\Modules\Backup\Application\DataLifecycleService;
use Illuminate\Console\Command;
use Throwable;

final class ManageDataLifecycle extends Command
{
    protected $signature = 'erp:data-lifecycle
        {--table=all : Explicit policy table}
        {--limit=500 : Maximum rows per policy, 1-500}
        {--apply : Archive and delete only a verified exact preview}
        {--expect= : Preview SHA256}
        {--scheduled : Run configured bounded maintenance and record health}
        {--scope= : Inspect or restore an archived order/run/global scope}
        {--restore : Restore exact originals into isolated SQLite only}';

    protected $description = 'Read-only data lifecycle preview by default; verified private dual archive before bounded cleanup.';

    public function handle(DataLifecycleService $service, DataLifecycleArchiveStore $store, DatabaseLifecycleHealth $health): int
    {
        $table = (string) $this->option('table');
        $limit = (int) $this->option('limit');
        $scheduled = (bool) $this->option('scheduled');
        $apply = (bool) $this->option('apply');
        $scope = $this->option('scope');
        try {
            if ($scope !== null) {
                if ($table === 'all' || $scheduled || $apply) {
                    throw new \RuntimeException('Choose one archive scope.');
                }
                $rows = $store->readScope($table, (string) $scope);
                $this->line(json_encode(['table' => $table, 'scope' => $scope, 'verified_rows' => count($rows),
                    'restored' => $this->option('restore') ? $service->restoreToIsolatedDatabase($table, (string) $scope) : null], JSON_THROW_ON_ERROR));

                return self::SUCCESS;
            }
            if ($this->option('restore') || ($apply && ($scheduled || $table === 'all'))) {
                throw new \RuntimeException('Explicit apply requires one policy table and exact token.');
            }
            if ($scheduled && ! config('data_lifecycle.schedule_enabled')) {
                return self::SUCCESS;
            }
            $tables = $table === 'all' ? DataLifecycleArchiveStore::TABLES : [$table];
            $results = [];
            foreach ($tables as $name) {
                $plan = $service->preview($name, $limit);
                $result = ['table' => $name, 'cutoff' => $plan['cutoff'], 'candidate_batch' => $plan['count'], 'token' => $plan['token']];
                if ($apply || ($scheduled && config('data_lifecycle.apply_enabled'))) {
                    $result += $service->apply($name, $apply ? (string) $this->option('expect') : $plan['token'], $limit);
                }
                $results[] = $result;
                $this->line(json_encode($result, JSON_THROW_ON_ERROR));
            }
            if ($scheduled) {
                $health->record($results, config('data_lifecycle.apply_enabled') ? 'apply' : 'preview');
            }

            return self::SUCCESS;
        } catch (Throwable $exception) {
            report($exception);
            $this->error('DATA_LIFECYCLE_FAILED: no unverified archive may be deleted.');
            if ($scheduled) {
                try {
                    $health->record($results ?? [], 'failed');
                } catch (Throwable $ignored) {
                    report($ignored);
                }
            }

            return self::FAILURE;
        }
    }
}
