<?php

namespace App\Modules\Marketing\Application;

use App\Modules\Identity\Application\DealerAccountAccess;
use App\Modules\Identity\Infrastructure\Models\User;

/** Reuse the existing verified ERP-to-native boundary for both launch modes. */
final class SeoNativeAccess
{
    public static function allows(mixed $user): bool
    {
        $allowedIds = config('andy-app-access.apps.seo.allowed_erp_ids', []);

        return self::livePolicyReady() && $user instanceof User && $user->is_active
            && is_array($allowedIds) && in_array((string) $user->getKey(), $allowedIds, true)
            && ! DealerAccountAccess::external($user) && $user->can('marketing.view');
    }

    public static function livePolicyReady(): bool
    {
        return config('andy-app-access.enabled') === true
            && config('andy-app-access.private_transport_verified') === true
            && config('andy-app-access.apps.seo.enabled') === true;
    }
}
