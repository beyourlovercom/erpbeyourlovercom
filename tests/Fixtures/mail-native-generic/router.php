<?php
// Isolated development browser fixture. Never load in a production process.
if (getenv('APP_ENV') !== 'testing' || getenv('MAIL_NATIVE_GENERIC_BROWSER_FIXTURE') !== '1' || ($_SERVER['REMOTE_ADDR']??'')!=='127.0.0.1') { http_response_code(403); exit; }
$root=dirname(__DIR__,3);
$fixtureOrigin='http://127.0.0.1:'.(int)($_SERVER['SERVER_PORT']??0);
$path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
$dist=$root.'/apps/andy-mail-koi/apps/web/dist';
if (!str_starts_with($path,'/api/') && $path!=='/_andy_mail_exchange' && $path!=='/_fixture/erp-launch') {
    $file=realpath($dist.$path);
    if (!$file || !is_file($file) || !str_starts_with($file,$dist.'/')) $file=$dist.'/index.html';
    $type=match(pathinfo($file,PATHINFO_EXTENSION)){'js'=>'application/javascript','css'=>'text/css','json','webmanifest'=>'application/json','woff2'=>'font/woff2','svg'=>'image/svg+xml','png'=>'image/png',default=>'text/html'};
    header('Content-Type: '.$type);header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self'; object-src 'none'; frame-ancestors 'none'; base-uri 'self'");readfile($file);exit;
}
require $root.'/vendor/autoload.php';
$app=require $root.'/bootstrap/app.php';$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$actor=App\Models\User::query()->where('email','r2-admin@example.invalid')->firstOrFail();
config(['mail-native.enabled'=>true,'mail-native.business_enabled'=>true,'mail-native.send_enabled'=>true,'mail-native.generic_send_enabled'=>true,'mail-native.transport_verified'=>true,'mail-native.cache_store'=>'file','mail-native.public_origin'=>'https://mail.beyourlover.com',
    'mail-native.bindings'=>['admin'=>['erp_user_id'=>$actor->id,'password_hash'=>getenv('MAIL_NATIVE_TEST_HASH')]],
    'session.driver'=>'database','session.domain'=>null,'byl_mail_center.pilot'=>true,'byl_mail_center.workspace_pilot'=>true,'byl_mail_center.endpoint'=>'http://127.0.0.1:19876','byl_mail_center.signing_key'=>base64_encode(str_repeat('x',32))]);
$mb=str_repeat('a',32);$rows=[];
config(['support_triage.enabled'=>false,'support_triage.mailbox'=>str_repeat('f',32),'support_triage.vita_actor_id'=>$actor->id,
    'byl_mail_center.support_workspace'=>false,'byl_mail_center.inline_images_enabled'=>true,'byl_mail_center.conversation_enabled'=>true,'byl_mail_center.customer_communication_enabled'=>true,'ticket_os.enabled'=>true,'ticket_os.support_mail_integration_enabled'=>true,'ticket_os.public_ticket_numbers_enabled'=>true]);
foreach([['b','Emma <buyer@example.invalid>','Shipping update #58241','Please confirm shipment.'],['c','Other <other@example.invalid>','Shipping update','Independent customer.'],['d','Emma <buyer@example.invalid>','Order #58242','Another order.'],['e','New <new@example.invalid>','Question','No order.'],['f','relay@example.invalid','Re: Shipping update #58241','Another reply to Emma.'],['9','Vita <vita@beyourlover.com>','Re: Shipping update #58241','Synthetic outgoing reply.'],['8','Vita <vita@beyourlover.com>','Order #58242 receipt','Other exact customer sent original.']] as $i=>$r){
 $rows[]=['id'=>str_repeat($r[0],32),'subject'=>$r[2],'from'=>$r[1],'to'=>in_array($r[0],['9','8'],true)?'buyer@example.invalid':'support@example.invalid','sort_at'=>1766400000+$i*86400,'unread'=>true,'snippet'=>$r[3],'text'=>$r[3],'files'=>0,
 'folder'=>in_array($r[0],['9','8'],true)?'sent':'inbox','reply_target'=>in_array($r[0],['b','d','f'],true)?'buyer@example.invalid':'new@example.invalid','reply_target_error'=>null,'html_not_rendered'=>false,'body_html'=>'<table><tr><td><b>Fixture body</b></td></tr></table><img src="https://tracker.example.invalid/pixel"><img src="/api/private-leak"><script>window.fixtureXss=1</script><div style="background-image:url(https://tracker.example.invalid/css)">safe</div>'];
}
if(getenv('MAIL_NATIVE_REPLY_ALL_BROWSER_FIXTURE')==='1'){foreach($rows as &$row){if(in_array($row['id'],[str_repeat('b',32),str_repeat('c',32)],true))$row['reply_all_addresses']=[$row['reply_target'],'cc@example.invalid','CC@example.invalid','personal@example.invalid'];}unset($row);}
// Canonical generic sender itself is used. Downstream HTTP is completely
// replaced by deterministic loopback synthetic receipts, never SMTP.
Illuminate\Support\Facades\Http::preventStrayRequests();
Illuminate\Support\Facades\Http::fake(function($r)use($actor,$mb,$rows){
 if(!$r->hasHeader('X-BYL-Actor','erp-'.$actor->id))return Illuminate\Support\Facades\Http::response([],403);
 if(str_ends_with($r->url(),'/settings'))return Illuminate\Support\Facades\Http::response(['support_sync'=>true,'mailboxes'=>[['id'=>$mb,'address'=>'personal@example.invalid','enabled'=>true,'read'=>true,'send'=>true]]]);
 if(str_ends_with($r->url(),'/outbox/operations'))return Illuminate\Support\Facades\Http::response(['operation_receipt'=>true,'version'=>1,'items'=>[]]);
 if(preg_match('~/outbox/operations/([a-f0-9]{64})$~D',$r->url(),$match)){
   $row=Illuminate\Support\Facades\DB::table('mail_native_fixture_receipts')->where('op',$match[1])->first();
   return $row?Illuminate\Support\Facades\Http::response(['id'=>str_repeat('8',32),'state'=>'accepted','accepted_at'=>1766400000]):Illuminate\Support\Facades\Http::response([],404);
 }
 if($r->method()==='POST'&&str_ends_with($r->url(),'/outbox')){
   $d=$r->data();$a=$d['message']['attachments']??[];
   if(!in_array('buyer@example.invalid',$d['message']['to']??[],true)||count($a)!==2||!isset($a[1]['cid'])||!str_contains($d['message']['body_html']??'','cid:'.$a[1]['cid']))return Illuminate\Support\Facades\Http::response([],422);
   Illuminate\Support\Facades\DB::table('mail_native_fixture_receipts')->insertOrIgnore(['op'=>$d['idempotency_key'],'count'=>1,'recoveries'=>0]);
   return Illuminate\Support\Facades\Http::response(['id'=>str_repeat('8',32),'status'=>'queued'],202);
 }
 if(str_ends_with($r->url(),'/sync/inbox'))return Illuminate\Support\Facades\Http::response(['state'=>'queued','requested'=>1766400000,'completed'=>1766399999,'pending_count'=>0],$r->method()==='POST'?202:200);
 if(str_ends_with($r->url(),'/folders/inbox/search')){$inbox=array_values(array_filter($rows,fn($x)=>$x['folder']==='inbox'));return Illuminate\Support\Facades\Http::response(['items'=>$inbox,'total'=>count($inbox),'next'=>null]);}
 if(str_ends_with($r->url(),'/folders/sent/search')){$sent=array_values(array_filter($rows,fn($x)=>$x['folder']==='sent'&&(!isset($r->data()['include_ids'])||in_array($x['id'],$r->data()['include_ids'],true))));return Illuminate\Support\Facades\Http::response(['items'=>$sent,'total'=>count($sent),'next'=>null]);}
 if(str_ends_with($r->url(),'/folders/all_mail/search')){
   $request=$r->data();
   if(isset($request['customer_context'])){
      $context=$request['customer_context'];$address=$context['address']??null;
      $choices=in_array($context['anchor'],[str_repeat('b',32),str_repeat('d',32)],true)?['buyer@example.invalid']:['new@example.invalid'];
      $found=$address==='buyer@example.invalid'?array_values(array_filter($rows,fn($row)=>in_array($row['id'],[str_repeat('b',32),str_repeat('d',32),str_repeat('9',32),str_repeat('8',32)],true))):[];
      $ids=array_column($found,'id');
      return Illuminate\Support\Facades\Http::response(['customer_choices'=>$choices,'customer_address'=>$address,'customer_complete'=>true,'all_member_ids'=>$ids,'member_ids'=>$ids,'archived_receipt_jobs'=>[],'archived_receipt_links'=>[],'items'=>$found,'total'=>count($ids),'next'=>null]);
   }
   if(!isset($request['conversation_anchor'])){
      $found=array_values(array_filter($rows,fn($row)=>$row['folder']==='inbox'
       &&(!isset($request['include_ids'])||in_array($row['id'],$request['include_ids'],true))
       &&(!isset($request['read_ids'])||!in_array($row['id'],$request['read_ids'],true))));
      $total=count($found);$limit=$request['limit']??50;$page=$request['page']??0;
      return Illuminate\Support\Facades\Http::response(['items'=>array_slice($found,$page*$limit,$limit),'total'=>$total,'next'=>(($page+1)*$limit<$total)?$page+1:null]);
   }
   $anchor=$r->data()['conversation_anchor'];$group=[str_repeat('b',32),str_repeat('f',32),str_repeat('9',32)];$ids=in_array($anchor,$group,true)?$group:[$anchor];
   $found=array_values(array_filter($rows,fn($row)=>in_array($row['id'],$ids,true)));
   return Illuminate\Support\Facades\Http::response(['items'=>$found,'member_ids'=>$ids,'total'=>count($ids),'next'=>null,'conversation_complete'=>true,'archived_receipt_jobs'=>[]]);
 }
 foreach($rows as $row)if(str_ends_with($r->url(),'/messages/'.$row['id']))return Illuminate\Support\Facades\Http::response($row);
 return Illuminate\Support\Facades\Http::response([],403);
});
if($path==='/_fixture/erp-launch'){
    $sid='abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMN';
    Illuminate\Support\Facades\DB::table('sessions')->updateOrInsert(['id'=>$sid],['user_id'=>$actor->id,'payload'=>'synthetic','last_activity'=>now()->timestamp]);
    $req=Illuminate\Http\Request::create('https://erp.beyourlover.com/mail','GET');
    $req->setUserResolver(fn()=>$actor);$session=$app->make('session.store');$session->setId($sid);$req->setLaravelSession($session);
    $res=$app->make(App\Modules\Identity\Experience\Controllers\MailNativeGatewayController::class)->launch($req,$_GET['source']??null);
    // In the fixture only, remap the destination to loopback; no production DNS or browser access.
    $res->setContent(str_replace('https://mail.beyourlover.com',$fixtureOrigin,$res->getContent()));
    $res->headers->set('Content-Security-Policy',str_replace('https://mail.beyourlover.com',$fixtureOrigin,(string)$res->headers->get('Content-Security-Policy')));
    $res->send();exit;
}
$method=$_SERVER['REQUEST_METHOD'];$body=json_decode(file_get_contents('php://input'),true)?:$_POST;
$origin=($_SERVER['HTTP_ORIGIN']??'')===$fixtureOrigin?($path==='/_andy_mail_exchange'?'https://erp.beyourlover.com':'https://mail.beyourlover.com'):($_SERVER['HTTP_ORIGIN']??'');
$request=Illuminate\Http\Request::create('https://mail.beyourlover.com/internal/mail-native/gateway',$method,$body,$_COOKIE,[],['ANDY_MAIL_ORIGINAL_URI'=>$_SERVER['REQUEST_URI'],'HTTP_ORIGIN'=>$origin,'REMOTE_ADDR'=>'127.0.0.1']);
$response=$app->make(App\Modules\Identity\Experience\Controllers\MailNativeGatewayController::class)->gateway($request);
$response->send();
