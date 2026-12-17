<?php

namespace App\Modules\Identity\Application;

use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Support\Facades\DB;

final class ExmailAccess
{
    public const ENTRIES = [
        'andy' => 'andy', 'hiko' => 'hiko', 'pr' => 'pr',
        'support' => 'support', 'newsletter' => 'newsletter',
        'vita' => 'support', 'greta' => 'support',
    ];

    public function isStaff(User $user): bool
    {
        return $user->is_active && ! DealerAccountAccess::external($user);
    }

    public function isAdmin(User $user): bool
    {
        return $this->isStaff($user) && $user->can('system.permissions.manage');
    }

    public function entriesFor(User $user): array
    {
        abort_unless($this->isStaff($user), 403);
        $entries = $this->isAdmin($user) ? self::ENTRIES : array_intersect_key(
            self::ENTRIES,
            array_fill_keys(DB::table('exmail_staff_bindings')->where('user_id', $user->getKey())->pluck('entry')->all(), true)
        );

        // Temporary isolated R5 pilot. Hard-disabled in production, and assigned
        // by an exact existing ERP ID, never by route, address, or browser input.
        $uatUser = config('byl_mail_center.exmail_uat_andy_user_id');
        if (app()->environment(['local', 'testing'])
            && config('byl_mail_center.exmail_uat_andy_aliases') === true
            && (is_int($uatUser) || is_string($uatUser))
            && preg_match('/^[1-9][0-9]*$/D', (string) $uatUser)
            && (string) $user->getKey() === (string) $uatUser
            && isset($entries['andy'])) {
            foreach (['vita', 'greta'] as $alias) {
                $entries[$alias] = 'andy';
            }
        }

        return $entries;
    }

    public function sourceFor(User $user, string $entry): string
    {
        abort_unless(isset(self::ENTRIES[$entry]), 404);
        $source = $this->entriesFor($user)[$entry] ?? null;
        abort_unless($source !== null, 403);

        return $source;
    }
}
