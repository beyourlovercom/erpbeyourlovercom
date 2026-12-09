<?php

namespace Tests\Feature\Backup;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Modules\Backup\Application\RestoreFailure;
use App\Modules\Backup\Application\RestoreKeyPreflight;
use App\Modules\Backup\Experience\RestoreOperatorGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

final class RestoreSecurityPreflightTest extends TestCase
{
    use RefreshDatabase;

    private function configureSyntheticKeys(): void
    {
        config(['backup.encryption.key' => base64_encode(random_bytes(32)), 'backup.encryption.key_id' => 'synthetic-key-v1',
            'app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.previous_keys' => [], 'app.cipher' => 'AES-256-CBC']);
    }

    private function rejects(string $code, callable $action): void
    {
        try {
            $action();
            self::fail('Expected restore gate rejection.');
        } catch (RestoreFailure $e) {
            self::assertSame($code, $e->reasonCode);
            self::assertSame('Restore operation failed.', $e->getMessage());
        }
    }

    public function test_uninitialized_and_invalid_key_configuration_fails_closed(): void
    {
        $gate = new RestoreKeyPreflight;
        $this->configureSyntheticKeys();
        config(['backup.encryption.key' => null]);
        $this->rejects('restore_backup_key_not_configured', fn () => $gate->assertConfigured());
        $this->configureSyntheticKeys();
        config(['backup.encryption.key_id' => null]);
        $this->rejects('restore_key_id_not_configured', fn () => $gate->assertConfigured());
        $this->configureSyntheticKeys();
        config(['app.key' => 'bad']);
        $this->rejects('restore_application_key_not_configured', fn () => $gate->assertConfigured());
        $this->configureSyntheticKeys();
        config(['app.key' => 'base64:'.config('backup.encryption.key')]);
        $this->rejects('restore_keys_not_independent', fn () => $gate->assertConfigured());
        $this->configureSyntheticKeys();
        config(['app.previous_keys' => ['synthetic-rotation-placeholder']]);
        $this->rejects('restore_application_key_rotation_review_required', fn () => $gate->assertConfigured());
    }

    public function test_authenticated_key_ids_and_exact_app_key_proof(): void
    {
        $this->configureSyntheticKeys();
        $gate = new RestoreKeyPreflight;
        $gate->assertConfigured();
        $header = ['key_id'=>'synthetic-key-v1'];
        $manifest = ['encryption_key_id'=>'synthetic-key-v1'];
        $gate->assertAuthenticatedPackageIdentity($header, $manifest);
        $this->rejects('restore_key_id_mismatch', fn () => $gate->assertAuthenticatedPackageIdentity([], $manifest));
        $this->rejects('restore_key_id_mismatch', fn () => $gate->assertAuthenticatedPackageIdentity($header, ['encryption_key_id'=>'other']));
        $proof = $gate->createApplicationKeyProof();
        self::assertSame(['version','challenge','ciphertext'], array_keys($proof));
        self::assertNotSame($gate->createApplicationKeyProof(), $proof);
        $gate->assertApplicationKeyProof($proof);
        $altered = [...$proof, 'challenge' => str_repeat('0',32)];
        $this->rejects('restore_application_key_mismatch', fn () => $gate->assertApplicationKeyProof($altered));
        $this->rejects('restore_application_key_proof_invalid', fn () => $gate->assertApplicationKeyProof([]));
        config(['app.key'=>'base64:'.base64_encode(random_bytes(32))]);
        $this->rejects('restore_application_key_mismatch', fn () => $gate->assertApplicationKeyProof($proof));
    }

    public function test_portable_manifest_contains_authenticated_exact_source_ledger_evidence(): void
    {
        $this->configureSyntheticKeys();
        config(['backup.restore.portable_proof_enabled'=>true, 'observability.revision'=>str_repeat('a',40)]);
        $builder = new \App\Modules\Backup\Application\ManifestBuilder;
        $manifest = $builder->build(\App\Modules\Backup\Application\BackupType::Full, '2026-01-01T00:00:00Z');
        $ledger = $manifest['migration_ledger'];
        self::assertSame($manifest['migration_count'], $ledger['count']);
        self::assertSame($manifest['latest_migration'], $ledger['latest']);
        self::assertSame(\App\Modules\Backup\Application\PortableMigrationLedger::evidence($ledger['rows']), $ledger);
        (new RestoreKeyPreflight)->assertApplicationKeyProof($manifest['application_key_proof']);
        $files = array_map(static fn ($p) => basename($p, '.php'), glob(database_path('migrations/*.php')));
        self::assertSame($ledger, \App\Modules\Backup\Application\PortableMigrationLedger::assertFirstRestore($manifest, $ledger['sha256'], $files, []));
        config(['backup.restore.portable_proof_enabled'=>false]);
        $ordinary = $builder->build(\App\Modules\Backup\Application\BackupType::Full, '2026-01-01T00:00:00Z');
        self::assertArrayNotHasKey('migration_ledger', $ordinary);
        self::assertArrayNotHasKey('application_key_proof', $ordinary);
    }

    private function operator(array $keys, bool $active = true): User
    {
        $role = Role::create(['key'=>'restore-test-'.uniqid(),'label'=>'Synthetic restore role']);
        foreach ($keys as $key) {
            $role->permissions()->attach(Permission::firstOrCreate(['key'=>$key],['label'=>$key]));
        }
        $user = User::factory()->create(['is_active'=>$active]);
        $user->roles()->attach($role);
        return $user;
    }

    private function request(?User $user, ?int $confirmed): Request
    {
        $request = Request::create('/internal-test-only','POST');
        $request->setUserResolver(fn () => $user);
        $session = app('session')->driver('array');
        $session->flush();
        if ($confirmed !== null) $session->put('auth.password_confirmed_at',$confirmed);
        $request->setLaravelSession($session);
        return $request;
    }

    public function test_restore_is_off_by_default_and_requires_separate_permission_and_fresh_confirmation(): void
    {
        $guard = new RestoreOperatorGuard;
        $permissions = ['backup.view','backup.manage','backup.restore'];
        $operator = $this->operator($permissions);
        $now = now()->timestamp;
        config(['backup.restore.authorization_enabled'=>false]);
        $this->rejects('restore_authorization_disabled', fn () => $guard->assertAuthorized($this->request($operator,$now)));
        config(['backup.restore.authorization_enabled'=>true]);
        $this->rejects('restore_operator_forbidden', fn () => $guard->assertAuthorized($this->request(null,$now)));
        $ordinary = $this->operator(['backup.view','backup.manage','backup.create','backup.download']);
        $this->rejects('restore_operator_forbidden', fn () => $guard->assertAuthorized($this->request($ordinary,$now)));
        $inactive = $this->operator($permissions,false);
        $this->rejects('restore_operator_forbidden', fn () => $guard->assertAuthorized($this->request($inactive,$now)));
        $this->rejects('restore_password_confirmation_required', fn () => $guard->assertAuthorized($this->request($operator,null)));
        $this->rejects('restore_password_confirmation_required', fn () => $guard->assertAuthorized($this->request($operator,$now-301)));
        $this->rejects('restore_password_confirmation_required', fn () => $guard->assertAuthorized($this->request($operator,$now+60)));
        self::assertSame($operator->id, $guard->assertAuthorized($this->request($operator,$now)));
        $routes = collect(app('router')->getRoutes()->getRoutes())->filter(fn ($route) => str_starts_with($route->uri(),'settings/backup'));
        self::assertFalse($routes->contains(fn ($route) => str_contains($route->uri(),'restore')));
    }
}

