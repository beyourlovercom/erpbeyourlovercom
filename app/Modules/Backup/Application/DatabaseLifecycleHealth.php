<?php

namespace App\Modules\Backup\Application;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class DatabaseLifecycleHealth
{
    public function __construct(private readonly DataLifecycleArchiveStore $store) {}

    public function snapshot(): array
    {
        $driver = DB::connection()->getDriverName();
        $tables = [];
        $data = null;
        $index = null;
        $total = null;
        if ($driver === 'mysql') {
            $rows = DB::select('SELECT TABLE_NAME AS table_name, DATA_LENGTH AS data_length, INDEX_LENGTH AS index_length FROM information_schema.tables WHERE table_schema=DATABASE() AND table_type=? ORDER BY DATA_LENGTH+INDEX_LENGTH DESC', ['BASE TABLE']);
            $tables = array_map(fn ($r) => ['name' => (string) $r->table_name,
                'data_bytes' => (int) $r->data_length, 'index_bytes' => (int) $r->index_length,
                'bytes' => (int) $r->data_length + (int) $r->index_length], $rows);
            $count = count($tables);
            $data = array_sum(array_column($tables, 'data_bytes'));
            $index = array_sum(array_column($tables, 'index_bytes'));
            $total = $data + $index;
        } elseif ($driver === 'sqlite') {
            $count = (int) DB::scalar("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'");
            $total = (int) DB::scalar('PRAGMA page_count') * (int) DB::scalar('PRAGMA page_size');
        } else {
            $count = null;
        }
        $history = $this->history();
        $day = now('UTC')->toDateString();
        $previous = collect($history)->where('driver', $driver)->filter(fn ($row) => $row['date'] < $day)->last();
        $days = $previous ? max(1, (int) CarbonImmutable::parse($previous['date'])->diffInDays(CarbonImmutable::parse($day))) : null;

        return ['driver' => $driver, 'measured_at' => now('UTC')->toIso8601String(),
            'data_bytes' => $data, 'index_bytes' => $index, 'total_bytes' => $total, 'table_count' => $count,
            'top_tables' => array_slice($tables, 0, 10),
            'daily_growth_bytes' => $previous && $total !== null && isset($previous['total_bytes']) ? (int) round(($total - $previous['total_bytes']) / $days) : null,
            'history' => array_slice($history, -30),
            'last_maintenance' => $history === [] ? null : end($history),
            'schedule_enabled' => (bool) config('data_lifecycle.schedule_enabled'),
            'apply_enabled' => (bool) config('data_lifecycle.apply_enabled'),
            'mirror_configured' => filled(config('data_lifecycle.mirror_directory')),
            'retention' => config('data_lifecycle.retention')];
    }

    private function history(): array
    {
        $root = $this->store->root();
        $file = $root ? $root.'/capacity-history.json' : null;
        if (! $file || ! is_file($file)) {
            return [];
        }
        if (is_link($file) || (fileperms($file) & 0077) !== 0) {
            throw new RuntimeException('Invalid lifecycle history file.');
        }
        $rows = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($rows) || ! array_is_list($rows)) {
            throw new RuntimeException('Invalid lifecycle health history.');
        }

        return $rows;
    }

    public function record(array $results, string $mode): void
    {
        $root = $this->store->root(true);
        if (! $root) {
            throw new RuntimeException('Health history directory unavailable.');
        }
        $snapshot = $this->snapshot();
        $history = $this->history();
        $row = ['date' => now('UTC')->toDateString(), 'at' => $snapshot['measured_at'],
            'driver' => $snapshot['driver'], 'total_bytes' => $snapshot['total_bytes'],
            'mode' => $mode, 'results' => $results];
        $history = array_values(array_filter($history, fn ($old) => $old['date'] !== $row['date'] || $old['driver'] !== $row['driver']));
        $history[] = $row;
        $history = array_slice($history, -90);
        $temp = tempnam($root, '.health-');
        try {
            $json = json_encode($history, JSON_THROW_ON_ERROR);
            if (! $temp || ! chmod($temp, 0600) || file_put_contents($temp, $json, LOCK_EX) !== strlen($json)
                || ! rename($temp, $root.'/capacity-history.json')) {
                throw new RuntimeException('Health journal write failed.');
            }
        } finally {
            if (is_string($temp) && is_file($temp)) {
                unlink($temp);
            }
        }
    }
}
