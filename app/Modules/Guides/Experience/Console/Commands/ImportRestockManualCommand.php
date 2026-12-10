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

final class ImportRestockManualCommand extends Command
{
    protected $signature = 'guides:import-restock-manual {--actor-id= : Active ERP user with guides.manage} {--apply : Explicitly create and publish the missing canonical guide}';
    protected $description = 'Preview or publish the versioned restock manual; never overwrite existing or unpublished articles.';

    private const SLUG = 'independent-restock-v1-v2';
    private const TITLE = '海外仓备货 V1 / V2 图文操作教程';
    private const SUMMARY = 'V1 备货需求、V2 工厂装箱、AI 识别、PI / PL 自动校对、缺货结转与运输跟踪。';
    private const IMAGE_NAMES = [
        '01-start', '02-v1', '03-v1-ready', '04-v2', '05-ai-review', '06-edit-box',
        '07-review', '08-scm', '09-reconciliation', '10-final-pi', '11-carryover',
    ];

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
        $expected = array_map(fn (string $name): string => '/assets/guides/restock-v1-v2/'.$name.'.png', self::IMAGE_NAMES);
        $actual = $images[1];
        sort($expected);
        sort($actual);
        if ($actual !== $expected) {
            throw new RuntimeException('Manual image manifest mismatch.');
        }
        foreach ($expected as $asset) {
            $file = public_path(ltrim($asset, '/'));
            $size = is_file($file) && is_readable($file) ? @getimagesize($file) : false;
            if ($size === false || $size[2] !== IMAGETYPE_PNG) {
                throw new RuntimeException('Missing or invalid guide image: '.$asset);
            }
        }
        return ['slug' => self::SLUG, 'title' => self::TITLE, 'content_type' => 'manual', 'summary' => self::SUMMARY, 'markdown_body' => $body];
    }
}
