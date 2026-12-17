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
        if ($this->isAdmin($user)) {
            return self::ENTRIES;
        }

        $entries = DB::table('exmail_staff_bindings')->where('user_id', $user->getKey())->pluck('entry')->all();

        return array_intersect_key(self::ENTRIES, array_fill_keys($entries, true));
    }

    public function sourceFor(User $user, string $entry): string
    {
        abort_unless(isset(self::ENTRIES[$entry]), 404);
        $source = $this->entriesFor($user)[$entry] ?? null;
        abort_unless($source !== null, 403);

        return $source;
    }
}
