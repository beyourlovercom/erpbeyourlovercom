<?php

namespace Tests\Unit\Marketing;

use App\Modules\Marketing\Application\Blog\BlogPublishingTime;
use App\Modules\Marketing\Application\Blog\GoogleDocsArticleParser;
use App\Modules\Marketing\Infrastructure\GoogleDocs\GoogleDocsExportImages;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class BlogPublishingRulesTest extends TestCase
{
    public function test_schedule_is_strictly_future_and_handles_dst(): void
    {
        self::assertSame('2026-12-12T02:00:00Z', BlogPublishingTime::nextSlot(new DateTimeImmutable('2026-12-11T12:00:00Z')));
        self::assertSame('2026-12-13T02:00:00Z', BlogPublishingTime::nextSlot(new DateTimeImmutable('2026-12-12T02:00:00Z')));
        self::assertSame('2026-07-12T01:00:00Z', BlogPublishingTime::nextSlot(new DateTimeImmutable('2026-07-11T12:00:00Z')));
    }

    public function test_daily_slots_skip_occupied_local_days_and_do_not_backfill_a_quiet_week(): void
    {
        $now = new DateTimeImmutable('2026-03-07T18:00:00Z');
        $first = BlogPublishingTime::nextAvailable($now, ['2026-02-28']);
        self::assertSame('2026-03-08T02:00:00Z', $first);
        self::assertSame('2026-03-09T01:00:00Z', BlogPublishingTime::nextAvailable($now, [BlogPublishingTime::localDay($first)]));
        self::assertSame('2026-03-10T01:00:00Z', BlogPublishingTime::nextAvailable(
            new DateTimeImmutable('2026-03-09T00:59:00Z'), ['2026-03-01']));
    }

    public function test_parses_metadata_links_and_inline_image(): void
    {
        $p = static fn ($text, $type = 'NORMAL_TEXT') => ['paragraph' => ['paragraphStyle' => ['namedStyleType' => $type], 'elements' => [['textRun' => ['content' => $text]]]]];
        $body = [$p("SEO Title: Search title\n"), $p("Slug: sample-post\n"), $p("Category: Tips\n"), $p("Tags: one, two, one\n"), $p("Meta Description: Description\n"), $p("Article title\n", 'HEADING_1'), ['paragraph' => ['elements' => [['textRun' => ['content' => 'Link', 'textStyle' => ['link' => ['url' => 'https://example.test/']]]], ['inlineObjectElement' => ['inlineObjectId' => 'i1']]]]]];
        $tab = ['body' => ['content' => $body], 'inlineObjects' => ['i1' => ['inlineObjectProperties' => ['embeddedObject' => ['imageProperties' => ['contentUri' => 'https://docs.google.com/image-test']]]]]];
        $a = (new GoogleDocsArticleParser)->parse(['tabs' => [['tabProperties' => ['tabId' => 't.0'], 'documentTab' => $tab]]], 't.0');
        self::assertSame('Article title', $a['title']);
        self::assertSame('sample-post', $a['slug']);
        self::assertSame(['one', 'two'], $a['tags']);
        self::assertSame(['seo_title' => 'Search title', 'meta_description' => 'Description'], $a['seo']);
        self::assertStringContainsString('<a href="https://example.test/">Link</a>', $a['html']);
        self::assertStringContainsString('BLOG_MEDIA_image-1_END', $a['html']);
        self::assertCount(1, $a['images']);
        self::assertStringContainsString('alt="Illustration for Article title"', $a['html']);
    }

    public function test_zip_mapping_uses_html_order_and_rejects_changed_article(): void
    {
        $zip = new \ZipArchive;
        $path = tempnam(sys_get_temp_dir(), 'synthetic-blog-order-');
        try {
            self::assertTrue($zip->open($path, \ZipArchive::OVERWRITE));
            $zip->addFromString('article.html', '<html><body><h1>Article</h1><p>Before</p><img src="images/image4.png"><p>Between</p><img src="images/image1.png"><p>After</p></body></html>');
            $zip->addFromString('images/image1.png', 'second image bytes');
            $zip->addFromString('images/image4.png', 'first image bytes');
            $zip->close();
            $bytes = file_get_contents($path);
        } finally {
            unlink($path);
        }
        $article = ['title' => 'Article', 'html' => '<p>Before</p><img src="BLOG_MEDIA_image-1_END"><p>Between</p><img src="BLOG_MEDIA_image-2_END"><p>After</p>',
            'images' => ['image-1' => 'placeholder', 'image-2' => 'placeholder']];
        $reader = new GoogleDocsExportImages;
        self::assertSame(['image-1' => 'first image bytes', 'image-2' => 'second image bytes'], $reader->extract($bytes, $article));
        $article['html'] = str_replace('Between', 'Changed', $article['html']);
        $this->expectExceptionMessage('Google Docs export does not match article text and image positions.');
        $reader->extract($bytes, $article);
    }

    public function test_rejects_non_google_source(): void
    {
        $this->expectException(\RuntimeException::class);
        GoogleDocsArticleParser::source('https://docs.google.com.example.test/document/d/abcdefghijk/edit');
    }
}
