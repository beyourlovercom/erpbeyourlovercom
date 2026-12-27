<?php

namespace App\Modules\Traffic\Experience\Controllers;

use App\Modules\Identity\Application\DealerAccountAccess;
use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class AnalyticsEntryController
{
    public static function allows(mixed $user): bool
    {
        return $user instanceof User && $user->is_active
            && ! DealerAccountAccess::external($user) && $user->can('marketing.view');
    }

    public function __invoke(Request $request): Response
    {
        abort_unless(self::allows($request->user()), 403);
        if ($request->header('X-Inertia')) {
            return response('', 409, ['X-Inertia-Location' => '/ana', 'Cache-Control' => 'private, no-store']);
        }

        // This is deliberately an independent document, not an ERP workspace tab.
        // No raw events, synthetic business values, external URLs or credentials.
        $html = file_get_contents(resource_path('content/analytics/andy-analytics-workspace.html'));
        abort_unless(is_string($html) && preg_match('~<script>(.*?)</script>~s', $html, $script) === 1, 503);
        $hash = base64_encode(hash('sha256', $script[1], true));
        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Robots-Tag' => 'noindex, nofollow',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'Content-Security-Policy' => "default-src 'none'; script-src 'sha256-{$hash}'; style-src 'unsafe-inline'; img-src data:; connect-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'",
        ]);
    }
}
