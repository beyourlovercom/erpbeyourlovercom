<?php
namespace App\Modules\Support\Application\TicketOS;

use App\Modules\Identity\Application\MailCenterSettingsGateway;
use App\Modules\Identity\Infrastructure\Models\User;

/** Narrow, read-only isolated consumer; no production settings-pilot privilege expansion. */
final class NativeMailThreadReader implements MailThreadReader
{
    public static function enabled():bool
    {
        return config('ticket_os.mail_integration')===true && config('byl_mail_center.pilot')===true
            && app()->environment(['local','testing']) && config('byl_mail_center.transport')==='loopback';
    }

    public function __construct(private readonly MailCenterSettingsGateway $gateway){}

    private function id(string $id):string
    {
        if(!preg_match('/^[A-Za-z0-9_-]{1,128}$/D',$id))throw new \InvalidArgumentException('Invalid reference');
        return $id;
    }

    private function call(User $actor,string $method,string $path):array
    {
        if(!self::enabled()||!TicketWorkbenchAccess::allows($actor))throw new \RuntimeException('Mail integration unavailable');
        $r=$this->gateway->call($actor,$method,$path);
        if(!in_array($r['status'],[200,403,404],true))throw new \RuntimeException('Mail integration unavailable');
        return $r;
    }

    public function canReference(int $actorId,string $mailboxRef,string $threadRef):bool
    {
        $actor=User::query()->find($actorId);
        if(!$actor||!TicketWorkbenchAccess::allows($actor))return false;
        $r=$this->call($actor,'POST','/v1/mailboxes/'.$this->id($mailboxRef).'/threads/'.$this->id($threadRef).'/authorize');
        if($r['status']!==200)return false;
        if(($r['data']['version']??null)!==1||($r['data']['allowed']??null)!==true)throw new \RuntimeException('Invalid authorization response');
        return true;
    }

    public function mailboxes(User $actor):array
    {
        $r=$this->call($actor,'GET','/v1/mailboxes');
        abort_unless($r['status']===200,403);
        return array_values(array_map(fn($m)=>['id'=>$m['id'],'address'=>$m['address']],array_filter($r['data']['mailboxes']??[],fn($m)=>($m['read']??false)===true)));
    }

    public function candidates(User $actor,string $mailbox):array
    {
        $r=$this->call($actor,'GET','/v1/mailboxes/'.$this->id($mailbox).'/messages');
        abort_unless($r['status']===200,403);
        return array_values(array_unique(array_column($r['data']['messages']??[],'thread_id')));
    }

    public function messages(User $actor,string $mailbox,string $thread,?string $message=null):array
    {
        $path='/v1/mailboxes/'.$this->id($mailbox).'/threads/'.$this->id($thread).'/messages'.($message===null?'':'/'.$this->id($message));
        $r=$this->call($actor,'GET',$path);
        abort_unless($r['status']===200,403);
        return $r['data'];
    }
}
