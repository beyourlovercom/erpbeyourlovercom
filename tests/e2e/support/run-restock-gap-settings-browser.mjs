import {createDisposableRun,cleanupDisposableRun,runManagedChild} from './e2e-environment.mjs';
import {chromium} from '@playwright/test';
import {spawn} from 'node:child_process';
import assert from 'node:assert/strict';
import {mkdir} from 'node:fs/promises';
import path from 'node:path';
process.env.BYL_E2E_BROWSER='chrome';
const hold=process.env.BYL_GAP_SETTINGS_OWNER_UAT==='1';
let run,server,browser;
try{
  run=await createDisposableRun();
  const env={...run.env,ERP_RESTOCK_GAP_ENABLED:'true',INVENTORY_SKU_LEVEL_GATE_ENABLED:'false',UAT_ADMIN_PASSWORD:run.env.BYL_E2E_ACTIVE_PASSWORD,UAT_OWNER_PASSWORD:run.env.BYL_E2E_ACTIVE_PASSWORD,UAT_LOGISTICS_PASSWORD:run.env.BYL_E2E_ACTIVE_PASSWORD,UAT_RESTRICTED_PASSWORD:run.env.BYL_E2E_ACTIVE_PASSWORD,UAT_PROCUREMENT_PASSWORD:run.env.BYL_E2E_ACTIVE_PASSWORD};
  await runManagedChild('php',['artisan','migrate','--force','--quiet'],{env,timeout:30000});
  await runManagedChild('php',['artisan','db:seed','--class=LocalUatSeeder','--force'],{env,timeout:30000,stdio:'ignore'});
  const fixture=mode=>runManagedChild('php',['tests/e2e/support/provision-restock-gap.php',mode],{env,timeout:30000});
  await fixture('seed-scope');
  server=spawn('php',['artisan','serve','--host=127.0.0.1','--port='+run.port],{env,stdio:'ignore'});
  const base=env.BYL_E2E_BASE_URL;
  let ready=false;
  for(let i=0;i<80;i++){try{if((await fetch(base+'/login')).ok){ready=true;break}}catch{}await new Promise(r=>setTimeout(r,250))}
  assert(ready,'server ready');
  browser=await chromium.launch({channel:'chrome',headless:!hold});
  let context=await browser.newContext({viewport:{width:1500,height:900},baseURL:base});
  await context.route('**/*',r=>new URL(r.request().url()).hostname==='127.0.0.1'?r.continue():r.abort());
  let page=await context.newPage();page.setDefaultTimeout(12000);
  const errors=[];page.on('pageerror',e=>{errors.push(e.message);console.log('PAGE_ERROR',e.message)});
  const login=async(email)=>{await page.goto('/login');await page.getByLabel('邮箱').fill(email);await page.locator('input[name=password]').fill(env.UAT_ADMIN_PASSWORD);await page.getByRole('button',{name:'登录系统'}).click();await page.waitForURL(u=>u.pathname!=='/login')};
  const go=async(state='needs_action')=>{await page.goto('/inventory/restock-gaps?state='+state+'&q=UAT-GAP');await page.locator('.gap-grid').waitFor()};
  const row=sku=>page.locator('.ag-row').filter({hasText:sku}).first();
  const open=async(sku)=>{const cell=page.locator('.gap-grid [col-id="sku"]').filter({hasText:sku}).first();await cell.waitFor();const id=await cell.locator('xpath=ancestor::*[@row-index][1]').getAttribute('row-index');const button=page.locator('.gap-grid .ag-row[row-index="'+id+'"] button.gap-link');await button.click();await page.locator('dialog[open]').waitFor()};
  const close=()=>page.locator('dialog').getByRole('button',{name:'关闭',exact:true}).click();
  const tab=async(state,label)=>{await page.locator('.gap-tabs').getByRole('button',{name:new RegExp(label)}).click();await page.waitForURL(u=>u.searchParams.get('state')===state)};
  await login('admin@local.test');
  await page.goto('/inventory/restock-gaps?state=needs_action&q=UAT-FACTORY-SCOPE');
  await open('UAT-FACTORY-SCOPE');assert.match(await page.locator('dialog[open]').innerText(),/中国工厂 · 两个月需求 60 件/);assert.match(await page.locator('dialog[open]').innerText(),/人工设定需求/);await close();
  await go();
  await page.getByRole('link',{name:'预警设置',exact:true}).click();
  await page.waitForURL(u=>u.pathname.endsWith('/restock-gaps/settings'));
  const factoryBox=page.locator('.scope-warehouses label').filter({hasText:'FACTORY'}).getByRole('checkbox');assert(await factoryBox.isChecked());await factoryBox.uncheck();assert(!(await factoryBox.isChecked()));await factoryBox.check();
  const search=page.getByLabel('搜索产品');await search.fill('UAT-MULTI&SKU');const multi=page.getByLabel('纳入 UAT-MULTI&SKU',{exact:true});await multi.waitFor();assert(await multi.isDisabled());assert(!(await multi.isChecked()));await page.getByRole('button',{name:'纳入筛选结果'}).click();assert(!(await multi.isChecked()));await search.fill('UAT-GAP-RISK');
  const captureDir=process.env.BYL_GAP_SETTINGS_CAPTURE_DIR;
  if(captureDir){assert(path.isAbsolute(captureDir));await mkdir(captureDir,{recursive:true});}
  const capture=async(name,locator)=>{if(captureDir)await locator.screenshot({path:path.join(captureDir,name+'.png'),animations:'disabled'})};
  const checkbox=page.getByLabel('纳入 UAT-GAP-RISK',{exact:true});await checkbox.waitFor();assert(await checkbox.isChecked());
  await page.getByLabel('产品标签').selectOption({label:'UAT 爆款'});await checkbox.waitFor();await capture('01-settings',page.locator('.scope-workspace'));await page.getByLabel('产品标签').selectOption({label:'全部标签'});
  await page.getByRole('button',{name:'单仓设置',exact:false}).first().click();
  const d=page.locator('dialog[open]');await d.waitFor();
  const wc=d.locator('label').filter({hasText:'MorePlus'}).getByRole('checkbox');await wc.uncheck();await d.getByRole('button',{name:'确认单仓设置'}).click();await d.waitFor({state:'hidden'});
  await page.getByRole('button',{name:'预览并保存'}).click();await d.waitFor();assert.match(await d.innerText(),/暂停已有记录/);assert(await d.getByRole('button',{name:'确认保存'}).isDisabled());await capture('02-preview',d);await d.getByLabel('确认修改预警范围并重新计算').check();await d.getByRole('button',{name:'确认保存'}).click();await d.waitFor({state:'hidden'});await page.getByRole('status').filter({hasText:'预警范围已保存'}).waitFor();
  await page.getByRole('link',{name:'返回预警列表'}).click();await page.getByRole('button',{name:/已暂停监控 · 1/}).click();await page.waitForURL(u=>u.searchParams.get('state')==='paused');await open('UAT-GAP-RISK');assert.match(await page.locator('dialog[open]').innerText(),/暂停时保留的风险快照/);assert.equal(await page.locator('dialog[open]').getByRole('button',{name:'确认方案 · 转入跟进中'}).count(),0);await close();
  await page.getByRole('link',{name:'预警设置',exact:true}).click();await page.getByRole('button',{name:'恢复默认范围'}).click();await d.waitFor();await d.getByRole('button',{name:'恢复默认',exact:true}).click();await d.waitFor({state:'hidden'});await page.getByRole('button',{name:'预览并保存'}).click();await d.waitFor();await d.getByLabel('确认修改预警范围并重新计算').check();await d.getByRole('button',{name:'确认保存'}).click();await d.waitFor({state:'hidden'});await page.getByRole('status').filter({hasText:'预警范围已保存'}).waitFor();
  await page.getByLabel('仅选中的产品').check();await page.getByLabel('搜索产品').fill('UAT-GAP-RISK');await page.getByRole('button',{name:'排除筛选结果'}).click();assert(!(await checkbox.isChecked()));await page.getByRole('button',{name:'纳入筛选结果'}).click();assert(await checkbox.isChecked());await page.getByRole('button',{name:'取消修改'}).click();await page.getByLabel('全部符合条件的产品').waitFor();assert(await page.getByLabel('全部符合条件的产品').isChecked());
  await page.setViewportSize({width:390,height:844});assert(await page.getByRole('button',{name:'恢复默认范围'}).isVisible());
  await context.close();context=await browser.newContext({viewport:{width:390,height:844},baseURL:base});await context.route('**/*',r=>new URL(r.request().url()).hostname==='127.0.0.1'?r.continue():r.abort());page=await context.newPage();page.setDefaultTimeout(15000);page.on('pageerror',e=>errors.push(e.message));await login('restricted@example.test');await go();assert.equal(await page.getByRole('link',{name:'预警设置',exact:true}).count(),0);assert.equal((await page.goto('/inventory/restock-gaps/settings')).status(),403);
  assert.deepEqual(errors,[]);console.log('RESTOCK_SCOPE_BROWSER_PASS');
  if(hold){await context.close();context=await browser.newContext({viewport:{width:1500,height:900},baseURL:base});await context.route('**/*',r=>new URL(r.request().url()).hostname==='127.0.0.1'?r.continue():r.abort());page=await context.newPage();page.setDefaultTimeout(15000);await login('admin@local.test');await page.goto('/inventory/restock-gaps/settings');await page.getByRole('button',{name:'恢复默认范围'}).waitFor();await page.bringToFront();console.log('OWNER_UAT_READY '+page.url());await new Promise(resolve=>browser.on('disconnected',resolve));}
}finally{if(browser)await browser.close();if(server)server.kill('SIGTERM');if(run)await cleanupDisposableRun(run.runRoot)}
