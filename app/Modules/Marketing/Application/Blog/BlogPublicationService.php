<?php

namespace App\Modules\Marketing\Application\Blog;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Marketing\Infrastructure\AndyCore\AndyCoreBlogGateway;
use App\Modules\Marketing\Infrastructure\GoogleDocs\GoogleDocsBlogImporter;
use App\Modules\Marketing\Infrastructure\Models\BlogPublication;
use App\Modules\Marketing\Infrastructure\WordPress\NativeBlogGateway;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

final class BlogPublicationService
{
    private const ReviewStates = ['needs_review', 'review_required'];

    private const SafeFailures = ['BLOG_REVIEW_STALE', 'BLOG_SLUG_CONFLICT', 'BLOG_TARGET_INVALID', 'BLOG_SCHEDULE_CHANGED', 'BLOG_CATEGORY_UNKNOWN', 'BLOG_CATEGORY_SELECTION_REQUIRED', 'BLOG_TAG_UNKNOWN', 'BLOG_SEO_UNAVAILABLE', 'BLOG_DISABLED', 'BLOG_AUTHOR_INVALID', 'BLOG_BUSY', 'BLOG_INVALID', 'BLOG_MEDIA_INVALID', 'BLOG_CONTENT_INVALID', 'BLOG_PRODUCT_UNKNOWN', 'BLOG_SEO_INVALID', 'BLOG_SCHEDULE_INVALID', 'BLOG_NATIVE_OVERWRITE_REVIEW', 'BLOG_CALENDAR_UNAVAILABLE', 'BLOG_CALENDAR_CONFLICT'];

    public function __construct(private AndyCoreBlogGateway $gateway, private GoogleDocsBlogImporter $importer, private AuditRecorder $audit, private NativeBlogGateway $native) {}

    public function configured(): bool
    {
        if (! config('blog_publishing.enabled')
            || trim((string) config('blog_publishing.google_client_id')) === ''
            || trim((string) config('blog_publishing.google_client_secret')) === ''
            || trim((string) config('blog_publishing.google_refresh_token')) === ''
            || (int) config('blog_publishing.author_id') < 1) {
            return false;
        }
        try {
            return $this->gateway->configured();
        } catch (\Throwable) {
            return false;
        }
    }

    private function path(BlogPublication $job): string
    {
        return 'blog-publications/'.$job->job_key.'/snapshot.json';
    }

    private function lockCalendar(string $host): void
    {
        // An upsert takes a write lock directly, avoiding duplicate-insert shared-lock upgrades.
        DB::table('marketing_blog_calendar_locks')->upsert(
            [['target_host' => $host]], ['target_host'], ['target_host']
        );
    }

    public function submit(int $actor, string $url, string $cover, ?array $categoryIds = null): BlogPublication
    {
        if (! $this->configured()) {
            throw new RuntimeException('BLOG_CONNECTOR_UNCONFIGURED');
        }
        if ($this->gateway->driver() === 'native') {
            $categoryIds = $this->native->validateCategoryIds($categoryIds ?? []);
        }
        $source = GoogleDocsArticleParser::source($url);
        $job = DB::transaction(function () use ($actor, $source): BlogPublication {
            $host = $this->gateway->host();
            $this->lockCalendar($host);
            $job = BlogPublication::create([
                'job_key' => (string) Str::uuid(), 'submitted_by' => $actor, 'source_url' => $source['url'],
                'target_host' => $host, 'provider' => $this->gateway->driver(), 'status' => 'importing',
            ]);
            $this->auditDecision($actor, 'submitted', $job, null);

            return $job;
        });
        try {
            $article = $this->importer->import($source, $cover);
            if ($categoryIds !== null && $job->provider === 'native') {
                $article['category_ids'] = $categoryIds;
            }
            $json = json_encode($article, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            if (! Storage::disk('local')->put($this->path($job), $json)) {
                throw new RuntimeException('BLOG_SNAPSHOT_FAILED');
            }
            $job->update(['title' => $article['title'], 'slug' => $article['slug'], 'snapshot_hash' => hash('sha256', $json)]);
        } catch (\Throwable) {
            $job->update(['status' => 'import_failed', 'error_code' => 'BLOG_IMPORT_FAILED']);

            return $job;
        }
        try {
            $preview = $this->gateway->preview($job->title, $job->slug);
            DB::transaction(function () use ($job, $actor, $preview): void {
                $this->lockCalendar($job->target_host);
                $current = BlogPublication::query()->lockForUpdate()->findOrFail($job->id);
                if ($current->status !== 'importing') {
                    return;
                }
                // Never expose the temporary "needs_review" state for automatically eligible jobs.
                $this->savePreview($current, $preview, $current->slug);
                if (! $preview['seo_ready']) {
                    $current->update(['status' => 'review_required', 'error_code' => 'BLOG_SEO_UNAVAILABLE']);
                } elseif ($preview['matches'] === []) {
                    $current->update(['status' => 'ready', 'decision' => 'new', 'decided_by' => $actor, 'decided_at' => now(),
                        'attempt_key' => (string) Str::uuid(), 'scheduled_at_utc' => null]);
                    $this->auditDecision($actor, 'auto-new', $current, 'needs_review');
                }
            });
        } catch (\Throwable $e) {
            BlogPublication::query()->whereKey($job->id)->where('status', 'importing')
                ->update(['status' => 'review_required', 'error_code' => $this->safeCode($e)]);
        }

        return $job->refresh();
    }

    public function categorySelection(BlogPublication $job): array
    {
        if (in_array($job->status, ['scheduled', 'published'], true)) {
            try {
                $receipt = json_decode((string) Storage::disk('local')->get('blog-publications/'.$job->job_key.'/native-receipt.json'), true, flags: JSON_THROW_ON_ERROR);
                if (($receipt['stage'] ?? null) === 'verified' && ($receipt['host'] ?? null) === $job->target_host && ($receipt['post_id'] ?? null) === $job->wordpress_post_id && isset($receipt['category_ids'])) return ['category_ids' => $receipt['category_ids']];
            } catch (\Throwable) {}
            return [];
        }
        if (! $job->snapshot_hash) return [];
        try {
            $json = Storage::disk('local')->get($this->path($job));
            if (! is_string($json) || ! hash_equals($job->snapshot_hash, hash('sha256', $json))) return [];
            $article = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            return ['category_ids' => $article['category_ids'] ?? [], 'category_hint' => $article['category'] ?? ''];
        } catch (\Throwable) {
            return [];
        }
    }

    public function currentCategories(BlogPublication $job): array
    {
        $this->assertTarget($job);
        if ($job->provider !== 'native' || ! in_array($job->status, ['scheduled', 'published'], true) || ! $job->wordpress_post_id || ! $job->scheduled_at_utc) throw new RuntimeException('BLOG_REVIEW_STALE');
        $state = $this->native->status($job->job_key, $job->wordpress_post_id);
        if ($state['status'] !== ($job->status === 'scheduled' ? 'future' : 'publish') || $state['date'] !== gmdate('Y-m-d H:i:s', strtotime((string) $job->scheduled_at_utc)) || ! is_array($state['category_ids']) || ! $state['category_ids'] || collect($state['category_ids'])->contains(fn ($id) => ! is_int($id) || $id < 1)) throw new RuntimeException('BLOG_REVIEW_STALE');
        return $state['category_ids'];
    }

    public function native(): bool
    {
        return $this->gateway->driver() === 'native';
    }

    public function categories(): array
    {
        if ($this->gateway->driver() !== 'native' || ! $this->gateway->configured()) {
            throw new RuntimeException('BLOG_CONNECTOR_UNCONFIGURED');
        }

        return $this->native->categories();
    }

    public function updateCategories(int $id, int $actor, array $ids, ?array $expectedIds = null): void
    {
        $ids = $this->native->validateCategoryIds($ids);
        $remote = DB::transaction(function () use ($id, $actor): ?BlogPublication {
            $job = BlogPublication::query()->lockForUpdate()->findOrFail($id);
            $this->assertTarget($job);
            if (! in_array($job->status, ['scheduled', 'published'], true)) return null;
            if ($job->provider !== 'native' || ! $job->wordpress_post_id || ! $job->scheduled_at_utc
                || $job->provider_status !== ($job->status === 'scheduled' ? 'future' : 'publish')) throw new RuntimeException('BLOG_REVIEW_STALE');
            $before = $job->status;
            $job->update(['status' => 'category_updating', 'error_code' => null]);
            $this->auditDecision($actor, 'category-update-requested', $job, $before);
            return $job;
        });
        if ($remote) {
            if ($expectedIds === null) {
                BlogPublication::query()->whereKey($remote->id)->where('status', 'category_updating')->update(['status' => $remote->provider_status === 'future' ? 'scheduled' : 'published']);
                throw new RuntimeException('BLOG_REVIEW_STALE');
            }
            $before = $remote->provider_status === 'future' ? 'scheduled' : 'published';
            try {
                $this->native->updateCategories($remote->job_key, $remote->wordpress_post_id, gmdate('Y-m-d H:i:s', strtotime((string) $remote->scheduled_at_utc)), $before === 'scheduled' ? 'future' : 'publish', $ids, $expectedIds);
                DB::transaction(function () use ($remote, $actor, $before, $ids): void {
                    $job = BlogPublication::query()->lockForUpdate()->findOrFail($remote->id);
                    if ($job->status !== 'category_updating') throw new RuntimeException('BLOG_CATEGORY_UPDATE_UNKNOWN');
                    $job->update(['status' => $before, 'error_code' => null]);
                    $this->auditDecision($actor, 'categories-updated', $job, 'category_updating', ['category_ids' => $ids]);
                });
            } catch (\Throwable $e) {
                $code = $this->safeCode($e);
                $safe = in_array($code, ['BLOG_BUSY', 'BLOG_REVIEW_STALE', 'BLOG_CATEGORY_UNKNOWN', 'BLOG_AUTHOR_INVALID'], true);
                BlogPublication::query()->whereKey($remote->id)->where('status', 'category_updating')->update(['status' => $safe ? $before : 'category_unknown', 'error_code' => $safe ? $code : 'BLOG_CATEGORY_UPDATE_UNKNOWN']);
                throw new RuntimeException($safe ? $code : 'BLOG_CATEGORY_UPDATE_UNKNOWN');
            }
            return;
        }
        DB::transaction(function () use ($id, $actor, $ids): void {
            $job = BlogPublication::query()->lockForUpdate()->findOrFail($id);
            $this->assertTarget($job);
            if ($job->provider !== 'native' || ! in_array($job->status, ['ready', 'needs_review', 'review_required'], true) || ! $job->snapshot_hash) {
                throw new RuntimeException('BLOG_REVIEW_STALE');
            }
            $json = Storage::disk('local')->get($this->path($job));
            if (! is_string($json) || ! hash_equals($job->snapshot_hash, hash('sha256', $json))) {
                throw new RuntimeException('BLOG_SNAPSHOT_INVALID');
            }
            $article = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            $article['category_ids'] = $ids;
            $json = json_encode($article, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            if (! Storage::disk('local')->put($this->path($job), $json)) {
                throw new RuntimeException('BLOG_SNAPSHOT_FAILED');
            }
            $updates = ['snapshot_hash' => hash('sha256', $json)];
            if ($job->status === 'review_required' && $job->error_code === 'BLOG_CATEGORY_SELECTION_REQUIRED' && $job->decision === 'new' && $job->attempt_key && strtotime((string) $job->scheduled_at_utc) >= time() + 120) {
                $updates += ['status' => 'ready', 'error_code' => null];
            }
            $job->update($updates);
            $this->auditDecision($actor, 'categories-updated', $job, $job->status, ['category_ids' => $ids]);
        });
    }

    /** Recover links from a verified native receipt using reads only. */
    public function reconcileLinks(int $id, int $actor): void
    {
        $job = BlogPublication::query()->findOrFail($id);
        $this->assertTarget($job);
        if ($job->provider !== 'native' || ! in_array($job->status, ['scheduled', 'published', 'unknown'], true) || ! $job->wordpress_post_id || ! $job->scheduled_at_utc) throw new RuntimeException('BLOG_REVIEW_STALE');
        $data = $this->native->status($job->job_key, $job->wordpress_post_id);
        $date = gmdate('Y-m-d H:i:s', strtotime((string) $job->scheduled_at_utc));
        if (($data['date'] ?? null) !== $date || ! in_array($data['status'] ?? null, ['future', 'publish'], true)
            || ($data['status'] === 'publish' && time() < strtotime((string) $job->scheduled_at_utc))) throw new RuntimeException('BLOG_PROVIDER_UNKNOWN');
        DB::transaction(function () use ($id, $actor, $job, $data): void {
            $current = BlogPublication::query()->lockForUpdate()->findOrFail($id);
            if ($current->status !== $job->status || $current->wordpress_post_id !== $job->wordpress_post_id || $current->scheduled_at_utc !== $job->scheduled_at_utc) throw new RuntimeException('BLOG_REVIEW_STALE');
            $values = ['wordpress_url' => $data['url'], 'provider_status' => $data['status'], 'status' => $data['status'] === 'future' ? 'scheduled' : 'published', 'error_code' => null];
            if (collect($values)->every(fn ($value, $key) => $current->{$key} === $value)) return;
            $current->update($values);
            $this->auditDecision($actor, 'links-reconciled', $current, $job->status);
        });
    }

    private function savePreview(BlogPublication $job, array $preview, string $slug): void
    {
        $job->update(['slug' => $slug, 'matches' => $preview['matches'], 'review_hash' => $preview['review_hash'],
            'status' => 'needs_review', 'error_code' => $preview['seo_ready'] ? null : 'BLOG_SEO_UNAVAILABLE',
            'decision' => null, 'attempt_key' => null, 'overwrite_post_id' => null, 'scheduled_at_utc' => null]);
    }

    private function auditDecision(int $actor, string $action, BlogPublication $job, ?string $before, array $details = []): void
    {
        $model = config('auth.providers.users.model');
        $user = $model::query()->findOrFail($actor);
        $this->audit->record(AuditActor::user($user, AuditSource::Web), 'marketing.blog.'.$action, 'marketing_blog_publication', $job->id,
            $before === null ? null : ['status' => $before],
            [...$job->only(['status', 'decision', 'target_host', 'slug', 'review_hash', 'overwrite_post_id', 'scheduled_at_utc']), ...$details]);
    }

    private function assertTarget(BlogPublication $job): void
    {
        if ($job->target_host !== $this->gateway->host() || $job->provider !== $this->gateway->driver()) {
            throw new RuntimeException('BLOG_TARGET_CHANGED');
        }
    }

    private function safeCode(\Throwable $e): string
    {
        return preg_match('/^[A-Z][A-Z0-9_]{2,79}$/D', $e->getMessage()) ? $e->getMessage() : 'BLOG_PROVIDER_UNKNOWN';
    }

    public function resolve(int $id, int $actor, string $action, ?string $review, ?string $slug, ?int $target): void
    {
        if (! in_array($action, ['new', 'overwrite', 'abandon', 'refresh', 'cancel'], true)) {
            throw new RuntimeException('BLOG_DECISION_INVALID');
        }
        if ($action === 'cancel') {
            $this->cancelScheduled($id, $actor, $review);

            return;
        }
        if ($action === 'abandon') {
            DB::transaction(function () use ($id, $actor, $review): void {
                $job = BlogPublication::query()->lockForUpdate()->findOrFail($id);
                if (! in_array($job->status, [...self::ReviewStates, 'ready', 'queued_overwrite', 'import_failed'], true)
                    || $job->review_hash !== $review) {
                    throw new RuntimeException('BLOG_REVIEW_STALE');
                }
                $before = $job->status;
                $job->update(['status' => 'abandoned', 'decision' => 'abandon', 'decided_by' => $actor, 'decided_at' => now(), 'error_code' => null]);
                $this->auditDecision($actor, 'abandon', $job, $before);
            });

            return;
        }
        if (! $this->configured()) {
            throw new RuntimeException('BLOG_CONNECTOR_UNCONFIGURED');
        }
        $job = BlogPublication::query()->findOrFail($id);
        $this->assertTarget($job);
        if ($action === 'overwrite' && $job->provider === 'native') {
            throw new RuntimeException('BLOG_NATIVE_OVERWRITE_REVIEW');
        }
        if (! in_array($job->status, self::ReviewStates, true) || ! $job->snapshot_hash || $job->review_hash !== $review) {
            throw new RuntimeException('BLOG_REVIEW_STALE');
        }
        $candidateSlug = $action === 'new' ? ($slug ?: $job->slug) : $job->slug;
        if (! is_string($candidateSlug) || strlen($candidateSlug) > 180 || ! preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $candidateSlug)) {
            throw new RuntimeException('BLOG_SLUG_INVALID');
        }
        $preview = $this->gateway->preview($job->title, $candidateSlug);
        DB::transaction(function () use ($id, $actor, $action, $review, $candidateSlug, $target, $preview, $job): void {
            // Eligibility changes and allocations have one site-wide order.
            $this->lockCalendar($job->target_host);
            $current = BlogPublication::query()->lockForUpdate()->findOrFail($id);
            if (! in_array($current->status, self::ReviewStates, true) || $current->review_hash !== $review) {
                throw new RuntimeException('BLOG_REVIEW_STALE');
            }
            $known = collect($current->matches ?? [])->keyBy('post_id');
            $changed = $candidateSlug === $current->slug
                ? $preview['review_hash'] !== $current->review_hash
                : collect($preview['matches'])->contains(fn ($row) => ! $known->has($row['post_id']) || $known[$row['post_id']]['revision'] !== $row['revision']);
            if ($action === 'refresh' || $changed || ! $preview['seo_ready']) {
                $this->savePreview($current, $preview, $candidateSlug);
                if ($changed) {
                    $current->update(['error_code' => 'BLOG_REVIEW_STALE']);
                }

                return;
            }
            $selected = null;
            if ($action === 'overwrite') {
                $selected = collect($preview['matches'])->firstWhere('post_id', $target);
                if (! $selected || ! in_array($selected['status'], ['publish', 'future', 'draft', 'pending'], true)) {
                    throw new RuntimeException('BLOG_TARGET_INVALID');
                }
            } elseif (collect($preview['matches'])->contains('slug_match', true)) {
                $this->savePreview($current, $preview, $candidateSlug);
                $current->update(['error_code' => 'BLOG_SLUG_CONFLICT']);

                return;
            }
            $before = $current->status;
            $current->update(['status' => $selected && $selected['status'] === 'publish' ? 'queued_overwrite' : 'ready',
                'slug' => $candidateSlug, 'matches' => $preview['matches'], 'review_hash' => $preview['review_hash'],
                'decision' => $action, 'overwrite_post_id' => $selected['post_id'] ?? null, 'decided_by' => $actor, 'decided_at' => now(),
                'attempt_key' => (string) Str::uuid(), 'scheduled_at_utc' => $action === 'new' ? null : BlogPublishingTime::nextSlot(new DateTimeImmutable('now')), 'error_code' => null]);
            $this->auditDecision($actor, $action, $current, $before);
        });
    }

    private function cancelScheduled(int $id, int $actor, ?string $review): void
    {
        // Stopping a confirmed future post must remain possible when new publishing is off.
        if (! $this->gateway->configured() || $this->gateway->driver() !== 'native') {
            throw new RuntimeException('BLOG_CONNECTOR_UNCONFIGURED');
        }
        $job = DB::transaction(function () use ($id, $actor, $review): BlogPublication {
            $job = BlogPublication::query()->lockForUpdate()->findOrFail($id);
            $this->assertTarget($job);
            if ($job->provider !== 'native' || $job->status !== 'scheduled' || $job->decision !== 'new'
                || $job->review_hash !== $review || ! $job->wordpress_post_id) {
                throw new RuntimeException('BLOG_CANCEL_REVIEW');
            }
            $due = strtotime((string) $job->scheduled_at_utc);
            if (! $due || $due < time() + 120) {
                throw new RuntimeException('BLOG_CANCEL_TOO_LATE');
            }
            $job->update(['status' => 'canceling', 'error_code' => null, 'decided_by' => $actor, 'decided_at' => now()]);
            $this->auditDecision($actor, 'cancel-requested', $job, 'scheduled');

            return $job;
        });
        try {
            $result = $this->gateway->cancelScheduled($job->job_key, $job->wordpress_post_id, gmdate('Y-m-d H:i:s', strtotime((string) $job->scheduled_at_utc)));
            if (($result['post_id'] ?? null) !== $job->wordpress_post_id || ($result['status'] ?? null) !== 'draft'
                || ! $this->gateway->safePostUrl($result['url'] ?? null)) {
                throw new RuntimeException('BLOG_CANCEL_UNKNOWN');
            }
            DB::transaction(function () use ($job, $actor, $result): void {
                $current = BlogPublication::query()->lockForUpdate()->findOrFail($job->id);
                if ($current->status !== 'canceling') {
                    throw new RuntimeException('BLOG_CANCEL_UNKNOWN');
                }
                $current->update(['status' => 'cancelled', 'provider_status' => 'draft', 'wordpress_url' => $result['url'], 'error_code' => null]);
                $this->auditDecision($actor, 'cancel-confirmed', $current, 'canceling');
            });
        } catch (\Throwable $e) {
            $code = $this->safeCode($e);
            $knownNoWrite = in_array($code, ['BLOG_CANCEL_REVIEW', 'BLOG_CANCEL_TOO_LATE', 'BLOG_BUSY', 'BLOG_AUTHOR_INVALID'], true);
            DB::transaction(function () use ($job, $actor, $code, $knownNoWrite): void {
                $current = BlogPublication::query()->lockForUpdate()->findOrFail($job->id);
                if ($current->status !== 'canceling') {
                    return;
                }
                $current->update(['status' => $knownNoWrite ? 'scheduled' : 'cancel_unknown',
                    'error_code' => $knownNoWrite ? $code : 'BLOG_CANCEL_UNKNOWN']);
                $this->auditDecision($actor, 'cancel-unconfirmed', $current, 'canceling');
            });
            throw new RuntimeException($knownNoWrite ? $code : 'BLOG_CANCEL_UNKNOWN');
        }
    }

    public function drain(): void
    {
        if (! $this->configured()) {
            return;
        }
        BlogPublication::query()->where('status', 'canceling')->where('updated_at', '<', now()->subMinutes(10))
            ->update(['status' => 'cancel_unknown', 'error_code' => 'BLOG_CANCEL_UNKNOWN']);
        BlogPublication::query()->where('status', 'category_updating')->where('updated_at', '<', now()->subMinutes(10))
            ->update(['status' => 'category_unknown', 'error_code' => 'BLOG_CATEGORY_UPDATE_UNKNOWN']);
        BlogPublication::query()->where('status', 'importing')->where('updated_at', '<', now()->subMinutes(15))
            ->update(['status' => 'import_failed', 'error_code' => 'BLOG_IMPORT_FAILED']);
        BlogPublication::query()->where('status', 'submitting')->where('updated_at', '<', now()->subMinutes(10))
            ->update(['status' => 'unknown', 'error_code' => 'BLOG_PROVIDER_UNKNOWN']);
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $ids = BlogPublication::query()->where(fn ($q) => $q->where('status', 'ready')
            ->orWhere(fn ($q) => $q->where('status', 'queued_overwrite')->where('scheduled_at_utc', '<=', $now)))
            ->orderByRaw("case when status = 'queued_overwrite' then 0 else 1 end")->orderBy('id')->limit(3)->pluck('id');
        foreach ($ids as $id) {
            $this->process((int) $id);
        }
        BlogPublication::query()->where(fn ($q) => $q->where(fn ($q) => $q->where('status', 'unknown')->where('updated_at', '<', now()->subMinutes(5)))
            ->orWhere(fn ($q) => $q->where('status', 'scheduled')->where('scheduled_at_utc', '<=', $now)))
            ->orderBy('updated_at')->limit(20)->get()->each(fn ($job) => $this->reconcile($job));
    }

    private function process(int $id): void
    {
        $candidate = BlogPublication::query()->findOrFail($id);
        $newSlot = $candidate->status === 'ready' && $candidate->decision === 'new' && $candidate->scheduled_at_utc === null;
        $remoteDays = [];
        if ($newSlot) {
            try {
                $this->assertTarget($candidate);
                if ($candidate->provider === 'native') {
                    $remoteDays = $this->native->occupiedCalendarDays(new DateTimeImmutable('now'));
                }
            } catch (\Throwable $e) {
                $changes = $this->safeCode($e) === 'BLOG_TARGET_CHANGED'
                    ? ['status' => 'review_required', 'error_code' => 'BLOG_TARGET_CHANGED']
                    : ['error_code' => 'BLOG_CALENDAR_UNAVAILABLE'];
                BlogPublication::query()->whereKey($id)->where('status', 'ready')->whereNull('scheduled_at_utc')->update($changes);

                return;
            }
        }

        $job = DB::transaction(function () use ($id, $candidate, $newSlot, $remoteDays) {
            if ($newSlot) {
                // Serialize allocations across web/worker instances. No provider I/O while locked.
                $this->lockCalendar($candidate->target_host);
            }
            $job = BlogPublication::query()->lockForUpdate()->findOrFail($id);
            if (! in_array($job->status, ['ready', 'queued_overwrite'], true)) {
                return null;
            }
            if ($newSlot && ($job->status !== 'ready' || $job->decision !== 'new' || $job->scheduled_at_utc !== null)) {
                return null;
            }
            if ($newSlot) {
                // Do not jump an earlier eligible submission, including imports still in progress.
                // Jobs blocked on human review are not eligible; existing explicit dates never move.
                $earlier = BlogPublication::query()->where('target_host', $job->target_host)->where('provider', $job->provider)
                    ->where('id', '<', $id)->whereNull('scheduled_at_utc')
                    ->where(fn ($q) => $q->where('status', 'importing')
                        ->orWhere(fn ($q) => $q->where('status', 'ready')->where('decision', 'new')))->exists();
                if ($earlier) {
                    return null;
                }
                $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
                $dates = BlogPublication::query()->where('target_host', $job->target_host)
                    ->where('scheduled_at_utc', '>=', $now->modify('-1 day')->format('Y-m-d\TH:i:s\Z'))
                    ->whereNotIn('status', ['cancelled', 'abandoned', 'import_failed'])
                    ->pluck('scheduled_at_utc')->map(fn ($date) => BlogPublishingTime::localDay($date))->all();
                try {
                    $job->scheduled_at_utc = BlogPublishingTime::nextAvailable($now, [...$dates, ...$remoteDays]);
                } catch (RuntimeException $e) {
                    $job->update(['error_code' => $e->getMessage()]);

                    return null;
                }
            }
            $due = strtotime((string) $job->scheduled_at_utc);
            $overwriteLive = $job->status === 'queued_overwrite';
            if ($overwriteLive && $due > time()) {
                return null;
            }
            if (! $due || ($overwriteLive ? $due < time() - 300 : $due < time() + 120)) {
                $job->update(['status' => 'review_required', 'error_code' => 'BLOG_SCHEDULE_CHANGED']);

                return null;
            }
            $job->update(['status' => 'submitting', 'error_code' => null]);

            return $job;
        });
        if (! $job) {
            return;
        }
        try {
            $this->assertTarget($job);
            $json = Storage::disk('local')->get($this->path($job));
            if (! is_string($json) || ! hash_equals((string) $job->snapshot_hash, hash('sha256', $json))) {
                throw new RuntimeException('BLOG_SNAPSHOT_INVALID');
            }
            $article = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            $input = ['title' => $job->title, 'slug' => $job->slug, 'job_key' => $job->job_key, 'action' => $job->decision,
                'review_hash' => $job->review_hash, 'overwrite_post_id' => $job->overwrite_post_id ?? 0,
                'scheduled_at' => $job->scheduled_at_utc, 'html' => $article['html'], 'seo' => $article['seo'],
                'category' => $article['category'] ?? '', 'tags' => $article['tags'], 'author_id' => (int) config('blog_publishing.author_id'), 'media' => $article['media']];
            if ($job->provider === 'native') {
                $input['daily_calendar'] = $newSlot;
                if (empty($article['category_ids']) || ! is_array($article['category_ids'])) throw new RuntimeException('BLOG_CATEGORY_SELECTION_REQUIRED');
                $input['category_ids'] = $article['category_ids'];
            }
            if (! $job->attempt_key) {
                throw new RuntimeException('BLOG_SNAPSHOT_INVALID');
            }
            $key = 'blog:'.$job->job_key.':'.$job->attempt_key;
            $data = $this->gateway->publish($input, $key);
            if (! is_int($data['post_id'] ?? null) || $data['post_id'] < 1) {
                throw new RuntimeException('BLOG_PROVIDER_UNKNOWN');
            }
            $job->update(['wordpress_post_id' => $data['post_id']]);
            $this->reconcile($job);
        } catch (\Throwable $e) {
            $code = $this->safeCode($e);
            $job->update(['status' => in_array($code, [...self::SafeFailures, 'BLOG_SNAPSHOT_INVALID', 'BLOG_TARGET_CHANGED'], true) ? 'review_required' : 'unknown', 'error_code' => $code]);
        }
    }

    private function reconcile(BlogPublication $job): void
    {
        try {
            $this->assertTarget($job);
            $data = $this->gateway->status($job->job_key, $job->wordpress_post_id ?? 0);
            $id = $data['post_id'] ?? null;
            $state = $data['status'] ?? null;
            if (! is_int($id) || $id < 1 || ($job->wordpress_post_id && $job->wordpress_post_id !== $id)
                || ! in_array($state, ['future', 'publish'], true) || ! $this->gateway->safePostUrl($data['url'] ?? null)) {
                throw new RuntimeException('BLOG_PROVIDER_UNKNOWN');
            }
            $liveOverwrite = $job->decision === 'overwrite' && collect($job->matches ?? [])->contains(fn ($row) => $row['post_id'] === $job->overwrite_post_id && $row['status'] === 'publish');
            $expectedDate = gmdate('Y-m-d H:i:s', strtotime((string) $job->scheduled_at_utc));
            if ((! $liveOverwrite && ($data['date'] ?? null) !== $expectedDate)
                || ($state === 'publish' && time() < strtotime((string) $job->scheduled_at_utc))
                || ($liveOverwrite && $state !== 'publish')) {
                throw new RuntimeException('BLOG_PROVIDER_UNKNOWN');
            }
            $job->update(['wordpress_post_id' => $id, 'wordpress_url' => $data['url'], 'provider_status' => $state,
                'status' => $state === 'publish' ? 'published' : 'scheduled', 'error_code' => null]);
        } catch (\Throwable $e) {
            $job->update(['status' => 'unknown', 'error_code' => $this->safeCode($e)]);
        }
    }
}
