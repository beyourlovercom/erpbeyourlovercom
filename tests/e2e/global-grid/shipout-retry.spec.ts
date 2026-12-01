import {expect,test} from '@playwright/test'
import {loginThroughUi,syntheticUsers} from '../support/auth-helpers'
import {installBrowserGuards} from '../support/browser-guards'

test('R2 actual workbench defaults off; browser mock requires explicit retry confirmation',async({page,context})=>{
  test.skip(process.env.BYL_E2E_SHIPOUT_RETRY!=='1','Requires disposable synthetic fixture')
  const guard=await installBrowserGuards(context,page)
  await page.setViewportSize({width:1586,height:928})
  await loginThroughUi(page,syntheticUsers().logisticsOperator)
  const url='/logistics/oversea/us-moreplus?view=exceptions&global_grid=1&search=E2E-SHIPOUT-RETRY'
  await page.goto(url)
  await expect(page.getByText('E2E-SHIPOUT-RETRY',{exact:true}).first()).toBeVisible()
  await expect(page.getByRole('button',{name:'API 重推',exact:true})).toHaveCount(0)
  await expect(page.getByRole('button',{name:'确认发货',exact:true}).first()).toBeVisible()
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
