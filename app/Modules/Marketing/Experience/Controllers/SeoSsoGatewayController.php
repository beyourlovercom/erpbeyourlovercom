<?php

namespace App\Modules\Marketing\Experience\Controllers;

use App\Modules\Marketing\Application\SeoSsoSession;
use App\Modules\Marketing\Application\SeoStaticAssetMirror;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class SeoSsoGatewayController
{
    private const NATIVE_CSP = "default-src 'self'; script-src 'self' 'unsafe-inline' 'unsafe-eval' blob:; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self'; frame-src 'self'; object-src 'none'; form-action 'self'; frame-ancestors 'none'; base-uri 'self'";

    public function __construct(private readonly SeoSsoSession $sessions) {}

    public function launch(Request $request): Response
    {
        $origin = SeoSsoSession::publicOrigin();
        if (! $origin || ! SeoNativeEntryController::allows($request->user())) {
            return $this->deny(403);
        }
        if ($request->header('X-Inertia')) {
            return response('', 409, $this->headers() + ['X-Inertia-Location' => '/seo']);
        }
        $code = $this->sessions->issue($request->user(), $request->session()->getId());
        if (! $code) {
            return $this->deny(503);
        }
        $nonce = base64_encode(random_bytes(18));

        // Never put the credential in a URL, referrer or log.
        return response('<!doctype html><html lang="zh-CN"><meta charset="utf-8"><title>Andy SEO OS</title>'
            .'<p role="status" aria-live="polite">正在进入 Andy SEO OS…</p>'
            .'<form id="andy-seo-sso" method="post" action="'.$origin.'/_andy_sso_exchange" hidden>'
            .'<input type="hidden" name="code" value="'.$code.'"></form>'
            .'<noscript>请启用 JavaScript 后重新打开 SEO 入口。</noscript>'
            .'<script nonce="'.$nonce.'">(()=>{const f=document.getElementById("andy-seo-sso");if(!f.dataset.submitted){f.dataset.submitted="1";f.submit();}})();</script></html>', 200, array_replace($this->headers(), [
                // Cross-origin form POST must retain only the ERP origin; no code or path in Referer.
                'Referrer-Policy' => 'strict-origin',
                'Content-Type' => 'text/html; charset=utf-8',
                'Content-Security-Policy' => "default-src 'none'; form-action ".$origin."; script-src 'nonce-".$nonce."'; frame-ancestors 'none'; base-uri 'none'",
            ]));
    }

    public function gateway(Request $request): Response
    {
        $origin = SeoSsoSession::publicOrigin();
        // The public host alone does not establish trust. Only the dedicated
        // Nginx vhost sets this FastCGI server variable after host routing.
        if (! $origin || $request->getHost() !== parse_url($origin, PHP_URL_HOST)) {
            return $this->deny(404);
        }
        $uri = $request->server('ANDY_SEO_ORIGINAL_URI');
        if (! self::safeUri($uri)) {
            return $this->deny(400);
        }
        $method = $request->method();
        if (! in_array($method, ['GET', 'HEAD', 'POST'], true)) {
            return $this->deny(405);
        }
        if ($uri === '/_andy_sso_exchange') {
            if ($method !== 'POST' || $request->header('Origin') !== SeoSsoSession::ERP_ORIGIN
                || strlen($request->getContent()) > 256) {
                return $this->deny(403);
            }
            $grant = $this->sessions->exchange($request->input('code'));
            if (! $grant) {
                return $this->deny(403);
            }

            return response('', 303, $this->headers() + ['Location' => '/'])
                ->withCookie($this->grantCookie($grant, 120 * 60))
                ->withCookie($this->nativeCookie('', -1));
        }
        if ($method === 'POST' && $request->header('Origin') !== $origin) {
            return $this->deny(403);
        }
        $grant = $request->cookies->get(SeoSsoSession::COOKIE);
        $user = $this->sessions->verifiedUser($grant);
        if (! $user) {
            // Never redirect an AJAX POST or forbidden request into a login.
            if ($method === 'POST' || $request->expectsJson()) {
                return $this->deny(401);
            }

            return response('', 302, $this->headers() + ['Location' => SeoSsoSession::ERP_ORIGIN.'/seo'])
                ->withCookie($this->grantCookie('', -1))->withCookie($this->nativeCookie('', -1));
        }
        $path = parse_url($uri, PHP_URL_PATH);
        if ($path === '/login.php') {
            if ($method !== 'GET' || $request->query('sec') !== 'logout') {
                return $this->deny(403);
            }
            try {
                $this->sessions->revoke($grant);
            } catch (Throwable) {
                return $this->deny(503);
            }

            return response('', 303, $this->headers() + ['Location' => SeoSsoSession::ERP_ORIGIN.'/'])
                ->withCookie($this->grantCookie('', -1))->withCookie($this->nativeCookie('', -1));
        }
        if (! self::allowedPath($path)) {
            return $this->deny(403);
        }
        $body = $request->getContent();
        if (strlen($body) > 1024 * 1024 || ($method !== 'POST' && $body !== '')) {
            return $this->deny(413);
        }
        // Verified static bytes can stay local to the authenticated ERP gateway.
        // All unknown versions, paths and dynamic requests retain native routing.
        $mirror = app(SeoStaticAssetMirror::class)->respond($request, $uri, $this->headers() + ['Content-Security-Policy' => self::NATIVE_CSP]);
        if ($mirror !== null) {
            return $mirror;
        }
        // Native POST is restricted to read-only alert fetch and the already-approved
        // isolated research draft; no SEO job, credentials or settings writes.
        // Compare the exact submitted raw form, not Laravel's null-normalized input or query parameters.
        parse_str($body, $posted);
        $draftPost = $path === '/andy-content.php' && ($posted['andy_action'] ?? null) === 'save_research';
        $readAlerts = $path === '/alerts.php' && ($posted['sec'] ?? null) === 'fetch_alerts' && in_array($posted['view'] ?? null, ['0', ''], true);
        if ($method === 'POST' && ! $draftPost && ! $readAlerts) {
            return $this->deny(403);
        }
        $stamp = (string) now()->getTimestamp();
        $nonce = bin2hex(random_bytes(16));
        $actor = (string) $user->getKey();
        $binding = hash('sha256', $grant);
        $canonical = implode("\n", ['andy-seo-sso-r9', $method, $uri, $actor, $binding, $stamp, $nonce, hash('sha256', $body)]);
        $headers = [
            'X-Andy-Seo-Actor' => $actor, 'X-Andy-Seo-Binding' => $binding,
            'X-Andy-Seo-Timestamp' => $stamp, 'X-Andy-Seo-Nonce' => $nonce,
            'X-Andy-Seo-Signature' => hash_hmac('sha256', $canonical, SeoSsoSession::key()),
            'Accept' => '*/*', 'Accept-Encoding' => 'identity',
        ];
        $native = $request->cookies->get('ANDYSEO_NATIVE');
        if (is_string($native) && preg_match('/\A[a-zA-Z0-9,-]{16,128}\z/D', $native)) {
            $headers['Cookie'] = 'ANDYSEO_NATIVE='.$native;
        }
        if ($method === 'POST') {
            $type = $request->header('Content-Type');
            if (! is_string($type) || ! preg_match('~\Aapplication/x-www-form-urlencoded(?:;\s*charset=UTF-8)?\z~iD', $type)) {
                return $this->deny(415);
            }
            $headers['Content-Type'] = $type;
            $headers['Origin'] = $origin;
        }
        try {
            $upstream = Http::withHeaders($headers)->connectTimeout(3)->timeout(25)->withOptions(['allow_redirects' => false, 'verify' => true])
                ->send($method, SeoSsoSession::upstreamOrigin().$uri, ['body' => $body]);
        } catch (Throwable) {
            return $this->deny(503);
        }
        $status = $upstream->status();
        if ($status >= 500 || strlen($upstream->body()) > 12 * 1024 * 1024) {
            return $this->deny(502);
        }
        $out = $this->headers();
        if ($type = $upstream->header('Content-Type')) {
            $out['Content-Type'] = $type;
        }
        // Permit relative same-origin redirects only; external or private
        // Location values cannot leak the upstream network or become open redirects.
        if ($status >= 300 && $status < 400 && $status !== 304) {
            $loc = $upstream->header('Location');
            if (str_starts_with($loc, $origin.'/')) {
                $loc = substr($loc, strlen($origin));
            }
            if (! self::safeUri($loc)) {
                return $this->deny(502);
            }
            $out['Location'] = $loc;
        }
        $out['Content-Security-Policy'] = self::NATIVE_CSP;
        $response = response($method === 'HEAD' ? '' : $upstream->body(), $status, $out);
        foreach ($upstream->toPsrResponse()->getHeader('Set-Cookie') as $cookie) {
            if (preg_match('/\AANDYSEO_NATIVE=([A-Za-z0-9,-]{16,128})(?:;|\z)/D', $cookie, $m)) {
                $response->withCookie($this->nativeCookie($m[1], 0));
            }
        }

        return $response;
    }

    public static function safeUri(mixed $uri): bool
    {
        if (! is_string($uri) || strlen($uri) > 4096 || ! str_starts_with($uri, '/')
            || str_starts_with($uri, '//') || preg_match('/[\x00-\x20\x7f\\\\#]/', $uri)) {
            return false;
        }
        $path = explode('?', $uri, 2)[0];

        // Never decode a browser-supplied path. Native routes/assets only
        // use literal ASCII; rejecting percent here eliminates double decoding.
        return preg_match('~\A/[A-Za-z0-9_./-]*\z~D', $path) === 1
            && ! preg_match('~(?:^|/)\.{1,2}(?:/|$)|//~', $path);
    }

    public static function allowedPath(string $path): bool
    {
        if ($path === '/' || $path === '/manifest.json') {
            return true;
        }
        if (preg_match('~\A/(?:css|js|images|fonts|themes|jquery-ui)/[A-Za-z0-9_./-]+\.(?:css|js|png|jpg|jpeg|gif|svg|woff2?|ttf|eot|ico|webp|avif)\z~iD', $path)) {
            return true;
        }

        return preg_match('~\A/[a-zA-Z0-9_-]+\.php\z~D', $path)
            && ! preg_match('~\A/(?:login|register|payment_cancel|payment_return|apimanager|mcp-access|proxy|seo-plugins-manager|themes-manager|test_review_details|test_social_media_details|cron(?:-beacon|-ping)?|directorycheckercron|generate-reports|aibot-collect|aibot-collector|aivisibility-collect|as-connect|__andy_dispatch)\.php\z~iD', $path);
    }

    private function headers(): array
    {
        return ['Cache-Control' => 'private, no-store, max-age=0', 'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow', 'X-Content-Type-Options' => 'nosniff', 'X-Frame-Options' => 'DENY'];
    }

    private function deny(int $status): Response
    {
        return response('Andy SEO OS: '.$status, $status, $this->headers() + ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    private function grantCookie(string $value, int $seconds): Cookie
    {
        return new Cookie(SeoSsoSession::COOKIE, $value, time() + $seconds, '/', null, true, true, false, 'lax');
    }

    private function nativeCookie(string $value, int $seconds): Cookie
    {
        return new Cookie('ANDYSEO_NATIVE', $value, $seconds === 0 ? 0 : time() + $seconds, '/', null, true, true, false, 'lax');
    }
}
