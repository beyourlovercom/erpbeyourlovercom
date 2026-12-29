<?php
// Isolated development browser fixture. Never load in a production process.
if (getenv('APP_ENV') !== 'testing' || getenv('MAIL_NATIVE_BROWSER_FIXTURE') !== '1' || ($_SERVER['REMOTE_ADDR']??'')!=='127.0.0.1') { http_response_code(403); exit; }
$root=dirname(__DIR__,3);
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
config(['mail-native.enabled'=>true,'mail-native.transport_verified'=>true,'mail-native.cache_store'=>'file','mail-native.public_origin'=>'https://mail.beyourlover.com',
    'mail-native.bindings'=>['admin'=>['erp_user_id'=>$actor->id,'password_hash'=>getenv('MAIL_NATIVE_TEST_HASH')]],
    'session.driver'=>'database','session.domain'=>null,'byl_mail_center.pilot'=>true,'byl_mail_center.workspace_pilot'=>true,'byl_mail_center.endpoint'=>'http://127.0.0.1:19876','byl_mail_center.signing_key'=>base64_encode(str_repeat('x',32))]);
$mb=str_repeat('a',32);$rows=[];
config(['support_triage.enabled'=>true,'support_triage.mailbox'=>$mb,'support_triage.vita_actor_id'=>$actor->id,
    'byl_mail_center.support_workspace'=>true,'ticket_os.enabled'=>true,'ticket_os.support_mail_integration_enabled'=>true,'ticket_os.public_ticket_numbers_enabled'=>true]);
foreach([['b','Emma <buyer@example.invalid>','Shipping update #58241','Please confirm shipment.'],['c','Other <other@example.invalid>','Shipping update','Independent customer.'],['d','Emma <buyer@example.invalid>','Order #58242','Another order.'],['e','New <new@example.invalid>','Question','No order.']] as $i=>$r){
 $rows[]=['id'=>str_repeat($r[0],32),'subject'=>$r[2],'from'=>$r[1],'to'=>'support@example.invalid','sort_at'=>1766400000-$i*86400,'unread'=>true,'snippet'=>$r[3],'text'=>$r[3],'files'=>0];
}
Illuminate\Support\Facades\Http::preventStrayRequests();
Illuminate\Support\Facades\Http::fake(function($r)use($actor,$mb,$rows){
 if(!$r->hasHeader('X-BYL-Actor','erp-'.$actor->id))return Illuminate\Support\Facades\Http::response([],403);
 if(str_ends_with($r->url(),'/settings'))return Illuminate\Support\Facades\Http::response(['mailboxes'=>[['id'=>$mb,'address'=>'support@beyourlover.com','enabled'=>true,'read'=>true]]]);
 if(str_ends_with($r->url(),'/folders/inbox/search'))return Illuminate\Support\Facades\Http::response(['items'=>$rows,'total'=>count($rows),'next'=>null]);
 if(str_ends_with($r->url(),'/folders/sent/search'))return Illuminate\Support\Facades\Http::response(['items'=>[],'total'=>0,'next'=>null]);
 foreach($rows as $row)if(str_ends_with($r->url(),'/messages/'.$row['id']))return Illuminate\Support\Facades\Http::response($row);
 return Illuminate\Support\Facades\Http::response([],403);
});
if($path==='/_fixture/erp-launch'){
    $sid='abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMN';
    Illuminate\Support\Facades\DB::table('sessions')->updateOrInsert(['id'=>$sid],['user_id'=>$actor->id,'payload'=>'synthetic','last_activity'=>now()->timestamp]);
    $req=Illuminate\Http\Request::create('https://erp.beyourlover.com/mail','GET');
    $req->setUserResolver(fn()=>$actor);$session=$app->make('session.store');$session->setId($sid);$req->setLaravelSession($session);
    $res=$app->make(App\Modules\Identity\Experience\Controllers\MailNativeGatewayController::class)->launch($req);
    // In the fixture only, remap the destination to loopback; no production DNS or browser access.
    $res->setContent(str_replace('https://mail.beyourlover.com','http://127.0.0.1:46190',$res->getContent()));
    $res->headers->set('Content-Security-Policy',str_replace('https://mail.beyourlover.com','http://127.0.0.1:46190',(string)$res->headers->get('Content-Security-Policy')));
    $res->send();exit;
}
$method=$_SERVER['REQUEST_METHOD'];$body=json_decode(file_get_contents('php://input'),true)?:$_POST;
$origin=($_SERVER['HTTP_ORIGIN']??'')==='http://127.0.0.1:46190'?($path==='/_andy_mail_exchange'?'https://erp.beyourlover.com':'https://mail.beyourlover.com'):($_SERVER['HTTP_ORIGIN']??'');
$request=Illuminate\Http\Request::create('https://mail.beyourlover.com/internal/mail-native/gateway',$method,$body,$_COOKIE,[],['ANDY_MAIL_ORIGINAL_URI'=>$_SERVER['REQUEST_URI'],'HTTP_ORIGIN'=>$origin,'REMOTE_ADDR'=>'127.0.0.1']);
$response=$app->make(App\Modules\Identity\Experience\Controllers\MailNativeGatewayController::class)->gateway($request);
$response->send();
