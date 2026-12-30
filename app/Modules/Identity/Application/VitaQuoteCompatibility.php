<?php

namespace App\Modules\Identity\Application;

use DOMDocument;

/** Existing Vita sender only accepts its fixed company signature CID in a quote.
 * Fail before durable send intent rather than silently dropping original images. */
final class VitaQuoteCompatibility
{
    public static function assertCanSend(string $quote): void
    {
        if (!preg_match('/<\s*img\b/i', $quote)) {
            return;
        }
        $icons = json_decode((string) file_get_contents(base_path('apps/byl-mail-center/signature_icons.json')), true);
        $doc = new DOMDocument();
        $parsed = @$doc->loadHTML('<?xml encoding="UTF-8"><html><body>'.$quote.'</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        abort_unless($parsed && is_array($icons) && $doc->getElementsByTagName('img')->length > 0, 422, self::message());
        foreach ($doc->getElementsByTagName('img') as $img) {
            $src = $img->getAttribute('src');
            abort_unless(preg_match('/\Acid:byl-signature-([^<>\s]+)@signature\.local\z/D', $src, $m)
                && array_key_exists($m[1], $icons), 422, self::message());
        }
    }

    public static function message(): string
    {
        return '当前 Vita 发送通道不能保留原邮件中的内嵌图片，尚未提交发送；原件不受影响。请先移除引用图片，或等待原件图片发送功能启用。';
    }
}
