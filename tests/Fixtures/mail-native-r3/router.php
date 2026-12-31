<?php
// Isolated development browser fixture. Never load in a production process.
if (getenv('APP_ENV') !== 'testing' || getenv('MAIL_NATIVE_R3_BROWSER_FIXTURE') !== '1' || ($_SERVER['REMOTE_ADDR']??'')!=='127.0.0.1') { http_response_code(403); exit; }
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
config(['mail-native.enabled'=>true,'mail-native.business_enabled'=>true,'mail-native.send_enabled'=>true,'mail-native.transport_verified'=>true,'mail-native.cache_store'=>'file','mail-native.public_origin'=>'https://mail.beyourlover.com',
    'mail-native.bindings'=>['admin'=>['erp_user_id'=>$actor->id,'password_hash'=>getenv('MAIL_NATIVE_TEST_HASH')]],
    'session.driver'=>'database','session.domain'=>null,'byl_mail_center.pilot'=>true,'byl_mail_center.workspace_pilot'=>true,'byl_mail_center.endpoint'=>'http://127.0.0.1:19876','byl_mail_center.signing_key'=>base64_encode(str_repeat('x',32))]);
$mb=str_repeat('a',32);$rows=[];
config(['support_triage.enabled'=>true,'support_triage.mailbox'=>$mb,'support_triage.vita_actor_id'=>$actor->id,
    'byl_mail_center.support_workspace'=>true,'byl_mail_center.conversation_enabled'=>true,'byl_mail_center.customer_communication_enabled'=>true,'ticket_os.enabled'=>true,'ticket_os.support_mail_integration_enabled'=>true,'ticket_os.public_ticket_numbers_enabled'=>true]);
foreach([['b','Emma <buyer@example.invalid>','Shipping update #58241','Please confirm shipment.'],['c','Other <other@example.invalid>','Shipping update','Independent customer.'],['d','Emma <buyer@example.invalid>','Order #58242','Another order.'],['e','New <new@example.invalid>','Question','No order.'],['a','Support <support@beyourlover.com>','Internal notification #43875','Synthetic self notification.'],['f','relay@example.invalid','Re: Shipping update #58241','Another reply to Emma.'],['9','Vita <vita@beyourlover.com>','Re: Shipping update #58241','Synthetic outgoing reply.'],['8','Vita <vita@beyourlover.com>','Order #58242 receipt','Other exact customer sent original.']] as $i=>$r){
 if($r[0]==='a' && getenv('MAIL_NATIVE_REPLY_ACTIONS_FIXTURE')!=='1')continue;
 $rows[]=['id'=>str_repeat($r[0],32),'subject'=>$r[2],'from'=>$r[1],'to'=>in_array($r[0],['9','8'],true)?'buyer@example.invalid':'support@example.invalid','sort_at'=>1766400000+$i*86400,'unread'=>true,'snippet'=>$r[3],'text'=>$r[3],'files'=>0,
 'folder'=>in_array($r[0],['9','8'],true)?'sent':'inbox','reply_target'=>in_array($r[0],['b','d','f'],true)?'buyer@example.invalid':($r[0]==='a'?'support@beyourlover.com':'new@example.invalid'),'reply_target_error'=>null,'html_not_rendered'=>false,'body_html'=>'<table><tr><td><b>Fixture body</b></td></tr></table><img src="https://tracker.example.invalid/pixel"><img src="/api/private-leak"><script>window.fixtureXss=1</script><div style="background-image:url(https://tracker.example.invalid/css)">safe</div>'];
}
// Isolated synthetic transport only. Never reaches the CanonicalSender production implementation.
$app->instance(App\Modules\Identity\Application\MailNativeCanonicalSender::class,new class extends App\Modules\Identity\Application\MailNativeCanonicalSender{
 public function __construct(){}
 public function allowed(App\Modules\Identity\Infrastructure\Models\User $actor,string $mailbox):bool{return config('mail-native.send_enabled')===true && App\Modules\Identity\Application\SupportTriageAccess::allows($actor) && App\Modules\Identity\Application\SupportTriageAccess::mailbox()===$mailbox;}
 public function signature(App\Modules\Identity\Infrastructure\Models\User $actor,string $mailbox):array{return ['key'=>'synthetic-signature','text'=>'Vita · Synthetic Support','html'=>'<div>Vita · Synthetic Support<img src="https://www.beyourlover.com/wp-content/uploads/2025/08/email-icon01.png"></div>'];}
 public function receipts(App\Modules\Identity\Infrastructure\Models\User $actor,string $mailbox):array{
   abort_unless($this->allowed($actor,$mailbox),403);
   return ['recentOnly'=>true,'items'=>[
    ['id'=>str_repeat('8',32),'state'=>'accepted','subject'=>'Re: Shipping update #58241','to'=>'buyer@example.invalid','date'=>'2026-12-28 08:00','sourceId'=>str_repeat('b',32),'acceptedAt'=>1766400000],
    ['id'=>str_repeat('7',32),'state'=>'accepted','subject'=>'Fixture pending archive #58242','to'=>'buyer@example.invalid','date'=>'2026-12-28 08:01','sourceId'=>str_repeat('d',32),'acceptedAt'=>1766400001],
    ['id'=>str_repeat('6',32),'state'=>'uncertain','subject'=>'Fixture unknown result','to'=>'new@example.invalid','date'=>'2026-12-28 08:02','sourceId'=>str_repeat('e',32),'acceptedAt'=>null]
   ]];
 }
 public function receiptArchive(App\Modules\Identity\Infrastructure\Models\User $actor,string $mailbox,string $job):array{
   abort_unless($this->allowed($actor,$mailbox),403);
   if($job===str_repeat('8',32))return ['state'=>'archived','originalId'=>$mailbox.'~'.str_repeat('9',32).'~sent'];
   if($job===str_repeat('7',32))return ['state'=>'pending_archive'];
   abort(409);
 }
 public function submit(App\Modules\Identity\Infrastructure\Models\User $actor,string $mailbox,array $data):array{
   if(($data['message']['to'][0]??'')!=='buyer@example.invalid'&&($data['message']['to'][0]??'')!=='new@example.invalid')return ['status'=>403,'data'=>[]];
   Illuminate\Support\Facades\DB::table('mail_native_fixture_receipts')->insertOrIgnore(['op'=>$data['idempotency_key'],'count'=>1,'recoveries'=>0]);
   return ['status'=>503,'data'=>[]];
 }
 public function recover(App\Modules\Identity\Infrastructure\Models\User $actor,string $mailbox,array $data):array{
   $q=Illuminate\Support\Facades\DB::table('mail_native_fixture_receipts')->where('op',$data['idempotency_key']);
   $row=$q->first();if(!$row)return ['status'=>200,'data'=>['state'=>'uncertain']];
   $q->increment('recoveries');return ['status'=>200,'data'=>['state'=>$row->recoveries?'accepted':'uncertain','id'=>str_repeat('8',32),'accepted_at'=>1766400000]];
 }
});
Illuminate\Support\Facades\Http::preventStrayRequests();
Illuminate\Support\Facades\Http::fake(function($r)use($actor,$mb,$rows){
 if(!$r->hasHeader('X-BYL-Actor','erp-'.$actor->id))return Illuminate\Support\Facades\Http::response([],403);
 if(str_ends_with($r->url(),'/settings'))return Illuminate\Support\Facades\Http::response(['support_sync'=>true,'mailboxes'=>[['id'=>$mb,'address'=>'support@beyourlover.com','enabled'=>true,'read'=>true]]]);
 if(str_ends_with($r->url(),'/sync/inbox'))return Illuminate\Support\Facades\Http::response(['state'=>'queued','requested'=>1766400000,'completed'=>1766399999,'pending_count'=>0],$r->method()==='POST'?202:200);
 if(str_ends_with($r->url(),'/folders/inbox/search')){$needle=mb_strtolower(trim((string)($r->data()['query']??'')));$inbox=array_values(array_filter($rows,fn($x)=>$x['folder']==='inbox'&&($needle===''||str_contains(mb_strtolower($x['subject'].' '.$x['text']),$needle))));return Illuminate\Support\Facades\Http::response(['items'=>$inbox,'total'=>count($inbox),'next'=>null]);}
 if(str_ends_with($r->url(),'/folders/sent/search')){$needle=mb_strtolower(trim((string)($r->data()['query']??'')));$sent=array_values(array_filter($rows,fn($x)=>$x['folder']==='sent'&&(!isset($r->data()['include_ids'])||in_array($x['id'],$r->data()['include_ids'],true))&&($needle===''||str_contains(mb_strtolower($x['subject'].' '.$x['text']),$needle))));return Illuminate\Support\Facades\Http::response(['items'=>$sent,'total'=>count($sent),'next'=>null]);}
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
