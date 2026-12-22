<?php

namespace App\Modules\Identity\Application;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Shell\Application\UserUiPreferenceService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;

final class MailSignatureService
{
    public const PREFIX='mail.signature.v1.';
    private const EMPTY=['html'=>'','text'=>''];

    public function __construct(
        private readonly MailCenterSettingsGateway $gateway,
        private readonly VitaSupportOutbox $vita,
        private readonly UserUiPreferenceService $preferences,
        private readonly MailSignatureMarkup $markup,
    ) {}

    public function targets(User $actor): array
    {
        if(!$actor->is_active||DealerAccountAccess::external($actor))return [];
        $targets=[];
        $support=SupportTriageAccess::mailbox();
        if($support && $this->vita->applies($actor,$support) && $this->vita->live($actor,$support))
            $targets[]=$this->target($actor,$support,VitaSupportOutbox::ADDRESS,true);
        elseif($this->gateway->workspaceEnabled($actor)) {
            $res=$this->gateway->call($actor,'GET','/v1/settings');
            if($res['status']===200)foreach($res['data']['mailboxes']??[] as $row) {
                $mailbox=$row['id']??null;$sender=$row['address']??null;
                if(!is_string($mailbox)||!preg_match('/^[a-f0-9]{32}$/D',$mailbox)||!is_string($sender)||!filter_var($sender,FILTER_VALIDATE_EMAIL)
                    ||$mailbox===$support||($row['enabled']??false)!==true||($row['read']??false)!==true||!$this->gateway->workspaceEnabled($actor,$mailbox))continue;
                $send=($row['send']??false)===true;
                $manage=$actor->hasPermission('system.permissions.manage')&&($row['manage']??false)===true;
                if($send||$manage)$targets[]=$this->target($actor,$mailbox,$sender,$send);
            }
        }
        // Greta has a dedicated actor/compose authorization. Never derive this
        // signature from the physical Andy mailbox or the Support reader.
        $greta=\App\Modules\Identity\Experience\Controllers\GretaAliasController::class;
        if(class_exists($greta) && app()->environment(['production','local','testing'])) {
            $req=Request::create('/mail/settings','GET');
            $req->setUserResolver(fn()=>$actor);
            if(app($greta)->composeEnabled($req))$targets[]=$this->target($actor,'greta','greta@beyourlover.com',true);
        }
        return array_values(array_unique($targets,SORT_REGULAR));
    }

    private function target(User $actor,string $mailbox,string $sender,bool $send):array
    {
        $sender=strtolower($sender);
        return ['key'=>hash('sha256',$actor->getKey().'|'.$sender),'mailbox'=>$mailbox,'sender'=>$sender,'canSend'=>$send];
    }

    private function namespace(array $target):string
    {
        return self::PREFIX.hash('sha256',$target['sender']);
    }

    private function read(User $actor,array $target):array
    {
        $stored=$this->preferences->get($actor,$this->namespace($target));
        $value=self::EMPTY;
        if($stored!==null) {
            abort_unless(is_string($stored['sealed']??null),503);
            try {$value=json_decode(Crypt::decryptString($stored['sealed']),true,512,JSON_THROW_ON_ERROR);}
            catch(\Throwable){abort(503);}
            abort_unless(is_array($value)&&is_string($value['html']??null)&&is_string($value['text']??null),503);
        }
        return ['html'=>$value['html'],'text'=>$value['text'],'revision'=>$this->revision($value)];
    }

    private function revision(array $value):string
    {
        return hash('sha256',json_encode(['html'=>$value['html'],'text'=>$value['text']],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
    }

    private function resolve(User $actor,string $key):array
    {
        foreach($this->targets($actor) as $target)if(hash_equals($target['key'],$key))return $target;
        abort(403);
    }

    public function list(User $actor):array
    {
        return array_map(fn($target)=>$target+$this->read($actor,$target),$this->targets($actor));
    }

    public function current(User $actor,string $mailbox):array
    {
        foreach($this->targets($actor) as $target)
            if($target['mailbox']===$mailbox&&$target['canSend'])return $target+$this->read($actor,$target);
        abort(403);
    }

    public function preview(User $actor,string $key,string $html,string $text):array
    {
        $this->resolve($actor,$key);
        return $this->markup->canonical($html,$text);
    }

    public function save(User $actor,string $key,string $html,string $text,string $revision):array
    {
        $target=$this->resolve($actor,$key);
        $value=$this->markup->canonical($html,$text);
        return DB::transaction(function()use($actor,$target,$value,$revision){
            User::query()->whereKey($actor->getKey())->lockForUpdate()->firstOrFail();
            $current=$this->read($actor,$target);
            abort_unless(hash_equals($current['revision'],$revision),409,'签名已修改，请刷新后重新确认。');
            $this->preferences->put($actor,$this->namespace($target),['sealed'=>Crypt::encryptString(json_encode($value,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR))]);
            return $target+$value+['revision'=>$this->revision($value)];
        },3);
    }
}
