<?php

namespace App\Modules\Identity\Experience\Controllers;

use App\Modules\Identity\Application\MailNativeSession;
use App\Modules\Identity\Application\SupportTriageAccess;
use App\Modules\Identity\Application\VitaSupportOutbox;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

/** Separate opt-in Vita release entry. Ordinary Mail routes and cookie never change. */
final class VitaMailGatewayController
{
    public const COOKIE = '__Secure-andy_vita_mail_session';

    public const PREFIX = '/vita';

    // A non-numeric typed scope marker round-trips identically through Redis and array stores.
    private const SCOPED_ACTOR_MARKER = 'vita-mail:erp-18:v1';

    public function __construct(private readonly MailNativeSession $sessions, private readonly MailNativeGatewayController $gateway) {}

    private function enabled(): bool
    {
        return config('mail-native.vita_scoped_enabled') === true && MailNativeSession::origin() !== null;
    }

    private function allowed($actor): bool
    {
        return $this->enabled() && $actor && (int) $actor->getKey() === 18
            && MailNativeSession::permits($actor) && SupportTriageAccess::allows($actor);
    }

    private function headers(): array
    {
        return ['Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'no-referrer', 'X-Content-Type-Options' => 'nosniff', 'X-Frame-Options' => 'DENY', 'X-Robots-Tag' => 'noindex, nofollow'];
    }

    private function deny(int $status = 403): Response
    {
        return response()->json(['error' => ['message' => 'Vita 专用邮件入口未授权或暂不可用。']], $status, $this->headers());
    }

    private function cookie(string $token, int $seconds): Cookie
    {
        return new Cookie(self::COOKIE, $token, time() + $seconds, self::PREFIX.'/', null, true, true, false, 'lax');
    }

    private function scopedKey(mixed $token): ?string
    {
        return is_string($token) && preg_match('/\A[a-f0-9]{64}\z/D', $token)
            ? 'andy-mail:vita-scoped:'.hash('sha256', $token) : null;
    }

    private function scoped(mixed $token): bool
    {
        $key = $this->scopedKey($token);

        return $key !== null && Cache::store(config('mail-native.cache_store'))->get($key) === self::SCOPED_ACTOR_MARKER;
    }

    private function revokeScoped(mixed $token): void
    {
        if ($this->scoped($token)) {
            Cache::store(config('mail-native.cache_store'))->forget($this->scopedKey($token));
            $this->sessions->revoke($token);
        }
    }

    public function launch(Request $request): Response
    {
        if (! $this->allowed($request->user())) {
            return $this->deny();
        }
        if ($request->header('X-Inertia')) {
            return response('', 409, $this->headers() + ['X-Inertia-Location' => '/mail/vita']);
        }
        $code = $this->sessions->issue($request->user(), $request->session()->getId());
        if (! $code) {
            return $this->deny(503);
        }
        $nonce = base64_encode(random_bytes(18));
        $origin = MailNativeSession::origin();

        return response('<!doctype html><html lang="zh-CN"><meta charset="utf-8"><title>Vita Mail</title><p>正在进入 Vita 邮件…</p><form id="vita-mail-launch" method="post" action="'.$origin.self::PREFIX.'/_andy_mail_exchange" hidden><input type="hidden" name="code" value="'.$code.'"></form><script nonce="'.$nonce.'">document.getElementById("vita-mail-launch").submit()</script></html>', 200, array_replace($this->headers(), ['Referrer-Policy' => 'strict-origin', 'Content-Type' => 'text/html; charset=utf-8', 'Content-Security-Policy' => "default-src 'none'; form-action ".$origin."; script-src 'nonce-".$nonce."'; frame-ancestors 'none'; base-uri 'none'"]));
    }

    public function gateway(Request $request): Response
    {
        if (! $this->enabled() || $request->getHost() !== parse_url(MailNativeSession::origin(), PHP_URL_HOST)) {
            return $this->deny(404);
        }
        $uri = $request->server('ANDY_MAIL_ORIGINAL_URI');
        if (! is_string($uri) || strlen($uri) > 2200 || ! str_starts_with($uri, self::PREFIX.'/')) {
            return $this->deny(404);
        }
        $inner = substr($uri, strlen(self::PREFIX));
        $path = parse_url($inner, PHP_URL_PATH);
        if (! is_string($path) || ! preg_match('#\A/[A-Za-z0-9_./~\-]+\z#D', $path) || str_contains($path, '..') || str_contains($path, '//')) {
            return $this->deny(400);
        }
        $grant = $request->cookies->get(self::COOKIE);
        if ($path === '/_andy_mail_exchange') {
            if ($request->method() !== 'POST' || $request->header('Origin') !== MailNativeSession::ERP_ORIGIN || strlen($request->getContent()) > 256) {
                return $this->deny();
            }
            $token = $this->sessions->exchange($request->input('code'));
            if (! $token || ! $this->allowed($this->sessions->verified($token))) {
                if ($token) {
                    $this->sessions->revoke($token);
                }

                return $this->deny();
            }
            if (! Cache::store(config('mail-native.cache_store'))->add($this->scopedKey($token), self::SCOPED_ACTOR_MARKER, 7200)) {
                $this->sessions->revoke($token);

                return $this->deny(503);
            }
            $this->revokeScoped($grant);

            return response('', 303, $this->headers() + ['Location' => self::PREFIX.$this->sessions->destination($token)])->withCookie($this->cookie($token, 7200));
        }
        if (! str_starts_with($path, '/api/') || $path === '/api/auth/login') {
            return $this->deny(404);
        }
        // The scoped cookie is the only accepted credential; the ordinary cookie cannot grant access.
        if (! $this->scoped($grant) || ! $this->allowed($this->sessions->verified($grant))) {
            return $path === '/api/auth/me' && $request->method() === 'GET'
                ? response()->json(['user' => null, 'setupRequired' => false], 200, $this->headers())
                : $this->deny(401);
        }
        if ($path === '/api/auth/logout') {
            if ($request->method() !== 'POST' || $request->header('Origin') !== MailNativeSession::origin()) {
                return $this->deny();
            }
            $this->revokeScoped($grant);

            return response()->json(['ok' => true], 200, $this->headers())->withCookie($this->cookie('', -3600));
        }
        if ($path === '/api/vita-local-sent' || preg_match('#\A/api/vita-local-sent/([a-f0-9]{32})\z#D', $path, $localMatch)) {
            if ($request->method() !== 'GET' || config('mail-native.vita_local_sent_enabled') !== true || strlen($request->getContent()) !== 0) {
                return $this->deny(403);
            }
            $actor = $this->sessions->verified($grant);
            if (! $this->allowed($actor)) {
                return $this->deny(401);
            }
            $mailbox = SupportTriageAccess::mailbox();
            if (! is_string($mailbox) || ! preg_match('/^[a-f0-9]{32}$/D', $mailbox)) {
                return $this->deny(503);
            }
            $query = [];
            parse_str((string) parse_url($inner, PHP_URL_QUERY), $query);
            if (isset($localMatch[1])) {
                if ($query !== []) {
                    return $this->deny(422);
                }
                $input = ['job' => $localMatch[1]];
            } else {
                if (array_diff(array_keys($query), ['q', 'offset', 'limit']) || ! is_string($query['q'] ?? '')
                    || mb_strlen($query['q'] ?? '') > 200 || ! is_string($query['offset'] ?? '0') || ! preg_match('/^[0-9]{1,3}$/D', $query['offset'] ?? '0')
                    || ! is_string($query['limit'] ?? '20') || ! preg_match('/^[0-9]{1,2}$/D', $query['limit'] ?? '20')) {
                    return $this->deny(422);
                }
                $input = ['query' => $query['q'] ?? '', 'offset' => (int) ($query['offset'] ?? 0), 'limit' => (int) ($query['limit'] ?? 20)];
            }
            $result = app(VitaSupportOutbox::class)->call($actor, $mailbox, 'GET', localSent: $input);

            return $result['status'] === 200 ? response()->json($result['data'], 200, $this->headers()) : $this->deny(in_array($result['status'], [401, 403, 404, 422, 503], true) ? $result['status'] : 503);
        }
        $request->server->set('ANDY_MAIL_ORIGINAL_URI', $inner);
        $request->cookies->set(MailNativeSession::COOKIE, $grant);

        return $this->gateway->gateway($request);
    }
}
