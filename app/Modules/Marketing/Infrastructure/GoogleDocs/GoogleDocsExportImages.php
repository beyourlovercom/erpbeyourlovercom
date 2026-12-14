<?php

namespace App\Modules\Marketing\Infrastructure\GoogleDocs;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use RuntimeException;
use ZipArchive;

/** Read Google HTML ZIP in memory; preserve the authoritative Docs body and image order. */
final class GoogleDocsExportImages
{
    private const MaxZip = 10485760;

    private const MaxImage = 3145728;

    private const MaxTotal = 12582912;

    public function extract(string $bytes, array $article): array
    {
        if (strlen($bytes) > self::MaxZip || ! class_exists(ZipArchive::class)) {
            throw new RuntimeException('Google Docs export ZIP unavailable or too large.');
        }
        $path = tempnam(sys_get_temp_dir(), 'erp-blog-zip-');
        if ($path === false) {
            throw new RuntimeException('Google Docs export staging unavailable.');
        }
        $zip = new ZipArchive;
        $opened = false;
        try {
            chmod($path, 0600);
            if (file_put_contents($path, $bytes) !== strlen($bytes) || $zip->open($path, ZipArchive::RDONLY) !== true) {
                throw new RuntimeException('Invalid Google Docs export ZIP.');
            }
            $opened = true;
            if ($zip->numFiles > 64) {
                throw new RuntimeException('Google Docs export has too many entries.');
            }
            $html = null;
            $entries = [];
            $total = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $name = $stat['name'] ?? '';
                if ($name === 'images/') {
                    continue;
                }
                $isHtml = preg_match('#^[^/\\\\]+\.html$#iD', $name) === 1;
                $isImage = preg_match('#^images/[A-Za-z0-9._-]+\.(?:png|jpe?g|webp)$#iD', $name) === 1;
                if ((! $isHtml && ! $isImage) || isset($entries[$name]) || str_contains($name, '..')) {
                    throw new RuntimeException('Unsupported Google Docs export entry.');
                }
                $size = $stat['size'] ?? -1;
                $limit = $isHtml ? 1048576 : self::MaxImage;
                $total += $size;
                if ($size < 1 || $size > $limit || $total > self::MaxTotal + 1048576) {
                    throw new RuntimeException('Google Docs export entry exceeds limits.');
                }
                $entries[$name] = $i;
                if ($isHtml) {
                    if ($html !== null) {
                        throw new RuntimeException('Multiple HTML documents in Google Docs export.');
                    }
                    $html = $zip->getFromIndex($i, $limit + 1);
                    if (! is_string($html) || strlen($html) !== $size) {
                        throw new RuntimeException('Google Docs export HTML could not be read.');
                    }
                }
            }
            if ($html === null) {
                throw new RuntimeException('Google Docs export HTML is missing.');
            }
            [$expected, $keys] = $this->trace($article['html']);
            [$actual, $paths] = $this->trace($html, $article['title']);
            if ($expected !== $actual || count($keys) !== count($paths)
                || $keys !== array_map(fn ($k) => 'BLOG_MEDIA_'.$k.'_END', array_keys($article['images']))) {
                throw new RuntimeException('Google Docs export does not match article text and image positions.');
            }
            $result = [];
            foreach ($paths as $i => $name) {
                if (! preg_match('#^images/[A-Za-z0-9._-]+\.(?:png|jpe?g|webp)$#iD', $name) || ! isset($entries[$name])) {
                    throw new RuntimeException('Unresolved Google Docs export image.');
                }
                $image = $zip->getFromIndex($entries[$name], self::MaxImage + 1);
                $stat = $zip->statIndex($entries[$name]);
                if (! is_string($image) || strlen($image) !== $stat['size'] || strlen($image) > self::MaxImage) {
                    throw new RuntimeException('Google Docs export image could not be read.');
                }
                $result[array_keys($article['images'])[$i]] = $image;
            }

            return $result;
        } finally {
            if ($opened) {
                $zip->close();
            }
            @unlink($path);
        }
    }

    private function trace(string $html, ?string $title = null): array
    {
        $dom = new DOMDocument;
        if (! @$dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            throw new RuntimeException('Invalid Google Docs export HTML.');
        }
        $body = $dom->getElementsByTagName('body')->item(0);
        if (! $body instanceof DOMElement) {
            throw new RuntimeException('Missing article body.');
        }
        $segments = [''];
        $images = [];
        $start = $body->firstChild;
        if ($title !== null) {
            $found = [];
            foreach ((new DOMXPath($dom))->query('/html/body/h1') as $heading) {
                if ($this->normalize($heading->textContent) === $this->normalize($title)) {
                    $found[] = $heading;
                }
            }
            if (count($found) !== 1) {
                throw new RuntimeException('Google Docs export article title is ambiguous.');
            }
            $start = $found[0]->nextSibling;
        }
        for ($node = $start; $node !== null; $node = $node->nextSibling) {
            $this->walk($node, $segments, $images);
        }

        return [array_map(fn ($s) => $this->normalize($s), $segments), $images];
    }

    private function walk(DOMNode $node, array &$segments, array &$images): void
    {
        if ($node->nodeType === XML_TEXT_NODE || $node->nodeType === XML_CDATA_SECTION_NODE) {
            $segments[count($segments) - 1] .= $node->nodeValue;

            return;
        }
        if ($node instanceof DOMElement) {
            if (in_array(strtolower($node->tagName), ['script', 'style'], true)) {
                return;
            }
            if (strtolower($node->tagName) === 'img') {
                $images[] = $node->getAttribute('src');
                $segments[] = '';

                return;
            }
        }
        foreach ($node->childNodes as $child) {
            $this->walk($child, $segments, $images);
        }
    }

    private function normalize(string $value): string
    {
        return preg_replace('/[\s\p{Z}]+/u', '', $value) ?? $value;
    }
}
