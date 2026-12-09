<?php

namespace Tests\Unit\Backup;

use App\Modules\Backup\Application\FormalRestoreTarget;
use App\Modules\Backup\Application\PortableMigrationLedger;
use App\Modules\Backup\Application\RestoreFailure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FormalRestoreGateTest extends TestCase
{
    private const FIRST = '2026_01_01_000000_create_first_table';
    private const HISTORY = '2026_02_01_000000_retired_fixture_migration';
    private const LAST = '2026_03_01_000000_create_last_table';

    public function test_exact_source_ledger_is_preserved_instead_of_fabricating_target_rows(): void
    {
        $rows = $this->rows();
        $proof = PortableMigrationLedger::evidence($rows);
        $verified = PortableMigrationLedger::assertFirstRestore(
            $this->manifest($proof), $proof['sha256'], [self::FIRST, self::LAST], [self::HISTORY]
        );
        self::assertSame($proof, $verified);
        PortableMigrationLedger::assertImported($verified, array_reverse($rows));
    }

    public function test_unapproved_retired_migration_is_rejected(): void
    {
        $proof = PortableMigrationLedger::evidence($this->rows());
        $this->expectException(RestoreFailure::class);
        PortableMigrationLedger::assertFirstRestore(
            $this->manifest($proof), $proof['sha256'], [self::FIRST, self::LAST], []
        );
    }

    public function test_recomputed_uploaded_ledger_cannot_replace_pinned_source_fingerprint(): void
    {
        $rows = $this->rows();
        $pinned = PortableMigrationLedger::evidence($rows)['sha256'];
        $rows[0]['batch'] = 7;
        $changed = PortableMigrationLedger::evidence($rows);
        $this->expectException(RestoreFailure::class);
        PortableMigrationLedger::assertFirstRestore(
            $this->manifest($changed), $pinned, [self::FIRST, self::LAST], [self::HISTORY]
        );
    }

    public function test_missing_source_proof_is_rejected(): void
    {
        $this->expectException(RestoreFailure::class);
        PortableMigrationLedger::assertFirstRestore([], str_repeat('a',64), [self::FIRST], []);
    }

    public function test_imported_ledger_batch_or_id_change_is_detected(): void
    {
        $rows = $this->rows();
        $verified = PortableMigrationLedger::evidence($rows);
        $rows[1]['id'] = 9;
        $this->expectException(RestoreFailure::class);
        PortableMigrationLedger::assertImported($verified, $rows);
    }

    public function test_duplicate_ledger_identity_is_rejected(): void
    {
        $rows = $this->rows();
        $rows[1]['id'] = $rows[0]['id'];
        $this->expectException(RestoreFailure::class);
        PortableMigrationLedger::evidence($rows);
    }

    public function test_exact_formal_connection_and_server_config(): void
    {
        FormalRestoreTarget::assertConnection($this->connection());
        FormalRestoreTarget::assertServer($this->server());
        FormalRestoreTarget::assertGrants($this->grants());
        self::assertTrue(true);
    }

    public static function forbiddenConnections(): array
    {
        return [
            'existing ERP1' => [['port'=>3308]],
            'existing ERP2' => [['port'=>3307]],
            'remote host' => [['host'=>'192.0.2.1']],
            'wrong schema' => [['database'=>'erp1']],
            'root account' => [['username'=>'root']],
            'alternate write host' => [['write'=>['host'=>'127.0.0.1']]],
            'alternate DSN' => [['url'=>'mysql://invalid']],
        ];
    }

    #[DataProvider('forbiddenConnections')]
    public function test_other_connections_fail_closed(array $override): void
    {
        $this->expectException(RestoreFailure::class);
        FormalRestoreTarget::assertConnection(array_replace($this->connection(), $override));
    }

    public static function forbiddenServerSettings(): array
    {
        return [
            'events enabled' => [['event_scheduler'=>'ON']],
            'local infile enabled' => [['local_infile'=>1]],
            'file privilege unrestricted' => [['secure_file_priv'=>'']],
            'all interfaces' => [['bind_address'=>'0.0.0.0']],
        ];
    }

    #[DataProvider('forbiddenServerSettings')]
    public function test_unsafe_server_settings_fail_closed(array $override): void
    {
        $this->expectException(RestoreFailure::class);
        FormalRestoreTarget::assertServer(array_replace($this->server(), $override));
    }

    public function test_global_privileges_rejected(): void
    {
        $this->expectException(RestoreFailure::class);
        FormalRestoreTarget::assertGrants([...$this->grants(), 'GRANT FILE ON *.* TO `erp_migration_worker`@`127.0.0.1`']);
    }

    private function rows(): array
    {
        return [
            ['id'=>1,'migration'=>self::FIRST,'batch'=>1],
            ['id'=>2,'migration'=>self::HISTORY,'batch'=>2],
            ['id'=>3,'migration'=>self::LAST,'batch'=>3],
        ];
    }

    private function manifest(array $proof): array
    {
        return ['migration_count'=>$proof['count'],'latest_migration'=>$proof['latest'],'migration_ledger'=>$proof];
    }

    private function connection(): array
    {
        return ['driver'=>'mysql','host'=>'127.0.0.1','port'=>3320,'database'=>'erp_migration_local','username'=>'erp_migration_worker'];
    }

    private function server(): array
    {
        return ['db_name'=>'erp_migration_local','db_port'=>3320,'event_scheduler'=>'OFF','local_infile'=>0,'secure_file_priv'=>'NULL','bind_address'=>'127.0.0.1'];
    }

    private function grants(): array
    {
        return ['GRANT USAGE ON *.* TO `erp_migration_worker`@`127.0.0.1`','GRANT ALL PRIVILEGES ON `erp_migration_local`.* TO `erp_migration_worker`@`127.0.0.1`'];
    }
}

