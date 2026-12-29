<?php

namespace App\Modules\Traffic\Experience\Controllers;

use App\Modules\Identity\Application\DealerAccountAccess;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Marketing\Experience\Controllers\SeoNativeEntryController;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class AnalyticsEntryController
{
    public static function allows(mixed $user): bool
    {
        return $user instanceof User && $user->is_active
            && ! DealerAccountAccess::external($user) && $user->can('marketing.view');
    }

    public static function allowsNative(mixed $user): bool
    {
        $mappedIds = config('andy-app-access.apps.analytics.allowed_erp_ids', []);

        return self::allows($user) && self::livePolicyReady() && is_array($mappedIds)
            && in_array((string) $user->getKey(), $mappedIds, true);
    }

    private static function livePolicyReady(): bool
    {
        return config('andy-app-access.enabled') === true
            && config('andy-app-access.private_transport_verified') === true
            && config('andy-app-access.apps.analytics.enabled') === true;
    }

    // This is only a launch URL. Neither ERP sessions nor API credentials are
    // forwarded to Umami. The private proxy and native user must independently
    // authenticate, and site/role revocation must be verified before activation.
    private static function nativeEntryUrl(): ?string
    {
        if (! self::livePolicyReady() || config('analytics-native.enabled') !== true || config('analytics-native.private_access_verified') !== true) {
            return null;
        }
        $origin = config('analytics-native.origin');
        if (! is_string($origin) || ! preg_match('~\Ahttps://([a-z0-9-]+\.[a-z0-9-]+\.ts\.net):10443/?\z~D', $origin, $matches)) {
            return null;
        }
        $host = $matches[1];
        if (! str_contains($host, '.') || filter_var($host, FILTER_VALIDATE_IP)
            || ! filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            return null;
        }
        return 'https://'.$host.':10443/';
    }

    public function native(Request $request): Response
    {
        abort_unless(self::allowsNative($request->user()), 403);
        $url = self::nativeEntryUrl();
        abort_if($url === null, 404);

        if (config('analytics-native.auto_login_enabled') === true && (string) $request->user()->getKey() === '1') {
            if ($request->header('X-Inertia')) {
                return response('', 409, ['X-Inertia-Location' => '/ana/native', 'Cache-Control' => 'private, no-store']);
            }
            return $this->launch($request, $url);
        }

        // The verified private host requires its own identity gate and native
        // Umami login; this launch endpoint never issues a token or bypasses it.
        $headers = ['Cache-Control' => 'private, no-store, max-age=0', 'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex, nofollow'];
        if ($request->header('X-Inertia')) {
            return response('', 409, $headers + ['X-Inertia-Location' => $url]);
        }
        return redirect()->away($url, 302, $headers);
    }

    private function launch(Request $request, string $url): Response
    {
        $user = $request->user();
        $nativeId = config('analytics-native.auto_login_native_id');
        $keyPath = config('analytics-native.auto_login_key_path');
        abort_unless((string) $user->getKey() === '1' && is_string($nativeId)
            && preg_match('/^[a-f0-9-]{36}$/D', $nativeId) === 1
            && is_string($keyPath) && is_file($keyPath) && is_readable($keyPath), 503);
        $key = file_get_contents($keyPath);
        abort_unless(is_string($key) && strlen($key) === SODIUM_CRYPTO_SIGN_SECRETKEYBYTES, 503);
        $b64 = static fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
        $now = (int) floor(microtime(true) * 1000);
        $origin = rtrim($url, '/');
        $claims = [
            'v' => 1, 'aud' => 'andy-analytics-native', 'actor' => 1,
            'nativeId' => $nativeId, 'host' => $origin, 'iat' => $now,
            'exp' => $now + 30000, 'jti' => (string) \Illuminate\Support\Str::uuid(),
        ];
        $raw = $b64(json_encode($claims, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $ticket = $raw.'.'.$b64(sodium_crypto_sign_detached($raw, $key));
        sodium_memzero($key);
        $nonce = base64_encode(random_bytes(18));
        $action = htmlspecialchars($origin.'/andy-native-launch', ENT_QUOTES, 'UTF-8');
        $value = htmlspecialchars($ticket, ENT_QUOTES, 'UTF-8');
        $html = '<!doctype html><meta charset="utf-8"><title>Andy Analytics OS</title>'
            .'<form id="launch" method="post" action="'.$action.'"><input type="hidden" name="ticket" value="'.$value.'">'
            .'<noscript><button type="submit">打开分析系统</button></noscript></form>'
            .'<script nonce="'.$nonce.'">document.getElementById("launch").submit();</script>';
        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'private, no-store, max-age=0',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'X-Robots-Tag' => 'noindex, nofollow',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; script-src 'nonce-{$nonce}'; form-action {$origin}; frame-ancestors 'none'; base-uri 'none'",
        ]);
    }

    public function __invoke(Request $request): Response
    {
        abort_unless(self::allows($request->user()), 403);
        if (self::allowsNative($request->user()) && self::nativeEntryUrl() !== null) {
            return $this->native($request);
        }

        return $this->workspace($request);
    }

    public function workspace(Request $request): Response
    {
        abort_unless(self::allows($request->user()), 403);
        if ($request->header('X-Inertia')) {
            $path = $request->routeIs('analytics.workspace') ? '/ana/workspace' : '/ana';

            return response('', 409, ['X-Inertia-Location' => $path, 'Cache-Control' => 'private, no-store']);
        }

        // This is deliberately an independent document, not an ERP workspace tab.
        // No raw events, synthetic business values, external URLs or credentials.
        $html = file_get_contents(resource_path('content/analytics/andy-analytics-workspace.html'));
        abort_unless(is_string($html) && preg_match('~<script>(.*?)</script>~s', $html, $script) === 1, 503);
        $hash = base64_encode(hash('sha256', $script[1], true));
        if (self::allowsNative($request->user()) && self::nativeEntryUrl() !== null) {
            $html = str_replace('<!-- ANDY_NATIVE_ENTRY -->', '<a class="erp-return" href="/ana/native">打开原生分析系统 ↗</a>', $html);
        }
        if (SeoNativeEntryController::allows($request->user()) && SeoNativeEntryController::nativeEntryUrl() !== null) {
            $html = str_replace('<!-- ANDY_SEO_ENTRY -->', '<option value="seo">Andy SEO OS</option>', $html);
        }
        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Robots-Tag' => 'noindex, nofollow',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'Content-Security-Policy' => "default-src 'none'; script-src 'sha256-{$hash}'; style-src 'unsafe-inline'; img-src data:; connect-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'",
        ]);
    }
}
