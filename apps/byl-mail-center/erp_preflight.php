<?php
declare(strict_types=1);

// Read-only joint S5 preflight. Run as the ERP service's Unix account.
// Arguments are paths and addresses only, never the secret itself.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__.'/../../app/Modules/Identity/Application/MailCenterSigningKey.php';
require_once __DIR__.'/../../app/Modules/Identity/Application/MailCenterPrivateTransport.php';
require_once __DIR__.'/erp_contract.php';

use App\Modules\Identity\Application\MailCenterSigningKey;
use App\Modules\Identity\Application\MailCenterPrivateTransport;

function result(string $status, int $exit): never {
    echo $status.PHP_EOL;
    exit($exit);
}

if ($argc !== 5 || ! extension_loaded('curl')) {
    result('BLOCKED: usage: php erp_preflight.php ENDPOINT PEER CA_PATH SIGNING_KEY_FILE', 2);
}
[, $endpoint, $peer, $ca, $file] = $argv;
$key = MailCenterSigningKey::resolve($file);
if ($file === '' || $key === null) {
    result('BLOCKED: SIGNING_KEY_FILE_MISSING_OR_NOT_PRIVATE', 2);
}
$transport = MailCenterPrivateTransport::options($endpoint, 'private_tls', $peer, $ca);
if ($transport === null) {
    result('BLOCKED: PRIVATE_TLS_CONFIGURATION_INVALID', 2);
}

function requestHealth(string $endpoint, array $transport, array $headers): array {
    $body = '';
    $ch = curl_init($endpoint.'/v1/health');
    if ($ch === false) {
        return [0, null];
    }
    try {
        $list = ['Accept: application/json'];
        foreach ($headers as $name => $value) $list[] = $name.': '.$value;
        curl_setopt_array($ch, [
            CURLOPT_HTTPGET => true,
            CURLOPT_HTTPHEADER => $list,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_CAINFO => $transport['verify'],
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_WRITEFUNCTION => static function ($ch, string $part) use (&$body): int {
                if (strlen($body)+strlen($part)>8192) return 0;
                $body .= $part;
                return strlen($part);
            },
        ]);
        if (curl_exec($ch) === false) {
            return [0, null];
        }
        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), json_decode($body, true)];
    } finally {
        curl_close($ch);
    }
}

try {
    $actor = 'erp-health-uat';
    $path = '/v1/health';
    $headers = bylMailCenterHeaders($key, 'GET', $path, $actor, (string)time(), bin2hex(random_bytes(16)), '');
    [$status, $data] = requestHealth($endpoint, $transport, $headers);
    if ($status !== 200 || ! is_array($data) || ($data['healthy'] ?? null) !== true) {
        result('BLOCKED: SIGNED_HEALTH_NOT_CONFIRMED HTTP_'.(string)$status, 1);
    }
    echo "PRIVATE_TLS_SIGNED_HEALTH_PASS\n";
    if (requestHealth($endpoint, $transport, $headers)[0] !== 401) {
        result('FAIL: REPLAY_NOT_REJECTED', 1);
    }
    echo "REPLAY_REJECTION_PASS\n";
    $headers['X-BYL-Nonce'] = bin2hex(random_bytes(16));
    $headers['X-BYL-Signature'] = str_repeat('0', 64);
    if (requestHealth($endpoint, $transport, $headers)[0] !== 401) {
        result('FAIL: INVALID_SIGNATURE_NOT_REJECTED', 1);
    }
    result('S5_READ_ONLY_SIGNED_PREFLIGHT_PASS', 0);
} catch (Throwable) {
    result('BLOCKED: PREFLIGHT_FAILED_WITHOUT_SECRET_OUTPUT', 1);
}
