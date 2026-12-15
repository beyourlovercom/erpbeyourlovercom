<?php
namespace App\Modules\Support\Experience\Controllers;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Support\Application\TicketOS\MailReferenceService;
use App\Modules\Support\Application\TicketOS\NativeMailThreadReader;
use App\Modules\Support\Application\TicketOS\TicketWorkbenchAccess;
use App\Modules\Support\Infrastructure\Models\SupportTicket;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class TicketMailController
{
    private function actor(Request $r,bool $write=false):User
    {
        abort_unless(config('ticket_os.enabled'),404);
        $u=$r->user();
        abort_unless($u instanceof User && TicketWorkbenchAccess::allows($u)&&(!$write||$u->can('customers.operate')),403);
        abort_unless(NativeMailThreadReader::enabled(),503,'邮件接口未启用');
        return $u;
    }

    private function reply(callable $fn)
    {
        try{return response()->json($fn())->header('Cache-Control','private, no-store');}
        catch(\RuntimeException $e){
            // Preserve explicit HTTP authorization errors; never leak transport exception details.
            if($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface)throw $e;
            abort(503,'邮件服务暂不可用');
        }
    }

    public function inbox(Request $r,NativeMailThreadReader $reader)
    {
        $u=$this->actor($r);
        $d=$r->validate(['mailbox_ref'=>['nullable','regex:/^[A-Za-z0-9_-]{1,128}$/D'],'thread_ref'=>['nullable','required_with:message_ref','regex:/^[A-Za-z0-9_-]{1,128}$/D'],'message_ref'=>['nullable','regex:/^[A-Za-z0-9_-]{1,128}$/D']]);
        return $this->reply(function()use($u,$d,$reader){
            if(empty($d['mailbox_ref']))return ['mailboxes'=>$reader->mailboxes($u)];
            if(empty($d['thread_ref']))return ['threads'=>$reader->candidates($u,$d['mailbox_ref'])];
            return $reader->messages($u,$d['mailbox_ref'],$d['thread_ref'],$d['message_ref']??null);
        });
    }

    public function index(Request $r,SupportTicket $ticket,MailReferenceService $service)
    {
        $u=$this->actor($r);
        return $this->reply(fn()=>$service->visible($u,$ticket));
    }

    public function link(Request $r,SupportTicket $ticket,MailReferenceService $service)
    {
        $u=$this->actor($r,true);
        return $this->reply(fn()=>['id'=>$service->link($u,$ticket,$r->all())]);
    }

    public function messages(Request $r,SupportTicket $ticket,int $link,NativeMailThreadReader $reader)
    {
        $u=$this->actor($r);
        $d=$r->validate(['message_ref'=>['nullable','regex:/^[A-Za-z0-9_-]{1,128}$/D']]);
        $row=DB::table('support_ticket_mail_links')->where('support_ticket_id',$ticket->id)->where('id',$link)->first();
        abort_unless($row,404);
        return $this->reply(fn()=>$reader->messages($u,$row->mailbox_ref,$row->thread_ref,$d['message_ref']??null));
    }
}
