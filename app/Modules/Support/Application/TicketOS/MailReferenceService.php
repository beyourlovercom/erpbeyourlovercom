<?php

namespace App\Modules\Support\Application\TicketOS;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Support\Infrastructure\Models\SupportTicket;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Consumer only. No transport, credentials, sending, body or attachment storage. */
final class MailReferenceService
{
    public function __construct(private readonly MailThreadReader $reader,private readonly AuditRecorder $audit){}

    public function link(User $actor,SupportTicket $ticket,array $input):int
    {
        abort_unless(TicketWorkbenchAccess::allows($actor)&&$actor->can('customers.operate'),403);
        $d=Validator::make($input,[
            'mailbox_ref'=>['required','string','regex:/^[A-Za-z0-9_-]{1,128}$/D'],
            'thread_ref'=>['required','string','regex:/^[A-Za-z0-9_-]{1,128}$/D'],
            'audience'=>['required',Rule::in(['customer','factory','warehouse','internal'])],
        ])->validate();
        // Authorize each reference even for repeated submissions; never infer permission from stored link.
        $this->authorize($actor,$d['mailbox_ref'],$d['thread_ref']);
        return DB::transaction(function()use($actor,$ticket,$d):int{
            $ticket=SupportTicket::query()->lockForUpdate()->findOrFail($ticket->id);
            $existing=DB::table('support_ticket_mail_links')->where('support_ticket_id',$ticket->id)->where('mailbox_ref',$d['mailbox_ref'])->where('thread_ref',$d['thread_ref'])->first();
            if($existing){
                abort_unless($existing->audience===$d['audience'],409,'会话用途不一致，请人工核对。');
                return (int)$existing->id;
            }
            abort_if(DB::table('support_ticket_mail_links')->where('support_ticket_id',$ticket->id)->count()>=100,422,'会话关联达到上限。');
            $id=DB::table('support_ticket_mail_links')->insertGetId($d+['support_ticket_id'=>$ticket->id,'linked_by'=>$actor->id,'created_at'=>now(),'updated_at'=>now()]);
            $this->audit->record(AuditActor::user($actor,AuditSource::Web),'support_ticket.mail_linked',SupportTicket::class,$ticket->id,after:['link_id'=>$id,'audience'=>$d['audience']],reason:'ticket_os.mail_reference');
            return (int)$id;
        });
    }

    private function authorize(User $actor,string $mailbox,string $thread):void
    {
        try{$allowed=$this->reader->canReference($actor->id,$mailbox,$thread);}
        catch(\RuntimeException){abort(503,'邮件服务暂不可用，工单仍可独立处理。');}
        abort_unless($allowed,403,'无权访问该邮件会话。');
    }

    public function visible(User $actor,SupportTicket $ticket):array
    {
        abort_unless(TicketWorkbenchAccess::allows($actor),403);
        $out=[];
        foreach(DB::table('support_ticket_mail_links')->where('support_ticket_id',$ticket->id)->orderBy('id')->get() as $row){
            try{$allowed=$this->reader->canReference($actor->id,$row->mailbox_ref,$row->thread_ref);}
            catch(\RuntimeException){return ['available'=>false,'links'=>[]];}
            if($allowed)$out[]=['id'=>$row->id,'mailbox_ref'=>$row->mailbox_ref,'thread_ref'=>$row->thread_ref,'audience'=>$row->audience];
        }
        return ['available'=>true,'links'=>$out];
    }
}
