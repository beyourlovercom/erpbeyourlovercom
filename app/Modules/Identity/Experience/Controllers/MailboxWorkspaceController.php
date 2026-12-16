<?php

namespace App\Modules\Identity\Experience\Controllers;

use App\Modules\Identity\Application\DealerAccountAccess;
use App\Modules\Identity\Application\MailCenterSettingsGateway;
use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

final class MailboxWorkspaceController
{
    public function __construct(private readonly MailCenterSettingsGateway $gateway) {}

    private function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->is_active && ! DealerAccountAccess::external($user), 403);
        // Workspace candidate only. Existing production settings/auth scope is unchanged.
        abort_unless(app()->environment(['local', 'testing']) && config('byl_mail_center.pilot') === true
            && config('byl_mail_center.workspace_pilot') === true, 409, '邮件工作台尚未启用');
        return $user;
    }

    private function call(Request $request, string $mailbox, string $method, string $path, array $data = []): array
    {
        return $this->gateway->call($this->actor($request), $method, '/v1/mailboxes/'.$mailbox.'/'.$path, $data);
    }

    private function respond(array $result): JsonResponse
    {
        $status = $result['status'];
        $ok = in_array($status, [200, 201, 202], true);
        $status = $ok ? $status : (in_array($status, [400, 403, 404, 409, 413], true) ? $status : 503);
        $message = match ($status) {
            403 => '没有该邮箱或操作的授权。',
            404 => '该邮件或记录不存在，请刷新。',
            409 => '此操作尚未启用或当前状态不允许。',
            400 => '请求无效或分页已过期，请检查输入或刷新。',
            413 => '邮件或附件超过当前大小限制。',
            default => '邮件服务暂时不可用，请稍后刷新。',
        };
        return response()->json($ok ? $result['data'] : ['ok'=>false,'message'=>$message], $status)
            ->header('Cache-Control', 'no-store, private')->header('X-Content-Type-Options', 'nosniff');
    }

    public function folder(Request $request, string $mailbox, string $folder): JsonResponse
    {
        $this->actor($request);
        $cursor=$request->validate([
            'epoch'=>['required_with:before','integer','min:1','max:4294967295'],
            'before'=>['required_with:epoch','integer','min:1','max:4294967295'],
        ]);
        $path='folders/'.$folder;
        if (isset($cursor['epoch'], $cursor['before'])) {
            $path.='/'.(int)$cursor['epoch'].'/'.(int)$cursor['before'];
        }
        return $this->respond($this->call($request,$mailbox,'GET',$path));
    }

    public function sync(Request $request, string $mailbox, string $folder): JsonResponse
    {
        return $this->respond($this->call($request,$mailbox,$request->isMethod('POST') ? 'POST' : 'GET','sync/'.$folder));
    }

    public function message(Request $request, string $mailbox, string $message): JsonResponse
    {
        return $this->respond($this->call($request,$mailbox,'GET','messages/'.$message));
    }

    public function attachment(Request $request, string $mailbox, string $message, string $part): Response
    {
        $result=$this->call($request,$mailbox,'GET','messages/'.$message.'/attachments/'.$part);
        if ($result['status']!==200) return $this->respond($result);
        $encoded=$result['data']['data']??null;
        $bytes=is_string($encoded) && strlen($encoded)<=6990512 ? base64_decode($encoded,true) : false;
        abort_if($bytes===false || strlen($bytes)>5242880,502);
        return response($bytes,200,[
            'Content-Type'=>'application/octet-stream',
            'Content-Disposition'=>'attachment; filename="attachment.bin"',
            'Cache-Control'=>'no-store, private',
            'X-Content-Type-Options'=>'nosniff',
        ]);
    }

    public function outbox(Request $request, string $mailbox, ?string $job=null): JsonResponse
    {
        return $this->respond($this->call($request,$mailbox,'GET','outbox'.($job===null?'':'/'.$job)));
    }

    public function send(Request $request, string $mailbox): JsonResponse
    {
        $this->actor($request);
        $data=$request->validate([
            'idempotency_key'=>['required','string','regex:/^[A-Za-z0-9_-]{1,128}$/D'],
            'reply_to'=>['sometimes','string','regex:/^[a-f0-9]{32}$/D'],
            'message'=>['required','array:to,cc,bcc,subject,body,attachments'],
            'message.to'=>['required','array','min:1','max:20'],
            'message.to.*'=>['required','string','max:254','email:rfc'],
            'message.cc'=>['sometimes','array','max:20'],
            'message.cc.*'=>['required','string','max:254','email:rfc'],
            'message.bcc'=>['sometimes','array','max:20'],
            'message.bcc.*'=>['required','string','max:254','email:rfc'],
            'message.subject'=>['required','string','max:250'],
            'message.body'=>['present','nullable','string','max:250000'],
            'message.attachments'=>['sometimes','array','max:8'],
            'message.attachments.*'=>['required','array:name,data'],
            'message.attachments.*.name'=>['required','string','max:200'],
            'message.attachments.*.data'=>['present','nullable','string','max:6990512'],
        ]);
        $data['message']['body']??='';
        foreach ($data['message']['attachments']??[] as $i=>$item) {
            $data['message']['attachments'][$i]['data']??='';
        }
        // Canonical recipient, MIME, reply identity and aggregate-size checks
        // remain in the independent Mail Center. Never accept From or actor.
        return $this->respond($this->call($request,$mailbox,'POST','outbox',$data));
    }
}
