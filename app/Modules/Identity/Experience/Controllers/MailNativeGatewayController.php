<?php

namespace App\Modules\Identity\Experience\Controllers;

use App\Modules\Identity\Application\MailNativeBusiness;
use App\Modules\Identity\Application\MailNativeCanonicalSender;
use App\Modules\Identity\Application\MailNativeDetailTiming;
use App\Modules\Identity\Application\MailNativeDrafts;
use App\Modules\Identity\Application\MailNativeGretaAliasScope;
use App\Modules\Identity\Application\MailNativeReadProjection;
use App\Modules\Identity\Application\MailNativeSession;
use App\Modules\Identity\Application\MailSignatureService;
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

    public function launch(Request $request, ?string $source = null): Response
    {
        $origin = MailNativeSession::origin();
        if (! $origin || ! MailNativeSession::permits($request->user())) {
            return $this->deny(403);
        }
        if ($source !== null) {
            abort_unless(preg_match('/\A([a-f0-9]{32})~([a-f0-9]{32})~inbox\z/D', $source, $parts), 404);
            $this->reader->detail($request->user(), $source);
        }
        if ($request->header('X-Inertia')) {
            return response('', 409, $this->headers() + ['X-Inertia-Location' => $source ? route('mail.workspace.show', ['mailbox' => $parts[1], 'message' => $parts[2]], false) : '/mail']);
        }
        $code = $this->sessions->issue($request->user(), $request->session()->getId(), $source);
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
        $this->reader->beginRequest();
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

                return response('', 303, $this->headers() + ['Location' => $this->sessions->destination($token)])->withCookie($this->cookie($token, 7200));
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
            if (in_array($path, ['/api/contacts', '/api/byl-contacts'], true) && in_array($method, ['GET', 'PUT'], true)) {
                $accounts = $this->reader->accounts($actor);
                abort_unless($accounts, 403);
                $canEdit = collect($accounts)->contains(fn ($a) => ($a['access']['canSend'] ?? false) === true);
                $contacts = app(MailContactsController::class);
                if ($method === 'PUT') {
                    abort_unless($path === '/api/byl-contacts' && $canEdit && $request->header('Origin') === $origin && strlen($request->getContent()) <= 80000, 403);

                    return $this->json($this->reader->json($contacts->save($this->reader->request($actor, $accounts[0]['id'], $request->all(), 'PUT'))) + ['canEdit' => true]);
                }
                $data = $this->reader->json($contacts->index($this->reader->request($actor, $accounts[0]['id'], [], 'GET')));
                if ($path === '/api/byl-contacts') {
                    return $this->json($data + ['canEdit' => $canEdit]);
                }

                return $this->json(['contacts' => array_map(fn ($c) => ['id' => hash('sha256', mb_strtolower($c['email'])), 'scope' => 'shared', 'email' => $c['email'], 'displayName' => $c['name'], 'labels' => [], 'source' => 'byl', 'createdAt' => '', 'updatedAt' => ''], $data['contacts'])]);
            }
            if (preg_match('#\A/api/byl-signatures(?:/([a-f0-9]{64})(/preview)?)?\z#D', $path, $sm)) {
                $svc = app(MailSignatureService::class);
                $allowed = array_column(array_filter($this->reader->accounts($actor), fn ($a) => ($a['access']['canSend'] ?? false) === true), 'id');
                $targets = array_values(array_filter($svc->list($actor), fn ($t) => in_array($t['mailbox'] === 'greta' ? MailNativeGretaAliasScope::mailbox() : $t['mailbox'], $allowed, true) && $t['canSend'] === true));
                $targets = array_map(fn ($t) => $t['mailbox'] === 'greta' ? array_replace($t, ['mailbox' => MailNativeGretaAliasScope::mailbox()]) : $t, $targets);
                if ($method === 'GET' && ! isset($sm[1])) {
                    return $this->json(['signatures' => $targets]);
                }
                abort_unless($method === 'POST' && isset($sm[1]) && collect($targets)->contains(fn ($t) => hash_equals($t['key'], $sm[1])) && $request->header('Origin') === $origin && strlen($request->getContent()) <= 50000, 403);
                $controller = app(MailSignatureController::class);
                $req = $this->reader->request($actor, $allowed[0], $request->all());
                $res = isset($sm[2]) ? $controller->preview($req, $sm[1]) : $controller->save($req, $sm[1]);
                $res->headers->add($this->headers());

                return $res;
            }
            if ($method === 'GET' && preg_match('#\\A/api/emails/([a-f0-9]{32}~[a-f0-9]{32}~inbox)/byl-business-overview\\z#D', $path, $overview)) {
                return $this->json(app(MailNativeBusiness::class)->overview($actor, $overview[1]));
            }
            if ($method === 'POST' && preg_match('#\\A/api/emails/([a-f0-9]{32}~[a-f0-9]{32}~inbox)/byl-(orders|tickets)\\z#D', $path, $m)) {
                if ($request->header('Origin') !== $origin || strlen($request->getContent()) > 16000) {
                    return $this->deny(403);
                }
                $response = app(MailNativeBusiness::class)->perform($actor, $m[1], $m[2], $request->all());
                $response->headers->add($this->headers());

                return $response;
            }
            if ($method === 'GET' && preg_match('#\A/api/drafts/([a-f0-9]{32})/inline/([a-f0-9]{32})\z#D', $path, $inline)) {
                abort_unless(config('mail-native.generic_send_enabled') === true, 403);

                return app(MailNativeDrafts::class)->inline($actor, $inline[1], $inline[2]);
            }
            if ($method === 'GET' && preg_match('#\A/api/drafts/compose-token/([a-f0-9]{32})/([a-f0-9]{32})\z#D', $path, $tokenMatch)) {
                abort_unless(config('mail-native.send_enabled') === true, 403);

                return $this->json(app(MailNativeDrafts::class)->readComposeToken($actor, $tokenMatch[1], $tokenMatch[2]));
            }
            if ($path === '/api/drafts' || preg_match('#\A/api/drafts/([a-f0-9]{32})(?:/(send|recover|new))?\z#D', $path, $draftMatch)) {
                if (config('mail-native.send_enabled') !== true) {
                    return $this->deny(403);
                }
                if ($method !== 'GET' && ($request->header('Origin') !== $origin || strlen($request->getContent()) > (config('mail-native.generic_send_enabled') === true ? 8000000 : 550000))) {
                    return $this->deny(403);
                }
                $drafts = app(MailNativeDrafts::class);
                if ($path === '/api/drafts' && $method === 'GET') {
                    return $this->json($drafts->listing($actor));
                }
                if ($path === '/api/drafts' && $method === 'POST') {
                    return $this->json($drafts->save($actor, $request->all()));
                }
                if (isset($draftMatch[1])) {
                    $id = $draftMatch[1];
                    $op = $draftMatch[2] ?? null;
                    if ($method === 'GET' && $op === null) {
                        return $this->json($drafts->read($actor, $id));
                    }
                    if ($method === 'PATCH' && $op === null) {
                        return $this->json($drafts->save($actor, $request->all(), $id));
                    }
                    if ($method === 'DELETE' && $op === null) {
                        $rev = $request->validate(['revision' => 'required|integer|min:0']);

                        return $this->json($drafts->remove($actor, $id, (int) $rev['revision']));
                    }
                    if ($method === 'POST' && $op === 'send') {
                        $rev = $request->validate(['revision' => 'required|integer|min:0']);

                        return $this->json($drafts->dispatch($actor, $id, (int) $rev['revision']));
                    }
                    if ($method === 'POST' && $op === 'new') {
                        $rev = $request->validate(['revision' => 'required|integer|min:0', 'confirmed' => 'required|boolean']);

                        return $this->json($drafts->startNew($actor, $id, (int) $rev['revision'], (bool) $rev['confirmed']));
                    }
                    if ($method === 'POST' && $op === 'recover') {
                        return $this->json($drafts->recover($actor, $id));
                    }
                }

                return $this->deny(403);
            }
            if (preg_match('#\A/api/byl-sync/([a-f0-9]{32})/(inbox|sent)\z#D', $path, $syncMatch)) {
                abort_unless(in_array($method, ['GET', 'POST'], true), 403);
                abort_if($method === 'POST' && ($request->header('Origin') !== $origin || $request->all() !== [] || strlen($request->getContent()) > 2), 403);

                return $this->json($this->reader->sync($actor, $syncMatch[1], $syncMatch[2], $method), $method === 'POST' ? 202 : 200);
            }
            if ($method === 'PATCH' && preg_match('#\A/api/emails/([a-f0-9]{32}~[a-f0-9]{32}~inbox)\z#D', $path, $m)) {
                abort_unless($request->header('Origin') === $origin && strlen($request->getContent()) < 1024, 403);

                return $this->json($this->reader->state($actor, $m[1], $request->all()));
            }
            if ($method === 'POST' && $path === '/api/emails/batch') {
                abort_unless($request->header('Origin') === $origin && strlen($request->getContent()) < 16000, 403);
                $data = $request->validate(['ids' => 'required|array|min:1|max:100', 'ids.*' => 'string|distinct|regex:/^[a-f0-9]{32}~[a-f0-9]{32}~inbox$/D', 'action' => 'required|in:mark-read,mark-unread,flag,unflag']);
                $success = 0;
                $failed = 0;
                $patch = match ($data['action']) {
                    'mark-read' => ['isRead' => true],'mark-unread' => ['isRead' => false],'flag' => ['isFlagged' => true],default => ['isFlagged' => false]
                };
                foreach ($data['ids'] as $id) {
                    try {
                        $this->reader->state($actor, $id, $patch);
                        $success++;
                    } catch (Throwable) {
                        $failed++;
                    }
                }

                return $this->json(['successCount' => $success, 'failureCount' => $failed]);
            }
            if ($method !== 'GET') {
                return $this->deny(403);
            }
            if ($path === '/api/signatures') {
                $signatures = [];
                foreach ($this->reader->accounts($actor) as $a) {
                    if ($a['access']['canSend'] !== true) {
                        continue;
                    }
                    try {
                        $s = app(MailNativeCanonicalSender::class)->signature($actor, $a['id']);
                        // Return a plain preview. Actual rich signature is canonical sender-side only.
                        $signatures[] = ['id' => $s['key'], 'userId' => (string) $actor->id, 'accountId' => $a['id'], 'name' => '当前 ERP 发件签名',
                            'contentText' => (string) $s['text'], 'contentHtml' => null, 'isDefault' => true, 'createdAt' => '', 'updatedAt' => ''];
                    } catch (Throwable) {
                    }
                }

                return $this->json(['signatures' => $signatures]);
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
                $timings = [];
                $response = $this->json($this->reader->detail($actor, $m[1], $timings));
                $header = MailNativeDetailTiming::header($timings);

                return $header === '' ? $response : $response->header('Server-Timing', $header);
            }
            if (preg_match('#\\A/api/emails/([a-f0-9]{32}~[a-f0-9]{32}~(?:inbox|sent))/byl-conversation\\z#D', $path, $m)) {
                parse_str(parse_url($uri, PHP_URL_QUERY) ?? '', $query);
                $page = $query['page'] ?? '0';
                abort_unless(is_string($page) && preg_match('/\\A(?:0|[1-9][0-9]?)\\z/D', $page), 422);

                return $this->json($this->reader->conversation($actor, $m[1], (int) $page));
            }
            if (preg_match('#\A/api/emails/([a-f0-9]{32}~[a-f0-9]{32}~(?:inbox|sent))/byl-customer\z#D', $path, $m)) {
                parse_str(parse_url($uri, PHP_URL_QUERY) ?? '', $query);

                return $this->json($this->reader->customer($actor, $m[1], $query));
            }
            if (preg_match('#\A/api/emails/([a-f0-9]{32}~[a-f0-9]{32}~inbox)/byl-ticket/([1-9][0-9]{0,17})\z#D', $path, $m)) {
                return $this->json($this->reader->ticketDetail($actor, $m[1], (int) $m[2]));
            }
            if (preg_match('#\A/api/attachments/([a-f0-9]{32}~[a-f0-9]{32}~(?:inbox|sent))~([1-9][0-9]{0,5})\z#D', $path, $m)) {
                return $this->reader->attachment($actor, $m[1], $m[2]);
            }
            if (preg_match('#\A/api/byl-receipts/([a-f0-9]{32})(?:/([a-f0-9]{32}))?\z#D', $path, $m)) {
                $sender = app(MailNativeCanonicalSender::class);

                return $this->json(isset($m[2]) ? $sender->receiptArchive($actor, $m[1], $m[2]) : $sender->receipts($actor, $m[1]));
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
        } finally {
            $this->reader->endRequest();
        }
    }
}
