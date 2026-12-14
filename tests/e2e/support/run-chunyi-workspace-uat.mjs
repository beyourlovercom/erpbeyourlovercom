import {createDisposableRun,cleanupDisposableRun,runManagedChild,assertRuntimeEnvironment} from './e2e-environment.mjs'
import {chromium} from '@playwright/test'
import {spawn} from 'node:child_process'
import {mkdir,readFile} from 'node:fs/promises'
import path from 'node:path'
import assert from 'node:assert/strict'
const mtzn=process.argv.includes('--mtzn')
const dealerName=mtzn?'墨瞳智能':'春意'
const dealerKey=mtzn?'mtzn':'cy'
const dealerPrefix=mtzn?'MTZN':'CY'
let run,server,browser
try{
 run=await createDisposableRun()
 const {env,runRoot}=run
 env.LARAVEL_STORAGE_PATH=path.join(runRoot,'storage')
 for(const sub of ['app/private','app/public','framework/cache/data','framework/sessions','framework/views','logs'])await mkdir(path.join(env.LARAVEL_STORAGE_PATH,sub),{recursive:true,mode:0o700})
 for(const args of [['tests/e2e/support/provision-users.php','--runtime-preflight'],['artisan','migrate','--force','--quiet'],['tests/e2e/support/provision-users.php']])await runManagedChild('php',args,{env,timeout:30000})
 assertRuntimeEnvironment(env,runRoot,{allowPopulatedDatabase:true})
 const provision=['artisan','tinker','--execute=if (!app()->environment("testing") || config("database.default")!=="sqlite") throw new RuntimeException("wrong env");$u=App\\Modules\\Identity\\Infrastructure\\Models\\User::create(["name"=>"CY Fixture","email"=>"cy-fixture@local.test","password"=>"password","is_active"=>true]);$u->roles()->attach(DB::table("roles")->where("key","dealer_external")->value("id"));$p=App\\Modules\\Products\\Infrastructure\\Models\\Product::create(["sku"=>"CY-FIXTURE-UAT","name"=>"Fixture Product","brand"=>"BYL","is_active"=>true]);$company=App\\Modules\\Customers\\Infrastructure\\Models\\Company::create(["name"=>"春意","owner_id"=>$u->id,"status"=>"prospect"]);if((int)$company->id!==1)throw new RuntimeException("fixture company id");$book=DB::table("b2b_price_books")->insertGetId(["kind"=>"dealer","identity_key"=>"dealer:".$company->id,"company_id"=>$company->id,"created_at"=>now(),"updated_at"=>now()]);$binding=DB::table("dealer_account_bindings")->insert(["user_id"=>$u->id,"company_id"=>$company->id,"landing_key"=>"cy.import","created_at"=>now(),"updated_at"=>now()]);$rev=DB::table("b2b_price_revisions")->insertGetId(["book_id"=>$book,"state"=>"published","payload"=>json_encode(["currency"=>"USD","warehouse_ids"=>[1,2,3],"rows"=>[["product_id"=>$p->id,"sku"=>$p->sku,"name"=>$p->name,"unit_price"=>"28.00"]]]),"submitted_by"=>$u->id,"created_at"=>now(),"updated_at"=>now()]);DB::table("b2b_price_books")->where("id",$book)->update(["published_revision_id"=>$rev]);']
 if(mtzn){
  provision[2]=provision[2].replace('"name"=>"春意"','"name"=>"墨瞳智能"').replace('!==1)throw','!==2)throw').replace('"cy.import"','"mtzn.import"').replace('cy-fixture@local.test','mtzn-fixture@local.test').replaceAll('CY-FIXTURE-UAT','MTZN-FIXTURE-UAT').replace('\"unit_price\"=>\"28.00\"','\"unit_price\"=>\"38.00\"').replace('$company=App', '$unused=DB::table("companies")->insertGetId(["name"=>"CY Fixture Reserved","owner_id"=>$u->id,"status"=>"prospect","created_at"=>now(),"updated_at"=>now()]);$company=App')
 }
 await runManagedChild('php',provision,{env,timeout:30000})

 server=spawn('php',['-d','variables_order=EGPCS','-S','127.0.0.1:'+run.port,path.resolve('vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php')],{env,cwd:path.resolve('public'),stdio:'ignore'})
 const base=env.BYL_E2E_BASE_URL
 let ready=false
 for(let i=0;i<80;i++){try{if((await fetch(base+'/login')).ok){ready=true;break}}catch{}await new Promise(r=>setTimeout(r,250))}
 assert(ready)
 browser=await chromium.launch({headless:true})
 const ctx=await browser.newContext({viewport:{width:1500,height:950},baseURL:base})
 await ctx.route('**/*',r=>new URL(r.request().url()).origin===base?r.continue():r.abort())
 const p=await ctx.newPage();p.setDefaultTimeout(12000);const errors=[];p.on('pageerror',e=>errors.push(e.message))
 const route='/orders/collaboration/'+dealerKey
 await p.goto('/login');await p.getByLabel('邮箱').fill(dealerKey+'-fixture@local.test');await p.locator('input[name=password]').fill('password');await p.getByRole('button',{name:'登录系统'}).click();await p.waitForURL(u=>u.pathname===route+'/import')
 await p.getByRole('heading',{name:dealerName+'合作工作台'}).waitFor()
 if(mtzn){
 await p.getByRole('button',{name:'WooCommerce 导入',exact:true}).click()
 await p.getByRole('heading',{name:'WooCommerce 网站连接'}).waitFor()
 await p.getByText('尚未配置 · 未启用',{exact:true}).waitFor()
 assert.equal(await p.getByRole('link',{name:'连接设置',exact:true}).count(),1)
 assert.equal(await p.getByRole('button',{name:'同步订单',exact:true}).isEnabled(),false)
 await p.getByRole('link',{name:'连接设置',exact:true}).click()
 await p.getByRole('heading',{name:'设置',exact:true}).waitFor()
 assert.equal(await p.locator('.cy-workspace-tabs a').count(),mtzn?7:6)
 if(mtzn){
  await p.getByRole('link',{name:'查看 API 开通教程',exact:true}).click()
  await p.waitForURL(u=>u.pathname===route+'/guide')
  await p.getByRole('heading',{name:'使用教程',exact:true}).waitFor()
  await p.getByRole('heading',{name:/WooCommerce REST API 获取与配置/}).waitFor()
  await p.getByText('Read / 读取（只读），不要选择 Write 或 Read/Write。',{exact:true}).waitFor()
  await p.setViewportSize({width:390,height:844})
  await p.getByRole('link',{name:'前往接口设置',exact:true}).click()
  await p.waitForURL(u=>u.pathname===route+'/settings')
  await p.setViewportSize({width:1500,height:950})
  await p.getByRole('link',{name:'使用教程',exact:true}).click()
  await p.getByRole('heading',{name:'使用教程',exact:true}).waitFor()
  await p.getByRole('link',{name:'前往接口设置',exact:true}).click()
  await p.waitForURL(u=>u.pathname===route+'/settings')
 }else{
  assert.equal(await p.getByRole('link',{name:'使用教程',exact:true}).count(),0)
  assert.equal(await p.getByRole('link',{name:'查看 API 开通教程',exact:true}).count(),0)
 }
 await p.getByLabel('网站域名',{exact:true}).fill('https://'+dealerKey+'.example.test')
 await p.getByLabel('Consumer Key',{exact:true}).fill('ck_'+'a'.repeat(40))
 await p.getByLabel('Consumer Secret',{exact:true}).fill('cs_'+'b'.repeat(40))
 await p.getByLabel('显示正在填写的密钥').check()
 assert.equal(await p.getByLabel('Consumer Secret',{exact:true}).getAttribute('type'),'text')
 await p.getByLabel('显示正在填写的密钥').uncheck()
 await p.getByRole('button',{name:'保存设置',exact:true}).click()
 await p.getByText('设置已保存。可测试连接或返回导入页读取订单。',{exact:true}).waitFor()
 assert.equal(await p.getByLabel('Consumer Secret',{exact:true}).inputValue(),'')
 assert.equal(await p.getByLabel('网站域名',{exact:true}).isEnabled(),false)
 await p.reload()
 await p.getByText('已配置 · 未启用',{exact:true}).waitFor()
 assert.equal(await p.getByLabel('Consumer Key',{exact:true}).inputValue(),'')
 await p.getByRole('link',{name:'返回订单导入',exact:true}).click()
 // Stage only a synthetic cooperation row in the disposable SQLite DB. No remote request.
 await runManagedChild('php',['artisan','tinker','--execute=if(!app()->environment("testing")||config("database.default")!=="sqlite")throw new RuntimeException("wrong env");$c=DB::table("dealer_woo_connections")->first();DB::table("dealer_woo_review_orders")->insert(["connection_id"=>$c->id,"remote_order_id"=>50001,"remote_number"=>"FIX-50001","order_date"=>"2026-12-01","cooperation_lines"=>json_encode([["id"=>1,"sku"=>"'+dealerPrefix+'-FIXTURE-UAT","quantity"=>2,"unit_price"=>"28.00"]]),"mixed"=>true,"snapshot_hash"=>str_repeat("a",64),"status"=>"pending","created_at"=>now(),"updated_at"=>now()]);'],{env,timeout:30000})
 await p.getByRole('button',{name:'WooCommerce 导入',exact:true}).click()
 const reviewRow=p.getByRole('row').filter({hasText:'FIX-50001'})
 await reviewRow.getByText('待审核',{exact:true}).waitFor()
 await reviewRow.getByText('混合订单 · 仅合作商品',{exact:true}).waitFor()
 assert.equal(await reviewRow.getByRole('button',{name:'通过审核',exact:true}).isEnabled(),false)
 assert.equal(await p.getByRole('button',{name:'预检订单',exact:true}).count(),0)
 await reviewRow.getByRole('button',{name:'拒绝发货',exact:true}).click()
 await p.getByText('已拒绝发货，可重新通过审核。',{exact:false}).waitFor()
 await reviewRow.getByText('拒绝发货',{exact:true}).waitFor()
 assert.equal(await reviewRow.getByRole('button',{name:'拒绝发货',exact:true}).count(),0)
 await p.reload()
 await p.getByRole('button',{name:'WooCommerce 导入',exact:true}).click()
 await reviewRow.getByText('拒绝发货',{exact:true}).waitFor()
 assert.equal(await reviewRow.getByRole('button',{name:'通过审核',exact:true}).count(),1)

 }else{
  assert.equal(await p.getByRole('button',{name:'WooCommerce 导入',exact:true}).count(),0)
  await p.getByRole('link',{name:'设置',exact:true}).click()
  await p.getByRole('heading',{name:'领星 ERP API 接入',exact:true}).waitFor()
  await p.getByText('销售渠道：Amazon · ERP 系统：领星',{exact:true}).waitFor()
  assert.equal(await p.getByRole('heading',{name:'WooCommerce 网站连接'}).count(),0)
  assert.equal(await p.getByRole('link',{name:'使用教程',exact:true}).count(),0)
  assert.equal(await p.getByRole('link',{name:'查看 API 开通教程',exact:true}).count(),0)
  assert.equal(await p.locator('.cy-workspace-tabs a').count(),6)
  assert.equal(await p.getByLabel('App Secret',{exact:true}).getAttribute('type'),'password')
  assert.equal(await p.getByRole('button',{name:'保存并测试连接',exact:true}).isEnabled(),false)
  await p.getByRole('link',{name:'返回订单导入',exact:true}).click()
 }
 await p.getByRole('button',{name:'Amazon 订单导入',exact:true}).click()
 await p.getByRole('heading',{name:'上传 Amazon FBM 原始报表'}).waitFor()
 const amazonHeader=['order-id','order-item-id','purchase-date','sku','quantity-to-ship','recipient-name','ship-address-1','ship-city','ship-country','ship-state','ship-postal-code','ship-phone-number','item-price']
 const amazonLine=['111-1234567-0123456','00012345678901','2026-12-01T12:00:00Z',dealerPrefix+'-FIXTURE-UAT','1','Fixture','1 Test St','Boston','US','MA','02108','5550100','99.00']
 const amazonFile={name:'amazon-fixture.txt',mimeType:'text/plain',buffer:Buffer.from(amazonHeader.join('\t')+'\n'+amazonLine.join('\t')+'\n')}
 await p.locator('input[type=file]').setInputFiles(amazonFile)
 await p.getByRole('button',{name:'预检订单',exact:true}).click()
 await p.getByRole('cell',{name:mtzn?'38.00':'28.00',exact:true}).waitFor()
 await p.getByText('已核对订单及当前合作价格',{exact:true}).click()
 await p.getByRole('button',{name:'确认创建'+dealerName+'订单'}).click()
 await p.getByText('成功创建 1 笔'+dealerName+'订单',{exact:false}).waitFor()
 await p.getByRole('link',{name:dealerName+'订单列表',exact:true}).click()
 await p.locator('.ag-cell').filter({hasText:'111-1234567-0123456'}).first().waitFor()

 await p.getByRole('link',{name:'合作报价',exact:true}).click()
 await p.getByRole('cell',{name:dealerPrefix+'-FIXTURE-UAT',exact:true}).waitFor()
 await p.getByRole('link',{name:'合作库存',exact:true}).click()
 await p.getByRole('heading',{name:'合作商品库存'}).waitFor()
 await p.getByRole('cell',{name:dealerPrefix+'-FIXTURE-UAT',exact:true}).waitFor()
 assert.equal(await p.locator('.cy-workspace-tabs a').count(),mtzn?7:6)
 await p.getByLabel('搜索库存商品').fill('NO-MATCH')
 await p.getByText('暂无符合条件的商品').waitFor()
 await p.getByLabel('搜索库存商品').clear()
 await p.getByRole('button',{name:'刷新库存',exact:true}).click()
 await p.getByRole('cell',{name:dealerPrefix+'-FIXTURE-UAT',exact:true}).waitFor()
 await p.getByRole('link',{name:'导入 / 复制订单',exact:true}).click()
 await p.getByRole('button',{name:'复制粘贴订单',exact:true}).click()
 await p.locator('textarea').fill('订单号：10376936035852991\n下单日期：2026-11-25\nSKU：'+dealerPrefix+'-FIXTURE-UAT\n数量：1\n收件人：Fixture\n电话：5550000000\n国家：US\n州：CA\n城市：Los Angeles\n地址：Fixture Street\n邮编：90001')
 await p.getByRole('button',{name:'解析订单信息'}).click()
 await p.getByRole('button',{name:'预检订单',exact:true}).click()
 await p.getByRole('cell',{name:mtzn?'38.00':'28.00',exact:true}).waitFor()
 await p.getByText('已核对订单及当前合作价格',{exact:true}).click()
 await p.getByRole('button',{name:'确认创建'+dealerName+'订单'}).click()
 await p.getByText('成功创建 1 笔'+dealerName+'订单',{exact:false}).waitFor()
 await p.getByRole('link',{name:dealerName+'订单列表',exact:true}).click()
 await p.getByRole('button',{name:/待发货/}).click()
 await p.locator('.ag-cell').filter({hasText:dealerPrefix+'52991-007'}).first().waitFor()
 await p.getByRole('button',{name:/已发货/}).click()
 await p.getByRole('button',{name:/全部订单/}).click()
 await p.locator('.ag-cell').filter({hasText:dealerPrefix+'52991-007'}).first().waitFor()
 await p.getByRole('link',{name:'财务结算',exact:true}).click()
 const download=p.waitForEvent('download');await p.getByRole('link',{name:'下载财务 Excel',exact:true}).click();const f=await download;const bytes=await readFile(await f.path());assert.equal(bytes.subarray(0,2).toString(),'PK')
 await p.setViewportSize({width:390,height:844});await p.getByRole('heading',{name:'财务结算',exact:true}).waitFor()
 assert.equal((await p.goto('/orders/collaboration')).status(),403)
 assert.equal((await p.goto('/orders/collaboration/'+(mtzn?'cy':'mtzn')+'/price')).status(),403)
 assert.equal((await p.goto('/orders/collaboration/'+(mtzn?'cy':'mtzn')+'/settings')).status(),403)
 if(!mtzn)assert.equal((await p.goto('/orders/collaboration/mtzn/guide')).status(),403)
 else {
  const guest=await browser.newContext({baseURL:base})
  const response=await guest.request.get('/orders/collaboration/mtzn/guide',{maxRedirects:0})
  assert.equal(response.status(),302)
  assert.match(response.headers().location,/login/)
  await guest.close()
 }
 console.log(dealerPrefix+'_GUIDE_BROWSER_PASS')
 assert.deepEqual(errors,[])
 console.log(dealerPrefix+'_V34_LOCAL_BROWSER_PASS dealer review rejection persisted, login lands on intake, Amazon upload and create, quote, paste, grid filters, finance XLSX, mobile, cross-scope 403')
}finally{
 await browser?.close()
 if(server&&!server.killed){server.kill('SIGTERM');await new Promise(r=>server.once('exit',r))}
 if(run)await cleanupDisposableRun(run.runRoot)
 console.log('CY_V3_DISPOSABLE_CLEANUP_PASS')
}
