<?php

namespace Tests\Unit\Identity;

use App\Modules\Identity\Application\MailCenterSigningKey;
use PHPUnit\Framework\TestCase;

final class MailCenterSigningKeyTest extends TestCase
{
    public function test_private_local_file_and_fail_closed_modes(): void
    {
        if (! function_exists('posix_geteuid')) {
            $this->markTestSkipped('POSIX owner verification required');
        }
        $dir = realpath(sys_get_temp_dir()).'/mail-key-test-'.bin2hex(random_bytes(12));
        mkdir($dir, 0700);
        $path = $dir.'/key';
        $link = $dir.'/link';
        $key = random_bytes(32);
        try {
            file_put_contents($path, $key);
            chmod($path, 0600);
            $this->assertSame($key, MailCenterSigningKey::resolve($path));
            $this->assertNull(MailCenterSigningKey::resolve($path, base64_encode($key)));
            $this->assertSame($key, MailCenterSigningKey::resolve('', base64_encode($key)));
            $this->assertNull(MailCenterSigningKey::resolve('', 'invalid'));
            $this->assertNull(MailCenterSigningKey::resolve($dir.'/missing', base64_encode($key)));
            $this->assertNull(MailCenterSigningKey::resolve('key'));
            symlink($path, $link);
            $this->assertNull(MailCenterSigningKey::resolve($link));
            chmod($path, 0644);
            $this->assertNull(MailCenterSigningKey::resolve($path));
            chmod($path, 0600);
            chmod($dir, 0755);
            $this->assertNull(MailCenterSigningKey::resolve($path));
            chmod($dir, 0700);
            file_put_contents($path, random_bytes(31));
            $this->assertNull(MailCenterSigningKey::resolve($path));
            file_put_contents($path, random_bytes(33));
            $this->assertNull(MailCenterSigningKey::resolve($path));
        } finally {
            chmod($dir, 0700);
            if (is_link($link)) unlink($link);
            if (is_file($path)) unlink($path);
            rmdir($dir);
        }
    }
}
