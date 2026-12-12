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

    private function respond(Request $r)
    {
        self::assertSame('wp.test', parse_url($r->url(), PHP_URL_HOST));
        self::assertSame('Mozilla/5.0 BYL-ERP-Blog/1.0', $r->header('User-Agent')[0]);
        self::assertSame('Basic '.base64_encode('synthetic-editor:synthetic-only'), $r->header('Authorization')[0]);
        $path = str_replace('/wp-json', '', parse_url($r->url(), PHP_URL_PATH));
        parse_str(parse_url($r->url(), PHP_URL_QUERY) ?? '', $query);
        $data = $r->data();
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
        if ($path === '/wp/v2/categories' || $path === '/wp/v2/tags') {
            return Http::response([['id' => $path === '/wp/v2/categories' ? 120 : 720, 'name' => $query['search']]], 200, ['X-WP-TotalPages' => '1']);
        }
        if ($path === '/wp/v2/media' && $r->method() === 'POST') {
            if ($this->failUpload) {
                return Http::response(['code' => 'provider_unknown'], 503);
            }
            $id = 400 + count($this->media);
            self::assertStringContainsString('filename=', $r->header('Content-Disposition')[0]);
            $this->media[$id] = ['id' => $id, 'source_url' => 'https://wp.test/uploads/'.$id.'.png'];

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
            $this->posts[$id] = [...$data, 'id' => $id, 'title' => ['raw' => $data['title']], 'content' => ['raw' => $data['content']], 'link' => 'https://wp.test/blog/'.$data['slug'].'/', 'modified_gmt' => '2026-12-11T00:00:00'];

            return Http::response($this->posts[$id], 201);
        }
        if (preg_match('#^/wp/v2/posts/(\d+)$#', $path, $m)) {
            $id = (int) $m[1];
            if ($r->method() === 'POST') {
                $this->posts[$id] = [...$this->posts[$id], ...$data];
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
}
