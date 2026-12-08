<?php

namespace App\Modules\Backup\Application;

use Illuminate\Encryption\Encrypter;
use Throwable;

/**
 * R3 candidate: key readiness and proof only. No package extraction, restore
 * execution, credential transfer or HTTP entry. Package identity must be
 * supplied only after successful authenticated decryption and manifest checks.
 */
final class RestoreKeyPreflight
{
    public function assertConfigured(): void
    {
        $backup = $this->backupKey();
        $this->keyId();
        $application = $this->applicationKey();
        if (hash_equals($backup, $application)) {
            throw new RestoreFailure('restore_keys_not_independent');
        }
    }

    public function assertAuthenticatedPackageIdentity(array $header, array $manifest): void
    {
        $this->assertConfigured();
        $expected = $this->keyId();
        foreach ([$header['key_id'] ?? null, $manifest['encryption_key_id'] ?? null] as $actual) {
            if (! is_string($actual) || ! hash_equals($expected, $actual)) {
                throw new RestoreFailure('restore_key_id_mismatch');
            }
        }
    }

    /** Candidate proof for a future authenticated manifest; never contains a key. */
    public function createApplicationKeyProof(): array
    {
        $this->assertConfigured();
        $challenge = bin2hex(random_bytes(16));
        return ['version' => 1, 'challenge' => $challenge,
            'ciphertext' => $this->encrypter()->encryptString($this->message($challenge))];
    }

    public function assertApplicationKeyProof(array $proof): void
    {
        $this->assertConfigured();
        $challenge = $proof['challenge'] ?? null;
        $ciphertext = $proof['ciphertext'] ?? null;
        if (($proof['version'] ?? null) !== 1 || ! is_string($challenge)
            || preg_match('/^[a-f0-9]{32}$/D', $challenge) !== 1
            || ! is_string($ciphertext) || strlen($ciphertext) > 4096 || $ciphertext === '') {
            throw new RestoreFailure('restore_application_key_proof_invalid');
        }
        try {
            $actual = $this->encrypter()->decryptString($ciphertext);
        } catch (Throwable) {
            throw new RestoreFailure('restore_application_key_mismatch');
        }
        if (! hash_equals($this->message($challenge), $actual)) {
            throw new RestoreFailure('restore_application_key_mismatch');
        }
    }

    private function backupKey(): string
    {
        $configured = config('backup.encryption.key');
        $raw = is_string($configured) ? base64_decode($configured, true) : false;
        if ($raw === false || strlen($raw) !== 32) {
            throw new RestoreFailure('restore_backup_key_not_configured');
        }
        return $raw;
    }

    private function keyId(): string
    {
        $id = config('backup.encryption.key_id');
        if (! is_string($id) || preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $id) !== 1) {
            throw new RestoreFailure('restore_key_id_not_configured');
        }
        return $id;
    }

    private function applicationKey(): string
    {
        if (config('app.previous_keys', []) !== []) {
            throw new RestoreFailure('restore_application_key_rotation_review_required');
        }
        $key = config('app.key');
        if (! is_string($key) || $key === '') {
            throw new RestoreFailure('restore_application_key_not_configured');
        }
        $raw = str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7), true) : $key;
        if (! is_string($raw) || ! Encrypter::supported($raw, (string) config('app.cipher'))) {
            throw new RestoreFailure('restore_application_key_not_configured');
        }
        return $raw;
    }

    private function encrypter(): Encrypter
    {
        // Deliberately excludes previous-key fallback: the exact current key
        // must match. Previous-key migration requires separate review.
        return new Encrypter($this->applicationKey(), (string) config('app.cipher'));
    }

    private function message(string $challenge): string
    {
        return 'BYL-ERP-RESTORE-APP-KEY-PROOF/v1:'.$challenge;
    }
}

