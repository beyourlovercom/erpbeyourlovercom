<?php

namespace App\Modules\Backup\Application;

use Illuminate\Support\Facades\DB;

/**
 * Read-only candidate identity check for the provisioned Windows target.
 * Not an authorization gate by itself: no HTTP/worker registration here.
 * Host process fencing and an independently reviewed bootstrap are mandatory.
 */
final class FormalRestoreTarget
{
    private const ROOT = 'D:/ERP/local-migration-runtime';
    private const DATABASE = 'erp_migration_local';
    private const USER = 'erp_migration_worker';

    public function identity(): string
    {
        if (PHP_OS_FAMILY !== 'Windows' || ! app()->environment('local-migration')) {
            throw new RestoreFailure('formal_restore_environment_denied');
        }
        $appRoot = realpath(base_path());
        $root = realpath(self::ROOT);
        $data = realpath(self::ROOT.'/formal/mysql-data');
        $workspace = realpath(self::ROOT.'/formal/workspace');
        $configuredWorkspace = realpath(RestoreWorkspacePath::configured());
        if ($appRoot === false || $root === false || $data === false || $workspace === false
            || $configuredWorkspace === false
            || ! self::samePath($workspace, $configuredWorkspace)
            || ! preg_match('~^release-[a-f0-9]{8,40}$~D', basename($appRoot))
            || ! self::samePath(dirname($appRoot), $root)
            || is_link(self::ROOT) || is_link(self::ROOT.'/formal') || is_link(self::ROOT.'/formal/mysql-data')
            || is_link(self::ROOT.'/formal/workspace') || is_link(base_path())) {
            throw new RestoreFailure('formal_restore_path_mismatch');
        }
        $connection = DB::connection();
        $settings = $connection->getConfig();
        self::assertConnection($settings);
        $probe = (array) $connection->selectOne(
            'SELECT DATABASE() AS db_name, @@port AS db_port, @@datadir AS data_dir, '
            .'@@event_scheduler AS event_scheduler, @@local_infile AS local_infile, '
            .'@@secure_file_priv AS secure_file_priv, @@bind_address AS bind_address'
        );
        $actual = realpath((string) ($probe['data_dir'] ?? ''));
        if ($actual === false || ! self::samePath($actual, $data)) {
            throw new RestoreFailure('formal_restore_datadir_mismatch');
        }
        self::assertServer($probe);
        $grants = array_map(static fn ($row): string => (string) array_values((array) $row)[0],
            $connection->select('SHOW GRANTS FOR CURRENT_USER'));
        self::assertGrants($grants);
        return hash('sha256', json_encode([strtolower($appRoot), strtolower($actual), self::DATABASE, 3320, self::USER], JSON_THROW_ON_ERROR));
    }

    /** Read-only first-import boundary; never initialize or change the target. */
    public function assertEmpty(): string
    {
        $identity = $this->identity();
        $row = (array) DB::connection()->selectOne(
            'SELECT (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()) AS tables_count, '
            .'(SELECT COUNT(*) FROM information_schema.routines WHERE routine_schema=DATABASE()) AS routines_count, '
            .'(SELECT COUNT(*) FROM information_schema.events WHERE event_schema=DATABASE()) AS events_count'
        );
        foreach (['tables_count', 'routines_count', 'events_count'] as $name) {
            if (! array_key_exists($name, $row) || (int) $row[$name] !== 0) {
                throw new RestoreFailure('formal_first_target_not_empty');
            }
        }
        foreach (['storage/app/private', 'storage/app/public'] as $name) {
            $path = base_path($name);
            $entries = scandir($path);
            if (is_link($path) || ! is_dir($path) || $entries === false
                || array_diff($entries, ['.', '..', '.gitignore']) !== []
                || (file_exists($path.'/.gitignore') && (! is_file($path.'/.gitignore') || is_link($path.'/.gitignore')))) {
                throw new RestoreFailure('formal_first_storage_not_empty');
            }
        }
        return $identity;
    }

    /** @param array<string,mixed> $settings */
    public static function assertConnection(array $settings): void
    {
        if (($settings['driver'] ?? null) !== 'mysql'
            || ($settings['host'] ?? null) !== '127.0.0.1'
            || (int) ($settings['port'] ?? 0) !== 3320
            || ($settings['database'] ?? null) !== self::DATABASE
            || ($settings['username'] ?? null) !== self::USER
            || ! empty($settings['unix_socket']) || ! empty($settings['read'])
            || ! empty($settings['write']) || ! empty($settings['url'])) {
            throw new RestoreFailure('formal_restore_connection_mismatch');
        }
    }

    public static function assertServer(array $probe): void
    {
        if (($probe['db_name'] ?? null) !== self::DATABASE || (int) ($probe['db_port'] ?? 0) !== 3320
            || ($probe['event_scheduler'] ?? null) !== 'OFF' || (string) ($probe['local_infile'] ?? '') !== '0'
            || ! array_key_exists('secure_file_priv', $probe)
            || ! in_array($probe['secure_file_priv'], [null, 'NULL'], true)
            || ($probe['bind_address'] ?? null) !== '127.0.0.1') {
            throw new RestoreFailure('formal_restore_server_fence_mismatch');
        }
    }

    public static function assertGrants(array $grants): void
    {
        sort($grants, SORT_STRING);
        $expected = [
            'GRANT ALL PRIVILEGES ON `erp_migration_local`.* TO `erp_migration_worker`@`127.0.0.1`',
            'GRANT USAGE ON *.* TO `erp_migration_worker`@`127.0.0.1`',
        ];
        sort($expected, SORT_STRING);
        if ($grants !== $expected) throw new RestoreFailure('formal_restore_grants_mismatch');
    }

    private static function samePath(string $a, string $b): bool
    {
        return strcasecmp(rtrim(str_replace('\\', '/', $a), '/'), rtrim(str_replace('\\', '/', $b), '/')) === 0;
    }
}

