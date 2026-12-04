<?php

namespace App\Modules\Backup\Application;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Original immutable rows are retained in encrypted, verified, private files. */
final class DataLifecycleArchiveStore
{
    public const TABLES = ['audit_records', 'sync_run_items', 'warehouse_stock_read_events', 'shipout_oms_readbacks'];

    public function __construct(private readonly StreamingAesGcmEncryptor $encryptor) {}

    public function digest(array $rows): string
    {
        return hash('sha256', json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    public function root(bool $create = false, bool $mirror = false): ?string
    {
        $raw = config($mirror ? 'data_lifecycle.mirror_directory' : 'data_lifecycle.directory');
        if (! is_string($raw) || $raw === '') {
            return null;
        }
        if (! str_starts_with($raw, DIRECTORY_SEPARATOR) || is_link($raw)) {
            throw new RuntimeException('Lifecycle archive requires an absolute private directory.');
        }
        if (! is_dir($raw)) {
            if (! $create) {
                return null;
            }
            if (! mkdir($raw, 0700, true) && ! is_dir($raw)) {
                throw new RuntimeException('Cannot create lifecycle archive directory.');
            }
        }
        $real = realpath($raw);
        $public = realpath(public_path());
        if (! $real || ! $public || $real === $public || str_starts_with($real, $public.DIRECTORY_SEPARATOR)
            || (fileperms($real) & 0077) !== 0) {
            throw new RuntimeException('Lifecycle archive directory must be outside public and owner-only.');
        }

        return $real;
    }

    private function folder(string $root, string $table, string $scope, bool $create): ?string
    {
        if (! in_array($table, self::TABLES, true) || ! preg_match('/^(global|[1-9][0-9]*)$/D', $scope)) {
            throw new RuntimeException('Unsupported archive identity.');
        }
        $current = $root;
        foreach ([$table, $scope] as $part) {
            $current .= DIRECTORY_SEPARATOR.$part;
            if (is_link($current)) {
                throw new RuntimeException('Archive directory symlink is forbidden.');
            }
            if (! is_dir($current)) {
                if (! $create) {
                    return null;
                }
                if (! mkdir($current, 0700) && ! is_dir($current)) {
                    throw new RuntimeException('Cannot create archive scope.');
                }
            }
            if ((fileperms($current) & 0077) !== 0) {
                throw new RuntimeException('Archive scope is not private.');
            }
        }

        return $current;
    }

    /** The archive must exist and decrypt correctly in BOTH locations before deletion. */
    public function put(string $table, string $scope, array $rows): string
    {
        if ($rows === []) {
            throw new RuntimeException('Empty archive.');
        }
        $root = $this->root(true);
        $mirror = $this->root(true, true);
        if (! $root || ! $mirror || $root === $mirror
            || str_starts_with($root, $mirror.DIRECTORY_SEPARATOR)
            || str_starts_with($mirror, $root.DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('Two independent private archive locations are required.');
        }
        if (app()->environment('production') && stat($root)['dev'] === stat($mirror)['dev']) {
            throw new RuntimeException('Production archive mirror must be on a separate filesystem.');
        }
        $digest = $this->digest($rows);
        $name = $digest.'.json.gz.enc';
        $folder = $this->folder($root, $table, $scope, true);
        $other = $this->folder($mirror, $table, $scope, true);
        $target = $folder.DIRECTORY_SEPARATOR.$name;
        $copy = $other.DIRECTORY_SEPARATOR.$name;
        if (! is_file($target)) {
            $plain = tempnam($folder, '.archive-plain-');
            $cipher = tempnam($folder, '.archive-cipher-');
            try {
                if (! $plain || ! $cipher || ! chmod($plain, 0600) || ! chmod($cipher, 0600)) {
                    throw new RuntimeException('Cannot stage private archive.');
                }
                $body = json_encode(['version' => 1, 'table' => $table, 'scope' => $scope,
                    'digest' => $digest, 'count' => count($rows), 'rows' => $rows], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                $packed = gzencode($body, 6);
                if ($packed === false || file_put_contents($plain, $packed, LOCK_EX) !== strlen($packed)) {
                    throw new RuntimeException('Archive write incomplete.');
                }
                $this->encryptor->encrypt($plain, $cipher);
                if ($this->readFile($cipher, $table, $scope, $digest) !== $rows) {
                    throw new RuntimeException('Archive readback mismatch.');
                }
                if (! rename($cipher, $target)) {
                    throw new RuntimeException('Archive publish failed.');
                }
            } finally {
                foreach ([$plain, $cipher] as $file) {
                    if (is_string($file) && is_file($file)) {
                        unlink($file);
                    }
                }
            }
        }
        if ($this->readFile($target, $table, $scope, $digest) !== $rows) {
            throw new RuntimeException('Archive original mismatch.');
        }
        if (! is_file($copy)) {
            $temp = tempnam($other, '.mirror-');
            try {
                if (! $temp || ! chmod($temp, 0600) || ! copy($target, $temp)
                    || ! hash_equals(hash_file('sha256', $target), hash_file('sha256', $temp))
                    || ! rename($temp, $copy)) {
                    throw new RuntimeException('Archive mirror copy failed.');
                }
            } finally {
                if (is_string($temp) && is_file($temp)) {
                    unlink($temp);
                }
            }
        }
        if (! hash_equals(hash_file('sha256', $target), hash_file('sha256', $copy))
            || $this->readFile($copy, $table, $scope, $digest) !== $rows) {
            throw new RuntimeException('Archive mirror verification failed.');
        }

        return $digest;
    }

    public function readOrderSyncItems(array $orderIds): array
    {
        $rows = [];
        foreach (array_unique(array_map('intval', $orderIds)) as $orderId) {
            $batches = DB::table('data_lifecycle_archive_batches')->where('table_name', 'sync_run_items')
                ->whereJsonContains('order_ids', $orderId)->get();
            foreach ($batches as $batch) {
                foreach ($this->readBatch($batch) as $row) {
                    if ((int) $row['order_id'] === $orderId) {
                        $rows[$row['id']] = $row;
                    }
                }
            }
        }

        return array_values($rows);
    }

    private function readBatch(object $batch): array
    {
        $failure = null;
        foreach ([false, true] as $mirror) {
            try {
                $root = $this->root(false, $mirror);
                $folder = $root ? $this->folder($root, $batch->table_name, $batch->scope, false) : null;
                if (! $folder || ! preg_match('/^[a-f0-9]{64}$/D', $batch->digest)) {
                    throw new RuntimeException('Cataloged archive is missing.');
                }
                $rows = $this->readFile($folder.'/'.$batch->digest.'.json.gz.enc',
                    $batch->table_name, $batch->scope, $batch->digest);
                if (count($rows) !== (int) $batch->row_count) {
                    throw new RuntimeException('Cataloged archive count mismatch.');
                }

                return $rows;
            } catch (\Throwable $exception) {
                $failure = $exception;
            }
        }
        throw new RuntimeException('Both cataloged archive copies are unavailable.', 0, $failure);
    }

    private function readFile(string $file, string $table, string $scope, string $digest): array
    {
        if (! is_file($file) || is_link($file) || (fileperms($file) & 0077) !== 0) {
            throw new RuntimeException('Invalid private archive file.');
        }
        $temp = tempnam(dirname($file), '.verify-');
        try {
            if (! $temp || ! chmod($temp, 0600)) {
                throw new RuntimeException('Cannot stage verification.');
            }
            $this->encryptor->decrypt($file, $temp);
            $packed = file_get_contents($temp);
            $body = is_string($packed) ? gzdecode($packed) : false;
            if ($body === false) {
                throw new RuntimeException('Invalid compressed archive.');
            }
            $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            if (($data['version'] ?? null) !== 1 || ($data['table'] ?? null) !== $table
                || ($data['scope'] ?? null) !== $scope || ($data['digest'] ?? null) !== $digest
                || ! is_array($data['rows'] ?? null) || ($data['count'] ?? null) !== count($data['rows'])
                || ! hash_equals($digest, $this->digest($data['rows']))) {
                throw new RuntimeException('Archive manifest verification failed.');
            }

            return $data['rows'];
        } finally {
            if (is_string($temp) && is_file($temp)) {
                unlink($temp);
            }
        }
    }

    /** Lookup by order identity for audit history or run identity for sync detail. */
    public function readScope(string $table, string $scope): array
    {
        if (! in_array($table, self::TABLES, true) || ! preg_match('/^(global|[1-9][0-9]*)$/D', $scope)) {
            throw new RuntimeException('Unsupported archive identity.');
        }
        $rows = [];
        $batches = DB::table('data_lifecycle_archive_batches')->where('table_name', $table)
            ->where('scope', $scope)->orderBy('id')->get();
        foreach ($batches as $batch) {
            foreach ($this->readBatch($batch) as $row) {
                $rows[$row['id']] = $row;
            }
        }
        ksort($rows);

        return array_values($rows);
    }
}
