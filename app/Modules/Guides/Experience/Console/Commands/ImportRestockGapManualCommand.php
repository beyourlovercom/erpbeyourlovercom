<?php

namespace App\Modules\Guides\Experience\Console\Commands;

use App\Modules\Audit\Application\AuditSource;
use App\Modules\Guides\Application\KnowledgeBaseService;
use App\Modules\Guides\Infrastructure\Models\GuideArticle;
use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class ImportRestockGapManualCommand extends Command
{
    protected $signature = 'guides:import-restock-gap-manual {--actor-id= : Active ERP user with guides.manage} {--apply : Explicitly create and publish the missing canonical guide}';
    protected $description = 'Preview or publish the versioned restock gap manual; never overwrite existing or unpublished articles.';

    private const SLUG = 'restock-gap-v1';
    private const TITLE = '补货断档预警操作指南';
    private const SUMMARY = '库存风险、运营静默、异常重新提醒及预计上架日期。';

    public function handle(KnowledgeBaseService $service): int
    {
        $actorId = (string) $this->option('actor-id');
        $actor = ctype_digit($actorId) ? User::query()->find($actorId) : null;
        if (! $actor || ! $actor->is_active || ! $actor->can('guides.manage')) {
            $this->error('An active guides.manage actor is required.');
            return self::FAILURE;
        }
        try {
            $data = $this->validatedContent();
            if (! $this->option('apply')) {
                $status = $this->inspectExisting($this->matchingGuides(), $data);
                $this->line($status === 'missing' ? 'DRY RUN: would create and publish one guide.' : 'DRY RUN: unchanged; already published.');
                return self::SUCCESS;
            }
            $status = DB::transaction(function () use ($data, $service, $actor): string {
                $status = $this->inspectExisting($this->matchingGuides(true), $data);
                if ($status === 'unchanged') {
                    return $status;
                }
                $guide = $service->createGuide($data, $actor, AuditSource::InternalSystem);
                if ($guide->slug !== self::SLUG) {
                    throw new RuntimeException('Canonical slug collision; no changes committed.');
                }
                $service->setGuidePublished($guide, true, $actor, AuditSource::InternalSystem);
                return 'created';
            });
            $this->info($status === 'created' ? 'CREATED AND PUBLISHED: '.self::SLUG : 'UNCHANGED: already published.');
            return self::SUCCESS;
        } catch (QueryException) {
            $this->error('Database conflict or failure; no import changes committed. Inspect before retry.');
            return self::FAILURE;
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());
            return self::FAILURE;
        }
    }

    private function matchingGuides(bool $lock = false): Collection
    {
        $query = GuideArticle::query()->where(function ($query): void {
            $query->where('slug', self::SLUG)
                ->orWhere('slug', 'like', self::SLUG.'-%')
                ->orWhere('title', self::TITLE);
        });
        return ($lock ? $query->lockForUpdate() : $query)->get();
    }

    private function inspectExisting(Collection $matches, array $data): string
    {
        if ($matches->isEmpty()) {
            return 'missing';
        }
        $guide = $matches->first();
        if ($matches->count() !== 1 || $guide->slug !== self::SLUG
            || $guide->status !== 'published' || ! $guide->published_at || $guide->published_at->isFuture()
            || $guide->title !== $data['title'] || $guide->content_type !== $data['content_type']
            || $guide->summary !== $data['summary'] || $guide->markdown_body !== $data['markdown_body']
            || filled($guide->video_url)) {
            throw new RuntimeException('Existing, edited, unpublished or duplicate article detected; no changes. Review manually.');
        }
        return 'unchanged';
    }

    private function validatedContent(): array
    {
        $source = resource_path('content/manuals/'.self::SLUG.'.md');
        if (! is_file($source) || ! is_readable($source)) {
            throw new RuntimeException('Versioned manual source missing.');
        }
        $body = file_get_contents($source);
        if (! is_string($body) || trim($body) === '') {
            throw new RuntimeException('Versioned manual source empty.');
        }
        preg_match_all('~!\[[^\]]*\]\(([^)]+)\)~', $body, $images);
        $expected = ['/assets/guides/restock-gap-v1/01-workbench.png', '/assets/guides/restock-gap-v1/02-confirm.png', '/assets/guides/restock-gap-v1/03-following.png', '/assets/guides/restock-gap-v1/04-reopened.png'];
        $actual = $images[1];
        sort($expected);
        sort($actual);
        if ($actual !== $expected) {
            throw new RuntimeException('Manual image manifest mismatch.');
        }
        foreach ($expected as $asset) {
            $file = public_path(ltrim($asset, '/'));
            $valid = is_file($file) && is_readable($file) && (str_ends_with($asset, '.svg') ? str_contains(file_get_contents($file), '<svg') : ((@getimagesize($file)[2] ?? null) === IMAGETYPE_PNG));
            if (! $valid) {
                throw new RuntimeException('Missing or invalid guide image: '.$asset);
            }
        }
        return ['slug' => self::SLUG, 'title' => self::TITLE, 'content_type' => 'manual', 'summary' => self::SUMMARY, 'markdown_body' => $body];
    }
}
