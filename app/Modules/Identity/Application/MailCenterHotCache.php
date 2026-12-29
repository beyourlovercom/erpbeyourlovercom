<?php

namespace App\Modules\Identity\Application;

use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Bounded hot projection of the existing authorized Support mailbox.
 * Canonical mail/attachments remain on 007. No raw MIME, no new mailbox grants.
 */
final class MailCenterHotCache
{
    private const WINDOW = 172800;

    private const LEASE = 600;

    private const MAX_BYTES = 1000000;

    private const BATCH = 16;

    public function __construct(private readonly MailCenterSettingsGateway $gateway) {}

    private function allowed(User $actor, string $mailbox): bool
    {
        return config('byl_mail_center.hot_cache.enabled') === true
            && $actor->is_active && ! DealerAccountAccess::external($actor)
            && SupportTriageAccess::mailbox() === $mailbox
            && ($this->gateway->supportWorkspaceEnabled($actor, $mailbox)
                || $this->gateway->adminSupportWorkspaceEnabled($actor, $mailbox));
    }

    private function store()
    {
        $name = (string) config('byl_mail_center.hot_cache.store', 'mail_hot');
        $driver = config('cache.stores.'.$name.'.driver');
        if (app()->environment('testing') && $driver === 'array') {
            return Cache::store($name);
        }
        if ($name !== 'mail_hot' || $driver !== 'redis' || config('cache.stores.mail_hot.connection') !== 'mail_hot') {
            throw new \RuntimeException('Mail cache requires isolated volatile cache storage');
        }
        $redis = Redis::connection('mail_hot');
        $policy = $redis->config('GET', 'save');
        $info = $redis->info('persistence');
        if (! is_array($policy) || ($policy['save'] ?? null) !== '' || (int) ($info['aof_enabled'] ?? -1) !== 0) {
            throw new \RuntimeException('Mail hot cache persistence is not disabled');
        }

        return Cache::store($name);
    }

    private function key(User $actor, string $mailbox, string $suffix): string
    {
        return 'mailhot:v2:'.hash_hmac('sha256', $actor->id.'|'.$mailbox.'|'.$suffix, (string) config('app.key'));
    }

    private function received(string $message): ?int
    {
        if (! preg_match('/^[a-f0-9]{32}$/D', $message)) {
            return null;
        }
        $at = DB::table('support_mail_index')->where('id', $message)->where('direction', 'inbox')->value('received_at');
        if (! is_numeric($at)) {
            return null;
        }
        $at = (int) $at;
        $now = now()->timestamp;

        return $at >= $now - self::WINDOW && $at <= $now ? $at : null;
    }

    /** Keep safe display fields, not transport credentials, raw MIME, or attachment body bytes. */
    private function projection(array $data): ?array
    {
        if (! isset($data['text']) || ! is_string($data['text'])) {
            return null;
        }
        $out = [];
        foreach (['date_header', 'subject', 'from', 'to', 'message_id', 'text', 'body_html', 'reply_target', 'reply_target_error', 'html_not_rendered'] as $field) {
            if (array_key_exists($field, $data) && (is_string($data[$field]) || is_bool($data[$field]) || $data[$field] === null)) {
                $out[$field] = $data[$field];
            }
        }
        // Keep fixed signature markers (no bytes), but never turn a valid rich
        // message with actual CID raster bytes into a cached plain-text-only body.
        // Such messages remain cold details; no raw MIME or attachment bytes are cached.
        if (isset($out['body_html']) && preg_match('~(?:data\s*:|base64,|cid:)~i', $out['body_html'])) {
            return null;
        }
        // Keep canonical time and recipient metadata so cached and cold
        // originals retain identical identity/reply semantics, never invent dates.
        foreach (['sort_at', 'files'] as $key) {
            if (is_int($data[$key] ?? null)) {
                $out[$key] = $data[$key];
            }
        }
        if (is_array($data['reply_all_addresses'] ?? null) && array_is_list($data['reply_all_addresses']) && count($data['reply_all_addresses']) <= 20
            && ! array_filter($data['reply_all_addresses'], fn ($address) => ! is_string($address) || ! filter_var($address, FILTER_VALIDATE_EMAIL))) {
            $out['reply_all_addresses'] = $data['reply_all_addresses'];
        }
        $out['attachments'] = [];
        foreach (array_slice(is_array($data['attachments'] ?? null) ? $data['attachments'] : [], 0, 100) as $part) {
            if (! is_array($part) || ! is_int($part['part'] ?? null) || $part['part'] < 0 || ! is_string($part['name'] ?? null)) {
                continue;
            }
            $out['attachments'][] = ['part' => $part['part'], 'name' => mb_substr($part['name'], 0, 200), 'type' => mb_substr((string) ($part['type'] ?? ''), 0, 120)];
        }

        return strlen(json_encode($out, JSON_THROW_ON_ERROR)) <= self::MAX_BYTES ? $out : null;
    }

    public function get(User $actor, string $mailbox, string $message): ?array
    {
        if (! $this->allowed($actor, $mailbox)) {
            return null;
        }
        try {
            $at = $this->received($message);
            if ($at === null) {
                return null;
            }
            $store = $this->store();
            if (! $store->get($this->key($actor, $mailbox, 'lease'))) {
                return null;
            }
            $cipher = $store->get($this->key($actor, $mailbox, 'detail:v3:'.$message));
            if (! is_string($cipher)) {
                return null;
            }
            $row = json_decode(Crypt::decryptString($cipher), true, 512, JSON_THROW_ON_ERROR);
            if (($row['actor'] ?? null) !== (int) $actor->id || ($row['mailbox'] ?? null) !== $mailbox || ($row['message'] ?? null) !== $message
              || ($row['received_at'] ?? null) !== $at || ($row['expires_at'] ?? 0) <= now()->timestamp || ! is_array($row['data'] ?? null)) {
                return null;
            }

            return $row['data'];
        } catch (Throwable) {
            return null;
        }
    }

    public function remember(User $actor, string $mailbox, string $message, array $gateway): void
    {
        if (! $this->allowed($actor, $mailbox)) {
            return;
        }
        try {
            $store = $this->store();
            if (in_array($gateway['status'] ?? null, [403, 404], true)) {
                $store->forget($this->key($actor, $mailbox, 'detail:v3:'.$message));
                if ($gateway['status'] === 403) {
                    $store->forget($this->key($actor, $mailbox, 'lease'));
                }

                return;
            }
            if (($gateway['status'] ?? null) !== 200 || ! is_array($gateway['data'] ?? null)) {
                return;
            }
            $at = $this->received($message);
            if ($at === null) {
                return;
            }
            $expires = $at + self::WINDOW;
            $ttl = $expires - now()->timestamp;
            if ($ttl <= 0) {
                return;
            }
            $data = $this->projection($gateway['data']);
            if ($data === null) {
                return;
            }
            $row = ['actor' => (int) $actor->id, 'mailbox' => $mailbox, 'message' => $message, 'received_at' => $at, 'expires_at' => $expires, 'data' => $data];
            $store->put($this->key($actor, $mailbox, 'detail:v3:'.$message), Crypt::encryptString(json_encode($row, JSON_THROW_ON_ERROR)), $ttl);
            // A recent successful signed provider read proves that actor's read scope.
            $store->put($this->key($actor, $mailbox, 'lease'), true, self::LEASE);
        } catch (Throwable) {/* Cold read still works if the cache is unavailable. */
        }
    }

    private function listSuffix(string $folder, array $query): ?string
    {
        if (! in_array($folder, ['inbox', 'all_mail'], true) || $query !== ['query' => '', 'page' => 0, 'limit' => $query['limit'] ?? null, 'sort' => 'desc']
          || ! in_array($query['limit'] ?? null, [20, 50, 100, 200], true)) {
            return null;
        }

        return 'list:'.$folder.':'.$query['limit'];
    }

    public function getList(User $actor, string $mailbox, string $folder, array $query): ?array
    {
        if (! $this->allowed($actor, $mailbox) || ! ($suffix = $this->listSuffix($folder, $query))) {
            return null;
        }
        try {
            $store = $this->store();
            if (! $store->get($this->key($actor, $mailbox, 'lease'))) {
                return null;
            }
            $cipher = $store->get($this->key($actor, $mailbox, $suffix));
            if (! is_string($cipher)) {
                return null;
            }
            $row = json_decode(Crypt::decryptString($cipher), true, 512, JSON_THROW_ON_ERROR);
            if (($row['actor'] ?? null) !== (int) $actor->id || ($row['mailbox'] ?? null) !== $mailbox || ($row['suffix'] ?? null) !== $suffix || ($row['expires_at'] ?? 0) <= now()->timestamp || ! is_array($row['data'] ?? null)) {
                return null;
            }
            foreach ($row['data']['items'] ?? [] as $item) {
                if ($this->received((string) ($item['id'] ?? '')) === null) {
                    return null;
                }
            }

            return $row['data'];
        } catch (Throwable) {
            return null;
        }
    }

    public function rememberList(User $actor, string $mailbox, string $folder, array $query, array $response): void
    {
        if (! $this->allowed($actor, $mailbox) || ! ($suffix = $this->listSuffix($folder, $query))) {
            return;
        }
        try {
            $store = $this->store();
            if (($response['status'] ?? null) === 403) {
                $store->forget($this->key($actor, $mailbox, 'lease'));

                return;
            }
            if (($response['status'] ?? null) !== 200 || ! is_array($response['data']['items'] ?? null)) {
                return;
            }
            $source = $response['data'];
            $rows = [];
            $ttl = 180;
            foreach ($source['items'] as $item) {
                if (! is_array($item) || ($item['folder'] ?? 'inbox') !== 'inbox') {
                    return;
                }
                $at = $this->received((string) ($item['id'] ?? ''));
                if ($at === null) {
                    return;
                }
                $ttl = min($ttl, $at + self::WINDOW - now()->timestamp);
                if ($ttl <= 0) {
                    return;
                }
                $rows[] = array_intersect_key($item, array_flip(['id', 'thread_id', 'uid', 'folder', 'subject', 'from', 'to', 'date_header', 'sort_at', 'time_source', 'snippet', 'files']));
            }
            if (count($rows) > $query['limit'] || ! is_int($source['total'] ?? null) || $source['total'] < count($rows)) {
                return;
            }
            $data = ['items' => $rows, 'total' => $source['total'], 'next' => $source['next'] ?? null];
            $row = ['actor' => (int) $actor->id, 'mailbox' => $mailbox, 'suffix' => $suffix, 'expires_at' => now()->timestamp + $ttl, 'data' => $data];
            $store->put($this->key($actor, $mailbox, $suffix), Crypt::encryptString(json_encode($row, JSON_THROW_ON_ERROR)), $ttl);
            $store->put($this->key($actor, $mailbox, 'lease'), true, self::LEASE);
        } catch (Throwable) {
        }
    }

    /** Bounded background query, only the current configured support actor. No read-state writes. */
    public function warm(): int
    {
        $mailbox = SupportTriageAccess::mailbox();
        $actor = User::query()->find(config('support_triage.vita_actor_id'));
        if (! $mailbox || ! $actor || ! $this->allowed($actor, $mailbox)) {
            return 0;
        }
        try {
            $store = $this->store();
            $lock = $store->lock($this->key($actor, $mailbox, 'warm'), 170);
            if (! $lock->get()) {
                return 0;
            }
            try {
                $ids = DB::table('support_mail_index')->where('direction', 'inbox')->whereBetween('received_at', [now()->timestamp - self::WINDOW, now()->timestamp])
                    ->orderByDesc('received_at')->orderByDesc('id')->limit(500)->pluck('id');
                // First, renew the signed read scope; never infer provider permission from local cache.
                $settings = $this->gateway->call($actor, 'GET', '/v1/settings', [], $mailbox);
                if (($settings['status'] ?? null) !== 200) {
                    if (($settings['status'] ?? null) === 403) {
                        $store->forget($this->key($actor, $mailbox, 'lease'));
                    }

                    return 0;
                }
                $row = collect($settings['data']['mailboxes'] ?? [])->firstWhere('id', $mailbox);
                if (($row['read'] ?? false) !== true) {
                    $store->forget($this->key($actor, $mailbox, 'lease'));

                    return 0;
                }
                $store->put($this->key($actor, $mailbox, 'lease'), true, self::LEASE);
                $query = ['query' => '', 'page' => 0, 'limit' => 20, 'sort' => 'desc'];
                foreach (['inbox', 'all_mail'] as $folder) {
                    $list = $this->gateway->call($actor, 'POST', '/v1/mailboxes/'.$mailbox.'/folders/'.$folder.'/search', $query);
                    $this->rememberList($actor, $mailbox, $folder, $query, $list);
                    if (in_array($list['status'] ?? null, [403, 503], true)) {
                        return 0;
                    }
                }
                $n = 0;
                $started = hrtime(true);
                foreach ($ids as $id) {
                    if ($n >= self::BATCH || (hrtime(true) - $started) / 1e9 >= 120) {
                        break;
                    }
                    if ($this->get($actor, $mailbox, $id) !== null) {
                        continue;
                    }
                    // A message-specific 503 must not starve every older message.
                    // This marker only applies to warming, never to an interactive read.
                    $cooldown = $this->key($actor, $mailbox, 'warm-retry:'.$id);
                    if ($store->get($cooldown)) {
                        continue;
                    }
                    $response = $this->gateway->call($actor, 'GET', '/v1/mailboxes/'.$mailbox.'/messages/'.$id);
                    $n++;
                    $this->remember($actor, $mailbox, $id, $response);
                    $status = $response['status'] ?? null;
                    if (in_array($status, [401, 403, 429], true)) {
                        break;
                    }
                    if ($status !== 200 || $this->get($actor, $mailbox, $id) === null) {
                        $store->put($cooldown, true, 900);
                    }
                }

                return $n;
            } finally {
                $lock->release();
            }
        } catch (Throwable) {
            return 0;
        }
    }
}
