<?php

namespace App\Modules\Backup\Application;

use App\Modules\Backup\Application\Contracts\StorageArchiver;
use RuntimeException;

class StorageArchiveAdapter implements StorageArchiver
{
    public function archive(string $destination): void
    {
        $roots = config('backup.storage.included_roots', []);
        $configuredWorkspace = (string) config('backup.storage.workspace', 'storage/app/backups');
        $workspaceConfiguredPath = (str_starts_with($configuredWorkspace, DIRECTORY_SEPARATOR) || preg_match('~^[A-Za-z]:[\\\\/]~', $configuredWorkspace) === 1) ? $configuredWorkspace : base_path($configuredWorkspace);
        $workspace = realpath($workspaceConfiguredPath) ?: $this->normalizePath($workspaceConfiguredPath);
        $paths = [];
        foreach ($roots as $root) {
            if (! in_array($root, ['storage/app/private', 'storage/app/public'], true)) {
                throw new RuntimeException('Backup storage roots must match the frozen persistent storage scope.');
            }
            $absolute = realpath(base_path($root));
            if ($absolute === false || ! is_dir($absolute) || is_link(base_path($root)) || $this->within($workspace, $absolute) || $this->within($absolute, $workspace)) {
                throw new RuntimeException('Configured backup root is invalid or overlaps the backup workspace.');
            }
            $paths[] = $root;
        }
        $zstd = (string) config('backup.tooling.zstd', 'zstd');
        $tar = (string) config('backup.tooling.tar', 'tar');
        $command = [$tar, '-cf', '-', '--', ...$paths];
        $tarPath = $destination.'.tar';
        try { $this->runToFile($command, $tarPath); $this->runToFile([$zstd, '-q', '-T0', '-f', $tarPath, '-o', $destination], null); } finally { @unlink($tarPath); }
    }

    /** @param list<string> $command */
    protected function runToFile(array $command, ?string $destination): void
    {
        $spec = [1 => $destination === null ? ['pipe', 'w'] : ['file', $destination, 'w'], 2 => ['pipe', 'w']];
        $process = proc_open($command, $spec, $pipes, base_path());
        if (! is_resource($process)) throw new RuntimeException('Unable to start storage archive tool.');
        $error = stream_get_contents($pipes[2]); fclose($pipes[2]);
        if (proc_close($process) !== 0) throw new RuntimeException('Storage archive failed.');
    }

    private function within(string $path, string $root): bool
    {
        $path = rtrim(str_replace('\\', '/', $path), '/');
        $root = rtrim(str_replace('\\', '/', $root), '/');
        if (DIRECTORY_SEPARATOR === '\\') {
            $path = strtolower($path);
            $root = strtolower($root);
        }
        return $path === $root || str_starts_with($path, $root.'/');
    }

    private function normalizePath(string $path): string
    {
        $parent = dirname($path);
        if ($parent === $path) throw new RuntimeException('Unable to resolve backup workspace.');
        $canonical = realpath($parent) ?: $this->normalizePath($parent);
        return $canonical.DIRECTORY_SEPARATOR.basename($path);
    }
}
