<?php

namespace App\Modules\Backup\Application;

use App\Modules\Backup\Application\Contracts\RestoreEncryptor;
use App\Modules\Backup\Application\Contracts\RestorePackageExtractor;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Read-only package verification for the local restore candidate.
 * Never calls any database or storage restorer.
 */
final readonly class PortableRestorePreflight
{
    public function __construct(
        private RestoreEncryptor $encryptor,
        private RestorePackageExtractor $extractor,
        private RestorePackageValidator $validator,
        private RestoreKeyPreflight $keys,
    ) {}

    public function verify(string $encrypted, string $expectedSha): array
    {
        $this->keys->assertConfigured();
        $root = realpath(RestoreWorkspacePath::configured());
        $path = realpath($encrypted);
        if ($root === false || $path === false || is_link($encrypted) || ! is_file($path)
            || ! RestoreWorkspacePath::contains($path, $root) || ! str_ends_with($path, '.tar.zst.enc')
            || preg_match('/^[a-f0-9]{64}$/D', $expectedSha) !== 1) {
            throw new RestoreFailure('source_path_outside_allowed_root');
        }
        $bytes = filesize($path);
        if ($bytes === false || $bytes < 1 || $bytes > (int) config('backup.restore.max_upload_bytes', 2147483647)) {
            throw new RestoreFailure('encrypted_size_invalid');
        }
        if (! hash_equals($expectedSha, (string) hash_file('sha256', $path))) {
            throw new RestoreFailure('encrypted_checksum_mismatch');
        }
        $work = $root.'/preflight-'.bin2hex(random_bytes(16));
        if (! mkdir($work, 0700)) throw new RestoreFailure('workspace_unavailable');
        try {
            $header = $this->encryptor->inspect($path)['header'];
            $plain = $work.'/package.tar.zst';
            $this->encryptor->decrypt($path, $plain);
            $size = filesize($plain);
            if ($size === false || $size < 1 || $size > (int) config('backup.restore.max_decrypted_package_bytes', 2147483647)) {
                throw new RestoreFailure('decrypted_package_size_invalid');
            }
            $package = $work.'/package';
            if (! mkdir($package, 0700)) throw new RestoreFailure('workspace_unavailable');
            $this->extractor->extract($plain, $package);
            $manifest = $this->validator->validate($package, RestoreMode::Full);
            $this->assertIdentity($header, $manifest);
            $this->assertStorageArchiveSafe($package.'/storage.tar.zst');
            if (! hash_equals($expectedSha, (string) hash_file('sha256', $path))) {
                throw new RestoreFailure('encrypted_checksum_mismatch');
            }
            return ManifestContract::public($manifest);
        } catch (RestoreFailure $e) {
            throw $e;
        } catch (Throwable) {
            throw new RestoreFailure('restore_preflight_failed');
        } finally {
            File::deleteDirectory($work);
        }
    }

    public function assertStorageArchiveSafe(string $archive): void
    {
        try {
            app(\App\Modules\Backup\Infrastructure\ZstdTarStorageRestorer::class)->preflight($archive);
        } catch (Throwable) {
            throw new RestoreFailure('storage_archive_preflight_failed');
        }
    }

    public function assertIdentity(array $header, array $manifest): void
    {
        $this->keys->assertAuthenticatedPackageIdentity($header, $manifest);
        if (($manifest['backup_type'] ?? null) !== BackupType::Full->value) {
            throw new RestoreFailure('portable_full_backup_required');
        }
        $proof = $manifest['application_key_proof'] ?? null;
        if (! is_array($proof)) throw new RestoreFailure('restore_application_key_proof_required');
        $this->keys->assertApplicationKeyProof($proof);
    }
}

