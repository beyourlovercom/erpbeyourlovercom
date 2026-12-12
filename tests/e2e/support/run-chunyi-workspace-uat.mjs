import {createDisposableRun,cleanupDisposableRun,runManagedChild,assertRuntimeEnvironment} from './e2e-environment.mjs'
import {chromium} from '@playwright/test'
import {spawn} from 'node:child_process'
import {mkdir,readFile} from 'node:fs/promises'
import path from 'node:path'
import assert from 'node:assert/strict'
let run,server,browser
try{
 run=await createDisposableRun()
 const {env,runRoot}=run
 env.LARAVEL_STORAGE_PATH=path.join(runRoot,'storage')
 for(const sub of ['app/private','app/public','framework/cache/data','framework/sessions','framework/views','logs'])await mkdir(path.join(env.LARAVEL_STORAGE_PATH,sub),{recursive:true,mode:0o700})
 for(const args of [['tests/e2e/support/provision-users.php','--runtime-preflight'],['artisan','migrate','--force','--quiet'],['tests/e2e/support/provision-users.php']])await runManagedChild('php',args,{env,timeout:30000})
 assertRuntimeEnvironment(env,runRoot,{allowPopulatedDatabase:true})
 await runManagedChild('php',['artisan','tinker','--execute=if (!app()->environment("testing") || config("database.default")!=="sqlite") throw new RuntimeException("wrong env");$u=App\\Modules\\Identity\\Infrastructure\\Models\\User::create(["name"=>"CY Fixture","email"=>"cy-fixture@local.test","password"=>"password","is_active"=>true]);$u->roles()->attach(DB::table("roles")->where("key","dealer_external")->value("id"));$p=App\\Modules\\Products\\Infrastructure\\Models\\Product::create(["sku"=>"CY-FIXTURE-UAT","name"=>"Fixture Product","brand"=>"BYL","is_active"=>true]);$company=App\\Modules\\Customers\\Infrastructure\\Models\\Company::create(["name"=>"春意","owner_id"=>$u->id,"status"=>"prospect"]);if((int)$company->id!==1)throw new RuntimeException("fixture company id");$book=DB::table("b2b_price_books")->insertGetId(["kind"=>"dealer","identity_key"=>"dealer:".$company->id,"company_id"=>$company->id,"created_at"=>now(),"updated_at"=>now()]);$binding=DB::table("dealer_account_bindings")->insert(["user_id"=>$u->id,"company_id"=>$company->id,"landing_key"=>"cy.import","created_at"=>now(),"updated_at"=>now()]);$rev=DB::table("b2b_price_revisions")->insertGetId(["book_id"=>$book,"state"=>"published","payload"=>json_encode(["currency"=>"USD","rows"=>[["product_id"=>$p->id,"sku"=>$p->sku,"name"=>$p->name,"unit_price"=>"28.00"]]]),"submitted_by"=>$u->id,"created_at"=>now(),"updated_at"=>now()]);DB::table("b2b_price_books")->where("id",$book)->update(["published_revision_id"=>$rev]);'],{env,timeout:30000})
 server=spawn('php',['-d','variables_order=EGPCS','-S','127.0.0.1:'+run.port,path.resolve('vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php')],{env,cwd:path.resolve('public'),stdio:'ignore'})
 const base=env.BYL_E2E_BASE_URL
 let ready=false
 for(let i=0;i<80;i++){try{if((await fetch(base+'/login')).ok){ready=true;break}}catch{}await new Promise(r=>setTimeout(r,250))}
 assert(ready)
 browser=await chromium.launch({headless:true})
 const ctx=await browser.newContext({viewport:{width:1500,height:950},baseURL:base})
 await ctx.route('**/*',r=>new URL(r.request().url()).origin===base?r.continue():r.abort())
 const p=await ctx.newPage();p.setDefaultTimeout(12000);const errors=[];p.on('pageerror',e=>errors.push(e.message))
 const route='/orders/collaboration/cy'
 await p.goto('/login');await p.getByLabel('邮箱').fill('cy-fixture@local.test');await p.locator('input[name=password]').fill('password');await p.getByRole('button',{name:'登录系统'}).click();await p.waitForURL(u=>u.pathname===route+'/import')
 await p.getByRole('heading',{name:'春意合作工作台'}).waitFor()
 await p.getByRole('heading',{name:'上传 Amazon FBM 原始报表'}).waitFor()
 const amazonHeader=['order-id','order-item-id','purchase-date','sku','quantity-to-ship','recipient-name','ship-address-1','ship-city','ship-country','ship-state','ship-postal-code','ship-phone-number','item-price']
 const amazonLine=['111-1234567-0123456','00012345678901','2026-12-01T12:00:00Z','CY-FIXTURE-UAT','1','Fixture','1 Test St','Boston','US','MA','02108','5550100','99.00']
 const amazonFile={name:'amazon-fixture.txt',mimeType:'text/plain',buffer:Buffer.from(amazonHeader.join('\t')+'\n'+amazonLine.join('\t')+'\n')}
 await p.locator('input[type=file]').setInputFiles(amazonFile)
 await p.getByRole('button',{name:'预检订单',exact:true}).click()
 await p.getByRole('cell',{name:'28.00',exact:true}).waitFor()
 await p.getByText('已核对订单及当前合作价格',{exact:true}).click()
 await p.getByRole('button',{name:'确认创建春意订单'}).click()
 await p.getByText('成功创建 1 笔春意订单',{exact:false}).waitFor()
 await p.getByRole('link',{name:'春意订单列表',exact:true}).click()
 await p.locator('.ag-cell').filter({hasText:'111-1234567-0123456'}).first().waitFor()

 await p.getByRole('link',{name:'合作报价',exact:true}).click()
 await p.getByRole('cell',{name:'CY-FIXTURE-UAT',exact:true}).waitFor()
 await p.getByRole('link',{name:'导入 / 复制订单',exact:true}).click()
 await p.getByRole('button',{name:'复制粘贴订单',exact:true}).click()
 await p.locator('textarea').fill('订单号：10376936035852991\n下单日期：2026-11-25\nSKU：CY-FIXTURE-UAT\n数量：1\n收件人：Fixture\n电话：5550000000\n国家：US\n州：CA\n城市：Los Angeles\n地址：Fixture Street\n邮编：90001')
 await p.getByRole('button',{name:'解析订单信息'}).click()
 await p.getByRole('button',{name:'预检订单',exact:true}).click()
 await p.getByRole('cell',{name:'28.00',exact:true}).waitFor()
 await p.getByText('已核对订单及当前合作价格',{exact:true}).click()
 await p.getByRole('button',{name:'确认创建春意订单'}).click()
 await p.getByText('成功创建 1 笔春意订单',{exact:false}).waitFor()
 await p.getByRole('link',{name:'春意订单列表',exact:true}).click()
 await p.getByRole('button',{name:/待发货/}).click()
 await p.locator('.ag-cell').filter({hasText:'CY52991-007'}).first().waitFor()
 await p.getByRole('button',{name:/已发货/}).click()
 await p.getByRole('button',{name:/全部订单/}).click()
 await p.locator('.ag-cell').filter({hasText:'CY52991-007'}).first().waitFor()
 await p.getByRole('link',{name:'财务结算',exact:true}).click()
 const download=p.waitForEvent('download');await p.getByRole('link',{name:'下载财务 Excel',exact:true}).click();const f=await download;const bytes=await readFile(await f.path());assert.equal(bytes.subarray(0,2).toString(),'PK')
 await p.setViewportSize({width:390,height:844});await p.getByRole('heading',{name:'财务结算',exact:true}).waitFor()
 assert.equal((await p.goto('/orders/collaboration')).status(),403)
 assert.deepEqual(errors,[])
 console.log('CY_V32_LOCAL_BROWSER_PASS login lands on intake, Amazon upload and create, quote, paste, grid filters, finance XLSX, mobile, cross-scope 403')
}finally{
 await browser?.close()
 if(server&&!server.killed){server.kill('SIGTERM');await new Promise(r=>server.once('exit',r))}
 if(run)await cleanupDisposableRun(run.runRoot)
 console.log('CY_V3_DISPOSABLE_CLEANUP_PASS')
}
