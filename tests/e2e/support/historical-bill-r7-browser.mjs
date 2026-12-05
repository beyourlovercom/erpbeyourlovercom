import {spawn} from 'node:child_process'
import {once} from 'node:events'
import {setTimeout as delay} from 'node:timers/promises'
import {readFile} from 'node:fs/promises'
import {chromium} from 'playwright'
import {expect} from '@playwright/test'
import {assertRuntimeEnvironment,assertLoopbackBaseUrl} from './e2e-environment.mjs'
const baseURL=assertLoopbackBaseUrl(process.env.BYL_E2E_BASE_URL)
assertRuntimeEnvironment(process.env,process.env.BYL_E2E_RUN_ROOT,{allowPopulatedDatabase:true})
if(process.env.BYL_E2E_BILL_R7!=='1')throw new Error('disposable R7 only')
const ids=JSON.parse(await readFile(process.env.BYL_E2E_RUN_ROOT+'/r7-ids.json','utf8'))
const server=spawn('php',['artisan','serve','--host=127.0.0.1','--port='+new URL(baseURL).port],{stdio:'ignore',env:process.env})
let browser
try{
 let ready=false
 for(let i=0;i<80;i++){try{if((await fetch(baseURL+'/login')).ok){ready=true;break}}catch{}await delay(250)}
 if(!ready)throw new Error('isolated server not ready')
 browser=await chromium.launch({channel:'chrome',headless:true})
 const ctx=await browser.newContext({baseURL,viewport:{width:1600,height:1000}})
 const errors=[]
 await ctx.route('**/*',r=>new URL(r.request().url()).hostname==='127.0.0.1'?r.continue():r.abort('blockedbyclient'))
 const page=await ctx.newPage();page.setDefaultTimeout(15000)
 page.on('pageerror',e=>errors.push(e.message))
 await page.goto('/login')
 await page.getByLabel('邮箱').fill('logistics-operator-'+process.env.BYL_E2E_RUN_ID.replace(/[^a-z0-9]/gi,'')+'@byl-e2e.invalid')
 await page.locator('input[name=password]').fill(process.env.BYL_E2E_ACTIVE_PASSWORD)
 await Promise.all([page.waitForURL(u=>u.pathname!=='/login'&&u.pathname!=='/'),page.getByRole('button',{name:'登录系统'}).click()])
 await page.goto('/inventory/factory')
 await page.getByRole('button',{name:'成本',exact:true}).click()
 const panel=page.locator('details.cost-import-panel').filter({has:page.getByText('月度实际发货费用',{exact:true})})
 await expect(panel.getByText('2 笔已匹配真实发货')).toBeVisible()
 await expect(panel.getByText('R7-TRACK-A',{exact:true}).first()).toBeVisible()
 await panel.getByRole('button',{name:'选择前100笔可核对运单'}).click()
 await panel.getByRole('button',{name:'核对所选 2 笔实际费用'}).click()
 await panel.getByText('已核对所选真实运单及费用明细').click()
 const recorded=page.waitForResponse(r=>r.url().endsWith('/shipments/apply')&&r.request().method()==='POST')
 await panel.getByRole('button',{name:'确认记录实际运单费用'}).click()
 expect((await (await recorded).json()).rows[0].shipping_created).toBe(2)
 await expect(panel.getByText('新增 2 项实际运单费用')).toBeVisible()
 await panel.getByRole('button',{name:'同步本月已记录费用至订单财务'}).click()
 await expect(panel.getByRole('button',{name:'确认批量入账（1）'})).toBeVisible()
 await panel.getByText('已核对所选订单的全部运输费用范围、包裹及汇率；不把未列明费用视为零。').click()
 const posted=page.waitForResponse(r=>r.url().endsWith('/historical-review/apply')&&r.request().method()==='POST')
 await panel.getByRole('button',{name:'确认批量入账（1）'}).click()
 expect((await (await posted).json()).rows[0].status).toBe('applied')
 await page.goto('/orders/'+ids.root)
 const parent=page.getByTestId('actual-shipment-cost-summary')
 await expect(parent).toBeVisible()
 await expect(parent.getByText('225.0000',{exact:true})).toBeVisible()
 await page.goto('/orders/'+ids.children[0])
 const child=page.getByTestId('actual-shipment-cost-summary')
 await expect(child.getByText('75.0000',{exact:true})).toBeVisible()
 if(errors.length)throw new Error('R7 page errors '+JSON.stringify(errors))
 console.log('R7_STAFF_BROWSER_PASS: actual tracking, child fee, parent total, confirmed finance sync')
}finally{
 if(browser)await browser.close()
 const exited=once(server,'exit').catch(()=>[])
 server.kill('SIGTERM')
 if(!await Promise.race([exited.then(()=>true),delay(1500).then(()=>false)])){server.kill('SIGKILL');await exited}
}
