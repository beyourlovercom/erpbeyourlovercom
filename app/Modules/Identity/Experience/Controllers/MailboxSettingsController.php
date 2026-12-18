<?php

namespace App\Modules\Identity\Experience\Controllers;

use App\Modules\Identity\Application\DealerAccountAccess;
use App\Modules\Identity\Application\MailCenterSettingsGateway;
use App\Modules\Identity\Application\SupportTriageAccess;
use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response;

final class MailboxSettingsController
{
    public function __construct(private readonly MailCenterSettingsGateway $gateway) {}

    private function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->is_active && ! DealerAccountAccess::external($user), 403);
        return $user;
    }

    private function administrator(User $user): bool
    {
        // Use the canonical explicit permission, not role names, UI or request input.
        return $user->hasPermission('system.permissions.manage');
    }

    private function settings(User $user): array
    {
        $result = $this->gateway->call($user, 'GET', '/v1/settings');
        $data = $result['data'];
        $admin = $this->administrator($user) && ($data['admin'] ?? false) === true;
        // Project metadata explicitly; never pass through unknown service fields.
        $project = function (array $mailbox) use ($user): array {
            return [
                'id' => (string) ($mailbox['id'] ?? ''),
                'address' => (string) ($mailbox['address'] ?? ''),
                'kind' => (string) ($mailbox['kind'] ?? ''),
                'enabled' => ($mailbox['enabled'] ?? false) === true,
                'read' => ($mailbox['read'] ?? false) === true,
                'workspace' => ($mailbox['read'] ?? false) === true && preg_match('/^[a-f0-9]{32}$/D', (string) ($mailbox['id'] ?? ''))
                    && $this->gateway->workspaceEnabled($user, $mailbox['id']),
                'send' => ($mailbox['send'] ?? false) === true,
                'manage' => ($mailbox['manage'] ?? false) === true,
                'default' => ($mailbox['default'] ?? false) === true,
                'sync_days' => (int) ($mailbox['sync_days'] ?? 30),
                'auth_state' => in_array($mailbox['auth_state'] ?? null, ['not_tested','queued','running','passed','failed','interrupted'], true) ? $mailbox['auth_state'] : null,
                'auth_imap' => ($mailbox['auth_imap'] ?? false) === true,
                'auth_smtp' => ($mailbox['auth_smtp'] ?? false) === true,
            ];
        };
        $own = collect($data['mailboxes'] ?? [])->filter(fn ($v) => is_array($v))->map($project)->values()->all();
        $shared = $admin ? collect($data['shared'] ?? [])->filter(fn ($v) => is_array($v))->map(function ($m) use ($project) {
            return $project($m) + ['grants' => collect($m['grants'] ?? [])->filter(fn ($v) => is_array($v))->map(fn ($g) => [
                'actor' => (string) ($g['actor'] ?? ''), 'read' => ($g['read'] ?? false) === true,
                'send' => ($g['send'] ?? false) === true, 'manage' => ($g['manage'] ?? false) === true,
            ])->values()->all()];
        })->values()->all() : [];
        return ['online' => $result['status'] === 200, 'admin' => $admin, 'mailboxes' => $own, 'shared' => $shared];
    }

    public function index(Request $request): Response
    {
        $user = $this->actor($request);
        return Inertia::render('Identity/Account/Mailboxes', [
            'canAdmin' => $this->administrator($user),
            'workspace' => $this->gateway->workspaceEnabled($user),
            'settingsLocked' => app()->environment('production') && $this->gateway->workspaceEnabled($user),
            'sharedActions' => ! app()->environment('production'),
            'supportIndex' => $this->administrator($user) && SupportTriageAccess::mailbox() !== null,
            'supportEnrollment' => Route::has('mail.support-enrollment') && class_exists(SupportMailboxEnrollmentController::class)
                && SupportMailboxEnrollmentController::available($user),
        ]);
    }

    public function data(Request $request): JsonResponse
    {
        $user = $this->actor($request);
        $data = $this->settings($user);
        $data['employees'] = $data['admin'] ? User::query()->where('is_active', true)->with('roles')
            ->get(['id', 'name'])->reject(fn (User $u) => DealerAccountAccess::external($u))
            ->map(fn (User $u) => ['id' => (int) $u->id, 'name' => $u->name])->values()->all() : [];
        return response()->json($data)->header('Cache-Control', 'no-store, private');
    }

    private function result(array $res): JsonResponse
    {
        $ok = in_array($res['status'], [200, 201], true);
        $status = $ok ? 200 : (in_array($res['status'], [400, 403, 404, 409], true) ? $res['status'] : 503);
        return response()->json(['ok' => $ok, 'message' => $ok ? '设置已保存；未触发收发邮件。' : '设置未确认，请核对权限、配置或服务状态。'], $status)
            ->header('Cache-Control', 'no-store, private');
    }

    public function provision(Request $request): JsonResponse
    {
        $user = $this->actor($request);
        $v = Validator::make($request->only(['address','password','kind','sync_days']), [
            'address' => ['required','email:rfc','max:254'],
            'password' => ['required','string','max:1024'],
            'kind' => ['required','in:personal,shared,public'],
            'sync_days' => ['required','integer','in:0,30,90,365'],
        ]);
        if ($v->fails()) {
            return response()->json(['ok' => false, 'message' => '请核对邮箱地址、授权密码及同步范围。'], 422);
        }
        $data = $v->validated();
        if ((int) $data['sync_days'] === 0 && $request->input('confirm_all') !== true) {
            return response()->json(['ok'=>false,'message'=>'请明确确认全部历史邮件范围。'],422);
        }
        if ($data['kind'] !== 'personal') {
            abort_unless($this->administrator($user), 403);
        }
        $data['sync_days'] = (int) $data['sync_days'];
        return $this->result($this->gateway->call($user, 'POST', '/v1/settings/provision', $data));
    }

    public function update(Request $request, string $mailbox): JsonResponse
    {
        $user = $this->actor($request);
        $v = Validator::make($request->only(['password','sync_days']), [
            'password' => ['required','string','max:1024'],
            'sync_days' => ['required','integer','in:0,30,90,365'],
        ]);
        if ($v->fails()) {
            return response()->json(['ok' => false,'message' => '请输入有效的授权密码及同步范围。'], 422);
        }
        $settings = $this->settings($user);
        if (! $settings['online']) {
            return $this->result(['status'=>503]);
        }
        $own = collect($settings['mailboxes'])->first(fn ($m) => $m['id'] === $mailbox && $m['kind'] === 'personal' && $m['manage']);
        $shared = $settings['admin'] ? collect($settings['shared'])->firstWhere('id', $mailbox) : null;
        $item = $own ?? $shared;
        abort_unless($item, 403);
        // Pilot cannot rotate enabled live mailboxes or change the address.
        abort_if($item['enabled'], 409);
        $data = $v->validated();
        if ((int) $data['sync_days'] === 0 && $request->input('confirm_all') !== true) {
            return response()->json(['ok'=>false,'message'=>'请明确确认全部历史邮件范围。'],422);
        }
        // One atomic request: credential + scope update, never partial success.
        return $this->result($this->gateway->call($user, 'POST', "/v1/mailboxes/{$mailbox}/settings", [
            'password' => $data['password'], 'days' => (int) $data['sync_days'],
        ]));
    }

    public function grant(Request $request, string $mailbox): JsonResponse
    {
        $user = $this->actor($request);
        abort_unless($this->administrator($user), 403);
        $settings = $this->settings($user);
        if (! $settings['online']) {
            return $this->result(['status'=>503]);
        }
        abort_unless($settings['admin'] && collect($settings['shared'])->contains('id', $mailbox), 403);
        $v = Validator::make($request->only(['employee_id','read','send','manage']), [
            'employee_id'=>['required','integer'], 'read'=>['required','boolean'],
            'send'=>['required','boolean'], 'manage'=>['required','boolean'],
        ]);
        if ($v->fails()) {
            return response()->json(['ok'=>false,'message'=>'请核对员工及权限。'],422);
        }
        $data = $v->validated();
        $employee = User::query()->find($data['employee_id']);
        // Revocation remains possible for a disabled employee; new grants do not.
        $any = (bool) $data['read'] || (bool) $data['send'] || (bool) $data['manage'];
        abort_unless($employee && (! $any || ($employee->is_active && ! DealerAccountAccess::external($employee))),403);
        return $this->result($this->gateway->call($user,'POST',"/v1/mailboxes/{$mailbox}/grants",[
            'actor'=>'erp-'.(string) $employee->id,'read'=>(bool) $data['read'],
            'send'=>(bool) $data['send'],'manage'=>(bool) $data['manage'],
        ]));
    }

    public function defaultSender(Request $request, string $mailbox): JsonResponse
    {
        $user = $this->actor($request);
        return $this->result($this->gateway->call($user,'POST',"/v1/mailboxes/{$mailbox}/default"));
    }

    public function testConnection(Request $request, string $mailbox): JsonResponse
    {
        $user = $this->actor($request);
        $settings = $this->settings($user);
        if (! $settings['online']) {
            return $this->result(['status'=>503]);
        }
        abort_unless(collect($settings['mailboxes'])->contains(fn ($m) => $m['id']===$mailbox && $m['manage'] && $m['kind']==='personal')
            || ($settings['admin'] && collect($settings['shared'])->contains('id',$mailbox)),403);
        $result = $this->gateway->call($user, 'POST', "/v1/mailboxes/{$mailbox}/test");
        if ($result['status'] === 409) {
            return response()->json(['ok'=>false,'message'=>'真实连接测试尚未开放：需先完成测试邮箱及服务安全验收。'],409)
                ->header('Cache-Control','no-store, private');
        }
        if ($result['status'] !== 200) {
            return $this->result($result);
        }
        if (($result['data']['auth_state'] ?? null) === 'queued') {
            return response()->json(['ok'=>true,'auth_state'=>'queued',
                'message'=>'连接测试已提交；请刷新状态查看结果。未启用邮箱、未读取或发送邮件。'],202)
                ->header('Cache-Control','no-store, private');
        }
        $imap = ($result['data']['imap'] ?? null) === 'authenticated';
        $smtp = ($result['data']['smtp'] ?? null) === 'authenticated';
        $ok = $imap && $smtp && ($result['data']['ok'] ?? false) === true;
        return response()->json(['ok'=>$ok,'imap'=>$imap,'smtp'=>$smtp,
            'message'=>$ok ? 'IMAP 与 SMTP 认证成功；未启用邮箱、未读取或发送邮件。' : '邮箱认证未完全通过，请核对授权及服务状态。'], $ok ? 200 : 422)
            ->header('Cache-Control','no-store, private');
    }
}
