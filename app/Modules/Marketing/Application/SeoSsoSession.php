<?php

namespace App\Modules\Marketing\Application;

use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class SeoSsoSession
{
    public const ERP_ORIGIN = 'https://erp.beyourlover.com';

    public const COOKIE = '__Host-andy_seo_session';

    public static function publicOrigin(): ?string
    {
        if (config('seo-sso.enabled') !== true || config('seo-sso.transport_verified') !== true
            || config('session.driver') !== 'database' || config('session.domain') !== null
            || config('seo-sso.public_origin') !== 'https://seo.beyourlover.com'
            || ! self::upstreamOrigin() || ! self::key()) {
            return null;
        }
        $store = config('seo-sso.cache_store');

        return ($store === 'redis' || ($store === 'array' && app()->environment('testing')))
            ? 'https://seo.beyourlover.com' : null;
    }

    public static function upstreamOrigin(): ?string
    {
        $origin = config('seo-sso.upstream_origin');

        return is_string($origin) && preg_match('~\Ahttps://[a-z0-9-]+\.[a-z0-9-]+\.ts\.net:10447\z~D', $origin) ? $origin : null;
    }

    public static function key(): ?string
    {
        $key = config('seo-sso.hmac_key');
        if (! is_string($key) || ! preg_match('/\A[a-f0-9]{64}\z/D', $key)) {
            return null;
        }
        foreach (['analytics', 'seo'] as $app) {
            $existing = config('andy-app-access.apps.'.$app.'.hmac_key');
            if (is_string($existing) && hash_equals(strtolower($existing), $key)) {
                return null;
            }
        }

        return hex2bin($key);
    }

    private function cache(): Repository
    {
        if (! self::publicOrigin()) {
            throw new RuntimeException('SEO SSO is not available');
        }

        return Cache::store(config('seo-sso.cache_store'));
    }

    private function keyFor(string $kind, string $secret): string
    {
        return 'andy-seo-sso:r9:'.$kind.':'.hash('sha256', $secret);
    }

    public static function validOpaque(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[a-f0-9]{64}\z/D', $value) === 1;
    }

    public function issue(User $user, string $sessionId): ?string
    {
        if (! self::publicOrigin() || ! SeoNativeAccess::allows($user)
            || ! preg_match('/\A[A-Za-z0-9]{40}\z/D', $sessionId)) {
            return null;
        }
        try {
            $code = bin2hex(random_bytes(32));

            return $this->cache()->add($this->keyFor('code', $code), [
                'user' => (int) $user->getKey(), 'session' => $sessionId,
            ], 60) ? $code : null;
        } catch (Throwable) {
            return null;
        }
    }

    // Atomic add consumes the code once across workers. A failed/expired
    // session never receives a grant, and a failed exchange cannot replay.
    public function exchange(mixed $code): ?string
    {
        if (! self::validOpaque($code) || ! self::publicOrigin()) {
            return null;
        }
        try {
            $cache = $this->cache();
            if (! $cache->add($this->keyFor('used', $code), 1, 120)) {
                return null;
            }
            $record = $cache->pull($this->keyFor('code', $code));
            if (! $this->liveUser($record)) {
                return null;
            }
            $grant = bin2hex(random_bytes(32));

            return $cache->add($this->keyFor('grant', $grant), $record, 120 * 60) ? $grant : null;
        } catch (Throwable) {
            return null;
        }
    }

    public function verifiedUser(mixed $grant): ?User
    {
        if (! self::validOpaque($grant) || ! self::publicOrigin()) {
            return null;
        }
        try {
            $cache = $this->cache();
            $key = $this->keyFor('grant', $grant);
            $user = $this->liveUser($cache->get($key));
            if (! $user) {
                $cache->forget($key);
            }

            return $user;
        } catch (Throwable) {
            return null;
        }
    }

    public function revoke(mixed $grant): void
    {
        if (! self::validOpaque($grant)) {
            return;
        }
        $this->cache()->forget($this->keyFor('grant', $grant));
    }

    private function liveUser(mixed $record): ?User
    {
        if (! is_array($record) || ! is_int($record['user'] ?? null)
            || ! is_string($record['session'] ?? null)) {
            return null;
        }
        $id = $record['user'];
        $cutoff = now()->getTimestamp() - 60 * (int) config('session.lifetime', 120);
        $session = DB::connection(config('session.connection'))
            ->table(config('session.table', 'sessions'))
            ->where('id', $record['session'])->where('user_id', $id)
            ->where('last_activity', '>=', $cutoff)->exists();
        if (! $session) {
            return null;
        }
        $user = User::query()->find($id);

        return SeoNativeAccess::allows($user) ? $user : null;
    }
}
