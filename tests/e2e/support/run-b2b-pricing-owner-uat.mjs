import {createDisposableRun,cleanupDisposableRun,runManagedChild,assertRuntimeEnvironment} from './e2e-environment.mjs'
import {chromium} from '@playwright/test'
import {spawn} from 'node:child_process'
import assert from 'node:assert/strict'
import path from 'node:path'
import {mkdir} from 'node:fs/promises'
const hold=process.env.BYL_B2B_OWNER_UAT==='1'
let run,server,browser
try {
 run=await createDisposableRun()
 const {env,runRoot}=run
 env.LARAVEL_STORAGE_PATH=path.join(runRoot,'storage')
 for(const sub of ['app/private','app/public','framework/cache/data','framework/sessions','framework/views','logs'])await mkdir(path.join(env.LARAVEL_STORAGE_PATH,sub),{recursive:true,mode:0o700})
 for(const args of [
  ['tests/e2e/support/provision-users.php','--runtime-preflight'],
  ['artisan','migrate','--force','--quiet'],
  ['tests/e2e/support/provision-users.php'],
  ['tests/e2e/support/provision-b2b-pricing.php'],
 ]) await runManagedChild('php',args,{env,timeout:30000})
 assertRuntimeEnvironment(env,runRoot,{allowPopulatedDatabase:true})
 server=spawn('php',['-d','variables_order=EGPCS','-d','upload_max_filesize=42M','-d','post_max_size=48M','-S','127.0.0.1:'+run.port,path.resolve('vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php')],{env,cwd:path.resolve('public'),stdio:'ignore'})
 const base=env.BYL_E2E_BASE_URL
 let ready=false
 for(let i=0;i<80;i++){try{if((await fetch(base+'/login')).ok){ready=true;break}}catch{}await new Promise(r=>setTimeout(r,250))}
 assert(ready)
 browser=await chromium.launch({channel:process.env.BYL_E2E_BROWSER==='chrome'?'chrome':undefined,headless:!hold})
 const errors=[]
 async function context(){
  const c=await browser.newContext({viewport:{width:1500,height:930},baseURL:base})
  await c.route('**/*',r=>new URL(r.request().url()).origin===base?r.continue():r.abort())
  return c
 }
 async function login(email,password,path){
  const c=await context();const p=await c.newPage();p.on('pageerror',e=>errors.push(e.message));p.setDefaultTimeout(15000)
  await p.goto('/login');await p.getByLabel('邮箱').fill(email);await p.locator('input[name=password]').fill(password);await p.getByRole('button',{name:'登录系统'}).click()
  await p.waitForURL(u=>u.pathname!=='/login')
  assert.equal((await p.goto(path)).status(),200)
  return [c,p]
 }
 async function button(p,name){await p.getByRole('button',{name,exact:true}).click()}
 async function chooseProduct(p){await p.getByRole('textbox',{name:'搜索ERP商品'}).fill('UAT-B2B-SF036C');await button(p,'从商品库添加');await p.getByRole('button',{name:/UAT-B2B-SF036C · Synthetic B2B/}).click()}
 async function submit(p){p.once('dialog',d=>d.accept());await button(p,'提交管理员审核');await p.getByText('待管理员审核，已发布版本保持不变。',{exact:true}).waitFor()}
 async function approve(p,bookTitle){
  await p.goto('/b2b/approvals')
  const select=p.getByLabel('选择已有价表')
  await select.locator('option').filter({hasText:bookTitle}).waitFor({state:'attached'})
  await select.selectOption({label:await select.locator('option').filter({hasText:bookTitle}).innerText()})
  await p.locator('.review-panel').waitFor()
  assert.equal(await p.locator('.review-panel').evaluate(e=>getComputedStyle(e).backgroundColor),'rgb(255, 255, 255)')
  await p.getByRole('textbox',{name:'审核意见'}).fill('Synthetic UAT approval')
  p.once('dialog',d=>d.accept());await button(p,'批准并发布')
  await p.getByText('已发布。',{exact:true}).waitFor()
 }
 const [salesCtx,sales]=await login('b2b-sales@local.test',env.BYL_E2E_ACTIVE_PASSWORD,'/b2b')
 await button(sales,'编辑 / 添加商品');await chooseProduct(sales)
 await sales.getByLabel('UAT-B2B-SF036C MSRP').fill('69')
 await sales.getByLabel('UAT-B2B-SF036C 批发价').fill('25')
 await sales.getByLabel('UAT-B2B-SF036C 经销商价').fill('17')
 await submit(sales);console.log('B2B_BROWSER_STEP standard submitted')
 const [adminCtx,admin]=await login('admin@local.test','password','/b2b/approvals')
 await approve(admin,'B2B 标准产品价表');console.log('B2B_BROWSER_STEP standard approved')
 const [opsCtx,ops]=await login('b2b-ops@local.test',env.BYL_E2E_ACTIVE_PASSWORD,'/orders/collaboration/pricing')
 const partner=ops.getByLabel('选择公司或合作商')
 await partner.locator('option').filter({hasText:'春意'}).waitFor({state:'attached'})
 await partner.selectOption({label:await partner.locator('option').filter({hasText:'春意'}).innerText()})
 await button(ops,'打开专属价表');await button(ops,'编辑 / 添加商品');await chooseProduct(ops)
 const price=ops.getByLabel('UAT-B2B-SF036C 专属报价')
 assert.equal(await price.inputValue(),'17.00');await price.fill('18.00');await submit(ops)
 await approve(admin,'春意');console.log('B2B_BROWSER_STEP partner approved')
 await ops.reload();await ops.getByLabel('选择已有价表').locator('option').filter({hasText:'春意'}).waitFor({state:'attached'});await ops.getByLabel('选择已有价表').selectOption({label:await ops.getByLabel('选择已有价表').locator('option').filter({hasText:'春意'}).innerText()})
 await ops.getByRole('button',{name:'生成共享链接'}).waitFor()
 ops.once('dialog',d=>d.accept());await button(ops,'生成共享链接')
 const link=await ops.getByLabel('只读共享链接').inputValue()
 const publicCtx=await context();const external=await publicCtx.newPage();external.on('pageerror',e=>errors.push(e.message))
 await external.goto(link)
 await external.getByRole('cell',{name:'18.00',exact:true}).waitFor()
 assert(!(await external.locator('body').innerText()).includes('17.00'))
 ops.once('dialog',d=>d.accept());await button(ops,'撤销链接')
 await external.reload();await external.getByText('Invalid, expired or revoked access link.',{exact:false}).waitFor()
 await sales.goto('/b2b/dealers')
 await button(sales,'+ 新增经销商')
 await sales.getByLabel('创建新公司').check()
 await sales.getByLabel('公司名称').fill('Synthetic Dealer UAT')
 await sales.getByLabel('国家代码').fill('US')
 await button(sales,'创建 / 打开专属价表')
 await sales.getByLabel('搜索ERP商品').waitFor()
 await chooseProduct(sales)
 assert.equal(await sales.getByLabel('UAT-B2B-SF036C 专属报价').inputValue(),'17.00')
 await sales.getByLabel('UAT-B2B-SF036C 专属报价').fill('16')
 await sales.getByLabel('UAT-B2B-SF036C MOQ').fill('12')
 await sales.getByLabel('Sample MOQ（件）').fill('2')
 await sales.getByLabel('Wholesale MOQ（件）').fill('10')
 await sales.getByLabel('Distributor MOQ（件）').fill('50')
 await submit(sales);await approve(admin,'Synthetic Dealer UAT');console.log('B2B_BROWSER_STEP dealer approved')
 await sales.goto('/b2b/quotes')
 await sales.getByRole('row').filter({hasText:'Synthetic Dealer UAT'}).getByRole('button',{name:'打开 / 管理'}).click()
 sales.once('dialog',d=>d.accept());await button(sales,'生成共享链接')
 const dealerLink=await sales.getByLabel('只读共享链接').inputValue()
 assert.match(dealerLink,/\/b2b\/share\/[a-f0-9]{24}#[a-f0-9]{64}$/)
 assert.notEqual(link.split('#')[0],dealerLink.split('#')[0])
 await external.goto(dealerLink);await external.getByRole('cell',{name:'16.00',exact:true}).waitFor()
 await external.getByRole('cell',{name:'69.00',exact:true}).waitFor()
 await external.getByRole('cell',{name:'25.00',exact:true}).waitFor()
 await external.getByRole('cell',{name:'17.00',exact:true}).waitFor()
 await external.getByText('MOQ: 12 units',{exact:true}).waitFor()
 const vertical=await external.evaluate(()=>{const catalog=document.querySelector('.catalog').getBoundingClientRect(),rules=document.querySelector('#ordering-rules').getBoundingClientRect(),blocks=[...document.querySelectorAll('.policy-block')].map(x=>x.getBoundingClientRect());return rules.top>=catalog.bottom&&Math.abs(rules.width-catalog.width)<2&&blocks.length===3&&blocks.every((b,i)=>i===0||b.top>=blocks[i-1].bottom)&&!document.querySelector('aside,.hero,.info')})
 assert(vertical)
 const originalShare=external.url()
 await external.getByRole('button',{name:'Ordering rules ↓',exact:true}).click()
 assert.equal(external.url(),originalShare)
 await external.waitForFunction(()=>document.querySelector('#ordering-rules').getBoundingClientRect().top<innerHeight)

 await external.locator('#table tbody img:not([hidden])').waitFor()
 await external.getByLabel('Search SKU or product').fill('NO-MATCH')
 await external.getByText('No products match your filters.').waitFor()
 await external.getByLabel('Search SKU or product').fill('')
 await external.getByRole('cell',{name:'16.00',exact:true}).waitFor()
 assert(!(await external.locator('body').innerText()).includes('18.00'))
 // Create a second dealer with different terms, then edit A without rotating its URL.
 await sales.goto('/b2b/dealers')
 await button(sales,'+ 新增经销商')
 await sales.getByLabel('创建新公司').check()
 await sales.getByLabel('公司名称').fill('Synthetic Dealer B')
 await sales.getByLabel('国家代码').fill('US')
 await button(sales,'创建 / 打开专属价表')
 await sales.getByLabel('搜索ERP商品').waitFor()
 await chooseProduct(sales)
 await sales.getByLabel('UAT-B2B-SF036C 专属报价').fill('15')
 await sales.getByLabel('Wholesale MOQ（件）').fill('30')
 await sales.getByLabel('Wholesale Price 说明').fill('Dealer B only: separate wholesale terms')
 await submit(sales);await approve(admin,'Synthetic Dealer B')
 await sales.goto('/b2b/quotes')
 await sales.getByRole('row').filter({hasText:'Synthetic Dealer B'}).getByRole('button',{name:'打开 / 管理'}).click()
 await sales.getByRole('button',{name:'生成共享链接'}).waitFor()
 sales.once('dialog',d=>d.accept());await button(sales,'生成共享链接')
 const secondLink=await sales.getByLabel('只读共享链接').inputValue()
 const externalB=await publicCtx.newPage()
 await externalB.goto(secondLink);await externalB.getByRole('cell',{name:'15.00',exact:true}).waitFor()
 await externalB.getByText('Dealer B only: separate wholesale terms',{exact:true}).waitFor()
 await button(sales,'全部客户')
 await sales.getByLabel('筛选客户价表').fill('Synthetic Dealer UAT')
 const dealerRow=sales.getByRole('row').filter({hasText:'Synthetic Dealer UAT'})
 await dealerRow.getByText('永久有效',{exact:true}).waitFor()
 await dealerRow.getByRole('button',{name:'修改有效期',exact:true}).click()
 await sales.getByLabel('新有效期').selectOption('7')
 await button(sales,'保存有效期')
 await dealerRow.getByText(/有效至 /).waitFor()
 await dealerRow.getByRole('button',{name:'复制共享链接',exact:true}).click()
 assert.equal(await sales.getByLabel('只读共享链接').inputValue(),dealerLink)
 await dealerRow.getByRole('button',{name:'修改有效期',exact:true}).click()
 await sales.getByLabel('新有效期').selectOption('forever')
 await button(sales,'保存有效期')
 await dealerRow.getByText('永久有效',{exact:true}).waitFor()

 await dealerRow.getByRole('button',{name:'复制共享链接',exact:true}).click()
 assert.equal(await sales.getByLabel('只读共享链接').inputValue(),dealerLink)
 const pop=sales.waitForEvent('popup')
 await dealerRow.getByRole('button',{name:'查看 Share 页面',exact:true}).click()
 const preview=await pop
 await preview.getByRole('cell',{name:'16.00',exact:true}).waitFor()
 assert.equal(preview.url(),dealerLink)
 await preview.close()
 await dealerRow.getByRole('button',{name:'编辑规则',exact:true}).click()
 await sales.getByLabel('Wholesale MOQ（件）').fill('20')
 await sales.getByLabel('Wholesale Price 说明').fill('Dealer A only: updated wholesale terms')
 await sales.getByLabel('补充订购规则').fill('Dealer A notes')
 await sales.getByRole('textbox',{name:'搜索ERP商品'}).fill('UAT-B2B-SECOND')
 await button(sales,'从商品库添加')
 await sales.getByRole('button',{name:/UAT-B2B-SECOND · Synthetic second/}).click()
 await sales.getByLabel('UAT-B2B-SECOND 专属报价').fill('22')
 await sales.getByLabel('筛选已选SKU').fill('SECOND')
 assert.equal(await sales.locator('table.price-edit tbody tr').count(),1)
 await sales.getByLabel('筛选已选SKU').fill('')
 assert.equal(await sales.locator('table.price-edit tbody tr').count(),2)
 await submit(sales)
 await external.reload();await external.getByRole('cell',{name:'16.00',exact:true}).waitFor()
 assert.equal(await external.locator('#table tbody tr').count(),1)
 assert(!(await external.locator('#policy').innerText()).includes('Dealer A only'))
 await approve(admin,'Synthetic Dealer UAT')
 await external.reload();await external.getByRole('cell',{name:'22.00',exact:true}).waitFor()
 assert.equal(external.url(),dealerLink)
 await external.getByText('Dealer A only: updated wholesale terms',{exact:true}).waitFor()
 assert.equal(await external.locator('#table tbody tr').count(),2)
 await externalB.reload();await externalB.getByRole('cell',{name:'15.00',exact:true}).waitFor()
 await externalB.getByText('Dealer B only: separate wholesale terms',{exact:true}).waitFor()
 assert.equal(await externalB.locator('#table tbody tr').count(),1)
 assert(!(await externalB.locator('#policy').innerText()).includes('Dealer A only'))
 // Remove an SKU, then reject the edit: prior approved list and link remain unchanged.
 await sales.reload()
 await sales.getByRole('row').filter({hasText:'Synthetic Dealer UAT'}).getByRole('button',{name:'编辑 SKU',exact:true}).click()
 await sales.locator('table.price-edit tbody tr').filter({hasText:'UAT-B2B-SECOND'}).getByRole('button',{name:'移除',exact:true}).click()
 await submit(sales)
 await admin.goto('/b2b/approvals')
 const pendingSelect=admin.getByLabel('选择已有价表')
 await pendingSelect.locator('option').filter({hasText:'Synthetic Dealer UAT'}).waitFor({state:'attached'})
 await pendingSelect.selectOption({label:await pendingSelect.locator('option').filter({hasText:'Synthetic Dealer UAT'}).innerText()})
 await admin.getByLabel('审核意见').fill('Reject synthetic removal')
 admin.once('dialog',d=>d.accept());await button(admin,'驳回')
 await admin.getByText('已驳回，原发布版本不变。',{exact:true}).waitFor()
 await external.reload();await external.getByRole('cell',{name:'22.00',exact:true}).waitFor()
 assert.equal(await external.locator('#table tbody tr').count(),2)
 console.log('CUSTOMER_EDITOR_PASS two dealers, separate rule revisions, SKU add/filter/remove, existing link preserved, rejected edit unchanged')
 // Visual smoke check of every internal route; real Owner UAT remains separate.
 for(const route of ['/b2b','/b2b/dealers','/b2b/quotes','/b2b/approvals','/orders/collaboration/pricing']){
   const v=await adminCtx.newPage();await v.goto(route);await v.locator('.pricing-page').waitFor()
   const target=route==='/b2b'?'.file-card':route==='/b2b/dealers'||route==='/b2b/quotes'?'.price-panel':'.selection-panel'
   await v.locator(target).first().waitFor()
   assert.equal(await v.locator(target).first().evaluate(e=>getComputedStyle(e).backgroundColor),'rgb(255, 255, 255)')
   for(const width of [1500,1024]){
     await v.setViewportSize({width,height:930})
     const dimensions=await v.locator('.pricing-page').evaluate(e=>({width:e.clientWidth,scroll:e.scrollWidth}))
     assert(dimensions.scroll<=dimensions.width+2,route+' overflow '+JSON.stringify(dimensions))
     if(hold)await v.screenshot({path:path.join(runRoot,'vi-'+route.replaceAll('/','-')+'-'+width+'.png')})
   }
   console.log('ERP1_VI_ROUTE_PASS '+route+' desktop/narrow')
   await v.close()
 }
 assert.deepEqual(errors,[])
 console.log('B2B_BROWSER_PASS standard-review,partner-reference,partner-share-revoke,dealer-create,quote-review,dealer-share,price-isolation')
 if(hold){
   const standard=await adminCtx.newPage();await standard.goto('/b2b');await standard.getByRole('button',{name:'编辑 / 添加商品'}).waitFor()
   const dealers=await adminCtx.newPage();await dealers.goto('/b2b/dealers')
   const quotes=await adminCtx.newPage();await quotes.goto('/b2b/quotes')
   await quotes.getByRole('row').filter({hasText:'Synthetic Dealer UAT'}).getByRole('button',{name:'打开 / 管理',exact:true}).click()
   await quotes.getByRole('button',{name:'编辑 / 添加商品',exact:true}).waitFor()

   const shared=await adminCtx.newPage();await shared.goto(dealerLink)
   const partnerPage=await adminCtx.newPage();await partnerPage.goto('/orders/collaboration/pricing');await partnerPage.getByLabel('选择已有价表').locator('option').filter({hasText:'春意'}).waitFor({state:'attached'})
   await partnerPage.getByLabel('选择已有价表').selectOption({label:await partnerPage.getByLabel('选择已有价表').locator('option').filter({hasText:'春意'}).innerText()})
   await dealers.bringToFront()
   console.log('B2B_OWNER_UAT_READY '+JSON.stringify({base,standard:standard.url(),dealers:dealers.url(),quotes:quotes.url(),approvals:admin.url(),partner:partnerPage.url(),syntheticOnly:true,ttlMinutes:60,serverPid:server.pid}))
   await new Promise(resolve=>{const t=setTimeout(resolve,3600000);process.once('SIGTERM',()=>{clearTimeout(t);resolve()});process.once('SIGINT',()=>{clearTimeout(t);resolve()});browser.once('disconnected',()=>{clearTimeout(t);resolve()})})
 }
}finally{
 await browser?.close()
 if(server&&!server.killed){server.kill('SIGTERM');await new Promise(r=>server.once('exit',r))}
 if(run)await cleanupDisposableRun(run.runRoot)
 console.log('B2B_DISPOSABLE_CLEANUP=PASS')
}
