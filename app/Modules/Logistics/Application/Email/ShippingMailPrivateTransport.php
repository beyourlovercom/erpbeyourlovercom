<?php

namespace App\Modules\Logistics\Application\Email;

use App\Modules\Identity\Application\MailCenterPrivateTransport;
use App\Modules\Identity\Application\MailCenterSigningKey;
use Illuminate\Support\Facades\Http;
use Throwable;

/** Fixed service identity and separately provisioned private TLS/HMAC sending lane. */
final class ShippingMailPrivateTransport implements ShippingMailTransport
{
    public const SENDER = 'shipping@beyourlover.com';

    public const REPLY_TO = 'support@beyourlover.com';

    public const ACTOR = 'erp-shipping-service';

    private const PATH = '/v1/shipping/outbox';

    private const STATES = ['queued', 'sending', 'accepted', 'failed', 'uncertain', 'not_found', 'unavailable'];

    private const FAILURES = ['expired_unclaimed', 'smtp_rejected', 'smtp_predata_failure', 'smtp_unknown', 'worker_abandoned', 'alias_unverified'];

    public function submit(array $payload, string $idempotencyKey): array
    {
        $body = self::encode($payload, $idempotencyKey);
        if ($body === null || ! ShippingSenderDirectory::verified((string) ($payload['sender'] ?? ''))) {
            return $this->unavailable($idempotencyKey);
        }

        return $this->call('POST', self::PATH, $idempotencyKey, $body, hash('sha256', $body), $payload['sender']);
    }

    public function status(string $idempotencyKey): array
    {
        if (! self::validKey($idempotencyKey)) {
            return $this->unavailable($idempotencyKey);
        }

        return $this->call('GET', self::PATH.'/'.$idempotencyKey, $idempotencyKey, '', null);
    }

    /** Deterministic provider request hash; the ERP ledger can verify later GET receipts. */
    public static function requestHash(array $payload, string $idempotencyKey): ?string
    {
        $raw = self::encode($payload, $idempotencyKey);

        return $raw === null ? null : hash('sha256', $raw);
    }

    public static function validKey(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[a-f0-9]{64}$/D', $id) === 1;
    }

    private static function encode(array $payload, string $id): ?string
    {
        if (! self::validKey($id) || count($payload) !== 5 || ! ShippingSenderDirectory::valid($payload['sender'] ?? null) || array_diff(array_keys($payload), ['sender', 'to', 'subject', 'text', 'html'])) {
            return null;
        }
        foreach (['to', 'subject', 'text', 'html'] as $field) {
            if (! is_string($payload[$field] ?? null) || trim($payload[$field]) === '' || str_contains($payload[$field], "\0")) {
                return null;
            }
        }
        if (strlen($payload['to']) > 254 || ! filter_var($payload['to'], FILTER_VALIDATE_EMAIL)
            || preg_match('/[\r\n]/', $payload['to'].$payload['subject'])
            || mb_strlen($payload['subject']) > 250 || strlen($payload['text']) > 65536 || strlen($payload['html']) > 131072) {
            return null;
        }
        try {
            return json_encode(['idempotency_key' => $id, 'sender' => $payload['sender'], 'to' => $payload['to'], 'subject' => $payload['subject'],
                'text' => $payload['text'], 'html' => $payload['html']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }
    }

    private function call(string $method, string $path, string $id, string $body, ?string $expectedHash, ?string $expectedSender = null): array
    {
        $cfg = (array) config('shipping_mail_transport', []);
        if (($cfg['enabled'] ?? false) !== true || ! app()->environment('production')) {
            return $this->unavailable($id);
        }
        $endpoint = (string) ($cfg['endpoint'] ?? '');
        $keyFile = (string) ($cfg['signing_key_file'] ?? '');
        // No fallback to existing employee mailbox routes or credentials.
        foreach (['byl_mail_center', 'byl_mail_center.support_read', 'byl_mail_center.support_sender'] as $existing) {
            if ($endpoint === (string) config($existing.'.endpoint', '') || $keyFile === (string) config($existing.'.signing_key_file', '')) {
                return $this->unavailable($id);
            }
        }
        $options = MailCenterPrivateTransport::options($endpoint, 'private_tls',
            (string) ($cfg['private_peer'] ?? ''), (string) ($cfg['private_ca'] ?? ''));
        $key = MailCenterSigningKey::resolve($keyFile);
        if ($options === null || $key === null) {
            return $this->unavailable($id);
        }

        $fallback = $method === 'POST' ? $this->receipt($id, 'uncertain', $expectedHash, null, null, $expectedSender) : $this->unavailable($id);
        try {
            require_once base_path('apps/byl-mail-center/erp_contract.php');
            $nonce = bin2hex(random_bytes(16));
            $headers = \bylMailCenterHeaders($key, $method, $path, self::ACTOR, (string) time(), $nonce, $body);
            $client = Http::acceptJson()->withHeaders($headers)->connectTimeout(2)->timeout(5)->withoutRedirecting()->withOptions($options);
            // One request only. No retry, redirect, generic mailbox or alternate recipient.
            $response = ($method === 'POST' ? $client->withBody($body, 'application/json') : $client)->send($method, $endpoint.$path);
            $raw = $response->body();
            if (strlen($raw) > 4096) {
                return $fallback;
            }
            $status = $response->status();
            $signature = (string) $response->header('X-BYL-Shipping-Receipt');
            $material = json_encode(['BYL-SHIPPING-RECEIPT-V2', $method, $path, $nonce, (string) $status, hash('sha256', $raw)],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            if (! preg_match('/^[a-f0-9]{64}$/D', $signature) || ! hash_equals(hash_hmac('sha256', $material, $key), $signature)) {
                return $fallback;
            }
            $data = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
            if (! $this->validReceipt($data, $id, $status, $method, $expectedHash, $expectedSender)) {
                return $fallback;
            }

            return $data;
        } catch (Throwable) {
            // The provider may already have accepted the operation. Only read its exact status next.
            return $fallback;
        }
    }

    private function validReceipt(mixed $data, string $id, int $status, string $method, ?string $expectedHash, ?string $expectedSender): bool
    {
        $keys = ['idempotency_key', 'state', 'request_hash', 'sender', 'reply_to', 'accepted_at', 'failure_code'];
        if (! is_array($data) || count($data) !== count($keys) || array_diff($keys, array_keys($data))
            || $data['idempotency_key'] !== $id || $data['reply_to'] !== self::REPLY_TO
            || ! in_array($data['state'], self::STATES, true)) {
            return false;
        }
        $state = $data['state'];
        if ($state === 'not_found') {
            return $method === 'GET' && $data['sender'] === null && $status === 404 && $data['request_hash'] === null && $data['accepted_at'] === null && $data['failure_code'] === null;
        }
        if ($state === 'unavailable') {
            return $status === 503 && ($data['sender'] === null || ($expectedSender !== null && $data['sender'] === $expectedSender)) && $data['request_hash'] === null && $data['accepted_at'] === null && $data['failure_code'] === null;
        }
        if (! ShippingSenderDirectory::valid($data['sender']) || ($expectedSender !== null && $data['sender'] !== $expectedSender) || ! in_array($status, [200, 202], true) || ! self::validKey($data['request_hash'])
            || ($expectedHash !== null && ! hash_equals($expectedHash, $data['request_hash']))) {
            return false;
        }
        if ($state === 'accepted') {
            return is_int($data['accepted_at']) && $data['accepted_at'] > 0 && $data['accepted_at'] <= time() + 60 && $data['failure_code'] === null;
        }
        if ($data['accepted_at'] !== null) {
            return false;
        }

        return in_array($state, ['failed', 'uncertain'], true)
            ? in_array($data['failure_code'], self::FAILURES, true) : $data['failure_code'] === null;
    }

    private function unavailable(string $id): array
    {
        return $this->receipt($id, 'unavailable', null, null, null);
    }

    private function receipt(string $id, string $state, ?string $hash, ?int $acceptedAt, ?string $failure, ?string $sender = null): array
    {
        return ['idempotency_key' => $id, 'state' => $state, 'request_hash' => $hash, 'sender' => $sender,
            'reply_to' => self::REPLY_TO, 'accepted_at' => $acceptedAt, 'failure_code' => $failure];
    }
}
