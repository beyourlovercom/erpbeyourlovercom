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
 const link=await ops.getByLabel('30天只读链接').inputValue()
 const publicCtx=await context();const external=await publicCtx.newPage();external.on('pageerror',e=>errors.push(e.message))
 await external.goto(link)
 await external.getByRole('cell',{name:'18.00',exact:true}).waitFor()
 assert(!(await external.locator('body').innerText()).includes('17.00'))
 ops.once('dialog',d=>d.accept());await button(ops,'撤销链接')
 await external.reload();await external.getByText('Invalid, expired or revoked access link.',{exact:false}).waitFor()
 await sales.goto('/b2b/dealers')
 await sales.getByLabel('公司名称').fill('Synthetic Dealer UAT')
 await sales.getByLabel('国家代码').fill('US')
 await button(sales,'新增公司档案');await sales.getByText('公司档案已创建。',{exact:true}).waitFor()
 await button(sales,'打开专属价表');await button(sales,'编辑 / 添加商品');await chooseProduct(sales)
 assert.equal(await sales.getByLabel('UAT-B2B-SF036C 专属报价').inputValue(),'17.00')
 await sales.getByLabel('UAT-B2B-SF036C 专属报价').fill('16')
 await sales.getByLabel('UAT-B2B-SF036C MOQ').fill('12')
 await sales.getByLabel('Sample MOQ（件）').fill('2')
 await sales.getByLabel('Wholesale MOQ（件）').fill('10')
 await sales.getByLabel('Distributor MOQ（件）').fill('50')
 await submit(sales);await approve(admin,'Synthetic Dealer UAT');console.log('B2B_BROWSER_STEP dealer approved')
 await sales.goto('/b2b/quotes')
 await sales.getByLabel('选择已有价表').locator('option').filter({hasText:'Synthetic Dealer UAT'}).waitFor({state:'attached'})
 await sales.getByLabel('选择已有价表').selectOption({label:await sales.getByLabel('选择已有价表').locator('option').filter({hasText:'Synthetic Dealer UAT'}).innerText()})
 sales.once('dialog',d=>d.accept());await button(sales,'生成共享链接')
 const dealerLink=await sales.getByLabel('30天只读链接').inputValue()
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
 assert.deepEqual(errors,[])
 console.log('B2B_BROWSER_PASS standard-review,partner-reference,partner-share-revoke,dealer-create,quote-review,dealer-share,price-isolation')
 if(hold){
   const standard=await adminCtx.newPage();await standard.goto('/b2b');await standard.getByRole('button',{name:'编辑 / 添加商品'}).waitFor()
   const dealers=await adminCtx.newPage();await dealers.goto('/b2b/dealers')
   const quotes=await adminCtx.newPage();await quotes.goto('/b2b/quotes')
   const shared=await adminCtx.newPage();await shared.goto(dealerLink)
   const partnerPage=await adminCtx.newPage();await partnerPage.goto('/orders/collaboration/pricing');await partnerPage.getByLabel('选择已有价表').locator('option').filter({hasText:'春意'}).waitFor({state:'attached'})
   await partnerPage.getByLabel('选择已有价表').selectOption({label:await partnerPage.getByLabel('选择已有价表').locator('option').filter({hasText:'春意'}).innerText()})
   await standard.bringToFront()
   console.log('B2B_OWNER_UAT_READY '+JSON.stringify({base,standard:standard.url(),dealers:dealers.url(),quotes:quotes.url(),approvals:admin.url(),partner:partnerPage.url(),syntheticOnly:true,ttlMinutes:60,serverPid:server.pid}))
   await new Promise(resolve=>{const t=setTimeout(resolve,3600000);process.once('SIGTERM',()=>{clearTimeout(t);resolve()});process.once('SIGINT',()=>{clearTimeout(t);resolve()});browser.once('disconnected',()=>{clearTimeout(t);resolve()})})
 }
}finally{
 await browser?.close()
 if(server&&!server.killed){server.kill('SIGTERM');await new Promise(r=>server.once('exit',r))}
 if(run)await cleanupDisposableRun(run.runRoot)
 console.log('B2B_DISPOSABLE_CLEANUP=PASS')
}
