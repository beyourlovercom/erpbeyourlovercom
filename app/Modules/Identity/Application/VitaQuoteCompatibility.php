<?php

namespace App\Modules\Identity\Application;

use DOMDocument;

/** A quoted raster is not a new attachment grant. Only bytes already visible
 * from the same freshly authorized original may become digest-only markers. */
final class VitaQuoteCompatibility
{
    private const MAX_IMAGE = 524288;

    private const MAX_TOTAL = 1048576;

    private const MAX_COUNT = 8;

    private static function images(string $html): array
    {
        if (! preg_match('/<\s*img\b/i', $html)) {
            return [null, []];
        }
        $doc = new DOMDocument;
        $parsed = @$doc->loadHTML('<?xml encoding="UTF-8"><html><body>'.$html.'</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        abort_unless($parsed && $doc->getElementsByTagName('img')->length > 0, 422, self::message());

        return [$doc, iterator_to_array($doc->getElementsByTagName('img'))];
    }

    private static function fixedIcon(string $src): bool
    {
        $icons = json_decode((string) file_get_contents(base_path('apps/byl-mail-center/signature_icons.json')), true);

        return is_array($icons) && preg_match('/\Acid:byl-signature-([^<>\s]+)@signature\.local\z/D', $src, $m)
            && array_key_exists($m[1], $icons);
    }

    private static function raster(string $src): ?array
    {
        if (! preg_match('#\Adata:(image/(?:png|jpeg|gif));base64,([A-Za-z0-9+/=]+)\z#D', $src, $m)
            || strlen($m[2]) > (int) ceil(self::MAX_IMAGE / 3) * 4) {
            return null;
        }
        $bytes = base64_decode($m[2], true);
        $magic = ['image/png' => "\x89PNG\r\n\x1a\n", 'image/jpeg' => "\xff\xd8\xff", 'image/gif' => 'GIF8'];

        return is_string($bytes) && strlen($bytes) > 0 && strlen($bytes) <= self::MAX_IMAGE
            && str_starts_with($bytes, $magic[$m[1]]) ? ['hash' => hash('sha256', $bytes), 'mime' => $m[1], 'size' => strlen($bytes)] : null;
    }

    public static function requiresSourceBound(string $quote): bool
    {
        [, $images] = self::images($quote);
        foreach ($images as $img) {
            if (! self::fixedIcon($img->getAttribute('src'))) {
                return true;
            }
        }

        return false;
    }

    public static function assertCanSend(string $quote): void
    {
        abort_if(self::requiresSourceBound($quote), 422, self::message());
    }

    /** Called before durable intent, with fresh exact original's inert HTML. */
    public static function bind(string $quote, string $original): string
    {
        [$doc, $images] = self::images($quote);
        if (! $doc) {
            return $quote;
        }
        [, $originalImages] = self::images($original);
        $allowed = [];
        foreach ($originalImages as $img) {
            $raster = self::raster($img->getAttribute('src'));
            if ($raster) {
                $allowed[$raster['hash']] = $raster;
            }
        }
        $seen = [];
        $total = 0;
        foreach ($images as $img) {
            $src = $img->getAttribute('src');
            if (self::fixedIcon($src)) {
                continue;
            }
            $raster = self::raster($src);
            abort_unless($raster && isset($allowed[$raster['hash']]) && $allowed[$raster['hash']] === $raster
                && ! isset($seen[$raster['hash']]), 422, self::message());
            $seen[$raster['hash']] = true;
            $total += $raster['size'];
            abort_if(count($seen) > self::MAX_COUNT || $total > self::MAX_TOTAL, 422, self::message());
            $img->setAttribute('src', 'cid:byl-quote-'.$raster['hash'].'@inline.local');
        }
        abort_unless($seen, 422, self::message());
        $body = $doc->getElementsByTagName('body')->item(0);
        abort_unless($body, 422, self::message());
        $html = '';
        foreach ($body->childNodes as $node) {
            $html .= $doc->saveHTML($node);
        }
        abort_unless($html !== '' && strlen($html) <= 250000, 422, self::message());

        return $html;
    }

    public static function message(): string
    {
        return '当前 Vita 发送通道不能安全保留这封原邮件中的内嵌图片，尚未提交发送；原件不受影响。请先移除引用图片，或等待原件图片发送功能启用。';
    }
}
