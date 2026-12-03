import { spawn } from 'node:child_process'
import { once } from 'node:events'
import { setTimeout as delay } from 'node:timers/promises'
import { chromium } from 'playwright'
import { expect } from '@playwright/test'
import { assertRuntimeEnvironment, assertLoopbackBaseUrl } from './e2e-environment.mjs'
import path from 'node:path'
const baseURL=assertLoopbackBaseUrl(process.env.BYL_E2E_BASE_URL)
assertRuntimeEnvironment(process.env,process.env.BYL_E2E_RUN_ROOT,{allowPopulatedDatabase:true})
if(process.env.BYL_E2E_BILL_R5!=='1')throw new Error('dedicated disposable suite only')
const port=new URL(baseURL).port
const server=spawn('php',['artisan','serve','--host=127.0.0.1','--port='+port],{stdio:'ignore',env:process.env})
let browser
try{
 let ready=false
 for(let i=0;i<80;i++){try{if((await fetch(baseURL+'/login')).ok){ready=true;break}}catch{} await delay(250)}
 if(!ready)throw new Error('isolated web server not ready')
 browser=await chromium.launch({channel:'chrome',headless:true})
 const context=await browser.newContext({baseURL,viewport:{width:1600,height:1000}})
 let external=0;const errors=[]
 await context.route('**/*',async route=>{if(new URL(route.request().url()).hostname!=='127.0.0.1'){external++;await route.abort('blockedbyclient')}else await route.continue()})
 const page=await context.newPage();page.setDefaultTimeout(15000)
 page.on('pageerror',e=>errors.push(e.message))
 page.on('console',m=>{if(m.type()==='error')errors.push(m.text().slice(0,300))})
 await page.goto('/login')
 await page.getByLabel('邮箱').fill('logistics-operator-'+process.env.BYL_E2E_RUN_ID.replace(/[^a-z0-9]/gi,'')+'@byl-e2e.invalid')
 await page.locator('input[name=password]').fill(process.env.BYL_E2E_ACTIVE_PASSWORD)
 await Promise.all([page.waitForURL(u=>u.pathname!=='/login'&&u.pathname!=='/'),page.getByRole('button',{name:'登录系统'}).click()])
 console.log('R5_STAFF_LOGIN_PASS')
 await page.goto('/logistics/rates')
 await page.getByRole('button',{name:'实际结算账单',exact:true}).click()
 await page.getByLabel('账单所属仓库').selectOption('FACTORY')
 console.log('R5_RATE_CENTER_PASS')
 const upload=page.locator('details.batch-bill')
 await upload.locator('summary').click()
 await upload.locator('input[type=file]').setInputFiles([path.join(process.env.BYL_E2E_RUN_ROOT,'bill-9.xlsx'),path.join(process.env.BYL_E2E_RUN_ROOT,'bill-10.xlsx')])
 const preview=page.waitForResponse(r=>r.url().includes('/batch-import/preview')&&r.request().method()==='POST')
 await upload.getByRole('button',{name:'生成批量预览（2）'}).click()
 const response=await preview;expect(response.ok()).toBeTruthy()
 expect((await response.json()).rows.map((r)=>r.status)).toEqual(['ready','ready'])
 await upload.getByText('已核对所选账单的业务归属、币种、合计和其他费用').click()
 const apply=page.waitForResponse(r=>r.url().includes('/batch-import/apply')&&r.request().method()==='POST')
 await upload.getByRole('button',{name:'确认导入（2）'}).click()
 const a=await apply;expect(a.ok()).toBeTruthy();expect((await a.json()).rows.map((r)=>r.status)).toEqual(['applied','applied'])
 console.log('R5_BATCH_FILE_UPLOAD_AND_APPLY_PASS')
 const review=page.locator('details').filter({has:page.getByText('历史订单实际费用 · 批量核对',{exact:true})})
 await review.locator('summary').click()
 const queue=page.waitForResponse(r=>r.url().endsWith('/costs/historical-review'))
 await review.getByRole('button',{name:'读取已导入账单'}).click()
 const q=await queue;expect(q.ok()).toBeTruthy()
 const rows=(await q.json()).rows;expect(rows.filter((r)=>r.eligible_for_preview)).toHaveLength(2);expect(rows.some((r)=>r.accounting_scope==='historical_or_collaboration')).toBeTruthy()
 await review.getByRole('button',{name:'选中当前前100组'}).click()
 const pre=page.waitForResponse(r=>r.url().includes('/historical-review/preview')&&r.request().method()==='POST')
 await review.getByRole('button',{name:'批量核销预览'}).click()
 const p=await pre;expect(p.ok()).toBeTruthy();expect((await p.json()).rows.filter((r)=>r.can_apply)).toHaveLength(2)
 await review.getByText('已核对所选订单的全部运输费用范围、包裹及汇率；不把未列明费用视为零。').click()
 const post=page.waitForResponse(r=>r.url().includes('/historical-review/apply')&&r.request().method()==='POST')
 await review.getByRole('button',{name:'确认批量入账（2）'}).click()
 const posted=await post;expect(posted.ok()).toBeTruthy();expect((await posted.json()).rows.map((r)=>r.status)).toEqual(['applied','applied'])
 console.log('R5_HISTORICAL_BATCH_POST_PASS')
 await page.goto('/inventory/factory')
 await page.getByRole('button',{name:'成本',exact:true}).click()
 const batchRow=page.locator('.reconciliation-panel').getByText('settlement:B007:domestic-parcel:2026-09',{exact:true}).first()
 await batchRow.waitFor({state:"visible"})
 const row=batchRow.locator('xpath=ancestor::*[self::tr or @role="row"][1]')
 await row.getByRole('button',{name:'计算核销预览'}).click()
 await page.getByText('核销预览已锁定',{exact:true}).waitFor({state:'visible'})
 await page.getByRole('button',{name:'确认核销真实物流成本'}).click()
 await page.getByText('核销预览已锁定',{exact:true}).waitFor({state:'detached'})

 console.log('R5_SHIPMENT_BRIDGE_BROWSER_PASS')
 const monthly=page.locator('details').filter({has:page.getByText('历史订单实际费用 · 批量核对',{exact:true})})
 await monthly.locator('summary').click()
 const mq=page.waitForResponse(r=>r.url().endsWith('/costs/historical-review'))
 await monthly.getByRole('button',{name:'读取已导入账单'}).click()
 const mrows=(await (await mq).json()).rows
 expect(mrows.some(r=>r.match_status==='shipment_match'&&r.eligible_for_preview)).toBeTruthy()
 await monthly.getByRole('button',{name:'选中当前前100组'}).click()
 const mp=page.waitForResponse(r=>r.url().includes('/historical-review/preview')&&r.request().method()==='POST')
 await monthly.getByRole('button',{name:'批量核销预览'}).click()
 const mplans=(await (await mp).json()).rows
 expect(mplans.filter(r=>r.can_apply)).toHaveLength(1)
 expect(mplans.filter(r=>r.can_apply)[0].domestic_shipment).toBeTruthy()
 await monthly.getByText('已核对所选订单的全部运输费用范围、包裹及汇率；不把未列明费用视为零。').click()
 const ma=page.waitForResponse(r=>r.url().includes('/historical-review/apply')&&r.request().method()==='POST')
 await monthly.getByRole('button',{name:'确认批量入账（1）'}).click()
 expect((await (await ma).json()).rows[0].status).toBe('applied')
 console.log('R6_DOMESTIC_MONTHLY_SYNC_BROWSER_PASS')

 if(external||errors.length)throw new Error('browser guard external='+external+' errors='+JSON.stringify(errors))
 console.log('R5_STAFF_BROWSER_PASS')
}finally{
 if(browser)await browser.close()
 const exited=once(server,'exit').catch(()=>[])
 server.kill('SIGTERM')
 if(!await Promise.race([exited.then(()=>true),delay(1500).then(()=>false)])){server.kill('SIGKILL');await exited}
}
