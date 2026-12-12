<?php

namespace App\Modules\Orders\Application;

use App\Modules\Identity\Application\DealerAccountAccess;
use App\Modules\Identity\Application\DealerWorkspaceRegistry;
use App\Modules\Orders\Infrastructure\Models\OrderCollaborationPartner;

final class ChunyiWorkspaceAccess
{
    // An explicit external role, not the super-admin's implicit permission set.
    public const ROLE = 'dealer_external';

    public static function external($user): bool
    {
        return (DealerAccountAccess::workspace($user)['key'] ?? null) === DealerWorkspaceRegistry::requestKey();
    }

    public static function authorize($user): void
    {
        if (DealerAccountAccess::external($user)) {
            abort_unless(self::external($user) && $user->is_active, 403);

            return;
        }
        abort_unless($user && $user->is_active && (self::external($user) || ($user->can('orders.view') && ! KolOrderAccessScope::isKolOnly($user))), 403);
    }

    public static function partner(): OrderCollaborationPartner
    {
        return OrderCollaborationPartner::where('code', DealerWorkspaceRegistry::get(DealerWorkspaceRegistry::requestKey())['partner'])->where('is_active', true)->firstOrFail();
    }
}
