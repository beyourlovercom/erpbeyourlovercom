<?php

namespace Tests\Feature\Settings;

use App\Modules\Shell\Application\ApiConfigVault;
use Tests\TestCase;

final class ApiConfigVaultTest extends TestCase
{
    public function test_environment_seal_is_encrypted_and_overrides_drift_without_changing_original_file(): void
    {
        $dir = sys_get_temp_dir().'/api-vault-test-'.bin2hex(random_bytes(6));
        mkdir($dir, 0700);
        $path = $dir.'/api-protection.enc';
        try {
            config(['services.woocommerce.url' => 'https://shop.test', 'services.woocommerce.consumer_key' => 'SYNTHETIC_KEY', 'services.woocommerce.consumer_secret' => 'SYNTHETIC_SECRET', 'services.andy_core.url' => 'https://connector.test', 'services.andy_core.shared_secret' => 'SYNTHETIC_WP_FALLBACK']);
            $v = app(ApiConfigVault::class);
            $v->seal($path);
            self::assertStringNotContainsString('SYNTHETIC_SECRET', file_get_contents($path));
            config(['api_protection.vault_path' => $path, 'services.woocommerce.url' => 'https://wrong.test', 'services.woocommerce.consumer_secret' => 'DRIFT', 'services.andy_core.shared_secret' => 'WP_DRIFT']);
            $v->apply();
            self::assertSame('ready', config('api_protection.vault_status'));
            self::assertSame('https://shop.test', config('services.woocommerce.url'));
            self::assertSame('SYNTHETIC_SECRET', config('services.woocommerce.consumer_secret'));
            self::assertSame('SYNTHETIC_WP_FALLBACK', config('services.andy_core.shared_secret'));
            $v->initializeUnlockHash(password_hash('synthetic-passphrase', PASSWORD_DEFAULT));
            self::assertTrue(password_verify('synthetic-passphrase', $v->unlockHash()));
            unlink($path);
            $v->apply();
            self::assertSame('unavailable', config('api_protection.vault_status'));
            self::assertNull(config('services.woocommerce.consumer_secret'));
        } finally {
            @unlink($path);
            @unlink($path.'.lock');
            @rmdir($dir);
        }
    }
}
