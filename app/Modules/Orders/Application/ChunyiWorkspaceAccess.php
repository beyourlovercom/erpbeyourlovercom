<?php

namespace App\Modules\Orders\Application;

use App\Modules\Orders\Infrastructure\Models\OrderCollaborationPartner;

final class ChunyiWorkspaceAccess
{
    // An explicit external role, not the super-admin's implicit permission set.
    public const ROLE = 'chunyi_external';

    public static function external($user): bool
    {
        return $user && $user->loadMissing('roles')->roles->contains('key', self::ROLE);
    }

    public static function authorize($user): void
    {
        abort_unless($user && $user->is_active && (self::external($user) || ($user->can('orders.view') && ! KolOrderAccessScope::isKolOnly($user))), 403);
    }

    public static function partner(): OrderCollaborationPartner
    {
        return OrderCollaborationPartner::where('code', 'CHUNYI')->where('is_active', true)->firstOrFail();
    }
}
