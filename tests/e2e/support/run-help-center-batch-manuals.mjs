import {createDisposableRun,cleanupDisposableRun,runManagedChild,assertRuntimeEnvironment} from './e2e-environment.mjs';
import {chromium} from '@playwright/test'; import {spawn} from 'node:child_process'; import assert from 'node:assert/strict'; import {mkdir,readFile,writeFile} from 'node:fs/promises';import path from 'node:path';
process.env.BYL_E2E_BROWSER='chrome';
const out=process.env.BYL_GUIDE_CAPTURE_DIR;
if(!out||!path.isAbsolute(out))throw Error('Provide absolute BYL_GUIDE_CAPTURE_DIR');
await mkdir(out,{recursive:true});
const catalog=JSON.parse(await readFile('resources/content/manuals/help-center-catalog.json','utf8'));
const manifest=JSON.parse(await readFile('resources/content/manuals/help-center-capture-manifest.json','utf8'));
const proof=new Map(manifest.records.map(r=>[r.slug,r]));
const items=[...catalog,{slug:'independent-restock-v1-v2',category:'库存与备货',title:'海外仓备货 V1 / V2 图文操作教程'}];
const checks=[];let run,server,browser;
try{
 run=await createDisposableRun();const env={...run.env,UAT_ADMIN_PASSWORD:run.env.BYL_E2E_ACTIVE_PASSWORD,UAT_OWNER_PASSWORD:run.env.BYL_E2E_ACTIVE_PASSWORD,UAT_LOGISTICS_PASSWORD:run.env.BYL_E2E_ACTIVE_PASSWORD,UAT_RESTRICTED_PASSWORD:run.env.BYL_E2E_ACTIVE_PASSWORD,UAT_PROCUREMENT_PASSWORD:run.env.BYL_E2E_ACTIVE_PASSWORD};
 await runManagedChild('php',['tests/e2e/support/provision-users.php','--runtime-preflight'],{env,timeout:30000});await runManagedChild('php',['artisan','migrate','--force','--quiet'],{env,timeout:30000});assertRuntimeEnvironment(env,run.runRoot,{allowPopulatedDatabase:true});
 await runManagedChild('php',['artisan','db:seed','--class=LocalUatSeeder','--force'],{env,timeout:30000});await runManagedChild('php',['tests/e2e/support/provision-help-center-batch.php'],{env,timeout:30000});
 server=spawn('php',['artisan','serve','--host=127.0.0.1','--port='+run.port],{env,stdio:'ignore'}); const base=env.BYL_E2E_BASE_URL;
 let ready=false;for(let i=0;i<80;i++){try{if((await fetch(base+'/login')).ok){ready=true;break}}catch{}await new Promise(r=>setTimeout(r,250))}assert(ready);
 browser=await chromium.launch({channel:'chrome',headless:true});const context=await browser.newContext({viewport:{width:1500,height:950},baseURL:base});await context.route('**/*',r=>new URL(r.request().url()).origin===base?r.continue():r.abort());
 const page=await context.newPage();await page.goto('/login');await page.getByLabel('邮箱').fill('admin@local.test');await page.locator('input[name=password]').fill(env.UAT_ADMIN_PASSWORD);await page.getByRole('button',{name:'登录系统'}).click();await page.waitForURL(u=>u.pathname!=='/login');
 await page.goto('/guides/manuals');await page.locator('.guide-results .guide-card').first().waitFor();assert.equal(await page.locator('.guide-results .guide-card').count(),45);
 assert.equal(await page.locator('.guide-category-group').count(),10);await page.screenshot({path:path.join(out,'directory-45.png')});
 await page.getByRole('button',{name:/财务与对账/}).click();assert.equal(await page.locator('.guide-results .guide-card').count(),3);
 await page.getByLabel('搜索教程').fill('缺货结转');await page.locator('.guide-results').getByRole('link',{name:'海外仓备货 V1 / V2 图文操作教程',exact:true}).waitFor();await page.screenshot({path:path.join(out,'search-45.png')});await page.getByLabel('搜索教程').fill('no-match-uat-zz');await page.getByText('没有找到匹配教程。').waitFor();
 const pages=await Promise.all([context.newPage(),context.newPage(),context.newPage()]);let index=0;
 await Promise.all(pages.map(async p=>{let errors=[];p.on('pageerror',e=>errors.push(e.message));while(true){const i=index++;if(i>=items.length)break;const item=items[i];errors=[];const resp=await p.goto('/guides/'+item.slug,{waitUntil:'domcontentloaded'});assert(resp?.ok(),item.slug);await p.locator('.guide-markdown').waitFor();await p.locator('.guide-markdown img').first().waitFor({state:'attached'});const count=await p.locator('.guide-markdown img').count();assert.equal(count,item.slug==='independent-restock-v1-v2'?11:(item.slug==='warehouse-billing-center-v1'?2:1)+(proof.get(item.slug)?.additional_images?.length??0),item.slug);await p.waitForFunction(()=>[...document.querySelectorAll('.guide-markdown img')].every(x=>x.complete&&x.naturalWidth>0));assert.deepEqual(errors,[]);checks.push({slug:item.slug,images:count,status:'PASS'});console.log('MANUAL_RENDER_PASS '+item.slug+' '+count);}}));
 for(const slug of ['orders-master','logistics-allocation','logistics-domestic','logistics-moreplus','sync-orders','warehouse-billing-center-v1']){
   const item=catalog.find(x=>x.slug===slug);await page.goto(item.route);
   const link=page.getByRole('link',{name:'当前页面操作教程'});await link.waitFor();
   assert.equal(await link.getAttribute('href'),'/guides/help/'+slug);assert.equal(await link.getAttribute('target'),'_blank');
   const popup=page.waitForEvent('popup');await link.click();const tab=await popup;await tab.locator('.guide-reader-page').getByRole('heading',{name:item.title,exact:true,level:2}).waitFor();await tab.close();
 }
 console.log('SIX_CONTEXTUAL_HEADER_LINKS_PASS');
 await page.setViewportSize({width:390,height:844});await page.goto('/guides/manuals');await page.getByLabel('搜索教程').waitFor();assert(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth+1));await page.screenshot({path:path.join(out,'mobile-45.png')});
 assert.equal(checks.length,45); console.log('HELP_CENTER_45_MANUALS_10_CATEGORIES_PASS '+JSON.stringify({manuals:checks.length,images:checks.reduce((n,x)=>n+x.images,0)}));
}finally{await writeFile(path.join(out,'manual-render-evidence.json'),JSON.stringify(checks,null,2));await browser?.close();if(server&&server.exitCode===null&&!server.killed){server.kill('SIGTERM');await new Promise(r=>server.once('exit',r))}if(run)await cleanupDisposableRun(run.runRoot)}
