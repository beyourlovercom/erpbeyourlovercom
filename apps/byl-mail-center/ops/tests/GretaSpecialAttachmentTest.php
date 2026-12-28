<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Identity\Experience\Controllers\GretaAliasController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** Requires the exact isolated production overlay staged by the private adapter. */
final class GretaSpecialAttachmentTest extends TestCase
{
    use RefreshDatabase;
    public function test_exact_overlay_gate_signed_send_and_download():void
    {
        $src=getenv('BYL_GRETA_CONTROLLER_STAGE');
        if(!$src || !is_file($src))$this->markTestSkipped('isolated Greta overlay not staged');
        require_once $src;
        $dir=realpath(sys_get_temp_dir()).'/greta-attachment-fixture-'.bin2hex(random_bytes(8));
        mkdir($dir,0700);file_put_contents($dir.'/sign',str_repeat('s',32));chmod($dir.'/sign',0600);
        file_put_contents($dir.'/ca.pem','fixture');chmod($dir.'/ca.pem',0600);
        try {
            $greta=User::factory()->create(['is_active'=>true,'email'=>'greta@beyourlover.com']);
            $other=User::factory()->create(['is_active'=>true]);
            config(['byl_mail_center.greta_alias_enabled'=>true,'byl_mail_center.greta_alias_user_id'=>$greta->id,
                'byl_mail_center.greta_compose_enabled'=>true,'byl_mail_center.greta_attachments_enabled'=>false,
                'byl_mail_center.endpoint'=>'https://100.64.0.22:18442','byl_mail_center.transport'=>'private_tls',
                'byl_mail_center.signing_key'=>'','byl_mail_center.signing_key_file'=>$dir.'/sign','byl_mail_center.private_peer'=>'100.64.0.22','byl_mail_center.private_ca'=>$dir.'/ca.pem']);
            $cap=false;$job=str_repeat('b',32);
            Http::fake(function(HttpRequest $x)use(&$cap,$job){
                if(str_ends_with($x->url(),'/capabilities'))return Http::response(['send'=>true,'attachment_contract'=>$cap?1:0]);
                if(str_ends_with($x->url(),'/sent/'.$job.'/attachments/1'))return Http::response(['name'=>'fixture.txt','data'=>'YQ==']);
                if($x->method()==='POST'&&str_ends_with($x->url(),'/send'))return Http::response(['id'=>$job,'status'=>'queued'],202);
                return Http::response([],404);
            });
            $controller=new GretaAliasController();
            $payload=['idempotency_key'=>str_repeat('a',32),'to'=>['fixture@example.invalid'],'subject'=>'Synthetic',
                'body'=>'','body_html'=>'<div></div>','erp_signature'=>true,'attachments'=>[['name'=>'fixture.txt','data'=>'YQ==']]];
            $request=function($user,$data=null){
                $r=Request::create('/exmail/greta/send',$data===null?'GET':'POST',[],[],[],['CONTENT_TYPE'=>'application/json'],json_encode($data));
                $r->setUserResolver(fn()=>$user);return $r;
            };
            $rejected=function($user,$status)use($controller,$request,$payload){
                try{$controller->compose($request($user,$payload));$this->fail('compose not rejected');}
                catch(HttpException $e){$this->assertSame($status,$e->getStatusCode());}
            };
            $rejected($greta,422);Http::assertNothingSent();
            config(['byl_mail_center.greta_attachments_enabled'=>true]);
            $rejected($greta,422);Http::assertNotSent(fn(HttpRequest $r)=>$r->method()==='POST');
            $cap=true;
            $rejected($other,404);
            $response=$controller->compose($request($greta,$payload));
            $this->assertSame(202,$response->getStatusCode());
            Http::assertSent(fn(HttpRequest $r)=>$r->method()==='POST'&&$r->hasHeader('X-BYL-Actor','erp-'.$greta->id)&&$r['attachments']===$payload['attachments']);
            $file=$controller->sentAttachment($request($greta),$job,'1');
            $this->assertSame('a',$file->getContent());$this->assertSame('nosniff',$file->headers->get('X-Content-Type-Options'));
            try{$controller->sentAttachment($request($other),$job,'1');$this->fail('cross-actor download');}
            catch(HttpException $e){$this->assertSame(404,$e->getStatusCode());}
        }finally{unlink($dir.'/sign');unlink($dir.'/ca.pem');rmdir($dir);}
    }
}
