<?php

namespace App\Modules\Identity\Application;

/** Explicit pilot transport: never fall back to plaintext or public DNS. */
final class MailCenterPrivateTransport
{
    public static function options(string $endpoint, string $mode, string $peer, string $ca): ?array
    {
        if ($mode === 'loopback') {
            if (! preg_match('~^http://127\.0\.0\.1:([1-9][0-9]{0,4})$~D', $endpoint, $m) || (int) $m[1] > 65535) {
                return null;
            }
            return ['proxy'=>''];
        }
        if ($mode !== 'private_tls'
            || ! preg_match('~^https://(100\.(?:6[4-9]|[7-9][0-9]|1[01][0-9]|12[0-7])\.[0-9]{1,3}\.[0-9]{1,3}):([1-9][0-9]{0,4})$~D', $endpoint, $m)
            || filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false
            || $m[1] !== $peer || (int) $m[2] > 65535
            || ! str_starts_with($ca, '/') || is_link($ca) || ! is_file($ca) || ! is_readable($ca)) {
            return null;
        }
        // CA is a separately provisioned administrator-controlled trust anchor.
        // Never allow an employee request to provide a URL, peer or CA path.
        if (fileperms($ca) === false || (fileperms($ca) & 0022) !== 0) {
            return null;
        }
        return ['proxy'=>'','verify'=>$ca,'curl'=>[CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2]];
    }
}
