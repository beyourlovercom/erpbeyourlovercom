const assert=require('node:assert/strict'),fs=require('node:fs');
if(process.env.R9_FIXTURE_OPT_IN!=='yes')throw Error('explicit isolated fixture opt-in required');
const {chromium}=require(process.env.R9_PLAYWRIGHT_MODULE||'playwright');
const erp='https://erp.beyourlover.com',seo='https://seo.beyourlover.com';
(async()=>{
 const browser=await chromium.launch({headless:true,executablePath:process.env.R9_CHROME_EXECUTABLE||'/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',args:['--disable-background-networking','--disable-sync','--no-default-browser-check','--no-proxy-server','--host-resolver-rules=MAP erp.beyourlover.com:443 127.0.0.1:18486, MAP seo.beyourlover.com:443 127.0.0.1:18486']});
 const ctx=await browser.newContext({ignoreHTTPSErrors:true,serviceWorkers:'block',viewport:{width:Number(process.env.R9_VIEWPORT_WIDTH||1440),height:Number(process.env.R9_VIEWPORT_HEIGHT||900)}});
 const checks=[],errors=[];const trace=[];
 await ctx.route('**/*',r=>{let u=r.request().url();if(u===erp||u.startsWith(erp+'/')||u===seo||u.startsWith(seo+'/')||u.startsWith('data:')||u.startsWith('blob:'))return r.continue();return r.abort()});
 const page=await ctx.newPage();page.on('response',async r=>{let u=new URL(r.url());if(u.origin===seo||u.pathname==='/seo'||u.pathname==='/login')trace.push({path:u.origin+u.pathname,status:r.status(),origin:(await r.request().allHeaders()).origin||null,fixture:r.headers()['x-andy-r9-fixture']||null})});page.on('pageerror',e=>errors.push(e.message.slice(0,150)));
 try {
   const initial=await page.goto(erp+'/seo',{waitUntil:'domcontentloaded'});
   assert.equal(initial.headers()['x-andy-r9-fixture'],'1','FATAL: not isolated fixture, stop before entering credentials');
   assert.equal(new URL(page.url()).pathname,'/login');
   checks.push('ERP anonymous redirects to real login (isolated)');
   await page.locator('input[name=email]').fill('admin');
   await page.locator('input[name=password]').fill('password');
   await page.locator('button[type=submit]').click();
   await page.waitForURL(u=>u.origin===seo&&u.pathname!=='/_andy_sso_exchange',{timeout:25000});
   await page.locator('#andy-app-switch').waitFor({timeout:25000,state:'attached'});
   checks.push('real ERP login -> one-time POST -> 007 PHP session, no second login');
   const cookies=await ctx.cookies();
   const grant=cookies.find(c=>c.name==='__Host-andy_seo_session');
   assert(grant&&grant.domain==='seo.beyourlover.com'&&grant.secure&&grant.httpOnly);
   let native=cookies.find(c=>c.name==='ANDYSEO_NATIVE');
   assert(native&&native.domain==='seo.beyourlover.com'&&native.secure&&native.httpOnly);
   const erpCookie=cookies.find(c=>c.httpOnly&&c.domain==='erp.beyourlover.com'&&!c.name.startsWith('remember_'));
   assert(erpCookie&&erpCookie.domain==='erp.beyourlover.com',JSON.stringify(cookies.map(c=>({name:c.name,domain:c.domain,secure:c.secure,httpOnly:c.httpOnly}))));
   checks.push('host-isolated Secure HttpOnly grant and native cookies');
   let r=await page.goto(seo+'/andy-content.php?andy_website_id=2&section=keywords');
   assert.equal(r.headers()['x-andy-r9-fixture'],'1');assert.equal(r.status(),200);await page.locator('#andy-r8-catalog').waitFor({timeout:25000});assert((await page.locator('#andy-r8-catalog').innerText()).includes('synthetic test keyword'));
   checks.push('SEO native actual R8 keywords and synthetic row 200');
   if(process.env.R9_FIXTURE_SCREENSHOT)await page.screenshot({path:process.env.R9_FIXTURE_SCREENSHOT});
   assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+2));
   checks.push('native viewport layout fits');
   r=await page.goto(seo+'/andy-content.php?andy_website_id=999999&section=keywords');assert.equal(r.status(),403);
   checks.push('cross-site denied');
   r=await page.goto(seo+'/config/sp-config.php');assert.equal(r.status(),403);checks.push('protected file denied');
   const ep=await ctx.newPage();r=await ep.goto(erp+'/login');
   assert.equal(r.headers()['x-andy-r9-fixture'],'1'); // already logged in -> dashboard or home
   let outcome=await ep.evaluate(async()=>{
      const cookie=document.cookie.split('; ').find(x=>x.startsWith('XSRF-TOKEN='));
      if(!cookie)return 'missing_csrf';
      const res=await fetch('/logout',{method:'POST',headers:{'X-XSRF-TOKEN':decodeURIComponent(cookie.slice('XSRF-TOKEN='.length)),'X-Requested-With':'XMLHttpRequest','Accept':'application/json'},credentials:'same-origin'});
      return res.status;
   });
   assert([200,204,302].includes(outcome),'logout response '+outcome);checks.push('ERP authentic logout completed');
   r=await page.goto(seo+'/dashboard.php',{waitUntil:'domcontentloaded'});assert.equal(r.headers()['x-andy-r9-fixture'],'1');assert.equal(new URL(page.url()).origin,erp);assert.equal(new URL(page.url()).pathname,'/login');checks.push('SEO grant revoked automatically after ERP logout');
   console.log(JSON.stringify({checks,errors,fixtureOnly:true,fullNative:true,actualPrivateTls:true,background4xx:trace.filter(r=>r.status>=400&&r.path!==seo+'/andy-content.php'&&r.path!==seo+'/config/sp-config.php')},null,2));
 } catch(e){console.log(JSON.stringify({checks,errors,trace,failed:String(e),current:page.url(),body:(await page.locator('body').innerText()).slice(0,250)},null,2));process.exitCode=1;}
 finally{await browser.close()}
})().catch(e=>{console.error(e);process.exitCode=1});
