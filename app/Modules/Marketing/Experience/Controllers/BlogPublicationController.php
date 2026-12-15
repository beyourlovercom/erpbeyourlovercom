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
            'status' => ['nullable', Rule::in(['importing', 'import_failed', 'needs_review', 'review_required', 'ready', 'queued_overwrite', 'submitting', 'scheduled', 'published', 'abandoned', 'canceling', 'cancelled', 'cancel_unknown', 'unknown'])],
            'per_page' => ['nullable', 'integer', Rule::in([20, 50, 100])],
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

        return Inertia::render('Marketing/BlogPublishing', [
            'configured' => $service->configured(),
            'canOperate' => $request->user()->can('marketing.operate'),
            'filters' => ['search' => $search, 'status' => $status],
            'counts' => $counts,
            'jobs' => $query->with('submitter:id,name')->latest('id')->paginate((int) ($filters['per_page'] ?? 50), ['id', 'source_url', 'target_host', 'provider', 'title', 'slug', 'status', 'review_hash', 'matches', 'decision', 'scheduled_at_utc', 'wordpress_url', 'wordpress_post_id', 'error_code', 'created_at', 'submitted_by', 'decided_by', 'decided_at'])->withQueryString(),
        ]);
    }

    public function store(Request $request, BlogPublicationService $service): RedirectResponse
    {
        $data = $request->validate(['source_url' => ['required', 'string', 'max:512'], 'cover' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:3072']]);
        try {
            $job = $service->submit((int) $request->user()->id, $data['source_url'], (string) file_get_contents($request->file('cover')->getRealPath()));

            return back()->with('success', 'Blog job #'.$job->id.' recorded: '.$job->status);
        } catch (\Throwable) {
            return back()->with('error', 'BLOG_SUBMISSION_INVALID');
        }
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
