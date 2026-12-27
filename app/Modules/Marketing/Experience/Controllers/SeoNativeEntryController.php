<?php

namespace App\Modules\Marketing\Experience\Controllers;

use App\Modules\Identity\Application\DealerAccountAccess;
use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class SeoNativeEntryController
{
    public static function allows(mixed $user): bool
    {
        $allowedIds = config('andy-app-access.apps.seo.allowed_erp_ids', []);

        return self::livePolicyReady() && $user instanceof User && $user->is_active
            && is_array($allowedIds) && in_array((string) $user->getKey(), $allowedIds, true)
            && ! DealerAccountAccess::external($user) && $user->can('marketing.view');
    }

    private static function livePolicyReady(): bool
    {
        return config('andy-app-access.enabled') === true
            && config('andy-app-access.private_transport_verified') === true
            && config('andy-app-access.apps.seo.enabled') === true;
    }

    public static function nativeEntryUrl(): ?string
    {
        if (! self::livePolicyReady() || config('seo-native.enabled') !== true || config('seo-native.private_access_verified') !== true) {
            return null;
        }
        $origin = config('seo-native.origin');
        if (! is_string($origin) || ! preg_match('~\Ahttps://([a-z0-9-]+\.[a-z0-9-]+\.ts\.net):10444/?\z~D', $origin, $matches)) {
            return null;
        }
        if (! filter_var($matches[1], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            return null;
        }

        return 'https://'.$matches[1].':10444/';
    }

    public function __invoke(Request $request): Response
    {
        abort_unless(self::allows($request->user()), 403);
        $url = self::nativeEntryUrl();
        abort_if($url === null, 404);

        // ERP is a launch point only. Tailnet and SEO Panel enforce separate identity
        // and site grants. Never forward the ERP cookie, credentials or request URL.
        $headers = [
            'Cache-Control' => 'private, no-store, max-age=0',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow',
        ];
        if ($request->header('X-Inertia')) {
            return response('', 409, $headers + ['X-Inertia-Location' => $url]);
        }

        return redirect()->away($url, 302, $headers);
    }
}
