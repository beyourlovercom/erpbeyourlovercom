<?php

namespace App\Modules\Backup\Application;

use Illuminate\Support\Facades\DB;

/** R3-R5 test-only target fence. Real targets are deliberately not eligible. */
final class SyntheticRestoreTarget
{
    public function identity(): string
    {
        if (! app()->environment('testing') || config('backup.restore.synthetic_local_enabled') !== true
            || config('backup.restore.authorization_enabled') !== true) throw new RestoreFailure('restore_target_disabled');
        $connection = DB::connection();
        $config = $connection->getConfig();
        $expected = config('backup.restore.synthetic_datadir');
        $dev = realpath(base_path('dev-tools'));
        $workspace = realpath(RestoreWorkspacePath::configured());
        $appRoot = realpath(base_path());
        if (! is_string($expected) || $dev === false || $workspace === false
            || $appRoot === false || ! RestoreWorkspacePath::contains($workspace, $dev)
            || ($config['driver'] ?? null) !== 'mysql' || ($config['host'] ?? null) !== '127.0.0.1'
            || (int) ($config['port'] ?? 0) !== 3319 || ($config['database'] ?? null) !== 'erp_r345_synthetic'
            || ($config['username'] ?? null) !== 'r345_fixture'
            || ! empty($config['unix_socket']) || ! empty($config['read']) || ! empty($config['write'])
            || ! empty($config['url'])) throw new RestoreFailure('restore_target_mismatch');

        $expected = realpath($expected);
        if ($expected === false || ! RestoreWorkspacePath::contains($expected, $dev)) throw new RestoreFailure('restore_target_mismatch');
        $expectedWorkspace = realpath(dirname($expected).'/backup-workspace');
        if ($expectedWorkspace === false || ! RestoreWorkspacePath::contains($workspace, $expectedWorkspace)
            || ! RestoreWorkspacePath::contains($expectedWorkspace, $workspace)) throw new RestoreFailure('restore_target_mismatch');
        $probe = $connection->selectOne('SELECT DATABASE() AS db_name, @@port AS db_port, @@datadir AS data_dir');
        $actual = realpath((string) ($probe->data_dir ?? ''));
        if (($probe->db_name ?? '') !== 'erp_r345_synthetic' || (int) ($probe->db_port ?? 0) !== 3319
            || $actual === false || ! RestoreWorkspacePath::contains($actual, $expected)
            || ! RestoreWorkspacePath::contains($expected, $actual)) throw new RestoreFailure('restore_target_mismatch');

        $grants = $connection->select('SHOW GRANTS FOR CURRENT_USER');
        if (count($grants) !== 2) throw new RestoreFailure('restore_target_grants_mismatch');
        foreach ($grants as $grant) {
            $line = (string) array_values((array) $grant)[0];
            if (str_starts_with($line, 'GRANT USAGE ON *.* TO ')) continue;
            if (str_starts_with($line, 'GRANT ALL PRIVILEGES ON `erp_r345_synthetic`.* TO ') && ! str_contains($line, 'WITH GRANT OPTION')) continue;
            throw new RestoreFailure('restore_target_grants_mismatch');
        }
        return hash('sha256', json_encode([realpath(base_path()), $actual, 'erp_r345_synthetic', 3319, 'r345_fixture'], JSON_THROW_ON_ERROR));
    }
}

