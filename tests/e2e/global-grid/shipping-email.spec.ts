import {expect,test,type Page,type BrowserContext} from '@playwright/test'
import {loginThroughUi,syntheticUsers} from '../support/auth-helpers'

test.skip(process.env.BYL_E2E_SHIPPING_EMAIL!=='1','Requires isolated shipping-email fixture')
const settings='/marketing/emails/erp/shipping/settings'
const preview='/marketing/emails/erp/shipping/preview'
const panel=(p:Page)=>p.getByTestId('shipping-email-panel')
async function guard(context:BrowserContext){
 const attempted:string[]=[]
 await context.route('**/*', async route=>{
  const req=route.request(),u=new URL(req.url()),m=req.method()
  if(u.hostname!=='127.0.0.1' || (!['GET','HEAD','OPTIONS'].includes(m)&&!
     ((m==='POST'&&['/login',preview].includes(u.pathname))||(m==='PATCH'&&u.pathname===settings)||(m==='PUT'&&u.pathname==='/ui/preferences/workspace.tabs.v3')))){
     attempted.push(m+' '+u.pathname)
     return route.abort('blockedbyclient')
  }
  return route.continue()
 })
 return attempted
}
async function openPanel(page:Page){
 await page.goto('/marketing/emails')
 await page.getByRole('button',{name:'ERP 自动邮件',exact:true}).click()
 await expect(page.getByText('物流单号通知 · Tracking Ready',{exact:true})).toBeVisible()
 await page.getByRole('button',{name:'管理',exact:true}).click()
 await expect(panel(page)).toBeVisible()
}
async function requestThroughBrowser(page:Page,method:string,path:string,payload:unknown){
 return page.evaluate(async ({method,path,payload})=>{
 const csrf=decodeURIComponent(document.cookie.split('; ').find(s=>s.startsWith('XSRF-TOKEN='))?.slice('XSRF-TOKEN='.length)??'')
 const r=await fetch(path,{method,headers:{'Accept':'application/json','Content-Type':'application/json','X-XSRF-TOKEN':csrf},body:JSON.stringify(payload)})
 return r.status
 },{method,path,payload})
}

test('admin exercises real ERP route, safe tracking previews, off-only save and persistent revision',async({page,context})=>{
 const attempted=await guard(context)
 await page.setViewportSize({width:1440,height:1000})
 await loginThroughUi(page,syntheticUsers().authorized)
 await openPanel(page)
 const p=panel(page)
 await expect(p.getByRole('checkbox',{name:'启用自动通知'})).toBeDisabled()
 await expect(p.getByRole('checkbox',{name:'启用自动通知'})).not.toBeChecked()
 await expect(p.getByText('BeYourLover <shipping@beyourlover.com>',{exact:true})).toBeVisible()
 await expect(p.getByText('support@beyourlover.com',{exact:true})).toBeVisible()
 const sender=p.getByLabel('发件邮箱')
 await expect(sender).toHaveValue('shipping@beyourlover.com')
 await expect(sender.locator('option[value="shipping@beyourlover.com"]')).toHaveText(/推荐.*未验证/)
 await expect(sender.locator('option[value="andy@beyourlover.com"]')).toHaveText(/自动通知已验证/)
 await sender.selectOption('andy@beyourlover.com')
 await expect(p.getByText('BeYourLover <andy@beyourlover.com>',{exact:true})).toBeVisible()
 await expect(p.getByRole('checkbox',{name:'启用自动通知'})).toBeDisabled()
 await expect(sender.locator('option[value="arbitrary@beyourlover.com"]')).toHaveCount(0)
 const matrix=p.getByTestId('shipping-scope-matrix')
 await expect(matrix).toBeVisible()
 await expect(matrix.getByTestId('shipping-scope-customer-wy')).toBeChecked()
 await expect(matrix.getByTestId('shipping-scope-customer-usps')).not.toBeChecked()
 await expect(matrix.getByTestId('shipping-scope-customer-other')).not.toBeChecked()
 await expect(matrix.locator('input[data-testid^="shipping-scope-customer-"]:checked')).toHaveCount(1)
 const kolInputs=matrix.locator('input[data-testid^="shipping-scope-kol_fulfillment-"]')
 expect(await kolInputs.count()).toBeGreaterThan(10)
 await expect(matrix.locator('input[data-testid^="shipping-scope-kol_fulfillment-"]:checked')).toHaveCount(await kolInputs.count())
 await matrix.getByTestId('shipping-scope-customer-usps').check()
 await matrix.getByTestId('shipping-scope-kol_fulfillment-dhl').uncheck()
 await expect(matrix.getByTestId('shipping-scope-kol_fulfillment-usps')).toBeChecked()
 await expect(matrix.getByTestId('shipping-scope-customer-dhl')).not.toBeChecked()
 const subject=p.getByLabel('邮件主题'),html=p.getByLabel('HTML 正文'),plain=p.getByLabel('纯文本正文')
 const original=await subject.inputValue()
 const value={sender:'andy@beyourlover.com',enabled:false,subject:original+' (UAT)',html:await html.inputValue(),plain:await plain.inputValue()}
 await subject.fill(value.subject)
 for(const [mode,domain] of [['domestic','https://t.17track.net/en#nums='],['usps','https://tools.usps.com/go/TrackConfirmAction?tLabels=']]){
  await p.getByLabel('模拟配送方式').selectOption(mode)
  const receipt=page.waitForResponse(r=>r.request().method()==='POST'&&new URL(r.url()).pathname===preview)
  await p.getByRole('button',{name:'模拟预览（不发送）',exact:true}).click()
  const response=await receipt
  expect(response.status()).toBe(200)
  const data=await response.json()
  expect(data.simulated).toBe(true)
  expect(data.from).toBe('andy@beyourlover.com')
  expect(data.reply_to).toBe('support@beyourlover.com')
  expect(data.to).toBeUndefined()
  const iframe=p.locator('iframe')
  await expect(iframe).toHaveAttribute('sandbox','')
  const frame=iframe.contentFrame()
  await expect(frame.getByRole('heading',{name:'Your package tracking is ready'})).toBeVisible()
  await expect(frame.getByText('ITEMS IN THIS PACKAGE',{exact:true})).toBeVisible()
  for(const item of ['Sample Product A','Sample Product B','DEMO-SKU-001','DEMO-SKU-002']) await expect(frame.getByText(item,{exact:true})).toBeVisible()
  const href=await frame.getByRole('link',{name:/Track your package/}).getAttribute('href')
  expect(href?.startsWith(domain)).toBe(true)
  expect(data.text).toContain('Sample Product A')
  expect(data.text).toContain('DEMO-SKU-002')
  await p.getByRole('button',{name:'手机',exact:true}).click()
  await expect.poll(async()=>Math.round((await iframe.boundingBox())!.width)).toBe(375)
  await p.getByRole('button',{name:'桌面',exact:true}).click()
  console.log('SHIPPING_PREVIEW_REAL_PASS',JSON.stringify({mode,domain,sandbox:true,items:2,mobileWidth:375,simulated:true}))
 }
 expect(await requestThroughBrowser(page,'PATCH',settings,{...value,enabled:true})).toBe(422)
 expect(await requestThroughBrowser(page,'PATCH',settings,{...value,sender:'arbitrary@beyourlover.com'})).toBe(422)
 expect(await requestThroughBrowser(page,'POST',preview,{...value,sender:'arbitrary@beyourlover.com',mode:'domestic'})).toBe(422)
 const saved=page.waitForResponse(r=>r.request().method()==='PATCH'&&new URL(r.url()).pathname===settings)
 await p.getByRole('button',{name:'保存 ERP 模板'}).click()
 const response=await saved
 expect(response.status()).toBe(200)
 const result=(await response.json()).settings
 expect(result.enabled).toBe(false)
 expect(result.sender).toBe('andy@beyourlover.com')
 expect(result.scope_rules.customer).toEqual(['wy','usps'])
 expect(result.scope_rules.kol_fulfillment).not.toContain('dhl')
 expect(result.scope_rules.kol_fulfillment).toContain('other')
 await expect(p.getByText('ERP 模板已保存；未发送邮件。')).toBeVisible()
 await page.reload()
 await page.getByRole('button',{name:'ERP 自动邮件',exact:true}).click()
 await page.getByRole('button',{name:'管理',exact:true}).click()
 await expect(panel(page).getByLabel('邮件主题')).toHaveValue(value.subject)
 await expect(panel(page).getByLabel('发件邮箱')).toHaveValue('andy@beyourlover.com')
 await expect(panel(page).getByTestId('shipping-scope-customer-usps')).toBeChecked()
 await expect(panel(page).getByTestId('shipping-scope-kol_fulfillment-dhl')).not.toBeChecked()
 await expect(panel(page).getByTestId('shipping-scope-kol_fulfillment-other')).toBeChecked()
 await expect(panel(page).getByText('BeYourLover <andy@beyourlover.com>',{exact:true})).toBeVisible()
 await expect(panel(page).getByRole('checkbox',{name:'启用自动通知'})).toBeDisabled()
 await panel(page).getByRole('button',{name:'发送记录',exact:true}).click()
 await expect(panel(page).getByText('暂无自动通知任务。')).toBeVisible()
 expect(attempted).toEqual([])
 console.log('SHIPPING_ADMIN_REAL_PASS sender selection + off-save + reload + arbitrary sender 422 + enable 422 + zero tasks UI')
})

test('nonadmin marketing viewer cannot see settings or use mutation/preview routes',async({page,context})=>{
 const attempted=await guard(context)
 await loginThroughUi(page,syntheticUsers().unauthorized)
 const response=await page.goto('/marketing/emails')
 expect(response?.status()).toBe(200)
 await expect(page.getByRole('heading',{name:'网站邮件设置',level:1})).toBeVisible()
 await expect(page.getByRole('button',{name:'ERP 自动邮件',exact:true})).toHaveCount(0)
 await expect(page.getByText('物流单号通知 · Tracking Ready',{exact:true})).toHaveCount(0)
 await expect(panel(page)).toHaveCount(0)
 expect(await requestThroughBrowser(page,'PATCH',settings,{})).toBe(403)
 expect(await requestThroughBrowser(page,'POST',preview,{})).toBe(403)
 expect(attempted).toEqual([])
 console.log('SHIPPING_VIEWER_REAL_PASS admin settings hidden + preview/update 403')
})
