<?php

namespace Tests\Unit\Marketing;

use App\Modules\Marketing\Application\Blog\GutenbergArticleSerializer;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class GutenbergArticleSerializerTest extends TestCase
{
    public function test_product_shortcode_decoding_is_scoped_and_preserves_original_id(): void
    {
        $html = '<p>Text &amp; &lt;script&gt; &quot;quoted&quot; <a href="https://example.test/?x=1&amp;y=2">link</a></p><p>[product_card id=&quot;25447&quot;]</p><p><strong>[product_card id=“9127”]</strong></p>';
        $result = (new GutenbergArticleSerializer)->serialize($html);
        self::assertStringContainsString('<!-- wp:shortcode -->'."\n".'[product_card id="25447"]', $result);
        self::assertStringContainsString('[product_card id="9127"]', $result);
        self::assertStringContainsString('&lt;script&gt;', $result);
        self::assertStringContainsString('https://example.test/?x=1&amp;y=2', $result);
        self::assertStringNotContainsString('<script>', $result);
    }

    public function test_headings_lists_and_inline_images_become_native_blocks(): void
    {
        $html = '<h3>Heading</h3><p>Before <img src="https://example.test/image.png" alt="Photo">After</p><ol><li>One</li><li><em>Two</em></li></ol>';
        $result = (new GutenbergArticleSerializer)->serialize($html, ['https://example.test/image.png' => 42]);
        self::assertStringContainsString('<!-- wp:heading {"level":3} -->', $result);
        self::assertStringContainsString('<!-- wp:image {"id":42,"sizeSlug":"full","linkDestination":"none"} -->', $result);
        self::assertStringContainsString('alt="Photo" class="wp-image-42"', $result);
        self::assertStringContainsString('<p>Before </p>', $result);
        self::assertStringContainsString('<p>After</p>', $result);
        self::assertStringContainsString('<!-- wp:list {"ordered":true} -->', $result);
        self::assertSame(2, substr_count($result, '<!-- wp:list-item -->'));
        self::assertStringContainsString('<em>Two</em>', $result);
    }

    public function test_standalone_youtube_links_become_editable_embed_with_one_blank_line(): void
    {
        $src = '<p><a href="https://www.youtube.com/watch?v=abc123DEF45&amp;pp=tracking">https://www.youtube.com/watch?v=abc123DEF45&amp;pp=tracking</a></p>'
            .'<p><strong><a href="https://youtu.be/abc123DEF45?t=1m30s&amp;si=x">Watch the clip</a></strong></p><p>&nbsp;</p>'
            .'<p>https://m.youtube.com/shorts/abc123DEF45</p><h2>Continue here</h2>';
        $result = (new GutenbergArticleSerializer)->serialize($src);
        self::assertSame(3, substr_count($result, '<!-- wp:embed '));
        self::assertSame(3, substr_count($result, "<!-- /wp:embed -->\n\n<!-- wp:paragraph -->\n<p>&nbsp;</p>\n<!-- /wp:paragraph -->"));
        self::assertStringContainsString('"type":"video","providerNameSlug":"youtube","responsive":true', $result);
        self::assertStringContainsString('https://www.youtube.com/watch?v=abc123DEF45&amp;t=1m30s', $result);
        self::assertStringContainsString('<h2 class="wp-block-heading">Continue here</h2>', $result);
        self::assertStringNotContainsString('pp=tracking', $result);
        self::assertStringNotContainsString('<iframe', $result);
    }

    public function test_inline_and_non_video_links_are_not_rewritten(): void
    {
        $items = [
            '<p>Read <a href="https://www.youtube.com/watch?v=abc123DEF45">this example</a> first.</p>',
            '<p><a href="https://youtube.com.example.test/watch?v=abc123DEF45">Other site</a></p>',
            '<p><a href="https://www.youtube.com@notyoutube.test/watch?v=abc123DEF45">Wrong host</a></p>',
            '<p>https://www.youtube.com/playlist?list=abc123DEF45</p>',
            '<p>https://www.youtube.com/watch?v[]=abc123DEF45</p>',
            '<p><a href="https://www.youtube.com/watch?v=abc123DEF45"><img src="https://example.test/p.png"></a></p>',
        ];
        $last = array_pop($items);
        $result = (new GutenbergArticleSerializer)->serialize(implode('', $items));
        self::assertStringNotContainsString('wp:embed', $result);
        self::assertSame(5, substr_count($result, '<!-- wp:paragraph -->'));
        $this->expectExceptionMessage('BLOG_CONTENT_INVALID');
        (new GutenbergArticleSerializer)->serialize($last);
    }

    public function test_unsupported_product_shortcode_fails_closed(): void
    {
        $this->expectExceptionMessage('BLOG_CONTENT_INVALID');
        (new GutenbergArticleSerializer)->serialize('<p>[product_card id=&quot;0&quot;]</p>');
    }

    public function test_arbitrary_html_does_not_pass_content_gate(): void
    {
        $this->expectException(RuntimeException::class);
        (new GutenbergArticleSerializer)->serialize('<p><a href="javascript:alert(1)">unsafe</a></p>');
    }
}
