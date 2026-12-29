<?php

namespace App\Modules\Identity\Application;

use App\Modules\Identity\Experience\Controllers\GretaAliasController;
use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Throwable;

/** Separate native identity for the existing alias; the delegated physical mailbox is never sendable. */
final class MailNativeGretaAliasScope
{
    public const ADDRESS = 'greta@beyourlover.com';

    public static function mailbox(): string
    {
        return substr(hash('sha256', 'andy-mail-native:greta-alias:v1'), 0, 32);
    }

    public function enabled(User $actor): bool
    {
        if (config('mail-native.send_enabled') !== true || config('mail-native.greta_alias_send_enabled') !== true
            || ! class_exists(GretaAliasController::class)) {
            return false;
        }
        $req = Request::create('/native/alias-authority', 'GET');
        $req->setUserResolver(fn () => $actor);

        return app(GretaAliasController::class)->composeEnabled($req);
    }

    private function call(User $actor, string $method, string $suffix, array $payload = []): array
    {
        if (! $this->enabled($actor)) {
            return ['status' => 403, 'data' => []];
        }
        $allowed = $method === 'GET' && $payload === [] && preg_match('~^(?:operations(?:/[a-f0-9]{64})?|reply-target/[a-f0-9]{32}|inbox(?:/[a-f0-9]{32})?|messages/[a-f0-9]{32}(?:/attachments/[0-9]{1,6})?)$~D', $suffix);
        $allowed = $allowed || $method === 'POST' && $suffix === 'send';
        if (! $allowed) {
            return ['status' => 403, 'data' => []];
        }
        $endpoint = (string) config('byl_mail_center.endpoint');
        $options = MailCenterPrivateTransport::options($endpoint, (string) config('byl_mail_center.transport'),
            (string) config('byl_mail_center.private_peer'), (string) config('byl_mail_center.private_ca'));
        // Exact old alias transport policy, never fall back to generic or Support.
        $keyFile = (string) config('byl_mail_center.signing_key_file');
        if (config('byl_mail_center.transport') !== 'private_tls' || config('byl_mail_center.signing_key') !== '' || $options === null || $keyFile === '') {
            return ['status' => 503, 'data' => []];
        }
        $key = MailCenterSigningKey::resolve($keyFile);
        if (! is_string($key) || strlen($key) !== 32) {
            return ['status' => 503, 'data' => []];
        }
        try {
            require_once base_path('apps/byl-mail-center/erp_contract.php');
            $path = '/v1/alias/greta/'.$suffix;
            $body = $method === 'POST' ? json_encode((object) $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) : '';
            $headers = \bylMailCenterHeaders($key, $method, $path, 'erp-'.$actor->getAuthIdentifier(), (string) time(), bin2hex(random_bytes(16)), $body);
            $client = Http::acceptJson()->withHeaders($headers)->connectTimeout(2)->timeout(5)->withoutRedirecting()->withOptions($options);
            if ($method === 'POST') {
                $client = $client->withBody($body, 'application/json');
            }
            $res = $client->send($method, $endpoint.$path);
            $data = $res->json();

            return ['status' => $res->status(), 'data' => is_array($data) ? $data : []];
        } catch (Throwable) {
            return ['status' => 503, 'data' => []];
        }
    }

    public function profile(User $actor): ?array
    {
        $res = $this->call($actor, 'GET', 'operations');
        $data = $res['data'];
        if ($res['status'] !== 200 || ($data['operation_receipt'] ?? false) !== true || ($data['version'] ?? null) !== 1
            || ! is_array($data['items'] ?? null) || ! array_is_list($data['items']) || count($data['items']) > 20) {
            return null;
        }
        $seen = [];
        foreach ($data['items'] as $row) {
            if (! $this->receiptValid($row) || isset($seen[$row['id']])) {
                return null;
            }
            $seen[$row['id']] = true;
        }

        return ['address' => self::ADDRESS, 'items' => $data['items']];
    }

    private function receiptValid(mixed $row): bool
    {
        return is_array($row) && is_string($row['id'] ?? null) && preg_match('/^[a-f0-9]{32}$/D', $row['id'])
            && in_array($row['state'] ?? null, ['queued', 'sending', 'accepted', 'failed', 'uncertain'], true)
            && array_key_exists('accepted_at', $row) && ($row['accepted_at'] === null || is_int($row['accepted_at']) && $row['accepted_at'] > 0);
    }

    public function recover(User $actor, string $operation): array
    {
        abort_unless(preg_match('/^[a-f0-9]{64}$/D', $operation) && $this->profile($actor) !== null, 403);
        $r = $this->call($actor, 'GET', 'operations/'.$operation);
        abort_if($r['status'] === 200 && ! $this->receiptValid($r['data']), 503);

        return $r;
    }

    public function replyTarget(User $actor, string $original): ?array
    {
        abort_unless(preg_match('/^[a-f0-9]{32}$/D', $original) && $this->profile($actor) !== null, 403);
        $r = $this->call($actor, 'GET', 'reply-target/'.$original);
        if ($r['status'] !== 200 || ($r['data']['id'] ?? null) !== $original || ! filter_var($r['data']['recipient'] ?? null, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        return ['id' => $original, 'reply_target' => $r['data']['recipient'], 'subject' => (string) ($r['data']['subject'] ?? '')];
    }

    public function inbox(User $actor, ?string $cursor): array
    {
        abort_unless(($cursor === null || preg_match('/^[a-f0-9]{32}$/D', $cursor)) && $this->profile($actor) !== null, 403);
        $r = $this->call($actor, 'GET', 'inbox'.($cursor === null ? '' : '/'.$cursor));
        abort_unless($r['status'] === 200 && ($r['data']['address'] ?? null) === self::ADDRESS && ($r['data']['folder'] ?? null) === 'inbox', $r['status'] === 404 ? 404 : 503);

        return $r['data'];
    }

    public function detail(User $actor, string $original): array
    {
        abort_unless(preg_match('/^[a-f0-9]{32}$/D', $original) && $this->profile($actor) !== null, 403);
        $r = $this->call($actor, 'GET', 'messages/'.$original);
        abort_unless($r['status'] === 200, $r['status'] === 404 ? 404 : 503);

        return $r['data'];
    }

    public function submit(User $actor, array $data): array
    {
        abort_unless($this->profile($actor) !== null && is_string($data['idempotency_key'] ?? null)
            && preg_match('/^[a-f0-9]{64}$/D', $data['idempotency_key']) && ! isset($data['forward_source']), 403);
        $message = $data['message'] ?? [];
        abort_unless(is_array($message) && ! array_diff(array_keys($message), ['to', 'subject', 'body', 'body_html', 'erp_signature'])
            && is_string($message['body'] ?? null) && trim($message['body']) !== '' && strlen($message['body']) <= 245000, 422);
        $payload = ['idempotency_key' => $data['idempotency_key'], 'body' => $message['body']];
        if (isset($data['reply_to'])) {
            $source = $data['reply_to'];
            $target = is_string($source) ? $this->replyTarget($actor, $source) : null;
            abort_unless($target && is_array($message['to'] ?? null) && count($message['to']) === 1
                && strcasecmp($message['to'][0], $target['reply_target']) === 0, 422);
            $payload['reply_to'] = $source; // Provider derives recipient and subject itself again.
        } else {
            abort_unless(is_array($message['to'] ?? null) && array_is_list($message['to']) && count($message['to']) >= 1 && count($message['to']) <= 20
                && is_string($message['subject'] ?? null) && trim($message['subject']) !== '' && strlen($message['subject']) <= 1000, 422);
            foreach ($message['to'] as $addr) {
                abort_unless(is_string($addr) && strlen($addr) <= 254 && filter_var($addr, FILTER_VALIDATE_EMAIL), 422);
            }
            $payload += ['to' => $message['to'], 'subject' => $message['subject']];
        }
        if (($message['erp_signature'] ?? false) === true) {
            abort_unless(is_string($message['body_html'] ?? null) && strlen($message['body_html']) <= 250000, 422);
            $payload += ['erp_signature' => true, 'body_html' => $message['body_html']];
        }

        return $this->call($actor, 'POST', 'send', $payload);
    }
}
