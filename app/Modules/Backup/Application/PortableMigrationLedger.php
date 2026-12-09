<?php

namespace App\Modules\Backup\Application;

/**
 * Authenticated migration ledger evidence for a new isolated target.
 * This class does not grant restore authorization or modify a database.
 */
final class PortableMigrationLedger
{
    /** @param list<array{id:int,migration:string,batch:int}> $rows */
    public static function evidence(array $rows): array
    {
        $canonical = self::canonical($rows);
        $latest = $canonical;
        usort($latest, static fn (array $a, array $b): int =>
            ($b['batch'] <=> $a['batch']) ?: strcmp($b['migration'], $a['migration']));
        return [
            'version' => 1,
            'rows' => $canonical,
            'sha256' => hash('sha256', json_encode(array_map(
                static fn (array $row): array => [$row['id'], $row['migration'], $row['batch']],
                $canonical
            ), JSON_THROW_ON_ERROR)),
            'count' => count($canonical),
            'latest' => $latest[0]['migration'] ?? null,
        ];
    }

    /**
     * Call only after authenticated package decryption and component checks.
     * The expected fingerprint must come from the approved, read-only source
     * ledger snapshot, not from the untrusted upload itself.
     * The caller must independently verify a fenced, disposable first target.
     */
    public static function assertFirstRestore(
        array $manifest,
        string $expectedSourceSha256,
        array $currentMigrationFiles,
        array $approvedHistoricalNames,
    ): array {
        $proof = $manifest['migration_ledger'] ?? null;
        if (! is_array($proof) || ($proof['version'] ?? null) !== 1
            || ! is_array($proof['rows'] ?? null)
            || preg_match('/^[a-f0-9]{64}$/D', $expectedSourceSha256) !== 1) {
            throw new RestoreFailure('first_restore_ledger_proof_required');
        }
        $actual = self::evidence($proof['rows']);
        if (($proof['count'] ?? null) !== $actual['count']
            || ($proof['latest'] ?? null) !== $actual['latest']
            || ! is_string($proof['sha256'] ?? null)
            || ! hash_equals($actual['sha256'], $proof['sha256'])
            || ! hash_equals($expectedSourceSha256, $actual['sha256'])
            || ($manifest['migration_count'] ?? null) !== $actual['count']
            || ($manifest['latest_migration'] ?? null) !== $actual['latest']) {
            throw new RestoreFailure('first_restore_source_ledger_mismatch');
        }
        $files = self::names($currentMigrationFiles);
        $legacy = self::names($approvedHistoricalNames);
        $names = array_column($actual['rows'], 'migration');
        sort($names, SORT_STRING);
        $expected = array_merge($files, $legacy);
        sort($expected, SORT_STRING);
        if (count(array_unique($expected)) !== count($expected) || $names !== $expected) {
            throw new RestoreFailure('first_restore_migration_inventory_mismatch');
        }
        return $actual;
    }

    /** Compare the imported database ledger before any schema updater runs. */
    public static function assertImported(array $verifiedEvidence, array $importedRows): void
    {
        $actual = self::evidence($importedRows);
        if (! is_string($verifiedEvidence['sha256'] ?? null)
            || ! hash_equals($verifiedEvidence['sha256'], $actual['sha256'])) {
            throw new RestoreFailure('first_restore_imported_ledger_mismatch');
        }
    }

    private static function canonical(array $rows): array
    {
        if (! array_is_list($rows) || count($rows) < 1 || count($rows) > 10000) {
            throw new RestoreFailure('first_restore_ledger_invalid');
        }
        $ids = $names = [];
        $out = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ! is_int($row['id'] ?? null) || $row['id'] < 1
                || ! is_int($row['batch'] ?? null) || $row['batch'] < 1
                || ! is_string($row['migration'] ?? null)
                || ! self::validName($row['migration'])
                || isset($ids[$row['id']]) || isset($names[$row['migration']])) {
                throw new RestoreFailure('first_restore_ledger_invalid');
            }
            $ids[$row['id']] = $names[$row['migration']] = true;
            $out[] = ['id' => $row['id'], 'migration' => $row['migration'], 'batch' => $row['batch']];
        }
        usort($out, static fn (array $a, array $b): int =>
            strcmp($a['migration'], $b['migration']) ?: ($a['id'] <=> $b['id']));
        return $out;
    }

    private static function names(array $names): array
    {
        if (! array_is_list($names)) throw new RestoreFailure('first_restore_migration_inventory_invalid');
        foreach ($names as $name) {
            if (! is_string($name) || ! self::validName($name)) {
                throw new RestoreFailure('first_restore_migration_inventory_invalid');
            }
        }
        sort($names, SORT_STRING);
        return $names;
    }

    private static function validName(string $name): bool
    {
        return preg_match('/^[0-9]{4}_[0-9]{2}_[0-9]{2}_[0-9]{6}_[A-Za-z0-9_]{1,200}$/D', $name) === 1;
    }
}

