import { createDisposableRun, cleanupDisposableRun, runManagedChild, assertRuntimeEnvironment } from './e2e-environment.mjs';
import { chromium } from '@playwright/test';
import { spawn } from 'node:child_process';
import assert from 'node:assert/strict';
process.env.BYL_E2E_BROWSER='chrome';
const hold=process.env.BYL_RESTOCK_OWNER_UAT==='1';
let run, server, browser;
try {
  run=await createDisposableRun();
  const env={...run.env,UAT_ADMIN_PASSWORD:hold?'password':run.env.BYL_E2E_ACTIVE_PASSWORD,UAT_OWNER_PASSWORD:run.env.BYL_E2E_ACTIVE_PASSWORD,UAT_LOGISTICS_PASSWORD:run.env.BYL_E2E_ACTIVE_PASSWORD,UAT_RESTRICTED_PASSWORD:run.env.BYL_E2E_ACTIVE_PASSWORD,UAT_PROCUREMENT_PASSWORD:run.env.BYL_E2E_ACTIVE_PASSWORD};
  await runManagedChild('php',['tests/e2e/support/provision-users.php','--runtime-preflight'],{env,timeout:30000});
  await runManagedChild('php',['artisan','migrate','--force','--quiet'],{env,timeout:30000});
  assertRuntimeEnvironment(env,run.runRoot,{allowPopulatedDatabase:true});
  await runManagedChild('php',['artisan','db:seed','--class=LocalUatSeeder','--force'],{env,timeout:30000,stdio:'ignore'});
  await runManagedChild('php',['artisan','tinker','--execute=if (!app()->environment("testing") || DB::getDriverName()!=="sqlite" || realpath(DB::connection()->getDatabaseName())!==realpath(getenv("DB_DATABASE"))) throw new RuntimeException("unsafe fixture"); App\\Modules\\Inventory\\Infrastructure\\Models\\Warehouse::create(["slug"=>"uat-restock","code"=>"RTEST","name"=>"UAT Restock Warehouse"]); foreach(["UAT-RESTOCK-414A","UAT-RESTOCK-PINK","UAT-RESTOCK-GREEN"] as $sku) App\\Modules\\Products\\Infrastructure\\Models\\Product::create(["sku"=>$sku,"name"=>$sku,"is_active"=>true]);'],{env,timeout:30000});
  await runManagedChild('php',['tests/e2e/support/provision-independent-restock-scm.php'],{env,timeout:30000});
  server=spawn('php',['artisan','serve','--host=127.0.0.1','--port='+run.port],{env,stdio:'ignore'});
  const base=env.BYL_E2E_BASE_URL;
  let ready=false;
  for(let i=0;i<80;i++){try{if((await fetch(base+'/login')).ok){ready=true;break}}catch{}await new Promise(r=>setTimeout(r,250))}
  assert(ready,'test server not ready');
  browser=await chromium.launch({channel:'chrome',headless:!hold});
  const context=await browser.newContext({viewport:{width:1500,height:900},baseURL:base});
  await context.route('**/*',r=>new URL(r.request().url()).hostname==='127.0.0.1'?r.continue():r.abort());
  context.setDefaultTimeout(12000);
  const page=await context.newPage(); const errors=[];
  page.on('pageerror',e=>errors.push(e.message));
  page.on('dialog',d=>d.accept());
  await page.goto('/login');await page.getByLabel('邮箱').fill('admin@local.test');await page.locator('input[name=password]').fill(env.UAT_ADMIN_PASSWORD);await page.getByRole('button',{name:'登录系统'}).click();await page.waitForURL(u=>u.pathname!=='/login');
  await page.goto('/logistics/independent-restock');
  await page.getByRole('button',{name:'新建备货单'}).click();
  await page.getByLabel('备货单号').fill('UAT-RESTOCK-BROWSER-001');
  await page.getByLabel('目标仓库').selectOption({label:'UAT Restock Warehouse'});
  await page.getByLabel('运输方式').selectOption('sea');
  for(const [sku,qty,pack,rounding] of [['UAT-RESTOCK-414A','200','12','up'],['UAT-RESTOCK-PINK','100','24','up'],['UAT-RESTOCK-GREEN','150','24','down']]){
    await page.getByLabel('搜索 SKU / 商品名称').fill(sku);
    await page.getByRole('button',{name:'搜索',exact:true}).click();
    await page.locator('.results button').filter({hasText:sku}).click();
    const row=page.locator('fieldset tbody tr').filter({hasText:sku});
    await row.locator('input').nth(0).fill(qty);
    await row.locator('input').nth(1).fill(pack);
    await row.locator('select').selectOption(rounding);
  }
  await page.getByText('商品（实际备货 468 件）',{exact:true}).waitFor();
  await page.getByRole('button',{name:'按每箱数量自动生成'}).click();
  await page.getByText('箱明细（28 箱）',{exact:true}).waitFor();
  await page.getByRole('button',{name:'保存草稿'}).click();
  await page.waitForURL(/\/logistics\/independent-restock\/\d+$/);
  await page.getByRole('button',{name:'确认安排并冻结 V1'}).click();
  await page.getByRole('button',{name:'确认完成并冻结 V2'}).waitFor();
  await page.getByText('箱明细（28 箱）',{exact:true}).waitFor();
  const id=page.url().split('/').at(-1);
  const first=(await (await context.request.get('/logistics/independent-restock/'+id,{headers:{Accept:'application/json'}})).json()).versions[0].payload;
  assert.equal(first.lines.reduce((a,l)=>a+l.actual_qty,0),468);
  assert.equal(first.cartons.length,28);
  await page.getByText('V1 · 安排',{exact:false}).click();
  const v1DownloadPromise=page.waitForEvent('download');
  await page.getByRole('link',{name:'下载 V1 初始备货需求版 PI / PL'}).click();
  const v1Download=await v1DownloadPromise;
  assert.equal(v1Download.suggestedFilename(),'restock-'+id+'-V1-PI-PL.xlsx');
  assert.equal(await v1Download.failure(),null);

  const green=page.locator('fieldset tbody tr').filter({hasText:'UAT-RESTOCK-GREEN'});
  await green.locator('input').nth(2).fill('120');
  await page.getByRole('button',{name:'按每箱数量自动生成'}).click();
  await page.getByText('箱明细（27 箱）',{exact:true}).waitFor();
  await page.getByRole('button',{name:'确认完成并冻结 V2'}).click();
  await page.getByText('V2 · 完成',{exact:false}).waitFor();
  const saved=await (await context.request.get('/logistics/independent-restock/'+id,{headers:{Accept:'application/json'}})).json();
  assert.deepEqual(saved.versions[0].payload,first);
  assert.equal(saved.versions[1].payload.lines.reduce((a,l)=>a+l.actual_qty,0),444);
  assert.equal(saved.versions[1].payload.cartons.length,27);
  await page.getByText('V2 · 完成',{exact:false}).click();
  const v2DownloadPromise=page.waitForEvent('download');
  await page.getByRole('link',{name:'下载 V2 最终工厂校对版 PI / PL'}).click();
  const v2Download=await v2DownloadPromise;
  assert.equal(v2Download.suggestedFilename(),'restock-'+id+'-V2-PI-PL.xlsx');
  assert.equal(await v2Download.failure(),null);

  assert.equal(await page.getByRole('button',{name:'保存草稿'}).count(),0);
  const select=page.getByLabel('关联已有批次');
  await select.selectOption('11111111-2222-4333-8444-555555555555');
  await page.getByRole('button',{name:'关联运输批次'}).click();
  await page.locator('.history .box').filter({hasText:'UAT-RESTOCK-TRACK-001'}).waitFor();
  const linked=await (await context.request.get('/logistics/independent-restock/'+id+'/scm',{headers:{Accept:'application/json'}})).json();
  assert.equal(linked.bound.length,1);
  assert.equal(linked.bound[0].qty,444);
  assert.equal(await page.getByRole('button',{name:'取消未发出备货'}).count(),0);
  await page.goto('/inventory/uat-restock');
  await page.getByRole('button',{name:/^库存/}).first().click();
  await page.getByRole('button',{name:/^备货/}).first().click();
  await page.getByText('上架待核实、SCM待关联数量仅提示',{exact:false}).waitFor();
  const state=await page.evaluate(()=>{
    const node=document.querySelector('script[data-page="app"]')??document.querySelector('#app[data-page]');
    if(!node)throw new Error('Missing Inertia page snapshot');
    return JSON.parse(node.tagName==='SCRIPT'?node.textContent:node.getAttribute('data-page'));
  });
  const supplyRows=state.props.restockProjection.rows.filter(r=>r.sku.startsWith('UAT-RESTOCK-'));
  assert.equal(supplyRows.reduce((n,r)=>n+r.confirmed_transit_qty,0),444);
  assert.equal(supplyRows.reduce((n,r)=>n+r.confirmed_preparing_qty,0),0);

  assert.deepEqual(errors,[]);
  console.log('INDEPENDENT_RESTOCK_BROWSER_PASS '+JSON.stringify({V1:{qty:468,cartons:28},V2:{qty:444,cartons:27},immutable:true,downloads:['V1','V2'],linkedScm:444,jsErrors:errors.length}));
  if(hold){
    const detailPage=await context.newPage();
    await detailPage.goto('/logistics/independent-restock/'+id);
    await detailPage.getByRole('link',{name:'下载 V2 最终工厂校对版 PI / PL'}).waitFor();
    const listPage=await context.newPage();await listPage.goto('/logistics/independent-restock');
    await listPage.getByRole('button',{name:'新建备货单'}).waitFor();
    const scmPage=await context.newPage();await scmPage.goto('/logistics/restock');
    await scmPage.getByText('UAT-RESTOCK-TRACK-001',{exact:false}).first().waitFor();
    await detailPage.bringToFront();
    console.log('INDEPENDENT_RESTOCK_OWNER_UAT_READY '+JSON.stringify({base,detail:detailPage.url(),list:listPage.url(),scm:scmPage.url(),projection:page.url(),tabs:4,serverPid:server.pid,revision:process.env.BYL_RESTOCK_SHA??'unknown',database:'isolated synthetic SQLite'}));
    await new Promise(resolve=>{process.once('SIGTERM',resolve);process.once('SIGINT',resolve)});
  }
} finally {
  await browser?.close();
  if(server&&!server.killed){server.kill('SIGTERM');await new Promise(r=>server.once('exit',r))}
  if(run)await cleanupDisposableRun(run.runRoot);
}
