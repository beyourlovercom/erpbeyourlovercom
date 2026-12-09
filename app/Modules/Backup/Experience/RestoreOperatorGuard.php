<?php

namespace App\Modules\Backup\Experience;

use App\Modules\Backup\Application\RestoreFailure;
use Illuminate\Http\Request;

/**
 * Candidate HTTP-layer guard only; no restore routes are registered.
 * A later one-time grant must also bind actor, session, package and target.
 */
final class RestoreOperatorGuard
{
    public function assertAuthorized(Request $request, bool $fresh = true): int
    {
        if (config('backup.restore.authorization_enabled', false) !== true) {
            throw new RestoreFailure('restore_authorization_disabled');
        }
        $user = $request->user();
        if (! $user || ($user->is_active ?? false) !== true
            || ! $user->can('backup.view') || ! $user->can('backup.manage') || ! $user->can('backup.restore')) {
            throw new RestoreFailure('restore_operator_forbidden');
        }
        if (! $fresh) return (int) $user->getAuthIdentifier();
        $confirmed = $request->hasSession() ? $request->session()->get('auth.password_confirmed_at') : null;
        $now = now()->timestamp;
        if (! is_int($confirmed) || $confirmed > $now || $now - $confirmed > 300) {
            throw new RestoreFailure('restore_password_confirmation_required');
        }
        return (int) $user->getAuthIdentifier();
    }
}

