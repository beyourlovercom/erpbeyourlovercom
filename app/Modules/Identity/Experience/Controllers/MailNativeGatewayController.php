<?php

namespace App\Modules\Identity\Experience\Controllers;

use App\Modules\Identity\Application\MailNativeBusiness;
use App\Modules\Identity\Application\MailNativeReadProjection;
use App\Modules\Identity\Application\MailNativeSession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class MailNativeGatewayController
{
    public function __construct(private readonly MailNativeSession $sessions, private readonly MailNativeReadProjection $reader) {}

    private function headers(): array
    {
        return ['Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'no-referrer', 'X-Content-Type-Options' => 'nosniff', 'X-Robots-Tag' => 'noindex, nofollow', 'X-Frame-Options' => 'DENY'];
    }

    private function json(array $body, int $code = 200): Response
    {
        return response()->json($body, $code, $this->headers());
    }

    private function deny(int $code): Response
    {
        return $this->json(['error' => ['message' => match ($code) {
            401 => '登录已失效，请重新登录。',403 => '只读试点或操作未授权。',404 => '记录不存在。',409 => '记录已改变或存在冲突，请刷新后核对。',422 => '请求内容无效，请核对所选项目。',default => '邮件服务暂时不可用。'
        }]], $code);
    }

    private function cookie(string $token, int $seconds): Cookie
    {
        return new Cookie(MailNativeSession::COOKIE, $token, time() + $seconds, '/', null, true, true, false, 'lax');
    }

    private function user(array|object $actor): array
    {
        return ['id' => (string) $actor->getKey(), 'email' => (string) $actor->email, 'displayName' => (string) ($actor->name ?? ''), 'role' => 'user', 'status' => 'active'];
    }

    public function launch(Request $request): Response
    {
        $origin = MailNativeSession::origin();
        if (! $origin || ! MailNativeSession::permits($request->user())) {
            return $this->deny(403);
        }
        if ($request->header('X-Inertia')) {
            return response('', 409, $this->headers() + ['X-Inertia-Location' => '/mail']);
        }
        $code = $this->sessions->issue($request->user(), $request->session()->getId());
        if (! $code) {
            return $this->deny(503);
        }
        $nonce = base64_encode(random_bytes(18));

        return response('<!doctype html><html lang="zh-CN"><meta charset="utf-8"><title>Andy Mail</title><p role="status">正在进入 Andy Mail…</p><form id="mail-launch" method="post" action="'.$origin.'/_andy_mail_exchange" hidden><input type="hidden" name="code" value="'.$code.'"></form><script nonce="'.$nonce.'">const f=document.getElementById("mail-launch");if(!f.dataset.submitted){f.dataset.submitted="1";f.submit();}</script></html>', 200, array_replace($this->headers(), ['Referrer-Policy' => 'strict-origin', 'Content-Type' => 'text/html; charset=utf-8', 'Content-Security-Policy' => "default-src 'none'; form-action ".$origin."; script-src 'nonce-".$nonce."'; frame-ancestors 'none'; base-uri 'none'"]));
    }

    public function gateway(Request $request): Response
    {
        $origin = MailNativeSession::origin();
        if (! $origin || $request->getHost() !== parse_url($origin, PHP_URL_HOST)) {
            return $this->deny(404);
        }
        $uri = $request->server('ANDY_MAIL_ORIGINAL_URI');
        if (! is_string($uri) || strlen($uri) > 1024 || ! preg_match('#\A/[A-Za-z0-9_~./%?&=+\-]*\z#D', $uri) || str_contains($uri, '..') || str_contains($uri, '%')) {
            // Parse a separately validated query string only, no encoded path or nested traversal.
            if (! is_string($uri) || strlen($uri) > 2048 || ! str_starts_with($uri, '/api/')) {
                return $this->deny(400);
            }
        }
        $path = parse_url($uri, PHP_URL_PATH);
        if (! is_string($path) || ! preg_match('#\A/[A-Za-z0-9_./~\-]+\z#D', $path) || str_contains($path, '..') || str_contains($path, '//')) {
            return $this->deny(400);
        }
        $method = $request->method();
        $grant = $request->cookies->get(MailNativeSession::COOKIE);
        try {
            if ($path === '/_andy_mail_exchange') {
                if ($method !== 'POST' || $request->header('Origin') !== MailNativeSession::ERP_ORIGIN || strlen($request->getContent()) > 256) {
                    return $this->deny(403);
                }
                $token = $this->sessions->exchange($request->input('code'));
                if (! $token) {
                    return $this->deny(403);
                }
                if ($grant) {
                    $this->sessions->revoke($grant);
                }

                return response('', 303, $this->headers() + ['Location' => '/'])->withCookie($this->cookie($token, 7200));
            }
            if ($path === '/api/auth/login') {
                if ($method !== 'POST' || $request->header('Origin') !== $origin || strlen($request->getContent()) > 1024) {
                    return $this->deny(403);
                }
                $key = 'andy-mail-login:'.hash('sha256', (string) $request->ip().'|'.mb_strtolower((string) $request->input('email')));
                if (RateLimiter::tooManyAttempts($key, 5)) {
                    return $this->deny(429);
                }
                RateLimiter::hit($key, 60);
                $token = $this->sessions->login($request->input('email'), $request->input('password'));
                if (! $token) {
                    return $this->deny(403);
                }
                if ($grant) {
                    $this->sessions->revoke($grant);
                }
                $actor = $this->sessions->verified($token);

                return $this->json(['user' => $this->user($actor)])->withCookie($this->cookie($token, 7200));
            }
            $actor = $this->sessions->verified($grant);
            if ($path === '/api/auth/me' && $method === 'GET') {
                return $this->json(['user' => $actor ? $this->user($actor) : null, 'setupRequired' => false]);
            }
            if (! $actor) {
                return $this->deny(401);
            }
            if ($path === '/api/auth/logout' && $method === 'POST' && $request->header('Origin') === $origin) {
                $this->sessions->revoke($grant);

                return $this->json(['ok' => true])->withCookie($this->cookie('', -3600));
            }
            if ($method === 'POST' && preg_match('#\\A/api/emails/([a-f0-9]{32}~[a-f0-9]{32}~inbox)/byl-(orders|tickets)\\z#D', $path, $m)) {
                if ($request->header('Origin') !== $origin || strlen($request->getContent()) > 16000) {
                    return $this->deny(403);
                }
                $response = app(MailNativeBusiness::class)->perform($actor, $m[1], $m[2], $request->all());
                $response->headers->add($this->headers());

                return $response;
            }
            if ($method !== 'GET') {
                return $this->deny(403);
            }
            if ($path === '/api/accounts') {
                return $this->json(['accounts' => $this->reader->accounts($actor)]);
            }
            if ($path === '/api/folders') {
                return $this->json(['folders' => [['path' => 'inbox', 'name' => '收件箱', 'flags' => [], 'role' => 'inbox'], ['path' => 'sent', 'name' => '已发送', 'flags' => [], 'role' => 'sent']]]);
            }
            if ($path === '/api/emails') {
                parse_str(parse_url($uri, PHP_URL_QUERY) ?? '', $query);

                return $this->json($this->reader->list($actor, $query));
            }
            if (preg_match('#\A/api/emails/([a-f0-9]{32}~[a-f0-9]{32}~(?:inbox|sent))\z#D', $path, $m)) {
                return $this->json($this->reader->detail($actor, $m[1]));
            }
            if (preg_match('#\\A/api/emails/([a-f0-9]{32}~[a-f0-9]{32}~(?:inbox|sent))/byl-conversation\\z#D', $path, $m)) {
                parse_str(parse_url($uri, PHP_URL_QUERY) ?? '', $query);
                $page = $query['page'] ?? '0';
                abort_unless(is_string($page) && preg_match('/\\A(?:0|[1-9][0-9]?)\\z/D', $page), 422);

                return $this->json($this->reader->conversation($actor, $m[1], (int) $page));
            }
            if (preg_match('#\A/api/emails/([a-f0-9]{32}~[a-f0-9]{32}~inbox)/byl-ticket/([1-9][0-9]{0,17})\z#D', $path, $m)) {
                return $this->json($this->reader->ticketDetail($actor, $m[1], (int) $m[2]));
            }
            if (preg_match('#\A/api/attachments/([a-f0-9]{32}~[a-f0-9]{32}~(?:inbox|sent))~([1-9][0-9]{0,5})\z#D', $path, $m)) {
                return $this->reader->attachment($actor, $m[1], $m[2]);
            }
            if ($path === '/api/today') {
                $window = $this->reader->list($actor, ['view' => 'history']);
                $rows = $window['emails'];
                $new = array_values(array_filter($rows, fn ($r) => ($r['isNew'] ?? false) === true));
                $star = array_values(array_filter($rows, fn ($r) => ($r['isFlagged'] ?? false) === true));
                $today = array_values(array_filter($rows, fn ($r) => str_starts_with((string) ($r['date'] ?? ''), gmdate('Y-m-d'))));

                return $this->json(['verificationCodes' => [], 'newEmails' => $new, 'todayEmails' => $today, 'starredEmails' => $star,
                    'dueSnoozedEmails' => [], 'pendingFollowUps' => [], 'limited' => true, 'stats' => ['newCount' => count($new), 'todayCount' => count($today),
                        'unreadTodayCount' => count(array_filter($today, fn ($r) => ($r['isNew'] ?? false) === true)), 'starredCount' => count($star), 'codeCount' => 0]]);
            }
            if ($path === '/api/tasks-events') {
                return $this->json(['tasks' => [], 'events' => [], 'disabled' => true]);
            }
            if ($path === '/api/labels') {
                return $this->json(['labels' => []]);
            }
            if ($path === '/api/notifications/rules') {
                return $this->json(['rules' => []]);
            }
            if ($path === '/api/rollup-rules') {
                return $this->json(['rules' => []]);
            }

            return $this->deny(403);
        } catch (ValidationException) {
            return $this->deny(422);
        } catch (HttpExceptionInterface $e) {
            return $this->deny($e->getStatusCode());
        } catch (Throwable) {
            return $this->deny(503);
        }
    }
}
