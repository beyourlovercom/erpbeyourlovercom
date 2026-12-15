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
