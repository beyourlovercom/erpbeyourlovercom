import {createDisposableRun,cleanupDisposableRun,runManagedChild,assertRuntimeEnvironment} from './e2e-environment.mjs'
import {chromium} from '@playwright/test'
import {spawn} from 'node:child_process'
import {mkdir} from 'node:fs/promises'
import path from 'node:path'
import assert from 'node:assert/strict'
let run,server,browser
try{
 run=await createDisposableRun()
 const {env,runRoot}=run
 env.ERP_B2B_WALLET_ENABLED='true'
 env.LARAVEL_STORAGE_PATH=path.join(runRoot,'storage')
 for(const sub of ['app/private','app/public','framework/cache/data','framework/sessions','framework/views','logs'])await mkdir(path.join(env.LARAVEL_STORAGE_PATH,sub),{recursive:true,mode:0o700})
 for(const args of [['tests/e2e/support/provision-users.php','--runtime-preflight'],['artisan','migrate','--force','--quiet'],['tests/e2e/support/provision-users.php'],['tests/e2e/support/provision-b2b-pricing.php']])await runManagedChild('php',args,{env,timeout:30000})
 assertRuntimeEnvironment(env,runRoot,{allowPopulatedDatabase:true})
 await runManagedChild('php',['artisan','tinker','--execute=if (!app()->environment("testing") || config("database.default")!=="sqlite") throw new RuntimeException("wrong env"); $u=App\\Models\\User::where("email","admin@local.test")->firstOrFail(); $sales=App\\Models\\User::where("email","b2b-sales@local.test")->firstOrFail(); $p=App\\Modules\\Products\\Infrastructure\\Models\\Product::where("sku","UAT-B2B-SF036C")->firstOrFail();$svc=app(App\\Modules\\B2b\\Application\\PriceBookService::class);$std=DB::table("b2b_price_books")->where("kind","standard")->value("id");$svc->submit($sales,$std,["base_revision_id"=>null,"currency"=>"USD","rows"=>[["product_id"=>$p->id,"catalogue_brand"=>"BYL","msrp"=>"69","wholesale_price"=>"25","distributor_price"=>"17"]],"warehouse_ids"=>[]]);$c=App\\Modules\\Customers\\Infrastructure\\Models\\Company::create(["name"=>"Wallet Browser Fixture","owner_id"=>$sales->id,"status"=>"prospect"]);$b=$svc->createBook($sales,"dealer",$c->id);$svc->submit($sales,$b->id,["base_revision_id"=>null,"currency"=>"USD","rows"=>[],"warehouse_ids"=>[],"policy"=>["scope"=>"all","selected_ids"=>[],"excluded_ids"=>[],"inherit_terms"=>true,"price_mode"=>"dropshipping"]]);'],{env,timeout:30000})
 server=spawn('php',['-d','variables_order=EGPCS','-S','127.0.0.1:'+run.port,path.resolve('vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php')],{env,cwd:path.resolve('public'),stdio:'ignore'})
 const base=env.BYL_E2E_BASE_URL
 let ready=false
 for(let i=0;i<80;i++){try{if((await fetch(base+'/login')).ok){ready=true;break}}catch{}await new Promise(r=>setTimeout(r,250))}
 assert(ready)
 browser=await chromium.launch({channel:process.env.BYL_E2E_BROWSER==='chrome'?'chrome':undefined,headless:true})
 const ctx=await browser.newContext({viewport:{width:1500,height:950},baseURL:base})
 await ctx.route('**/*',r=>new URL(r.request().url()).origin===base?r.continue():r.abort())
 const p=await ctx.newPage();p.setDefaultTimeout(10000);const errors=[];p.on('pageerror',e=>errors.push(e.message))
 await p.goto('/login');await p.getByLabel('邮箱').fill('admin@local.test');await p.locator('input[name=password]').fill('password');await p.getByRole('button',{name:'登录系统'}).click();await p.waitForURL(u=>u.pathname!=='/login')
 assert.equal((await p.goto('/b2b/wallets')).status(),200)
 await p.locator('section.wallet select').first().selectOption({label:'Wallet Browser Fixture'})
 await p.getByRole('button',{name:'财务开通 USD 账户'}).click()
 await p.getByLabel('实际到账金额 USD').fill('100')
 await p.getByLabel('收款银行账户代号').fill('BANK-A')
 await p.getByLabel('银行流水号').fill('FIXTURE-001')
 await p.getByLabel('实际到账日期').fill('2026-01-01')
 await p.getByLabel('凭证及备注').fill('Synthetic receipt')
 await p.getByLabel('已核对银行真实到账，确认入账').check()
 await p.getByRole('button',{name:'确认充值',exact:true}).click()
 await p.getByRole('cell',{name:'$100.00',exact:true}).waitFor()
 await p.getByRole('button',{name:'新增代发订单'}).click()
 await p.getByLabel('客户订单号').fill('UAT-001')
 for(const [label,value] of [['收件人','Fixture'],['电话','5550000000'],['国家 / ISO 代码','US'],['州省','CA'],['城市','Los Angeles'],['地址','Fixture 1'],['邮编','90001']])await p.getByLabel(label,{exact:true}).fill(value)
 const picker=p.locator('section.wallet select').last();await picker.selectOption({label:await picker.locator('option').filter({hasText:'UAT-B2B-SF036C'}).innerText()})
 await p.getByLabel('数量',{exact:true}).fill('2')
 await p.getByRole('button',{name:'添加商品',exact:true}).click()
 await p.getByText('预计预占 $74.00',{exact:false}).waitFor()
 p.once('dialog',d=>d.accept());await p.getByRole('button',{name:'创建代发订单',exact:true}).click()
 await p.getByRole('cell',{name:'已预占',exact:true}).waitFor()
 await p.getByRole('cell',{name:'$74.00',exact:true}).waitFor()
 p.once('dialog',d=>d.accept());await p.getByRole('button',{name:'生成 / 更换访问码'}).click()
 const field=p.locator('input[readonly]').filter({visible:true})
 await field.waitFor()
 const code=await field.inputValue()
 assert(/^[a-f0-9]{64}$/.test(code))
 const guest=await browser.newContext({baseURL:base,viewport:{width:390,height:844},isMobile:true,hasTouch:true})
 await guest.route('**/*',r=>new URL(r.request().url()).origin===base?r.continue():r.abort())
 const q=await guest.newPage();q.on('pageerror',e=>errors.push(e.message));await q.goto('/b2b/wallet-portal');await q.getByLabel('Wallet access code').fill(code);await q.getByRole('button',{name:'View account'}).click()
 await q.getByRole('heading',{name:'Wallet Browser Fixture'}).waitFor()
 await q.getByRole('cell',{name:'UAT-001',exact:true}).waitFor()
 assert(!(await q.locator('body').innerText()).includes('FIXTURE-001'))
 assert(!(await q.locator('body').innerText()).includes('Synthetic receipt'))
 assert.deepEqual(errors,[])
 console.log('WALLET_BROWSER_LOCAL_PASS staff opening, recharge, price-based order, hold USD 74, mobile customer isolated account; no real records')
}finally{
 await browser?.close()
 if(server&&!server.killed){server.kill('SIGTERM');await new Promise(r=>server.once('exit',r))}
 if(run)await cleanupDisposableRun(run.runRoot)
 console.log('WALLET_DISPOSABLE_CLEANUP_PASS')
}
