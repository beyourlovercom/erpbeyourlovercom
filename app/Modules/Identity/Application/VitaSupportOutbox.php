<?php

namespace App\Modules\Identity\Application;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Support\Application\SupportReplyReceipts;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Vita-only sending through the independent, pinned private outbox. */
final class VitaSupportOutbox
{
    public const ADDRESS = 'vita@beyourlover.com';

    public function applies(User $actor, string $mailbox): bool
    {
        return SupportTriageAccess::allows($actor) && SupportTriageAccess::mailbox() === $mailbox;
    }

    public function live(User $actor, string $mailbox): bool
    {
        return $this->call($actor, $mailbox, 'GET')['status'] === 200;
    }

    public function call(User $actor, string $mailbox, string $method, ?string $job = null, array $data = [], ?string $forwardSource = null, ?array $operation = null, ?array $localSent = null): array
    {
        if (! $this->applies($actor, $mailbox) || ! in_array($method, ['GET', 'POST'], true)
            || ($job !== null && ($method !== 'GET' || ! preg_match('/^[a-f0-9]{32}$/D', $job)))
            || ($forwardSource !== null && ($method !== 'POST' || isset($data['reply_to']) || ! preg_match('/^[a-f0-9]{32}$/D', $forwardSource)))
            || ($operation !== null && ($method !== 'GET' || $job !== null))
            || ($method === 'GET' && $data !== []) || ($method === 'POST' && ! $this->composeFields($data))) {
            return ['status' => 403, 'data' => []];
        }
        if ($localSent !== null && ($method !== 'GET' || $job !== null || $operation !== null || $forwardSource !== null
            || (string) $actor->getAuthIdentifier() !== '18' || config('mail-native.vita_local_sent_enabled') !== true)) {
            return ['status' => 403, 'data' => []];
        }
        if ($forwardSource !== null) {
            $source = app(MailCenterSettingsGateway::class)->call($actor, 'GET', '/v1/mailboxes/'.$mailbox.'/messages/'.$forwardSource);
            if ($source['status'] !== 200) {
                return ['status' => $source['status'], 'data' => []];
            }
            if (isset($source['data']['id']) && $source['data']['id'] !== $forwardSource) {
                return ['status' => 403, 'data' => []];
            }
        }
        $cfg = (array) config('byl_mail_center.support_sender', []);
        $read = (array) config('byl_mail_center.support_read', []);
        if (($cfg['enabled'] ?? false) !== true || ! app()->environment('production')
            || config('byl_mail_center.support_workspace') !== true || config('byl_mail_center.pilot')) {
            return ['status' => 403, 'data' => []];
        }
        $actorId = 'erp-'.(string) $actor->getAuthIdentifier();
        $endpoint = (string) ($cfg['endpoint'] ?? '');
        if ($endpoint === '' || $endpoint === config('byl_mail_center.endpoint') || $endpoint === ($read['endpoint'] ?? null)) {
            return ['status' => 503, 'data' => []];
        }
        $transport = MailCenterPrivateTransport::options($endpoint, 'private_tls',
            (string) ($cfg['private_peer'] ?? ''), (string) ($cfg['private_ca'] ?? ''));
        $senderKey = MailCenterSigningKey::resolve((string) ($cfg['signing_key_file'] ?? ''));
        $readKey = MailCenterSigningKey::resolve((string) ($read['signing_key_file'] ?? ''));
        $personalKey = MailCenterSigningKey::resolve((string) config('byl_mail_center.signing_key_file', ''),
            (string) config('byl_mail_center.signing_key', ''));
        if ($transport === null || ! $senderKey || ! $readKey || ! $personalKey
            || hash_equals($senderKey, $readKey) || hash_equals($senderKey, $personalKey)) {
            return ['status' => 503, 'data' => []];
        }
        $path = '/v1/mailboxes/'.$mailbox.'/outbox';
        $send = function (string $verb, string $target, array $body = []) use ($endpoint, $transport, $senderKey, $actorId): array {
            require_once base_path('apps/byl-mail-center/erp_contract.php');
            $payload = $verb === 'POST' ? json_encode((object) $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) : '';
            $client = Http::acceptJson()->withHeaders(\bylMailCenterHeaders($senderKey, $verb, $target, $actorId, (string) time(),
                bin2hex(random_bytes(16)), $payload))->connectTimeout(2)->timeout(5)->withoutRedirecting()->withOptions($transport);
            $response = ($verb === 'POST' ? $client->withBody($payload, 'application/json') : $client)->send($verb, $endpoint.$target);

            return ['status' => $response->status(), 'data' => $response->json()];
        };
        try {
            // Local Sent carries a distinct original identity and never observes or
            // mutates operation receipts. Only the scoped Vita gateway may call it.
            if ($localSent !== null) {
                return $this->localSentRead($send, $path, $localSent);
            }
            $list = $send('GET', $path);
            $body = $list['data'];
            if ($list['status'] !== 200 || ! is_array($body) || ($body['capabilities']['send'] ?? false) !== true
                || ($body['actor'] ?? null) !== $actorId || ($body['mailbox'] ?? null) !== $mailbox
                || ($body['sender'] ?? null) !== self::ADDRESS
                || ! is_array($body['jobs'] ?? null) || ! array_is_list($body['jobs'])
                || count($body['jobs']) > 100) {
                return ['status' => 503, 'data' => []];
            }
            $rows = array_map(fn ($row) => $this->receipt($row), $body['jobs']);
            if (in_array(null, $rows, true)) {
                return ['status' => 503, 'data' => []];
            }
            $this->captureReplyEvidence(fn () => app(SupportReplyReceipts::class)->observe($actor, $mailbox, $body['jobs']));
            $this->captureReplyEvidence(fn () => app(MailCenterStatus::class)->observe($actor, $mailbox, $body['jobs']));
            // Optional bounded metadata-only recovery window from the pinned sender.
            $evidence = $body['receipt_evidence'] ?? null;
            if (is_array($evidence) && array_is_list($evidence) && count($evidence) <= 200) {
                $this->captureReplyEvidence(fn () => app(MailCenterStatus::class)->observe($actor, $mailbox, $evidence));
                $this->captureReplyEvidence(fn () => app(SupportReplyReceipts::class)->observe($actor, $mailbox, $evidence));
            }
            $complete = is_array($evidence) && array_is_list($evidence) && count($evidence) <= 200
                && ($body['receipt_evidence_truncated'] ?? null) === false;
            if ($complete) {
                foreach ($evidence as $record) {
                    if (! is_array($record) || ! is_string($record['id'] ?? null) || ! preg_match('/^[a-f0-9]{32}$/D', $record['id'])
                        || ! is_string($record['request_hash'] ?? null) || ! preg_match('/^[a-f0-9]{64}$/D', $record['request_hash'])
                        || ! array_key_exists('reply_to', $record) || ($record['reply_to'] !== null && (! is_string($record['reply_to']) || ! preg_match('/^[a-f0-9]{32}$/D', $record['reply_to'])))
                        || ! in_array($record['state'] ?? null, ['queued', 'sending', 'accepted', 'failed', 'uncertain'], true)
                        || ($record['state'] === 'accepted' && (! is_int($record['accepted_at'] ?? null) || $record['accepted_at'] <= 0 || $record['accepted_at'] > 4102444800))) {
                        $complete = false;
                        break;
                    }
                }
            }
            $exactEvidence = array_merge($body['jobs'], is_array($evidence) && array_is_list($evidence) && count($evidence) <= 200 ? $evidence : []);
            $statusService = app(MailCenterStatus::class);
            if ($operation !== null) {
                $action = ($operation['cancel_unclaimed'] ?? false) === true ? 'cancelUnclaimed' : 'operation';
                $recovery = $statusService->{$action}($actor, $mailbox, $operation['idempotency_key'],
                    $operation['source_message_id'] ?? null, $operation['kind'], $exactEvidence, $complete);
                if (in_array($recovery['state'], ['failed', 'uncertain'], true) && isset($recovery['id'])) {
                    foreach ($rows as $row) {
                        if ($row['id'] === $recovery['id'] && $row['state'] === $recovery['state']) {
                            $recovery['failure_reason'] = $row['failure_reason'];
                            $recovery['smtp_code'] = $row['smtp_code'];
                            break;
                        }
                    }
                }

                return ['status' => 200, 'data' => $recovery];
            }
            if (($body['receipt_evidence_truncated'] ?? false) === true) {
                Log::warning('Support receipt recovery window exceeded its bounded capacity.');
            }
            if ($method === 'GET' && $job === null) {
                $statuses = app(MailCenterStatus::class)->projectJobs($actor, $mailbox, array_column($rows, 'id'));
                foreach ($rows as &$r) {
                    if (isset($statuses[$r['id']])) {
                        $r = array_merge($r, $statuses[$r['id']]);
                    }
                }
                unset($r);

                return ['status' => 200, 'data' => ['items' => $rows, 'next' => null,
                    'source_quote_images' => ($body['capabilities']['source_quote_images'] ?? false) === true]];
            }
            if ($method === 'POST') {
                if (array_key_exists('quote_source', $data) && (config('mail-native.vita_source_quote_images_enabled') !== true
                    || ($body['capabilities']['source_quote_images'] ?? false) !== true
                    || $data['quote_source'] !== ($data['reply_to'] ?? $forwardSource))) {
                    return ['status' => 422, 'data' => []];
                }
                $origin = $data['reply_to'] ?? $forwardSource;
                $kind = isset($data['reply_to']) ? 'reply' : ($forwardSource !== null ? 'forward' : 'compose');
                $admission = $statusService->admit($actor, $mailbox, $data['idempotency_key'], $origin, $kind);
                if ($admission === 'cancelled') {
                    return ['status' => 202, 'data' => ['id' => null, 'status' => 'cancelled']];
                }
                if ($admission === 'conflict') {
                    return ['status' => 409, 'data' => []];
                }
                if ($admission === 'unavailable') {
                    return ['status' => 503, 'data' => []];
                }
                $known = $statusService->operation($actor, $mailbox, $data['idempotency_key'], $origin, $kind, $exactEvidence, $complete);
                $hash = hash('sha256', $data['idempotency_key']);
                $hashSeen = (bool) array_filter($exactEvidence, fn ($r) => is_array($r) && ($r['request_hash'] ?? null) === $hash);
                if ($admission === 'existing' || $hashSeen || isset($known['id'])) {
                    return ['status' => 202, 'data' => ['id' => $known['id'] ?? null, 'status' => $known['state'] === 'pending' ? 'submitted' : ($known['state'] === 'unknown' ? 'uncertain' : $known['state'])]];
                }
            }
            $result = $method === 'POST' ? $send('POST', $path, $data) : $send('GET', $path.'/'.$job);
            if (! in_array($result['status'], [200, 201, 202], true)) {
                if ($method === 'POST' && $result['status'] < 500) {
                    return ['status' => 503, 'data' => []];
                }

                return ['status' => $result['status'], 'data' => []];
            }
            $row = $this->receipt($result['data']);
            if (! $row || ($job !== null && $job !== $row['id'])) {
                return ['status' => 503, 'data' => []];
            }
            if ($method === 'POST') {
                if (isset($data['reply_to'])) {
                    $alreadyListed = in_array($row['id'], array_column($rows, 'id'), true);
                    $this->captureReplyEvidence(fn () => app(SupportReplyReceipts::class)->remember(
                        $actor, $mailbox, $data['reply_to'], $result['data'], $alreadyListed));
                }
                $origin = $data['reply_to'] ?? $forwardSource;
                if ($origin !== null) {
                    $alreadyListed = in_array($row['id'], array_column($rows, 'id'), true);
                    $this->captureReplyEvidence(fn () => app(MailCenterStatus::class)->remember($actor, $mailbox, $origin, isset($data['reply_to']) ? 'reply' : 'forward', $result['data'], $alreadyListed));
                }
                // An accepted duplicate ACK without a timestamp is not a delivery receipt.
                // Subsequent exact evidence can resolve it without creating a new operation.
                $sendState = $row['state'] === 'accepted' ? 'uncertain' : $row['state'];

                return ['status' => $result['status'], 'data' => ['id' => $row['id'], 'status' => $sendState]];
            }
            $this->captureReplyEvidence(fn () => app(SupportReplyReceipts::class)->observe($actor, $mailbox, [$result['data']]));
            $this->captureReplyEvidence(fn () => app(MailCenterStatus::class)->observe($actor, $mailbox, [$result['data']]));
            $statuses = app(MailCenterStatus::class)->projectJobs($actor, $mailbox, [$row['id']]);

            return ['status' => 200, 'data' => array_merge($row, $statuses[$row['id']] ?? [])];
        } catch (Throwable) {
            return ['status' => 503, 'data' => []];
        }
    }

    /** Non-network signature transport is injected by call(); no new sender. */
    private function localSentRead(callable $send, string $path, array $request): array
    {
        if (array_keys($request) === ['job'] && is_string($request['job']) && preg_match('/^[a-f0-9]{32}$/D', $request['job'])) {
            $result = $send('GET', $path.'/local-sent/'.$request['job']);
            if ($result['status'] !== 200) {
                return ['status' => $result['status'], 'data' => []];
            }
            $row = $result['data'];
            if (! $this->localSentRow($row) || $row['id'] !== $request['job']) {
                return ['status' => 503, 'data' => []];
            }

            return ['status' => 200, 'data' => $row];
        }
        if (array_keys($request) !== ['query', 'offset', 'limit'] || ! is_string($request['query']) || mb_strlen($request['query']) > 200
            || ! is_int($request['offset']) || $request['offset'] < 0 || $request['offset'] > 500
            || ! is_int($request['limit']) || $request['limit'] < 1 || $request['limit'] > 50) {
            return ['status' => 422, 'data' => []];
        }
        $result = $send('POST', $path.'/local-sent/search', $request);
        if ($result['status'] !== 200) {
            return ['status' => $result['status'], 'data' => []];
        }
        $data = $result['data'];
        if (! is_array($data) || ($data['source'] ?? null) !== 'vita_local_sent' || ! is_array($data['items'] ?? null) || ! array_is_list($data['items'])
            || count($data['items']) > $request['limit'] || ! is_int($data['total'] ?? null) || $data['total'] < 0 || $data['total'] > 500
            || ! array_key_exists('next', $data) || ($data['next'] !== null && (! is_int($data['next']) || $data['next'] !== $request['offset'] + $request['limit']))) {
            return ['status' => 503, 'data' => []];
        }
        $ids = [];
        foreach ($data['items'] as $row) {
            if (! $this->localSentRow($row) || isset($ids[$row['id']]) || isset($row['body_html']) || isset($row['text'])) {
                return ['status' => 503, 'data' => []];
            }
            $ids[$row['id']] = true;
        }

        return ['status' => 200, 'data' => $data];
    }

    private function localSentRow(mixed $row): bool
    {
        return is_array($row) && is_string($row['id'] ?? null) && preg_match('/^[a-f0-9]{32}$/D', $row['id'])
            && ($row['original_source'] ?? null) === 'vita_local_sent' && ($row['folder'] ?? null) === 'local_sent'
            && ($row['message_id'] ?? null) === '<'.$row['id'].'@beyourlover.com>'
            && ($row['from'] ?? null) === self::ADDRESS && is_int($row['accepted_at'] ?? null) && $row['accepted_at'] > 0
            && ($row['sort_at'] ?? null) === $row['accepted_at'] && ($row['unread'] ?? null) === false
            && ! array_key_exists('uid', $row) && ! array_key_exists('uidvalidity', $row);
    }

    private function captureReplyEvidence(callable $capture): void
    {
        try {
            $capture();
        } catch (Throwable) {
            // An evidence write failure must not misreport a real send or trigger a duplicate retry.
            Log::warning('Support reply evidence unavailable.');
        }
    }

    private function composeFields(array $data): bool
    {
        if (array_diff(array_keys($data), ['idempotency_key', 'reply_to', 'quote_source', 'message'])
            || ! is_string($data['idempotency_key'] ?? null) || ! preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $data['idempotency_key'])
            || (array_key_exists('reply_to', $data) && (! is_string($data['reply_to']) || ! preg_match('/^[a-f0-9]{32}$/D', $data['reply_to'])))
            || (array_key_exists('quote_source', $data) && (! is_string($data['quote_source']) || ! preg_match('/^[a-f0-9]{32}$/D', $data['quote_source'])))) {
            return false;
        }
        $message = $data['message'] ?? null;

        return is_array($message) && ! array_diff(array_keys($message), ['to', 'cc', 'bcc', 'subject', 'body', 'body_html'])
            && is_array($message['to'] ?? null) && count($message['to']) >= 1
            && is_string($message['subject'] ?? null) && is_string($message['body'] ?? null)
            && (! array_key_exists('body_html', $message) || (is_string($message['body_html']) && strlen($message['body_html']) <= 250000));
    }

    private function receipt(mixed $row): ?array
    {
        if (! is_array($row) || ! is_string($row['id'] ?? null) || ! preg_match('/^[a-f0-9]{32}$/D', $row['id'])) {
            return null;
        }
        $state = $row['state'] ?? $row['status'] ?? null;
        if (! is_string($state) || ! in_array($state, ['submitted', 'queued', 'sending', 'accepted', 'failed', 'uncertain', 'unknown', 'rejected', 'blocked'], true)) {
            return null;
        }
        $to = $row['to'] ?? [];
        $to = is_array($to) && array_is_list($to) ? array_slice($to, 0, 10) : [];
        $to = array_filter($to, static fn ($address) => is_string($address) && strlen($address) <= 254 && filter_var($address, FILTER_VALIDATE_EMAIL));
        $time = $row['accepted_at'] ?? $row['created_at'] ?? null;

        $allowedReasons = ['reply_target_missing', 'reply_target_ambiguous', 'reply_target_invalid', 'reply_target_changed',
            'reply_source_denied', 'reply_parent_missing', 'reply_parent_invalid', 'sender_credentials_unavailable',
            'sender_identity_invalid', 'recipient_not_authorized', 'authorization_denied', 'message_invalid',
            'queue_expired', 'interrupted', 'smtp_connect', 'smtp_helo', 'smtp_login', 'smtp_mail', 'smtp_rcpt', 'smtp_data'];
        $reason = in_array($state, ['failed', 'uncertain'], true) && in_array($row['failure_reason'] ?? null, $allowedReasons, true)
            ? $row['failure_reason'] : null;
        $smtpCode = $reason !== null && str_starts_with($reason, 'smtp_') && is_int($row['smtp_code'] ?? null)
            && $row['smtp_code'] >= 400 && $row['smtp_code'] <= 599 ? $row['smtp_code'] : null;

        return ['id' => $row['id'], 'state' => $state, 'failure_reason' => $reason, 'smtp_code' => $smtpCode, 'from' => self::ADDRESS, 'to' => implode(', ', $to), 'snippet' => '',
            'subject' => is_string($row['subject'] ?? null) ? mb_substr($row['subject'], 0, 250) : '',
            'recipient_addresses' => array_values($to),
            'source_message_id' => is_string($row['reply_to'] ?? null) && preg_match('/^[a-f0-9]{32}$/D', $row['reply_to']) ? $row['reply_to'] : null,
            'accepted_at' => $state === 'accepted' && is_int($row['accepted_at'] ?? null) && $row['accepted_at'] > 0 && $row['accepted_at'] <= 4102444800 ? $row['accepted_at'] : null,
            'body_html' => $state === 'accepted' && is_string($row['body_html'] ?? null) && strlen($row['body_html']) <= 250000 ? $row['body_html'] : null,
            'text' => $state === 'accepted' && is_string($row['text'] ?? null) ? mb_substr($row['text'], 0, 250000) : null,
            'format' => in_array($row['format'] ?? null, ['html', 'plain'], true) ? $row['format'] : null,
            'date_header' => is_int($time) && $time > 0 && $time <= 4102444800 ? gmdate(DATE_RFC2822, $time) : ''];
    }
}
