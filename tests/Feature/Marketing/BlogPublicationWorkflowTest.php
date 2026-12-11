<?php

namespace Tests\Feature\Marketing;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Modules\Marketing\Application\Blog\BlogPublicationService;
use App\Modules\Marketing\Infrastructure\Models\BlogPublication;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class BlogPublicationWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private string $credential;

    private string $publicKey;

    private const Source = 'https://docs.google.com/document/d/syntheticBlogDoc123/edit?tab=t.0';

    private const Secret = 'synthetic-only-connector-secret';

    private const Png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jf2kAAAAASUVORK5CYII=';

    private const Host = 'wp.test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->credential = tempnam(sys_get_temp_dir(), 'erp-blog-ci-');
        chmod($this->credential, 0600);
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertTrue(openssl_pkey_export($key, $private));
        $this->publicKey = openssl_pkey_get_details($key)['key'];
        file_put_contents($this->credential, json_encode(['type' => 'service_account', 'client_email' => 'synthetic@example.test', 'private_key' => $private], JSON_THROW_ON_ERROR));
        config([
            'blog_publishing.enabled' => true,
            'blog_publishing.google_service_account_file' => $this->credential,
            'blog_publishing.author_id' => 17,
            'services.andy_core.url' => 'https://'.self::Host,
            'services.andy_core.connection_key' => self::Host,
            'services.andy_core.key_id' => 'synthetic-key',
            'services.andy_core.shared_secret' => self::Secret,
        ]);
        Storage::fake('local');
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        if (isset($this->credential) && is_file($this->credential)) {
            unlink($this->credential);
        }
        parent::tearDown();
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
                self::assertSame('urn:ietf:params:oauth:grant-type:jwt-bearer', $r['grant_type']);
                [$header, $claims, $sig] = explode('.', $r['assertion']);
                $decoded = json_decode(base64_decode(strtr($claims, '-_', '+/')), true);
                self::assertSame('https://www.googleapis.com/auth/documents.readonly', $decoded['scope']);
                self::assertSame('synthetic@example.test', $decoded['iss']);
                self::assertSame('https://oauth2.googleapis.com/token', $decoded['aud']);
                self::assertSame(1, openssl_verify($header.'.'.$claims, base64_decode(strtr($sig, '-_', '+/')), $this->publicKey, OPENSSL_ALGO_SHA256));

                return Http::response(['access_token' => 'synthetic-token']);
            }
            if (str_starts_with($r->url(), 'https://docs.googleapis.com/v1/documents/syntheticBlogDoc123?')) {
                self::assertSame('Bearer synthetic-token', $r->header('Authorization')[0]);
                self::assertStringContainsString('includeTabsContent=true', $r->url());

                return Http::response($this->doc());
            }
            if ($r->url() === 'https://docs.google.com/synthetic-image') {
                self::assertFalse($r->hasHeader('Authorization'));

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

    public function test_private_credential_scope_and_duplicate_abandon_has_no_wordpress_write(): void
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
}
