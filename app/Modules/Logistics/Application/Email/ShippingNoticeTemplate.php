<?php

namespace App\Modules\Logistics\Application\Email;

use DOMDocument;
use DOMElement;
use InvalidArgumentException;

final class ShippingNoticeTemplate
{
    public const FROM = 'shipping@beyourlover.com';

    public const REPLY_TO = 'support@beyourlover.com';

    public const VARIABLES = ['order_number', 'carrier_name', 'tracking_number', 'tracking_url', 'items_rows_html', 'items_plain_text'];

    public static function defaults(): array
    {
        return [
            'subject' => 'Your package tracking is ready | Order {{order_number}}',
            'html' => file_get_contents(resource_path('mail/shipping/default.html')),
            'plain' => file_get_contents(resource_path('mail/shipping/default.txt')),
        ];
    }

    public static function validate(array $data): array
    {
        $v = [];
        foreach (['subject' => 250, 'html' => 30000, 'plain' => 10000] as $k => $max) {
            if (! is_string($data[$k] ?? null) || trim($data[$k]) === '' || strlen($data[$k]) > $max) {
                throw new InvalidArgumentException('模板字段不完整或过长。');
            }
            $v[$k] = $data[$k];
        }
        if (preg_match('/[\r\n\x00]/', $v['subject'])) {
            throw new InvalidArgumentException('主题不能包含换行。');
        }
        self::variables($v['subject'], ['order_number']);
        self::variables($v['html'], ['order_number', 'carrier_name', 'tracking_number', 'tracking_url', 'items_rows_html']);
        self::variables($v['plain'], ['order_number', 'carrier_name', 'tracking_number', 'tracking_url', 'items_plain_text']);
        if (substr_count($v['html'], '{{items_rows_html}}') !== 1 || substr_count($v['plain'], '{{items_plain_text}}') !== 1) {
            throw new InvalidArgumentException('每封邮件仅允许一组本包裹商品。');
        }
        // Editable safe message fragment, no scripts, remote assets, arbitrary
        // destinations or active content. Preview is sandboxed as well.
        preg_match_all('/<!--.*?-->/s', $v['html'], $comments);
        preg_match_all('/<!--.*?-->/s', self::defaults()['html'], $approvedComments);
        if (array_diff($comments[0], $approvedComments[0]) || preg_match('/<(?:script|iframe|img|form|object|embed|meta|link|style|svg|math|input|video|audio)\b/i', $v['html'])) {
            throw new InvalidArgumentException('邮件模板包含不安全内容。');
        }
        $d = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $ok = $d->loadHTML('<!doctype html><html><body>'.$v['html'].'</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (! $ok) {
            throw new InvalidArgumentException('邮件 HTML 无效。');
        }
        $allowed = ['html', 'body', 'div', 'table', 'tr', 'td', 'span', 'h1', 'h2', 'p', 'a', 'strong', 'b', 'em', 'i', 'br', 'tbody', 'thead', 'th', 'ul', 'li'];
        foreach ($d->getElementsByTagName('*') as $element) {
            if (! $element instanceof DOMElement || ! in_array(strtolower($element->tagName), $allowed, true)) {
                throw new InvalidArgumentException('邮件 HTML 含不支持的标签。');
            }
            foreach ($element->attributes as $attribute) {
                $name = strtolower($attribute->name);
                $value = $attribute->value;
                if (! in_array($name, ['style', 'role', 'width', 'height', 'cellspacing', 'cellpadding', 'border', 'align', 'colspan', 'rowspan', 'bgcolor', 'href'], true)) {
                    throw new InvalidArgumentException('邮件 HTML 含不支持的属性。');
                }
                if ($name === 'href' && ! in_array($value, ['{{tracking_url}}', 'mailto:'.self::REPLY_TO], true)) {
                    throw new InvalidArgumentException('只允许真实跟踪链接和 Support 邮件链接。');
                }
                if ($name === 'style' && preg_match('/(?:url\s*\(|expression|@import|behavior\s*:|javascript\s*:|data\s*:)/i', $value)) {
                    throw new InvalidArgumentException('邮件样式含不安全内容。');
                }
                if (str_contains($value, '{{items_rows_html}}') || ($name !== 'href' && str_contains($value, '{{tracking_url}}'))) {
                    throw new InvalidArgumentException('模板变量位置不合法。');
                }
            }
        }
        if (! preg_match('/href=["\']\{\{tracking_url\}\}["\']/', $v['html'])) {
            throw new InvalidArgumentException('缺少有效的跟踪按钮。');
        }

        return $v;
    }

    private static function variables(string $text, array $allowed): void
    {
        preg_match_all('/\{\{([a-z_]+)\}\}/', $text, $m);
        if (array_diff($m[1], $allowed) || array_diff($allowed, $m[1]) || preg_match('/\{\{/', preg_replace('/\{\{[a-z_]+\}\}/', '', $text))) {
            throw new InvalidArgumentException('模板必须保留所列变量，不得增加任意变量。');
        }
    }

    public static function revision(array $v): string
    {
        return hash('sha256', json_encode([$v['subject'], $v['html'], $v['plain']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    public static function render(array $v, array $snapshot): array
    {
        $v = self::validate($v);
        $esc = static fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $text = static fn ($s) => preg_replace('/[\x00-\x1F\x7F]/u', ' ', (string) $s) ?? '';
        $rows = '';
        $lines = [];
        foreach ($snapshot['items'] as $item) {
            $name = $text($item['name']);
            $sku = $text($item['sku']);
            $rows .= '<tr><td style="padding:12px 10px 12px 18px;border-top:1px solid #e7dce2;font-size:14px;line-height:20px;color:#332a30;word-break:break-word;">'.$esc($name).'</td><td style="padding:12px 18px 12px 0;border-top:1px solid #e7dce2;font-size:13px;line-height:20px;color:#736973;word-break:break-word;">'.$esc($sku).'</td></tr>';
            $lines[] = $name.' — '.$sku;
        }
        $plain = [];
        $html = [];
        foreach (['order_number', 'carrier_name', 'tracking_number', 'tracking_url'] as $key) {
            $placeholder = '{{'.$key.'}}';
            $plain[$placeholder] = $text($snapshot[$key]);
            $html[$placeholder] = $esc($snapshot[$key]);
        }
        $html['{{items_rows_html}}'] = $rows;
        $plain['{{items_plain_text}}'] = implode("\n", $lines);

        return ['to' => $snapshot['recipient'], 'subject' => strtr($v['subject'], $plain), 'text' => strtr($v['plain'],$plain), 'html' => strtr($v['html'],$html)];
    }
}
