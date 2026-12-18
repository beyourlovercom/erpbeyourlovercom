<?php

namespace App\Modules\Identity\Application;

use App\Modules\Identity\Infrastructure\Models\User;

final class SupportTriageAccess
{
    public static function mailbox(): ?string
    {
        $id = (string) config('support_triage.mailbox');

        return config('support_triage.enabled') && preg_match('/^[a-f0-9]{32}$/D', $id) ? $id : null;
    }

    public static function canSwitch(?User $user): bool
    {
        return $user instanceof User && $user->is_active && !DealerAccountAccess::external($user)
            && $user->hasPermission('system.permissions.manage');
    }

    public static function allows(?User $user): bool
    {
        return self::mailbox() !== null && $user instanceof User && $user->is_active
            && ! DealerAccountAccess::external($user)
            && (int) $user->id === config('support_triage.vita_actor_id');
    }
}
