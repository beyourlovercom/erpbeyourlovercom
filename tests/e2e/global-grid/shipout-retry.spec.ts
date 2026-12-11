import {expect,test} from '@playwright/test'
import {loginThroughUi,syntheticUsers} from '../support/auth-helpers'
import {installBrowserGuards} from '../support/browser-guards'

test('R2 actual workbench defaults off; browser mock requires explicit retry confirmation',async({page,context})=>{
  test.skip(process.env.BYL_E2E_SHIPOUT_RETRY!=='1'||process.env.BYL_E2E_MANUAL_RELEASE==='1','Requires disposable retry fixture')
  const guard=await installBrowserGuards(context,page)
  await page.setViewportSize({width:1586,height:928})
  await loginThroughUi(page,syntheticUsers().logisticsOperator)
  const url='/logistics/oversea/us-moreplus?view=exceptions&global_grid=1&search=E2E-SHIPOUT-RETRY'
  await page.goto(url)
  await expect(page.getByText('E2E-SHIPOUT-RETRY',{exact:true}).first()).toBeVisible()
  await expect(page.getByRole('button',{name:'API 重推',exact:true})).toHaveCount(0)
  await expect(page.getByRole('button',{name:'点击发货',exact:true}).first()).toBeVisible()
  let orderId=0
  let previews=0,sends=0
  // Simulate an independently authorized canary only in the browser response.
  // The actual Laravel runtime stays testing and all provider switches stay off.
  await page.route('**/logistics/oversea/us-moreplus?**',async route=>{
    if(route.request().isNavigationRequest()){
      const response=await route.fetch()
      const html=await response.text()
      const match=html.match(/(<script data-page="[^"]+" type="application\/json">)([\s\S]*?)(<\/script>)/)
      if(!match)throw Error('Expected Inertia page bootstrap')
      const data=JSON.parse(match[2])
      data.props.shipoutProductionOperatorAllowed=true
      const row=data.props.rows.data.find((item:{erp_order_id:string})=>item.erp_order_id==='E2E-SHIPOUT-RETRY')
      if(!row)throw Error('Synthetic row missing')
      orderId=row.order_id
      row.shipout_retry_enabled=true
      const next=html.replace(match[0],()=>match[1]+JSON.stringify(data).replace(/</g,'\\u003c')+match[3])
      await route.fulfill({response,body:next})
    }else await route.continue()
  })
  await page.route('**/shipout/production/retry-preview',async route=>{
    previews++
    const body=route.request().postDataJSON()
    expect(body.provider_order_id).toBe('SYNTHETIC-OLD-OMS')
    await route.fulfill({json:{ready:true,order_id:orderId,order_no:'BYL-R-SYNTHETIC',prior_attempt_id:1,
      payload_hash:'a'.repeat(64),ship_date:'2026-12-02',confirmation:'RETRY_SHIPOUT_ORDER_'+orderId+'_1'}})
  })
  await page.route('**/shipout/production/retry-send',async route=>{
    sends++
    const body=route.request().postDataJSON()
    expect(body.confirmation).toBe('RETRY_SHIPOUT_ORDER_'+orderId+'_1')
    expect(body.payload_hash).toBe('a'.repeat(64))
    await route.fulfill({json:{status:'acknowledged',result_code:'ASYNC_ACCEPTED_QUERY_REQUIRED'}})
  })
  await page.reload()
  const button=page.getByRole('button',{name:'API 重推',exact:true}).first()
  await expect(button).toBeVisible()
  page.once('dialog',async dialog=>{expect(dialog.message()).toContain('BYL-R-SYNTHETIC');await dialog.dismiss()})
  await button.click()
  await expect.poll(()=>previews).toBe(1)
  await expect.poll(()=>sends).toBe(0)
  await expect(page.getByRole('button',{name:'API 重推',exact:true})).toHaveCount(0)
  // Reload simulates a fresh authorized page after cancelling the prompt.
  await page.reload()
  await expect(button).toBeVisible()
  page.once('dialog',async dialog=>{expect(dialog.message()).toContain('E2E-SHIPOUT-RETRY');await dialog.accept()})
  await button.click()
  await expect.poll(()=>sends).toBe(1)
  await expect.poll(()=>previews).toBe(2)
  await expect(page.getByRole('button',{name:'API 重推',exact:true})).toHaveCount(0)
  await guard.assertClean()
  console.log('R2_BROWSER_MOCK_PASS')
})


test('R6 manual release works with provider read and retry disabled',async({page,context})=>{
  test.skip(process.env.BYL_E2E_MANUAL_RELEASE!=='1','Requires disposable manual-release fixture')
  const guard=await installBrowserGuards(context,page,{expectedRiskChallengePath:/^\/logistics\/orders\/\d+\/manual-takeover$/})
  await page.setViewportSize({width:1586,height:928})
  await loginThroughUi(page,syntheticUsers().logisticsOperator)
  await page.goto('/logistics/oversea/us-moreplus?view=exceptions&global_grid=1&search=E2E-SHIPOUT-RETRY')
  await expect(page.getByText('E2E-SHIPOUT-RETRY',{exact:true}).first()).toBeVisible()
  await expect(page.getByRole('button',{name:'API 重推',exact:true})).toHaveCount(0)
  page.once('dialog',async dialog=>{expect(dialog.message()).toContain('人工接管将保留原订单和历史');expect(dialog.message()).toContain('接管不代表仓库已取消');await dialog.accept()})
  const challenge=page.waitForResponse(r=>r.url().endsWith('/manual-takeover')&&r.request().method()==='POST'&&r.status()===409)
  const takeover=page.waitForResponse(r=>r.url().endsWith('/manual-takeover')&&r.request().method()==='POST'&&!!r.request().postDataJSON().risk_confirmation)
  await page.getByRole('button',{name:'人工接管',exact:true}).first().click()
  expect((await (await challenge).json()).error_code).toBe('MANUAL_BUSINESS_RISK_CONFIRMATION_REQUIRED')
  const ack=await takeover
  expect(ack.status()).toBe(200)
  expect(await ack.json()).toMatchObject({status:'manual_takeover',provider_post:false})
  await page.getByRole('button',{name:'点击发货',exact:true}).first().click()
  const dialog=page.getByRole('dialog',{name:'人工确认真实出库'})
  await expect(dialog).toBeVisible()
  const confirm=dialog.getByRole('button',{name:'确认发货',exact:true})
  const cancel=dialog.getByRole('button',{name:'取消',exact:true})
  await expect(confirm).toBeDisabled()
  await expect(cancel).toHaveCSS('border-top-width','1px')
  await expect(cancel).toHaveCSS('border-top-style','solid')
  await expect(confirm).toHaveCSS('border-top-width','1px')
  await expect(confirm).toHaveCSS('background-color','rgb(226, 232, 240)')
  await dialog.getByLabel('真实物流单号').fill('UAT-R6-TRACK-001')
  await dialog.getByLabel('仓库出库凭证').fill('UAT-R6-OUT-001')
  await dialog.getByRole('checkbox').check()
  await expect(confirm).toBeEnabled()
  await expect(confirm).toHaveCSS('background-color','rgb(15, 118, 110)')
  if(process.env.BYL_E2E_VISUAL_EVIDENCE_DIR) await dialog.screenshot({path:process.env.BYL_E2E_VISUAL_EVIDENCE_DIR+'/moreplus-manual-confirm.png'})
  const shipping=page.waitForResponse(r=>r.url().endsWith('/manual-takeover-ship')&&r.request().method()==='POST')
  await dialog.getByRole('button',{name:'确认发货',exact:true}).click()
  const shipped=await shipping
  expect(shipped.status()).toBe(200)
  expect(await shipped.json()).toMatchObject({status:'shipped',provider_post:false})
  await expect(dialog).toHaveCount(0)
  await expect(page.getByText('E2E-SHIPOUT-RETRY',{exact:true})).toHaveCount(0)
  await page.goto('/logistics/oversea/us-moreplus?view=shipped&global_grid=1&search=E2E-SHIPOUT-RETRY')
  await expect(page.getByText('E2E-SHIPOUT-RETRY',{exact:true}).first()).toBeVisible()
  const shippedRow=await page.evaluate(()=>{const bootstrap=document.querySelector('script[data-page][type="application/json"]');return JSON.parse(bootstrap?.textContent||'{}').props?.rows?.data?.find((row:{erp_order_id:string})=>row.erp_order_id==='E2E-SHIPOUT-RETRY')})
  expect(shippedRow?.tracking_number).toBe('UAT-R6-TRACK-001')
  await guard.assertClean()
  console.log('R6_MANUAL_BROWSER_PASS')
})
