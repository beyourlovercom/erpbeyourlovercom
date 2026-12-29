<?php

namespace App\Modules\Marketing\Application;

use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Identity and control plane only; never proxies SEO content. */
final class SeoDirectAuthority
{
    private const ISS = 'erp.beyourlover.com';

    private const AUD = 'seo.beyourlover.com';

    private const LIMIT = 500;

    public static function enabled(): bool
    {
        return config('seo-sso.direct.enabled') === true;
    }

    public static function ready(): bool
    {
        return self::enabled() && config('seo-sso.direct.verified') === true && self::controlReady();
    }

    // Staging can verify signed heartbeats without switching the live launch/data plane.
    public static function controlReady(): bool
    {
        return config('seo-sso.direct.control_enabled') === true
            && config('session.driver') === 'database' && config('session.domain') === null
            && config('seo-sso.public_origin') === 'https://seo.beyourlover.com'
            && SeoNativeAccess::livePolicyReady() && self::keys() !== null;
    }

    /** Files belong to the local ERP service account, never checked in. */
    private static function secret(string $name, int $bytes): ?string
    {
        $file = config('seo-sso.direct.'.$name.'_file');
        if (! is_string($file) || ! is_file($file) || ! is_readable($file)) {
            return null;
        }
        $v = trim((string) file_get_contents($file));

        return preg_match('/\A[a-f0-9]{'.($bytes * 2).'}\z/D', $v) ? hex2bin($v) : null;
    }

    private static function keys(): ?array
    {
        if (! function_exists('sodium_crypto_sign_detached')) {
            return null;
        }
        $ticket = self::secret('ticket_key', SODIUM_CRYPTO_SIGN_SECRETKEYBYTES);
        $control = self::secret('control_key', SODIUM_CRYPTO_SIGN_SECRETKEYBYTES);
        $bearer = self::secret('control_bearer', 32);
        if (! $ticket || ! $control || ! $bearer || hash_equals($ticket, $control)) {
            return null;
        }

        return [$ticket, $control, $bearer];
    }

    private static function now(): int
    {
        return now()->getTimestamp();
    }

    private static function sequence(): int
    {
        return (int) floor(microtime(true) * 1000);
    }

    private static function cutoff(): int
    {
        return self::now() - 60 * (int) config('session.lifetime', 120);
    }

    private static function sessions()
    {
        return DB::connection(config('session.connection'))->table(config('session.table', 'sessions'))
            ->where('last_activity', '>=', self::cutoff());
    }

    private static function identity(int $actor, string $sid, string $bearer): array
    {
        return ['actor' => $actor, 'binding' => hash_hmac('sha256', 'seo-direct-v1:'.$actor.':'.$sid, $bearer),
            'site' => 2, 'scope' => ['seo:read', 'seo:research-draft']];
    }

    private static function signed(array $payload, string $key, string $type, string $kid): string
    {
        $encode = static fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $h = $encode(json_encode(['alg' => 'EdDSA', 'typ' => $type, 'kid' => $kid], JSON_THROW_ON_ERROR));
        $p = $encode(json_encode($payload, JSON_THROW_ON_ERROR));

        return $h.'.'.$p.'.'.$encode(sodium_crypto_sign_detached($h.'.'.$p, $key));
    }

    public function issue(User $user, string $sid): ?string
    {
        if (! self::ready() || ! SeoNativeAccess::allows($user) || ! preg_match('/\A[A-Za-z0-9]{40}\z/D', $sid)) {
            return null;
        }
        try {
            $keys = self::keys();
            if (! $keys || ! self::sessions()->where('id', $sid)->where('user_id', $user->getKey())->exists()) {
                return null;
            }
            $now = self::now();

            return self::signed(['iss' => self::ISS, 'aud' => self::AUD, 'iat' => $now, 'exp' => $now + 60,
                'jti' => bin2hex(random_bytes(16)), 'floor' => self::sequence(), 'session_exp' => $now + 7200]
                + self::identity((int) $user->getKey(), $sid, $keys[2]), $keys[0], 'andy-seo-ticket-v1', 'ticket-1');
        } catch (Throwable) {
            return null;
        }
    }

    /** A complete, signed, short-lived snapshot. No ERP session ID is exported. */
    public function projection(?string $bearer): ?string
    {
        if (! self::controlReady() || ! is_string($bearer) || ! preg_match('/\A[a-f0-9]{64}\z/D', $bearer)) {
            return null;
        }
        try {
            $keys = self::keys();
            if (! $keys || ! hash_equals($keys[2], hex2bin($bearer))) {
                return null;
            }
            $seq = self::sequence(); // timestamp before reading; never re-label old read evidence as newer.
            $now = self::now();
            $ids = array_values(array_filter(config('andy-app-access.apps.seo.allowed_erp_ids', []),
                static fn ($id) => is_string($id) && preg_match('/\A[1-9][0-9]*\z/D', $id)));
            $users = [];
            foreach (User::query()->whereIn('id', $ids)->get() as $user) {
                if (SeoNativeAccess::allows($user)) {
                    $users[(int) $user->getKey()] = true;
                }
            }
            $rows = self::sessions()->whereIn('user_id', array_keys($users))->select(['id', 'user_id'])->limit(self::LIMIT + 1)->get();
            if ($rows->count() > self::LIMIT) {
                return null; // Never silently issue a truncated authorization snapshot.
            }
            $out = [];
            foreach ($rows as $row) {
                if (! is_string($row->id) || ! preg_match('/\A[A-Za-z0-9]{40}\z/D', $row->id)) {
                    return null;
                }
                $out[] = self::identity((int) $row->user_id, $row->id, $keys[2]);
            }
            if (self::now() - $now > 5) {
                return null;
            }

            return self::signed(['iss' => self::ISS, 'aud' => self::AUD.':control', 'iat' => $now, 'exp' => $now + 60,
                'seq' => $seq, 'sessions' => $out], $keys[1], 'andy-seo-projection-v1', 'control-1');
        } catch (Throwable) {
            return null;
        }
    }
}
