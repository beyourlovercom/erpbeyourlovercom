import { createHash, randomBytes, verify } from 'node:crypto';
import { DatabaseSync } from 'node:sqlite';

const HOST='seo.beyourlover.com', ERP='https://erp.beyourlover.com', ORIGIN='https://'+HOST;
const ISS='erp.beyourlover.com', AUD='seo.beyourlover.com', CONTROL_AUD='seo.beyourlover.com:control';
const HASH=/^[a-f0-9]{64}$/, NONCE=/^[a-f0-9]{32}$/, COOKIE=/^[a-f0-9]{64}$/;
const hash=x=>createHash('sha256').update(x).digest('hex');
const uint=x=>Number.isSafeInteger(x)&&x>=0;
const exact=(obj,keys)=>obj&&typeof obj==='object'&&!Array.isArray(obj)&&Object.keys(obj).sort().join('|')===keys.slice().sort().join('|');
const scopeOK=x=>Array.isArray(x)&&x.length>=1&&x.length<=2&&x[0]==='seo:read'&&(x.length===1||x[1]==='seo:research-draft');
const bindingOK=x=>exact(x,['actor','binding','site','scope'])&&uint(x.actor)&&x.actor>0&&HASH.test(x.binding)&&x.site===2&&scopeOK(x.scope);
const sameScope=(a,b)=>JSON.stringify(a)===JSON.stringify(b);

const READ_ROUTES=Object.freeze({"/":["","news","showdiv","sync_all_se"],"/index.php":["","news","showdiv","sync_all_se"],"/admin-panel.php":["","myprofile","alerts"],"/dashboard.php":[""],"/overview.php":["","page-overview","page-overview-data","keyword-overview","keyword-overview-data","reports_dashboard"],"/keywords.php":["","reports","keywordbox","edit","new","import"],"/websites.php":["","edit","new","newweb","listSitemap"],"/rank.php":["","reports","graphical-reports","summarizetrend"],"/reports.php":["","serpresults","aiosources","aiocompetitorkeywords","serparchive","show-info","kwchecker","reportsum","schedule","report_gen_logs"],"/graphical-reports.php":["","graph"],"/backlinks.php":["","reports","graphical-reports","summarizetrend"],"/pagespeed.php":["","reports","graphical-reports"],"/saturationchecker.php":["","saturation","reports","graphical-reports","summarizetrend"],"/siteauditor.php":["","new","edit","viewreports","pagedetails","showreport","showsettings","scoreinfo","croncommand"],"/webmaster-tools.php":["","viewWebsiteSearchReports","viewKeywordSearchReports","viewKeywordSearchSummary","viewWebsiteSearchSummary","viewWebsiteSearchGraphReports","viewKeywordSearchGraphReports","keywordbox"],"/analytics.php":["","viewAnalyticsSummary","viewAnalyticsReports","viewAnalyticsGraphReports","source_box"],"/website_analytics_dashboard.php":[""],"/analytics_dashboard.php":["","summarizetrafficsearch"],"/search_console_dashboard.php":["","summarizetrafficsearch"],"/siteauditor_dashboard.php":[""],"/social_media_dashboard.php":[""],"/review_dashboard.php":[""],"/directory_submission_dashboard.php":[""],"/directories.php":["","reports","skipped","checksub","featured","directorymgr","dirstatus","showcheckdir"],"/review.php":["","reportSummary","viewDetailedReports","viewGraphReports","summarizetrend","linkSelectBox"],"/social_media.php":["","reportSummary","viewDetailedReports","viewGraphReports","summarizetrend","linkSelectBox"],"/sitemap.php":["","showlog"],"/searchengine.php":["","edit"],"/seo-tools.php":[""],"/seo-tools-manager.php":["","edit"],"/seo-plugins.php":["","show"],"/andy-content.php":[""],"/users.php":["","my-profile","myprofile","edit-profile","website-access-manager"],"/user-types-manager.php":["","edit"],"/alerts.php":["","fetch_alerts","alert_info"],"/log.php":["","mail","crawl_log_details","mail_log_details"],"/settings.php":["","aboutus","version","check_daily_notices"],"/support.php":[""],"/aivisibility.php":["","overview","report","aioverview","botreport","export-botreport","export-robots-audit","export-overview"],"/ai-perception.php":["","tracking","view-result"],"/recommendations_dashboard.php":[""],"/schema-generator.php":[""],"/moz.php":[""],"/archive.php":[""],"/feature_tour.php":[""],"/blog.php":[""],"/custom_js.php":[""],"/custom_style.php":[""]});
const STATIC_ROUTE=/^\/manifest\.json$|^\/(css|js|images|fonts|themes|jquery-ui)\/[A-Za-z0-9_.\/-]+\.(css|js|png|jpg|jpeg|gif|svg|woff2?|ttf|eot|ico|webp|avif)$/;
function parseSigned(token,key,typ,kid){
 if(typeof token!=='string'||token.length>128*1024)return null;
 const parts=token.split('.');if(parts.length!==3||parts.some(p=>!p||!/^[A-Za-z0-9_-]+$/.test(p)))return null;
 try{
  const [h,p,s]=parts, header=JSON.parse(Buffer.from(h,'base64url').toString('utf8'));
  if(!exact(header,['alg','typ','kid'])||header.alg!=='EdDSA'||header.typ!==typ||header.kid!==kid)return null;
  if(!verify(null,Buffer.from(h+'.'+p),key,Buffer.from(s,'base64url')))return null;
  return JSON.parse(Buffer.from(p,'base64url').toString('utf8'));
 }catch{return null}
}
function timing(claim,now,max){
 return uint(claim.iat)&&uint(claim.exp)&&claim.iat<=now+5&&claim.exp>now&&claim.exp-claim.iat>0&&claim.exp-claim.iat<=max;
}
/** Prototype: entirely local request validation. Actual ERP signer, tunnel, native proxy and deployment are not implemented here. */
export class DirectAuth {
 constructor({ticketPublicKey,controlPublicKey,dbPath=':memory:',now=()=>Math.floor(Date.now()/1000),leaseSeconds=60}){
  if(!ticketPublicKey||!controlPublicKey||!uint(leaseSeconds)||leaseSeconds===0||leaseSeconds>120)throw Error('invalid config');
  this.ticketPublicKey=ticketPublicKey;this.controlPublicKey=controlPublicKey;this.now=now;this.leaseSeconds=leaseSeconds;
  this.db=new DatabaseSync(dbPath);
  this.db.exec(`PRAGMA busy_timeout=2000;
   CREATE TABLE IF NOT EXISTS used_jti(jti TEXT PRIMARY KEY,expires INTEGER NOT NULL);
   CREATE TABLE IF NOT EXISTS local_session(cookie_hash TEXT PRIMARY KEY,actor INTEGER NOT NULL,binding TEXT NOT NULL,site INTEGER NOT NULL,scope TEXT NOT NULL,expires INTEGER NOT NULL,floor INTEGER NOT NULL,boot_until INTEGER NOT NULL);
   CREATE TABLE IF NOT EXISTS projection(id INTEGER PRIMARY KEY CHECK(id=1),seq INTEGER NOT NULL,expires INTEGER NOT NULL);
   CREATE TABLE IF NOT EXISTS permitted(binding TEXT PRIMARY KEY,actor INTEGER NOT NULL,site INTEGER NOT NULL,scope TEXT NOT NULL);`);
 }
 exchange(token,{host,origin}){
  if(host!==HOST||origin!==ERP)return null;
  const n=this.now(), c=parseSigned(token,this.ticketPublicKey,'andy-seo-ticket-v1','ticket-1');
  if(!exact(c,['iss','aud','iat','exp','jti','actor','binding','site','scope','floor','session_exp'])
   ||c.iss!==ISS||c.aud!==AUD||!timing(c,n,60)||!NONCE.test(c.jti)||!uint(c.floor)||!uint(c.session_exp)||c.session_exp<=n||c.session_exp-c.iat>7200
   ||!bindingOK({actor:c.actor,binding:c.binding,site:c.site,scope:c.scope}))return null;
  const cookie=randomBytes(32).toString('hex');
  try{
   this.db.exec('BEGIN IMMEDIATE');
   this.db.prepare('DELETE FROM used_jti WHERE expires < ?').run(n);
   this.db.prepare('DELETE FROM local_session WHERE expires <= ?').run(n);
   this.db.prepare('INSERT INTO used_jti VALUES(?,?)').run(c.jti,c.exp);
   this.db.prepare('INSERT INTO local_session VALUES(?,?,?,?,?,?,?,?)').run(hash(cookie),c.actor,c.binding,c.site,JSON.stringify(c.scope),c.session_exp,c.floor,Math.min(c.exp,n+this.leaseSeconds));
   this.db.exec('COMMIT');
  }catch{try{this.db.exec('ROLLBACK')}catch{};return null}
  return {cookie,header:'__Host-andy_seo_session='+cookie+'; Path=/; Secure; HttpOnly; SameSite=Lax; Max-Age='+Math.min(c.session_exp-n,7200)};
 }
 applyProjection(token,{host}){
  if(host!==HOST)return false;
  const n=this.now(),c=parseSigned(token,this.controlPublicKey,'andy-seo-projection-v1','control-1');
  if(!exact(c,['iss','aud','iat','exp','seq','sessions'])||c.iss!==ISS||c.aud!==CONTROL_AUD||!timing(c,n,this.leaseSeconds)||!uint(c.seq)||c.seq===0
   ||!Array.isArray(c.sessions)||c.sessions.length>500||!c.sessions.every(bindingOK)||new Set(c.sessions.map(x=>x.binding)).size!==c.sessions.length)return false;
  try{
   this.db.exec('BEGIN IMMEDIATE');
   const prev=this.db.prepare('SELECT seq FROM projection WHERE id=1').get();
   if(prev&&c.seq<=prev.seq){this.db.exec('ROLLBACK');return false}
   this.db.exec('DELETE FROM permitted');
   const insert=this.db.prepare('INSERT INTO permitted VALUES(?,?,?,?)');
   for(const s of c.sessions)insert.run(s.binding,s.actor,s.site,JSON.stringify(s.scope));
   this.db.prepare('INSERT INTO projection VALUES(1,?,?) ON CONFLICT(id) DO UPDATE SET seq=excluded.seq,expires=excluded.expires').run(c.seq,c.exp);
   this.db.exec('COMMIT');return true;
  }catch{try{this.db.exec('ROLLBACK')}catch{};return false}
 }
 authorize(cookie,{host,method='GET',origin,uri='/',action=null}){
  if(host!==HOST||!COOKIE.test(cookie??'')||!['GET','HEAD','POST'].includes(method))return null;
  if(method==='POST'&&origin!==ORIGIN)return null;
  if(typeof uri!=='string'||!uri.startsWith('/')||uri.startsWith('//')||uri.includes('\\')||uri.includes('#')||/%(?:2f|5c|2e)/i.test(uri))return null;
  const rawPath=uri.split('?')[0];if(!/^\/[A-Za-z0-9_./-]*$/.test(rawPath)||/(?:^|\/)\.{1,2}(?:\/|$)|\/\.|\/\//.test(rawPath))return null;
  const u=new URL(uri,ORIGIN);if(u.origin!==ORIGIN||u.pathname!==rawPath)return null;
  const route=READ_ROUTES[rawPath], staticRead=STATIC_ROUTE.test(rawPath);
  if(!route&&!staticRead)return null;
  if(method!=='POST'&&route&&(u.searchParams.getAll('sec').length>1||!route.includes(u.searchParams.get('sec')??'')))return null;
  if(method==='POST'&&staticRead)return null;
  for(const key of ['andy_website_id','website_id'])if(u.searchParams.getAll(key).some(x=>x!=='2'))return null;
  const n=this.now(),s=this.db.prepare('SELECT * FROM local_session WHERE cookie_hash=?').get(hash(cookie));
  if(!s||s.expires<=n)return null;
  const projection=this.db.prepare('SELECT * FROM projection WHERE id=1').get();
  const scopes=JSON.parse(s.scope);
  if(!projection||projection.seq<=s.floor){
   if(s.boot_until<=n)return null;
  }else{
   if(projection.expires<=n)return null;
   const p=this.db.prepare('SELECT * FROM permitted WHERE binding=?').get(s.binding);
   if(!p||p.actor!==s.actor||p.site!==s.site||!sameScope(JSON.parse(p.scope),scopes))return null;
  }
  if(method==='POST'&&!(u.pathname==='/andy-content.php'&&action==='save_research'&&scopes.includes('seo:research-draft')||u.pathname==='/alerts.php'&&action==='fetch_alerts'))return null;
  return {actor:s.actor,binding:s.binding,site:s.site,scope:scopes};
 }
 sessionState(cookie){
  if(!COOKIE.test(cookie??''))return 'missing';
  const n=this.now(),s=this.db.prepare('SELECT * FROM local_session WHERE cookie_hash=?').get(hash(cookie));
  if(!s||s.expires<=n)return 'missing';
  const p=this.db.prepare('SELECT * FROM projection WHERE id=1').get();
  if(!p||p.seq<=s.floor)return s.boot_until>n?'boot':'stale';
  if(p.expires<=n)return 'stale';
  const allowed=this.db.prepare('SELECT * FROM permitted WHERE binding=?').get(s.binding);
  return allowed&&allowed.actor===s.actor&&allowed.site===s.site&&sameScope(JSON.parse(allowed.scope),JSON.parse(s.scope))?'active':'revoked';
 }
 controlLease(){const p=this.db.prepare('SELECT * FROM projection WHERE id=1').get();return {ready:!!p&&p.expires>this.now(),expires:p?.expires??null,remainingSeconds:Math.max(0,(p?.expires??0)-this.now())}}
 controlHealthy(){return this.controlLease().ready}
 logout(cookie){if(COOKIE.test(cookie??''))this.db.prepare('DELETE FROM local_session WHERE cookie_hash=?').run(hash(cookie));}
 close(){this.db.close()}
}
