import { createDisposableRun, cleanupDisposableRun, runManagedChild, assertRuntimeEnvironment } from './e2e-environment.mjs';
import { chromium } from '@playwright/test';
import { spawn } from 'node:child_process';
import assert from 'node:assert/strict';
import {readFile,mkdir} from 'node:fs/promises';
import path from 'node:path';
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
  await runManagedChild('php',['artisan','tinker','--execute=if (!app()->environment("testing") || DB::getDriverName()!=="sqlite" || realpath(DB::connection()->getDatabaseName())!==realpath(getenv("DB_DATABASE")) || getenv("BYL_E2E_DISPOSABLE")!=="true") throw new RuntimeException("unsafe fixture"); $actor=App\\Modules\\Identity\\Infrastructure\\Models\\User::where("email","admin@local.test")->firstOrFail(); $svc=app(App\\Modules\\Guides\\Application\\KnowledgeBaseService::class); $g=$svc->createGuide(["slug"=>"independent-restock-v1-v2","title"=>"海外仓备货 V1 / V2 图文操作教程","content_type"=>"manual","summary"=>"从 V1 需求、工厂返图到 AI 识别、按箱校对、Excel 导出及运输关联。","markdown_body"=>file_get_contents(resource_path("content/manuals/independent-restock-v1-v2.md"))],$actor); $svc->setGuidePublished($g,true,$actor);'],{env,timeout:30000});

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
  page.on('pageerror',e=>{errors.push(e.stack??e.message);console.log('BROWSER_PAGE_ERROR',e.stack??e.message)});
  const nativeDialogs=[];
  page.on('dialog',async d=>{nativeDialogs.push(d.message());await d.dismiss()});
  async function confirmInPage(target,label='确认继续'){
    const modal=target.getByRole('alertdialog',{name:'请确认操作'});
    await modal.waitFor();
    await modal.getByRole('button',{name:label,exact:true}).click();
    await modal.waitFor({state:'hidden'});
  }
  await page.goto('/login');await page.getByLabel('邮箱').fill('admin@local.test');await page.locator('input[name=password]').fill(env.UAT_ADMIN_PASSWORD);await page.getByRole('button',{name:'登录系统'}).click();await page.waitForURL(u=>u.pathname!=='/login');
  const captureDir=process.env.BYL_RESTOCK_GUIDE_CAPTURE_DIR;
  const capture=async (name,locator)=>{if(!captureDir)return;await mkdir(captureDir,{recursive:true});await locator.screenshot({path:path.join(captureDir,name+'.png'),animations:'disabled'});};
  await page.goto('/logistics/independent-restock');
  const restockGuideLink=page.getByRole('link',{name:'备货操作教程 ↗'});
  assert.equal(await restockGuideLink.getAttribute('href'),'/guides/independent-restock-v1-v2');
  assert.equal(await restockGuideLink.getAttribute('target'),'_blank');
  await page.getByRole('button',{name:'新建备货单'}).click();
  assert.match(await page.getByLabel('备货单号').inputValue(),/^007-BH-[0-9]{8}-[A-F0-9]{10}$/);
  await page.getByLabel('备货单号').fill('UAT-RESTOCK-BROWSER-001');
  await page.getByLabel('目标仓库').selectOption({label:'UAT Restock Warehouse'});
  await page.getByLabel('运输方式').selectOption('sea');
  await page.getByRole('button',{name:'读取仓库备货建议'}).click();
  await page.getByText('已导入 3 个新 SKU；原有需求数量保持不变。',{exact:true}).waitFor();

  for(const [sku,qty,pack,rounding] of [['UAT-RESTOCK-414A','200','12','up'],['UAT-RESTOCK-PINK','100','24','up'],['UAT-RESTOCK-GREEN','150','24','down']]){
    const row=page.locator('fieldset tbody tr').filter({hasText:sku});
    await row.locator('input').nth(0).fill(qty);
    await row.locator('input').nth(1).fill(pack);
    await row.locator('select').selectOption(rounding);
  }
  const firstProduct=page.locator('fieldset tbody tr').filter({hasText:'UAT-RESTOCK-414A'});
  await firstProduct.getByRole('button',{name:'参数',exact:true}).click();
  const dialog=page.getByRole('dialog',{name:'产品包装参数'});
  await dialog.getByText('产品主档尺寸：',{exact:false}).waitFor();
  assert.equal(await dialog.locator('h2').evaluate(el=>getComputedStyle(el).color),'rgb(17, 17, 17)');
  for(const [label,value] of [['单件长 cm','10'],['单件宽 cm','8'],['单件高 cm','6'],['单件毛重 kg','0.9'],['整箱长 cm','58.8'],['整箱宽 cm','33.6'],['整箱高 cm','32.2'],['整箱毛重 kg','15.5']])await dialog.getByLabel(label,{exact:true}).fill(value);
  await dialog.getByRole('button',{name:'应用参数'}).click();
  await dialog.waitFor({state:'hidden'});
  const shared=await (await context.request.get('/logistics/independent-restock/products/'+(await context.request.get('/logistics/independent-restock/products?q=UAT-RESTOCK-414A',{headers:{Accept:'application/json'}}).then(r=>r.json()))[0].id+'/parameters',{headers:{Accept:'application/json'}})).json();
  assert.equal(shared.parameters.unit_length_cm,10);
  assert.equal(shared.parameters.carton_gross_weight_kg,15.5);
  await page.getByRole('button',{name:'读取仓库备货建议'}).click();
  await page.getByText('已导入 0 个新 SKU；原有需求数量保持不变。',{exact:true}).waitFor();
  await page.getByText('商品（实际备货 468 件）',{exact:true}).waitFor();
  await page.getByRole('button',{name:'按每箱数量自动生成'}).click();
  await page.getByText('箱明细（28 箱）',{exact:true}).waitFor();
  await capture('02-v1',page.locator('fieldset').first());
  const cell=page.locator('[data-testid="erp-global-grid-v1"] .ag-row [col-id="carton_no"]').first();
  await cell.waitFor({state:'attached'});
  await page.locator('.oms-grid').last().scrollIntoViewIfNeeded();
  await cell.waitFor();

  await page.getByRole('button',{name:'保存草稿'}).click();
  await page.waitForURL(/\/logistics\/independent-restock\/\d+$/);
  await page.getByRole('button',{name:'确认安排并生成 V1'}).click();
  await confirmInPage(page,'确认生成 V1');
  await page.getByRole('button',{name:'保存并更新 V1'}).waitFor();
  await capture('03-v1-ready',page.locator('.workspace > .head').first());
  await page.getByText('箱明细（28 箱）',{exact:true}).waitFor();
  const id=page.url().split('/').at(-1);
  const first=(await (await context.request.get('/logistics/independent-restock/'+id,{headers:{Accept:'application/json'}})).json()).versions[0].payload;
  assert.equal(first.lines.reduce((a,l)=>a+l.actual_qty,0),468);
  assert.equal(first.cartons.length,28);
  assert.equal(first.cartons[0].weight_kg,15.5);
  assert.equal(first.cartons[0].length_cm,58.8);
  const preview=(await (await context.request.get('/logistics/independent-restock/'+id,{headers:{Accept:'application/json'}})).json()).versions[0].pl_rows;
  assert.equal(preview.length,28);
  assert.equal(preview.reduce((n,r)=>n+r.qty,0),468);
  assert.equal(preview[0].weight_kg,15.5);

  await page.locator('fieldset tbody tr').filter({hasText:'UAT-RESTOCK-GREEN'}).locator('input').first().fill('174');
  await page.getByRole('button',{name:'保存并更新 V1'}).click();
  const revisionDialog=page.getByRole('alertdialog',{name:'请确认操作'});
  await revisionDialog.waitFor();
  await page.waitForTimeout(3300);
  assert(await revisionDialog.isVisible(),'confirmation must remain visible beyond island timeout');
  await revisionDialog.getByRole('button',{name:'取消',exact:true}).click();
  await revisionDialog.waitFor({state:'hidden'});
  const beforeRevision=(await (await context.request.get('/logistics/independent-restock/'+id,{headers:{Accept:'application/json'}})).json()).versions[0].payload;
  assert.deepEqual(beforeRevision,first);
  await page.getByRole('button',{name:'保存并更新 V1'}).click();
  await confirmInPage(page,'确认更新 V1');
  await page.getByText('箱明细（29 箱）',{exact:true}).waitFor();
  const revised=(await (await context.request.get('/logistics/independent-restock/'+id,{headers:{Accept:'application/json'}})).json()).versions[0].payload;
  assert.equal(revised.v1_revision,2);
  assert.equal(revised.lines.reduce((a,l)=>a+l.actual_qty,0),492);
  assert.equal(revised.cartons.length,29);
  await page.getByText('V1 · 安排',{exact:false}).click();
  const v1DownloadPromise=page.waitForEvent('download');
  await page.getByRole('link',{name:'下载 V1 初始备货需求版 PI / PL'}).click();
  const v1Download=await v1DownloadPromise;
  assert.equal(v1Download.suggestedFilename(),'UAT-RESTOCK-BROWSER-001-V1-R2-PI-PL.xlsx');
  assert.equal(await v1Download.failure(),null);
  const savedV1=path.join(run.runRoot,v1Download.suggestedFilename());
  await v1Download.saveAs(savedV1);
  assert.equal(path.extname(savedV1),'.xlsx');
  assert.equal((await readFile(savedV1)).subarray(0,4).toString('hex'),'504b0304');

  // A product's inventory display name may change after V1 was saved.
  await runManagedChild('php',['artisan','tinker','--execute=if (!app()->environment("testing") || DB::getDriverName()!=="sqlite" || realpath(DB::connection()->getDatabaseName())!==realpath(getenv("DB_DATABASE")) || getenv("BYL_E2E_DISPOSABLE")!=="true") throw new RuntimeException("unsafe fixture"); DB::table("products")->where("sku","UAT-RESTOCK-414A")->update(["material_full_name"=>"UAT 库存正式品名 414A"]);'],{env,timeout:30000});
  await page.reload();
  await page.getByRole('button',{name:'进入 V2 工厂校对'}).waitFor();
  await page.getByRole('button',{name:'进入 V2 工厂校对'}).click();
  await confirmInPage(page,'进入 V2');
  await page.getByText('V2 工厂实际装箱（0 箱 · 0 件）',{exact:true}).waitFor();
  await capture('04-v2',page.locator('.pl-section .head').first());
  await page.getByRole('button',{name:'添加箱子',exact:true}).click();
  const manual=page.getByRole('dialog',{name:'编辑箱'});
  await manual.getByLabel('数量',{exact:true}).fill('6');
  await capture('06-edit-box',manual.locator('.restock-dialog'));
  await manual.getByLabel('重量 kg',{exact:true}).fill('11.7');
  await manual.getByRole('button',{name:'保存箱明细'}).click();
  await manual.waitFor({state:'hidden'});
  await page.getByText('V2 工厂实际装箱（1 箱 · 6 件）',{exact:true}).waitFor();
  await page.locator('.pl-section').getByText('UAT 库存正式品名 414A',{exact:true}).first().waitFor();
  await page.getByRole('button',{name:'批量添加箱子'}).click();
  const batch=page.getByRole('dialog',{name:'批量添加箱子'});
  await batch.getByLabel('新增箱数').fill('2');
  await batch.getByRole('button',{name:'确认复制'}).click();
  await page.getByText('V2 工厂实际装箱（3 箱 · 18 件）',{exact:true}).waitFor();
  // Copy a physical carton in place, not at the end; later cartons retain contents.
  const copyGrid=page.locator('.pl-section');
  await copyGrid.getByRole('button',{name:'复制此箱',exact:true}).first().click();
  await page.getByText('V2 工厂实际装箱（4 箱 · 24 件）',{exact:true}).waitFor();
  await copyGrid.getByRole('button',{name:'编辑',exact:true}).nth(2).click();
  const copyEdit=page.getByRole('dialog',{name:'编辑箱'});
  await copyEdit.getByLabel('数量',{exact:true}).fill('7');
  await copyEdit.getByRole('button',{name:'保存箱明细'}).click();
  await page.getByText('V2 工厂实际装箱（4 箱 · 25 件）',{exact:true}).waitFor();
  await copyGrid.getByRole('button',{name:'复制此箱',exact:true}).first().click();
  await page.getByText('V2 工厂实际装箱（5 箱 · 31 件）',{exact:true}).waitFor();
  await page.getByRole('button',{name:'保存草稿',exact:true}).click();
  await page.getByText('草稿已保存。',{exact:true}).waitFor();
  const copied=(await (await context.request.get('/logistics/independent-restock/'+id,{headers:{Accept:'application/json'}})).json()).order.draft_payload.cartons;
  assert.deepEqual(copied.map(b=>b.carton_no),[1,2,3,4,5]);
  assert.deepEqual(copied.map(b=>b.lines[0].qty),[6,6,6,7,6]);
  assert.deepEqual(copied[1],{...copied[0],carton_no:2});
  console.log('COPY_CARTON_IN_PLACE_PASS');


  await page.getByRole('button',{name:'导入 AI 结果'}).click();
  const actualDialog=page.getByRole('dialog',{name:'导入 AI 结果'});
  await actualDialog.locator('summary').click();
  const prompt = await actualDialog.locator('textarea[readonly]').inputValue();
  for(const marker of ['ERP PL V2.1','V1 PI Excel','工厂手写实际装箱清单','UAT-RESTOCK-BROWSER-001','UAT-RESTOCK-414A','合理推断','不读取历史 PL','"schema_version": "1.0"']) assert(prompt.includes(marker),marker);
  await actualDialog.locator('summary').click();
  console.log('AI_PROMPT_V21_TWO_INPUTS_PASS');

  const actualBoxes=revised.cartons.filter(b=>b.lines[0].product_id!==revised.lines.find(l=>l.sku==='UAT-RESTOCK-GREEN').product_id).concat(revised.cartons.filter(b=>b.lines[0].product_id===revised.lines.find(l=>l.sku==='UAT-RESTOCK-GREEN').product_id).slice(0,5)).map((b,i)=>({carton_no:i+1,items:b.lines.map(x=>({sku:revised.lines.find(l=>l.product_id===x.product_id).sku,qty:x.qty})),weight_kg:b.weight_kg,length_cm:b.length_cm,width_cm:b.width_cm,height_cm:b.height_cm}));
  const uncertain=JSON.parse(JSON.stringify(actualBoxes));
  uncertain[0].items[0].sku=null;uncertain[0].items[0].raw_text='手写 SKU 待识别';
  uncertain[1].items[0].qty=null;
  await actualDialog.getByLabel('AI 装箱 JSON').fill(JSON.stringify({schema_version:'1.0',reference:revised.reference,cartons:uncertain,uncertain_fields:[]}));
  await actualDialog.getByRole('button',{name:'解析并导入'}).click();
  await actualDialog.getByText('手写 SKU 待识别',{exact:false}).waitFor();
  await capture('05-ai-review',actualDialog.locator('.restock-dialog'));
  const review=actualDialog.locator('.ai-review-box');
  await review.nth(0).getByLabel('SKU',{exact:true}).fill(actualBoxes[0].items[0].sku);
  await review.nth(1).getByLabel('数量',{exact:true}).fill(String(actualBoxes[1].items[0].qty));
  await actualDialog.getByRole('button',{name:'确认导入',exact:true}).click();
  console.log('AI_VISUAL_CORRECTION_PASS');

  await confirmInPage(page);
  await actualDialog.waitFor({state:'hidden'});
  await page.getByText('V2 工厂实际装箱（27 箱 · 444 件）',{exact:true}).waitFor();
  await page.locator('.pl-section').getByText('UAT 库存正式品名 414A',{exact:true}).first().waitFor();
  console.log('V2_INVENTORY_NAME_AFTER_AI_IMPORT_PASS');
  await capture('07-review',page.locator('.pl-section'));
  const draftPromise=page.waitForEvent('download');
  await page.getByRole('button',{name:'下载 Excel 校对稿'}).click();
  const draft=await draftPromise;
  assert.equal(draft.suggestedFilename(),'UAT-RESTOCK-BROWSER-001-V2-DRAFT-PI-PL.xlsx');
  await draft.saveAs(path.join(run.runRoot,draft.suggestedFilename()));
  await page.getByText('草稿已保存。',{exact:true}).waitFor();
  await page.getByText('V2 工厂实际装箱（27 箱 · 444 件）',{exact:true}).waitFor();
  await page.getByRole('button',{name:'确认完成并冻结 V2'}).click();
  await confirmInPage(page,'确认冻结 V2');
  await page.getByText('V2 · 完成',{exact:false}).waitFor();
  const saved=await (await context.request.get('/logistics/independent-restock/'+id,{headers:{Accept:'application/json'}})).json();
  assert.deepEqual(saved.versions[0].payload,revised);
  assert.equal(saved.versions[1].payload.lines.reduce((a,l)=>a+l.actual_qty,0),444);
  assert.equal(saved.versions[1].payload.cartons.length,27);
  const facts=await (await context.request.get('/logistics/independent-restock/products?q=UAT-RESTOCK-414A',{headers:{Accept:'application/json'}})).json();
  assert.equal(facts[0].units_per_carton,12);
  assert.equal(facts[0].reference_parameters.carton_gross_weight_kg,15.5);
  await page.getByText('V2 · 完成',{exact:false}).click();
  const v2DownloadPromise=page.waitForEvent('download');
  await page.getByRole('link',{name:'下载 V2 最终工厂校对版 PI / PL'}).click();
  const v2Download=await v2DownloadPromise;
  assert.equal(v2Download.suggestedFilename(),'UAT-RESTOCK-BROWSER-001-V2-PI-PL.xlsx');
  assert.equal(await v2Download.failure(),null);
  const savedV2=path.join(run.runRoot,v2Download.suggestedFilename());
  await v2Download.saveAs(savedV2);
  assert.equal(path.extname(savedV2),'.xlsx');
  assert.equal((await readFile(savedV2)).subarray(0,4).toString('hex'),'504b0304');

  assert.equal(await page.getByRole('button',{name:'保存草稿'}).count(),0);
  const select=page.getByLabel('关联已有批次');
  await select.selectOption('11111111-2222-4333-8444-555555555555');
  await page.getByRole('button',{name:'关联运输批次'}).click();
  await confirmInPage(page,'确认继续');
  await page.locator('.history .box').filter({hasText:'UAT-RESTOCK-TRACK-001'}).waitFor();
  await capture('08-scm',page.locator('.history').filter({hasText:'UAT-RESTOCK-TRACK-001'}).first());
  const linked=await (await context.request.get('/logistics/independent-restock/'+id+'/scm',{headers:{Accept:'application/json'}})).json();
  assert.equal(linked.bound.length,1);
  assert.equal(linked.bound[0].qty,444);
  assert.equal(await page.getByRole('button',{name:'取消未发出备货'}).count(),0);
  await page.goto('/inventory/uat-restock');
  await page.getByRole('button',{name:'库存',exact:true}).click();
  await page.locator('.inventory-mode-bar').getByRole('button',{name:/备货/}).click();
  await page.getByText('上架待核实、SCM待关联数量仅提示',{exact:false}).waitFor();
  const state=await page.evaluate(()=>{
    const node=document.querySelector('script[data-page="app"]')??document.querySelector('#app[data-page]');
    if(!node)throw new Error('Missing Inertia page snapshot');
    return JSON.parse(node.tagName==='SCRIPT'?node.textContent:node.getAttribute('data-page'));
  });
  const supplyRows=state.props.restockProjection.rows.filter(r=>r.sku.startsWith('UAT-RESTOCK-'));
  assert.equal(supplyRows.reduce((n,r)=>n+r.confirmed_transit_qty,0),444);
  assert.equal(supplyRows.reduce((n,r)=>n+r.confirmed_preparing_qty,0),0);

  // Playwright's allowAndName creates GUID files. Switch only this isolated
  // browser context to native Chrome filename handling and verify disk bytes.
  const nativeDir=path.join(run.runRoot,'native-downloads');
  await mkdir(nativeDir);
  const cdp=await browser.newBrowserCDPSession();
  const ids=(await cdp.send('Target.getBrowserContexts')).browserContextIds;
  assert.equal(ids.length,1);
  await cdp.send('Browser.setDownloadBehavior',{behavior:'allow',browserContextId:ids[0],downloadPath:nativeDir,eventsEnabled:false});
  const nativePage=await context.newPage();
  await nativePage.goto('/logistics/independent-restock/'+id);
  for(const [version,label] of [[1,'V1 初始备货需求版'],[2,'V2 最终工厂校对版']]){
    const name='UAT-RESTOCK-BROWSER-001-V'+version+(version===1?'-R2':'')+'-PI-PL.xlsx';
    await nativePage.getByRole('link',{name:'下载 '+label+' PI / PL'}).click();
    let bytes=null;
    for(let i=0;i<80;i++){try{bytes=await readFile(path.join(nativeDir,name));if(bytes.length>100)break}catch{}await new Promise(r=>setTimeout(r,150))}
    assert(bytes&&bytes.length>100,'Native named XLSX not found: '+name);
    assert.equal(bytes.subarray(0,4).toString('hex'),'504b0304');
    await runManagedChild('php',['-r','require "vendor/autoload.php"; $b=\\PhpOffice\\PhpSpreadsheet\\IOFactory::load($argv[1]); $p=$b->getSheet(1); $n=(int)$argv[2]; if($b->getSheetCount()!==2 || (int)$p->getCell("D".($n+5))->getCalculatedValue()!==$n || (int)$p->getCell("F".($n+5))->getCalculatedValue()!==(int)$argv[3] || (float)$p->getCell("G5")->getValue()!==15.5) throw new RuntimeException("Native XLSX content mismatch"); echo "NATIVE_XLSX_REOPEN_PASS ".basename($argv[1]).PHP_EOL;',path.join(nativeDir,name),String(version===1?29:27),String(version===1?492:444)],{env,timeout:30000});

  }
  await nativePage.close();
  console.log('NATIVE_CHROME_XLSX_PASS '+JSON.stringify({directory:nativeDir,filenames:['UAT-RESTOCK-BROWSER-001-V1-R2-PI-PL.xlsx','UAT-RESTOCK-BROWSER-001-V2-PI-PL.xlsx']}));
  assert.deepEqual(nativeDialogs,[]);
  assert.deepEqual(errors,[]);
  console.log('INDEPENDENT_RESTOCK_BROWSER_PASS '+JSON.stringify({V1:{qty:492,cartons:29,revision:2},V2:{qty:444,cartons:27},immutable:true,downloads:['V1','V2'],linkedScm:444,jsErrors:errors.length}));
  const guideSource=await context.newPage();
  await guideSource.goto('/logistics/restock');
  await guideSource.getByRole('link',{name:'开始备货'}).waitFor();
  await capture('01-start',guideSource.locator('.head').first());
  const guideLink=guideSource.getByRole('link',{name:'备货操作教程 ↗'});
  assert.equal(await guideLink.getAttribute('href'),'/guides/independent-restock-v1-v2');
  const opened=context.waitForEvent('page');
  await guideLink.click();
  const guideTab=await opened;
  await guideTab.getByRole('heading',{name:'4. 进入 V2：优先用 AI 识别工厂返图'}).waitFor();
  assert.equal(await guideTab.locator('.guide-markdown img').count(),8);
  await guideTab.waitForFunction(()=>Array.from(document.querySelectorAll('.guide-markdown img')).every(img=>img.complete&&img.naturalWidth>0));
  await guideTab.goto('/guides/manuals');
  await guideTab.getByRole('link',{name:'海外仓备货 V1 / V2 图文操作教程'}).click();
  await guideTab.getByRole('heading',{name:'4. 进入 V2：优先用 AI 识别工厂返图'}).waitFor();
  console.log('RESTOCK_MANUAL_ROUTE_AND_8_IMAGES_PASS '+guideTab.url());
  if(!hold){await guideTab.close();await guideSource.close();}
  if(hold){
    const detailPage=await context.newPage();
    await detailPage.goto('/logistics/independent-restock/'+id);
    await detailPage.getByRole('link',{name:'下载 V2 最终工厂校对版 PI / PL'}).waitFor();
    const listPage=await context.newPage();await listPage.goto('/logistics/independent-restock');
    await listPage.getByRole('button',{name:'新建备货单'}).waitFor();
    const scmPage=await context.newPage();await scmPage.goto('/logistics/restock');
    await scmPage.getByText('UAT-RESTOCK-TRACK-001',{exact:false}).first().waitFor();
    await scmPage.getByRole('link',{name:'开始备货',exact:true}).waitFor();
    await scmPage.getByRole('button',{name:/上传运单表/}).click();
    const createPage=await context.newPage();
    await createPage.goto('/logistics/independent-restock');
    await createPage.getByRole('button',{name:'新建备货单'}).click();
    assert.match(await createPage.getByLabel('备货单号').inputValue(),/^007-BH-[0-9]{8}-[A-F0-9]{10}$/);
    const reviewPage=await context.newPage();
    await reviewPage.goto('/logistics/independent-restock');

    await reviewPage.getByRole('button',{name:'新建备货单'}).click();
    await reviewPage.getByLabel('目标仓库').selectOption({label:'UAT Restock Warehouse'});
    await reviewPage.getByLabel('运输方式').selectOption('sea');
    await reviewPage.getByLabel('搜索 SKU / 商品名称').fill('UAT-RESTOCK-414A');
    await reviewPage.getByRole('button',{name:'搜索',exact:true}).click();
    await reviewPage.locator('.results button').filter({hasText:'UAT-RESTOCK-414A'}).click();
    await reviewPage.locator('fieldset tbody tr').filter({hasText:'UAT-RESTOCK-414A'}).locator('input').first().fill('24');
    await reviewPage.getByRole('button',{name:'保存草稿'}).click();
    await reviewPage.waitForURL(/\/logistics\/independent-restock\/\d+$/);
    await reviewPage.getByRole('button',{name:'确认安排并生成 V1'}).click();
    await confirmInPage(reviewPage,'确认生成 V1');
    await reviewPage.getByRole('button',{name:'保存并更新 V1'}).waitFor();

    const paramPage=await context.newPage(); await paramPage.goto(reviewPage.url());
    await paramPage.getByRole('button',{name:'参数',exact:true}).first().click();
    const paramDialog=paramPage.getByRole('dialog',{name:'产品包装参数'});
    await paramDialog.getByText('产品主档尺寸：',{exact:false}).waitFor();
    assert.equal(await paramDialog.getByLabel('单件长 cm',{exact:true}).inputValue(),'10');
    assert.equal(await paramDialog.locator('h2').evaluate(el=>getComputedStyle(el).color),'rgb(17, 17, 17)');
    const productPage=await context.newPage();await productPage.goto('/products/'+facts[0].id);
    assert.equal(new URL(productPage.url()).pathname,'/products/'+facts[0].id);
    const productEditPage=await context.newPage();await productEditPage.goto('/products/'+facts[0].id+'/edit');
    assert.equal(new URL(productEditPage.url()).pathname,'/products/'+facts[0].id+'/edit');
    const actualPage=await context.newPage();await actualPage.goto(reviewPage.url());
    await actualPage.getByRole('button',{name:'进入 V2 工厂校对'}).click();await confirmInPage(actualPage,'进入 V2');
    await actualPage.getByText('V2 工厂实际装箱（0 箱 · 0 件）',{exact:true}).waitFor();
    await actualPage.getByRole('button',{name:'添加箱子',exact:true}).click();
    const actualBox=actualPage.getByRole('dialog',{name:'编辑箱'});
    await actualBox.getByLabel('数量',{exact:true}).fill('12');
    await actualBox.getByRole('button',{name:'保存箱明细'}).click();
    await actualPage.getByText('V2 工厂实际装箱（1 箱 · 12 件）',{exact:true}).waitFor();
    const ownerGrid=actualPage.locator('.pl-section');
    const copy=ownerGrid.getByRole('button',{name:'复制此箱',exact:true});
    await copy.first().waitFor({state:'visible'});
    for(let i=0;i<3;i++)await copy.first().click();
    await actualPage.getByText('V2 工厂实际装箱（4 箱 · 48 件）',{exact:true}).waitFor();
    await copy.nth(3).waitFor({state:"visible"});
    assert.equal(await copy.count(),4);
    for(const button of await copy.all()){
      assert(await button.isVisible());
      assert(await button.evaluate(el=>{const r=el.getBoundingClientRect(), cell=el.closest('.ag-cell').getBoundingClientRect();return r.left>=cell.left-1&&r.right<=cell.right+1&&r.left>=0&&r.right<=window.innerWidth}));
    }
    await actualPage.getByRole('button',{name:'保存草稿',exact:true}).click();
    await actualPage.getByText('草稿已保存。',{exact:true}).waitFor();
    await copy.first().waitFor({state:'visible'});
    await copy.nth(3).waitFor({state:"visible"});
    assert.equal(await copy.count(),4);
    console.log('OWNER_UAT_COPY_BUTTON_VISIBLE_4_ROWS_PASS');

    // Real SKU reference sample, not a production order or production inventory.
    const caItems=[['SF036C',18,'1SF036C5C2080',"SF036C\u6a44\u6984\u7403\u4f38\u7f29\u56ca\u52a8\u98de\u673a\u676f\u6a59\u8272APP\u6b3e\u6210\u54c1"],['VA617A-GREEN',12,'1VA617A04C040',"VA617A\u5438\u5141\u9707\u52a8\u95f9\u949f\u7eff\u8272\u6210\u54c1\u7f8e\u56fd\u6b3e"],['TL278B',10,'1TL278B5C0302',"TL278B\u53ef\u62c6\u5206\u4f38\u7f29\u9707\u52a8\u52a0\u70ed\u68d2\u9ed1\u8272\u5e26\u9065\u63a7\u6210\u54c1\uff08\u84dd\u7259\u7248\uff092026"],['TL278A',6,'1TL278A5C0246',"TL278A\u53ef\u62c6\u5206\u542e\u5438\u4f38\u7f29\u9707\u52a8\u52a0\u70ed\u68d2\u6d45\u7eff\u8272\u6210\u54c1(toycod)2026"],['M2',5,'1VF634A3C01010',"M2 B\u7ad9007\u624b\u6301\u4e16\u7535\u52a8\u98de\u673a\u676f"],['VX219A',2,'1VX219A5C1052',"VX219A\u68d2\u68d2\u7cd6\u70b9\u6f6e\u7b14\u9707\u52a8\u68d2\u6210\u54c1\u7c89\u8272\u6df7\u8272B\u7ad9\u65e5\u672c\u6b3e"],['TW05C',2,'1TW05C0400361',"TW05C\u6570\u663e\u53cc\u52a0\u70ed\u5438\u542e\u9707\u52a8\u7a7f\u6234\u6210\u54c1\u7f57\u5170\u8272\uff08TOYCOD&BEYOURLOVER)2024"],['VA400A',2,'1VA400A4C0140',"VA400A G\u70b9C\u70b9A\u70b9\u4e09\u70b9\u523a\u6fc0\u9707\u52a8\u68d2\u7eff\u8272\u6210\u54c1"],['VP757A',3,'1VP757A1C1040',"VP757A \u53ef\u6362\u5934\u70ae\u673a\u767d\u8272\u6210\u54c1\u6b3e"],['VA617A',16,'1VA617A04C013',"VA617A\u5438\u5141\u9707\u52a8\u95f9\u949f\u9ec4\u8272+\u7c89\u8272\u6210\u54c1\u7f8e\u56fd\u6b3e"],['VX723A',2,'1VX723A5C0211',"VX723A\u5438\u5141\u9707\u52a8\u5634\u5df4\u91d1\u8272APP\u6210\u54c1\u6b27\u7f8e\u6b3e\u65b0\u7248\u5305\u88c5"],['VX607A',3,'1VX607A4C1560',"VX607A\u5438\u5141\u8815\u52a8\u7f8e\u4eba\u9c7c\u65e5\u672c\u6b3e\u6210\u54c1"],['VA617A-PINK',15,'1VA617A04C050',"VA617A\u5438\u5141\u9707\u52a8\u95f9\u949f\u7c89\u8272\u6210\u54c1\u7f8e\u56fd\u6b3e"],['BY489A',100,'1BY489A5C0100',"BEYOURLOVER  35\u6beb\u5347\u8f6f\u7ba1\u6da6\u6ed1\u6cb9"],['CL279B',2,'1CL279B05C060',"CL279B\u62c9\u819c\u542e\u5438\u52a0\u70ed\u4f38\u7f29\u9707\u52a8\u68d2\u6210\u54c1\u9999\u828b\u7d2bAPP\u6b3e   \u79be\u53f6"],['MW520A',3,'1MW520A4C1850',"MW520A 5.2KG\u5438\u5141\u540d\u5668\u6210\u54c1\u8089\u8272"],['MW820A',3,'1MW820A1C1850',"MW820A 8.2KG\u5438\u5141\u540d\u5668\u6210\u54c1\u8089\u8272\u534e\u8bed\u8f6cB\u7ad9"]];
    await runManagedChild('php',['artisan','tinker','--execute=if (!app()->environment("testing") || DB::getDriverName()!=="sqlite" || realpath(DB::connection()->getDatabaseName())!==realpath(getenv("DB_DATABASE")) || getenv("BYL_E2E_DISPOSABLE")!=="true") throw new RuntimeException("unsafe fixture"); $rows=json_decode('+JSON.stringify(JSON.stringify(caItems))+',true,512,JSON_THROW_ON_ERROR); $w=App\\Modules\\Inventory\\Infrastructure\\Models\\Warehouse::create(["slug"=>"uat-ca-ai","code"=>"CA-AI-UAT","name"=>"加拿大仓 AI 验收（隔离）","country_code"=>"CA","address_line1"=>"2301 Royal Windsor Dr #6","address_line2"=>"速达加拿大；收件人：TT（客户代码）；电话：647 9966387","city"=>"Mississauga","state_region"=>"ON","postal_code"=>"L5J1K5"]); $lines=[]; foreach($rows as [$sku,$qty,$code,$name]){ $p=App\\Modules\\Products\\Infrastructure\\Models\\Product::firstOrCreate(["sku"=>$sku],["name"=>$name,"material_full_name"=>$name,"is_active"=>true]); $lines[]=["product_id"=>$p->id,"requested_qty"=>$qty,"rounding"=>"exact","units_per_carton"=>$sku==="SF036C"?6:null,"code"=>$code]; } $actor=App\\Modules\\Identity\\Infrastructure\\Models\\User::where("email","admin@local.test")->firstOrFail(); $svc=app(App\\Modules\\Inventory\\Application\\IndependentRestock\\RestockService::class); $input=["reference"=>"UAT-CANADA-AI-204","warehouse_id"=>$w->id,"transport_mode"=>null,"lines"=>$lines,"cartons"=>[]]; $id=$svc->save($input,$actor); $svc->save($input+["revision"=>0],$actor,$id,"arrange");'],{env,timeout:30000});
    const caPage=await context.newPage();
    await caPage.goto('/logistics/independent-restock');
    await caPage.getByRole('link',{name:'UAT-CANADA-AI-204',exact:true}).click();
    await caPage.getByRole('button',{name:'进入 V2 工厂校对'}).click();await confirmInPage(caPage,'进入 V2');
    await caPage.getByText('V2 工厂实际装箱（0 箱 · 0 件）',{exact:true}).waitFor();
    await guideTab.bringToFront();console.log('RESTOCK_MANUAL_OWNER_UAT_READY '+guideTab.url());

    console.log('INDEPENDENT_RESTOCK_OWNER_UAT_READY '+JSON.stringify({base,detail:detailPage.url(),list:listPage.url(),scm:scmPage.url(),projection:page.url(),editableV1:reviewPage.url(),newOrder:createPage.url(),parameterDialog:paramPage.url(),product:productPage.url(),productEdit:productEditPage.url(),editableV2:actualPage.url(),canadaAI:caPage.url(),tabs:context.pages().length,serverPid:server.pid,revision:process.env.BYL_RESTOCK_SHA??'unknown',nativeDownloads:nativeDir,database:'isolated synthetic SQLite'}));
    await new Promise(resolve=>{process.once('SIGTERM',resolve);process.once('SIGINT',resolve)});
  }
} finally {
  await browser?.close();
  if(server&&!server.killed){server.kill('SIGTERM');await new Promise(r=>server.once('exit',r))}
  if(run)await cleanupDisposableRun(run.runRoot);
}
