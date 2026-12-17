<?php

namespace Tests\Feature\Marketing;

use App\Modules\Marketing\Application\Blog\BlogPublishingTime;
use App\Modules\Marketing\Infrastructure\AndyCore\AndyCoreBlogGateway;
use App\Modules\Marketing\Infrastructure\WordPress\NativeBlogGateway;
use DateTimeImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

final class NativeBlogGatewayTest extends TestCase
{
    private const Png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jf2kAAAAASUVORK5CYII=';

    private array $posts = [];

    private array $media = [];

    private array $seo = [];

    private bool $failSeo = false;

    private bool $failUpload = false;

    private int $apiActor = 17;

    private array $deniedCaps = [];

    private bool $isAdmin = false;

    private string $providerHost = 'wp.test';

    private ?string $mediaHost = null;

    private bool $wrongCategory = false;

    private bool $failCancel = false;

    private ?array $tagRows = null;

    private string $tagCreateMode = 'success';

    private bool $tagSearchFailed = false;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'blog_publishing.driver' => 'native',
            'blog_publishing.native_url' => 'https://wp.test',
            'blog_publishing.native_username' => 'synthetic-editor',
            'blog_publishing.native_application_password' => 'synthetic-only',
            'blog_publishing.author_id' => 7,
            'cache.default' => 'array',
        ]);
        Storage::fake('local');
        Http::preventStrayRequests();
        Http::fake(fn (Request $r) => $this->respond($r));
    }

    public function test_calendar_reads_all_authors_and_uses_la_day_for_future_and_recent_public_posts(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(function (Request $r) {
            self::assertSame('GET', $r->method());
            if (str_ends_with(parse_url($r->url(), PHP_URL_PATH), '/users/me')) {
                return $this->respond($r);
            }
            self::assertSame('edit', $r['context']);
            self::assertArrayNotHasKey('author', $r->data());
            $isFuture = $r['status'] === 'future';
            $rows = $isFuture
                ? [['id' => 88, 'status' => 'future', 'date_gmt' => '2026-12-18T05:00:00'], ['id' => 89, 'status' => 'future', 'date_gmt' => '2026-12-18T17:00:00']]
                : [['id' => 77, 'status' => 'publish', 'date_gmt' => '2026-12-17T16:00:00']];
            return Http::response($rows, 200, ['X-WP-Total' => (string) count($rows), 'X-WP-TotalPages' => '1']);
        });
        self::assertSame(['2026-12-17', '2026-12-18'], app(NativeBlogGateway::class)
            ->occupiedCalendarDays(new DateTimeImmutable('2026-12-17T20:00:00Z')));
        Http::assertSentCount(3);
    }

    public function test_calendar_examines_second_page_and_never_accepts_nonmonotonic_ids(): void
    {
        $bad = false;
        $gateway = app(NativeBlogGateway::class);
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(function (Request $r) use (&$bad) {
            if (str_ends_with(parse_url($r->url(), PHP_URL_PATH), '/users/me')) {
                return $this->respond($r);
            }
            if ($r['status'] !== 'future') {
                return Http::response([], 200, ['X-WP-Total' => '0', 'X-WP-TotalPages' => '0']);
            }
            $rows = (int) $r['page'] === 1
                ? array_map(fn ($id) => ['id' => $id, 'status' => 'future', 'date_gmt' => '2026-12-19T02:00:00'], range(2, 101))
                : [['id' => $bad ? 1 : 102, 'status' => 'future', 'date_gmt' => '2026-12-20T02:00:00']];
            return Http::response($rows, 200, ['X-WP-Total' => '101', 'X-WP-TotalPages' => '2']);
        });
        $now = new DateTimeImmutable('2026-12-17T20:00:00Z');
        self::assertSame(['2026-12-18', '2026-12-19'], $gateway->occupiedCalendarDays($now));
        $bad = true;
        $this->expectExceptionMessage('BLOG_CALENDAR_UNAVAILABLE');
        $gateway->occupiedCalendarDays($now);
    }

    public function test_calendar_fails_closed_when_provider_returns_partial_list(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(fn (Request $r) => str_ends_with(parse_url($r->url(), PHP_URL_PATH), '/users/me')
            ? $this->respond($r)
            : Http::response([], 200, ['X-WP-Total' => '1', 'X-WP-TotalPages' => '1']));
        $this->expectExceptionMessage('BLOG_CALENDAR_UNAVAILABLE');
        app(NativeBlogGateway::class)->occupiedCalendarDays(new DateTimeImmutable('2026-12-17T20:00:00Z'));
    }

    public function test_fresh_calendar_conflict_blocks_any_remote_mutation(): void
    {
        $gateway = app(NativeBlogGateway::class);
        $input = $this->input($gateway);
        $input['daily_calendar'] = true;
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(function (Request $r) use ($input) {
            parse_str(parse_url($r->url(), PHP_URL_QUERY) ?? '', $query);
            if (($query['status'] ?? null) === 'future' && str_ends_with(parse_url($r->url(), PHP_URL_PATH), '/wp/v2/posts')) {
                return Http::response([['id' => 719, 'status' => 'future', 'date_gmt' => substr($input['scheduled_at'], 0, 19)]],
                    200, ['X-WP-Total' => '1', 'X-WP-TotalPages' => '1']);
            }
            if (($query['status'] ?? null) === 'publish' && str_ends_with(parse_url($r->url(), PHP_URL_PATH), '/wp/v2/posts')) {
                return Http::response([], 200, ['X-WP-Total' => '0', 'X-WP-TotalPages' => '0']);
            }
            return $this->respond($r);
        });
        $this->expectExceptionMessage('BLOG_CALENDAR_CONFLICT');
        try {
            $gateway->publish($input, 'native-calendar-conflict-synthetic');
        } finally {
            Http::assertNotSent(fn (Request $r) => $r->method() === 'POST');
        }
    }

    public function test_conflict_after_creating_draft_never_promotes_it_or_replays(): void
    {
        $gateway = app(NativeBlogGateway::class);
        $input = $this->input($gateway);
        $input['daily_calendar'] = true;
        $futureReads = 0;
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(function (Request $r) use ($input, &$futureReads) {
            parse_str(parse_url($r->url(), PHP_URL_QUERY) ?? '', $query);
            if (str_ends_with(parse_url($r->url(), PHP_URL_PATH), '/wp/v2/posts') && isset($query['status'])) {
                if ($query['status'] === 'future' && ++$futureReads > 1) {
                    return Http::response([['id' => 719, 'status' => 'future', 'date_gmt' => substr($input['scheduled_at'], 0, 19)]],
                        200, ['X-WP-Total' => '1', 'X-WP-TotalPages' => '1']);
                }
                if (in_array($query['status'], ['future', 'publish'], true)) {
                    return Http::response([], 200, ['X-WP-Total' => '0', 'X-WP-TotalPages' => '0']);
                }
            }
            return $this->respond($r);
        });
        for ($i = 0; $i < 2; $i++) {
            try {
                $gateway->publish($input, 'late-conflict');
                self::fail('Expected a conflict');
            } catch (RuntimeException $e) {
                self::assertSame('BLOG_PROVIDER_UNKNOWN', $e->getMessage());
            }
        }
        self::assertSame(2, $futureReads);
        self::assertSame('draft', $this->posts[91]['status']);
        Http::assertNotSent(fn (Request $r) => $r->method() === 'POST' && ($r->data()['status'] ?? null) === 'future');
        self::assertCount(1, Http::recorded(fn (Request $r) => $r->method() === 'POST' && ($r->data()['status'] ?? null) === 'draft'));
    }

    public function test_category_selection_reads_all_pages_and_rejects_unknown_ids(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(function (Request $request) {
            $page = (int) ($request->data()['page'] ?? 1);
            return Http::response($page === 1
                ? [['id' => 120, 'name' => 'Tips', 'slug' => 'tips', 'parent' => 0]]
                : [['id' => 954, 'name' => 'Positions', 'slug' => 'positions', 'parent' => 0]], 200, ['X-WP-TotalPages' => '2']);
        });
        $gateway = app(NativeBlogGateway::class);
        self::assertSame([120, 954], array_column($gateway->categories(), 'id'));
        self::assertSame([954, 120], $gateway->validateCategoryIds([954, 120]));
        $this->expectExceptionMessage('BLOG_CATEGORY_UNKNOWN');
        $gateway->validateCategoryIds([120, 999]);
    }

    public function test_category_selection_fails_closed_on_incomplete_pagination(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(fn () => Http::response([], 200));
        $this->expectExceptionMessage('BLOG_PROVIDER_UNKNOWN');
        app(NativeBlogGateway::class)->categories();
    }

    private function respond(Request $r)
    {
        self::assertSame($this->providerHost, parse_url($r->url(), PHP_URL_HOST));
        self::assertSame('Mozilla/5.0 BYL-ERP-Blog/1.0', $r->header('User-Agent')[0]);
        self::assertSame('Basic '.base64_encode('synthetic-editor:synthetic-only'), $r->header('Authorization')[0]);
        $path = str_replace('/wp-json', '', parse_url($r->url(), PHP_URL_PATH));
        parse_str(parse_url($r->url(), PHP_URL_QUERY) ?? '', $query);
        $data = $r->data();
        if (preg_match('#^/wc/v3/products/(\d+)$#', $path, $match)) {
            return (int) $match[1] === 123
                ? Http::response(['id' => 123, 'status' => 'publish'])
                : Http::response(['code' => 'woocommerce_rest_product_invalid_id'], 404);
        }
        if ($path === '/wp/v2/users/me') {
            $caps = array_fill_keys(['edit_posts', 'edit_others_posts', 'read_private_posts', 'publish_posts', 'upload_files', 'rank_math_onpage_general'], true);
            foreach ($this->deniedCaps as $cap) {
                unset($caps[$cap]);
            }
            $caps['manage_options'] = $this->isAdmin;

            return Http::response(['id' => $this->apiActor, 'capabilities' => $caps]);
        }
        if ($path === '/rankmath/v1/updateMeta' && $r->method() === 'OPTIONS') {
            return Http::response(['methods' => ['POST']]);
        }
        if ($path === '/wp-abilities/v1/abilities/rank-math/get-post-seo-meta') {
            return Http::response(['name' => 'rank-math/get-post-seo-meta']);
        }
        if ($path === '/wp-abilities/v1/abilities/rank-math/get-post-seo-meta/run') {
            $id = (int) $query['input']['post_id'];
            $seo = $this->seo[$id] ?? [];

            return Http::response(['post_id' => $id, 'title' => $this->failSeo ? 'Wrong SEO' : ($seo['rank_math_title'] ?? ''), 'description' => $seo['rank_math_description'] ?? '', 'focus_keyword' => $seo['rank_math_focus_keyword'] ?? '']);
        }
        if ($path === '/rankmath/v1/updateMeta') {
            $this->seo[$data['objectID']] = $data['meta'];

            return Http::response(['slug' => true, 'schemas' => []]);
        }
        if ($path === '/wp/v2/categories/120') {
            return Http::response(['id' => 120, 'name' => 'SEX TIPS &amp; ADVICE', 'slug' => $this->wrongCategory ? 'wrong-category' : 'sex-tips-advice']);
        }
        if ($path === '/wp/v2/categories/954') {
            return Http::response(['id' => 954, 'name' => 'SEX POSITIONS', 'slug' => 'sex-positions']);
        }
        if ($path === '/wp/v2/categories' && ! isset($query['search'])) return Http::response([['id' => 120, 'name' => 'Tips', 'slug' => 'tips', 'parent' => 0], ['id' => 954, 'name' => 'Positions', 'slug' => 'positions', 'parent' => 0]], 200, ['X-WP-TotalPages' => '1']);
        if ($path === '/wp/v2/categories' && $this->providerHost === 'www.beyourlover.com') {
            return Http::response([], 200, ['X-WP-TotalPages' => '0']);
        }
        if ($this->tagRows !== null && $path === '/wp/v2/tags') {
            if ($r->method() === 'OPTIONS') {
                return Http::response(['methods' => ['GET', 'POST']]);
            }
            if ($r->method() === 'POST') {
                $id = 900 + count($this->tagRows);
                $this->tagRows[$id] = ['id' => $id, 'name' => $this->tagCreateMode === 'wrong' ? 'Other term' : $data['name'], 'taxonomy' => 'post_tag'];
                if ($this->tagCreateMode === 'uncertain') {
                    return Http::response(['code' => 'unavailable'], 503);
                }
                if ($this->tagCreateMode === 'race') {
                    return Http::response(['code' => 'term_exists', 'data' => ['status' => 400, 'term_id' => $id]], 400);
                }

                return Http::response($this->tagRows[$id], 201);
            }
            if ($this->tagSearchFailed) {
                return Http::response(['code' => 'unavailable'], 503);
            }
            $rows = array_values(array_filter($this->tagRows, fn ($row) => stripos($row['name'], $query['search']) !== false));

            return Http::response($rows, 200, ['X-WP-TotalPages' => $rows ? '1' : '0']);
        }
        if ($this->tagRows !== null && preg_match('#^/wp/v2/tags/(\\d+)$#', $path, $match)) {
            return Http::response($this->tagRows[(int) $match[1]]);
        }
        if ($path === '/wp/v2/categories' || $path === '/wp/v2/tags') {
            return Http::response([['id' => $path === '/wp/v2/categories' ? 120 : 720, 'name' => $query['search']]], 200, ['X-WP-TotalPages' => '1']);
        }
        if ($path === '/wp/v2/media' && $r->method() === 'POST') {
            if ($this->failUpload) {
                return Http::response(['code' => 'provider_unknown'], 503);
            }
            $id = 400 + count($this->media);
            self::assertStringContainsString('filename=', $r->header('Content-Disposition')[0]);
            $this->media[$id] = ['id' => $id, 'source_url' => 'https://'.($this->mediaHost ?? $this->providerHost).'/uploads/'.$id.'.png'];

            return Http::response($this->media[$id], 201);
        }
        if (preg_match('#^/wp/v2/media/(\d+)$#', $path, $m)) {
            $id = (int) $m[1];
            if ($r->method() === 'POST') {
                $this->media[$id] = [...$this->media[$id], 'alt_text' => $data['alt_text'], 'title' => ['raw' => $data['title']]];
            }

            return Http::response($this->media[$id]);
        }
        if ($path === '/wp/v2/posts' && $r->method() === 'GET') {
            $rows = array_values(array_filter($this->posts, fn ($row) => isset($query['slug']) ? $row['slug'] === $query['slug'] : str_contains($row['title']['raw'], $query['search'])));

            return Http::response($rows, 200, ['X-WP-TotalPages' => $rows ? '1' : '0']);
        }
        if ($path === '/wp/v2/posts' && $r->method() === 'POST') {
            $id = 91;
            $this->posts[$id] = [...$data, 'id' => $id, 'title' => ['raw' => $data['title']], 'content' => ['raw' => $data['content']], 'link' => 'https://'.$this->providerHost.'/blog/'.$data['slug'].'/', 'modified_gmt' => '2026-12-11T00:00:00'];

            return Http::response($this->posts[$id], 201);
        }
        if (preg_match('#^/wp/v2/posts/(\d+)$#', $path, $m)) {
            $id = (int) $m[1];
            if ($r->method() === 'POST') {
                $this->posts[$id] = [...$this->posts[$id], ...$data];
                if ($this->failCancel && ($data['status'] ?? '') === 'draft') {
                    return Http::response(['code' => 'uncertain_cancel'], 503);
                }
            }

            return Http::response($this->posts[$id]);
        }
        self::fail('Unexpected synthetic native provider path: '.$path);
    }

    private function input(NativeBlogGateway $gateway): array
    {
        $preview = $gateway->preview('Synthetic native title', 'synthetic-native-title');
        self::assertTrue($preview['seo_ready']);
        self::assertSame([], $preview['matches']);

        return ['job_key' => (string) Str::uuid(), 'action' => 'new', 'title' => 'Synthetic native title',
            'slug' => 'synthetic-native-title', 'review_hash' => $preview['review_hash'],
            'scheduled_at' => BlogPublishingTime::nextSlot(new DateTimeImmutable('now + 5 minutes')),
            'html' => '<p>Body</p><img src="BLOG_MEDIA_image-1_END" alt="Synthetic inline">',
            'media' => ['cover' => self::Png, 'image-1' => self::Png],
            'seo' => ['seo_title' => 'Search title', 'meta_description' => 'Search description', 'focus_keyword' => 'Search keyword'],
            'category' => 'Tips', 'tags' => ['tag'], 'author_id' => (int) config('blog_publishing.author_id'), 'overwrite_post_id' => 0];
    }

    public function test_explicit_multiple_categories_override_missing_or_mismatched_document_category(): void
    {
        foreach (['Unrelated category', ''] as $category) {
            $this->posts = [];
            $gateway = app(NativeBlogGateway::class);
            $input = $this->input($gateway);
            if ($category === '') unset($input['category']);
            else $input['category'] = $category;
            $input['category_ids'] = [120, 954];
            $gateway->publish($input, 'explicit-'.$input['job_key']);
            self::assertSame([120, 954], $this->posts[91]['categories']);
        }
    }

    public function test_native_draft_media_seo_readback_schedule_and_idempotent_receipt(): void
    {
        $gateway = app(NativeBlogGateway::class);
        self::assertTrue(app(AndyCoreBlogGateway::class)->configured());
        $input = $this->input($gateway);
        $result = $gateway->publish($input, 'synthetic-attempt');
        self::assertSame(91, $result['post_id']);
        self::assertSame('future', $this->posts[91]['status']);
        self::assertSame(7, $this->posts[91]['author']);
        self::assertNotSame($this->apiActor, $this->posts[91]['author']);
        self::assertStringContainsString('https://wp.test/uploads/401.png', $this->posts[91]['content']['raw']);
        self::assertSame('Synthetic inline', $this->media[401]['alt_text']);
        self::assertSame('Search keyword', $this->seo[91]['rank_math_focus_keyword']);
        self::assertSame('future', $gateway->status($input['job_key'], 91)['status']);
        $count = count(Http::recorded());
        self::assertSame($result, $gateway->publish($input, 'synthetic-attempt'));
        self::assertCount($count, Http::recorded());
        $dup = $gateway->preview($input['title'], $input['slug']);
        self::assertCount(1, $dup['matches']);
        self::assertTrue($dup['matches'][0]['title_match']);
        self::assertTrue($dup['matches'][0]['slug_match']);
    }

    public function test_existing_tags_reused_missing_tags_created_once_and_source_seo_preserved(): void
    {
        $this->tagRows = [720 => ['id' => 720, 'name' => 'Existing &amp; verified', 'taxonomy' => 'post_tag']];
        $gateway = app(NativeBlogGateway::class);
        $input = $this->input($gateway);
        $input['tags'] = ['Existing & verified', 'New tag', 'new TAG', 'New tag'];
        $input['seo'] = ['seo_title' => 'Exact source title'];
        $gateway->publish($input, 'new-tags');
        self::assertSame([720, 901], $this->posts[91]['tags']);
        self::assertSame(['rank_math_title' => 'Exact source title'], $this->seo[91]);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/wp/v2/tags') && $r->data() === ['name' => 'New tag']);
        self::assertCount(1, Http::recorded(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/wp/v2/tags')));
        $receipt = json_decode(Storage::disk('local')->get('blog-publications/'.$input['job_key'].'/native-receipt.json'), true);
        self::assertSame([720, 901], $receipt['tag_ids']);
    }

    public function test_concurrent_term_exists_receipt_reuses_verified_tag_without_retry(): void
    {
        $this->tagRows = [];
        $this->tagCreateMode = 'race';
        $gateway = app(NativeBlogGateway::class);
        $input = $this->input($gateway);
        $gateway->publish($input, 'tag-race');
        self::assertSame([900], $this->posts[91]['tags']);
        self::assertCount(1, Http::recorded(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/wp/v2/tags')));
    }

    public function test_ambiguous_existing_tags_never_trigger_creation(): void
    {
        $this->tagRows = [720 => ['id' => 720, 'name' => 'Tag'], 721 => ['id' => 721, 'name' => 'tag']];
        $gateway = app(NativeBlogGateway::class);
        $input = $this->input($gateway);
        $this->expectExceptionMessage('BLOG_TAG_UNKNOWN');
        try {
            $gateway->publish($input, 'ambiguous-tag');
        } finally {
            Http::assertNotSent(fn (Request $r) => $r->method() === 'POST');
        }
    }

    public function test_failed_tag_search_is_not_treated_as_absence(): void
    {
        $this->tagRows = [];
        $this->tagSearchFailed = true;
        $gateway = app(NativeBlogGateway::class);
        $input = $this->input($gateway);
        $this->expectExceptionMessage('BLOG_PROVIDER_UNKNOWN');
        try {
            $gateway->publish($input, 'tag-read-failed');
        } finally {
            Http::assertNotSent(fn (Request $r) => $r->method() === 'POST');
        }
    }

    public function test_uncertain_tag_create_is_never_replayed_and_does_not_create_article(): void
    {
        $this->tagRows = [];
        $this->tagCreateMode = 'uncertain';
        $gateway = app(NativeBlogGateway::class);
        $input = $this->input($gateway);
        try {
            $gateway->publish($input, 'uncertain-tag');
            self::fail('Expected uncertain creation');
        } catch (RuntimeException $e) {
            self::assertSame('BLOG_PROVIDER_UNKNOWN', $e->getMessage());
        }
        self::assertSame([], $this->posts);
        self::assertSame([], $this->media);
        $count = count(Http::recorded());
        $this->expectExceptionMessage('BLOG_PROVIDER_UNKNOWN');
        try {
            $gateway->publish($input, 'uncertain-tag');
        } finally {
            self::assertCount($count, Http::recorded());
        }
    }

    public function test_created_tag_identity_mismatch_blocks_article_and_media(): void
    {
        $this->tagRows = [];
        $this->tagCreateMode = 'wrong';
        $gateway = app(NativeBlogGateway::class);
        $input = $this->input($gateway);
        $this->expectExceptionMessage('BLOG_PROVIDER_UNKNOWN');
        try {
            $gateway->publish($input, 'wrong-tag');
        } finally {
            self::assertSame([], $this->posts);
            self::assertSame([], $this->media);
        }
    }

    public function test_www_cdn_media_and_verified_entity_encoded_category_publish(): void
    {
        $this->providerHost = 'www.beyourlover.com';
        $this->mediaHost = 'img.beyourlover.com';
        config(['blog_publishing.native_url' => 'https://'.$this->providerHost]);
        $gateway = app(NativeBlogGateway::class);
        $input = $this->input($gateway);
        $input['category'] = 'tips & advices';
        self::assertSame(91, $gateway->publish($input, 'www-compat')['post_id']);
        self::assertSame([120], $this->posts[91]['categories']);
        self::assertStringContainsString('https://img.beyourlover.com/uploads/401.png', $this->posts[91]['content']['raw']);
        self::assertSame('future', $gateway->status($input['job_key'], 91)['status']);
        Http::assertNotSent(fn (Request $r) => parse_url($r->url(), PHP_URL_HOST) === 'img.beyourlover.com');
    }

    public function test_www_multiple_verified_categories_are_resolved_and_deduplicated(): void
    {
        $this->providerHost = 'www.beyourlover.com';
        config(['blog_publishing.native_url' => 'https://'.$this->providerHost]);
        $gateway = app(NativeBlogGateway::class);
        $input = $this->input($gateway);
        $input['category'] = 'tips & advices, positions, SEX POSITIONS';
        self::assertSame(91, $gateway->publish($input, 'www-multi-category')['post_id']);
        self::assertSame([120, 954], $this->posts[91]['categories']);
    }

    public function test_unknown_second_category_blocks_all_writes(): void
    {
        $this->providerHost = 'www.beyourlover.com';
        config(['blog_publishing.native_url' => 'https://'.$this->providerHost]);
        $gateway = app(NativeBlogGateway::class);
        $input = $this->input($gateway);
        $input['category'] = 'tips & advices, unknown';
        $this->expectExceptionMessage('BLOG_CATEGORY_UNKNOWN');
        try {
            $gateway->publish($input, 'unknown-second-category');
        } finally {
            Http::assertNotSent(fn (Request $r) => $r->method() === 'POST');
        }
    }

    public function test_empty_category_component_blocks_all_writes(): void
    {
        $gateway = app(NativeBlogGateway::class);
        $input = $this->input($gateway);
        $input['category'] = 'Tips, ';
        $this->expectExceptionMessage('BLOG_CATEGORY_UNKNOWN');
        try {
            $gateway->publish($input, 'empty-category');
        } finally {
            Http::assertNotSent(fn (Request $r) => $r->method() === 'POST');
        }
    }

    public function test_www_category_identity_drift_blocks_before_any_write(): void
    {
        $this->providerHost = 'www.beyourlover.com';
        $this->wrongCategory = true;
        config(['blog_publishing.native_url' => 'https://'.$this->providerHost]);
        $gateway = app(NativeBlogGateway::class);
        $input = $this->input($gateway);
        $input['category'] = 'tips & advices';
        $this->expectExceptionMessage('BLOG_CATEGORY_UNKNOWN');
        try {
            $gateway->publish($input, 'wrong-category');
        } finally {
            Http::assertNotSent(fn (Request $r) => $r->method() === 'POST');
        }
    }

    public function test_media_cdn_exception_is_exact_and_never_applies_to_posts_or_other_sites(): void
    {
        $gateway = app(NativeBlogGateway::class);
        $url = 'https://img.beyourlover.com/2026/12/11031327/synthetic.png';
        self::assertFalse($gateway->safeMediaUrl($url));
        config(['blog_publishing.native_url' => 'https://www.beyourlover.com']);
        self::assertTrue($gateway->safeMediaUrl($url));
        self::assertFalse($gateway->safePostUrl($url));
        foreach ([
            'https://img.beyourlover.com.evil.test/a.png',
            'http://img.beyourlover.com/a.png',
            'https://img.beyourlover.com:443/a.png',
            'https://user@img.beyourlover.com/a.png',
            'https://img.beyourlover.com/a.png?token=synthetic',
            'https://img.beyourlover.com/a.png#part',
            'https://img.beyourlover.com/a.php',
            'https://img.beyourlover.com/%2e%2e/a.png',
        ] as $bad) {
            self::assertFalse($gateway->safeMediaUrl($bad), $bad);
        }
    }

    public function test_native_cancellation_retains_draft_and_blocks_publication_replay(): void
    {
        $gateway = app(NativeBlogGateway::class);
        $input = $this->input($gateway);
        $gateway->publish($input, 'cancel-test');
        $date = gmdate('Y-m-d H:i:s', strtotime($input['scheduled_at']));
        $before = $this->posts[91]['content'];
        $result = $gateway->cancelScheduled($input['job_key'], 91, $date);
        self::assertSame('draft', $result['status']);
        self::assertSame(91, $result['post_id']);
        self::assertSame($before, $this->posts[91]['content']);
        self::assertSame('draft', $this->posts[91]['status']);
        $count = count(Http::recorded());
        $this->expectExceptionMessage('BLOG_PROVIDER_UNKNOWN');
        try {
            $gateway->publish($input, 'cancel-test');
        } finally {
            self::assertCount($count, Http::recorded());
        }
    }

    public function test_native_cancel_never_changes_a_published_post(): void
    {
        $gateway = app(NativeBlogGateway::class);
        $input = $this->input($gateway);
        $gateway->publish($input, 'already-published');
        $this->posts[91]['status'] = 'publish';
        $before = count(Http::recorded(fn (Request $r) => $r->method() === 'POST'));
        $this->expectExceptionMessage('BLOG_CANCEL_REVIEW');
        try {
            $gateway->cancelScheduled($input['job_key'], 91, gmdate('Y-m-d H:i:s', strtotime($input['scheduled_at'])));
        } finally {
            self::assertSame('publish', $this->posts[91]['status']);
            self::assertCount($before, Http::recorded(fn (Request $r) => $r->method() === 'POST'));
        }
    }

    public function test_uncertain_cancellation_never_sends_second_write(): void
    {
        $gateway = app(NativeBlogGateway::class);
        $input = $this->input($gateway);
        $gateway->publish($input, 'cancel-uncertain');
        $date = gmdate('Y-m-d H:i:s', strtotime($input['scheduled_at']));
        $this->failCancel = true;
        try {
            $gateway->cancelScheduled($input['job_key'], 91, $date);
            self::fail('Expected uncertain response');
        } catch (RuntimeException $e) {
            self::assertSame('BLOG_CANCEL_UNKNOWN', $e->getMessage());
        }
        $count = count(Http::recorded(fn (Request $r) => $r->method() === 'POST'));
        $this->expectExceptionMessage('BLOG_PROVIDER_UNKNOWN');
        try {
            $gateway->cancelScheduled($input['job_key'], 91, $date);
        } finally {
            self::assertCount($count, Http::recorded(fn (Request $r) => $r->method() === 'POST'));
        }
    }

    public function test_failed_seo_readback_stays_draft_and_never_replays(): void
    {
        $gateway = app(NativeBlogGateway::class);
        $input = $this->input($gateway);
        $this->failSeo = true;
        try {
            $gateway->publish($input, 'synthetic-attempt');
            self::fail('Expected unresolved SEO write');
        } catch (RuntimeException $e) {
            self::assertSame('BLOG_PROVIDER_UNKNOWN', $e->getMessage());
        }
        self::assertSame('draft', $this->posts[91]['status']);
        $count = count(Http::recorded());
        try {
            $gateway->publish($input, 'synthetic-attempt');
            self::fail('Uncertain write must not be replayed');
        } catch (RuntimeException $e) {
            self::assertSame('BLOG_PROVIDER_UNKNOWN', $e->getMessage());
        }
        self::assertCount($count, Http::recorded());
        $this->expectExceptionMessage('BLOG_PROVIDER_UNKNOWN');
        $gateway->status($input['job_key'], 91);
    }

    public function test_same_account_can_still_publish_when_author_matches(): void
    {
        config(['blog_publishing.author_id' => 17]);
        $gateway = app(NativeBlogGateway::class);
        $input = $this->input($gateway);
        self::assertSame(91, $gateway->publish($input, 'same-author')['post_id']);
        self::assertSame(17, $this->posts[91]['author']);
    }

    public function test_cross_author_requires_existing_edit_others_permission(): void
    {
        $this->deniedCaps = ['edit_others_posts'];
        $this->expectExceptionMessage('BLOG_AUTHOR_INVALID');
        try {
            app(NativeBlogGateway::class)->preview('Title', 'title');
        } finally {
            Http::assertSentCount(1);
        }
    }

    public function test_administrator_credentials_remain_disallowed(): void
    {
        $this->isAdmin = true;
        $this->expectExceptionMessage('BLOG_AUTHOR_INVALID');
        try {
            app(NativeBlogGateway::class)->preview('Title', 'title');
        } finally {
            Http::assertSentCount(1);
        }
    }

    public function test_unconfigured_or_invalid_actor_cannot_preview(): void
    {
        $this->apiActor = 0;
        $this->expectExceptionMessage('BLOG_AUTHOR_INVALID');
        app(NativeBlogGateway::class)->preview('Title', 'title');
    }

    public function test_payload_cannot_override_configured_author(): void
    {
        $gateway = app(NativeBlogGateway::class);
        $input = $this->input($gateway);
        $input['author_id'] = 999;
        $this->expectExceptionMessage('BLOG_INVALID');
        try {
            $gateway->publish($input, 'wrong-author');
        } finally {
            Http::assertNotSent(fn (Request $r) => $r->method() === 'POST');
        }
    }

    public function test_author_change_is_not_reported_as_verified_publication(): void
    {
        $gateway = app(NativeBlogGateway::class);
        $input = $this->input($gateway);
        $gateway->publish($input, 'author-change');
        $this->posts[91]['author'] = 999;
        $this->expectExceptionMessage('BLOG_PROVIDER_UNKNOWN');
        $gateway->status($input['job_key'], 91);
    }

    public function test_native_overwrite_is_blocked_before_provider_calls(): void
    {
        $gateway = app(NativeBlogGateway::class);
        $this->expectExceptionMessage('BLOG_NATIVE_OVERWRITE_REVIEW');
        try {
            $gateway->publish(['action' => 'overwrite'], 'synthetic-attempt');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_native_shortcode_is_normalized_and_product_verified_before_writes(): void
    {
        $gateway = app(NativeBlogGateway::class);
        $input = $this->input($gateway);
        $input['html'] .= '<p>[product_card id=&quot;123&quot;]</p>';
        self::assertSame(91, $gateway->publish($input, 'product-card-valid')['post_id']);
        self::assertStringContainsString('<!-- wp:shortcode -->'."\n".'[product_card id="123"]', $this->posts[91]['content']['raw']);
        Http::assertSent(fn (Request $r) => $r->method() === 'GET' && str_contains($r->url(), '/wc/v3/products/123'));
        $calls = Http::recorded()->map(fn ($pair) => [$pair[0]->method(), $pair[0]->url()])->all();
        $check = array_search(true, array_map(fn ($call) => str_contains($call[1], '/wc/v3/products/123'), $calls), true);
        $write = array_search(true, array_map(fn ($call) => $call[0] === 'POST', $calls), true);
        self::assertLessThan($write, $check);
    }

    public function test_missing_product_card_stops_before_any_wordpress_write(): void
    {
        $gateway = app(NativeBlogGateway::class);
        $input = $this->input($gateway);
        $input['html'] .= '<p>[product_card id=&quot;999&quot;]</p>';
        try {
            $gateway->publish($input, 'product-card-invalid');
            self::fail('Invalid product accepted');
        } catch (RuntimeException $e) {
            self::assertSame('BLOG_PRODUCT_UNKNOWN', $e->getMessage());
        }
        Http::assertNotSent(fn (Request $r) => $r->method() === 'POST');
        self::assertSame([], $this->posts);
        self::assertSame([], $this->media);
    }
}
