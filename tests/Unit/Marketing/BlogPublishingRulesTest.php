<?php

namespace Tests\Unit\Marketing;

use App\Modules\Marketing\Application\Blog\BlogPublishingTime;
use App\Modules\Marketing\Application\Blog\GoogleDocsArticleParser;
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
    }

    public function test_rejects_non_google_source(): void
    {
        $this->expectException(\RuntimeException::class);
        GoogleDocsArticleParser::source('https://docs.google.com.example.test/document/d/abcdefghijk/edit');
    }
}
