<?php

namespace App\Modules\Identity\Application;

use Closure;
use GuzzleHttp\TransferStats;
use Illuminate\Http\Client\ConnectionException;

/** One fresh signed attempt only for a precisely proven pre-HTTP HTTPS connection-establishment timeout on a private read. */
final class MailCenterReadConnectRetry
{
    public static function allowed(string $method, string $path, array $data): bool
    {
        if ($method === 'GET' && $data === []) {
            return $path === '/v1/settings'
                || preg_match('~\A/v1/mailboxes/[a-f0-9]{32}/(?:messages/[a-f0-9]{32}|folders/(?:inbox|sent)(?:/[1-9][0-9]{0,9}/[1-9][0-9]{0,9})?)\z~D', $path) === 1;
        }

        // Existing signed POST search is deliberately read-only; never admit arbitrary POST.
        return $method === 'POST' && preg_match('~\A/v1/mailboxes/[a-f0-9]{32}/folders/(?:inbox|sent|all_mail)/search\z~D', $path) === 1;
    }

    public static function preHttpConnectionTimeout(?TransferStats $stats): bool
    {
        if ($stats === null || $stats->hasResponse() || $stats->getHandlerErrorData() !== 28) {
            return false;
        }
        $h = $stats->getHandlerStats();
        // libcurl can report zero TCP timing for an incomplete TLS handshake, so
        // this is not a pure TCP failure detector. A reused connection can also
        // report zero connection timing. Require
        // no HTTP bytes uploaded/request emitted as well; otherwise fail closed.
        foreach (['connect_time', 'appconnect_time', 'http_code', 'request_size', 'size_upload'] as $key) {
            if (! is_numeric($h[$key] ?? null) || (float) $h[$key] !== 0.0) {
                return false;
            }
        }
        $total = $h['total_time'] ?? null;

        // Matches the existing 2s connect budget, not a 5/20s response timeout.
        return is_numeric($total) && (float) $total >= 1.8 && (float) $total <= 2.3;
    }

    /** @param Closure(Closure(TransferStats):void):mixed $attempt */
    public static function run(bool $privateTls, string $method, string $path, array $data, Closure $attempt): mixed
    {
        $eligible = $privateTls && self::allowed($method, $path, $data);
        for ($index = 0; $index < 2; $index++) {
            $stats = null;
            try {
                return $attempt(static function (TransferStats $value) use (&$stats): void {
                    $stats = $value;
                });
            } catch (ConnectionException $e) {
                if ($index !== 0 || ! $eligible || ! self::preHttpConnectionTimeout($stats)) {
                    throw $e;
                }
            }
        }
        throw new \LogicException('unreachable private read attempt');
    }
}
