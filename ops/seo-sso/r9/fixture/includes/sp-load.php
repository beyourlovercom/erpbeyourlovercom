<?php
define('SP_WEBPATH','https://seo.beyourlover.com');
class FixtureDb {
 function select($q,$one=false){
  if(strpos($q,'andy_private_uat_identity')!==false){
   if(getenv('MAP')==='0'||strpos($q,'b.erp_user_id=17')===false)return [];
   $r=['native_user_id'=>7,'website_id'=>2,'lang_code'=>'zh','utype_id'=>1,'user_type'=>'admin'];
   return getenv('MAP')==='2'?[$r,$r]:[$r];
  }
  if(strpos($q,'COUNT(*) AS n FROM websites')!==false)return ['n'=>getenv('EXTRA_SITE')==='1'?1:0];
  if(strpos($q,'seoplugins')!==false)return ['name'=>str_contains($q,'id=5')?'AndyContentGrowth':'Other'];
  throw new Exception('fixture unexpected query');
 }
}
$dbConn=new FixtureDb();
session_start();
if(getenv('NATIVE')==='1'){
 $_SESSION['userInfo']=['userId'=>7];
 $_SESSION['andy_r9_binding']=getenv('BINDING');
}elseif(getenv('NATIVE')==='wrong'){
 $_SESSION['userInfo']=['userId'=>99];
 $_SESSION['andy_r9_binding']=getenv('BINDING');
}elseif(getenv('NATIVE')==='other-grant'){
 $_SESSION['userInfo']=['userId'=>7];
 $_SESSION['andy_r9_binding']=str_repeat('f',64);
}
function isLoggedIn(){return $_SESSION['userInfo']['userId']??false;}
class Session{static function setSession($key,$value){$_SESSION[$key]=$value;}}
