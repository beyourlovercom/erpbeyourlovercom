<?php

namespace App\Modules\Marketing\Application\Blog;

use RuntimeException;

final class GoogleDocsArticleParser
{
    public static function source(string $url): array
    {
        $p = parse_url(trim($url));
        if (! $p || ($p['scheme'] ?? '') !== 'https' || ($p['host'] ?? '') !== 'docs.google.com'
            || isset($p['user']) || isset($p['pass']) || isset($p['port'])
            || ! preg_match('#^/document/d/([A-Za-z0-9_-]{10,150})(?:/(?:edit|view|preview))?/?$#D', $p['path'] ?? '', $m)) {
            throw new RuntimeException('Invalid Google Docs URL.');
        }
        parse_str($p['query'] ?? '', $query);
        $tab = $query['tab'] ?? null;
        if ($tab !== null && (! is_string($tab) || ! preg_match('/^t\.[A-Za-z0-9_-]+$/D', $tab))) {
            throw new RuntimeException('Invalid Google Docs tab.');
        }

        return ['id' => $m[1], 'tab' => $tab, 'url' => 'https://docs.google.com/document/d/'.$m[1].'/edit'.($tab ? '?tab='.$tab : '')];
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function tabs(array $tabs): array
    {
        $result = [];
        foreach ($tabs as $tab) {
            if (isset($tab['documentTab'], $tab['tabProperties']['tabId'])) {
                $result[$tab['tabProperties']['tabId']] = $tab['documentTab'];
            }
            $result += self::tabs($tab['childTabs'] ?? []);
        }

        return $result;
    }

    public function parse(array $document, ?string $tabId, bool $editorial = false): array
    {
        $tabs = self::tabs($document['tabs'] ?? []);
        if ($tabId !== null && ! isset($tabs[$tabId])) {
            throw new RuntimeException('Requested Google Docs tab is missing.');
        }
        $tab = $tabId !== null ? $tabs[$tabId] : ($tabs ? reset($tabs) : $document);
        $metadata = [];
        $labels = ['seo title' => 'seo_title', 'slug' => 'slug', 'category' => 'category', 'tags' => 'tags', 'meta description' => 'meta_description', 'focus keyword' => 'focus_keyword'];
        $title = null;
        $candidate = '';
        $bodyStarted = false;
        $heading = '';
        $parts = [];
        $images = [];
        $list = null;
        foreach ($tab['body']['content'] ?? [] as $element) {
            if (isset($element['sectionBreak'])) {
                continue;
            }
            if (! isset($element['paragraph'])) {
                throw new RuntimeException('Unsupported document structure; import stopped to avoid losing content.');
            }
            $p = $element['paragraph'];
            $elements = $p['elements'] ?? [];
            $plain = trim(implode('', array_map(fn ($e) => (string) ($e['textRun']['content'] ?? ''), $elements)));
            $style = $p['paragraphStyle']['namedStyleType'] ?? 'NORMAL_TEXT';
            if (! $bodyStarted) {
                if ($plain === '' && (! $editorial || ! array_filter($elements, fn ($e) => isset($e['inlineObjectElement'])))) {
                    continue;
                }
                if (preg_match('/^([^:]+):\s*(.+)$/us', $plain, $m) && isset($labels[strtolower(trim($m[1]))])) {
                    $key = $labels[strtolower(trim($m[1]))];
                    if (isset($metadata[$key])) {
                        if ($editorial) continue;
                        throw new RuntimeException('Duplicate document metadata field.');
                    }
                    $metadata[$key] = trim($m[2]);

                    continue;
                }
                $bodyStarted = true;
                if (in_array($style, ['HEADING_1', 'TITLE'], true) && mb_strlen($plain) <= 200 && count($elements) === count(array_filter($elements, fn ($e) => isset($e['textRun'])))) {
                    $title = $plain;
                    $heading = $title;
                    continue;
                }
                if (! $editorial) {
                    throw new RuntimeException('Expected metadata followed by an H1 article title.');
                }
                // A plain line may be the introduction. Suggest it, but keep it in the body.
                if ($style === 'NORMAL_TEXT' && mb_strlen($plain) <= 200 && ! isset($p['bullet'])) {
                    $candidate = $plain;
                }
            }
            if (preg_match('/^HEADING_[1-6]$/', $style) && $plain !== '') {
                $heading = $plain;
            }
            $html = '';
            foreach ($elements as $e) {
                if (isset($e['textRun'])) {
                    $run = $e['textRun'];
                    $text = self::escape(rtrim((string) ($run['content'] ?? ''), "\r\n"));
                    $text = str_replace("\n", '<br>', $text);
                    $s = $run['textStyle'] ?? [];
                    foreach (['bold' => 'strong', 'italic' => 'em', 'underline' => 'u', 'strikethrough' => 's'] as $flag => $tag) {
                        if (! empty($s[$flag]) && $text !== '') {
                            $text = '<'.$tag.'>'.$text.'</'.$tag.'>';
                        }
                    }
                    if (! empty($s['link']['url'])) {
                        $url = $s['link']['url'];
                        if (! is_string($url) || ! preg_match('#^https?://#i', $url)) {
                            throw new RuntimeException('Unsupported document hyperlink.');
                        }
                        $text = '<a href="'.self::escape($url).'">'.$text.'</a>';
                    }
                    $html .= $text;
                } elseif (isset($e['inlineObjectElement']['inlineObjectId'])) {
                    $object = $tab['inlineObjects'][$e['inlineObjectElement']['inlineObjectId']]['inlineObjectProperties']['embeddedObject'] ?? [];
                    $uri = $object['imageProperties']['contentUri'] ?? null;
                    if (! is_string($uri) || count($images) >= 11) {
                        if ($editorial) continue;
                        throw new RuntimeException('Inline image unavailable or image count exceeds 11.');
                    }
                    $key = 'image-'.(count($images) + 1);
                    $images[$key] = $uri;
                    $alt = trim((string) ($object['description'] ?? ''));
                    if ($alt === '') {
                        $alt = trim((string) ($object['title'] ?? ''));
                    }
                    if ($alt === '' && !$editorial) {
                        $alt = 'Illustration for '.preg_replace('/^\d+\.\s*/u', '', $heading);
                    }
                    $alt = mb_substr($alt, 0, 180);
                    $html .= '<img src="BLOG_MEDIA_'.$key.'_END" alt="'.self::escape($alt).'">';
                } else {
                    throw new RuntimeException('Unsupported article element; import stopped to avoid losing content.');
                }
            }
            if ($html === '') {
                if ($list !== null) {
                    $parts[] = '</'.$list.'>';
                    $list = null;
                }

                continue;
            }
            if (isset($p['bullet'])) {
                $b = $p['bullet'];
                if ((int) ($b['nestingLevel'] ?? 0) !== 0) {
                    throw new RuntimeException('Nested lists are not supported in V1.');
                }
                $level = $tab['lists'][$b['listId']]['listProperties']['nestingLevels'][0] ?? [];
                $kind = ! empty($level['glyphType']) && $level['glyphType'] !== 'GLYPH_TYPE_UNSPECIFIED' ? 'ol' : 'ul';
                if ($list !== $kind) {
                    if ($list !== null) {
                        $parts[] = '</'.$list.'>';
                    }
                    $parts[] = '<'.$kind.'>';
                    $list = $kind;
                }
                $parts[] = '<li>'.$html.'</li>';

                continue;
            }
            if ($list !== null) {
                $parts[] = '</'.$list.'>';
                $list = null;
            }
            $tag = preg_match('/^HEADING_([1-6])$/', $style, $h) ? 'h'.max(2, (int) $h[1]) : 'p';
            $parts[] = '<'.$tag.'>'.$html.'</'.$tag.'>';
        }
        if ($list !== null) {
            $parts[] = '</'.$list.'>';
        }
        foreach (['seo_title', 'slug', 'tags'] as $required) {
            if (! $editorial && empty($metadata[$required])) {
                throw new RuntimeException('Missing document header: '.$required);
            }
        }
        $slug = $metadata['slug'] ?? '';
        $html = implode("\n", $parts);
        if ((! $editorial && (! $title || ! preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $slug) || strlen($slug) > 180)) || (!$editorial && $html === '') || strlen($html) > 524288) {
            throw new RuntimeException('Invalid title, slug or article length.');
        }
        $tags = array_values(array_unique(array_filter(array_map('trim', explode(',', $metadata['tags'] ?? '')))));
        if (! $editorial && (!$tags || count($tags) > 50)) {
            throw new RuntimeException('Invalid tag count.');
        }

        return ['title' => $title ?? '', 'candidate_title' => $candidate, 'slug' => $slug, 'category' => $metadata['category'] ?? '', 'tags' => array_slice($tags, 0, 50), 'seo' => array_intersect_key($metadata, array_flip(['seo_title', 'meta_description', 'focus_keyword'])), 'html' => $html, 'images' => $images];
    }
}
