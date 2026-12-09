<?php

namespace App\Modules\Backup\Application;

use Illuminate\Support\Facades\DB;

final class ManifestBuilder
{
    /** @return array<string,mixed> */
    public function build(BackupType $type, string $createdAt, int $databaseSize = 0, int $storageSize = 0): array
    {
        $connection = DB::connection();
        $portable = $type === BackupType::Full && config('backup.restore.portable_proof_enabled', false) === true;
        $ledger = $portable ? PortableMigrationLedger::evidence(
            $connection->table('migrations')->get(['id', 'migration', 'batch'])
                ->map(static fn ($row): array => ['id' => (int) $row->id, 'migration' => (string) $row->migration, 'batch' => (int) $row->batch])
                ->all()
        ) : null;
        $migrationCount = $ledger === null ? (int) $connection->table('migrations')->count() : $ledger['count'];
        $latest = $ledger === null ? $connection->table('migrations')->orderByDesc('batch')->orderByDesc('migration')->value('migration') : $ledger['latest'];
        return [
            'application' => (string) config('app.name', 'BYL ERP'), 'backup_format_version' => 1, 'format_version' => 1, 'backup_type' => $type->value,
            'created_at' => $createdAt, 'git_sha' => $this->gitSha(), 'database_engine' => $connection->getDriverName(),
            'database_version' => $this->databaseVersion(), 'latest_migration' => $latest, 'migration_count' => $migrationCount,
            'encrypted' => true, 'encryption_algorithm' => 'AES-256-GCM', 'encryption_key_id' => config('backup.encryption.key_id'),
            'storage_included' => $type !== BackupType::Database, 'database_dump_size' => $databaseSize, 'storage_archive_size' => $storageSize,
            'components' => $type === BackupType::Database ? ['database.sql.gz'] : ['database.sql.gz', 'storage.tar.zst'],
            'environment_classification' => app()->environment(), 'creator_source' => 'backup-engine',
            ...($portable ? ['application_key_proof' => (new RestoreKeyPreflight())->createApplicationKeyProof(), 'migration_ledger' => $ledger] : []),
        ];
    }

    public function gitSha(): string
    {
        $revision = config('observability.revision');
        if (is_string($revision) && preg_match('/^[0-9a-f]{40}$/D', $revision)) return $revision;
        $sha = @shell_exec('git -C '.escapeshellarg(base_path()).' rev-parse HEAD');
        return is_string($sha) && preg_match('/^[0-9a-f]{40}$/', trim($sha)) ? trim($sha) : 'unknown';
    }

    private function databaseVersion(): ?string
    {
        try { return (string) DB::selectOne('select version() as version')->version; } catch (\Throwable) { return null; }
    }
}
