<?php
namespace App\Modules\Identity\Experience\Controllers;
use App\Modules\Identity\Application\DealerAccountAccess;
use App\Modules\Identity\Application\MailCenterPrivateTransport;
use App\Modules\Identity\Application\MailCenterSigningKey;
use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\HeaderUtils;
final class GretaAndyReadController
{
    public static function allows($actor): bool
    {
        return config('greta_andy_read.enabled') === true
            && config('byl_mail_center.greta_alias_enabled') === true
            && config('byl_mail_center.production_address') === 'andy@beyourlover.com'
            && $actor instanceof User && $actor->is_active && ! DealerAccountAccess::external($actor)
            && preg_match('/^[1-9][0-9]*$/D',(string) config('byl_mail_center.greta_alias_user_id'))
            && (string) $actor->getKey() === (string) config('byl_mail_center.greta_alias_user_id')
            && strcasecmp((string)$actor->email,'greta@beyourlover.com') === 0;
    }

    public function page(Request $request)
    {
        abort_unless(self::allows($request->user()),404);
        return Inertia::render('Identity/Account/GretaAndyReadWorkspace')
            ->toResponse($request)->header('Cache-Control','private, no-store');
    }

    private function query(Request $request, string $suffix): array
    {
        abort_unless(self::allows($request->user()),404);
        $path='/v1/alias/greta/andy-read/'.$suffix;
        $endpoint=(string)config('byl_mail_center.endpoint');
        $options=MailCenterPrivateTransport::options($endpoint,(string)config('byl_mail_center.transport'),
            (string)config('byl_mail_center.private_peer'),(string)config('byl_mail_center.private_ca'));
        abort_unless(config('byl_mail_center.transport')==='private_tls' && config('byl_mail_center.signing_key')==='' && $options!==null,503);
        $key=MailCenterSigningKey::resolve((string)config('byl_mail_center.signing_key_file'));
        abort_unless(is_string($key)&&strlen($key)===32,503);
        try {
            require_once base_path('apps/byl-mail-center/erp_contract.php');
            $headers=\bylMailCenterHeaders($key,'GET',$path,'erp-'.$request->user()->getKey(),(string)time(),bin2hex(random_bytes(16)),'');
            $response=Http::acceptJson()->withHeaders($headers)->connectTimeout(2)->timeout(8)
                ->withoutRedirecting()->withOptions($options)->get($endpoint.$path);
            $payload=$response->json();
        } catch (\Throwable) { abort(503); }
        abort_if(in_array($response->status(),[401,403,404],true),404);
        abort_unless($response->status()===200 && is_array($payload),503);
        return $payload;
    }
    public function folder(Request $request,string $folder,?string $before=null)
    {
        $data=$this->query($request,$folder.($before===null?'':'/before/'.$before));
        abort_unless(($data['address']??null)==='andy@beyourlover.com' && ($data['folder']??null)===$folder,503);
        return response()->json($data)->header('Cache-Control','private, no-store');
    }
    public function message(Request $request,string $folder,string $message)
    {
        return response()->json($this->query($request,$folder.'/messages/'.$message))->header('Cache-Control','private, no-store');
    }
    public function attachment(Request $request,string $folder,string $message,string $part)
    {
        $data=$this->query($request,$folder.'/messages/'.$message.'/attachments/'.$part);
        $b64=$data['data']??null;
        $bytes=is_string($b64)&&strlen($b64)<=6990512?base64_decode($b64,true):false;
        abort_if($bytes===false||strlen($bytes)>5242880,502);
        $name=preg_replace('~[[:cntrl:]/\\\\]~u','_', (string)($data['name']??'attachment'))?:'attachment';
        return response($bytes,200,['Content-Type'=>'application/octet-stream','Cache-Control'=>'private, no-store',
            'Content-Disposition'=>HeaderUtils::makeDisposition('attachment',$name,'attachment'),'X-Content-Type-Options'=>'nosniff']);
    }
}
