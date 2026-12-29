<?php

namespace App\Modules\Marketing\Application;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** Exact private native SEO Panel static snapshot; never a dynamic result cache. */
final class SeoStaticAssetMirror
{
    public function respond(Request $request, string $uri, array $securityHeaders): ?Response
    {
        if (!in_array($request->method(), ['GET', 'HEAD'], true)) return null;
        $path = parse_url($uri, PHP_URL_PATH);
        $query = parse_url($uri, PHP_URL_QUERY) ?? '';
        if (!is_string($path) || !is_string($query) || str_contains($path, '..') || !preg_match(
            '~\A/(?:manifest\.json|(?:css|js|images|fonts|themes|jquery-ui)/[A-Za-z0-9_./-]+\.(?:css|js|png|jpg|jpeg|gif|svg|woff2?|ttf|eot|ico|webp|avif))\z~D', $path
        )) return null;

        $dir = config('seo-sso.static_mirror_directory');
        $pin = config('seo-sso.static_mirror_manifest_sha256');
        if (!is_string($dir) || !is_string($pin) || !preg_match('/\A[a-f0-9]{64}\z/D', $pin)) return null;

        try {
            $root = realpath($dir);
            if ($root === false || !is_dir($root)) return null;
            $manifestPath = $root.DIRECTORY_SEPARATOR.'_mirror_manifest.json';
            if (!is_file($manifestPath) || is_link($manifestPath) || filesize($manifestPath) > 131072) return null;
            $raw = file_get_contents($manifestPath);
            if (!is_string($raw) || !hash_equals($pin, hash('sha256', $raw))) return null;
            $manifest = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
            if (($manifest['format'] ?? null) !== 1) return null;
            $asset = $manifest['assets'][$path] ?? null;
            if (!is_array($asset) || !in_array($query, $asset['queries'] ?? [], true)) return null;

            $size = $asset['size'] ?? null;
            $sha = $asset['sha256'] ?? null;
            if (!is_int($size) || $size < 1 || $size > 2 * 1024 * 1024 || !is_string($sha)
                || !preg_match('/\A[a-f0-9]{64}\z/D', $sha)) return null;
            $candidate = $root.str_replace('/', DIRECTORY_SEPARATOR, $path);
            $file = realpath($candidate);
            if ($file === false || !str_starts_with($file, $root.DIRECTORY_SEPARATOR) || !is_file($file)
                || is_link($candidate) || filesize($file) !== $size) return null;
            $bytes = file_get_contents($file);
            if (!is_string($bytes) || strlen($bytes) !== $size || !hash_equals($sha, hash('sha256', $bytes))) return null;

            $type = $asset['content_type'] ?? null;
            // Caddy may omit MIME for WOFF2. Serve the registered font MIME, not default HTML.
            if ($type === null && str_ends_with($path, '.woff2')) $type = 'font/woff2';
            $allowed = ['text/css; charset=utf-8','text/javascript; charset=utf-8','application/javascript',
                'application/json','image/x-icon','image/png','image/jpeg','image/gif','image/svg+xml',
                'image/webp','image/avif','font/woff','font/woff2','font/ttf','application/vnd.ms-fontobject'];
            if (!is_string($type) || !in_array($type, $allowed, true)) return null;

            // Every reuse is revalidated AFTER SSO authorization. No shared/public cache.
            $headers = array_replace($securityHeaders, [
                'Content-Type' => $type, 'Cache-Control' => 'private, no-cache, max-age=0, must-revalidate',
                'ETag' => '"'.$sha.'"', 'Vary' => 'Cookie', 'X-Andy-Seo-Static' => 'verified-mirror',
            ]);
            if (in_array('"'.$sha.'"', $request->getETags(), true)) {
                return response('', 304, $headers);
            }

            return response($request->isMethod('HEAD') ? '' : $bytes, 200, $headers + ['Content-Length' => (string) $size]);
        } catch (Throwable) {
            // Missing or damaged snapshot must fall back to the existing authorized origin.
            return null;
        }
    }
}
