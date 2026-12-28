<?php
// R9 separate-origin adapter: only the signed private relay may reach this PHP runtime.
// This file is deployed to a distinct native root and session directory.
function r9deny(int $status,string $msg='SEO access denied'): never {http_response_code($status);exit($msg);}
$uri=$_SERVER['ANDY_ORIGINAL_URI']??null;
$actor=$_SERVER['HTTP_X_ANDY_R9_ACTOR']??null;
$binding=$_SERVER['HTTP_X_ANDY_R9_BINDING']??null;
$proof=$_SERVER['HTTP_X_ANDY_R9_PROOF']??null;
$trusted=getenv('ANDY_R9_UPSTREAM_PROOF');
header('Cache-Control: private, no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
if(!is_string($trusted)||!preg_match('/\A[a-f0-9]{64}\z/D',$trusted)||!is_string($proof)||!hash_equals($trusted,$proof)
 ||($_SERVER['HTTP_HOST']??'')!=='seo.beyourlover.com'
 ||!is_string($actor)||!preg_match('/\A[1-9][0-9]{0,9}\z/D',$actor)
 ||!is_string($binding)||!preg_match('/\A[a-f0-9]{64}\z/D',$binding))r9deny(403);
if(!is_string($uri)||strlen($uri)>4096||!str_starts_with($uri,'/')||str_starts_with($uri,'//')||preg_match('/[\x00-\x20\x7f\\\\#]/',$uri))r9deny(400);
$path=explode('?',$uri,2)[0];
if(!preg_match('~\A/[A-Za-z0-9_./-]*\z~D',$path)||preg_match('~(?:^|/)\.{1,2}(?:/|$)|//~',$path))r9deny(400);
$_SERVER['REQUEST_URI']=$uri;
$_SERVER['QUERY_STRING']=parse_url($uri,PHP_URL_QUERY)??'';
parse_str($_SERVER['QUERY_STRING'],$_GET);$_REQUEST=array_merge($_GET,$_POST);
$requestedGet=$_GET;$requestedPost=$_POST;
$method=$_SERVER['REQUEST_METHOD']??'GET';
if($method==='HEAD'){$_SERVER['REQUEST_METHOD']=$method='GET';}
$sec=$_GET['sec']??'';
if(!is_string($sec)||!in_array($method,['GET','POST'],true))r9deny(403);
$read=[
 '/' => ['','news','showdiv','sync_all_se'],'/index.php'=>['','news','showdiv','sync_all_se'],
 '/admin-panel.php'=>['','myprofile','alerts'],
 '/dashboard.php'=>[''],'/overview.php'=>['','page-overview','page-overview-data','keyword-overview','keyword-overview-data','reports_dashboard'],
 '/keywords.php'=>['','reports','keywordbox','edit','new','import'],
 '/websites.php'=>['','edit','new','newweb','listSitemap'],
 '/rank.php'=>['','reports','graphical-reports','summarizetrend'],
 '/reports.php'=>['','serpresults','aiosources','aiocompetitorkeywords','serparchive','show-info','kwchecker','reportsum','schedule','report_gen_logs'],
 '/graphical-reports.php'=>['','graph'],
 '/backlinks.php'=>['','reports','graphical-reports','summarizetrend'],
 '/pagespeed.php'=>['','reports','graphical-reports'],
 '/saturationchecker.php'=>['','saturation','reports','graphical-reports','summarizetrend'],
 '/siteauditor.php'=>['','new','edit','viewreports','pagedetails','showreport','showsettings','scoreinfo','croncommand'],
 '/webmaster-tools.php'=>['','viewWebsiteSearchReports','viewKeywordSearchReports','viewKeywordSearchSummary','viewWebsiteSearchSummary','viewWebsiteSearchGraphReports','viewKeywordSearchGraphReports','keywordbox'],
 '/analytics.php'=>['','viewAnalyticsSummary','viewAnalyticsReports','viewAnalyticsGraphReports','source_box'],
 '/website_analytics_dashboard.php'=>[''],'/analytics_dashboard.php'=>['','summarizetrafficsearch'],
 '/search_console_dashboard.php'=>['','summarizetrafficsearch'],'/siteauditor_dashboard.php'=>[''],
 '/social_media_dashboard.php'=>[''],'/review_dashboard.php'=>[''],'/directory_submission_dashboard.php'=>[''],
 '/directories.php'=>['','reports','skipped','checksub','featured','directorymgr','dirstatus','showcheckdir'],
 '/review.php'=>['','reportSummary','viewDetailedReports','viewGraphReports','summarizetrend','linkSelectBox'],
 '/social_media.php'=>['','reportSummary','viewDetailedReports','viewGraphReports','summarizetrend','linkSelectBox'],
 '/sitemap.php'=>['','showlog'],'/searchengine.php'=>['','edit'],
 '/seo-tools.php'=>[''],'/seo-tools-manager.php'=>['','edit'],
 '/seo-plugins.php'=>['','show'],'/andy-content.php'=>[''],
 '/users.php'=>['','my-profile','myprofile','edit-profile','website-access-manager'],
 '/user-types-manager.php'=>['','edit'],'/alerts.php'=>['','fetch_alerts','alert_info'],
 '/log.php'=>['','mail','crawl_log_details','mail_log_details'],
 '/settings.php'=>['','aboutus','version','check_daily_notices'],'/support.php'=>[''],
 '/aivisibility.php'=>['','overview','report','aioverview','botreport','export-botreport','export-robots-audit','export-overview'],
 '/ai-perception.php'=>['','tracking','view-result'],'/recommendations_dashboard.php'=>[''],
 '/schema-generator.php'=>[''],'/moz.php'=>[''],'/archive.php'=>[''],'/feature_tour.php'=>[''],
 '/blog.php'=>[''],'/custom_js.php'=>[''],'/custom_style.php'=>['']
];
if(!isset($read[$path])||($method==='GET'&&!in_array($sec,$read[$path],true)))r9deny(403);
$draftPost=$path==='/andy-content.php'&&($_POST['andy_action']??null)==='save_research';
$readAlerts=$path==='/alerts.php'&&($_POST['sec']??null)==='fetch_alerts'&&in_array($_POST['view']??null,['0',''],true);
if($method==='POST'&&((!$draftPost&&!$readAlerts)||($_SERVER['HTTP_ORIGIN']??'')!=='https://seo.beyourlover.com'))r9deny(403);
if(!chdir($_SERVER['DOCUMENT_ROOT']))r9deny(503);
$_SERVER['SCRIPT_NAME']=$path==='/'?'/index.php':$path;
$_SERVER['PHP_SELF']=$_SERVER['SCRIPT_NAME'];
require_once __DIR__.'/includes/sp-load.php';
$rows=$dbConn->select("SELECT b.native_user_id,b.website_id,u.lang_code,u.utype_id,t.user_type FROM andy_private_uat_identity b JOIN users u ON u.id=b.native_user_id JOIN usertypes t ON t.id=u.utype_id JOIN andy_content_acl a ON a.user_id=b.native_user_id AND a.website_id=b.website_id WHERE b.erp_user_id=".intval($actor)." AND b.policy_mode='erp_live_1340' AND b.enabled=1 AND b.expires_at_utc>UTC_TIMESTAMP() AND u.status=1 AND u.confirm=1 AND t.status=1 AND t.user_type='admin' AND t.access_type='write' AND (u.expiry_date IS NULL OR u.expiry_date>=CURRENT_DATE())");
if(!is_array($rows)||count($rows)!==1||empty($rows[0]['native_user_id'])||empty($rows[0]['website_id']))r9deny(403,'SEO account mapping is not available');
$row=$rows[0];$id=intval($row['native_user_id']);$site=intval($row['website_id']);
// Native admin reports are not fully site-filtered. If any additional real
// site exists outside the approved mapping, deny the public bridge rather
// than silently exposing it. The original inert seed site is known synthetic.
$scopeCheck=$dbConn->select("SELECT COUNT(*) AS n FROM websites WHERE id<>$site AND COALESCE(url,'')<>'https://andy-seo-uat.example.invalid/'",true);
if(!is_array($scopeCheck)||!array_key_exists('n',$scopeCheck)||intval($scopeCheck['n'])!==0)r9deny(403,'Native site scope requires review');
foreach(['andy_website_id','website_id','websiteId','site_id','siteId','website'] as $field){
 foreach([$requestedGet,$requestedPost] as $input){
  if(isset($input[$field])&&(!is_scalar($input[$field])||!preg_match('/\A[1-9][0-9]*\z/D',(string)$input[$field])||intval($input[$field])!==$site))r9deny(403,'Website grant mismatch');
 }
}
// The native full administrator view is limited to the pre-existing
// verified owner mapping. No staff account or site grant is created by SSO.
// Future scoped users require explicit native role/website validation.
if((int)isLoggedIn()!==$id||!isset($_SESSION['andy_r9_binding'])||!hash_equals((string)$_SESSION['andy_r9_binding'],$binding)){
 if($method!=='GET')r9deny(409,'Refresh SEO session');
 if(session_status()!==PHP_SESSION_ACTIVE||!session_regenerate_id(true))r9deny(503,'Session creation failed');
 $_SESSION=[];
 Session::setSession('userInfo',['userId'=>$id,'userType'=>$row['user_type'],'userTypeId'=>intval($row['utype_id']),'lang_code'=>$row['lang_code']]);
 Session::setSession('lang_code',$row['lang_code']);Session::setSession('text','');
 $_SESSION['andy_r9_binding']=$binding;
 header('Location: '.$uri,true,303);exit;
}
if($path==='/settings.php'&&$sec==='check_daily_notices'){header('Content-Type: application/json');echo '{"spapi_upgrade":false,"version_outdated":false}';exit;}
if(($path==='/'||$path==='/index.php')&&in_array($sec,['news','sync_all_se'],true)){header('Content-Type: text/html; charset=utf-8');echo '<small>External synchronization disabled.</small>';exit;}
if(($path==='/'||$path==='/index.php')&&$sec==='showdiv'&&(!is_string($requestedGet['div_id']??null)||!preg_match('/\A[A-Za-z0-9_-]{1,64}\z/D',$requestedGet['div_id'])))r9deny(403);
if($path==='/seo-plugins.php'&&isset($requestedGet['pid'])){
 if(isset($requestedGet['action'])&&$requestedGet['action']!=='index')r9deny(403,'Unsupported plugin action');
 if(!is_scalar($requestedGet['pid'])||!preg_match('/\A[1-9][0-9]*\z/D',(string)$requestedGet['pid']))r9deny(403);
 $plugin=$dbConn->select("SELECT name FROM seoplugins WHERE id=".intval($requestedGet['pid'])." AND status=1 AND installed=1",true);
 if(($plugin['name']??null)!=='AndyContentGrowth')r9deny(403,'Plugin scope requires separate review');
}
$file=$_SERVER['DOCUMENT_ROOT'].($path==='/'?'/index.php':$path);
if(!is_file($file))r9deny(404);
require $file;
