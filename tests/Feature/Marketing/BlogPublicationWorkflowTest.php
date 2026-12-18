<?php

namespace Tests\Feature\Marketing;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Modules\Marketing\Application\Blog\BlogPublicationService;
use App\Modules\Marketing\Application\Blog\GoogleDocsArticleParser;
use App\Modules\Marketing\Infrastructure\AndyCore\AndyCoreBlogGateway;
use App\Modules\Marketing\Infrastructure\GoogleDocs\GoogleDocsBlogImporter;
use App\Modules\Marketing\Infrastructure\Models\BlogPublication;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class BlogPublicationWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private const Source = 'https://docs.google.com/document/d/syntheticBlogDoc123/edit?tab=t.0';

    private const Secret = 'synthetic-only-connector-secret';

    private const Png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jf2kAAAAASUVORK5CYII=';

    private const Host = 'wp.test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config([
            'blog_publishing.enabled' => true,
            'blog_publishing.google_client_id' => 'synthetic-client',
            'blog_publishing.google_client_secret' => 'synthetic-client-secret',
            'blog_publishing.google_refresh_token' => 'synthetic-refresh-token',
            'blog_publishing.author_id' => 17,
            'services.andy_core.url' => 'https://'.self::Host,
            'services.andy_core.connection_key' => self::Host,
            'services.andy_core.key_id' => 'synthetic-key',
            'services.andy_core.shared_secret' => self::Secret,
        ]);
        Storage::fake('local');
        Http::preventStrayRequests();
    }

    private function user(array $permissions = ['marketing.view', 'marketing.operate']): User
    {
        $role = Role::create(['key' => uniqid('blog-'), 'label' => 'Blog test']);
        foreach ($permissions as $permission) {
            $role->permissions()->attach(Permission::firstOrCreate(['key' => $permission], ['label' => $permission]));
        }
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);

        return $user;
    }

    private function doc(): array
    {
        $p = static fn ($text, $type = 'NORMAL_TEXT') => ['paragraph' => ['paragraphStyle' => ['namedStyleType' => $type], 'elements' => [['textRun' => ['content' => $text]]]]];

        return ['tabs' => [[
            'tabProperties' => ['tabId' => 't.0'],
            'documentTab' => ['body' => ['content' => [
                $p("SEO Title: Search title\n"), $p("Slug: sample-post\n"), $p("Category: Tips\n"), $p("Tags: one, two\n"), $p("Article title\n", 'HEADING_1'), $p("Body text\n"),
                ['paragraph' => ['elements' => [['inlineObjectElement' => ['inlineObjectId' => 'i1']], ['textRun' => ['content' => "\n"]]]]],
            ]], 'inlineObjects' => ['i1' => ['inlineObjectProperties' => ['embeddedObject' => ['imageProperties' => ['contentUri' => 'https://docs.google.com/synthetic-image']]]]]],
        ]]];
    }

    private function candidate(string $slug = 'sample-post', string $state = 'publish'): array
    {
        return ['post_id' => 90, 'title' => 'Article title', 'slug' => 'sample-post',
            'url' => 'https://'.self::Host.'/blog/sample-post/', 'status' => $state,
            'title_match' => true, 'slug_match' => $slug === 'sample-post', 'revision' => str_repeat('b', 64)];
    }

    private function response(array $data)
    {
        return Http::response(['ok' => true, 'contract_version' => '1', 'connection_key' => self::Host, 'request_id' => 'synthetic-request',
            'data' => ['resource_contract_version' => 'erp-blog-v1', ...$data]]);
    }

    private function fakeProviders(bool $duplicate = true, string $state = 'publish'): void
    {
        $published = [];
        Http::fake(function (Request $r) use ($duplicate, $state, &$published) {
            if ($r->url() === 'https://oauth2.googleapis.com/token') {
                self::assertSame('refresh_token', $r['grant_type']);
                self::assertSame('synthetic-client', $r['client_id']);
                self::assertSame('synthetic-client-secret', $r['client_secret']);
                self::assertSame('synthetic-refresh-token', $r['refresh_token']);

                return Http::response(['access_token' => 'synthetic-token', 'scope' => 'https://www.googleapis.com/auth/documents.readonly https://www.googleapis.com/auth/drive.metadata.readonly']);
            }
            if (str_starts_with($r->url(), 'https://docs.googleapis.com/v1/documents/syntheticBlogDoc123?')) {
                self::assertSame('Bearer synthetic-token', $r->header('Authorization')[0]);
                self::assertStringContainsString('includeTabsContent=true', $r->url());

                return Http::response($this->doc());
            }
            if ($r->url() === 'https://docs.google.com/synthetic-image') {
                self::assertFalse($r->hasHeader('Authorization'));

                return Http::response('', 302, ['Location' => 'https://lh3.googleusercontent.com/synthetic-image']);
            }
            if ($r->url() === 'https://lh3.googleusercontent.com/synthetic-image') {
                self::assertFalse($r->hasHeader('Authorization'));
                self::assertFalse($r->hasHeader('Cookie'));

                return Http::response(base64_decode(self::Png), 200, ['Content-Type' => 'image/png']);
            }
            $path = parse_url($r->url(), PHP_URL_PATH);
            self::assertSame(self::Host, parse_url($r->url(), PHP_URL_HOST));
            $idem = $r->header('X-YBY-Idempotency-Key')[0] ?? '';
            $canonical = implode("\n", ['POST', $path, $r->header('X-YBY-Timestamp')[0], $r->header('X-YBY-Nonce')[0], self::Host, $idem, hash('sha256', $r->body())]);
            self::assertSame(hash_hmac('sha256', $canonical, self::Secret), $r->header('X-YBY-Signature')[0]);
            $data = json_decode($r->body(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(self::Host, $data['target_site']);
            if (str_ends_with($path, '/preview')) {
                $matches = $duplicate ? [$this->candidate($data['slug'], $state)] : [];

                return $this->response(['write_performed' => false, 'matches' => $matches, 'review_hash' => hash('sha256', $data['slug']), 'seo_ready' => true]);
            }
            if (str_ends_with($path, '/publish')) {
                self::assertStringStartsWith('blog:'.$data['job_key'].':', $idem);
                self::assertSame(['seo_title' => 'Search title'], $data['seo']);
                self::assertCount(2, $data['media']);
                self::assertSame('18:00', (new \DateTimeImmutable($data['scheduled_at']))->setTimezone(new \DateTimeZone('America/Los_Angeles'))->format('H:i'));
                $id = $data['action'] === 'overwrite' ? 90 : 91;
                $published[$data['job_key']] = ['post_id' => $id, 'status' => 'future', 'url' => 'https://'.self::Host.'/blog/'.$data['slug'].'/', 'date' => gmdate('Y-m-d H:i:s', strtotime($data['scheduled_at']))];

                return $this->response($published[$data['job_key']]);
            }
            if (str_ends_with($path, '/status')) {
                return $this->response($published[$data['job_key']]);
            }
            self::fail('Unexpected provider request');
        });
    }

    private function submit(User $user): BlogPublication
    {
        return app(BlogPublicationService::class)->submit($user->id, self::Source, base64_decode(self::Png));
    }

    public function test_uploaded_blog_requires_manual_editorial_review_and_is_scoped(): void
    {
        $this->fakeProviders(false);
        $user = $this->user();
        $other = $this->user();
        $this->actingAs($user)->post('/marketing/blog-publishing', [
            'source_url' => self::Source,
            'cover' => \Illuminate\Http\UploadedFile::fake()->createWithContent('cover.png', base64_decode(self::Png)),
        ])->assertRedirect();
        $job = BlogPublication::query()->sole();
        $page = '/marketing/blog-publishing?review='.$job->id;
        $review = '/marketing/blog-publishing/'.$job->id.'/review';
        self::assertSame('editorial_review', $job->status);
        self::assertNull($job->scheduled_at_utc);
        self::assertNull($job->attempt_key);
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/blog/preview') || str_ends_with($r->url(), '/blog/publish'));
        app(BlogPublicationService::class)->drain();
        self::assertSame('editorial_review', $job->refresh()->status);
        $this->get($page)->assertOk()->assertInertia(fn (Assert $a) => $a
            ->where('editorial.title','Article title')->where('editorial.seo_title','Search title')
            ->where('editorial.category_hint','Tips')->where('editorial.has_cover',true)->missing('editorial.media'));
        $this->get($review.'/cover')->assertOk()->assertHeader('Content-Type','image/png');
        $payload = ['revision'=>$job->snapshot_hash,'title'=>'Editorial title','seo_title'=>'Edited SEO',
            'slug'=>'edited-slug','tags'=>['edited', 'second'],'category_hint'=>'Tips'];
        $this->actingAs($other)->get($page)->assertForbidden();
        $this->get($review.'/cover')->assertForbidden();
        $this->post($review,$payload)->assertForbidden();
        $this->actingAs($user)->post('/marketing/blog-publishing/'.$job->id.'/decision',['action'=>'new','slug'=>'other'])->assertRedirect();
        self::assertSame('editorial_review', $job->refresh()->status);
        $this->post($review,[...$payload,'revision'=>str_repeat('b',64)])->assertSessionHasErrors('editorial');
        self::assertSame('editorial_review', $job->refresh()->status);
        $this->post($review,$payload)->assertRedirect('/marketing/blog-publishing');
        $job->refresh();
        self::assertSame('ready',$job->status);
        self::assertSame('Editorial title',$job->title);
        self::assertSame('edited-slug',$job->slug);
        $snap = json_decode(Storage::disk('local')->get('blog-publications/'.$job->job_key.'/snapshot-'.$job->snapshot_hash.'.json'), true);
        self::assertSame('Edited SEO',$snap['seo']['seo_title']);
        self::assertSame(['edited','second'],$snap['tags']);
        $attempt = $job->attempt_key;
        $this->post($review,$payload)->assertSessionHasErrors('editorial');
        self::assertSame($attempt,$job->refresh()->attempt_key);
        self::assertSame(1,BlogPublication::query()->count());
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/blog/publish'));
    }

    public function test_body_review_serves_only_owned_images_and_confirms_only_selected_source_blocks(): void
    {
        $this->fakeProviders(false);
        config(['blog_publishing.driver'=>'native','blog_publishing.native_url'=>'https://'.self::Host,
            'blog_publishing.native_username'=>'testing','blog_publishing.native_application_password'=>'testing']);
        $user=$this->user(); $other=$this->user();
        $this->actingAs($user)->post('/marketing/blog-publishing',['source_url'=>self::Source])->assertRedirect();
        $job=BlogPublication::query()->sole();
        $path='blog-publications/'.$job->job_key.'/snapshot.json';
        $article=json_decode(Storage::disk('local')->get($path),true);
        $article['html']='<h2>Title topic</h2><p>Writer note</p><p><img src="BLOG_MEDIA_image-1_END" alt=""></p><p>Real material.</p>';
        $article['media']['image-1']=self::Png;
        $original=json_encode($article, JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        Storage::disk('local')->put($path,$original);
        $job->update(['snapshot_hash'=>hash('sha256',$original)]);
        $review='/marketing/blog-publishing/'.$job->id.'/review';
        $this->get('/marketing/blog-publishing?review='.$job->id)->assertOk()->assertInertia(fn (Assert $page)=>$page
            ->where('editorial.body_blocks.2.alt','Title topic')->where('editorial.body_blocks.2.image','image-1')->missing('editorial.media'));
        $this->get($review.'/cover?image=image-1')->assertOk()->assertHeader('Content-Type','image/png');
        $this->get($review.'/cover?image=image-2')->assertNotFound();
        $this->actingAs($other)->get($review.'/cover?image=image-1')->assertForbidden();
        $this->actingAs($user)->post($review,['revision'=>$job->snapshot_hash,'body_review'=>['excluded'=>[2],'images'=>['image-1'=>['link'=>'https://example.org/quote','alt'=>'A specific alt']]]])->assertRedirect('/marketing/blog-publishing');
        $job->refresh();
        $snapshot=json_decode(Storage::disk('local')->get('blog-publications/'.$job->job_key.'/snapshot-'.$job->snapshot_hash.'.json'),true);
        self::assertSame($original,Storage::disk('local')->get($path));
        self::assertStringNotContainsString('Writer note',$snapshot['html']);
        self::assertStringContainsString('<a href="https://example.org/quote"><img src="BLOG_MEDIA_image-1_END" alt="A specific alt"></a>',$snapshot['html']);
        self::assertSame('ready',$job->status);
    }

    public function test_existing_native_conflict_can_be_confirmed_without_cover_and_optional_metadata(): void
    {
        $this->fakeProviders(false);
        config(['blog_publishing.driver'=>'native','blog_publishing.native_url'=>'https://'.self::Host,
            'blog_publishing.native_username'=>'testing','blog_publishing.native_application_password'=>'testing']);
        $user=$this->user();
        $this->actingAs($user)->post('/marketing/blog-publishing',['source_url'=>self::Source])->assertRedirect();
        $job=BlogPublication::query()->sole();
        self::assertSame('editorial_review',$job->status);
        self::assertNull($job->attempt_key);
        // Upgrade an already imported, never attempted duplicate review record in place.
        $job->update(['status'=>'needs_review','matches'=>[$this->candidate('sample-post','publish')]]);
        $this->get('/marketing/blog-publishing?review='.$job->id)->assertOk()->assertInertia(fn (Assert $a) => $a
            ->where('editorial.has_cover',false));
        $review='/marketing/blog-publishing/'.$job->id.'/review';
        $input=['revision'=>$job->snapshot_hash,'seo_title'=>["malformed"],'slug'=>'Invalid Slug!','category_ids'=>["bad"],'tags'=>[]];
        $this->post($review,$input)->assertRedirect('/marketing/blog-publishing');
        $job->refresh();
        self::assertSame('ready',$job->status);
        self::assertNotEmpty($job->attempt_key);
        self::assertNotEmpty($job->scheduled_at_utc);
        $attempt=$job->attempt_key;
        $snap=json_decode(Storage::disk('local')->get('blog-publications/'.$job->job_key.'/snapshot-'.$job->snapshot_hash.'.json'),true);
        self::assertTrue($snap['human_final']);
        self::assertSame('',$snap['title']);
        self::assertSame('',$snap['seo']['seo_title']);
        self::assertSame([],$snap['category_ids']);
        self::assertArrayNotHasKey('cover',$snap['media']);
        $this->post($review,$input)->assertSessionHasErrors('editorial');
        self::assertSame($attempt,$job->refresh()->attempt_key);
    }

    public function test_editorial_confirm_with_duplicate_preserves_conflict_guard(): void
    {
        $this->fakeProviders();
        $user = $this->user();
        $service = app(BlogPublicationService::class);
        $job = $service->submit($user->id, self::Source, base64_decode(self::Png), humanReview: true);
        $this->actingAs($user)->post('/marketing/blog-publishing/'.$job->id.'/review', [
            'revision'=>$job->snapshot_hash,'title'=>'Article title','seo_title'=>'Search title',
            'slug'=>'sample-post','tags'=>['one'],'category_hint'=>'Tips'])->assertRedirect('/marketing/blog-publishing');
        self::assertSame('needs_review',$job->refresh()->status);
        self::assertNull($job->scheduled_at_utc);
        $service->drain();
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/blog/publish'));
    }

    public function test_readonly_oauth_and_duplicate_abandon_has_no_wordpress_write(): void
    {
        $this->fakeProviders();
        $user = $this->user();
        $job = $this->submit($user);
        self::assertSame('needs_review', $job->status, $job->error_code ?? '');
        self::assertSame(90, $job->matches[0]['post_id']);
        Storage::disk('local')->assertExists('blog-publications/'.$job->job_key.'/snapshot.json');
        $this->actingAs($user)->post('/marketing/blog-publishing/'.$job->id.'/decision', ['action' => 'abandon', 'review_hash' => $job->review_hash])->assertRedirect();
        app(BlogPublicationService::class)->drain();
        self::assertSame('abandoned', $job->refresh()->status);
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/blog/publish'));
    }

    public function test_duplicate_requires_explicit_new_slug_and_schedules_after_review(): void
    {
        $this->fakeProviders();
        $user = $this->user();
        $job = $this->submit($user);
        self::assertSame('needs_review', $job->status, $job->error_code ?? '');
        $service = app(BlogPublicationService::class);
        $service->resolve($job->id, $user->id, 'new', $job->review_hash, 'sample-post', null);
        self::assertSame('BLOG_SLUG_CONFLICT', $job->refresh()->error_code);
        $service->resolve($job->id, $user->id, 'new', $job->review_hash, 'sample-post-2', null);
        self::assertSame('ready', $job->refresh()->status);
        $service->drain();
        self::assertSame('scheduled', $job->refresh()->status, $job->error_code ?? '');
        self::assertSame(91, $job->wordpress_post_id);
        $service->drain();
        self::assertCount(1, Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/blog/publish')));
    }

    public function test_existing_public_post_remains_unchanged_before_scheduled_overwrite(): void
    {
        $this->fakeProviders();
        $user = $this->user();
        $job = $this->submit($user);
        self::assertSame('needs_review', $job->status, $job->error_code ?? '');
        $service = app(BlogPublicationService::class);
        $service->resolve($job->id, $user->id, 'overwrite', $job->review_hash, null, 90);
        self::assertSame('queued_overwrite', $job->refresh()->status);
        self::assertSame(90, $job->overwrite_post_id);
        $service->drain();
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/blog/publish'));
    }

    private function scheduledNativeFixture(User $user, bool $uncertain = false): BlogPublication
    {
        config([
            'blog_publishing.driver' => 'native',
            'blog_publishing.native_url' => 'https://'.self::Host,
            'blog_publishing.native_username' => 'synthetic-only',
            'blog_publishing.native_application_password' => 'synthetic-only',
            'blog_publishing.enabled' => false,
        ]);
        $due = gmdate('Y-m-d\\TH:i:s\\Z', time() + 86400);
        $job = BlogPublication::create([
            'job_key' => (string) Str::uuid(), 'submitted_by' => $user->id,
            'source_url' => self::Source, 'target_host' => self::Host, 'provider' => 'native',
            'title' => 'Synthetic title', 'slug' => 'sample-post', 'status' => 'scheduled', 'decision' => 'new',
            'review_hash' => str_repeat('b', 64), 'scheduled_at_utc' => $due,
            'wordpress_post_id' => 91, 'wordpress_url' => 'https://'.self::Host.'/blog/sample-post/', 'provider_status' => 'future',
        ]);
        $date = gmdate('Y-m-d H:i:s', strtotime($due));
        Storage::disk('local')->put('blog-publications/'.$job->job_key.'/native-receipt.json', json_encode([
            'stage' => 'verified', 'host' => self::Host, 'post_id' => 91, 'author_id' => 17,
            'slug' => 'sample-post', 'date' => $date,
        ], JSON_THROW_ON_ERROR));
        $state = 'future';
        Http::fake(function (Request $r) use (&$state, $date, $uncertain) {
            $path = parse_url($r->url(), PHP_URL_PATH);
            if ($path === '/wp-json/wp/v2/users/me') {
                return Http::response(['id' => 17, 'capabilities' => array_fill_keys(['edit_posts', 'edit_others_posts', 'read_private_posts', 'publish_posts', 'upload_files', 'rank_math_onpage_general'], true)]);
            }
            self::assertSame('/wp-json/wp/v2/posts/91', $path);
            if ($r->method() === 'POST') {
                self::assertSame(['status' => 'draft'], $r->data());
                $state = 'draft';
                if ($uncertain) {
                    return Http::response(['code' => 'uncertain'], 503);
                }
            }

            return Http::response(['id' => 91, 'status' => $state, 'slug' => 'sample-post', 'author' => 17,
                'link' => 'https://'.self::Host.'/blog/sample-post/', 'date_gmt' => str_replace(' ', 'T', $date)]);
        });

        return $job;
    }

    public function test_scheduled_native_cancel_is_scoped_and_works_when_new_publishing_is_off(): void
    {
        $user = $this->user();
        $job = $this->scheduledNativeFixture($user);
        $url = '/marketing/blog-publishing/'.$job->id.'/decision';
        $payload = ['action' => 'cancel', 'review_hash' => $job->review_hash];
        $this->actingAs($this->user())->post($url, $payload)->assertForbidden();
        Http::assertNothingSent();
        $this->actingAs($user)->post($url, $payload)->assertRedirect()->assertSessionHas('success');
        self::assertSame('cancelled', $job->refresh()->status);
        self::assertSame('draft', $job->provider_status);
        $this->post($url, $payload)->assertRedirect()->assertSessionHas('error', 'BLOG_CANCEL_REVIEW');
        Http::assertSentCount(4);
    }

    public function test_uncertain_native_cancel_is_explicit_and_never_replayed(): void
    {
        $user = $this->user();
        $job = $this->scheduledNativeFixture($user, true);
        $url = '/marketing/blog-publishing/'.$job->id.'/decision';
        $payload = ['action' => 'cancel', 'review_hash' => $job->review_hash];
        $this->actingAs($user)->post($url, $payload)->assertRedirect()->assertSessionHas('error', 'BLOG_CANCEL_UNKNOWN');
        self::assertSame('cancel_unknown', $job->refresh()->status);
        $this->post($url, $payload)->assertRedirect()->assertSessionHas('error', 'BLOG_CANCEL_REVIEW');
        Http::assertSentCount(3);
    }

    public function test_native_category_edit_preserves_schedule_and_historical_link_reconciliation_is_read_only(): void
    {
        $user = $this->user();
        $job = $this->scheduledNativeFixture($user);
        $originalDate = $job->scheduled_at_utc;
        $date = gmdate('Y-m-d\TH:i:s', strtotime($originalDate));
        $categories = [4];
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::preventStrayRequests();
        Http::fake(function (Request $r) use (&$categories, $date) {
            $path = parse_url($r->url(), PHP_URL_PATH);
            if ($path === '/wp-json/wp/v2/categories') return Http::response([['id' => 4, 'name' => 'Old', 'slug' => 'old', 'parent' => 0], ['id' => 8, 'name' => 'New', 'slug' => 'new', 'parent' => 0]], 200, ['X-WP-TotalPages' => '1']);
            if ($path === '/wp-json/wp/v2/users/me') return Http::response(['id' => 17, 'capabilities' => array_fill_keys(['edit_posts', 'edit_others_posts', 'read_private_posts', 'publish_posts', 'upload_files', 'rank_math_onpage_general'], true)]);
            self::assertSame('/wp-json/wp/v2/posts/91', $path);
            if ($r->method() === 'POST') {
                self::assertSame(['categories' => [8]], $r->data());
                $categories = [8];
            }
            return Http::response(['id' => 91, 'status' => 'future', 'slug' => 'sample-post', 'author' => 17, 'link' => 'https://'.self::Host.'/blog/sample-post/', 'date_gmt' => $date, 'categories' => $categories, 'content' => ['raw' => 'Original content'], 'title' => ['raw' => 'Original title'], 'excerpt' => ['raw' => 'Original excerpt']]);
        });
        $this->actingAs($user)->post('/marketing/blog-publishing/'.$job->id.'/categories', ['category_ids' => [8], 'expected_category_ids' => [4]])->assertSessionHas('success');
        self::assertSame('scheduled', $job->refresh()->status);
        self::assertSame($originalDate, $job->scheduled_at_utc);
        $job->update(['wordpress_url' => null]);
        $this->post('/marketing/blog-publishing/'.$job->id.'/reconcile-links')->assertSessionHas('success');
        self::assertSame('https://'.self::Host.'/blog/sample-post/', $job->refresh()->wordpress_url);
        self::assertSame($originalDate, $job->scheduled_at_utc);
        self::assertCount(1, Http::recorded(fn (Request $r) => $r->method() === 'POST'));
    }

    public function test_category_display_decodes_entities_and_never_changes_native_ids(): void
    {
        $user = $this->user();
        config([
            'blog_publishing.driver'=>'native',
            'blog_publishing.enabled'=>true,
            'blog_publishing.native_url'=>'https://'.self::Host,
            'blog_publishing.native_username'=>'synthetic-only',
            'blog_publishing.native_application_password'=>'synthetic-only',
        ]);
        Http::preventStrayRequests();
        Http::fake(fn () => Http::response([
            ['id'=>8,'name'=>'Tips &amp; Advice','slug'=>'%e6%96%87','parent'=>0],
            ['id'=>12,'name'=>"\u{FFFD}",'slug'=>'lossy','parent'=>0],
        ], 200, ['X-WP-TotalPages'=>'1']));
        $this->actingAs($user)->getJson('/marketing/blog-publishing/categories')->assertOk()
            ->assertJsonPath('categories.0.id',8)
            ->assertJsonPath('categories.0.name','Tips &amp; Advice')
            ->assertJsonPath('categories.0.label','Tips & Advice')
            ->assertJsonPath('categories.0.slug','%e6%96%87')
            ->assertJsonPath('categories.1.label','分类 #12');
        Http::assertSent(fn (Request $request) => $request->method()==='GET');
    }

    public function test_current_categories_are_read_on_demand_and_stale_edits_are_refused(): void
    {
        $user = $this->user();
        $job = $this->scheduledNativeFixture($user);
        $date = gmdate('Y-m-d\TH:i:s', strtotime($job->scheduled_at_utc));
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(function (Request $r) use ($date) {
            $path = parse_url($r->url(), PHP_URL_PATH);
            if ($path === '/wp-json/wp/v2/categories') return Http::response([['id' => 4, 'name' => 'Old', 'slug' => 'old', 'parent' => 0], ['id' => 8, 'name' => 'New', 'slug' => 'new', 'parent' => 0]], 200, ['X-WP-TotalPages' => '1']);
            if ($path === '/wp-json/wp/v2/users/me') return Http::response(['id' => 17, 'capabilities' => array_fill_keys(['edit_posts', 'edit_others_posts', 'read_private_posts', 'publish_posts', 'upload_files', 'rank_math_onpage_general'], true)]);
            return Http::response(['id' => 91, 'status' => 'future', 'slug' => 'sample-post', 'author' => 17, 'link' => 'https://'.self::Host.'/blog/sample-post/', 'date_gmt' => $date, 'categories' => [4], 'content' => [], 'title' => [], 'excerpt' => []]);
        });
        $url = '/marketing/blog-publishing/'.$job->id.'/categories';
        $this->actingAs($this->user())->getJson($url)->assertForbidden();
        $this->actingAs($user)->getJson($url)->assertOk()->assertJson(['category_ids' => [4]]);
        self::assertCount(1, Http::recorded(fn (Request $r) => str_contains($r->url(), '/posts/91')));
        $this->post($url, ['category_ids' => [8], 'expected_category_ids' => [8]])->assertSessionHas('error', 'BLOG_REVIEW_STALE');
        self::assertSame('scheduled', $job->refresh()->status);
        self::assertCount(0, Http::recorded(fn (Request $r) => $r->method() === 'POST'));
    }

    public function test_legacy_snapshot_requires_selection_and_correction_retains_ready_schedule(): void
    {
        $user = $this->user();
        $job = $this->scheduledNativeFixture($user);
        config(['blog_publishing.enabled' => true]);
        $article = ['html' => '<p>Body</p>', 'seo' => [], 'category' => 'Unknown', 'tags' => [], 'media' => []];
        $json = json_encode($article, JSON_THROW_ON_ERROR);
        Storage::disk('local')->put('blog-publications/'.$job->job_key.'/snapshot.json', $json);
        $job->update(['status' => 'ready', 'snapshot_hash' => hash('sha256', $json), 'attempt_key' => (string) Str::uuid(), 'wordpress_post_id' => null]);
        $date = $job->scheduled_at_utc;
        app(BlogPublicationService::class)->drain();
        self::assertSame('BLOG_CATEGORY_SELECTION_REQUIRED', $job->refresh()->error_code);
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(fn () => Http::response([['id' => 8, 'name' => 'New', 'slug' => 'new', 'parent' => 0]], 200, ['X-WP-TotalPages' => '1']));
        $this->actingAs($user)->post('/marketing/blog-publishing/'.$job->id.'/categories', ['category_ids' => [8]])->assertSessionHas('success');
        self::assertSame('ready', $job->refresh()->status);
        self::assertSame($date, $job->scheduled_at_utc);
        self::assertSame('new', $job->decision);
    }

    public function test_published_category_edit_and_batch_link_reconciliation_are_verified_and_idempotent(): void
    {
        $user = $this->user();
        $job = $this->scheduledNativeFixture($user);
        $due = gmdate('Y-m-d\TH:i:s\Z', time() - 86400);
        $job->update(['status' => 'published', 'provider_status' => 'publish', 'scheduled_at_utc' => $due, 'wordpress_url' => null]);
        $path = 'blog-publications/'.$job->job_key.'/native-receipt.json';
        $receipt = json_decode(Storage::disk('local')->get($path), true);
        $receipt['date'] = gmdate('Y-m-d H:i:s', strtotime($due));
        Storage::disk('local')->put($path, json_encode($receipt));
        $categories = [4];
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(function (Request $r) use (&$categories, $due) {
            $path = parse_url($r->url(), PHP_URL_PATH);
            if ($path === '/wp-json/wp/v2/categories') return Http::response([['id' => 4, 'name' => 'Old', 'slug' => 'old', 'parent' => 0], ['id' => 8, 'name' => 'New', 'slug' => 'new', 'parent' => 0]], 200, ['X-WP-TotalPages' => '1']);
            if ($path === '/wp-json/wp/v2/users/me') return Http::response(['id' => 17, 'capabilities' => array_fill_keys(['edit_posts', 'edit_others_posts', 'read_private_posts', 'publish_posts', 'upload_files', 'rank_math_onpage_general'], true)]);
            if ($r->method() === 'POST') $categories = $r['categories'];
            return Http::response(['id' => 91, 'status' => 'publish', 'slug' => 'sample-post', 'author' => 17, 'link' => 'https://'.self::Host.'/blog/sample-post/', 'date_gmt' => gmdate('Y-m-d\TH:i:s', strtotime($due)), 'categories' => $categories, 'content' => [], 'title' => [], 'excerpt' => []]);
        });
        $this->actingAs($user)->getJson('/marketing/blog-publishing/'.$job->id.'/categories')->assertJson(['category_ids' => [4]]);
        $this->post('/marketing/blog-publishing/'.$job->id.'/categories', ['category_ids' => [8], 'expected_category_ids' => [4]])->assertSessionHas('success');
        self::assertSame('published', $job->refresh()->status);
        self::assertSame($due, $job->scheduled_at_utc);
        $batch = '/marketing/blog-publishing/reconcile-links-batch';
        $this->postJson($batch, ['ids' => [$job->id]])->assertOk()->assertJsonPath('results.'.$job->id, 'verified');
        $count = \DB::table('audit_records')->where('action', 'marketing.blog.links-reconciled')->count();
        $this->postJson($batch, ['ids' => [$job->id]])->assertOk();
        self::assertSame($count, \DB::table('audit_records')->where('action', 'marketing.blog.links-reconciled')->count());
        self::assertSame(1, $count);
    }

    public function test_category_update_with_uncertain_write_is_not_replayed(): void
    {
        $user = $this->user();
        $job = $this->scheduledNativeFixture($user);
        $date = gmdate('Y-m-d\TH:i:s', strtotime($job->scheduled_at_utc));
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::preventStrayRequests();
        Http::fake(function (Request $r) use ($date) {
            $path = parse_url($r->url(), PHP_URL_PATH);
            if ($path === '/wp-json/wp/v2/categories') return Http::response([['id' => 8, 'name' => 'New', 'slug' => 'new', 'parent' => 0]], 200, ['X-WP-TotalPages' => '1']);
            if ($path === '/wp-json/wp/v2/users/me') return Http::response(['id' => 17, 'capabilities' => array_fill_keys(['edit_posts', 'edit_others_posts', 'read_private_posts', 'publish_posts', 'upload_files', 'rank_math_onpage_general'], true)]);
            if ($r->method() === 'POST') return Http::response(['error' => 'unknown'], 503);
            return Http::response(['id' => 91, 'status' => 'future', 'slug' => 'sample-post', 'author' => 17, 'link' => 'https://'.self::Host.'/blog/sample-post/', 'date_gmt' => $date, 'categories' => [4], 'content' => ['raw' => 'body'], 'title' => ['raw' => 'title'], 'excerpt' => ['raw' => '']]);
        });
        $url = '/marketing/blog-publishing/'.$job->id.'/categories';
        $this->actingAs($user)->post($url, ['category_ids' => [8], 'expected_category_ids' => [4]])->assertSessionHas('error', 'BLOG_CATEGORY_UPDATE_UNKNOWN');
        self::assertSame('category_unknown', $job->refresh()->status);
        $this->post($url, ['category_ids' => [8], 'expected_category_ids' => [4]])->assertSessionHas('error');
        self::assertCount(1, Http::recorded(fn (Request $r) => $r->method() === 'POST'));
    }

    public function test_verified_byl_editorial_category_alias_is_site_scoped(): void
    {
        $gateway = app(AndyCoreBlogGateway::class);
        Http::fake(function (Request $r) {
            $data = json_decode($r->body(), true, flags: JSON_THROW_ON_ERROR);
            $expected = $data['target_site'] === 'www.beyourlover.com' ? 'SEX TIPS &amp; ADVICE' : 'tips & advices';
            self::assertSame($expected, $data['category']);

            return $this->response([]);
        });
        foreach (['www.beyourlover.com', self::Host] as $host) {
            config(['services.andy_core.url' => 'https://'.$host]);
            $gateway->publish(['category' => 'tips & advices'], 'synthetic-category-test');
        }
        Http::assertSentCount(2);
    }

    public function test_zip_fallback_is_bounded_and_preserves_image_order(): void
    {
        config(['blog_publishing.drive_export_enabled' => true]);
        $zip = new \ZipArchive;
        $path = tempnam(sys_get_temp_dir(), 'synthetic-blog-export-');
        try {
            self::assertTrue($zip->open($path, \ZipArchive::OVERWRITE));
            $zip->addFromString('article.html', '<html><body><h1>SEO Title: Search title</h1><h1>Article title</h1><p>Body text</p><p><img src="images/image4.png"></p></body></html>');
            $zip->addFromString('images/image4.png', base64_decode(self::Png));
            $zip->close();
            $archive = file_get_contents($path);
        } finally {
            unlink($path);
        }
        Http::fake(function (Request $r) use ($archive) {
            if ($r->url() === 'https://oauth2.googleapis.com/token') {
                return Http::response(['access_token' => 'synthetic-token', 'scope' => 'https://www.googleapis.com/auth/documents.readonly https://www.googleapis.com/auth/drive.readonly']);
            }
            if (str_starts_with($r->url(), 'https://docs.googleapis.com/v1/documents/')) {
                return Http::response($this->doc());
            }
            if ($r->url() === 'https://docs.google.com/synthetic-image') {
                return Http::response('', 403);
            }
            if (str_starts_with($r->url(), 'https://www.googleapis.com/drive/v3/files/syntheticBlogDoc123/export?')) {
                self::assertSame('Bearer synthetic-token', $r->header('Authorization')[0]);

                return Http::response($archive, 200, ['Content-Type' => 'application/zip']);
            }
            self::fail('Unexpected provider request');
        });
        $source = GoogleDocsArticleParser::source(self::Source);
        $article = app(GoogleDocsBlogImporter::class)->import($source, base64_decode(self::Png));
        self::assertCount(2, $article['media']);
        self::assertSame(self::Png, $article['media']['image-1']);
        self::assertStringContainsString('Illustration for Article title', $article['html']);
        Http::assertSentCount(4);
    }

    public function test_unapproved_image_redirect_is_not_followed(): void
    {
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'synthetic-token', 'scope' => 'https://www.googleapis.com/auth/documents.readonly']),
            'https://docs.googleapis.com/v1/documents/*' => Http::response($this->doc()),
            'https://docs.google.com/synthetic-image' => Http::response('', 302, ['Location' => 'https://unapproved.example.test/image']),
        ]);
        $job = $this->submit($this->user());
        self::assertSame('import_failed', $job->status);
        Http::assertSentCount(3);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'unapproved.example.test') || str_contains($r->url(), '/export'));
    }

    public function test_oauth_grant_with_write_scope_is_rejected_before_document_or_wordpress_access(): void
    {
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'synthetic-token',
                'scope' => 'https://www.googleapis.com/auth/documents',
            ]),
        ]);
        $job = $this->submit($this->user());
        self::assertSame('import_failed', $job->status);
        Http::assertSentCount(1);
        Http::assertNotSent(fn (Request $r) => str_starts_with($r->url(), 'https://docs.googleapis.com/') || str_contains($r->url(), '/blog/'));
    }

    public function test_permissions_and_feature_switch_fail_closed(): void
    {
        $this->fakeProviders();
        $owner = $this->user();
        $job = $this->submit($owner);
        self::assertSame('needs_review', $job->status, $job->error_code ?? '');
        $other = $this->user();
        $this->actingAs($other)->get('/marketing/blog-publishing')->assertInertia(fn (Assert $page) => $page->component('Marketing/BlogPublishing')->where('jobs.total', 0));
        $this->actingAs($other)->post('/marketing/blog-publishing/'.$job->id.'/decision', ['action' => 'abandon', 'review_hash' => $job->review_hash])->assertForbidden();
        $this->actingAs($this->user(['marketing.view']))->post('/marketing/blog-publishing/'.$job->id.'/decision', ['action' => 'abandon', 'review_hash' => $job->review_hash])->assertForbidden();
        config(['blog_publishing.enabled' => false]);
        self::assertFalse(app(BlogPublicationService::class)->configured());
        $this->actingAs($owner)->get('/marketing/blog-publishing')->assertInertia(fn (Assert $page) => $page->where('configured', false)->where('jobs.total', 1));
        app(BlogPublicationService::class)->drain();
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/blog/publish'));
    }

    public function test_global_grid_search_filters_and_pagination_preserve_owner_scope(): void
    {
        $this->fakeProviders();
        $owner = $this->user();
        $other = $this->user();
        $base = $this->submit($owner);
        $base->update(['title' => 'Older exact match 100%', 'slug' => 'older-exact-match', 'wordpress_post_id' => 321, 'status' => 'scheduled']);
        for ($i = 0; $i < 25; $i++) {
            $copy = $base->replicate();
            $copy->fill(['job_key' => (string) Str::uuid(), 'title' => 'Other record '.$i, 'slug' => 'other-'.$i, 'wordpress_post_id' => null, 'status' => 'abandoned'])->save();
        }
        $copy = $base->replicate();
        $copy->fill(['job_key' => (string) Str::uuid(), 'submitted_by' => $other->id, 'title' => 'Older exact match private'])->save();
        $this->actingAs($owner)->get('/marketing/blog-publishing?per_page=20')->assertInertia(fn (Assert $page) => $page->where('jobs.total', 26)->has('jobs.data', 20)->where('jobs.per_page', 20)->where('counts.scheduled', 1));
        $this->actingAs($owner)->get('/marketing/blog-publishing?search=Older%20exact%20match&status=scheduled&per_page=20')->assertInertia(fn (Assert $page) => $page->where('jobs.total', 1)->where('jobs.data.0.id', $base->id)->where('jobs.data.0.submitter.name', $owner->name));
        $this->actingAs($owner)->get('/marketing/blog-publishing?search=WP%20%23321')->assertInertia(fn (Assert $page) => $page->where('jobs.total', 1)->where('jobs.data.0.wordpress_post_id', 321));
        $this->actingAs($owner)->get('/marketing/blog-publishing?search=%25')->assertInertia(fn (Assert $page) => $page->where('jobs.total', 1)->where('jobs.data.0.id', $base->id));
    }
}
