<?php

namespace App\Modules\Backup\Infrastructure;

use App\Modules\Backup\Application\Contracts\StorageRestorer;
use RuntimeException;

final class ZstdTarStorageRestorer implements StorageRestorer
{
    /** @var list<string> */
    private const ROOTS = ['storage/app/private', 'storage/app/public'];

    public function restore(string $archive): void
    {
        $this->processArchive($archive, true);
    }

    /** Read-only, bounded validation before any database mutation. */
    public function preflight(string $archive): void
    {
        $this->processArchive($archive, false);
    }

    /** Measure authenticated extracted files before the first import writes any data. */
    public function preflightInventory(string $archive): array
    {
        return $this->processArchive($archive, false, true);
    }

    private function processArchive(string $archive, bool $install, bool $measure = false): array
    {
        $realArchive = realpath($archive);
        if ($realArchive === false || ! is_file($realArchive) || is_link($archive) || ! str_ends_with($realArchive, '.tar.zst')) {
            throw new RuntimeException('Restore storage archive is unavailable.');
        }
        $roots = array_values((array) config('backup.storage.included_roots', []));
        if ($roots !== self::ROOTS) {
            throw new RuntimeException('Restore storage roots must match the frozen persistent storage scope.');
        }

        $workspace = $this->workspaceRoot();
        $staging = $workspace.'/restore-storage-'.bin2hex(random_bytes(8));
        $extract = $staging.'/extract';
        if (! mkdir($extract, 0700, true) && ! is_dir($extract)) throw new RuntimeException('Unable to create restore storage staging area.');
        $tarPath = $staging.'/storage.tar';

        try {
            (new BoundedZstdDecoder)->decode($realArchive, $tarPath, (int) config('backup.restore.max_tar_bytes', 4294967296));
            $names = $this->archiveNames($tarPath, $staging);
            $this->assertArchiveEntries($names, $this->run([(string) config('backup.tooling.tar', 'tar'), '-tvf', $tarPath], $staging));
            $this->run([(string) config('backup.tooling.tar', 'tar'), '-xf', $tarPath, '-C', $extract], $staging);
            $inventory = [];
            foreach (self::ROOTS as $root) {
                $incoming = $extract.'/'.$root;
                if (! is_dir($incoming) || is_link($incoming)) throw new RuntimeException('Restore storage archive is incomplete.');
                $this->assertTreeSafe($incoming);
                if ($measure) {
                    $files = [];
                    $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($incoming, \FilesystemIterator::SKIP_DOTS));
                    foreach ($iterator as $entry) {
                        if (! $entry->isFile() || $entry->isLink()) throw new RuntimeException('Unexpected storage file.');
                        $relative = str_replace('\\', '/', substr($entry->getPathname(), strlen($incoming)+1));
                        $sha = hash_file('sha256', $entry->getPathname());
                        if ($sha === false) throw new RuntimeException('Unable to verify storage file.');
                        $files[$relative] = ['bytes'=>$entry->getSize(), 'sha256'=>$sha];
                    }
                    ksort($files, SORT_STRING);
                    $inventory[$root] = ['files'=>count($files), 'bytes'=>array_sum(array_column($files,'bytes')), 'inventory_sha256'=>hash('sha256',json_encode($files,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE))];
                }
            }
            if ($install) $this->replaceRoots($extract, $staging);
            return $inventory;
        } finally {
            $this->removeTree($staging);
        }
    }

    /** @return list<string> */
    private function archiveNames(string $tar, string $cwd): array
    {
        $stdout = $this->run([(string) config('backup.tooling.tar', 'tar'), '-tf', $tar], $cwd);
        $names = array_values(array_filter(preg_split('/\r?\n/', rtrim($stdout, "\r\n")) ?: [], static fn (string $name): bool => $name !== ''));
        if ($names === [] || count($names) !== count(array_unique($names))) throw new RuntimeException('Restore storage archive entries are invalid.');
        return $names;
    }

    /** @param list<string> $names */
    private function assertArchiveEntries(array $names, string $verbose): void
    {
        $windowsNames = [];
        $windowsPrefixes = [];
        foreach ($names as $name) {
            // Portable backups must be representable on NTFS before extraction.
            // Reject aliases, device names, ADS, and case-insensitive collisions.
            $portableName = rtrim($name, '/');
            if (! mb_check_encoding($portableName, 'UTF-8')) throw new RuntimeException('Restore storage archive contains invalid UTF-8 paths.');
            $prefix = '';
            foreach (explode('/', $portableName) as $segment) {
                if ($segment === '' || $segment === '.' || $segment === '..'
                    || preg_match('/[<>:"|?*\x00-\x1f\x7f]/', $segment)
                    || str_ends_with($segment, '.') || str_ends_with($segment, ' ')
                    || preg_match('/^(?:CON|PRN|AUX|NUL|COM[1-9¹²³]|LPT[1-9¹²³])(?:\.|$)/iu', $segment)) {
                    throw new RuntimeException('Restore storage archive contains non-portable paths.');
                }
                $prefix .= '/'.$segment;
                $folded = mb_strtolower($prefix, 'UTF-8');
                if (isset($windowsPrefixes[$folded]) && $windowsPrefixes[$folded] !== $prefix) {
                    throw new RuntimeException('Restore storage archive contains case-insensitive path collisions.');
                }
                $windowsPrefixes[$folded] = $prefix;
            }
            $windowsName = mb_strtolower($portableName, 'UTF-8');
            if (isset($windowsNames[$windowsName])) {
                throw new RuntimeException('Restore storage archive contains case-insensitive path collisions.');
            }
            $windowsNames[$windowsName] = true;
            if (str_starts_with($name, '/') || str_contains($name, '\\') || preg_match('#(^|/)\.\.(/|$)#', $name)) {
                throw new RuntimeException('Restore storage archive contains unsafe paths.');
            }
            $allowed = false;
            foreach (self::ROOTS as $root) {
                if ($name === $root || $name === $root.'/' || str_starts_with($name, $root.'/')) { $allowed = true; break; }
            }
            if (! $allowed) throw new RuntimeException('Restore storage archive escaped the frozen roots.');
        }
        $lines = array_values(array_filter(preg_split('/\r?\n/', trim($verbose)) ?: [], static fn (string $line): bool => trim($line) !== ''));
        if (count($lines) !== count($names)) throw new RuntimeException('Restore storage archive listing is inconsistent.');
        foreach ($lines as $line) {
            $type = ltrim($line)[0] ?? '';
            if (! in_array($type, ['-', 'd'], true) || str_contains($line, ' -> ') || str_contains($line, ' link to ')) {
                throw new RuntimeException('Restore storage archive contains links or unsupported entries.');
            }
        }
    }

    private function replaceRoots(string $extract, string $staging): void
    {
        $storageRoot = base_path('storage');
        $storageApp = base_path('storage/app');
        if (is_link($storageRoot) || is_link($storageApp) || realpath($storageRoot) === false || realpath($storageApp) === false
            || ! str_starts_with(realpath($storageApp), rtrim(realpath($storageRoot), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('Restore storage target parent is unsafe.');
        }
        $swaps = [];
        try {
            foreach (self::ROOTS as $index => $root) {
                $target = base_path($root);
                $incoming = $extract.'/'.$root;
                $parent = dirname($target);
                if (! is_dir($parent) || is_link($parent)) throw new RuntimeException('Restore storage target parent is unsafe.');
                $original = $staging.'/original-'.$index;
                $hadOriginal = file_exists($target) || is_link($target);
                if ($hadOriginal) {
                    if (! is_dir($target) || is_link($target) || ! rename($target, $original)) throw new RuntimeException('Unable to stage current storage root.');
                }
                $swaps[] = ['target' => $target, 'original' => $original, 'had_original' => $hadOriginal, 'installed' => false];
                $swapIndex = array_key_last($swaps);
                if (! rename($incoming, $target)) throw new RuntimeException('Unable to install restored storage root.');
                $swaps[$swapIndex]['installed'] = true;
            }
            foreach ($swaps as $swap) if ($swap['had_original']) $this->removeTree($swap['original']);
        } catch (\Throwable $e) {
            foreach (array_reverse($swaps) as $swap) {
                if ($swap['installed'] && (file_exists($swap['target']) || is_link($swap['target']))) $this->removeTree($swap['target']);
                if ($swap['had_original'] && (file_exists($swap['original']) || is_link($swap['original']))) @rename($swap['original'], $swap['target']);
            }
            throw $e;
        }
    }

    private function assertTreeSafe(string $root): void
    {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($iterator as $entry) if ($entry->isLink()) throw new RuntimeException('Restore storage archive extracted an unsafe link.');
    }

    private function workspaceRoot(): string
    {
        $path = \App\Modules\Backup\Application\RestoreWorkspacePath::configured();
        if (is_link($path)) throw new RuntimeException('Restore workspace is unsafe.');
        if (! is_dir($path) && ! mkdir($path, 0700, true) && ! is_dir($path)) throw new RuntimeException('Restore workspace is unavailable.');
        $real = realpath($path);
        if ($real === false) throw new RuntimeException('Restore workspace is unavailable.');
        return rtrim($real, DIRECTORY_SEPARATOR);
    }

    /** @param list<string> $command */
    private function run(array $command, string $cwd): string
    {
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
        if (! is_resource($process)) throw new RuntimeException('Unable to start restore storage tool.');
        $stdout = stream_get_contents($pipes[1]); stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
        if (proc_close($process) !== 0 || ! is_string($stdout)) throw new RuntimeException('Restore storage tool failed.');
        // Windows bsdtar emits listing names in the host ANSI codepage,
        // even when PHP's filesystem and string APIs use UTF-8. Decode only
        // listing output, losslessly, before the existing path checks.
        if (PHP_OS_FAMILY === 'Windows' && in_array($command[1] ?? '', ['-tf', '-tvf'], true)) {
            $codepage = sapi_windows_cp_get('ansi');
            if ($codepage !== 65001) {
                if (! is_int($codepage) || $codepage < 1 || ! function_exists('iconv')) {
                    throw new RuntimeException('Restore storage listing codepage unavailable.');
                }
                $encoding = 'CP'.$codepage;
                $converted = @iconv($encoding, 'UTF-8', $stdout);
                if ($converted === false || @iconv('UTF-8', $encoding, $converted) !== $stdout
                    || ! mb_check_encoding($converted, 'UTF-8')) {
                    throw new RuntimeException('Restore storage listing codepage conversion is not lossless.');
                }
                return $converted;
            }
        }
        return $stdout;
    }

    private function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) { @unlink($path); return; }
        if (! is_dir($path)) return;
        foreach (scandir($path) ?: [] as $entry) {
            if (in_array($entry, ['.', '..'], true)) continue;
            $this->removeTree($path.DIRECTORY_SEPARATOR.$entry);
        }
        @rmdir($path);
    }
}
