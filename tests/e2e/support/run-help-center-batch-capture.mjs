import {createDisposableRun,cleanupDisposableRun,runManagedChild,assertRuntimeEnvironment} from './e2e-environment.mjs';
import {chromium} from '@playwright/test'; import {spawn} from 'node:child_process'; import assert from 'node:assert/strict'; import {mkdir,readFile,writeFile} from 'node:fs/promises'; import path from 'node:path';
process.env.BYL_E2E_BROWSER='chrome';
const out=process.env.BYL_GUIDE_CAPTURE_DIR;
if(!out||!path.isAbsolute(out))throw Error('Provide absolute BYL_GUIDE_CAPTURE_DIR');
const all=JSON.parse(await readFile('resources/content/manuals/help-center-catalog.json','utf8'));
const catalog=all.filter(x=>!process.env.BYL_GUIDE_ONLY || x.slug===process.env.BYL_GUIDE_ONLY);assert(catalog.length);
await mkdir(out,{recursive:true});
let run,server,browser;
const records=[];
try {
 run=await createDisposableRun();const env={...run.env,UAT_KOL_MANAGER_PASSWORD:run.env.BYL_E2E_ACTIVE_PASSWORD,UAT_KOL_SPECIALIST_PASSWORD:run.env.BYL_E2E_ACTIVE_PASSWORD,UAT_ADMIN_PASSWORD:run.env.BYL_E2E_ACTIVE_PASSWORD,UAT_OWNER_PASSWORD:run.env.BYL_E2E_ACTIVE_PASSWORD,UAT_LOGISTICS_PASSWORD:run.env.BYL_E2E_ACTIVE_PASSWORD,UAT_RESTRICTED_PASSWORD:run.env.BYL_E2E_ACTIVE_PASSWORD,UAT_PROCUREMENT_PASSWORD:run.env.BYL_E2E_ACTIVE_PASSWORD};
 await runManagedChild('php',['tests/e2e/support/provision-users.php','--runtime-preflight'],{env,timeout:30000});
 await runManagedChild('php',['artisan','migrate','--force','--quiet'],{env,timeout:30000});assertRuntimeEnvironment(env,run.runRoot,{allowPopulatedDatabase:true});
 await runManagedChild('php',['artisan','db:seed','--class=LocalUatSeeder','--force'],{env,timeout:30000});
 if(catalog.some(x=>x.slug==='kol-approvals')){
  await runManagedChild('php',['artisan','db:seed','--class=KolM14BOwnerUatSeeder','--force'],{env,timeout:30000});
  const fixture='if (!app()->environment("testing") || DB::getDriverName()!=="sqlite" || realpath(DB::connection()->getDatabaseName())!==realpath(getenv("DB_DATABASE")) || getenv("BYL_E2E_DISPOSABLE")!=="true") throw new RuntimeException("unsafe fixture"); $u=App\\Modules\\Identity\\Infrastructure\\Models\\User::where("email","kol.manager@local.test")->firstOrFail(); App\\Modules\\Kol\\Infrastructure\\Models\\Kol::where("contact_email","uat-m14b-pending@example.test")->update(["approval_manager_id"=>$u->id]);';
  await runManagedChild('php',['artisan','tinker','--execute='+fixture],{env,timeout:30000});
 }
 server=spawn('php',['artisan','serve','--host=127.0.0.1','--port='+run.port],{env,stdio:'ignore'}); const base=env.BYL_E2E_BASE_URL;
 let ready=false;for(let i=0;i<80;i++){try{if((await fetch(base+'/login')).ok){ready=true;break}}catch{}await new Promise(r=>setTimeout(r,250))}assert(ready);
 browser=await chromium.launch({channel:'chrome',headless:true});
 const context=await browser.newContext({viewport:{width:1500,height:950},baseURL:base});
 // All browser traffic stays on the disposable local ERP. Never execute business writes.
 await context.route('**/*',r=>new URL(r.request().url()).origin===base?r.continue():r.abort());
 const page=await context.newPage();await page.goto('/login');await page.getByLabel('邮箱').fill('admin@local.test');await page.locator('input[name=password]').fill(env.UAT_ADMIN_PASSWORD);await page.getByRole('button',{name:'登录系统'}).click();await page.waitForURL(u=>u.pathname!=='/login');
 const pages=await Promise.all([context.newPage(),context.newPage(),context.newPage()]);
 const managerContext=await browser.newContext({viewport:{width:1500,height:950},baseURL:base});await managerContext.route('**/*',r=>new URL(r.request().url()).origin===base?r.continue():r.abort());
 let managerPage;if(catalog.some(x=>x.slug==='kol-approvals')){managerPage=await managerContext.newPage();await managerPage.goto('/login');await managerPage.getByLabel('邮箱').fill('kol.manager@local.test');await managerPage.locator('input[name=password]').fill(env.UAT_KOL_MANAGER_PASSWORD);await managerPage.getByRole('button',{name:'登录系统'}).click();await managerPage.waitForURL(u=>u.pathname!=='/login');}
 let next=0;
 await Promise.all(pages.map(async p=>{
  p.setDefaultTimeout(7500);let errors=[];p.on('pageerror',e=>errors.push(e.message));
  while(true){const index=next++;if(index>=catalog.length)break;const item=catalog[index];errors=[];
   try {
    const target=item.slug==='kol-approvals'?managerPage:p;
    const response=await target.goto(item.route,{waitUntil:'domcontentloaded',timeout:20000});assert(response?.ok(),'HTTP '+response?.status());
    assert.equal(new URL(target.url()).pathname,new URL(item.route,base).pathname,'unexpected redirect');
    await target.locator('#main-content').waitFor({state:'visible'});
    await target.waitForTimeout(500);
    const evidence=await target.locator('#main-content').evaluate(el=>({title:document.title,headings:[...el.querySelectorAll('h1,h2,h3')].map(e=>e.innerText.trim()).filter(Boolean).slice(0,25),controls:[...el.querySelectorAll('button,a,input,select,textarea,[role=tab]')].filter(e=>e.getBoundingClientRect().width&&e.getBoundingClientRect().height).map(e=>(e.innerText||e.getAttribute('aria-label')||e.getAttribute('placeholder')||e.getAttribute('title')||'').trim()).filter(t=>t&&t.length<100).slice(0,50),body:el.innerText.slice(0,3200)}));
    assert(!/页面暂不可用|服务器错误|Internal Server Error|无权访问/.test(evidence.body),'error page');
    assert(evidence.body.trim().length>20,'empty main content');assert.deepEqual(errors,[]);
    await target.screenshot({path:path.join(out,item.slug+'.png'),animations:'disabled'});
    records.push({slug:item.slug,route:item.route,status:'PASS',...evidence});
    console.log('CAPTURE_PASS '+item.slug+' '+evidence.headings.join(' / ').slice(0,100));
   }catch(e){records.push({slug:item.slug,route:item.route,status:'FAIL',reason:String(e).slice(0,350)});console.log('CAPTURE_FAIL '+item.slug+' '+String(e).slice(0,160))}
  }
 }));
} finally {
 const file=path.join(out,'capture-evidence.json');const prior=process.env.BYL_GUIDE_ONLY?JSON.parse(await readFile(file,'utf8')):[];
 const merged=[...prior.filter(x=>!records.some(y=>x.slug===y.slug)),...records];await writeFile(file,JSON.stringify(merged,null,2));
 await browser?.close();if(server&&server.exitCode===null&&!server.killed){server.kill('SIGTERM');await new Promise(r=>server.once('exit',r))}
 if(run)await cleanupDisposableRun(run.runRoot);
}
console.log('CAPTURE_TOTAL '+JSON.stringify({pass:records.filter(x=>x.status==='PASS').length,fail:records.filter(x=>x.status==='FAIL').length}));if(records.some(x=>x.status==='FAIL'))process.exitCode=1;
