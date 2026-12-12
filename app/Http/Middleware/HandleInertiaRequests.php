<?php

namespace App\Http\Middleware;

use App\Modules\Identity\Application\DealerAccountAccess;
use App\Modules\Logistics\Application\TrackingLinkRules;
use App\Modules\NotificationCenter\Application\NotificationCenterProjector;
use App\Modules\Shell\Application\ErpShellNavigation;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function share(Request $request): array
    {
        $user = $request->user();
        if (DealerAccountAccess::external($user)) {
            return [...parent::share($request), 'auth' => ['user' => $user->only(['id', 'name'])], 'shellNavigation' => [], 'notificationCenter' => ['unread_count' => 0, 'items' => []], 'workspaceKeepAlivePilot' => false, 'workspaceKeepAliveExpanded' => false];
        }
        $flash = [
            'success' => $request->session()->get('success'),
            'error' => $request->session()->get('error'),
            'warning' => $request->session()->get('warning'),
            'info' => $request->session()->get('info'),
            'confirm_required' => $request->session()->get('confirm_required'),
            'evidence_id' => $request->session()->get('evidence_id'),
        ];
        $hasFeedback = collect($flash)->contains(fn ($value): bool => is_string($value) && trim($value) !== '');
        $workspaceProduction = app()->environment('production') && config('workspace_keepalive.production_enabled') === true;
        $workspacePilot = $user !== null && ($workspaceProduction || (app()->environment(['local', 'testing', 'local-migration']) && config('workspace_keepalive.pilot') === true));

        return [
            ...parent::share($request),
            'auth' => ['user' => $user?->only(['id', 'name', 'email'])],
            'canManageDealerWoo' => fn () => $user && $user->can('system.permissions.manage'),
            'workspaceKeepAlivePilot' => Inertia::always($workspacePilot),
            'workspaceKeepAliveExpanded' => Inertia::always($workspacePilot && ($workspaceProduction || config('workspace_keepalive.expanded') === true)),
            'workspaceKeepAliveLease' => Inertia::always(fn () => $workspacePilot ? [
                'scope' => hash_hmac('sha256', $request->session()->getId().'|'.$user->workspacePermissionFingerprint(), (string) config('app.key')),
                'issuedAt' => (int) floor(microtime(true) * 1000),
                'full' => ! $request->headers->has('X-Inertia-Partial-Data') && ! $request->headers->has('X-Inertia-Partial-Except'),
            ] : null),
            // Only execute shared shell queries when Inertia actually requests these props.
            // Partial reloads of a table/order must not re-query navigation and notifications.
            'trackingRules' => fn () => $user ? TrackingLinkRules::forBrowser() : [],
            'shellNavigation' => fn () => $user ? app(ErpShellNavigation::class)->for($user) : [],
            'notificationCenter' => fn () => $user ? app(NotificationCenterProjector::class)->summary($user) : ['unread_count' => 0, 'items' => []],
            'flash' => [
                'feedback_id' => $hasFeedback ? (string) Str::uuid() : null,
                ...$flash,
            ],
        ];
    }
}
