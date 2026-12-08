<?php

namespace App\Modules\Backup\Application;

/**
 * Append-only local restore evidence, outside restored DB and attachment roots.
 * One lock per target workspace; incomplete destructive runs block new runs.
 * This is a candidate building block, not an execution authorization.
 */
final class LocalRestoreJournal
{
    private function root(): string
    {
        $base = realpath(RestoreWorkspacePath::configured());
        if ($base === false || is_link(RestoreWorkspacePath::configured())) throw new RestoreFailure('workspace_unavailable');
        $root = $base.'/restore-journal';
        if (is_link($root) || (! is_dir($root) && ! mkdir($root, 0700) && ! is_dir($root))) throw new RestoreFailure('workspace_unavailable');
        $real = realpath($root);
        if ($real === false || ! RestoreWorkspacePath::contains($real, $base)) throw new RestoreFailure('workspace_unavailable');
        foreach (['storage/app/private', 'storage/app/public'] as $name) {
            $included = realpath(base_path($name));
            if ($included !== false && RestoreWorkspacePath::contains($real, $included)) throw new RestoreFailure('workspace_unavailable');
        }
        return $real;
    }

    private function file(string $id): string
    {
        if (preg_match('/^[a-f0-9]{32}$/D', $id) !== 1) throw new RestoreFailure('restore_run_invalid');
        return $this->root().'/'.$id.'.jsonl';
    }

    public function exclusive(callable $work): mixed
    {
        $lockPath = $this->root().'/.target.lock';
        if (is_link($lockPath)) throw new RestoreFailure('workspace_unavailable');
        $lock = fopen($lockPath, 'c+b');
        if ($lock === false) throw new RestoreFailure('restore_lock_unavailable');
        try {
            if (! flock($lock, LOCK_EX | LOCK_NB)) throw new RestoreFailure('restore_target_busy');
            return $work();
        } finally {
            fclose($lock);
        }
    }

    public function append(string $id, array $event): void
    {
        $path = $this->file($id);
        if (is_link($path)) throw new RestoreFailure('workspace_unavailable');
        $handle = fopen($path, 'ab');
        if ($handle === false) throw new RestoreFailure('restore_journal_failed');
        try {
            if (! flock($handle, LOCK_EX)) throw new RestoreFailure('restore_journal_failed');
            $line = json_encode(['recorded_at' => now()->toIso8601String(), ...$event], JSON_THROW_ON_ERROR)."\n";
            if (fwrite($handle, $line) !== strlen($line) || ! fflush($handle) || (function_exists('fsync') && ! fsync($handle))) {
                throw new RestoreFailure('restore_journal_failed');
            }
        } finally {
            fclose($handle);
        }
    }

    public function events(string $id): array
    {
        $path = $this->file($id);
        if (! is_file($path) || is_link($path)) throw new RestoreFailure('restore_run_not_found');
        $handle = fopen($path, 'rb');
        if ($handle === false) throw new RestoreFailure('restore_journal_failed');
        try {
            if (! flock($handle, LOCK_SH)) throw new RestoreFailure('restore_journal_failed');
            $events = [];
            while (($line = fgets($handle)) !== false) {
                try { $event = json_decode($line, true, 512, JSON_THROW_ON_ERROR); }
                catch (\Throwable) { throw new RestoreFailure('restore_journal_corrupt'); }
                if (! is_array($event)) throw new RestoreFailure('restore_journal_corrupt');
                $events[] = $event;
            }
            return $events;
        } finally { fclose($handle); }
    }

    public function queuedId(): ?string
    {
        $queued = [];
        foreach (glob($this->root().'/*.jsonl') ?: [] as $path) {
            $id = basename($path, '.jsonl');
            $events = $this->events($id);
            $last = end($events);
            if (($last['state'] ?? null) === 'queued') $queued[] = $id;
        }
        if (count($queued) > 1) throw new RestoreFailure('restore_target_busy');
        return $queued[0] ?? null;
    }

    public function interruptedId(): ?string
    {
        $ids = [];
        foreach (glob($this->root().'/*.jsonl') ?: [] as $path) {
            $id = basename($path, '.jsonl');
            $events = $this->events($id);
            $last = end($events);
            $state = $last['state'] ?? null;
            if ($state === 'health_checking' || (in_array($state, ['starting','downloading','verifying','decrypting','compatible'], true)
                && in_array('starting', array_column($events,'state'), true))) $ids[] = $id;
        }
        if (count($ids) > 1) throw new RestoreFailure('restore_interrupted_recovery_required');
        return $ids[0] ?? null;
    }

    public function assertNoInterruptedRestore(?string $except = null): void
    {
        foreach (glob($this->root().'/*.jsonl') ?: [] as $path) {
            $id = basename($path, '.jsonl');
            if ($id === $except) continue;
            $events = $this->events($id);
            $last = end($events);
            $state = is_array($last) ? ($last['state'] ?? null) : null;
            if (in_array($state, ['queued','starting','downloading','verifying','decrypting','snapshotting','restoring','migrating','health_checking','reconciling'], true)
                || ($state === 'compatible' && in_array('starting', array_column($events,'state'), true))
                || ($last['error'] ?? null) === 'rollback_failed') {
                throw new RestoreFailure('restore_interrupted_recovery_required');
            }
        }
    }
}

