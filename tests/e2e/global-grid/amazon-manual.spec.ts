import { expect,test } from '@playwright/test'
import { loginThroughUi,syntheticUsers } from '../support/auth-helpers'
test.skip(process.env.BYL_E2E_AMAZON_MANUAL!=='1','Requires disposable Amazon fixture')
const url='/logistics/oversea/us-amz?view=pending&global_grid=1&search=E2E-AMZ-MANUAL'
test('Amazon real Chromium operator and view-only controls',async({page,browser})=>{
  await page.setViewportSize({width:1528,height:992})
  await loginThroughUi(page,syntheticUsers().logisticsOperator)
  await page.goto(url)
  const rail=page.getByTestId('oversea-compact-warehouse-rail')
  await expect(rail.getByRole('button',{name:'切换仓库：亚马逊仓库发货'})).toHaveClass(/active/)
  await expect(page.getByTestId('amazon-manual-flow')).toBeVisible()
  await expect(page.getByText('E2E-AMZ-MANUAL',{exact:true}).first()).toBeVisible()
  await expect(page.getByText('一键推送仓库',{exact:true})).toHaveCount(0)
  await expect(page.getByText('上传物流回传表',{exact:false})).toHaveCount(0)
  await expect(page.getByText('下载仓库下单表',{exact:false})).toHaveCount(0)
  await rail.getByRole('button',{name:'切换仓库：全部海外仓'}).click()
  await expect(page).toHaveURL(u=>u.pathname==='/logistics/oversea' && u.searchParams.get('view')==='pending')
  await expect(rail.getByRole('button',{name:'切换仓库：全部海外仓'})).toHaveClass(/active/)
  await expect(page.getByText('E2E-AMZ-MANUAL',{exact:true}).first()).toBeVisible()
  await rail.getByRole('button',{name:'切换仓库：亚马逊仓库发货'}).click()
  await expect(page).toHaveURL(u=>u.pathname==='/logistics/oversea/us-amz' && u.searchParams.get('view')==='pending')
  await expect(rail.getByRole('button',{name:'切换仓库：亚马逊仓库发货'})).toHaveClass(/active/)
  await expect(page.getByTestId('amazon-manual-flow')).toBeVisible()
  await expect(page.getByText('E2E-AMZ-MANUAL',{exact:true}).first()).toBeVisible()
  const writes:{url:string,body:any}[]=[]
  await page.route('**/logistics/oversea/orders/*/draft',async route=>{
    const r=route.request(); const body=r.postDataJSON(); writes.push({url:r.url(),body})
    const id=Number(r.url().match(/orders\/(\d+)\/draft/)?.[1]);
    await route.fulfill({json:{order_id:id,shipment_status:'pending',tracking_number:body.tracking_number,carrier:'USPS',service:'Priority',note:null,carrier_selection_source:'manual',auto_shipped:false,website_sync:null,tracking_moved:false,message:'已暂存'}})
  })
  await page.route('**/logistics/oversea/orders/*/manual-ship',async route=>{
    writes.push({url:route.request().url(),body:route.request().postDataJSON()}); await route.fulfill({status:303,headers:{location:url}})
  })
  // The row's warehouse-specific workflow uses the common editable grid.
  const fill=page.getByRole('button',{name:'填写物流',exact:true})
  const compact=page.getByRole('button',{name:'操作',exact:true})
  await expect(fill.or(compact).first()).toBeVisible()
  if(!await fill.first().isVisible()) await compact.first().click()
  await fill.first().click()
  const pop=page.getByTestId('domestic-pending-popover')
  await expect(pop).toBeVisible()
  await pop.getByLabel('Tracking').fill('SYNTHETIC-AMZ-TRACK')
  await pop.getByRole('button',{name:'暂存单号'}).click()
  await expect.poll(()=>writes.length).toBe(1)
  expect(writes[0].body).toMatchObject({tracking_number:'SYNTHETIC-AMZ-TRACK',confirm_shipped:false})
  await pop.getByRole('button',{name:'确认发货'}).click()
  await expect.poll(()=>writes.length).toBe(2)
  expect(writes[1].url).toMatch(/\/manual-ship$/)
  expect(writes[1].body).toMatchObject({tracking_number:'SYNTHETIC-AMZ-TRACK'})
  const viewer=await browser.newContext(); try {
    const p=await viewer.newPage();await loginThroughUi(p,syntheticUsers().unauthorized);await p.goto(url)
    await expect(p.getByText('E2E-AMZ-MANUAL',{exact:true}).first()).toBeVisible()
    await expect(p.getByRole('button',{name:'填写物流',exact:true})).toHaveCount(0)
    await expect(p.getByRole('button',{name:'确认发货',exact:true})).toHaveCount(0)
  } finally {await viewer.close()}
  console.log('AMAZON_CHROMIUM_PASS operator/viewer, rail, all-overseas, exact staged/confirm intercepted requests')
})
