<?php

namespace App\Modules\Marketing\Experience\Controllers;

use App\Modules\Marketing\Application\Blog\BlogPublicationService;
use App\Modules\Marketing\Infrastructure\Models\BlogPublication;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class BlogPublicationController
{
    public function index(Request $request, BlogPublicationService $service): Response
    {
        $query = BlogPublication::query();
        if (! $request->user()->can('system.permissions.manage')) {
            $query->where('submitted_by', $request->user()->id);
        }

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:200'],
            'status' => ['nullable', Rule::in(['importing', 'import_failed', 'editorial_review', 'needs_review', 'review_required', 'ready', 'queued_overwrite', 'submitting', 'scheduled', 'published', 'abandoned', 'canceling', 'cancelled', 'cancel_unknown', 'category_updating', 'category_unknown', 'unknown'])],
            'per_page' => ['nullable', 'integer', Rule::in([20, 50, 100])],
            'review' => ['nullable', 'integer', 'min:1'],
        ]);
        $search = trim($filters['search'] ?? '');
        $status = $filters['status'] ?? '';
        $counts = (clone $query)->selectRaw('status, count(*) as aggregate')->groupBy('status')->pluck('aggregate', 'status');
        if ($search !== '') {
            $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
            $query->where(function ($q) use ($like, $search) {
                foreach (['title', 'slug', 'source_url'] as $field) {
                    $q->orWhereRaw($field." LIKE ? ESCAPE '!'", [$like]);
                }
                $id = preg_replace('/^(?:WP\s*#?|#)\s*/i', '', $search);
                if (preg_match('/^[0-9]{1,10}$/D', $id)) {
                    $q->orWhere('id', (int) $id)->orWhere('wordpress_post_id', (int) $id);
                }
            });
        }
        if ($status !== '') {
            $query->where('status', $status);
        }

        $jobs = $query->with('submitter:id,name')->latest('id')->paginate((int) ($filters['per_page'] ?? 50), ['id', 'job_key', 'snapshot_hash', 'source_url', 'target_host', 'provider', 'title', 'slug', 'status', 'review_hash', 'matches', 'decision', 'scheduled_at_utc', 'wordpress_url', 'wordpress_post_id', 'error_code', 'created_at', 'submitted_by', 'decided_by', 'decided_at'])->withQueryString();
        $jobs->getCollection()->each(function ($job) use ($service): void {
            $job->setAttribute('category_selection', $service->categorySelection($job));
            $job->makeHidden(['job_key', 'snapshot_hash']);
        });

        $editorial = null;
        $editorialError = null;
        if (isset($filters['review'])) {
            abort_unless($request->user()->can('marketing.operate'), 403);
            $selected = BlogPublication::query()->whereKey($filters['review'])->firstOrFail();
            $this->owner($request, $selected);
            if ($selected->status === 'editorial_review') {
                try { $editorial = $service->editorialReview($selected); }
                catch (\Throwable) { $editorialError = '无法读取审核资料，请返回发布记录重试。'; }
            }
        }

        return Inertia::render('Marketing/BlogPublishing', [
            'editorial' => $editorial,
            'editorialError' => $editorialError,
            'native' => $service->native(),
            'configured' => $service->configured(),
            'canOperate' => $request->user()->can('marketing.operate'),
            'filters' => ['search' => $search, 'status' => $status],
            'counts' => $counts,
            'jobs' => $jobs,
        ]);
    }

    public function store(Request $request, BlogPublicationService $service): RedirectResponse
    {
        $data = $request->validate(['source_url' => ['required', 'string', 'max:512'], 'cover' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:3072'], 'category_ids' => ['nullable', 'array', 'max:100'], 'category_ids.*' => ['integer', 'min:1', 'distinct']]);
        try {
            $job = $service->submit((int) $request->user()->id, $data['source_url'], (string) file_get_contents($request->file('cover')->getRealPath()), humanReview: true);

            if ($job->status === 'editorial_review') {
                return redirect()->route('marketing.blog-publishing', ['review' => $job->id]);
            }

            return back()->with('success', 'Blog job #'.$job->id.' recorded: '.$job->status);
        } catch (\Throwable) {
            return back()->with('error', 'BLOG_SUBMISSION_INVALID');
        }
    }

    private function owner(Request $request, BlogPublication $job): void
    {
        abort_unless($job->submitted_by === (int) $request->user()->id || $request->user()->can('system.permissions.manage'), 403);
    }

    public function editorialCover(Request $request, BlogPublication $blogPublication, BlogPublicationService $service): \Symfony\Component\HttpFoundation\Response
    {
        $this->owner($request, $blogPublication);
        try { [$bytes, $mime] = $service->editorialCover($blogPublication); }
        catch (\Throwable) { abort(404); }
        return response($bytes)->header('Content-Type', $mime)->header('Cache-Control', 'private, no-store')->header('X-Content-Type-Options','nosniff');
    }

    public function confirmEditorial(Request $request, BlogPublication $blogPublication, BlogPublicationService $service): RedirectResponse
    {
        $this->owner($request, $blogPublication);
        $data = $request->validate([
            'revision' => ['required','string','size:64','regex:/^[a-f0-9]{64}$/D'],
            'title' => ['required','string','max:200','not_regex:/[\x00-\x1F\x7F]/'],
            'seo_title' => ['required','string','max:200','not_regex:/[\x00-\x1F\x7F]/'],
            'slug' => ['required','string','max:180','regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/D'],
            'tags' => ['required','array','min:1','max:50'], 'tags.*' => ['required','string','max:100','distinct:ignore_case'],
            'category_ids' => [Rule::requiredIf($blogPublication->provider === 'native'),'array','max:100'],
            'category_ids.*' => ['required','integer','min:1','distinct'],
            'category_hint' => ['nullable','string','max:300'],
        ]);
        try {
            $state = $service->confirmEditorial($blogPublication->id, (int) $request->user()->id, $data);
            return redirect()->route('marketing.blog-publishing')->with('success', $state === 'ready'
                ? '已确认，等待提交 WordPress 排期。'
                : '已保存审核内容。重复或 SEO 检查尚未通过，请在发布记录中继续处理。');
        } catch (\Throwable $e) {
            return redirect()->route('marketing.blog-publishing', ['review' => $blogPublication->id])
                ->withErrors(['editorial' => preg_match('/^[A-Z][A-Z0-9_]{2,79}$/D', $e->getMessage()) ? $e->getMessage() : 'BLOG_REVIEW_STALE']);
        }
    }

    public function categories(BlogPublicationService $service): \Illuminate\Http\JsonResponse
    {
        try {
            $categories = array_map(static function (array $category): array {
                $name = html_entity_decode($category['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $label = trim(preg_replace('/[\p{Cc}\x{FFFD}]+/u', ' ', $name) ?? '');
                return $category + ['label' => $label !== '' ? $label : '分类 #'.$category['id']];
            }, $service->categories());

            return response()->json(['categories' => $categories]);
        } catch (\Throwable) {
            return response()->json(['error' => 'BLOG_CATEGORY_LOOKUP_FAILED'], 503);
        }
    }

    public function currentCategories(Request $request, BlogPublication $blogPublication, BlogPublicationService $service): \Illuminate\Http\JsonResponse
    {
        abort_unless($blogPublication->submitted_by === (int) $request->user()->id || $request->user()->can('system.permissions.manage'), 403);
        try {
            return response()->json(['category_ids' => $service->currentCategories($blogPublication)]);
        } catch (\Throwable) {
            return response()->json(['error' => 'BLOG_REVIEW_STALE'], 409);
        }
    }

    public function updateCategories(Request $request, BlogPublication $blogPublication, BlogPublicationService $service): RedirectResponse
    {
        abort_unless($blogPublication->submitted_by === (int) $request->user()->id || $request->user()->can('system.permissions.manage'), 403);
        $data = $request->validate(['category_ids' => ['required', 'array', 'min:1', 'max:100'], 'category_ids.*' => ['required', 'integer', 'min:1', 'distinct'], 'expected_category_ids' => ['nullable', 'array', 'min:1', 'max:100'], 'expected_category_ids.*' => ['integer', 'min:1', 'distinct']]);
        try {
            $service->updateCategories($blogPublication->id, (int) $request->user()->id, array_map('intval', $data['category_ids']), isset($data['expected_category_ids']) ? array_map('intval', $data['expected_category_ids']) : null);
            return back()->with('success', '分类已更新，原定发布时间保持不变。');
        } catch (\Throwable $e) {
            return back()->with('error', preg_match('/^[A-Z][A-Z0-9_]{2,79}$/D', $e->getMessage()) ? $e->getMessage() : 'BLOG_CATEGORY_LOOKUP_FAILED');
        }
    }

    public function reconcileLinks(Request $request, BlogPublication $blogPublication, BlogPublicationService $service): RedirectResponse
    {
        abort_unless($blogPublication->submitted_by === (int) $request->user()->id || $request->user()->can('system.permissions.manage'), 403);
        try {
            $service->reconcileLinks($blogPublication->id, (int) $request->user()->id);
            return back()->with('success', '文章链接已回读核验。');
        } catch (\Throwable $e) {
            return back()->with('error', preg_match('/^[A-Z][A-Z0-9_]{2,79}$/D', $e->getMessage()) ? $e->getMessage() : 'BLOG_PROVIDER_UNKNOWN');
        }
    }

    public function reconcileLinksBatch(Request $request, BlogPublicationService $service): \Illuminate\Http\JsonResponse
    {
        $data = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:20'], 'ids.*' => ['required', 'integer', 'distinct']]);
        $jobs = BlogPublication::query()->whereIn('id', $data['ids'])->get()->keyBy('id');
        foreach ($data['ids'] as $id) {
            $job = $jobs->get($id);
            abort_unless($job && ($job->submitted_by === (int) $request->user()->id || $request->user()->can('system.permissions.manage')), 403);
        }
        $results = [];
        foreach ($data['ids'] as $id) {
            try { $service->reconcileLinks((int) $id, (int) $request->user()->id); $results[$id] = 'verified'; }
            catch (\Throwable) { $results[$id] = 'not_verified'; }
        }
        return response()->json(['results' => $results]);
    }

    public function decide(Request $request, BlogPublication $blogPublication, BlogPublicationService $service): RedirectResponse
    {
        abort_unless($blogPublication->submitted_by === (int) $request->user()->id || $request->user()->can('system.permissions.manage'), 403);
        $data = $request->validate([
            'action' => ['required', Rule::in(['new', 'overwrite', 'abandon', 'refresh', 'cancel'])],
            'review_hash' => ['nullable', 'string', 'size:64'],
            'slug' => ['nullable', 'string', 'max:180', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/D'],
            'target_post_id' => ['nullable', 'integer', 'min:1'],
        ]);
        try {
            $service->resolve($blogPublication->id, (int) $request->user()->id, $data['action'], $data['review_hash'] ?? null, $data['slug'] ?? null, isset($data['target_post_id']) ? (int) $data['target_post_id'] : null);

            return back()->with('success', 'Blog decision recorded.');
        } catch (\Throwable $e) {
            return back()->with('error', preg_match('/^[A-Z][A-Z0-9_]{2,79}$/D', $e->getMessage()) ? $e->getMessage() : 'BLOG_DECISION_INVALID');
        }
    }
}
