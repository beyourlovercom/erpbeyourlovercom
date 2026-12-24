<?php

namespace App\Modules\Kol\Application;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Kol\Infrastructure\Models\Kol;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class KolHistoricalIdentityImport
{
    public function __construct(private readonly KolService $kols,private readonly AuditRecorder $audit) {}

    private function indexes(): array
    {
        $profiles=[]; $emails=[]; $website=[];
        foreach (DB::table('kols')->select('id','contact_email','kol_profile_url','archived_at')->cursor() as $r) {
            if ($k=KolHistoricalArchive::profileKey($r->kol_profile_url)) $profiles[$k][]=(int)$r->id;
            $e=strtolower(trim((string)$r->contact_email));if(filter_var($e,FILTER_VALIDATE_EMAIL))$emails[hash('sha256',$e)][]=(int)$r->id;
        }
        foreach(DB::table('kol_social_accounts')->select('kol_id','profile_url')->cursor() as $r)if($k=KolHistoricalArchive::profileKey($r->profile_url))$profiles[$k][]=(int)$r->kol_id;
        foreach(DB::table('kol_affiliate_accounts')->where('connection_key','beyourlover.com')->select('kol_id','wordpress_user_id','wordpress_user_email','sync_status','reconciliation_status')->cursor() as $r){
            $e=strtolower(trim((string)$r->wordpress_user_email));if(!filter_var($e,FILTER_VALIDATE_EMAIL))continue;$h=hash('sha256',$e);
            if($r->kol_id)$emails[$h][]=(int)$r->kol_id;
            if($r->wordpress_user_id>0&&$r->sync_status==='synced'&&$r->reconciliation_status==='present')$website[$h][(int)$r->wordpress_user_id]=$e;
        }
        return [$profiles,$emails,$website];
    }

    private function platform(string $key): string
    {
        return match(explode('/',$key,2)[0]){'x.com'=>'twitter','instagram.com'=>'instagram','tiktok.com'=>'tiktok','youtube.com','youtu.be'=>'youtube','facebook.com'=>'facebook',default=>'other'};
    }

    public function run(array $groups,User $actor,bool $apply): array
    {
        if (!KolScope::canOperate($actor)||!KolScope::isAllScope($actor)||!$actor->can('system.permissions.manage')) throw new RuntimeException('Administrator import authority required.');
        if (!$groups||count($groups)>1500)throw new RuntimeException('Invalid import size.');
        return DB::transaction(function()use($groups,$actor,$apply){
            [$profiles,$emails,$website]=$this->indexes();$hasTable=\Illuminate\Support\Facades\Schema::hasTable('kol_historical_identity_links');if($apply&&!$hasTable)throw new RuntimeException('Install identity migration before apply.');$seen=[];$seenEmail=[];$plan=[];$replayed=0;$existing=0;$new=0;$profileCount=0;
            foreach($groups as $g){
                $h=$g['email_sha256']??null;$wp=(int)($g['wordpress_user_id']??0);$expected=(int)($g['existing_kol_id']??0);
                if($h!==null&&(!is_string($h)||!preg_match('/^[a-f0-9]{64}$/D',$h)))throw new RuntimeException('Invalid source email hash.');
                if($wp&&!$h)throw new RuntimeException('Website link requires source email proof.');
                $list=$g['profiles']??null;if(!is_array($list)||!$list||count($list)>10)throw new RuntimeException('Invalid profile group.');
                if($h&&isset($seenEmail[$h]))throw new RuntimeException('Duplicate email groups; merge or review before import.');if($h)$seenEmail[$h]=true;
                $ids=$h?($emails[$h]??[]):[];$records=[];$keys=[];$attached=[];
                foreach($list as $item){
                    $k=KolHistoricalArchive::profileKey($item['url']??null);
                    if(!$k||isset($seen[$k])||!is_array($item['source_references']??null)||!$item['source_references'])throw new RuntimeException('Duplicate or invalid profile evidence.');
                    $seen[$k]=true;$keys[]=$k;$profileCount++;$ids=array_merge($ids,$profiles[$k]??[]);
                    $hash=hash('sha256',$k);$old=$hasTable?DB::table('kol_historical_identity_links')->where('profile_sha256',$hash)->first():null;
                    if($old){$attached[]=(int)$old->kol_id;$ids[]=(int)$old->kol_id;}
                    $records[]=['key'=>$k,'hash'=>$hash,'refs'=>$item['source_references'],'old'=>$old];
                }
                $ids=array_values(array_unique($ids));if(count($ids)>1)throw new RuntimeException('Identity changed or conflicts with another ERP record.');
                $resolved=$ids[0]??0;
                if($expected&&$resolved!==$expected)throw new RuntimeException('Existing account match changed.');
                if(!$expected&&$resolved&&!$attached)throw new RuntimeException('A new ERP identity appeared; refresh preview.');
                if($resolved&&!Kol::query()->active()->whereKey($resolved)->exists())throw new RuntimeException('Matched KOL is archived.');
                $found=$h?($website[$h]??[]):[];
                if($wp&&(count($found)!==1||!isset($found[$wp])))throw new RuntimeException('Website mirror identity changed or unavailable.');
                if(!$wp&&$found)throw new RuntimeException('Website match appeared; refresh preview.');
                $email=$wp?$found[$wp]:null;
                foreach($records as $record){if($record['old']){
                    $old=$record['old'];if((int)$old->kol_id!==$resolved||(int)$old->wordpress_user_id!==$wp||$old->source_email_sha256!==$h)throw new RuntimeException('Previously imported identity differs.');
                }}
                if(count($attached)===count($records)){$replayed++;continue;}
                if($resolved)$existing++;else $new++;
                $plan[]=['resolved'=>$resolved,'email'=>$email,'hash'=>$h,'wp'=>$wp,'records'=>$records];
            }
            if($apply)foreach($plan as $item){
                $id=$item['resolved'];$h=$item['hash'];$wp=$item['wp'];
                if(!$id){
                    $accounts=[];foreach($item['records'] as $r){
                        $k=$r['key'];$handle=substr($k,strpos($k,'/')+1);
                        $accounts[]=['platform'=>$this->platform($k),'handle'=>mb_substr($handle,0,255),'profile_url'=>'https://'.$k,'is_active'=>true];
                    }
                    $label=mb_substr(ltrim($accounts[0]['handle'],'@'),0,255);
                    $kol=$this->kols->create(['display_name'=>$label,'status'=>'active','relationship_stage'=>'prospect','owner_id'=>null,'approval_status'=>'pending','contact_email'=>$item['email'],'notes'=>'2025 历史网红档案导入；尚未审批，不创建或开通官网账户。'],$accounts,$actor,[],false,AuditSource::InternalSystem);
                    $id=(int)$kol->id;
                }
                foreach($item['records'] as $r){
                    if($r['old'])continue;
                    $data=['profile_sha256'=>$r['hash'],'kol_id'=>$id,'profile_url'=>'https://'.$r['key'],'source_email_sha256'=>$h,'wordpress_user_id'=>$wp?:null,'website_identity_status'=>$wp?'verified_website_email':($h?'source_email_unmatched':'no_verified_email'),'source_references'=>json_encode($r['refs'],JSON_THROW_ON_ERROR)];
                    $data['payload_sha256']=hash('sha256',json_encode($data,JSON_THROW_ON_ERROR));
                    DB::table('kol_historical_identity_links')->insert($data+['created_at'=>now(),'updated_at'=>now()]);
                }
            }
            if($apply&&$plan)$this->audit->record(AuditActor::user($actor,AuditSource::InternalSystem),'kol.history.identities.imported','kol_historical_identity_links',null,null,['groups'=>count($plan),'created'=>$new,'matched'=>$existing],'historical_identity_cli_import');
            return ['groups'=>count($groups),'profiles'=>$profileCount,'new_accounts'=>$new,'existing_accounts'=>$existing,'already_imported'=>$replayed,'applied'=>$apply];
        });
    }
}
