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

final class ImportCountryCarrierRulesManualCommand extends Command
{
    protected $signature = 'guides:import-country-carrier-rules-manual {--actor-id= : Active ERP user with guides.manage} {--apply : Explicitly create or safely update the canonical guide}';

    protected $description = 'Preview or publish the versioned country carrier rules manual; upgrade only the exact prior canonical version; preserve edited or unpublished articles.';

    private const SLUG = 'country-carrier-rules-v1';

    private const TITLE = '国家/地区承运商规则操作指南';

    private const SUMMARY = '查看国内及海外仓规则，维护国家、州省及邮编匹配规则。';

    private const V11_SUMMARY = '查看已有国内及海外仓规则，维护中国工厂的国家/地区特殊承运商规则。';

    private const V11_BODY_SHA256 = '96875c22118f0bbbb2a7b53e4d08c3f083c067f93af02e858eb52c6212771b13';

    private const PRIOR_SUMMARY = '维护国内发货的国家/地区特殊承运商规则。';

    private const PRIOR_BODY_SHA256 = '5530956c0534dd1d07dbe54bb42815990d52551e0d84003b1caaeb6d2b78433b';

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
                $this->line(match ($status) { 'missing' => 'DRY RUN: would create and publish one guide.', 'upgrade' => 'DRY RUN: would update exact prior guide.', default => 'DRY RUN: unchanged; already published.' });

                return self::SUCCESS;
            }
            $status = DB::transaction(function () use ($data, $service, $actor): string {
                $matches = $this->matchingGuides(true);
                $status = $this->inspectExisting($matches, $data);
                if ($status === 'unchanged') {
                    return $status;
                }
                if ($status === 'upgrade') {
                    $service->updateGuide($matches->first(), ['summary' => $data['summary'], 'markdown_body' => $data['markdown_body']], $actor, AuditSource::InternalSystem);
                    return 'upgraded';
                }
                $guide = $service->createGuide($data, $actor, AuditSource::InternalSystem);
                if ($guide->slug !== self::SLUG) {
                    throw new RuntimeException('Canonical slug collision; no changes committed.');
                }
                $service->setGuidePublished($guide, true, $actor, AuditSource::InternalSystem);

                return 'created';
            });
            $this->info(match ($status) { 'created' => 'CREATED AND PUBLISHED: '.self::SLUG, 'upgraded' => 'UPDATED AND PUBLISHED: '.self::SLUG, default => 'UNCHANGED: already published.' });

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
            || filled($guide->video_url)) {
            throw new RuntimeException('Existing, edited, unpublished or duplicate article detected; no changes. Review manually.');
        }

        if ($guide->summary === $data['summary'] && $guide->markdown_body === $data['markdown_body']) {
            return 'unchanged';
        }
        if (($guide->summary === self::PRIOR_SUMMARY && hash('sha256', $guide->markdown_body) === self::PRIOR_BODY_SHA256)
            || ($guide->summary === self::V11_SUMMARY && hash('sha256', $guide->markdown_body) === self::V11_BODY_SHA256)) {
            return 'upgrade';
        }
        throw new RuntimeException('Existing, edited, unpublished or duplicate article detected; no changes. Review manually.');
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
        $expected = ['/assets/guides/help-center-v1/country-carrier-rules-v12.png'];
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
