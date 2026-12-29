<?php

namespace App\Modules\Identity\Application;

use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

final class MailNativeSession
{
    public const COOKIE = '__Host-andy_mail_session';

    public const ERP_ORIGIN = 'https://erp.beyourlover.com';

    public static function origin(): ?string
    {
        if (config('mail-native.enabled') !== true || config('mail-native.transport_verified') !== true
            || config('session.driver') !== 'database' || config('session.domain') !== null
            || config('mail-native.public_origin') !== 'https://mail.beyourlover.com') {
            return null;
        }
        $store = config('mail-native.cache_store');

        return $store === 'redis' || (in_array($store, ['array', 'file'], true) && app()->environment('testing'))
            ? 'https://mail.beyourlover.com' : null;
    }

    public static function permits(?User $user): bool
    {
        if (! $user || ! $user->is_active || DealerAccountAccess::external($user)) {
            return false;
        }
        foreach ((array) config('mail-native.bindings', []) as $binding) {
            if (is_array($binding) && (string) ($binding['erp_user_id'] ?? '') === (string) $user->getKey()) {
                return true;
            }
        }

        return false;
    }

    private function cache(): Repository
    {
        abort_unless(self::origin(), 503);

        return Cache::store(config('mail-native.cache_store'));
    }

    private function key(string $type, string $value): string
    {
        return 'andy-mail:r2:'.$type.':'.hash('sha256', $value);
    }

    private static function opaque(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[a-f0-9]{64}\z/D', $value) === 1;
    }

    private function grant(array $record): ?string
    {
        $token = bin2hex(random_bytes(32));

        return $this->cache()->add($this->key('grant', $token), $record, 120 * 60) ? $token : null;
    }

    public function issue(User $actor, string $session, ?string $target = null): ?string
    {
        if (! self::origin() || ! self::permits($actor) || ! preg_match('/\A[A-Za-z0-9]{40}\z/D', $session)) {
            return null;
        }
        if ($target !== null && ! preg_match('/\A[a-f0-9]{32}~[a-f0-9]{32}~inbox\z/D', $target)) {
            return null;
        }
        try {
            $record = ['mode' => 'erp', 'uid' => (int) $actor->getKey(), 'sid' => $session, 'target' => $target];
            if (! $this->live($record)) {
                return null;
            }
            $code = bin2hex(random_bytes(32));

            return $this->cache()->add($this->key('ticket', $code), $record, 60) ? $code : null;
        } catch (Throwable) {
            return null;
        }
    }

    public function exchange(mixed $ticket): ?string
    {
        if (! self::opaque($ticket) || ! self::origin()) {
            return null;
        }
        try {
            $cache = $this->cache();
            if (! $cache->add($this->key('used', $ticket), 1, 120)) {
                return null;
            }
            $record = $cache->pull($this->key('ticket', $ticket));

            return $this->live($record) ? $this->grant($record) : null;
        } catch (Throwable) {
            return null;
        }
    }

    public function login(mixed $login, mixed $password): ?string
    {
        if (! self::origin() || ! is_string($login) || strlen($login) > 180 || ! is_string($password) || strlen($password) > 256) {
            return null;
        }
        try {
            $binding = config('mail-native.bindings', [])[$login] ?? null;
            $hash = is_array($binding) ? ($binding['password_hash'] ?? null) : null;
            // Verify a separate application password, never the ERP password or a mailbox credential.
            if (! is_string($hash) || ! password_verify($password, $hash)) {
                return null;
            }
            $record = ['mode' => 'independent', 'uid' => (int) ($binding['erp_user_id'] ?? 0), 'login' => $login, 'binding' => hash('sha256', $hash)];

            return $this->live($record) ? $this->grant($record) : null;
        } catch (Throwable) {
            return null;
        }
    }

    public function verified(mixed $token): ?User
    {
        if (! self::opaque($token) || ! self::origin()) {
            return null;
        }
        try {
            $key = $this->key('grant', $token);
            $user = $this->live($this->cache()->get($key));
            if (! $user) {
                $this->cache()->forget($key);
            }

            return $user;
        } catch (Throwable) {
            return null;
        }
    }

    public function destination(string $token): string
    {
        if (! $this->verified($token)) {
            return '/';
        }
        $record = $this->cache()->get($this->key('grant', $token));
        $target = $record['target'] ?? null;
        if (! is_string($target) || ! preg_match('/\A([a-f0-9]{32})~([a-f0-9]{32})~inbox\z/D', $target, $m)) {
            return '/';
        }

        return '/?view=history&accountId='.$m[1].'&emailId='.$target;
    }

    public function revoke(mixed $token): void
    {
        if (self::opaque($token) && self::origin()) {
            $this->cache()->forget($this->key('grant', $token));
        }
    }

    private function live(mixed $record): ?User
    {
        if (! is_array($record) || ! is_int($record['uid'] ?? null) || $record['uid'] < 1) {
            return null;
        }
        $actor = User::query()->find($record['uid']);
        if (! self::permits($actor)) {
            return null;
        }
        if (($record['mode'] ?? '') === 'erp') {
            $cutoff = now()->getTimestamp() - 60 * (int) config('session.lifetime', 120);
            if (! is_string($record['sid'] ?? null) || ! DB::connection(config('session.connection'))->table(config('session.table', 'sessions'))
                ->where('id', $record['sid'])->where('user_id', $actor->getKey())->where('last_activity', '>=', $cutoff)->exists()) {
                return null;
            }
        } elseif (($record['mode'] ?? '') === 'independent') {
            $binding = config('mail-native.bindings', [])[$record['login'] ?? ''] ?? null;
            if (! is_array($binding) || (string) ($binding['erp_user_id'] ?? '') !== (string) $actor->getKey()
                || ! is_string($binding['password_hash'] ?? null) || ! hash_equals(hash('sha256', $binding['password_hash']), (string) ($record['binding'] ?? ''))) {
                return null;
            }
        } else {
            return null;
        }

        return $actor;
    }
}
