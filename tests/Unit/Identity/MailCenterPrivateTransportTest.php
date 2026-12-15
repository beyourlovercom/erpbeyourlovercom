<?php

namespace Tests\Unit\Identity;

use App\Modules\Identity\Application\MailCenterPrivateTransport;
use PHPUnit\Framework\TestCase;

final class MailCenterPrivateTransportTest extends TestCase
{
    public function test_loopback_and_exact_private_tls_only(): void
    {
        $ca=tempnam(sys_get_temp_dir(),'mail-center-test-ca-');
        try {
            chmod($ca,0600);
            $this->assertSame(['proxy'=>''],MailCenterPrivateTransport::options('http://127.0.0.1:18746','loopback','',''));
            $options=MailCenterPrivateTransport::options('https://100.99.21.57:18746','private_tls','100.99.21.57',$ca);
            $this->assertSame($ca,$options['verify']);
            $this->assertTrue($options['curl'][CURLOPT_SSL_VERIFYPEER]);
            $this->assertSame(2,$options['curl'][CURLOPT_SSL_VERIFYHOST]);
            foreach (['http://100.99.21.57:18746','https://100.128.0.1:18746','https://100.99.21.58:18746','https://100.99.21.57:65536','https://100.99.21.57:18746/path','https://100.99.21.57:18746@evil.example','https://example.test:18746'] as $bad) {
                $this->assertNull(MailCenterPrivateTransport::options($bad,'private_tls','100.99.21.57',$ca));
            }
            $this->assertNull(MailCenterPrivateTransport::options('https://100.99.21.57:18746','private_tls','100.99.21.57',''));
            chmod($ca,0666);
            $this->assertNull(MailCenterPrivateTransport::options('https://100.99.21.57:18746','private_tls','100.99.21.57',$ca));
        } finally {unlink($ca);}
    }
}
