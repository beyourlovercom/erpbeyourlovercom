<?php

namespace Tests\Unit\Marketing;

use App\Modules\Marketing\Application\Blog\BlogEditorialBody;
use App\Modules\Marketing\Application\Blog\GutenbergArticleSerializer;
use PHPUnit\Framework\TestCase;

final class BlogEditorialBodyTest extends TestCase
{
    private function article(): array
    {
        return ['html'=>'<h2>Section &amp; Tips</h2><p>Private writer note</p><p><strong>Keep</strong><img src="BLOG_MEDIA_image-1_END" alt=""><em>More</em></p><ul><li>One</li><li>Two</li></ul><p><img src="BLOG_MEDIA_image-2_END" alt="Original"></p><p><a href="https://youtu.be/dQw4w9WgXcQ">https://youtu.be/dQw4w9WgXcQ</a></p>',
            'media'=>['cover'=>'cover','image-1'=>'one','image-2'=>'two']];
    }

    public function test_revision_scoped_operations_preserve_order_and_create_a_native_linked_image(): void
    {
        $article=$this->article();
        $rows=BlogEditorialBody::describe($article);
        $images=array_values(array_filter($rows,fn ($b)=>$b['kind']==='image'));
        self::assertSame('Section & Tips',$images[0]['alt']);
        self::assertSame('Original',$images[1]['alt']);
        $edit=BlogEditorialBody::apply($article,['excluded'=>[2,$images[1]['id']],'images'=>['image-1'=>['alt'=>'Product & fit','link'=>'https://example.com/products/item?a=1&b=2'],'image-2'=>['link'=>'https://example.org/never']]]);
        self::assertSame(['cover','image-1'],array_keys($edit['media']));
        self::assertStringNotContainsString('Private writer note',$edit['html']);
        self::assertStringContainsString('<strong>Keep</strong>',$edit['html']);
        self::assertStringContainsString('<em>More</em>',$edit['html']);
        $post=(new GutenbergArticleSerializer)->serialize(str_replace('BLOG_MEDIA_image-1_END','https://example.com/image.png',$edit['html']),['https://example.com/image.png'=>321]);
        self::assertStringContainsString('"linkDestination":"custom"',$post);
        self::assertStringContainsString('href="https://example.com/products/item?a=1&amp;b=2"',$post);
        self::assertStringContainsString('alt="Product &amp; fit"',$post);
        self::assertStringContainsString('wp:list',$post);
        self::assertStringContainsString('wp-block-embed-youtube',$post);
        self::assertStringContainsString('<p>&nbsp;</p>',$post);
        self::assertStringContainsString('Private writer note',$article['html']);
    }

    public function test_invalid_link_is_omitted_and_explicit_empty_alt_is_preserved(): void
    {
        $edited=BlogEditorialBody::apply($this->article(),['images'=>['image-1'=>['alt'=>'','link'=>'ftp://example.org/asset'],'image-999'=>['alt'=>'unknown']],'html'=>'not accepted']);
        self::assertStringContainsString('<img src="BLOG_MEDIA_image-1_END" alt="">',$edited['html']);
        self::assertStringNotContainsString('ftp:',$edited['html']);
        self::assertStringNotContainsString('unknown',$edited['html']);
        self::assertStringNotContainsString('not accepted',$edited['html']);
    }

    public function test_preview_never_reuses_imported_active_markup_or_external_image(): void
    {
        $rows=BlogEditorialBody::describe(['html'=>'<p><strong>Safe</strong><a href="https://example.com">Link text</a><script>alert(1)</script><img src="https://example.com/a.png"></p>']);
        self::assertSame('<p><strong>Safe</strong>Link text</p>',$rows[0]['preview_html']);
    }
}
