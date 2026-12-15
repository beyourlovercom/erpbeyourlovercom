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

        return Inertia::render('Marketing/BlogPublishing', [
            'configured' => $service->configured(),
            'canOperate' => $request->user()->can('marketing.operate'),
            'jobs' => $query->latest('id')->paginate(20, ['id', 'source_url', 'target_host', 'provider', 'title', 'slug', 'status', 'review_hash', 'matches', 'decision', 'scheduled_at_utc', 'wordpress_url', 'error_code', 'created_at', 'decided_by', 'decided_at']),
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
