<?php

namespace App\Modules\Identity\Experience\Controllers;

use App\Modules\Identity\Application\ExmailAccess;
use App\Modules\Identity\Application\ExmailInboxGateway;
use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

final class ExmailController
{
    public function __construct(private ExmailAccess $access, private ExmailInboxGateway $inbox) {}

    private function page(Request $request, array $props)
    {
        return Inertia::render('Identity/Account/ExmailDirectory', $props)
            ->toResponse($request)->header('Cache-Control', 'private, no-store');
    }

    public function index(Request $request)
    {
        return $this->page($request, [
            'entries' => $this->access->entriesFor($request->user()),
            'canManage' => $this->access->isAdmin($request->user()),
        ]);
    }

    public function workspace(Request $request, string $entry)
    {
        $source = $this->access->sourceFor($request->user(), $entry);

        return $this->page($request, compact('entry', 'source'));
    }

    public function data(Request $request, string $entry)
    {
        $source = $this->access->sourceFor($request->user(), $entry);
        $inbox = $this->inbox->read($source);

        return response()->json($inbox ?? ['message' => '邮箱尚未接入或暂时不可用。'], $inbox === null ? 503 : 200)
            ->header('Cache-Control', 'private, no-store');
    }

    public function settings(Request $request)
    {
        abort_unless($this->access->isAdmin($request->user()), 403);
        $staff = User::query()->where('is_active', true)->with('roles')->orderBy('name')->get()
            ->filter(fn (User $user) => $this->access->isStaff($user))
            ->map(fn (User $user) => ['id' => $user->getKey(), 'name' => $user->name])->values();
        $bindings = DB::table('exmail_staff_bindings')->whereIn('user_id', $staff->pluck('id'))
            ->orderBy('user_id')->orderBy('entry')->get(['user_id', 'entry']);

        return $this->page($request, ['settings' => true, 'entries' => ExmailAccess::ENTRIES, 'staff' => $staff, 'bindings' => $bindings]);
    }

    public function bind(Request $request)
    {
        abort_unless($this->access->isAdmin($request->user()), 403);
        $data = $request->validate([
            'user_id' => ['required', 'integer'],
            'entry' => ['required', Rule::in(array_keys(ExmailAccess::ENTRIES))],
            'previous_entry' => ['nullable', Rule::in(array_keys(ExmailAccess::ENTRIES))],
        ]);
        DB::transaction(function () use ($data, $request): void {
            $staff = User::query()->lockForUpdate()->findOrFail($data['user_id']);
            abort_unless($this->access->isStaff($staff), 422, '只能绑定有效 ERP 员工。');
            $previous = $data['previous_entry'] ?? null;
            if ($previous !== null && $previous !== $data['entry']) {
                $deleted = DB::table('exmail_staff_bindings')->where('user_id', $staff->getKey())->where('entry', $previous)->delete();
                abort_unless($deleted === 1, 409, '原绑定已变化，请刷新。');
            }
            DB::table('exmail_staff_bindings')->insertOrIgnore([
                'user_id' => $staff->getKey(), 'entry' => $data['entry'], 'granted_by' => $request->user()->getKey(),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        return redirect()->route('exmail.settings');
    }

    public function revoke(Request $request, int $user, string $entry)
    {
        abort_unless($this->access->isAdmin($request->user()), 403);
        abort_unless(isset(ExmailAccess::ENTRIES[$entry]), 404);
        DB::transaction(function () use ($user, $entry): void {
            User::query()->lockForUpdate()->findOrFail($user);
            DB::table('exmail_staff_bindings')->where('user_id', $user)->where('entry', $entry)->delete();
        });

        return redirect()->route('exmail.settings', status: 303);
    }
}
