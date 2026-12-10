<?php

namespace App\Modules\Backup\Infrastructure;

use App\Modules\Backup\Application\ApiCredentialRestoreProtection;
use App\Modules\Backup\Application\Contracts\DatabaseRestorer;
use App\Modules\Shell\Application\ApiProtection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class MysqlDatabaseRestorer implements DatabaseRestorer
{
    public function restore(string $dump): void
    {
        if (! ApiProtection::enforced()) {
            $this->import($dump);

            return;
        }
        // Also covers the formal Windows first-import runner, which invokes
        // DatabaseRestorer directly rather than RestoreOrchestrator.
        $protection = app(ApiCredentialRestoreProtection::class);
        $target = $protection->snapshotTarget();
        $isolated = dirname($dump).'/database-api-isolated-'.bin2hex(random_bytes(12)).'.sql.gz';
        try {
            $protection->sanitize($dump, $isolated);
            $this->import($isolated);
            $protection->restoreTarget($target);
        } finally {
            if (is_file($isolated) && ! is_link($isolated)) {
                unlink($isolated);
            }
        }
    }

    /** Only the verified pre-restore snapshot rollback executor uses this.
     * Its snapshot belongs to the exact same target before the failed import.
     */
    public function restoreVerifiedRollback(string $dump): void
    {
        $this->import($dump);
    }

    private function import(string $dump): void
    {
        $real = realpath($dump);
        if ($real === false || ! is_file($real) || is_link($dump) || ! str_ends_with($real, '.sql.gz')) {
            throw new RuntimeException('Restore database dump is unavailable.');
        }

        $connection = (string) config('database.default');
        $settings = config("database.connections.{$connection}");
        if (! is_array($settings) || ($settings['driver'] ?? null) !== 'mysql') {
            throw new RuntimeException('Restore database requires the MySQL adapter.');
        }

        $command = [
            (string) config('backup.tooling.mysql', 'mysql'),
            '--no-defaults',
            '--protocol=TCP',
            '--binary-mode',
            '--local-infile=0',
            '--host='.($settings['host'] ?? '127.0.0.1'),
            '--port='.($settings['port'] ?? 3306),
            '--user='.($settings['username'] ?? ''),
            '--database='.(string) ($settings['database'] ?? ''),
        ];
        $this->streamGzipToMysql($command, $real, (string) ($settings['password'] ?? ''));
        DB::purge($connection);
    }

    /** @param list<string> $command */
    private function streamGzipToMysql(array $command, string $dump, string $password): void
    {
        $environment = ['MYSQL_PWD' => $password];
        if (PHP_OS_FAMILY === 'Windows') {
            foreach (['SystemRoot', 'WINDIR', 'TEMP', 'TMP'] as $name) {
                $value = getenv($name);
                if ($value !== false && $value !== '') {
                    $environment[$name] = $value;
                }
            }
        }
        // Do not wait on unread stdout/stderr pipes while streaming a large dump.
        // The native client exit status is authoritative; never persist SQL output.
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes, base_path(), $environment);
        if (! is_resource($process)) {
            throw new RuntimeException('Unable to start MySQL restore.');
        }

        $input = gzopen($dump, 'rb');
        if ($input === false) {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            proc_terminate($process);
            proc_close($process);
            throw new RuntimeException('Unable to read compressed database dump.');
        }

        try {
            while (! gzeof($input)) {
                $chunk = gzread($input, 1024 * 1024);
                if ($chunk === false) {
                    throw new RuntimeException('Unable to read compressed database dump.');
                }
                $this->writeAll($pipes[0], $chunk);
            }
            gzclose($input);
            fclose($pipes[0]);
            if (proc_close($process) !== 0) {
                throw new RuntimeException('MySQL restore failed.');
            }
        } catch (\Throwable $e) {
            if (is_resource($input)) {
                gzclose($input);
            }
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
            throw $e;
        }
    }

    private function writeAll($stream, string $value): void
    {
        $offset = 0;
        while ($offset < strlen($value)) {
            $written = fwrite($stream, substr($value, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException('Unable to stream database restore.');
            }
            $offset += $written;
        }
    }
}
