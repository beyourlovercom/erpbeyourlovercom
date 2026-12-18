<?php

namespace App\Modules\Marketing\Application\Blog;

use DOMDocument;
use DOMElement;
use DOMNode;
use RuntimeException;

/** Convert the bounded Google Docs HTML contract, not arbitrary website HTML. */
final class GutenbergArticleSerializer
{
    private function invalid(): never
    {
        throw new RuntimeException('BLOG_CONTENT_INVALID');
    }

    private function block(string $name, string $html, array $attributes = []): string
    {
        $json = $attributes ? ' '.json_encode($attributes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) : '';

        return '<!-- wp:'.$name.$json." -->\n".$html."\n<!-- /wp:".$name.' -->';
    }

    private function inner(DOMNode $node): string
    {
        $html = '';
        foreach ($node->childNodes as $child) {
            $html .= $node->ownerDocument->saveHTML($child);
        }

        return $html;
    }

    private function validate(DOMNode $node): void
    {
        if ($node->nodeType === XML_TEXT_NODE) {
            return;
        }
        if (! $node instanceof DOMElement) {
            $this->invalid();
        }
        $allowed = match ($node->tagName) {
            'a' => ['href'],
            'img' => ['src', 'alt'],
            'p', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'br', 'strong', 'em', 'u', 's' => [],
            default => $this->invalid(),
        };
        foreach ($node->attributes as $attr) {
            if (! in_array($attr->name, $allowed, true)) {
                $this->invalid();
            }
        }
        if ($node->tagName === 'a' && ! preg_match('#^https?://#i', $node->getAttribute('href'))) {
            $this->invalid();
        }
        if ($node->tagName === 'img' && ! preg_match('/^BLOG_MEDIA_image-[1-9][0-9]?_END$/D', $node->getAttribute('src'))
            && ! preg_match('#^https://#i', $node->getAttribute('src'))) {
            $this->invalid();
        }
        foreach ($node->childNodes as $child) {
            $this->validate($child);
        }
    }

    private function image(DOMElement $node, array $mediaIds, ?string $link = null): string
    {
        $src = $node->getAttribute('src');
        $id = $mediaIds[$src] ?? null;
        $attrs = $id ? ['id' => $id, 'sizeSlug' => 'full', 'linkDestination' => 'none'] : ['sizeSlug' => 'full', 'linkDestination' => 'none'];
        if ($link !== null) $attrs['linkDestination'] = 'custom';
        $escape = fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $img = '<img src="'.$escape($src).'" alt="'.$escape($node->getAttribute('alt')).'"'.($id ? ' class="wp-image-'.$id.'"' : '').'/>';

        if ($link !== null) $img = '<a href="'.$escape($link).'">'.$img.'</a>';
        return $this->block('image', '<figure class="wp-block-image size-full">'.$img.'</figure>', $attrs);
    }

    private function standaloneVideoUrl(DOMElement $paragraph): ?string
    {
        $node = $paragraph;
        while (true) {
            $children = [];
            foreach ($node->childNodes as $child) {
                if (($child->nodeType === XML_TEXT_NODE && preg_match('/^[\s\p{Z}]*$/uD', $child->textContent))
                    || ($child instanceof DOMElement && $child->tagName === 'br')) {
                    continue;
                }
                $children[] = $child;
            }
            if (count($children) !== 1) {
                return null;
            }
            $content = $children[0];
            if ($content instanceof DOMElement && in_array($content->tagName, ['strong', 'em', 'u', 's'], true)) {
                $node = $content;

                continue;
            }
            if ($content instanceof DOMElement && $content->tagName === 'a') {
                if ($content->getElementsByTagName('img')->length !== 0) {
                    return null;
                }
                $candidate = $content->getAttribute('href');
            } elseif ($content->nodeType === XML_TEXT_NODE) {
                $candidate = preg_replace('/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', $content->textContent) ?? '';
            } else {
                return null;
            }

            return $this->canonicalYouTubeUrl($candidate);
        }
    }

    private function canonicalYouTubeUrl(string $input): ?string
    {
        if (strlen($input) > 2048 || preg_match('/[\s\p{Cc}]/u', $input) !== 0) {
            return null;
        }
        $url = parse_url($input);
        if (! is_array($url) || ! in_array(strtolower($url['scheme'] ?? ''), ['http', 'https'], true)
            || isset($url['user']) || isset($url['pass']) || isset($url['port'])) {
            return null;
        }

        $host = strtolower($url['host'] ?? '');
        $path = $url['path'] ?? '';
        $query = [];
        parse_str($url['query'] ?? '', $query);
        if ($host === 'youtu.be' && preg_match('~^/([A-Za-z0-9_-]{11})/?$~D', $path, $match)) {
            $videoId = $match[1];
        } elseif (in_array($host, ['youtube.com','www.youtube.com','m.youtube.com'], true)) {
            $videoId = match (true) {
                $path === '/watch' => $query['v'] ?? null,
                preg_match('~^/(?:shorts|live|embed)/([A-Za-z0-9_-]{11})/?$~D', $path, $match) === 1 => $match[1],
                default => null,
            };
        } else {
            return null;
        }

        if (! is_string($videoId) || ! preg_match('/^[A-Za-z0-9_-]{11}$/D', $videoId)) {
            return null;
        }
        $canonical = 'https://www.youtube.com/watch?v='.$videoId;
        $start = $query['t'] ?? $query['start'] ?? null;
        if (is_string($start) && preg_match('/^(?:[1-9][0-9]{0,4}|(?=[0-9])(?:[0-9]{1,2}h)?(?:[0-9]{1,3}m)?(?:[0-9]{1,5}s)?)$/D', $start)) {
            $canonical .= '&t='.$start;
        }

        return $canonical;
    }

    private function youtubeEmbed(string $url): string
    {
        $escape = htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return $this->block('embed', '<figure class="wp-block-embed is-type-video is-provider-youtube wp-block-embed-youtube"><div class="wp-block-embed__wrapper">'."\n".$escape."\n".'</div></figure>',
            ['url'=>$url,'type'=>'video','providerNameSlug'=>'youtube','responsive'=>true]);
    }

    public function serialize(string $html, array $mediaIds = []): string
    {
        $dom = new DOMDocument;
        if (! @$dom->loadHTML('<?xml encoding="UTF-8"><html><body>'.$html.'</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            $this->invalid();
        }
        $body = $dom->getElementsByTagName('body')->item(0);
        if (! $body) {
            $this->invalid();
        }
        $blocks = [];
        foreach ($body->childNodes as $node) {
            if ($node->nodeType === XML_TEXT_NODE && trim($node->textContent) === '') {
                continue;
            }
            $this->validate($node);
            if (! $node instanceof DOMElement) {
                $this->invalid();
            }
            $text = trim($node->textContent);
            if (stripos($text, '[product_card') !== false) {
                if ($node->tagName !== 'p' || $node->getElementsByTagName('img')->length || $node->getElementsByTagName('a')->length
                    || ! preg_match('/^\\[product_card\\s+id\\s*=\\s*(?:"([1-9][0-9]{0,9})"|\'([1-9][0-9]{0,9})\'|“([1-9][0-9]{0,9})”|([1-9][0-9]{0,9}))\\s*\\]$/uD', $text, $match)) {
                    $this->invalid();
                }
                $id = implode('', array_slice($match, 1));
                $blocks[] = $this->block('shortcode', '[product_card id="'.$id.'"]');

                continue;
            }
            if ($node->tagName === 'img') {
                $blocks[] = $this->image($node, $mediaIds);

                continue;
            }
            if ($node->tagName === 'a' && $node->childNodes->length === 1 && $node->firstChild instanceof DOMElement && $node->firstChild->tagName === 'img') {
                $link = $node->getAttribute('href');
                $parts = parse_url($link);
                if (!is_array($parts) || !filter_var($link, FILTER_VALIDATE_URL) || isset($parts['user']) || isset($parts['pass'])) $this->invalid();
                $blocks[] = $this->image($node->firstChild, $mediaIds, $link);

                continue;
            }
            if ($node->tagName === 'p') {
                if (($video = $this->standaloneVideoUrl($node)) !== null) {
                    $blocks[] = $this->youtubeEmbed($video);
                    $blocks[] = $this->block('paragraph', '<p>&nbsp;</p>');

                    continue;
                }
                $inline = '';
                foreach ($node->childNodes as $child) {
                    if ($child instanceof DOMElement && $child->tagName === 'img') {
                        if (trim(strip_tags($inline)) !== '' || str_contains($inline, '<br')) {
                            $blocks[] = $this->block('paragraph', '<p>'.$inline.'</p>');
                        }
                        $inline = '';
                        $blocks[] = $this->image($child, $mediaIds);
                    } else {
                        if ($child instanceof DOMElement && $child->getElementsByTagName('img')->length) {
                            $this->invalid();
                        }
                        $inline .= $dom->saveHTML($child);
                    }
                }
                if (trim(strip_tags($inline)) !== '' || str_contains($inline, '<br')) {
                    $blocks[] = $this->block('paragraph', '<p>'.$inline.'</p>');
                }

                continue;
            }
            if (preg_match('/^h([2-6])$/D', $node->tagName, $heading)) {
                $level = (int) $heading[1];
                $blocks[] = $this->block('heading', '<h'.$level.' class="wp-block-heading">'.$this->inner($node).'</h'.$level.'>', $level === 2 ? [] : ['level' => $level]);

                continue;
            }
            if (in_array($node->tagName, ['ul', 'ol'], true)) {
                $items = [];
                foreach ($node->childNodes as $item) {
                    if ($item->nodeType === XML_TEXT_NODE && trim($item->textContent) === '') {
                        continue;
                    }
                    if (! $item instanceof DOMElement || $item->tagName !== 'li' || $item->getElementsByTagName('img')->length || $item->getElementsByTagName('ul')->length || $item->getElementsByTagName('ol')->length) {
                        $this->invalid();
                    }
                    $items[] = $this->block('list-item', '<li>'.$this->inner($item).'</li>');
                }
                $tag = $node->tagName;
                $blocks[] = $this->block('list', '<'.$tag.' class="wp-block-list">'.implode("\n\n", $items).'</'.$tag.'>', $tag === 'ol' ? ['ordered' => true] : []);

                continue;
            }
            $this->invalid();
        }
        if (! $blocks) {
            $this->invalid();
        }

        return implode("\n\n", $blocks);
    }
}
