<?php

namespace Tests\Feature\Backup;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Modules\Backup\Application\BackupState;
use App\Modules\Backup\Application\Contracts\BackupRepository;
use App\Modules\Backup\Application\DatabaseDumpAdapter;
use App\Modules\Backup\Application\StreamingAesGcmEncryptor;
use App\Modules\Backup\Experience\Jobs\CreateBackupJob;
use App\Modules\Backup\Infrastructure\ZstdTarRestorePackageExtractor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class ManualFullBackupTest extends TestCase
{
    use RefreshDatabase;

    private string $workspace;
    private const URL = '/settings/backup/full';
    private const SQL = "CREATE TABLE synthetic (id INTEGER PRIMARY KEY);\nINSERT INTO synthetic VALUES (42);\n";

    protected function setUp(): void
    {
        parent::setUp();
        $this->workspace = storage_path('framework/testing/full-backup-'.bin2hex(random_bytes(8)));
        mkdir($this->workspace, 0700, true);
        config(['backup.manual.enabled' => true, 'backup.storage.workspace' => $this->workspace,
            'backup.encryption.key' => base64_encode(random_bytes(32)), 'backup.encryption.key_id' => 'synthetic-only',
            'observability.revision' => str_repeat('a', 40)]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->workspace);
        parent::tearDown();
    }

    private function userWith(array $permissions): User
    {
        $role = Role::create(['key' => 'full-backup-'.uniqid(), 'label' => 'Full backup test']);
        foreach ($permissions as $key) {
            $role->permissions()->attach(Permission::firstOrCreate(['key' => $key], ['label' => $key]));
        }
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);
        return $user;
    }

    private function admin(): User
    {
        return $this->userWith(['backup.view', 'backup.manage', 'backup.create', 'backup.download']);
    }

    public function test_default_gate_permissions_and_missing_key(): void
    {
        Bus::fake();
        $this->getJson(self::URL)->assertUnauthorized();
        $this->actingAs($this->userWith(['backup.view', 'backup.create', 'backup.download']));
        $this->getJson(self::URL)->assertForbidden();
        $this->postJson(self::URL)->assertForbidden();
        $this->getJson(self::URL.'/1/download')->assertForbidden();
        $this->actingAs($this->admin());
        config(['backup.manual.enabled' => false]);
        $this->postJson(self::URL)->assertNotFound();
        config(['backup.manual.enabled' => true, 'backup.encryption.key' => null]);
        $this->postJson(self::URL)->assertStatus(503);
        Bus::assertNothingDispatched();
    }

    public function test_real_archive_encryption_job_and_authorized_download_with_synthetic_dump(): void
    {
        $zstd = config('backup.tooling.zstd');
        $tar = config('backup.tooling.tar');
        foreach ([$zstd, $tar] as $binary) {
            $probe = new Process([$binary, '--version']);
            try { $probe->mustRun(); } catch (\Throwable) { $this->markTestSkipped('Native tar/zstd not available.'); }
        }
        $private = base_path('storage/app/private/r2-synthetic-'.uniqid().'.txt');
        $public = base_path('storage/app/public/r2-synthetic-'.uniqid().'.txt');
        file_put_contents($private, 'synthetic private attachment');
        file_put_contents($public, 'synthetic public attachment');
        try {
            // RefreshDatabase holds an outer test transaction. Keep the queue local and visible in that transaction.
            config(['queue.connections.backup_manual.after_commit' => false]);
            $this->app->instance(DatabaseDumpAdapter::class, new class extends DatabaseDumpAdapter {
                public function dump(string $destination): void { file_put_contents($destination, gzencode("CREATE TABLE synthetic (id INTEGER PRIMARY KEY);\nINSERT INTO synthetic VALUES (42);\n")); }
            });
            $this->actingAs($this->admin());
            $result = $this->postJson(self::URL)->assertStatus(202)->assertJsonPath('run.state', 'queued');
            $id = $result->json('run.id');
            self::assertSame(1, DB::table('jobs')->count());
            self::assertSame('backup-manual', DB::table('jobs')->value('queue'));
            $this->getJson(self::URL)->assertOk()->assertJsonPath('runs.0.downloadable', false);
            $this->getJson(self::URL.'/'.$id.'/download')->assertNotFound();

            $repo = $this->app->make(BackupRepository::class);
            $job = Queue::connection('backup_manual')->pop('backup-manual');
            self::assertNotNull($job);
            self::assertSame(CreateBackupJob::class, $job->resolveName());
            $job->fire();
            self::assertSame(0, DB::table('jobs')->count());
            self::assertSame(BackupState::Ready, $repo->findRun($id)->state);
            $artifact = $repo->artifactsForRun($id)[0];
            $this->getJson(self::URL)->assertOk()->assertJsonPath('runs.0.downloadable', true)->assertJsonMissingPath('runs.0.path');
            $response = $this->get(self::URL.'/'.$id.'/download')->assertOk()->assertHeader('X-Backup-SHA256', $artifact->checksum);
            self::assertStringContainsString('.tar.zst.enc', $response->headers->get('Content-Disposition'));
            self::assertSame($artifact->checksum, hash_file('sha256', $artifact->path));
            self::assertSame($artifact->size, (int) $response->headers->get('Content-Length'));

            $plain = $this->workspace.'/test.tar.zst';
            $package = $this->workspace.'/test-extract';
            mkdir($package);
            $this->app->make(StreamingAesGcmEncryptor::class)->decrypt($artifact->path, $plain);
            (new ZstdTarRestorePackageExtractor())->extract($plain, $package);
            self::assertSame(self::SQL, gzdecode(file_get_contents($package.'/database.sql.gz')));
            $manifest = json_decode(file_get_contents($package.'/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('full', $manifest['backup_type']);
            self::assertSame(str_repeat('a', 40), $manifest['git_sha']);
            self::assertTrue($manifest['storage_included']);
            foreach (['database.sql.gz','storage.tar.zst','manifest.json'] as $name) {
                self::assertStringContainsString(hash_file('sha256', $package.'/'.$name).'  '.$name, file_get_contents($package.'/checksums.sha256'));
            }
            $inner = $this->workspace.'/test-storage.tar';
            (new Process([$zstd, '-q', '-d', '-f', $package.'/storage.tar.zst', '-o', $inner]))->mustRun();
            foreach ([$private => 'synthetic private attachment', $public => 'synthetic public attachment'] as $path => $content) {
                $entry = str_replace('\\', '/', substr($path, strlen(base_path()) + 1));
                $read = new Process([$tar, '-xOf', $inner, $entry]);
                $read->mustRun();
                self::assertSame($content, $read->getOutput());
            }
            // Same-size tampering must be rejected before the response is streamed.
            $bytes = file_get_contents($artifact->path);
            $bytes[0] = $bytes[0] === 'x' ? 'y' : 'x';
            file_put_contents($artifact->path, $bytes);
            $this->getJson(self::URL.'/'.$id.'/download')->assertStatus(503);
            $this->actingAs($this->userWith(['backup.view']));
            $this->getJson(self::URL.'/'.$id.'/download')->assertForbidden();
        } finally {
            @unlink($private);
            @unlink($public);
        }
    }
}

