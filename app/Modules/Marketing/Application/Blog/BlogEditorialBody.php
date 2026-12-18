<?php

namespace App\Modules\Marketing\Application\Blog;

use DOMDocument;
use DOMElement;
use DOMNode;

/** Editorial changes are bounded edits of a verified import, never browser-provided HTML. */
final class BlogEditorialBody
{
    private static function imageKey(DOMElement $node): ?string
    {
        if ($node->tagName === 'a' && $node->childNodes->length === 1 && $node->firstChild instanceof DOMElement) $node = $node->firstChild;
        return $node->tagName === 'img' && preg_match('/^BLOG_MEDIA_(image-[1-9][0-9]?)_END$/D', $node->getAttribute('src'), $m) ? $m[1] : null;
    }

    private static function rows(string $html): array
    {
        if ($html === '') return [];
        $dom = new DOMDocument;
        if (!@$dom->loadHTML('<?xml encoding="UTF-8"><html><body>'.$html.'</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) return [];
        $body = $dom->getElementsByTagName('body')->item(0);
        if (!$body) return [];
        $rows = [];
        foreach ($body->childNodes as $node) {
            if ($node->nodeType === XML_COMMENT_NODE || ($node->nodeType === XML_TEXT_NODE && trim($node->textContent) === '')) continue;
            if ($node instanceof DOMElement && $node->tagName === 'p' && $node->getElementsByTagName('img')->length) {
                $part = $dom->createElement('p');
                foreach ($node->childNodes as $child) {
                    if ($child instanceof DOMElement && self::imageKey($child)) {
                        if (trim($part->textContent) !== '' || $part->getElementsByTagName('br')->length) $rows[] = $part;
                        $rows[] = $child;
                        $part = $dom->createElement('p');
                    } else $part->appendChild($child->cloneNode(true));
                }
                if (trim($part->textContent) !== '' || $part->getElementsByTagName('br')->length || $part->getElementsByTagName('img')->length) $rows[] = $part;
            } else $rows[] = $node;
        }
        return $rows;
    }

    private static function preview(DOMNode $node): string
    {
        $escape = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        if (!$node instanceof DOMElement) return $node->nodeType === XML_TEXT_NODE ? $escape($node->textContent) : '';
        if (in_array($node->tagName, ['script','style','iframe','object','embed','img'], true)) return '';
        if ($node->tagName === 'br') return '<br>';
        $out = '';
        foreach ($node->childNodes as $child) $out .= self::preview($child);
        return in_array($node->tagName, ['p','h2','h3','h4','h5','h6','ul','ol','li','strong','em','u','s'], true)
            ? '<'.$node->tagName.'>'.$out.'</'.$node->tagName.'>' : $out;
    }

    private static function clean(mixed $value, int $length): string
    {
        return is_string($value) && mb_check_encoding($value, 'UTF-8') && !preg_match('/[\x00-\x1f\x7f]/', $value)
            ? mb_substr(trim($value), 0, $length) : '';
    }

    private static function url(mixed $value): string
    {
        if (!is_string($value) || strlen($value) > 2048 || preg_match('/[\s\x00-\x1f\x7f]/', trim($value))) return '';
        $value = trim($value); $url = parse_url($value);
        return is_array($url) && filter_var($value, FILTER_VALIDATE_URL) && in_array(strtolower($url['scheme'] ?? ''), ['http','https'], true)
            && !isset($url['user']) && !isset($url['pass']) ? $value : '';
    }

    public static function describe(array $article): array
    {
        $heading = '';
        $result = [];
        foreach (self::rows((string)($article['html'] ?? '')) as $i=>$node) {
            $tag = $node instanceof DOMElement ? $node->tagName : 'p';
            $key = $node instanceof DOMElement ? self::imageKey($node) : null;
            $text = trim(preg_replace('/\s+/u', ' ', $node->textContent) ?? '');
            if ($tag === 'h2') $heading = self::clean($text, 180);
            if ($key && !isset($article['media'][$key])) continue;
            $image = $key ? ($tag === 'a' ? $node->firstChild : $node) : null;
            $result[] = ['id'=>$i+1,'kind'=>$key?'image':($tag==='h2'?'h2':(preg_match('/^h[3-6]$/D',$tag)?'heading':(in_array($tag,['ol','ul'],true)?'list':'text'))),
                'text'=>mb_substr($text, 0, 524288), 'preview_html'=>$key?'':self::preview($node), 'section'=>$heading,
                'image'=>$key, 'alt'=>$image ? self::clean($image->getAttribute('alt'),180) ?: $heading : '',
                'link'=>$key&&$tag==='a' ? self::url($node->getAttribute('href')) : ''];
        }
        return $result;
    }

    public static function apply(array $article, mixed $input): array
    {
        if (!is_array($input)) return $article;
        $excluded = [];
        foreach (array_slice(is_array($input['excluded'] ?? null) ? $input['excluded'] : [], 0, 10000) as $id)
            if (is_int($id) || (is_string($id) && ctype_digit($id) && strlen($id)<=6)) $excluded[(int)$id] = true;
        $edits = is_array($input['images'] ?? null) ? $input['images'] : [];
        $heading=''; $used=[]; $parts=[];
        $escape = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        foreach (self::rows((string)($article['html'] ?? '')) as $i=>$node) {
            if ($node instanceof DOMElement && $node->tagName === 'h2') $heading=self::clean($node->textContent,180);
            if (isset($excluded[$i+1])) continue;
            $key = $node instanceof DOMElement ? self::imageKey($node) : null;
            if (!$key) {
                $part=$node->ownerDocument->saveHTML($node);
                $parts[]=$node instanceof DOMElement?$part:'<p>'.$part.'</p>';
                preg_match_all('/BLOG_MEDIA_(image-[1-9][0-9]?)_END/', $part,$mm);
                foreach($mm[1] as $k) $used[$k]=true;
                continue;
            }
            if (!isset($article['media'][$key])) continue;
            $used[$key]=true;
            $image=$node->tagName==='a'?$node->firstChild:$node;
            $change=is_array($edits[$key]??null)?$edits[$key]:[];
            $alt=array_key_exists('alt',$change)?self::clean($change['alt'],180):(self::clean($image->getAttribute('alt'),180)?:$heading);
            $link=array_key_exists('link',$change)?self::url($change['link']):($node->tagName==='a'?self::url($node->getAttribute('href')):'');
            $markup='<img src="BLOG_MEDIA_'.$key.'_END" alt="'.$escape($alt).'">';
            $parts[]=$link===''?$markup:'<a href="'.$escape($link).'">'.$markup.'</a>';
        }
        $article['html']=implode("\n",$parts);
        $article['media']=array_intersect_key($article['media']??[],['cover'=>true]+$used);
        return $article;
    }
}
