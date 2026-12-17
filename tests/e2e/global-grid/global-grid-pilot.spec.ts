import { expect, test } from '@playwright/test'
import { loginThroughUi, syntheticUsers } from '../support/auth-helpers'
import { installBrowserGuards } from '../support/browser-guards'

const pages = [
  {label:'product',legacy:'/products/list',pilot:'/products/list?global_grid=1',
    row:'E2E-SKU-0001',oldSelector:'.product-data-table'},
  {label:'inventory',legacy:'/inventory/products?view=warehouse&global_grid=0',pilot:'/inventory/products?view=warehouse&global_grid=1',
    row:'E2E-BIN-007',oldSelector:'.table-wrap table'},
  {label:'procurement',legacy:'/purchase',pilot:'/purchase?global_grid=1',
    row:'PO-E2E-GG-0001',oldSelector:'.purchase-table-wrap table'},
]

test('R3 authenticated Chrome verifies three canary pages, legacy fallback, exact links, paging and frontend performance', async ({context,page}) => {
  await page.setViewportSize({width:1440,height:900})
  const browserGuard = await installBrowserGuards(context,page)
  await loginThroughUi(page,syntheticUsers().authorized)
  const perf:Record<string,{
    legacyVisibleMs:number;legacyIdleMs:number;globalVisibleMs:number;globalIdleMs:number;loadedGridAssets:number
  }> = {}
  for(const item of pages){
    const legacyStart=performance.now()
    await page.goto(item.legacy,{waitUntil:'domcontentloaded'})
    await expect(page.locator(item.oldSelector)).toBeVisible({timeout:15000})
    const legacyVisibleMs=Math.round(performance.now()-legacyStart)
    await page.waitForLoadState('networkidle')
    const legacyIdleMs=Math.round(performance.now()-legacyStart)
    await expect(page.locator('[data-testid="erp-global-grid-v1"]')).toHaveCount(0)

    const pilotStart=performance.now()
    await page.goto(item.pilot,{waitUntil:'domcontentloaded'})
    await expect(page.locator('[data-testid="erp-global-grid-v1"]')).toBeVisible({timeout:20000})
    await expect(page.getByRole('grid')).toBeVisible({timeout:15000})
    await expect(page.getByText(item.row,{exact:true}).first()).toBeVisible({timeout:15000})
    const globalVisibleMs=Math.round(performance.now()-pilotStart)
    await page.waitForLoadState('networkidle')
    const globalIdleMs=Math.round(performance.now()-pilotStart)
    // One local Chrome sample per page. Visible-time measures the actual
    // table + seeded row; idle-time includes late preference requests.
    // Neither is a production SLA nor a statistical speed comparison.
    const loadedGridAssets=await page.evaluate(() => performance.getEntriesByType('resource')
      .filter(r=>r.name.includes('OmsGrid-')||r.name.includes('GlobalGrid-')).length)
    perf[item.label]={legacyVisibleMs,legacyIdleMs,globalVisibleMs,globalIdleMs,loadedGridAssets}
    expect(loadedGridAssets).toBeGreaterThan(0)
    const grid=page.locator('[data-testid="erp-global-grid-v1"]')
    await expect(grid.getByRole('button',{name:'⚙ 列设置'})).toBeVisible()
    await grid.getByRole('button',{name:'⚙ 列设置'}).click()
    const v2=page.getByRole('dialog',{name:'分类字段设置'})
    if(await v2.isVisible()){
      await expect(v2.getByText('可选字段',{exact:true})).toBeVisible()
      await v2.getByRole('button',{name:'关闭',exact:true}).click()
    }else{
      await expect(grid.getByText('拖拽调整顺序')).toBeVisible()
      await grid.getByRole('button',{name:'关闭列设置'}).click()
    }
    expect(await grid.getByRole('option',{name:'全部'}).count()).toBe(0)
    if(item.label==='product'){
      await expect(page.locator('a[href="/products/1"]').first()).toBeVisible()
      // Product master displays material_full_name, falling back to SKU when absent.
      await expect(grid.locator('.ag-cell[col-id="name"]').first()).toHaveText('E2E-SKU-0001')
    }
    if(item.label==='inventory'){
      await expect(page.getByText('15',{exact:true}).first()).toBeVisible()
      await expect(page.locator('a[href^="/inventory/"]').first()).toBeVisible()
    }
    if(item.label==='procurement'){
      await expect(page.locator('a[href^="/purchase/orders/"]').first()).toBeVisible()
      await expect(page.locator('a[href^="/customers/orders/"]').first()).toBeVisible()
      await page.getByLabel('服务端每页条数').selectOption('20')
      await expect(page).toHaveURL(/per_page=20/)
      await expect(page.locator('[data-testid="erp-global-grid-v1"]')).toBeVisible()
    }
    console.log('GLOBAL_GRID_CHROME_PASS',item.label,JSON.stringify(perf[item.label]))
  }
  // Unauthorized users are never allowed to access sensitive business data.
  await context.clearCookies()
  await page.goto('/products/list?global_grid=1',{waitUntil:'domcontentloaded'})
  await expect(page).toHaveURL(/\/login/)
  await browserGuard.assertClean()
  console.log('GLOBAL_GRID_R3_PERF_EVIDENCE',JSON.stringify(perf))
})

test('Dev pilot has no effects on the normal procurement mobile card view',async ({page})=>{
  await page.setViewportSize({width:390,height:844})
  await loginThroughUi(page,syntheticUsers().authorized)
  await page.goto('/purchase?global_grid=1',{waitUntil:'domcontentloaded'})
  await expect(page.locator('.mobile-list .purchase-card')).toBeVisible({timeout:15000})
  await expect(page.locator('.mobile-list')).toContainText('PO-E2E-GG-0001')
  await expect(page.locator('.desktop-list')).toBeHidden()
  console.log('GLOBAL_GRID_MOBILE_FALLBACK_PASS')
})


test('R3 single built-in search replaces outer search and queries all server rows',async ({page})=>{
  await page.setViewportSize({width:1440,height:900})
  await loginThroughUi(page,syntheticUsers().authorized)
  for(const entry of pages){
    await page.goto(entry.pilot,{waitUntil:'domcontentloaded'})
    await expect(page.locator('[data-testid="erp-global-grid-v1"]')).toBeVisible()
    const search=page.getByRole('textbox',{name:'表格内搜索全部记录'})
    await expect(search).toBeVisible()
    await expect(search).toHaveCount(1)
    if(entry.label==='product'){
      await expect(page.locator('.product-search')).toHaveCount(0)
    }else if(entry.label==='inventory'){
      await expect(page.locator('.filters input[placeholder="搜索 SKU / 产品名称"]')).toHaveCount(0)
      await expect(page.locator('.filters select')).toHaveCount(2)
    }else{
      await expect(page.locator('.purchase-filters input')).toHaveCount(0)
      await expect(page.locator('.purchase-filters select')).toHaveCount(1)
    }
    await search.fill('NO-SUCH-ERP-SEARCH-98765')
    await search.press('Enter')
    await expect(page).toHaveURL(/search=NO-SUCH-ERP-SEARCH-98765/)
    await expect(page.getByText(entry.row,{exact:true})).toHaveCount(0)
    await page.getByRole('button',{name:'清空表格搜索'}).click()
    await expect(page).not.toHaveURL(/search=NO-SUCH-ERP-SEARCH-98765/)
    await expect(page.getByText(entry.row,{exact:true}).first()).toBeVisible({timeout:15000})
    await search.fill('E2E-SKU-0001')
    await search.press('Enter')
    await expect(page).toHaveURL(/search=E2E-SKU-0001/)
    await expect(page.getByText(entry.row,{exact:true}).first()).toBeVisible()
    // Subsequent pagination/filtering must preserve the server-side search.
    if(entry.label==='inventory'){
      await page.locator('.filters select').first().selectOption('us-la')
      await expect(page).toHaveURL(/search=E2E-SKU-0001/)
      await expect(page).toHaveURL(/warehouse=us-la/)
    }
    if(entry.label==='procurement'){
      await page.getByLabel('服务端每页条数').selectOption('20')
      await expect(page).toHaveURL(/search=E2E-SKU-0001/)
      await expect(page).toHaveURL(/per_page=20/)
    }
    console.log('GLOBAL_GRID_SERVER_SEARCH_PASS',entry.label)
  }
})


test('R4-L1 logistics shared Grid handles domestic, allocation and review without changing native operations',async ({page})=>{
  await page.setViewportSize({width:1440,height:900})
  await loginThroughUi(page,syntheticUsers().authorized)
  // China business review: V1 display plus native per-order workflow controls.
  await page.goto('/logistics/china?view=review',{waitUntil:'domcontentloaded'})
  const domestic=page.locator('[data-testid="erp-global-grid-v1"]')
  await expect(domestic).toBeVisible({timeout:20000})
  // PR712 replaced the duplicate page title with one shared compact toolbar.
  const titleActions=page.locator('.domestic-head-actions')
  const returnOriginal=titleActions.getByTestId('domestic-global-grid-toggle')
  await expect(returnOriginal).toHaveText('返回原表')
  await expect(titleActions.locator('button').last()).toHaveAttribute('data-testid','domestic-global-grid-toggle')
  await expect(page.locator('.domestic-grid-toggle')).toHaveCount(0)
  await expect(domestic.getByText('007-1110-c99992',{exact:true}).first()).toBeVisible()
  await expect(page.locator('.table-wrap.orders table')).toHaveCount(0)
  // Direct pinned-right review controls: no second native table or popup.
  await expect(domestic.getByRole('button',{name:'通过',exact:true})).toBeVisible()
  await expect(domestic.locator('.ag-cell[col-id="actions"]').first()).toHaveClass(/ag-cell-first-right-pinned/)
  await expect(domestic.getByRole('button',{name:'缺货',exact:true})).toBeVisible()
  const reviewAction=domestic.locator('.domestic-grid-cell-actions').first()
  const visibleButtons=reviewAction.locator('.domestic-grid-cell-main button')
  await expect(visibleButtons).toHaveCount(3)
  await expect(page.getByTestId('domestic-reject-popover')).toHaveCount(0)
  const compactHeight=await reviewAction.locator('xpath=ancestor::*[contains(@class,"ag-row")][1]').evaluate(
    node=>node.getBoundingClientRect().height)
  const top=await reviewAction.locator('.domestic-grid-cell-main').evaluate(root=>{
    const buttons=Array.from(root.querySelectorAll('button'))
    const boxes=buttons.map(node=>node.getBoundingClientRect())
    const cell=root.closest('.ag-cell')!.getBoundingClientRect()
    return {
      gaps:boxes.slice(1).map((rect,i)=>rect.left-boxes[i].right),
      color:getComputedStyle(buttons[0]).backgroundColor,
      lastButtonRight:boxes[2].right,
      cellRight:cell.right,
      cellWidth:cell.width,
    }
  })
  expect(top.gaps).toEqual([8,8])
  expect(top.color).toBe('rgb(0, 143, 124)')
  // Old width was 330px, with >150px of wasted space.
  expect(top.cellWidth).toBeLessThanOrEqual(190)
  expect(top.cellRight-top.lastButtonRight).toBeLessThan(35)
  await reviewAction.getByRole('button',{name:'驳回',exact:true}).click()
  const popover=page.getByTestId('domestic-reject-popover')
  await expect(popover).toBeVisible()
  await expect(popover.getByRole('textbox',{name:'驳回原因'})).toBeFocused()
  await expect(popover.getByRole('button',{name:'确认驳回'})).toBeDisabled()
  await expect(reviewAction.getByRole('button',{name:'驳回',exact:true})).toHaveAttribute('aria-expanded','true')
  await expect(popover).toHaveCSS('position','fixed')
  const expandedHeight=await reviewAction.locator('xpath=ancestor::*[contains(@class,"ag-row")][1]').evaluate(
    node=>node.getBoundingClientRect().height)
  expect(expandedHeight).toBe(compactHeight)
  // Check the overlay is at the top of the browser hit-test stack, not
  // clipped/covered by the following AG Grid row.
  const floatLayout=await popover.evaluate(el=>{
    const rect=el.getBoundingClientRect()
    const input=el.querySelector('input')!.getBoundingClientRect()
    const element=document.elementFromPoint(input.x+input.width/2,input.y+input.height/2)
    return {
      position:getComputedStyle(el).position,
      zIndex:Number(getComputedStyle(el).zIndex),
      width:rect.width,top:rect.top,bottom:rect.bottom,viewportHeight:window.innerHeight,
      inputOnTop:!!(element && el.contains(element)),
      inBody:el.parentElement===document.body,
    }
  })
  expect(floatLayout.inputOnTop).toBe(true)
  expect(floatLayout.inBody).toBe(true)
  expect(floatLayout.bottom).toBeLessThanOrEqual(floatLayout.viewportHeight)
  await popover.getByRole('textbox',{name:'驳回原因'}).fill('地址')
  await expect(popover.getByRole('button',{name:'确认驳回'})).toBeDisabled()
  await popover.getByRole('textbox',{name:'驳回原因'}).fill('客户地址需要再次核对')
  await expect(popover.getByRole('button',{name:'确认驳回'})).toBeEnabled()
  await popover.getByRole('button',{name:'取消'}).click()
  await expect(page.getByTestId('domestic-reject-popover')).toHaveCount(0)
  const restoredHeight=await reviewAction.locator('xpath=ancestor::*[contains(@class,"ag-row")][1]').evaluate(
    node=>node.getBoundingClientRect().height)
  expect(restoredHeight).toBe(compactHeight)
  // Reopen and close with Escape without calling the write endpoint.
  await reviewAction.getByRole('button',{name:'驳回',exact:true}).click()
  await expect(page.getByTestId('domestic-reject-popover')).toBeVisible()
  await page.keyboard.press('Escape')
  await expect(page.getByTestId('domestic-reject-popover')).toHaveCount(0)
  console.log('R4_V12_REJECT_POPOVER_COMPACT_PINNED_PASS',JSON.stringify({compactHeight,expandedHeight,restoredHeight,...top,...floatLayout}))
  await expect(domestic.locator('.global-cell-badge').first()).toHaveCSS('background-color','rgb(239, 246, 244)')
  await expect(domestic.locator('.global-cell-badge').first()).toHaveCSS('padding','2px 7px')
  await expect(page.locator('#domestic-reject-reason')).toHaveCount(0)
  await expect(page.locator('.table-wrap.orders table')).toHaveCount(0)
  await expect(domestic.getByTestId('grid-batch-footer')).toHaveCount(0)
  // A selected row activates exactly ONE existing footer, with Apply conditional.
  const selection=domestic.locator('.ag-selection-checkbox').first()
  await selection.click()
  const footer=domestic.getByTestId('grid-batch-footer')
  await expect(footer).toContainText('已选 1 条')
  await expect(footer.getByRole('button',{name:'应用'})).toHaveCount(0)
  await footer.getByRole('combobox',{name:'批量操作'}).selectOption('approve')
  await expect(footer.getByRole('button',{name:'应用'})).toBeVisible()
  await footer.getByRole('combobox',{name:'批量操作'}).selectOption('reject')
  await expect(footer.getByRole('textbox',{name:'批量驳回原因'})).toBeVisible()
  await expect(footer.getByRole('button',{name:'应用'})).toBeDisabled()
  await footer.getByRole('textbox',{name:'批量驳回原因'}).fill('收件信息需要复核')
  await expect(footer.getByRole('button',{name:'应用'})).toBeEnabled()
  await expect(domestic.locator('.oms-toolbar .oms-title small')).toHaveCount(0)
  console.log('R4_M1_M2_FOOTER_SELECTION_DIRECT_REVIEW_NO_MODAL_PASS')
  await returnOriginal.click()
  await expect(page).toHaveURL(/global_grid=0/)
  await expect(page.locator('[data-testid="erp-global-grid-v1"]')).toHaveCount(0)
  await expect(page.locator('.table-wrap.orders table')).toBeVisible()
  await expect(titleActions.getByTestId('domestic-global-grid-toggle')).toHaveText('切换新版表')
  // Legacy escape hatch remains active when the employee changes a view tab.
  await page.getByRole('button',{name:/待发货/}).first().click()
  await expect(page).toHaveURL(/global_grid=0/)
  await expect(page.locator('[data-testid="erp-global-grid-v1"]')).toHaveCount(0)
  await titleActions.getByTestId('domestic-global-grid-toggle').click()
  await expect(page).toHaveURL(/global_grid=1/)
  await expect(domestic).toBeVisible()
  console.log('R4_L1_DOMESTIC_GRID_DEFAULT_HEADER_TOGGLE_AND_NATIVE_ACTIONS_PASS')

  // Owner-approved wait-stock default: no opt-in, six business tabs, saved column menu,
  // explicit header fallback to the original table and back to the same global grid.
  await page.goto('/logistics/wait-stock',{waitUntil:'domcontentloaded'})
  const allocation=page.locator('[data-testid="erp-global-grid-v1"]')
  await expect(allocation).toBeVisible({timeout:20000})
  await expect(page.locator('.allocation-table')).toHaveCount(0)
  await expect(page.getByTestId('allocation-global-grid-toggle')).toHaveText('返回原版表格')
  await expect(allocation.getByText('007-1110-c99990',{exact:true}).first()).toBeVisible()
  const allocationColumnSettings=allocation.getByRole('button',{name:'⚙ 列设置'})
  await allocationColumnSettings.click()
  await expect(allocation.getByText('原始订单号',{exact:true}).first()).toBeVisible()
  await expect(allocation.getByText('金额',{exact:true}).first()).toBeVisible()
  await allocation.getByRole('button',{name:'关闭列设置'}).click()
  for(const label of ['仓库建议','库存待核实','人工处理','礼品待确认','已处理','全部']){
    await page.locator('.allocation-page .tabs button').filter({hasText:label}).first().click()
    await expect(allocation).toBeVisible()
    await expect(page.locator('.allocation-table')).toHaveCount(0)
  }
  await page.getByTestId('allocation-global-grid-toggle').click()
  await expect(page).toHaveURL(/global_grid=0/)
  await expect(page.locator('.allocation-table')).toBeVisible()
  await expect(page.getByTestId('allocation-global-grid-toggle')).toHaveText('切换新版表格')
  await page.getByTestId('allocation-global-grid-toggle').click()
  await expect(page).toHaveURL(/global_grid=1/)
  await expect(allocation).toBeVisible()
  await allocation.getByRole('textbox',{name:'表格内搜索全部记录'}).fill('IMPOSSIBLE-ORDER-327')
  await allocation.getByRole('textbox',{name:'表格内搜索全部记录'}).press('Enter')
  await expect(page).toHaveURL(/search=IMPOSSIBLE-ORDER-327/)
  await expect(allocation.getByText('007-1110-c99990')).toHaveCount(0)
  await page.getByTestId('allocation-global-grid-toggle').click()
  await expect(page.locator('.allocation-table')).toBeVisible()
  console.log('R4_L1_ALLOCATION_SERVER_SEARCH_FALLBACK_PASS')

  await page.goto('/logistics/review?global_grid=1',{waitUntil:'domcontentloaded'})
  const review=page.locator('[data-testid="erp-global-grid-v1"]')
  await expect(review).toBeVisible({timeout:20000})
  await expect(review.getByText('007-1110-c99992',{exact:true}).first()).toBeVisible()
  await expect(page.locator('.mvp-table-wrap table')).toHaveCount(0)
  // The E2E authorized user is super_admin, which is deliberately read-only
  // under LogisticsExecutionAccess. Never reveal edit forms to that role.
  await expect(review.getByRole('button',{name:'填写复核'})).toHaveCount(0)
  await expect(page.locator('.mvp-table-wrap table')).toHaveCount(0)
  await page.getByTestId('review-global-grid-toggle').click()
  await expect(page.locator('[data-testid="erp-global-grid-v1"]')).toHaveCount(0)
  await expect(page.locator('.mvp-table-wrap table')).toBeVisible()
  await expect(page.locator('.mvp-table-wrap')).toContainText('E2E Synthetic Review')
  await expect(page.getByRole('button',{name:'确认复核'})).toHaveCount(0)
  console.log('R4_L1_REVIEW_READONLY_PERMISSION_FALLBACK_PASS')
})

test('R4-M3 CSRF test: SPA login token versus refreshed session cookie, no real orders',async ({page})=>{
  await loginThroughUi(page,syntheticUsers().authorized)
  const diag=await page.evaluate(async()=>{
    const meta=document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content??''
    const encoded=document.cookie.split('; ').find(v=>v.startsWith('XSRF-TOKEN='))?.slice('XSRF-TOKEN='.length)
    const cookie=encoded?decodeURIComponent(encoded):''
    const emptyOperation=async (header:Record<string,string>)=>{
      const response=await fetch('/orders/archive/batch',{
        method:'POST',credentials:'same-origin',cache:'no-store',
        headers:{Accept:'application/json','Content-Type':'application/json',...header},
        body:JSON.stringify({order_ids:[987654321]}),
      })
      return response.status
    }
    return {
      metaPresent:!!meta,cookiePresent:!!cookie,tokenEqual:meta===cookie,
      metaStatus:meta?await emptyOperation({'X-CSRF-TOKEN':meta}):null,
      cookieStatus:cookie?await emptyOperation({'X-XSRF-TOKEN':cookie}):null,
    }
  })
  console.log('R4_M3_CSRF_DIAG',JSON.stringify(diag))
  expect(diag.cookiePresent).toBe(true)
  expect(diag.cookieStatus).toBe(200)
})

test('R4-M3 batch archive survives stale Inertia meta token using the current session cookie',async ({page})=>{
  await loginThroughUi(page,syntheticUsers().authorized)
  await page.goto('/logistics/china?view=review',{waitUntil:'domcontentloaded'})
  const grid=page.locator('[data-testid="erp-global-grid-v1"]')
  await expect(grid).toBeVisible({timeout:18000})
  await expect(grid.getByText('007-1110-c99992',{exact:true}).first()).toBeVisible()
  await page.locator('meta[name="csrf-token"]').evaluate(el=>el.setAttribute('content','OUTDATED-HEAD-TOKEN'))
  await grid.locator('.ag-selection-checkbox').first().click()
  const footer=grid.getByTestId('grid-batch-footer')
  await footer.getByRole('combobox',{name:'批量操作'}).selectOption('archive')
  page.once('dialog', async dialog=>{expect(dialog.message()).toContain('归档');await dialog.accept()})
  await footer.getByRole('button',{name:'应用'}).click()
  await expect(page.getByText('批量操作：成功 1 条，失败 0 条')).toBeVisible({timeout:15000})
  console.log('R4_M3_STALE_META_COOKIE_ARCHIVE_SYNTHETIC_PASS')
})


test('R4 stockout second separately approved release: fixed-right single action and fallback',async({page})=>{
  await page.setViewportSize({width:1440,height:900})
  await loginThroughUi(page,syntheticUsers().authorized)
  await page.goto('/logistics/china?view=stockout',{waitUntil:'domcontentloaded'})
  const grid=page.locator('[data-testid="erp-global-grid-v1"]')
  await expect(grid).toBeVisible({timeout:15000})
  await expect(grid.getByText('007-1110-c99991',{exact:true})).toBeVisible()
  await expect(page.locator('.table-wrap.orders table')).toHaveCount(0)
  const cell=grid.locator('.domestic-grid-cell-actions').first()
  const availableActions=cell.locator('.domestic-grid-cell-main button')
  await expect(availableActions).toHaveCount(1)
  await expect(cell.getByRole('button',{name:'已到货-可发货',exact:true})).toBeVisible()
  await expect(cell.getByRole('button',{name:'通过',exact:true})).toHaveCount(0)
  await expect(cell.getByRole('button',{name:'缺货',exact:true})).toHaveCount(0)
  await expect(cell.getByRole('button',{name:'驳回',exact:true})).toHaveCount(0)
  const layout=await cell.evaluate(node=>{
    const col=node.closest('.ag-cell')!.getBoundingClientRect()
    const button=node.querySelector('button')!.getBoundingClientRect()
    return {width:col.width,spaceAfter:col.right-button.right,
      pinned:node.closest('.ag-cell')?.classList.contains('ag-cell-first-right-pinned')}
  })
  expect(layout.width).toBeLessThanOrEqual(148)
  expect(layout.spaceAfter).toBeLessThan(35)
  expect(layout.pinned).toBe(true)
  await expect(grid.getByTestId('grid-batch-footer')).toHaveCount(0)
  await grid.locator('.ag-selection-checkbox').first().click()
  const footer=grid.getByTestId('grid-batch-footer')
  await expect(footer).toContainText('已选 1 条')
  const options=await footer.getByRole('combobox',{name:'批量操作'}).locator('option').allTextContents()
  expect(options).toEqual(['批量操作','批量已到货-可发货'])
  await footer.getByRole('combobox',{name:'批量操作'}).selectOption('restock')
  await expect(footer.getByRole('button',{name:'应用'})).toBeVisible()
  // No real writes in the visual browser gate; backend-specific authorized
  // single- and batch-restock acceptance is covered in PHP feature tests.
  const toggle=page.getByTestId('domestic-global-grid-toggle')
  await toggle.click()
  await expect(page).toHaveURL(/global_grid=0/)
  await expect(page.locator('.table-wrap.orders table')).toBeVisible()
  await expect(page.locator('[data-testid="erp-global-grid-v1"]')).toHaveCount(0)
  await page.getByRole('button',{name:/待审核/}).first().click()
  await expect(page).toHaveURL(/view=review/)
  await expect(page.locator('[data-testid="erp-global-grid-v1"]')).toBeVisible()
  await page.getByRole('button',{name:/缺货单/}).first().click()
  await expect(page).toHaveURL(/view=stockout/)
  await expect(page.locator('[data-testid="erp-global-grid-v1"]')).toBeVisible()
  console.log('R4_DOMESTIC_STOCKOUT_SINGLE_ACTION_RELEASE_PASS',JSON.stringify(layout))
})


test('R4 preference persistence: no default flash, no repeat GET and separate view configurations',async({page})=>{
  await page.setViewportSize({width:1450,height:900})
  await loginThroughUi(page,syntheticUsers().authorized)
  await page.goto('/logistics/china?view=review',{waitUntil:'domcontentloaded'})
  const review=page.locator('[data-testid="erp-global-grid-v1"]')
  await expect(review.locator('.oms-ag-grid')).toHaveCSS('visibility','visible',{timeout:18000})
  // Save one preference through the real column-settings UI so the test can
  // discover the actual account-scoped cache key after Inertia has hydrated.
  await review.getByRole('button',{name:'⚙ 列设置'}).click()
  await review.getByRole('button',{name:'恢复默认'}).click()
  await review.getByRole('button',{name:'关闭列设置'}).click()
  const keys=await page.evaluate(()=>Object.keys(window.localStorage).filter(key=>
    key.startsWith('oms-grid-pref:user:') && key.endsWith(':grid.logistics.domestic.review.global.v1')))
  expect(keys).toHaveLength(1)
  const reviewKey=keys[0]
  const actorId=Number(reviewKey.split(':')[2])
  expect(actorId).toBeGreaterThan(0)
  const stockKey='oms-grid-pref:user:'+actorId+':grid.logistics.domestic.stockout.global.v1'
  const cached=await page.evaluate(key=>window.localStorage.getItem(key),reviewKey)
  expect(cached).toBeTruthy()
  // A fresh browser must not mistake the shared legacy preference for the
  // stockout page's OWN column preferences.
  await page.evaluate(key=>window.localStorage.removeItem(key),stockKey)
  const saved={
    version:1,
    columns:[
      {colId:'order',hide:false,width:265},
      {colId:'quantity',hide:false,width:110},
      {colId:'sku',hide:false,width:180},
      {colId:'actions',hide:false,width:140},
    ],
    pinnedLeft:1,pinnedRight:1,density:'compact',pageSize:50,
  }
  let unlock!:()=>void
  const hold=new Promise<void>(resolve=>{unlock=resolve})
  let getCount=0
  let putCount=0
  await page.route('**/ui/preferences/grid.logistics.domestic.stockout.global.v1',async(route)=>{
    if(route.request().method()==='GET'){
      getCount++
      await hold
      await route.fulfill({status:200,contentType:'application/json',
        body:JSON.stringify({namespace:'grid.logistics.domestic.stockout.global.v1',value:saved})})
    }else{
      putCount++
      await route.continue()
    }
  })
  await page.goto('/logistics/china?view=stockout',{waitUntil:'domcontentloaded'})
  const stock=page.locator('[data-testid="erp-global-grid-v1"]')
  await expect(stock.locator('.oms-grid-layout-loading')).toBeVisible()
  await expect(stock.locator('.oms-ag-grid')).toHaveCSS('visibility','hidden')
  unlock()
  await expect(stock.locator('.oms-ag-grid')).toHaveCSS('visibility','visible',{timeout:15000})
  await expect(stock.locator('.oms-grid-layout-loading')).toHaveCount(0)
  await expect(stock.getByText('007-1110-c99991',{exact:true})).toBeVisible()
  const before=await stock.locator('.ag-header-cell[col-id]').evaluateAll(nodes=>
    nodes.map(node=>node.getAttribute('col-id')).filter(Boolean))
  expect(before).toContain('quantity')
  expect(before).toContain('sku')
  const stockLayout=await stock.locator('.ag-cell[col-id=actions]').first().evaluate(el=>
    ({width:el.getBoundingClientRect().width,pinned:el.classList.contains('ag-cell-first-right-pinned')}))
  expect(stockLayout.width).toBeLessThanOrEqual(148)
  // The old test expected the action to remain pinned even when a saved
  // layout put it in the middle. G removes this forced lock intentionally.
  expect(stockLayout.pinned).toBe(false)
  expect(getCount).toBe(1)
  expect(putCount).toBe(0)
  // The first load just seeded the scoped local cache. Repeat reloads must
  // show that same state WITHOUT a second account GET or visual re-layout.
  const newCache=await page.evaluate(key=>window.localStorage.getItem(key),stockKey)
  expect(newCache).toBeTruthy()
  await page.reload({waitUntil:'domcontentloaded'})
  await expect(page.locator('.oms-ag-grid')).toHaveCSS('visibility','visible',{timeout:15000})
  await expect(page.locator('.oms-grid-layout-loading')).toHaveCount(0)
  const after=await page.locator('.ag-header-cell[col-id]').evaluateAll(nodes=>
    nodes.map(node=>node.getAttribute('col-id')).filter(Boolean))
  expect(after).toEqual(before)
  expect(getCount).toBe(1)
  expect(putCount).toBe(0)
  await page.reload({waitUntil:'domcontentloaded'})
  await expect(page.locator('.oms-ag-grid')).toHaveCSS('visibility','visible',{timeout:15000})
  expect(getCount).toBe(1)
  expect(putCount).toBe(0)
  // Switching back preserves the review cache and does not replace it with
  // the stockout column order. Neither view's reset can overwrite the other.
  await page.goto('/logistics/china?view=review',{waitUntil:'domcontentloaded'})
  await expect(page.locator('.oms-ag-grid')).toHaveCSS('visibility','visible',{timeout:15000})
  const reviewAfter=await page.evaluate(key=>window.localStorage.getItem(key),reviewKey)
  expect(reviewAfter).toBe(cached)
  expect(getCount).toBe(1)
  expect(putCount).toBe(0)
  // An explicit user edit, unlike hydration, must be saved immediately to
  // account-scoped local cache and then persisted to the server.
  await page.goto('/logistics/china?view=stockout',{waitUntil:'domcontentloaded'})
  await expect(page.locator('.oms-ag-grid')).toHaveCSS('visibility','visible',{timeout:15000})
  await page.getByRole('button',{name:'⚙ 列设置'}).click()
  const skuSetting=page.locator('.oms-column-row').filter({hasText:'SKU'}).first()
  await expect(skuSetting).toBeVisible()
  await skuSetting.locator('input[type="checkbox"]').uncheck()
  const updated=await page.evaluate(key=>JSON.parse(localStorage.getItem(key)??'null'),stockKey)
  expect(updated.columns.find((column:{colId:string})=>column.colId==='sku')?.hide).toBe(true)
  await expect.poll(()=>putCount,{timeout:5000}).toBe(1)
  await page.reload({waitUntil:'domcontentloaded'})
  await expect(page.locator('.oms-ag-grid')).toHaveCSS('visibility','visible',{timeout:15000})
  await expect(page.locator('.ag-header-cell[col-id="sku"]')).toHaveCount(0)
  expect(getCount).toBe(1)
  expect(putCount).toBe(1)
  await page.goto('/logistics/china?view=review',{waitUntil:'domcontentloaded'})
  await expect(page.locator('.oms-ag-grid')).toHaveCSS('visibility','visible',{timeout:15000})
  expect(await page.evaluate(key=>localStorage.getItem(key),reviewKey)).toBe(cached)
  console.log('DOMESTIC_GRID_PREF_STABLE_FIRST_PAINT_AND_VIEW_ISOLATION_PASS',
    JSON.stringify({getCount,putCount,stockColumnWidth:stockLayout.width,actorId}))
})

test('R4 compact short-list auto-height: no empty canvas, footer follows last row',async({page})=>{
  await page.setViewportSize({width:1440,height:900})
  await loginThroughUi(page,syntheticUsers().authorized)
  await page.goto('/logistics/china?view=stockout',{waitUntil:'domcontentloaded'})
  const grid=page.locator('[data-testid="erp-global-grid-v1"]')
  await expect(grid.getByText('007-1110-c99991',{exact:true})).toBeVisible({timeout:15000})
  await expect(grid.locator('.oms-ag-grid')).toHaveCSS('visibility','visible')
  await expect(grid.locator('.oms-grid')).toHaveClass(/is-auto-height/)
  const measured=await grid.evaluate(root=>{
    const card=root.querySelector('.oms-grid')!.getBoundingClientRect()
    const ag=root.querySelector('.oms-ag-grid')!.getBoundingClientRect()
    const last=[...root.querySelectorAll('.ag-row')].at(-1)?.getBoundingClientRect()
    const footer=root.querySelector('.oms-server-pagination')!.getBoundingClientRect()
    return {cardHeight:card.height,agHeight:ag.height,
      lastRowBottom:last?.bottom,footerTop:footer.top,footerBottom:footer.bottom,
      cardBottom:card.bottom,remaining:last?footer.top-last.bottom:-1}
  })
  expect(measured.cardHeight).toBeLessThan(300)
  expect(measured.cardHeight).toBeGreaterThan(130)
  expect(measured.remaining).toBeGreaterThanOrEqual(-2)
  expect(measured.remaining).toBeLessThan(35)
  expect(measured.cardBottom-measured.footerBottom).toBeLessThan(4)
  // The existing layout expand button still takes the whole viewport.
  await grid.getByRole('button',{name:'最大化列表'}).click()
  await expect(grid.locator('.oms-grid')).toHaveClass(/is-maximized/)
  await expect(grid.locator('.oms-grid')).not.toHaveClass(/is-auto-height/)
  const expanded=await grid.locator('.oms-grid').evaluate(node=>node.getBoundingClientRect().height)
  expect(expanded).toBeGreaterThan(700)
  await grid.getByRole('button',{name:'退出最大化'}).click()
  await expect(grid.locator('.oms-grid')).toHaveClass(/is-auto-height/)
  // Reload preserves the compact layout, including when personal preferences
  // were restored from the account-scoped cache.
  await page.reload({waitUntil:'domcontentloaded'})
  await expect(page.locator('.oms-ag-grid')).toHaveCSS('visibility','visible')
  const reloaded=await page.locator('.oms-grid').evaluate(node=>node.getBoundingClientRect().height)
  expect(reloaded).toBeLessThan(300)
  // Empty searches remain compact AND retain the native "暂无数据" overlay.
  await page.goto('/logistics/china?view=stockout&search=E2E-NONEXISTENT-SEARCH',{waitUntil:'domcontentloaded'})
  const empty=page.locator('[data-testid="erp-global-grid-v1"]')
  await expect(empty.locator('.oms-ag-grid')).toHaveCSS('visibility','visible',{timeout:15000})
  await expect(empty.locator('.oms-grid')).toHaveClass(/is-empty-short-list/)
  const emptyHeight=await empty.locator('.oms-grid').evaluate(node=>node.getBoundingClientRect().height)
  expect(emptyHeight).toBeLessThan(260)
  await expect(empty.getByText('暂无数据')).toBeVisible()
  console.log('GLOBAL_GRID_SHORT_LIST_FOOTER_TIGHT_PASS',JSON.stringify({...measured,expanded,reloaded,emptyHeight}))
})

test('R4-3 domestic pending: direct right actions, floating carrier/tracking panel and original file controls',async({page})=>{
  await page.setViewportSize({width:1440,height:900})
  await loginThroughUi(page,syntheticUsers().logisticsOperator)
  await page.goto('/logistics/china?view=pending',{waitUntil:'domcontentloaded'})
  const grid=page.locator('[data-testid="erp-global-grid-v1"]')
  await expect(grid).toBeVisible({timeout:16000})
  await expect(grid.locator('.oms-ag-grid')).toHaveCSS('visibility','visible',{timeout:16000})
  await expect(grid.getByText('007-1111-c99990',{exact:true})).toBeVisible()
  await expect(page.locator('.table-wrap.orders table')).toHaveCount(0)
  const cell=grid.locator('.domestic-pending-actions').first()
  await expect(cell.getByRole('button',{name:'填写物流'})).toBeVisible()
  await expect(cell.getByRole('button',{name:'确认发货'})).toBeDisabled()
  // Logistics operator has shipping permission but NOT domestic review
  // permission. Super_admin has the inverse elevated read-only policy.
  await expect(cell.getByRole('button',{name:'重新审核'})).toHaveCount(0)
  const layout=await cell.evaluate(el=>{
    const c=el.closest('.ag-cell')!.getBoundingClientRect()
    const last=el.querySelector('button:last-of-type')!.getBoundingClientRect()
    return {width:c.width,spaceAfter:c.right-last.right,
      pinned:el.closest('.ag-cell')?.classList.contains('ag-cell-first-right-pinned')}
  })
  expect(layout.width).toBeLessThanOrEqual(175)
  expect(layout.spaceAfter).toBeLessThan(35)
  expect(layout.pinned).toBe(true)
  await cell.getByRole('button',{name:'填写物流'}).click()
  const pop=page.getByTestId('domestic-pending-popover')
  await expect(pop).toBeVisible()
  await expect(pop.getByRole('combobox',{name:'物流商'})).toBeFocused()
  await expect(pop.getByRole('combobox',{name:'服务类型'})).toBeDisabled()
  await expect(pop.getByRole('button',{name:'确认物流商及服务'})).toBeDisabled()
  await expect(pop.getByRole('button',{name:'暂存单号'})).toBeDisabled()
  await expect(pop.getByRole('button',{name:'确认发货'})).toBeDisabled()
  await expect(pop).toContainText('暂存不会发货')
  const overlay=await pop.evaluate(el=>{
    const r=el.getBoundingClientRect()
    const input=el.querySelector('input')!.getBoundingClientRect()
    return {
      position:getComputedStyle(el).position,zIndex:Number(getComputedStyle(el).zIndex),
      inBody:el.parentElement===document.body,
      inputOnTop:el.contains(document.elementFromPoint(input.x+input.width/2,input.y+input.height/2)),
      top:r.top,bottom:r.bottom,viewport:window.innerHeight,
    }
  })
  expect(overlay.position).toBe('fixed')
  expect(overlay.zIndex).toBeGreaterThan(12000)
  expect(overlay.inBody).toBe(true)
  expect(overlay.inputOnTop).toBe(true)
  expect(overlay.bottom).toBeLessThanOrEqual(overlay.viewport)
  await pop.getByRole('textbox',{name:'Tracking'}).fill('E2E-NO-SHIP-0001')
  await expect(pop.getByRole('button',{name:'暂存单号'})).toBeEnabled()
  await expect(pop.getByRole('button',{name:'确认发货'})).toBeDisabled()
  await page.keyboard.press('Escape')
  await expect(page.getByTestId('domestic-pending-popover')).toHaveCount(0)
  await expect(grid.locator('.oms-grid')).toHaveClass(/is-auto-height/)
  // EU barcode-69 read control is also preserved inside the Grid; it does
  // not require opening the original table or authorizing a shipment write.
  await page.route('**/logistics/china/orders/*/barcode-69',route=>
    route.fulfill({status:200,contentType:'application/json',
      body:JSON.stringify({items:[{sku:'E2E-SKU-0001',quantity:1,barcode_69:'6901234567890'}]})}))
  const sku=grid.locator('.domestic-pending-sku').first()
  await expect(sku.getByRole('button',{name:'69条码'})).toBeVisible()
  await sku.getByRole('button',{name:'69条码'}).click()
  const barcode=page.getByTestId('domestic-pending-barcode')
  await expect(barcode).toBeVisible()
  await expect(barcode).toContainText('6901234567890')
  await barcode.getByRole('button',{name:'关闭'}).click()
  await expect(page.getByTestId('domestic-pending-barcode')).toHaveCount(0)
  // Original shipping file operations stay ABOVE the Grid, no second table.
  await expect(page.locator('a[href="/logistics/china/pending-batch/export"]')).toBeVisible()
  await expect(page.getByRole('button',{name:'⏫上传物流单号'})).toBeVisible()
  await expect(page.locator('input[aria-label="上传物流单号表"]')).toHaveCount(1)
  await expect(page.getByRole('button',{name:'返回原表'})).toBeVisible()
  await page.getByRole('button',{name:'返回原表'}).click()
  await expect(page).toHaveURL(/global_grid=0/)
  await expect(page.locator('.table-wrap.orders table')).toBeVisible()
  await expect(page.locator('[data-testid="erp-global-grid-v1"]')).toHaveCount(0)
  console.log('R4_PENDING_DIRECT_ACTIONS_FLOATING_SHIP_GATES_AND_LEGACY_PASS',JSON.stringify({layout,overlay}))
})

test('R4-3 synthetic pending explicit carrier then tracking then ship; never silently ships draft',async({page})=>{
  await page.setViewportSize({width:1440,height:900})
  await loginThroughUi(page,syntheticUsers().logisticsOperator)
  await page.goto('/logistics/china?view=pending',{waitUntil:'domcontentloaded'})
  const grid=page.locator('[data-testid="erp-global-grid-v1"]')
  await expect(grid.getByText('007-1111-c99990',{exact:true})).toBeVisible({timeout:15000})
  const actions=grid.locator('.domestic-pending-actions').first()
  await actions.getByRole('button',{name:'填写物流'}).click()
  let pop=page.getByTestId('domestic-pending-popover')
  await pop.getByRole('combobox',{name:'物流商'}).selectOption('4PX')
  await pop.getByRole('combobox',{name:'服务类型'}).selectOption('SD经济挂号-带电')
  await expect(pop.getByRole('button',{name:'确认物流商及服务'})).toBeEnabled()
  const carrierWrite=page.waitForResponse(resp=>resp.url().includes('/carrier-service') &&
    resp.request().method()==='POST',{timeout:12000})
  await pop.getByRole('button',{name:'确认物流商及服务'}).click()
  expect((await carrierWrite).status()).toBeLessThan(400)
  await expect(grid.getByText('007-1111-c99990',{exact:true})).toBeVisible()
  await expect(actions.getByRole('button',{name:'确认发货'})).toBeDisabled()
  // A successful carrier save did NOT ship the pending order.
  await page.reload({waitUntil:'domcontentloaded'})
  await expect(grid.getByText('007-1111-c99990',{exact:true})).toBeVisible()
  await grid.locator('.domestic-pending-actions').first().getByRole('button',{name:'填写物流'}).click()
  pop=page.getByTestId('domestic-pending-popover')
  await pop.getByRole('textbox',{name:'Tracking'}).fill('E2E-PENDING-4PX-TRACKING-9001')
  await expect(pop.getByRole('button',{name:'确认发货'})).toBeDisabled()
  const draftWrite=page.waitForResponse(resp=>resp.url().includes('/tracking-draft') &&
    resp.request().method()==='POST',{timeout:12000})
  await pop.getByRole('button',{name:'暂存单号'}).click()
  expect((await draftWrite).status()).toBeLessThan(400)
  // Saving Tracking does not change shipment state or create Woo push.
  await page.reload({waitUntil:'domcontentloaded'})
  await expect(grid.getByText('007-1111-c99990',{exact:true})).toBeVisible()
  const confirm=grid.locator('.domestic-pending-actions').first().getByRole('button',{name:'确认发货'})
  await expect(confirm).toBeEnabled()
  const shipWrite=page.waitForResponse(resp=>resp.url().includes('/quick-ship') &&
    resp.request().method()==='POST',{timeout:12000})
  await confirm.click()
  expect((await shipWrite).status()).toBeLessThan(400)
  await expect(grid.getByText('007-1111-c99990',{exact:true})).toHaveCount(0,{timeout:15000})
  console.log('R4_PENDING_SYNTHETIC_CARRIER_DRAFT_SHIP_THREE_DISTINCT_WRITES_PASS')
})


test('R4-3F country route is prefilled and inline override saves without shipping',async({page})=>{
  await page.setViewportSize({width:1440,height:900})
  await loginThroughUi(page,syntheticUsers().logisticsOperator)
  await page.goto('/logistics/china?view=pending',{waitUntil:'domcontentloaded'})
  const grid=page.locator('[data-testid="erp-global-grid-v1"]')
  await expect(grid).toBeVisible({timeout:16000})
  await expect(grid.getByText('007-1111-c99989',{exact:true})).toBeVisible()
  // Account-scoped column layouts can hide the carrier/service columns after
  // earlier Grid preference tests. Make this test deterministic by resetting
  // only its disposable synthetic account, never a real user's preferences.
  await grid.getByRole('button',{name:/列设置/}).click()
  await grid.getByRole('button',{name:'恢复默认'}).click()
  await grid.getByRole('button',{name:'完成'}).click()
  // AG Grid virtualizes center columns horizontally and keeps pinned order
  // IDs in another row DOM tree. Read the Mexico row index from the pinned
  // column, then locate its own inline dropdown after revealing the column.
  const rowIndex=await grid.getByText('007-1111-c99989',{exact:true})
    .locator('xpath=ancestor::div[contains(@class,"ag-row")][1]').getAttribute('row-index')
  expect(rowIndex).not.toBeNull()
  // Pinned column placement is user-configurable; do not assume route
  // cells live in AG Grid's center-cols DOM instead of a pinned container.
  const selectFor=(aria:string)=>grid.locator(
    '.ag-row[row-index="'+rowIndex+'"] select[aria-label="'+aria+'"]').first()
  const carrier=selectFor('物流商')
  const service=selectFor('服务渠道')
  const horizontal=grid.locator('.ag-body-horizontal-scroll-viewport')
  const max=await horizontal.evaluate(el=>el.scrollWidth-el.clientWidth)
  let found=false
  for(let offset=0;offset<=max+300;offset+=300){
    await horizontal.evaluate((el,left)=>{
      el.scrollLeft=left
      el.dispatchEvent(new Event('scroll',{bubbles:true}))
    },Math.min(offset,max))
    await page.waitForTimeout(70)
    if(await carrier.count()){found=true;break}
  }
  if(!found) console.log('R4_3F_COLUMN_DIAGNOSTIC',JSON.stringify({
    rowIndex,max,
    columns:await grid.locator('.ag-header-cell').allTextContents(),
    carrierCells:await grid.locator('.ag-cell[col-id="carrier"]').count(),
    routeSelects:await grid.locator('.domestic-pending-route-select').count(),
  }))
  expect(found,'Carrier column must be renderable in current AG Grid preferences').toBe(true)
  await expect(carrier).toHaveValue('Weship')
  await expect(service).toHaveValue('Standard')
  const response=page.waitForResponse(r=>r.url().includes('/carrier-service')&&r.request().method()==='POST')
  await carrier.selectOption('4PX')
  expect((await response).status()).toBeLessThan(400)
  // Verify persisted values from original native table after a fresh request:
  // this is independent of AG Grid's virtualized horizontal column viewport.
  await page.goto('/logistics/china?view=pending&global_grid=0',{waitUntil:'domcontentloaded'})
  const persisted=page.locator('.table-wrap.orders tbody tr').filter({hasText:'007-1111-c99989'}).first()
  await expect(persisted).toBeVisible()
  // PR716 renders Chinese-only labels; validate persisted machine values
  // without requiring the forbidden English 4PX name in visible text.
  await expect(persisted.getByRole('combobox',{name:/选择物流商/})).toHaveValue('4PX')
  await expect(persisted.getByRole('combobox',{name:/选择服务类型/})).toHaveValue('SD经济挂号-带电')
  // The order still exists in pending; changing its carrier never shipped it.
  await expect(page.locator('[data-testid="erp-global-grid-v1"]')).toHaveCount(0)
  console.log('R4_3F_DEFAULT_WESHIP_INLINE_MANUAL_OVERRIDE_PENDING_PASS')
})

test('R4-4 今日订单 Global Grid retains exact three exports, barcode, one footer and native rollback',async({page})=>{
  await page.setViewportSize({width:1440,height:900})
  await loginThroughUi(page,syntheticUsers().logisticsOperator)
  await page.goto('/logistics/china?view=today',{waitUntil:'domcontentloaded'})
  const grid=page.locator('[data-testid="erp-global-grid-v1"]')
  await expect(grid).toBeVisible({timeout:16000})
  await expect(grid.locator('.oms-ag-grid')).toHaveCSS('visibility','visible',{timeout:16000})
  await expect(grid.getByText('007-1111-c99990',{exact:true})).toBeVisible()
  await expect(page.locator('.domestic-compact-workspace')).toBeVisible()
  await expect(page.locator('.compact-workspace-help')).toContainText('单个异常订单')
  const shortcuts=page.locator('[aria-label="今日订单操作"] .today-shortcut')
  await expect(shortcuts).toHaveCount(3)
  await expect(shortcuts.nth(0)).toHaveText('⬇️这批订单')
  await expect(shortcuts.nth(1)).toHaveText('⏬今日速达')
  await expect(shortcuts.nth(2)).toHaveText('⏬今日纬狮')
  await expect(page.getByTestId('download-today-orders')).toHaveAttribute('href','/logistics/china/today/export')
  await expect(page.getByTestId('download-today-4px')).toHaveAttribute('href','/logistics/china/export/4px')
  await expect(page.getByTestId('download-today-weship')).toHaveAttribute('href','/logistics/china/export/weship')
  await expect(page.locator('.table-wrap.orders table')).toHaveCount(0)
  await expect(page.getByTestId('domestic-native-batch-toggle')).toHaveCount(0)
  await page.route('**/logistics/china/orders/*/barcode-69',route=>
    route.fulfill({status:200,contentType:'application/json',
      body:JSON.stringify({items:[{sku:'E2E-SKU-0001',quantity:1,barcode_69:'6901234567890'}]})}))
  const barcode=grid.locator('.domestic-pending-sku').first()
  await expect(barcode.getByRole('button',{name:'69条码'})).toBeVisible()
  await barcode.getByRole('button',{name:'69条码'}).click()
  await expect(page.getByTestId('domestic-pending-barcode')).toContainText('6901234567890')
  await page.getByTestId('domestic-pending-barcode').getByRole('button',{name:'关闭'}).click()
  const action=grid.locator('.domestic-grid-cell-actions').first()
  await expect(action).toBeVisible()
  await expect(action.getByText('—')).toBeVisible()
  // AG Grid can render checkboxes either in row-selection wrapper or its
  // accessible input, depending on the restored per-view column layout.
  const selectBox=grid.locator('.ag-row .ag-selection-checkbox').first()
  const accessibleBox=grid.locator('.ag-row [role="checkbox"]').first()
  if(!(await selectBox.count()) && !(await accessibleBox.count())){
    await grid.getByRole('button',{name:/列设置/}).click()
    await grid.getByRole('button',{name:'恢复默认'}).click()
    await grid.getByRole('button',{name:'完成'}).click()
  }
  if(await selectBox.count()) await selectBox.click()
  else if(await accessibleBox.count()) await accessibleBox.click()
  else {
    // AG Grid keyboard selection is a documented supported alternate input
    // and OmsGrid's onSelectionChanged accepts the spaceKey source. Keep the
    // real checkbox interaction covered by the R4-5A and wait-stock tests.
    const orderCell=grid.locator('.ag-cell[col-id="order"]').first()
    await expect(orderCell).toBeVisible({timeout:6000})
    await orderCell.press('Space')
    console.log('R4_4_KEYBOARD_SELECTION_FALLBACK_EXECUTED')
  }
  await expect(grid.getByTestId('grid-batch-footer')).toBeVisible()
  await expect(grid.getByTestId('grid-batch-footer').getByRole('combobox',{name:'批量操作'})).toBeVisible()
  await page.getByRole('button',{name:'返回原表'}).click()
  await expect(page).toHaveURL(/view=today/)
  await expect(page).toHaveURL(/global_grid=0/)
  await expect(page.locator('.table-wrap.orders table')).toBeVisible()
  await expect(page.locator('[data-testid="erp-global-grid-v1"]')).toHaveCount(0)
  await expect(page.locator('[aria-label="今日订单操作"] .today-shortcut')).toHaveCount(3)
  console.log('R4_4_TODAY_GRID_3_EXPORTS_BARCODE_ONE_FOOTER_FALLBACK_PASS')
})

test('R4-5B both daily provider Grids preserve separate carriers, original downloads and rollback',async({page})=>{
  await page.setViewportSize({width:1440,height:900})
  await loginThroughUi(page,syntheticUsers().logisticsOperator)
  await page.goto('/logistics/china?view=today-4px',{waitUntil:'domcontentloaded'})
  const grid=page.locator('[data-testid="erp-global-grid-v1"]')
  await expect(grid).toBeVisible({timeout:18000})
  await expect(grid.locator('.oms-ag-grid')).toHaveCSS('visibility','visible',{timeout:18000})
  await expect(grid.getByText('007-1111-c99986',{exact:true})).toBeVisible()
  await expect(grid.getByText('007-1111-c99985',{exact:true})).toHaveCount(0)
  await expect(page.locator('.domestic-compact-workspace')).toBeVisible()
  await expect(page.locator('.compact-workspace-help')).toContainText('27 列模板')
  await expect(page.locator('.provider-grid a[href="/logistics/china/export/4px"]')).toBeVisible()
  await expect(page.locator('.provider-grid a[href="/logistics/china/export/weship"]')).toHaveCount(0)
  if(process.env.BYL_E2E_VISUAL_EVIDENCE_DIR) await page.screenshot({path:process.env.BYL_E2E_VISUAL_EVIDENCE_DIR+'/domestic-speeda.png'})
  await expect(page.locator('input[type="file"]')).toHaveCount(0)
  await expect(page.getByTestId('domestic-native-batch-toggle')).toHaveCount(0)
  await expect(grid.locator('.domestic-grid-cell-actions').first()).toBeVisible()
  await grid.locator('.ag-selection-checkbox').first().click()
  await expect(grid.getByTestId('grid-batch-footer')).toBeVisible()
  await page.getByRole('button',{name:'返回原表'}).click()
  await expect(page).toHaveURL(/view=today-4px/)
  await expect(page).toHaveURL(/global_grid=0/)
  await expect(page.locator('.table-wrap.orders')).toContainText('007-1111-c99986')
  await expect(page.locator('.table-wrap.orders')).not.toContainText('007-1111-c99985')
  // Exercise the tab's independent Grid default, not only the server URL.
  await page.getByRole('navigation',{name:'国内发货业务视图'})
    .getByRole('button',{name:/今日纬狮/}).click()
  await expect(page).toHaveURL(/view=today-weship/)
  await expect(page).toHaveURL(/global_grid=1/)
  const weshipGrid=page.locator('[data-testid="erp-global-grid-v1"]')
  await expect(weshipGrid).toBeVisible({timeout:18000})
  await expect(weshipGrid.locator('.oms-ag-grid')).toHaveCSS('visibility','visible',{timeout:18000})
  await expect(weshipGrid.getByText('007-1111-c99985',{exact:true})).toBeVisible()
  await expect(weshipGrid.getByText('007-1111-c99986',{exact:true})).toHaveCount(0)
  await expect(page.locator('.table-wrap.orders table')).toHaveCount(0)
  await expect(page.locator('.compact-workspace-help')).toContainText('纬狮')
  await expect(page.locator('.provider-card a[href="/logistics/china/export/weship"]')).toBeVisible()
  await expect(page.locator('.provider-card a[href="/logistics/china/export/4px"]')).toHaveCount(0)
  if(process.env.BYL_E2E_VISUAL_EVIDENCE_DIR) await page.screenshot({path:process.env.BYL_E2E_VISUAL_EVIDENCE_DIR+'/domestic-weship.png'})
  await expect(page.getByTestId('domestic-native-batch-toggle')).toHaveCount(0)
  await expect(page.locator('input[type="file"]')).toHaveCount(0)
  await expect(weshipGrid.locator('.domestic-grid-cell-actions').first()).toBeVisible()
  await weshipGrid.locator('.ag-selection-checkbox').first().click()
  await expect(weshipGrid.getByTestId('grid-batch-footer')).toBeVisible()
  await expect(weshipGrid.getByTestId('grid-batch-footer')
    .getByRole('combobox',{name:'批量操作'})).toBeVisible()
  await page.getByRole('button',{name:'返回原表'}).click()
  await expect(page).toHaveURL(/view=today-weship/)
  await expect(page).toHaveURL(/global_grid=0/)
  const weshipNative=page.locator('.table-wrap.orders')
  await expect(weshipNative).toContainText('007-1111-c99985')
  await expect(weshipNative).not.toContainText('007-1111-c99986')
  await expect(page.locator('[data-testid="erp-global-grid-v1"]')).toHaveCount(0)
  await expect(page.locator('.provider-card a[href="/logistics/china/export/weship"]')).toBeVisible()
  console.log('R4_5_B_WESHIP_AND_SPEEDA_DUAL_GRID_PROVIDER_ISOLATION_FALLBACK_PASS')
})


test('待分仓 Global Grid reuses domestic selection and requires a second batch confirmation',async ({page})=>{
  await page.setViewportSize({width:1440,height:900})
  await loginThroughUi(page,syntheticUsers().authorized)
  await page.goto('/logistics/wait-stock',{waitUntil:'domcontentloaded'})
  const grid=page.locator('[data-testid="erp-global-grid-v1"]')
  await expect(grid).toBeVisible({timeout:20000})
  await expect(page.locator('.allocation-table')).toHaveCount(0)
  await expect(page.getByTestId('allocation-global-grid-toggle')).toHaveText('返回原版表格')
  await expect(grid.getByText('007-1110-c99990',{exact:true}).first()).toBeVisible()
  const firstRow=grid.locator('.ag-row[row-index="0"]')
  await firstRow.locator('.ag-selection-checkbox').first().click()
  const footer=grid.getByTestId('grid-batch-footer')
  await expect(footer).toBeVisible()
  await expect(footer).toContainText('已选 1 条')
  await footer.getByRole('combobox',{name:'批量操作'}).selectOption('warehouse:FACTORY')
  await footer.getByRole('button',{name:'应用'}).click()
  const dialog=page.getByTestId('allocation-batch-confirm')
  await expect(dialog).toBeVisible()
  await expect(dialog).toContainText('批量分仓确认')
  await expect(dialog).toContainText('可提交 1 条')
  await dialog.getByRole('button',{name:'返回'}).click()
  await expect(dialog).toHaveCount(0)

  // The first Apply only opens the review; an actual write requires
  // the second, explicit operator confirmation, on disposable SQLite only.
  await footer.getByRole('button',{name:'应用'}).click()
  const responsePromise=page.waitForResponse(response=>response.url().includes('/logistics/wait-stock/batch-allocation')
    &&response.request().method()==='POST')
  await dialog.getByTestId('allocation-batch-confirm-apply').click()
  const response=await responsePromise
  expect(response.status()).toBe(200)
  const result=await response.json()
  expect(result.results).toHaveLength(1)
  expect(result.results[0].order_id).toBeGreaterThan(0)
  expect(typeof result.results[0].ok).toBe('boolean')
  await expect(dialog).toHaveCount(0)
  console.log('WAIT_STOCK_BATCH_CHROME_CONFIRM_PER_ORDER_PASS',JSON.stringify({
    results:result.results.map((row:{ok:boolean;message:string})=>({ok:row.ok,message:row.message})),
  }))
})

test('R4-6 exceptions Grid has factual reasons and view-only actions with native fallback',async({page})=>{
  await page.setViewportSize({width:1440,height:900})
  await loginThroughUi(page,syntheticUsers().logisticsOperator)
  await page.goto('/logistics/china?view=exceptions',{waitUntil:'domcontentloaded'})
  const grid=page.locator('[data-testid="erp-global-grid-v1"]')
  await expect(grid).toBeVisible({timeout:18000})
  await expect(grid.locator('.oms-ag-grid')).toHaveCSS('visibility','visible',{timeout:18000})
  await expect(grid.getByText('007-1111-c99984',{exact:true})).toBeVisible()
  await expect(grid.getByText('007-1111-c99983',{exact:true})).toBeVisible()
  await expect(grid.getByText('007-1111-c99985',{exact:true})).toHaveCount(0)
  await expect(grid.getByRole('columnheader',{name:'异常类型'})).toBeVisible()
  await expect(grid.getByRole('columnheader',{name:'异常原因'})).toBeVisible()
  await expect(grid.getByText('发货异常',{exact:true}).first()).toBeVisible()
  await expect(grid.getByText('承运商反馈包裹延误',{exact:true})).toBeVisible()
  await expect(grid.getByText('进度冲突',{exact:true}).first()).toBeVisible()
  await expect(grid.getByText('物流已发货，但缺少发货时间',{exact:true})).toBeVisible()
  const actions=grid.locator('.global-cell-actions')
  await expect(actions.first().getByRole('link',{name:'查看订单'})).toBeVisible()
  // Latest #740 KOL detail routing may point to /orders/{id}, while
  // customer rows still use /customers/orders/{id}. Both must resolve.
  await expect(actions.first().getByRole('link',{name:'查看订单'}))
    .toHaveAttribute('href', /\/(?:customers\/orders|orders)\/\d+/)
  await expect(grid.getByRole('button',{name:'原操作'})).toHaveCount(0)
  await expect(grid.getByRole('button',{name:'确认发货'})).toHaveCount(0)
  await expect(page.getByTestId('domestic-native-batch-toggle')).toHaveCount(0)
  await expect(page.locator('input[type="file"]')).toHaveCount(0)
  await grid.locator('.ag-selection-checkbox').first().click()
  await expect(grid.getByTestId('grid-batch-footer')).toBeVisible()
  await page.getByRole('button',{name:'返回原表'}).click()
  await expect(page).toHaveURL(/view=exceptions/)
  await expect(page).toHaveURL(/global_grid=0/)
  const original=page.locator('.table-wrap.orders')
  await expect(original).toContainText('007-1111-c99984')
  await expect(original).toContainText('007-1111-c99983')
  await expect(original).not.toContainText('007-1111-c99985')
  await expect(page.locator('[data-testid="erp-global-grid-v1"]')).toHaveCount(0)
  // Unified cumulative history replaces both provider-only tabs. The
  // second header row now filters the entire server-side domestic ledger.
  await page.getByRole('navigation',{name:'国内发货业务视图'})
    .getByRole('button',{name:/全部国内订单/}).click()
  await expect(page).toHaveURL(/view=all/)
  await expect(page).toHaveURL(/global_grid=1/)
  const allGrid=page.locator('[data-testid="erp-global-grid-v1"]')
  await expect(allGrid).toBeVisible()
  await allGrid.getByRole('combobox',{name:'筛选列 物流商'}).selectOption('Weship')
  await expect(page).toHaveURL(/filter_carrier=Weship/)
  console.log('R4_6_EXCEPTION_REASON_VIEW_ONLY_FALLBACK_PASS')
})

test('R4-7A 速达历史 Global Grid all-state scope and direct authorized inline shipping, native fallback',async({page})=>{
  await page.setViewportSize({width:1440,height:900})
  await loginThroughUi(page,syntheticUsers().logisticsOperator)
  await page.goto('/logistics/china?view=all&filter_carrier=4px',{waitUntil:'domcontentloaded'})
  const grid=page.locator('[data-testid="erp-global-grid-v1"]')
  await expect(grid).toBeVisible({timeout:18000})
  await expect(grid.locator('.oms-ag-grid')).toHaveCSS('visibility','visible',{timeout:18000})
  await expect(grid.getByText('007-1111-c99986',{exact:true})).toBeVisible()
  // Original 4PX carrier filter includes exceptions and unreviewed rows;
  // it does not constrain shipped_at or order creation date.
  await expect(grid.getByText('007-1111-c99984',{exact:true})).toBeVisible()
  await expect(grid.getByText('007-1111-c99982',{exact:true})).toBeVisible()
  await expect(grid.getByText('007-1111-c99985',{exact:true})).toHaveCount(0)
  await expect(grid.locator('.domestic-grid-cell-actions')).toHaveCount(0)
  await expect(grid.getByRole('button',{name:'原操作'})).toHaveCount(0)
  await expect(page.locator('.domestic-grid-legacy-tools')).toHaveCount(0)
  await expect(page.getByTestId('domestic-native-batch-toggle')).toHaveCount(0)
  await expect(page.locator('input[type="file"]')).toHaveCount(0)
  // G-P0: the historical view defaults to zero pinned-right columns.
  // For this operation coverage explicitly opt back into 1 pinned column.
  await grid.getByRole('button',{name:'⚙ 列设置'}).click()
  await grid.getByRole('button',{name:'恢复默认'}).click()
  const rightPin=grid.locator('.oms-pin-row label').filter({hasText:'右侧固定'}).locator('input')
  await expect(rightPin).toHaveValue('0')
  // Explicitly put Action at the far right. It is now user-reorderable,
  // rather than forcibly moved back regardless of chosen column order.
  await grid.locator('.oms-column-row').filter({hasText:'操作'})
    .dragTo(grid.locator('.oms-column-row').last())
  await rightPin.fill('1')
  await rightPin.press('Tab')
  await grid.getByRole('button',{name:'关闭列设置'}).click()
  // G-P1: compact menu is only presentation; it delegates to the same
  // already-guarded pending review, carrier and shipping API callbacks.
  const inline=grid.locator('.ag-cell[col-id="actions"].ag-cell-first-right-pinned .domestic-pending-actions button[aria-label="操作"]').first()
  await expect(inline).toBeVisible()
  await inline.click()
  const menu=page.getByRole('group',{name:'订单操作'})
  await expect(menu.getByRole('button',{name:'填写物流'})).toBeVisible()
  await menu.getByRole('button',{name:'填写物流'}).click()
  const popup=page.getByTestId('domestic-pending-popover')
  await expect(popup).toBeVisible()
  await expect(popup.getByRole('button',{name:'确认发货'})).toBeDisabled()
  await popup.getByRole('button',{name:'取消'}).click()
  await expect(popup).toHaveCount(0)
  await grid.locator('.ag-selection-checkbox').first().click()
  await expect(grid.getByTestId('grid-batch-footer')).toBeVisible()
  await expect(grid.getByTestId('grid-batch-footer').getByRole('combobox',{name:'批量操作'})).toBeVisible()
  await page.getByRole('button',{name:'返回原表'}).click()
  await expect(page).toHaveURL(/view=all/)
  await expect(page).toHaveURL(/global_grid=0/)
  const legacy=page.locator('.table-wrap.orders')
  await expect(legacy).toContainText('007-1111-c99986')
  await expect(legacy).toContainText('007-1111-c99984')
  await expect(legacy).toContainText('007-1111-c99982')
  await expect(legacy).not.toContainText('007-1111-c99985')
  // A dropdown switches the server-wide provider while staying on one Grid.
  await page.goto('/logistics/china?view=all&filter_carrier=weship',{waitUntil:'domcontentloaded'})
  await expect(page).toHaveURL(/view=all/)
  await expect(page).toHaveURL(/global_grid=1/)
  await expect(page.locator('[data-testid="erp-global-grid-v1"]')).toBeVisible()
  console.log('R4_7A_SPEEDA_HISTORY_DIRECT_INLINE_ACTION_AND_NATIVE_FALLBACK_PASS')
})


test('R4-7B Weship cumulative Grid keeps old shipments, guarded menu, 0-pin, native escape and 24-col contract',async({page})=>{
  await page.setViewportSize({width:1440,height:900})
  await loginThroughUi(page,syntheticUsers().logisticsOperator)
  await page.goto('/logistics/china?view=all&filter_carrier=weship',{waitUntil:'domcontentloaded'})
  const grid=page.locator('[data-testid="erp-global-grid-v1"]')
  await expect(grid.locator('.oms-ag-grid')).toHaveCSS('visibility','visible',{timeout:18000})
  await expect(grid.getByText('007-1111-c99985',{exact:true})).toBeVisible()
  await expect(grid.getByText('007-1111-c99981',{exact:true})).toBeVisible()
  await expect(grid.getByText('007-1111-c99986',{exact:true})).toHaveCount(0)
  await expect(page.getByTestId('domestic-native-batch-toggle')).toHaveCount(0)
  await expect(page.locator('.domestic-grid-legacy-tools')).toHaveCount(0)
  await expect(page.locator('input[type="file"]')).toHaveCount(0)
  await expect(page.locator('.provider-grid')).toHaveCount(0)
  await grid.getByRole('button',{name:'⚙ 列设置'}).click()
  await grid.getByRole('button',{name:'恢复默认'}).click()
  const pins=grid.locator('.oms-pin-row label').filter({hasText:'右侧固定'}).locator('input')
  await expect(pins).toHaveValue('0')
  const actions=grid.locator('.oms-column-row').filter({hasText:'操作'})
  await expect(actions.locator('input[type="checkbox"]')).toBeChecked()
  await actions.dragTo(grid.locator('.oms-column-row').last())
  await pins.fill('1')
  await pins.press('Tab')
  await grid.getByRole('button',{name:'关闭列设置'}).click()
  const menuButton=grid.locator('.ag-cell[col-id="actions"].ag-cell-first-right-pinned .domestic-pending-actions button[aria-label="操作"]').first()
  await expect(menuButton).toBeVisible()
  await menuButton.click()
  const menu=page.getByRole('group',{name:'订单操作'})
  await expect(menu.getByRole('button',{name:'填写物流'})).toBeVisible()
  await menu.getByRole('button',{name:'填写物流'}).click()
  const popup=page.getByTestId('domestic-pending-popover')
  await expect(popup).toBeVisible()
  await expect(popup.getByRole('button',{name:'确认发货'})).toBeDisabled()
  await popup.getByRole('button',{name:'取消'}).click()
  await grid.locator('.ag-selection-checkbox').first().click()
  await expect(grid.getByTestId('grid-batch-footer')).toBeVisible()
  await page.getByRole('button',{name:'返回原表'}).click()
  await expect(page).toHaveURL(/view=all/)
  await expect(page).toHaveURL(/global_grid=0/)
  const legacy=page.locator('.table-wrap.orders')
  await expect(legacy).toContainText('007-1111-c99985')
  await expect(legacy).toContainText('007-1111-c99981')
  await expect(legacy).not.toContainText('007-1111-c99986')
  await expect(page.locator('[data-testid="erp-global-grid-v1"]')).toHaveCount(0)
  console.log('R4_7B_WESHIP_CUMULATIVE_AND_LEGACY_FALLBACK_NO_SHIPMENT_WRITES_PASS')
})

test('G-P0/G-P2 operator can unpin and hide Action, legacy width migrates and layout survives reload',async({page})=>{
  await page.setViewportSize({width:1440,height:900})
  await loginThroughUi(page,syntheticUsers().logisticsOperator)
  await page.goto('/logistics/china?view=all&filter_carrier=4px',{waitUntil:'domcontentloaded'})
  const grid=page.locator('[data-testid="erp-global-grid-v1"]')
  await expect(grid.locator('.oms-ag-grid')).toHaveCSS('visibility','visible',{timeout:18000})
  await grid.getByRole('button',{name:'⚙ 列设置'}).click()
  await grid.getByRole('button',{name:'恢复默认'}).click()
  const pins=grid.locator('.oms-pin-row label').filter({hasText:'右侧固定'}).locator('input')
  await expect(pins).toHaveValue('0')
  const actionLine=grid.locator('.oms-column-row').filter({hasText:'操作'})
  const checkbox=actionLine.locator('input[type="checkbox"]')
  await expect(checkbox).toBeEnabled()
  await expect(checkbox).toBeChecked() // 恢复默认 must re-show the operation column
  await actionLine.dragTo(grid.locator('.oms-column-row').last())
  await pins.fill('1')
  await pins.press('Tab')
  await expect(pins).toHaveValue('1')
  const actionCell=grid.locator('.ag-cell[col-id="actions"].ag-cell-first-right-pinned').first()
  await expect(actionCell).toBeVisible()
  let width=await actionCell.evaluate(node=>node.getBoundingClientRect().width)
  expect(width).toBeLessThanOrEqual(130)

  // Emulate legacy layout saved by the prior locked 350-390px operation column.
  const key=await page.evaluate(()=>Object.keys(localStorage).find(k=>k.endsWith(':grid.logistics.domestic.4px.global.v1')))
  expect(key).toBeTruthy()
  await page.evaluate(storageKey=>{
    const saved=JSON.parse(localStorage.getItem(storageKey!)??'{}')
    const actions=saved.columns?.find((column:{colId:string})=>column.colId==='actions')
    if(actions)actions.width=360
    saved.pinnedRight=1
    localStorage.setItem(storageKey!,JSON.stringify(saved))
  },key)
  await page.reload({waitUntil:'domcontentloaded'})
  const reopened=page.locator('[data-testid="erp-global-grid-v1"]')
  await expect(reopened.locator('.oms-ag-grid')).toHaveCSS('visibility','visible',{timeout:18000})
  const corrected=reopened.locator('.ag-cell[col-id="actions"].ag-cell-first-right-pinned').first()
  await expect(corrected).toBeVisible()
  width=await corrected.evaluate(node=>node.getBoundingClientRect().width)
  expect(width).toBeLessThanOrEqual(130)
  await reopened.getByRole('button',{name:'⚙ 列设置'}).click()
  const newPins=reopened.locator('.oms-pin-row label').filter({hasText:'右侧固定'}).locator('input')
  await newPins.fill('0')
  await newPins.press('Tab')
  await expect(newPins).toHaveValue('0')
  const actionOption=reopened.locator('.oms-column-row').filter({hasText:'操作'}).locator('input[type="checkbox"]')
  await actionOption.uncheck()
  await expect(actionOption).not.toBeChecked()
  await expect(reopened.locator('.ag-cell[col-id="actions"].ag-cell-first-right-pinned')).toHaveCount(0)
  await reopened.getByRole('button',{name:'关闭列设置'}).click()
  await page.reload({waitUntil:'domcontentloaded'})
  const afterReload=page.locator('[data-testid="erp-global-grid-v1"]')
  await expect(afterReload.locator('.oms-ag-grid')).toHaveCSS('visibility','visible',{timeout:18000})
  await afterReload.getByRole('button',{name:'⚙ 列设置'}).click()
  await expect(afterReload.locator('.oms-pin-row label').filter({hasText:'右侧固定'}).locator('input')).toHaveValue('0')
  await expect(afterReload.locator('.oms-column-row').filter({hasText:'操作'}).locator('input[type="checkbox"]')).not.toBeChecked()
  // Reset synthetic account preference after verification: future tests should
  // not inherit a hidden action column.
  await afterReload.getByRole('button',{name:'恢复默认'}).click()
  await expect(afterReload.locator('.oms-pin-row label').filter({hasText:'右侧固定'}).locator('input')).toHaveValue('0')
  console.log('G_PIN_0_HIDE_OPERATION_WIDTH_MIGRATION_AND_PERSISTENCE_PASS')
})

test('G-P3 sync all orders permits right pinned zero and optional actions without losing progress state',async({page})=>{
  await page.setViewportSize({width:1440,height:900})
  await loginThroughUi(page,syntheticUsers().authorized)
  await page.goto('/sync/orders',{waitUntil:'domcontentloaded'})
  const grid=page.locator('[data-testid="erp-global-grid-v1"]')
  await expect(grid).toBeVisible({timeout:18000})
  await expect(grid.locator('.oms-ag-grid')).toHaveCSS('visibility','visible',{timeout:18000})
  // Owner G third-table feedback: direct action links, not extra dropdown clicks.
  // Do not actually sync any orders during read-only browser tests.
  const actionCells=grid.locator('.ag-cell[col-id="actions"]')
  await expect(actionCells.first().getByRole('link',{name:'查看'})).toBeVisible()
  await expect(actionCells.getByRole('button',{name:'操作'})).toHaveCount(0)
  await grid.getByRole('button',{name:'⚙ 列设置'}).click()
  const right=grid.locator('.oms-pin-row label').filter({hasText:'右侧固定'}).locator('input')
  await right.fill('0')
  await right.press('Tab')
  await expect(right).toHaveValue('0')
  await expect(grid.locator('.oms-column-row').filter({hasText:'操作'}).locator('input')).toBeEnabled()
  await expect(grid.locator('.oms-column-row').filter({hasText:'同步进度'}).locator('input')).toBeEnabled()
  await expect(grid.locator('.ag-cell[col-id="actions"].ag-cell-first-right-pinned')).toHaveCount(0)
  await grid.getByRole('button',{name:'关闭列设置'}).click()
  await page.reload({waitUntil:'domcontentloaded'})
  await expect(grid.locator('.oms-ag-grid')).toHaveCSS('visibility','visible',{timeout:18000})
  await grid.getByRole('button',{name:'⚙ 列设置'}).click()
  await expect(grid.locator('.oms-pin-row label').filter({hasText:'右侧固定'}).locator('input')).toHaveValue('0')
  await grid.getByRole('button',{name:'恢复默认'}).click()
  console.log('G_SYNC_RIGHT_ZERO_NO_LOCK_AND_PROGRESS_UNCHANGED_PASS')
})

test('G overseas action column may be unpinned and hidden with account layout persistence',async({page})=>{
  await page.setViewportSize({width:1440,height:900})
  await loginThroughUi(page,syntheticUsers().authorized)
  await page.goto('/logistics/oversea?view=all',{waitUntil:'domcontentloaded'})
  const grid=page.locator('[data-testid="oversea-global-grid-workbench"] [data-testid="erp-global-grid-v1"]')
  await expect(grid).toBeVisible({timeout:18000})
  await expect(grid.locator('.oms-ag-grid')).toHaveCSS('visibility','visible',{timeout:18000})
  await grid.getByRole('button',{name:'⚙ 列设置'}).click()
  const pins=grid.locator('.oms-pin-row label').filter({hasText:'右侧固定'}).locator('input')
  const action=grid.locator('.oms-column-row').filter({hasText:'操作'}).locator('input[type="checkbox"]')
  await expect(action).toBeChecked()
  await expect(action).toBeEnabled()
  await pins.fill('0')
  await pins.press('Tab')
  await expect(pins).toHaveValue('0')
  await action.uncheck()
  await expect(action).not.toBeChecked()
  await grid.getByRole('button',{name:'关闭列设置'}).click()
  await page.reload({waitUntil:'domcontentloaded'})
  await expect(grid.locator('.oms-ag-grid')).toHaveCSS('visibility','visible',{timeout:18000})
  await grid.getByRole('button',{name:'⚙ 列设置'}).click()
  await expect(grid.locator('.oms-pin-row label').filter({hasText:'右侧固定'}).locator('input')).toHaveValue('0')
  await expect(grid.locator('.oms-column-row').filter({hasText:'操作'}).locator('input[type="checkbox"]')).not.toBeChecked()
  // Restore this isolated test user's default to avoid leaking visibility preferences.
  await grid.getByRole('button',{name:'恢复默认'}).click()
  await expect(grid.locator('.oms-column-row').filter({hasText:'操作'}).locator('input[type="checkbox"]')).toBeChecked()
  console.log('G_OVERSEA_ACTION_CAN_UNPIN_HIDE_PERSIST_AND_RESTORE_PASS')
})


test('overseas bulk confirm ships only after preview and explicit acknowledgement, never executes in Chrome UAT',async({page})=>{
  await page.setViewportSize({width:1440,height:900})
  await loginThroughUi(page,syntheticUsers().logisticsOperator)
  let previewRequests=0
  let applyRequests=0
  await page.route('**/logistics/oversea/bulk-ship/preview',async(route)=>{
    previewRequests++
    const payload=route.request().postDataJSON() as {order_ids:number[]}
    expect(payload.order_ids).toHaveLength(1)
    await route.fulfill({status:200,contentType:'application/json',body:JSON.stringify({
      token:'a'.repeat(48),expires_in_seconds:600,total:1,eligible_count:1,blocked_count:0,
      warning:'真实出库经人工核实才能确认',
      results:[{order_id:payload.order_ids[0],order_no:'007-E2E-GG-BULK-01',
        warehouse:'US-NY',tracking_number:'9400111899223856928777',
        eligible:true,message:'预检通过'}],
    })})
  })
  await page.route('**/logistics/oversea/bulk-ship/apply',async(route)=>{
    applyRequests++
    await route.fulfill({status:409,contentType:'application/json',
      body:JSON.stringify({message:'Browser UAT forbids shipment writes'})})
  })
  await page.goto('/logistics/oversea?view=pending',{waitUntil:'domcontentloaded'})
  const grid=page.locator('[data-testid="oversea-global-grid-workbench"] [data-testid="erp-global-grid-v1"]')
  await expect(grid.locator('.oms-ag-grid')).toHaveCSS('visibility','visible',{timeout:18000})
  const row=grid.locator('.ag-row').filter({hasText:'007-E2E-GG-BULK-01'})
  await expect(row).toBeVisible()
  await row.locator('input[type="checkbox"]').first().check()
  const footer=grid.getByTestId('grid-batch-footer')
  await expect(footer).toContainText('已选 1 条')
  await footer.getByLabel('批量操作').selectOption('bulk_ship')
  await footer.getByRole('button',{name:'应用'}).click()
  await expect(page.getByTestId('oversea-bulk-ship-modal')).toBeVisible()
  const dialog=page.getByRole('dialog',{name:'海外仓批量确认发货'})
  await expect(dialog).toContainText('可确认 1 单')
  await expect(dialog.getByRole('button',{name:'确认发货 1 单'})).toBeDisabled()
  await dialog.locator('.oversea-bulk-ship-ack input').check()
  await expect(dialog.getByRole('button',{name:'确认发货 1 单'})).toBeEnabled()
  await dialog.getByRole('button',{name:'取消'}).click()
  await expect(page.getByTestId('oversea-bulk-ship-modal')).toHaveCount(0)
  expect(previewRequests).toBe(1)
  expect(applyRequests).toBe(0)
  console.log('OVERSEA_BATCH_SHIP_BROWSER_PREVIEW_CONFIRM_NO_APPLY_PASS')
})


test('R5-L2 all three logistics pilot Grids preserve native workflows, roles and one-click original table',async({page})=>{
  await page.setViewportSize({width:1440,height:900})
  await loginThroughUi(page,syntheticUsers().logisticsOperator)
  const pages=[
    ['/logistics/awaiting-tracking','007-E2E-R5L2-AWAIT'],
    ['/logistics/in-transit','007-E2E-R5L2-TRANSIT'],
    ['/logistics/exceptions','007-E2E-R5L2-EXCEPTION'],
  ] as const
  const pendingMutationRequests:string[]=[]
  await page.route('**/logistics/orders/**',async(route)=>{
    if(route.request().method()!=='GET'){
      pendingMutationRequests.push(route.request().url())
      await route.abort()
      return
    }
    await route.continue()
  })
  for(const [path,number] of pages){
    await page.goto(path+'?global_grid=1',{waitUntil:'domcontentloaded'})
    const grid=page.getByTestId('erp-global-grid-v1')
    await expect(grid.locator('.oms-ag-grid')).toHaveCSS('visibility','visible',{timeout:18000})
    await expect(grid.getByText(number,{exact:true})).toBeVisible()
    await expect(page.locator('.mvp-table-wrap')).toHaveCount(0)
    await expect(page.getByTestId('l2-global-grid-toggle')).toHaveText('返回原表')
    const search=grid.getByRole('textbox',{name:'表格内搜索全部记录'})
    await search.fill(number)
    await search.press('Enter')
    await expect(page).toHaveURL(/search=/)
    await expect(grid.getByText(number,{exact:true})).toBeVisible()
    await page.getByLabel('服务端每页条数').selectOption('20')
    await expect(page).toHaveURL(/per_page=20/)
    await grid.getByRole('button',{name:'⚙ 列设置'}).click()
    await expect(grid.locator('.oms-pin-row label').filter({hasText:'右侧固定'}).locator('input')).toHaveValue('1')
    await grid.getByRole('button',{name:'关闭列设置'}).click()
    // Every eligible operation is directly visible inside the Action cell:
    // no "操作 ▾" collapsed dropdown, popover action group or overflow.
    await expect(grid.getByRole('button',{name:'操作',exact:true})).toHaveCount(0)
    await expect(page.getByRole('group',{name:'订单操作'})).toHaveCount(0)
    const actionCell=grid.locator('.ag-cell[col-id="actions"]').filter({has:page.locator('.global-cell-actions')}).first()
    await expect(actionCell).toBeVisible()
    if(path.includes('awaiting-tracking')){
      await expect(actionCell.getByRole('button')).toHaveCount(1)
      await grid.getByRole('button',{name:'填写 Tracking'}).click()
      await expect(page.getByTestId('l2-grid-editor')).toContainText('填写真实 Tracking')
      await expect(page.getByRole('button',{name:'保存 Tracking'})).toBeDisabled()
      await page.getByRole('button',{name:'取消',exact:true}).click()
    }else if(path.includes('in-transit')){
      await expect(actionCell.getByRole('button',{name:'复制追踪'})).toBeVisible()
      await expect(actionCell.getByRole('button',{name:'标记异常'})).toBeVisible()
      await expect(actionCell.getByRole('button')).toHaveCount(2)
      await actionCell.getByRole('button',{name:'标记异常'}).click()
      await expect(page.getByTestId('l2-grid-editor')).toContainText('标记运输异常')
      await expect(page.getByRole('button',{name:'确认标记异常'})).toBeDisabled()
      await page.getByRole('button',{name:'取消',exact:true}).click()
    }else{
      const allOperations=['暂停订单','重新派件','重新发货','联系用户','取消订单（不退款）','解除异常']
      await expect(actionCell.getByRole('button')).toHaveCount(6)
      for(const action of allOperations){
        const control=actionCell.getByRole('button',{name:action,exact:true})
        await expect(control).toBeVisible()
      }
      const bounds=await actionCell.evaluate(el=>{
        const controls=Array.from(el.querySelectorAll('.global-cell-actions button'))
        const cell=el.getBoundingClientRect()
        return {cellRight:cell.right,buttonRight:Math.max(...controls.map(btn=>btn.getBoundingClientRect().right))}
      })
      expect(bounds.buttonRight).toBeLessThanOrEqual(bounds.cellRight+2)
      await actionCell.getByRole('button',{name:'暂停订单'}).click()
      await expect(page.getByTestId('l2-grid-editor')).toContainText('暂停订单')
      await expect(page.getByTestId('l2-grid-editor').getByRole('button',{name:'确认暂停订单'})).toBeDisabled()
      await page.getByTestId('l2-grid-editor').getByRole('button',{name:'取消'}).click()
    }
    await page.getByTestId('l2-global-grid-toggle').click()
    await expect(page).toHaveURL(/global_grid=0/)
    await expect(page.getByTestId('erp-global-grid-v1')).toHaveCount(0)
    await expect(page.locator('.mvp-table-wrap')).toContainText(number)
    await page.getByTestId('l2-global-grid-toggle').click()
    await expect(page).toHaveURL(/global_grid=1/)
    await expect(page.getByTestId('erp-global-grid-v1')).toBeVisible()
    console.log('R5_L2_GRID_AND_NATIVE_FALLBACK_PASS',path)
  }
  expect(pendingMutationRequests).toEqual([])
  console.log('R5_L2_THREE_QUEUES_ZERO_SHIPMENT_WRITES_PASS')
})

test('R53 global readonly cell double-click copies complete text without mutations', async ({ context, page }) => {
  await page.setViewportSize({ width: 1440, height: 900 })
  await context.grantPermissions(['clipboard-read', 'clipboard-write'])
  await loginThroughUi(page, syntheticUsers().logisticsOperator)
  const cases = [
    ['/logistics/china?view=pending&global_grid=1', '国内待发货', 'review'],
    ['/logistics/oversea?view=pending&global_grid=1', '海外仓待发货', 'review'],
  ] as const
  const mutations: string[] = []
  await page.route(/\/logistics\/(china|oversea|orders)\//, async route => {
    if (route.request().method() !== 'GET') {
      mutations.push(route.request().url())
      await route.abort()
      return
    }
    await route.continue()
  })
  for (const [path, label, column] of cases) {
    await page.goto(path, { waitUntil: 'domcontentloaded' })
    const grid = page.getByTestId('erp-global-grid-v1')
    await expect(grid.locator('.oms-ag-grid')).toHaveCSS('visibility', 'visible', { timeout: 18000 })
    const textCell = grid.locator('.ag-cell[col-id="' + column + '"]').filter({ hasText: /\S/ }).first()
    await expect(textCell).toBeVisible({ timeout: 12000 })
    const text = (await textCell.textContent())?.trim() ?? ''
    expect(text.length).toBeGreaterThan(1)
    await textCell.dblclick({ position: { x: 24, y: 14 } })
    await expect.poll(async()=>await page.evaluate(()=>navigator.clipboard.readText())).toBe(text)
    console.log('R53_GLOBAL_READONLY_COPY_PASS', label)
  }
  await context.clearCookies()
  await loginThroughUi(page,syntheticUsers().authorized)
  await page.setViewportSize({width:4200,height:1000})
  await page.goto('/orders?search=007-E2E-GG-BULK-01')
  const master=page.getByTestId('erp-global-grid-v1')
  await expect(master.locator('.oms-ag-grid')).toHaveCSS('visibility','visible',{timeout:16000})
  const masterCell=master.locator('.ag-cell[col-id="sku"]').filter({hasText:/E2E-SKU/}).first()
  await expect(masterCell).toBeVisible()
  const displayed=(await masterCell.innerText()).trim()
  await masterCell.dblclick()
  await expect.poll(async()=>await page.evaluate(()=>navigator.clipboard.readText())).toBe(displayed)
  expect(mutations).toEqual([])
})

test('Inventory Matrix V1 real browser dual-view and warehouse filters',async ({page})=>{
  await page.setViewportSize({width:1640,height:960})
  await loginThroughUi(page,syntheticUsers().authorized)
  await page.goto('/inventory/products?view=product',{waitUntil:'domcontentloaded'})
  const grid=page.getByTestId('erp-global-grid-v1')
  await expect(grid).toBeVisible()
  await expect(grid.getByRole('grid')).toBeVisible()
  await expect(grid.getByText('E2E-SKU-0001',{exact:true}).first()).toBeVisible()
  await expect(grid.locator('.ag-cell[col-id="US-LA"]').filter({hasText:/^18$/}).first()).toBeVisible()
  const filter=grid.getByLabel('美西 MorePlus库存筛选')
  await filter.selectOption('zero')
  await expect(grid.getByText('E2E-SKU-0001',{exact:true})).toHaveCount(0)
  await filter.selectOption('low')
  await expect(grid.getByText('E2E-SKU-0001',{exact:true}).first()).toBeVisible()
  await page.getByTestId('inventory-view-warehouse').click()
  await expect(page).toHaveURL(/view=warehouse/)
  await expect(grid.getByText('E2E-BIN-007',{exact:true}).first()).toBeVisible()
  await page.getByTestId('inventory-view-product').click()
  await expect(page).toHaveURL(/view=product/)
  await expect(filter).toHaveValue('low')
  await filter.selectOption('')
  if ((process.env.BYL_E2E_GREP??'').includes('Inventory Matrix V1 real browser')) {
    const ny=grid.locator('.ag-cell[col-id="US-NY"]').filter({hasText:'51'})
    await expect(ny.locator('.inventory-matrix-incoming')).toHaveText('(+30)')
    await expect(ny.locator('.inventory-matrix-incoming')).toHaveCSS('color','rgb(22, 131, 75)')
    const incoming=grid.getByLabel('美东库存筛选')
    await incoming.selectOption('incoming')
    await expect(grid.getByText('E2E-SKU-0001',{exact:true}).first()).toBeVisible()
    await expect(grid.getByText('MATRIX-E2E-LOW',{exact:true})).toHaveCount(0)
    await filter.selectOption('zero')
    await expect(grid.getByText('E2E-SKU-0001',{exact:true})).toHaveCount(0)
    await filter.selectOption('')
    await incoming.selectOption('')
    await expect(grid.getByText('E2E-SKU-0001',{exact:true}).first()).toBeVisible()
    await expect(grid.getByText('MATRIX-E2E-LOW',{exact:true}).first()).toBeVisible()
    const header=grid.locator('.ag-header-cell[col-id="US-LA"] .ag-header-cell-label')
    const stockAt=(index:number)=>grid.locator('[row-index="'+index+'"] .ag-cell[col-id="US-LA"]')
    await header.click()
    await expect(stockAt(0)).toHaveText('2')
    await expect(stockAt(1)).toHaveText('18')
    await header.click()
    await expect(stockAt(0)).toHaveText('18')
    await expect(stockAt(1)).toHaveText('2')
    const search=grid.getByRole('textbox',{name:'表格内搜索全部记录'})
    await search.fill('matrix-e2e-low')
    await search.press('Enter')
    await expect(grid.getByText('MATRIX-E2E-LOW',{exact:true}).first()).toBeVisible()
    await expect(grid.getByText('E2E-SKU-0001',{exact:true})).toHaveCount(0)
    await grid.getByRole('button',{name:'清空表格搜索'}).click()
    await expect(grid.getByText('E2E-SKU-0001',{exact:true}).first()).toBeVisible()
    console.log('INVENTORY_MATRIX_TRANSIT_SORT_AND_COMBINED_FILTER_PASS')
  }
  await grid.getByRole('button',{name:'最大化列表'}).click()
  await expect(grid.locator('.oms-grid')).toHaveClass(/is-maximized/)
  await page.keyboard.press('Escape')
  await expect(grid.locator('.oms-grid')).not.toHaveClass(/is-maximized/)
  console.log('INVENTORY_MATRIX_BROWSER_PASS')
})

test('Product Inventory V2 real browser four views and logistics evidence',async ({page})=>{
  await page.setViewportSize({width:1800,height:960})
  await loginThroughUi(page,syntheticUsers().authorized)
  await page.goto('/inventory/products?view=product',{waitUntil:'domcontentloaded'})
  const grid=page.getByTestId('erp-global-grid-v1')
  await expect(grid.getByText('E2E-SKU-0001',{exact:true}).first()).toBeVisible()
  await page.getByTestId('inventory-view-logistics').click()
  await expect(page).toHaveURL(/view=logistics/)
  await expect(grid.locator('.ag-cell[col-id="shipping_dimensions"]').first()).toHaveText('30×20×10')
  await expect(grid.locator('.ag-cell[col-id="shipping_weight_kg"]').first()).toHaveText('0.75')
  await expect(grid.locator('.ag-cell[col-id="retail_dimensions"]').first()).toHaveText('—')
  await expect(grid.getByRole('link',{name:'Excel 导出全部'})).toHaveAttribute('href','/inventory/products/export-logistics?view=logistics')
  await grid.getByRole('button',{name:'试算',exact:true}).first().click()
  const dialog=page.getByRole('dialog',{name:'物流费用试算'})
  await expect(dialog).toBeVisible()
  await dialog.getByLabel('报价渠道').selectOption('0')
  await dialog.getByLabel('目的地邮编').fill('10001')
  await expect(dialog.getByRole('button',{name:'计算物流费用'})).toBeDisabled()
  await dialog.getByRole('checkbox').check()
  await dialog.getByRole('button',{name:'计算物流费用'}).click()
  await expect(dialog.getByTestId('inventory-rate-result')).toContainText('预计总费用 ¥20')
  await expect(dialog.getByTestId('inventory-rate-result')).toContainText('1.2')
  await expect(dialog.getByTestId('inventory-rate-result')).toContainText('1.5')
  await dialog.getByRole('button',{name:'关闭',exact:true}).click()
  await expect(grid.locator('.ag-cell[col-id="billable_weight_kg"]').first()).toHaveText('1.5')
  await grid.getByRole('button',{name:/列设置/}).click()
  await expect(grid.locator('.oms-side')).toBeVisible()
  await page.getByTestId('inventory-view-sources').click()
  await expect(page).toHaveURL(/view=sources/)
  await expect(grid.getByText('工厂包装实测',{exact:true}).first()).toBeVisible()
  await expect(grid.locator('.ag-cell[col-id="current"]').first()).toHaveText('是')
  await page.getByTestId('inventory-view-warehouse').click()
  await expect(page).toHaveURL(/view=warehouse/)
  await expect(grid.getByText('E2E-BIN-007',{exact:true}).first()).toBeVisible()
  await page.getByTestId('inventory-view-product').click()
  await expect(page).toHaveURL(/view=product/)
  await expect(grid.getByText('E2E-SKU-0001',{exact:true}).first()).toBeVisible()
  console.log('PRODUCT_INVENTORY_V2_FOUR_VIEWS_PASS')
})


test('order country labels are consistent on real logistics grids and native fallback',async({page,context})=>{
  const guard=await installBrowserGuards(context,page)
  await page.setViewportSize({width:1920,height:1000})
  await loginThroughUi(page,syntheticUsers().logisticsOperator)
  for(const [path,number] of [
    ['/logistics/awaiting-tracking','007-E2E-R5L2-AWAIT'],
    ['/logistics/in-transit','007-E2E-R5L2-TRANSIT'],
    ['/logistics/exceptions','007-E2E-R5L2-EXCEPTION'],
  ]){
    await page.goto(path+'?global_grid=1&search='+number)
    const grid=page.getByTestId('erp-global-grid-v1')
    await expect(grid.getByText(number,{exact:true})).toBeVisible()
    await expect(grid.locator('.ag-cell[col-id="country"]').first()).toHaveText('DE-德国/欧盟')
    await page.getByTestId('l2-global-grid-toggle').click()
    await expect(page.locator('.mvp-table-wrap')).toContainText('DE-德国/欧盟')
  }
  await guard.assertClean()
  console.log('ORDER_COUNTRY_LISTS_BROWSER_PASS')
})


test('R53 horizontal scrollbar reserves its own row below the last data row', async ({page})=>{
  await page.setViewportSize({width:1120,height:900})
  // Exercise AG Grid's invisible/native-overlay scrollbar branch regardless
  // of the runner OS. The actual grid, scrolling viewport and rows remain real.
  await page.addInitScript(()=>{
    document.addEventListener('DOMContentLoaded',()=>{
      const style=document.createElement('style')
      style.textContent='.ag-scrollbar-probe{scrollbar-width:none!important}'
      document.head.appendChild(style)
    },{once:true})
  })
  await loginThroughUi(page,syntheticUsers().logisticsOperator)
  await page.goto('/logistics/china?view=pending&search=007-1111-c99990',{waitUntil:'domcontentloaded'})
  const grid=page.locator('[data-testid="erp-global-grid-v1"]')
  await expect(grid.locator('.oms-ag-grid')).toHaveCSS('visibility','visible',{timeout:16000})
  await expect(grid.getByText('007-1111-c99990',{exact:true})).toBeVisible()
  await expect(grid.locator('.oms-grid')).toHaveClass(/is-auto-height/)
  const bar=grid.locator('.ag-body-horizontal-scroll')
  await expect(bar).toHaveClass(/ag-scrollbar-invisible/)
  await expect(bar).toBeVisible()
  await expect.poll(async()=>await grid.evaluate(root=>{
    const row=root.querySelector('.ag-grid-scrolling-rows .ag-row-last')??root.querySelector('.ag-grid-scrolling-rows .ag-row')
    const scroll=root.querySelector('.ag-body-horizontal-scroll')!
    const footer=root.querySelector('.oms-server-pagination')!
    if(!row)return false
    const r=row.getBoundingClientRect(),h=scroll.getBoundingClientRect(),f=footer.getBoundingClientRect()
    return h.height>0 && h.top>=r.bottom-1 && f.top>=h.bottom-1
  })).toBe(true)
  const viewport=bar.locator('.ag-body-horizontal-scroll-viewport')
  const movement=await viewport.evaluate(el=>{
    const max=el.scrollWidth-el.clientWidth
    el.scrollLeft=Math.min(200,max)
    return {max,left:el.scrollLeft}
  })
  expect(movement.max).toBeGreaterThan(0)
  expect(movement.left).toBeGreaterThan(0)
  await grid.getByRole('button',{name:'密度：紧凑'}).click()
  await expect.poll(async()=>await grid.evaluate(root=>{
    const last=root.querySelector('.ag-grid-scrolling-rows .ag-row-last')??root.querySelector('.ag-grid-scrolling-rows .ag-row')!
    const scroll=root.querySelector('.ag-body-horizontal-scroll')!
    return scroll.getBoundingClientRect().top-last.getBoundingClientRect().bottom
  })).toBeGreaterThanOrEqual(-1)
})

test('order SKU labels show only SKU consistently across shipping tables',async({page,context})=>{
  const guard=await installBrowserGuards(context,page)
  await page.setViewportSize({width:4200,height:1000})
  await loginThroughUi(page,syntheticUsers().authorized)
  const label='E2E-SKU-0001'
  await page.goto('/orders?search=007-E2E-GG-BULK-01')
  const master=page.getByTestId('erp-global-grid-v1')
  await expect(master.getByText('007-E2E-GG-BULK-01',{exact:true})).toBeVisible({timeout:15000})
  await expect(master.locator('.ag-cell[col-id="sku"]').first()).toHaveText(label)
  console.log('SKU_LIST_RENDER_PASS /orders')
  await context.clearCookies()
  await loginThroughUi(page,syntheticUsers().logisticsOperator)
  for(const [url,number] of [
    ['/logistics/china?view=pending&global_grid=1&search=007-1111-c99990','007-1111-c99990'],
    ['/logistics/oversea/us-ny?view=pending&global_grid=1&search=007-E2E-GG-BULK-01','007-E2E-GG-BULK-01'],
  ]){
    await page.goto(url)
    const grid=page.getByTestId('erp-global-grid-v1')
    await expect(grid.getByText(number,{exact:true})).toBeVisible({timeout:15000})
    await expect(grid.locator('.ag-cell[col-id="sku"]').first()).toContainText(label,{timeout:10000})
    await expect(grid.locator('.ag-cell[col-id="sku"]').first()).not.toContainText('闹钟')
    console.log('SKU_LIST_RENDER_PASS',url)
  }
  await page.goto('/logistics/china?view=pending&global_grid=0&search=007-1111-c99990')
  await expect(page.locator('.table-wrap.orders')).toContainText(label)
  await guard.assertClean()
  console.log('SKU_LABEL_SHIPPING_BROWSER_PASS')
})

test('R53-F123 registry: user selects a field, removes order number and receives selected data',async({page,context})=>{
  test.skip(process.env.ERP_ORDER_FIELD_REGISTRY_LOCAL_PILOT!=='1','isolated registry pilot only')
  await page.setViewportSize({width:4200,height:1000})
  await loginThroughUi(page,syntheticUsers().authorized)
  await page.goto('/orders?search=007-E2E-GG-BULK-01')
  const grid=page.getByTestId('erp-global-grid-v1')
  await expect(grid.getByText('007-E2E-GG-BULK-01',{exact:true})).toBeVisible({timeout:16000})
  await grid.getByRole('button',{name:/列设置/}).click()
  const settings=page.getByTestId('grid-v2-settings')
  await expect(settings).toBeVisible()
  // Owner-approved compact Mabang-inspired layout: real rendered geometry.
  await page.setViewportSize({width:1440,height:900})
  const layout=await settings.evaluate(dialog=>{
    const panels=dialog.querySelectorAll<HTMLElement>('.grid-v2-panel')
    const available=panels[0].getBoundingClientRect(), selected=panels[1].getBoundingClientRect()
    const groups=Array.from(dialog.querySelectorAll<HTMLElement>('.grid-v2-fields'))
    const maxPerRow=Math.max(...groups.map(group=>{
      const rows=new Map<number,number>()
      group.querySelectorAll<HTMLElement>('.grid-v2-field').forEach(field=>{
        const y=Math.round(field.getBoundingClientRect().top)
        rows.set(y,(rows.get(y)??0)+1)
      })
      return Math.max(0,...rows.values())
    }))
    return {ratio:available.width/(available.width+selected.width),maxPerRow,selectedFits:panels[1].scrollWidth<=panels[1].clientWidth+1}
  })
  expect(layout.ratio).toBeGreaterThanOrEqual(.70)
  expect(layout.ratio).toBeLessThanOrEqual(.77)
  expect(layout.maxPerRow).toBeGreaterThanOrEqual(3)
  expect(layout.selectedFits).toBe(true)
  console.log('R53_COMPACT_COLUMN_SETTINGS_PASS',JSON.stringify(layout))
  await page.setViewportSize({width:4200,height:1000})
  await settings.getByLabel('搜索字段').fill('of__order_addresses__phone')
  await expect(settings.getByRole('checkbox')).toHaveCount(1)
  await settings.getByRole('checkbox').check()
  await settings.getByLabel('搜索字段').fill('ERP订单号')
  const number=settings.getByRole('checkbox').first()
  await expect(number).toBeEnabled()
  await number.uncheck()
  const receipt=page.waitForResponse(r=>r.url().includes('order_fields=')&&r.request().headers()['x-inertia-partial-data']==='orderFields')
  await settings.getByRole('button',{name:'保存设置'}).click()
  const response=await receipt
  expect(response.status()).toBe(200)
  const projected=(await response.json()).props.orderFields
  expect(projected.selected).toEqual(['of__order_addresses__phone'])
  const value=Object.values(projected.values)[0] as Record<string,unknown>
  expect(value.of__order_addresses__phone).toBe('15559998888')
  expect(Object.keys(value)).toEqual(['of__order_addresses__phone'])
  await expect(grid.locator('.ag-cell[col-id="of__order_addresses__phone"]')).toHaveText('15559998888',{timeout:10000})
  await expect(grid.locator('.ag-cell[col-id="order_number"]')).toHaveCount(0)
  await expect(grid.getByRole('link',{name:'查看',exact:true})).toBeVisible()
  await page.reload()
  await expect(grid.locator('.ag-cell[col-id="of__order_addresses__phone"]')).toHaveText('15559998888',{timeout:15000})
  await expect(grid.locator('.ag-cell[col-id="order_number"]')).toHaveCount(0)
  console.log('R53_F123_SELECTED_FIELDS_BROWSER_PASS')
})

test('R53-W4 native registry: archive, cancelled and completed use selectable common fields',async({page})=>{
  test.skip(process.env.ERP_ORDER_FIELD_REGISTRY_LOCAL_PILOT!=='1','isolated registry pilot only')
  await page.setViewportSize({width:4200,height:1000})
  await loginThroughUi(page,syntheticUsers().authorized)
  for(const [path,number,note] of [
    ['/orders/archive','R53-W4-ARCHIVE','Synthetic ARCHIVE'],
    ['/logistics/cancelled','R53-W4-CANCELLED','Synthetic CANCELLED'],
    ['/logistics/completed','R53-W4-COMPLETED','Synthetic COMPLETED'],
  ]){
    await page.goto(path)
    const grid=page.getByTestId('erp-global-grid-v1')
    await expect(grid.getByText(number,{exact:true})).toBeVisible({timeout:15000})
    await grid.getByRole('button',{name:/列设置/}).click()
    const settings=page.getByTestId('grid-v2-settings')
    await settings.getByLabel('搜索字段').fill('of__orders__order_note')
    await expect(settings.getByRole('checkbox')).toHaveCount(1)
    await settings.getByRole('checkbox').check()
    const receipt=page.waitForResponse(r=>r.url().includes('order_fields=b1.')&&r.request().headers()['x-inertia-partial-data']==='orderFields')
    await settings.getByRole('button',{name:'保存设置'}).click()
    expect((await receipt).status()).toBe(200)
    await expect(grid.locator('.ag-cell[col-id="of__orders__order_note"]').filter({hasText:note})).toBeVisible({timeout:10000})
    console.log('R53_W4_NATIVE_REGISTRY_PASS',path)
  }
})

test('R53-W5 registry: KOL orders and finance keep actions with common selectable fields',async({page})=>{
  test.skip(process.env.ERP_ORDER_FIELD_REGISTRY_LOCAL_PILOT!=='1','isolated registry pilot only')
  await page.setViewportSize({width:4200,height:1000})
  await loginThroughUi(page,syntheticUsers().authorized)
  for(const [path,number,note] of [
    ['/kol/orders?search=R53-W5-KOL','R53-W5-KOL','Synthetic KOL'],
    ['/accounting/order-costs?search=R53-W5-FIN','R53-W5-FIN','Synthetic FIN'],
  ]){
    await page.goto(path)
    const grid=page.getByTestId('erp-global-grid-v1')
    await expect(grid.getByText(number,{exact:true})).toBeVisible({timeout:15000})
    await grid.getByRole('button',{name:/列设置/}).click()
    const settings=page.getByTestId('grid-v2-settings')
    await settings.getByLabel('搜索字段').fill('of__orders__order_note')
    await expect(settings.getByRole('checkbox')).toHaveCount(1)
    await settings.getByRole('checkbox').check()
    const receipt=page.waitForResponse(r=>r.url().includes('order_fields=b1.')&&r.request().headers()['x-inertia-partial-data']==='orderFields')
    await settings.getByRole('button',{name:'保存设置'}).click()
    expect((await receipt).status()).toBe(200)
    await expect(grid.locator('.ag-cell[col-id="of__orders__order_note"]').filter({hasText:note})).toBeVisible({timeout:10000})
    if(path.startsWith('/accounting')){
      await expect(grid.getByRole('link',{name:'成本公式',exact:true})).toBeVisible()
      await grid.getByRole('button',{name:'订单事实',exact:true}).click()
      await expect(grid.getByRole('button',{name:'查看中',exact:true})).toBeVisible()
    }else await expect(grid.getByRole('link',{name:'查看',exact:true})).toBeVisible()
    console.log('R53_W5_REGISTRY_PASS',path)
  }
})

test('R53-W6 registry: procurement, warehouse shipping and narrow KOL logistics',async({page})=>{
  test.skip(process.env.ERP_ORDER_FIELD_REGISTRY_LOCAL_PILOT!=='1','isolated registry pilot only')
  await page.setViewportSize({width:4200,height:1000})
  await loginThroughUi(page,syntheticUsers().authorized)
  for(const [path,number,field,note] of [
    ['/orders/procurement?search=R53-W6-PROCUREMENT','R53-W6-PROCUREMENT','of__orders__order_note','Synthetic PROCUREMENT'],
    ['/inventory/us-la?shipment_q=R53-W6-WAREHOUSE','R53-W6-WAREHOUSE','of__orders__order_note','Synthetic WAREHOUSE'],
    ['/kol/logistics?search=R53-W6-KOL-LOGISTICS','R53-W6-KOL-LOGISTICS','of__shipments__service','Synthetic Service'],
  ]){
    await page.goto(path)
    if(path.startsWith('/inventory'))await page.getByRole('button',{name:'发货',exact:true}).click()
    const grid=page.locator('[data-testid="erp-global-grid-v1"]:visible')
    await expect(grid.getByText(number,{exact:true})).toBeVisible({timeout:15000})
    await grid.getByRole('button',{name:/列设置/}).click()
    const settings=page.getByTestId('grid-v2-settings')
    if(path.startsWith('/kol')){
      await settings.getByLabel('搜索字段').fill('of__order_addresses__phone')
      await expect(settings.getByRole('checkbox')).toHaveCount(0)
    }
    await settings.getByLabel('搜索字段').fill(field)
    await expect(settings.getByRole('checkbox')).toHaveCount(1)
    await settings.getByRole('checkbox').check()
    const receipt=page.waitForResponse(r=>r.url().includes('order_fields=b1.')&&r.request().headers()['x-inertia-partial-data']==='orderFields')
    await settings.getByRole('button',{name:'保存设置'}).click()
    const response=await receipt
    expect(response.status()).toBe(200)
    const projection=(await response.json()).props.orderFields
    expect(projection.selected).toContain(field)
    expect(Object.values(projection.values).some((row:any)=>row[field]===note)).toBe(true)
    await expect(grid.locator('.ag-cell[col-id="'+field+'"]').filter({hasText:note})).toBeVisible({timeout:10000})
    console.log('R53_W6_REGISTRY_PASS',path)
  }
})

test('R53-W8 external: dedicated procurement grid uses selectable fields and preserves receipt workflow',async({page})=>{
  test.skip(process.env.ERP_ORDER_FIELD_REGISTRY_LOCAL_PILOT!=='1','isolated registry pilot only')
  await page.setViewportSize({width:4200,height:1000})
  await loginThroughUi(page,syntheticUsers().authorized)
  await page.goto('/purchase/external?search=R53-W8-EXT')
  const grid=page.locator('[data-testid="erp-global-grid-v1"]:visible')
  await expect(grid.getByText('R53-W8-EXT',{exact:true})).toBeVisible({timeout:15000})
  await expect(grid.getByRole('link',{name:'\u67e5\u770b\u8ba2\u5355',exact:true})).toBeVisible()
  await expect(grid.getByRole('link',{name:'\u91c7\u8d2d\u8be6\u60c5',exact:true})).toBeVisible()
  await grid.getByRole('button',{name:/\u5217\u8bbe\u7f6e/}).click()
  const settings=page.getByTestId('grid-v2-settings')
  const field='of__orders__order_note'
  await settings.getByLabel('\u641c\u7d22\u5b57\u6bb5').fill(field)
  await settings.getByRole('checkbox').check()
  const receipt=page.waitForResponse(r=>r.url().includes('order_fields=b1.')&&r.request().headers()['x-inertia-partial-data']==='orderFields')
  await settings.getByRole('button',{name:'\u4fdd\u5b58\u8bbe\u7f6e'}).click()
  const response=await receipt
  expect(response.status()).toBe(200)
  const projection=(await response.json()).props.orderFields
  expect(projection.selected).toContain(field)
  expect(Object.values(projection.values).some((row:any)=>row[field]==='Synthetic external procurement note')).toBe(true)
  await expect(grid).toBeVisible({timeout:10000})
  await expect(grid.locator('.ag-cell[col-id="'+field+'"]').filter({hasText:'Synthetic external procurement note'})).toBeVisible({timeout:10000})
  await grid.getByRole('button',{name:'\u767b\u8bb0\u5230\u8d27',exact:true}).click()
  const form=page.getByTestId('external-grid-receipt')
  await expect(form.getByRole('button',{name:'\u786e\u8ba4\u5df2\u5230\u8d27',exact:true})).toBeVisible()
  await expect(form.getByLabel('\u5b9e\u9645\u5230\u8d27\u6570\u91cf E2E-SKU-0001')).toBeVisible()
  // Receipt form opens without mutating any purchase or provider state.
  console.log('R53_W8_EXTERNAL_GRID_PASS')
  await page.goto('/purchase?search=PO-R53-W8-EXT')
  const purchaseGrid=page.locator('[data-testid="erp-global-grid-v1"]:visible')
  await expect(purchaseGrid.getByText('PO-R53-W8-EXT',{exact:true})).toBeVisible({timeout:15000})
  await purchaseGrid.getByRole('button',{name:/列设置/}).click()
  const purchaseSettings=page.getByTestId('grid-v2-settings')
  await purchaseSettings.getByLabel('搜索字段').fill(field)
  await purchaseSettings.getByRole('checkbox').check()
  const purchaseReceipt=page.waitForResponse(r=>r.url().includes('order_fields=b1.')&&r.request().headers()['x-inertia-partial-data']==='orderFields')
  await purchaseSettings.getByRole('button',{name:'保存设置'}).click()
  const purchaseResponse=await purchaseReceipt
  expect(purchaseResponse.status()).toBe(200)
  const purchaseProjection=(await purchaseResponse.json()).props.orderFields
  expect(Object.values(purchaseProjection.values).some((row:any)=>row[field]==='Synthetic external procurement note')).toBe(true)
  await expect(purchaseGrid.locator('.ag-cell[col-id="'+field+'"]').filter({hasText:'Synthetic external procurement note'})).toBeVisible({timeout:10000})
  console.log('R53_W8_PURCHASE_GRID_PASS')

})

test('R53-W8B carrier: shipment ledger keeps order identity, selectable fields and evidence',async({page})=>{
  test.skip(process.env.ERP_ORDER_FIELD_REGISTRY_LOCAL_PILOT!=='1','isolated registry pilot only')
  await page.setViewportSize({width:4200,height:1000})
  await loginThroughUi(page,syntheticUsers().authorized)
  await page.goto('/logistics/carriers/DHL')
  const grid=page.locator('[data-testid="erp-global-grid-v1"]:visible')
  await expect(grid.getByText('R53-W8B-CARRIER',{exact:true})).toBeVisible({timeout:15000})
  await grid.getByRole('button',{name:/\u5217\u8bbe\u7f6e/}).click()
  const settings=page.getByTestId('grid-v2-settings')
  const field='of__orders__order_note'
  await settings.getByLabel('\u641c\u7d22\u5b57\u6bb5').fill(field)
  await settings.getByRole('checkbox').check()
  const receipt=page.waitForResponse(r=>r.url().includes('order_fields=b1.')&&r.request().headers()['x-inertia-partial-data']==='orderFields')
  await settings.getByRole('button',{name:'\u4fdd\u5b58\u8bbe\u7f6e'}).click()
  const response=await receipt
  expect(response.status()).toBe(200)
  const projection=(await response.json()).props.orderFields
  expect(Object.values(projection.values).some((row:any)=>row[field]==='Synthetic carrier ledger note')).toBe(true)
  await expect(grid.locator('.ag-cell[col-id="'+field+'"]').filter({hasText:'Synthetic carrier ledger note'})).toBeVisible({timeout:10000})
  const row=grid.locator('.ag-row').filter({hasText:'R53-W8B-CARRIER'})
  await row.getByRole('button',{name:'\u67e5\u770b\u51ed\u8bc1',exact:true}).click()
  await expect(page.getByTestId('carrier-ledger-evidence')).toContainText('R53-W8B-EVIDENCE')
  console.log('R53_W8B_CARRIER_LEDGER_PASS')
})


test('R53-W8D carrier index and sync run details plus master registry server queries',async({page})=>{
  test.skip(process.env.ERP_ORDER_FIELD_REGISTRY_LOCAL_PILOT!=='1','isolated registry pilot only')
  await page.setViewportSize({width:4200,height:1000})
  await loginThroughUi(page,syntheticUsers().authorized)
  await page.goto('/logistics/carriers')
  const grid=page.locator('[data-testid="erp-global-grid-v1"]:visible')
  await expect(grid.locator('a[href="/logistics/carriers/DHL"]').first()).toBeVisible({timeout:15000})
  await grid.locator('a[href="/logistics/carriers/DHL"]').first().click()
  await expect(page).toHaveURL(/logistics\/carriers\/DHL/)
  console.log('R53_W8D_CARRIER_INDEX_PASS')
  await page.goto('/sync/runs/1')
  await expect(grid.getByText('R53-W8D-REF',{exact:true})).toBeVisible({timeout:15000})
  await expect(grid.getByText(/Synthetic readback conflict/)).toBeVisible()
  console.log('R53_W8D_SYNC_RUN_PASS')
  await page.goto('/orders?search=R53-W8D-ORDER&per_page=20')
  await expect(grid.locator('.oms-ag-grid')).toHaveCSS('visibility','visible',{timeout:16000})
  await grid.getByRole('button',{name:/列设置/}).click()
  const settings=page.getByTestId('grid-v2-settings')
  const field='of__orders__currency'
  await settings.getByLabel('搜索字段').fill(field)
  await settings.getByRole('checkbox').check()
  await settings.getByRole('button',{name:'保存设置'}).click()
  const header=grid.locator('.ag-header-cell[role="columnheader"][col-id="'+field+'"]')
  await expect(header).toBeVisible({timeout:15000})
  const filter=grid.getByLabel('筛选列 订单币种',{exact:true})
  await filter.fill('EUR')
  await filter.press('Enter')
  await expect(page).toHaveURL(/grid_of__orders__currency=EUR/)
  await expect(grid.getByText('R53-W8D-ORDER-0',{exact:true})).toBeVisible({timeout:15000})
  await expect(grid.locator('.oms-server-pagination')).toContainText('共 1 条')
  await header.click()
  await expect(page).toHaveURL(/sort=of__orders__currency/)
  console.log('R53_F4_REGISTRY_QUERY_BROWSER_PASS')
})


test('R53-W8E company user subscriber grids preserve authority and legacy column preferences',async({page})=>{
  test.skip(process.env.ERP_ORDER_FIELD_REGISTRY_LOCAL_PILOT!=='1','isolated registry pilot only')
  await page.setViewportSize({width:2500,height:1000})
  await loginThroughUi(page,syntheticUsers().authorized)
  const grid=page.locator('[data-testid="erp-global-grid-v1"]:visible')
  await page.goto('/customers/companies?search=R53-W8E')
  await expect(grid.getByText('R53-W8E-Company',{exact:true})).toBeVisible({timeout:15000})
  await grid.getByText('R53-W8E-Company',{exact:true}).click()
  await expect(page).toHaveURL(/customers\/companies\/\d+/)
  console.log('R53_W8E_COMPANY_PASS')
  await page.goto('/settings/users')
  const self=grid.locator('.ag-row').filter({hasText:'E2E Authorized'})
  await expect(self.first()).toBeVisible({timeout:15000})
  const selfId=await self.first().getAttribute('row-id')
  const selfActions=grid.locator('.ag-row[row-id="'+selfId+'"]')
  await expect(selfActions.getByRole('button',{name:'停用',exact:true})).toBeDisabled()
  await expect(selfActions.getByRole('button',{name:'删除',exact:true})).toBeDisabled()
  console.log('R53_W8E_USER_SELF_GUARD_PASS')
  await page.goto('/marketing/subscribers?search=r53-w8e')
  await expect(grid.getByText('r53-w8e-000@example.test',{exact:true})).toBeVisible({timeout:15000})
  await expect(grid.locator('.ag-header-cell[role="columnheader"][col-id="name"]')).toHaveCount(0)
  const order=await grid.locator('.ag-header-cell[role="columnheader"]').evaluateAll(es=>es.map(e=>e.getAttribute('col-id')))
  expect(order.indexOf('provider')).toBeLessThan(order.indexOf('email'))
  await expect(grid.locator('.oms-server-pagination')).toContainText('52')
  // Navigate using actual shared pagination, not a direct URL.
  await grid.getByRole('button',{name:'下一页',exact:true}).click()
  await expect(grid.getByText('r53-w8e-051@example.test',{exact:true})).toBeVisible({timeout:15000})
  await expect(page).toHaveURL(/page=2/)
  console.log('R53_W8E_SUBSCRIBER_PAGINATION_PREF_PASS')
})


test('R53-W8F customer library and groups retain scoped preferences and group operations',async({page})=>{
  test.skip(process.env.ERP_ORDER_FIELD_REGISTRY_LOCAL_PILOT!=='1','isolated registry pilot only')
  await page.setViewportSize({width:3600,height:1000})
  await loginThroughUi(page,syntheticUsers().authorized)
  const grid=page.locator('[data-testid="erp-global-grid-v1"]:visible')
  await page.goto('/customers/library?search=R53-W8F')
  await expect(grid.getByText('R53-W8F-Customer',{exact:true})).toBeVisible({timeout:15000})
  await expect(grid.locator('.ag-header-cell[role="columnheader"][col-id="email"]')).toHaveCount(0)
  await expect(grid.locator('.ag-header-cell[role="columnheader"][col-id="phone"]')).toBeVisible()
  await expect(grid.getByRole('link',{name:'查看',exact:true})).toBeVisible()
  console.log('R53_W8F_CUSTOMER_LIBRARY_PASS')
  await page.goto('/customers/groups')
  await page.getByRole('link',{name:/R53-W8F-Group/}).click()
  await expect(page).toHaveURL(/group=manual/)
  await expect(grid.getByText('R53-W8F-Customer',{exact:true})).toBeVisible({timeout:15000})
  await expect(grid.locator('.ag-header-cell[role="columnheader"][col-id="email"]')).toHaveCount(0)
  await expect(grid.getByRole('button',{name:'移出分组',exact:true})).toBeVisible()
  // Confirm-only guard: dismiss without changing membership.
  page.once('dialog',dialog=>dialog.dismiss())
  await grid.getByRole('button',{name:'移出分组',exact:true}).click()
  await expect(grid.getByText('R53-W8F-Customer',{exact:true})).toBeVisible()
  console.log('R53_W8F_CUSTOMER_GROUP_PASS')
})


test('R53-W8G product evidence and SKU reconciliation keep original actions and F4 relation filter',async({page})=>{
  test.skip(process.env.ERP_ORDER_FIELD_REGISTRY_LOCAL_PILOT!=='1','isolated registry pilot only')
  await page.setViewportSize({width:2500,height:1000})
  await loginThroughUi(page,syntheticUsers().authorized)
  const grid=page.locator('[data-testid="erp-global-grid-v1"]:visible')
  await page.goto('/products/weight-evidence?search=R53-W8G-WEIGHT')
  await expect(grid.getByText('R53-W8G-WEIGHT',{exact:true})).toBeVisible({timeout:15000})
  await expect(grid.getByRole('button',{name:'采纳',exact:true})).toBeVisible()
  await grid.getByRole('button',{name:'拒绝',exact:true}).click()
  await expect(page.getByPlaceholder('拒绝原因（可选）')).toBeVisible()
  await page.getByRole('button',{name:'取消',exact:true}).click()
  console.log('R53_W8G_WEIGHT_EVIDENCE_PASS')
  await page.goto('/products/sku-aliases')
  await expect(grid.getByText('R53-W8G-ALIAS',{exact:true})).toBeVisible({timeout:15000})
  await grid.getByRole('button',{name:'删除',exact:true}).first().click()
  await expect(page.getByText('确认删除此 SKU 别名？删除后该别名 SKU 将不再解析到对应产品。')).toBeVisible()
  await page.getByRole('button',{name:'取消',exact:true}).click()
  await page.getByRole('button',{name:/待解析 SKU \(/}).click()
  await expect(grid.getByText('R53-W8G-UNKNOWN',{exact:true})).toBeVisible({timeout:15000})
  await grid.getByRole('button',{name:'解析',exact:true}).first().click()
  await expect(page.getByRole('heading',{name:'解析 SKU：R53-W8G-UNKNOWN'})).toBeVisible()
  await page.getByRole('button',{name:'取消',exact:true}).click()
  console.log('R53_W8G_SKU_ALIAS_RECONCILIATION_PASS')
  await page.goto('/orders?grid_of__order_addresses__city=R53-W8G-CITY&order_fields=of__order_addresses__city')
  await expect(grid.locator('.ag-row[role="row"]').first()).toBeVisible({timeout:15000})
  await expect(grid.locator('.oms-server-pagination')).toContainText('1')
  console.log('R53_F4_RELATION_FILTER_BROWSER_PASS')
  await page.context().clearCookies()
  await loginThroughUi(page,syntheticUsers().kolEmma)
  await page.goto('/products/weight-evidence?search=R53-W8G-WEIGHT')
  await expect(grid.getByText('R53-W8G-WEIGHT',{exact:true})).toBeVisible({timeout:15000})
  await expect(grid.getByRole('button',{name:'采纳',exact:true})).toHaveCount(0)
  await expect(grid.getByRole('button',{name:'拒绝',exact:true})).toHaveCount(0)
  await page.goto('/products/sku-aliases')
  await expect(grid.getByText('R53-W8G-ALIAS',{exact:true})).toBeVisible({timeout:15000})
  await expect(grid.getByRole('button',{name:'删除',exact:true})).toHaveCount(0)
  await page.getByRole('button',{name:/待解析 SKU \(/}).click()
  await expect(grid.getByText('R53-W8G-UNKNOWN',{exact:true})).toBeVisible({timeout:15000})
  await expect(grid.getByRole('button',{name:'解析',exact:true})).toHaveCount(0)
  await expect(grid.getByRole('button',{name:'忽略',exact:true})).toHaveCount(0)
  console.log('R53_W8G_READONLY_ROLE_PASS')
})


test('R53-W8H sync overview and KOL platform read-only route grids',async({page})=>{
  test.skip(process.env.ERP_ORDER_FIELD_REGISTRY_LOCAL_PILOT!=='1','isolated registry pilot only')
  await page.setViewportSize({width:2500,height:1000})
  await loginThroughUi(page,syntheticUsers().authorized)
  const grid=page.locator('[data-testid="erp-global-grid-v1"]:visible')
  await page.goto('/sync')
  await expect(grid).toHaveCount(2)
  await expect(grid.nth(0).getByRole('link',{name:'R53-W8H-MANUAL'})).toBeVisible({timeout:15000})
  await expect(grid.nth(1).getByRole('link',{name:'R53-W8H-AUTO'})).toBeVisible()
  await grid.nth(0).getByRole('link',{name:'R53-W8H-MANUAL'}).click()
  await expect(page).toHaveURL(/sync\/runs\/\d+/)
  console.log('R53_W8H_SYNC_OVERVIEW_PASS')
  await page.goto('/sync/kol')
  await expect(grid.getByText('Instagram',{exact:true})).toBeVisible({timeout:15000})
  await expect(grid.getByText('未配置',{exact:true}).first()).toBeVisible()
  console.log('R53_W8H_SYNC_KOL_PASS')
  await page.goto('/sync/warehouses')
  await expect(page.getByTestId('warehouse-sync-button-DE')).toBeDisabled()
  console.log('R53_W8H_DE_DISABLED_GATE_PASS')
})


test('R53-W8I factory assigned tasks and confirmed profit drilldown grids',async({page})=>{
  test.skip(process.env.ERP_ORDER_FIELD_REGISTRY_LOCAL_PILOT!=='1','isolated registry pilot only')
  await page.setViewportSize({width:2200,height:1000})
  await loginThroughUi(page,syntheticUsers().authorized)
  const grid=page.locator('[data-testid="erp-global-grid-v1"]:visible')
  await page.goto('/products/factory-parameters')
  await expect(grid.getByText('E2E-SKU-0001',{exact:true})).toBeVisible({timeout:15000})
  await expect(grid.getByText('R53-W8I-OTHER',{exact:true})).toHaveCount(0)
  await page.getByLabel('搜索指派产品').fill('not assigned')
  await expect(grid.getByText('E2E-SKU-0001',{exact:true})).toHaveCount(0)
  await page.getByLabel('搜索指派产品').fill('')
  await grid.getByRole('link',{name:'填写资料 →'}).click()
  await expect(page).toHaveURL(/products\/factory-parameters\/\d+/)
  console.log('R53_W8I_FACTORY_SCOPE_PASS')
  await page.goto('/accounting?product=R53-W8I-ITEM')
  await expect(grid).toHaveCount(3)
  await expect(grid.nth(0).getByRole('link',{name:'US',exact:true})).toBeVisible({timeout:15000})
  await expect(grid.nth(1).getByRole('link',{name:'R53-W8I-ITEM',exact:true})).toBeVisible()
  await expect(grid.nth(1).getByText('$100.00',{exact:true})).toBeVisible()
  await expect(grid.nth(1).getByText('$90.00',{exact:true})).toBeVisible()
  await grid.nth(1).getByRole('link',{name:'R53-W8I-ITEM',exact:true}).click()
  await expect(page).toHaveURL(/accounting\/order-costs\?.*product=R53-W8I-ITEM/)
  await expect(page).toHaveURL(/profit_status=confirmed/)
  console.log('R53_W8I_FINANCE_CONFIRMED_DRILLDOWN_PASS')
})


test('T0 workspace true KeepAlive three actual order pages', async ({page})=>{
  test.skip(process.env.ERP_WORKSPACE_KEEPALIVE_PILOT!=='1','isolated KeepAlive pilot only')
  await page.setViewportSize({width:1440,height:900})
  await loginThroughUi(page,syntheticUsers().authorized)
  const lifecycle:string[]=[]
  page.on('console',msg=>{if(msg.text().startsWith('PILOT_')) lifecycle.push(msg.text())})
  await page.goto('/orders')
  const paths=['/orders','/customers/orders','/kol/orders']
  const host=page.locator('[data-pilot-active]')
  await expect(host).toHaveAttribute('data-pilot-active','/orders')
  const tabs=page.locator('nav.erp-workspace-tabs')
  const grid=page.locator('#main-content [data-testid="erp-global-grid-v1"] .ag-root-wrapper')
  await expect(tabs).toBeVisible()
  await expect(grid).toBeVisible({timeout:20000})
  const register=async(path:string)=>{
    await expect(host).toHaveAttribute('data-pilot-active',path)
    await expect(grid).toBeVisible({timeout:20000})
    const key=path==='/orders'?'kind':'order_status'
    const value=path==='/orders'?'customer':path==='/customers/orders'?'pending_shipment':'completed'
    const select=path==='/orders'?'select[aria-label="订单类型"]':'select[aria-label="真实订单状态"]'
    await page.locator(select).selectOption(value)
    if(path!=='/orders') await page.locator('.mvp-toolbar button[type=submit]').click()
    await page.waitForURL(url=>url.searchParams.get(key)===value)
    await page.waitForTimeout(800)
    const scroll=await page.locator('#main-content .ag-body-horizontal-scroll-viewport').first().evaluate((el,path)=>{
      const max=el.scrollWidth-el.clientWidth
      el.scrollLeft=Math.min(max,path==='/orders'?220:path==='/customers/orders'?360:480)
      el.dispatchEvent(new Event('scroll',{bubbles:true}))
      return el.scrollLeft
    },path)
    expect(scroll).toBeGreaterThan(0)
    await page.waitForTimeout(300)
    await page.evaluate(state=>{const w=window as unknown as {pilotStates?:Record<string,typeof state>};w.pilotStates??={};w.pilotStates[state.path]=state},{path,key,value,select,scroll})
    console.log('PILOT_REGISTER',path,await host.getAttribute('data-pilot-cached'))
    await grid.evaluate((element,path)=>{
      const w=window as unknown as {pilotGrids?:Record<string,Element>}
      w.pilotGrids??={};w.pilotGrids[path]=element
    },path)
  }
  await register(paths[0])
  for(const path of paths.slice(1)){
    await page.locator('nav.shell-primary-nav a[href="'+path+'"]').click()
    await expect(page).toHaveURL(new RegExp(path+'(?:\\?|$)'))
    await register(path)
  }
  const requests:string[]=[]
  page.on('request',r=>{if(r.resourceType()==='document'||r.headers()['x-inertia'])requests.push(r.method()+' '+new URL(r.url()).pathname)})
  const metrics=await page.evaluate(async(paths)=>{
    const nodes=(window as unknown as {pilotGrids:Record<string,Element>}).pilotGrids
    const titles=['订单总表','客户订单','网红履约订单']
    const samples:number[]=[]
    let progressSeen=false
    const observer=new MutationObserver(()=>{if(document.querySelector('#nprogress'))progressSeen=true})
    observer.observe(document.documentElement,{childList:true,subtree:true})
    try{
      for(let i=0;i<100;i++){
        const path=paths[i%3], title=titles[i%3]
        const button=Array.from(document.querySelectorAll<HTMLButtonElement>('.erp-workspace-tab-open')).find(b=>b.textContent?.trim()===title)
        if(!button)throw Error('Missing tab '+path)
        const start=performance.now()
        button.click()
        await new Promise<void>((resolve,reject)=>{
          const tick=()=>{
            if(document.querySelector('#nprogress'))progressSeen=true
            const host=document.querySelector('[data-pilot-active]')
            const node=document.querySelector('#main-content [data-testid="erp-global-grid-v1"] .ag-root-wrapper')
            if(location.pathname===path && host?.getAttribute('data-pilot-active')===path && node===nodes[path] && node.getBoundingClientRect().width>0){
              samples.push(performance.now()-start);resolve();return
            }
            if(performance.now()-start>5000){reject(Error('No retained grid '+path));return}
            requestAnimationFrame(tick)
          }
          requestAnimationFrame(tick)
        })
      }
    }finally{observer.disconnect()}
    const sorted=samples.sort((a,b)=>a-b)
    return {switches:samples.length,progressSeen,paintP50:Math.round(sorted[49]),paintP95:Math.round(sorted[94]),paintMax:Math.round(sorted[99])}
  },paths)
  await page.waitForTimeout(650)
  expect(requests).toEqual([])
  expect(metrics.switches).toBe(100)
  expect(metrics.progressSeen).toBe(false)
  expect(lifecycle.filter(x=>x.startsWith('PILOT_MOUNT'))).toHaveLength(3)
  expect(lifecycle.filter(x=>x.startsWith('PILOT_UNMOUNT'))).toHaveLength(0)
  console.log('T0_KEEPALIVE_REAL_GRID_PASS',JSON.stringify({...metrics,documentOrInertiaRequests:requests.length,identicalGridNodes:true,mounts:3,unmounts:0}))
  for(const [i,path] of paths.entries()){
    const title=['订单总表','客户订单','网红履约订单'][i]
    await tabs.locator('.erp-workspace-tab-open').filter({hasText:title}).click()
    await expect(host).toHaveAttribute('data-pilot-active',path)
    await expect.poll(()=>page.evaluate(path=>{
      const state=(window as unknown as {pilotStates:Record<string,{key:string,value:string,select:string,scroll:number}>}).pilotStates[path]
      const left=document.querySelector('#main-content .ag-body-horizontal-scroll-viewport')?.scrollLeft
      return new URL(location.href).searchParams.get(state.key)===state.value
        && document.querySelector<HTMLSelectElement>('#main-content '+state.select)?.value===state.value
        && Math.abs((left??-1)-state.scroll)<=2
    },path),{timeout:5000,message:'independent filter and scroll '+path}).toBe(true)
  }
  expect(requests).toEqual([])
  console.log('T2_KEEPALIVE_INDEPENDENT_FILTER_SCROLL_PASS')
})


test('T4 expanded workspace admits audited ERP lists and preserves cross-module instances', async ({page})=>{
  test.skip(process.env.ERP_WORKSPACE_KEEPALIVE_EXPANDED!=='1','expanded isolated pilot only')
  test.setTimeout(180000)
  await page.setViewportSize({width:1440,height:900})
  await loginThroughUi(page,syntheticUsers().authorized)
  const catalogue=['/orders','/customers/orders','/kol/orders','/dashboard','/orders/collaboration','/orders/procurement','/customers','/customers/library','/customers/groups','/customers/companies','/products/list','/products/skus','/products/factory-parameters','/inventory','/inventory/list','/inventory/products','/inventory/overdue','/inventory/packaging','/accounting','/purchase','/purchase/orders','/kol','/kol/library','/kol/collaborations','/kol/commissions','/kol/payouts','/marketing','/marketing/subscribers','/logistics/awaiting-tracking','/logistics/exceptions','/logistics/review','/logistics/completed','/logistics/cancelled','/logistics/in-transit','/sync','/sync/kol','/sync/exports','/settings/changelog']
  const host=page.locator('[data-pilot-active]')
  const results:{path:string;pass:boolean;status:number|null;detail?:string}[]=[]
  for(const path of catalogue){
    let status:number|null=null
    try{
      const response=await page.goto(path,{waitUntil:'domcontentloaded'})
      status=response?.status()??null
      await expect(host).toHaveAttribute('data-pilot-active',path,{timeout:8000})
      await expect(page.locator('#main-content')).toHaveCount(1)
      await expect(page.locator('.authenticated-shell')).toHaveCount(1)
      results.push({path,pass:true,status})
    }catch(error){results.push({path,pass:false,status,detail:String(error).slice(0,240)})}
  }
  console.log('T4_ROUTE_RESULTS',JSON.stringify(results))
  // All routes must render the actual approved host, not just return HTTP 200.
  expect(results.filter(r=>!r.pass)).toEqual([])
  const warm=['/orders','/dashboard','/inventory','/accounting','/kol','/marketing','/sync']
  await page.goto(warm[0])
  const labels:Record<string,string>={}
  const record=async(path:string)=>{
    await expect(host).toHaveAttribute('data-pilot-active',path,{timeout:15000})
    const label=await page.locator('.erp-workspace-tab-open[aria-current="page"]').innerText()
    labels[path]=label
    await page.waitForTimeout(250)
    await page.locator('#main-content').evaluate((el,path)=>{
      const w=window as unknown as {pilotNodes?:Record<string,Element|null>}
      w.pilotNodes??={};w.pilotNodes[path]=el.firstElementChild
    },path)
  }
  await record(warm[0])
  for(const path of warm.slice(1)){
    await page.locator('nav.shell-primary-nav a[href="'+path+'"]').first().click()
    await record(path)
  }
  const requests:string[]=[]
  page.on('request',r=>{if(r.resourceType()==='document'||r.headers()['x-inertia'])requests.push(r.method()+' '+new URL(r.url()).pathname)})
  for(let i=0;i<21;i++){
    const path=warm[i%warm.length]
    await page.locator('.erp-workspace-tab-open').filter({hasText:labels[path]}).first().click()
    await expect(host).toHaveAttribute('data-pilot-active',path)
    await expect.poll(()=>page.locator('#main-content').evaluate((el,path)=>{
      return el.firstElementChild===(window as unknown as {pilotNodes:Record<string,Element>}).pilotNodes[path]
    },path)).toBe(true)
  }
  expect(requests).toEqual([])
  console.log('T4_CROSS_MODULE_KEEPALIVE_PASS',JSON.stringify({routes:results.length,warmRoutes:warm.length,switches:21,requests:requests.length}))
})


test('T4B complex warehouse and operational pages retain route-specific instances', async ({page})=>{
  test.skip(process.env.ERP_WORKSPACE_KEEPALIVE_EXPANDED!=='1','expanded isolated pilot only')
  test.setTimeout(200000)
  await page.setViewportSize({width:1440,height:900})
  await loginThroughUi(page,syntheticUsers().authorized)
  const paths=['/logistics/china',...['review','stockout','pending','frozen','outsource','today-4px','today-weship','exceptions','today','all'].map(v=>'/logistics/china?view='+v),'/logistics/oversea',...['us-ny','us-moreplus','us-3sm','de-tianyun','ca'].map(v=>'/logistics/oversea/'+v),'/logistics/wait-stock','/purchase/external','/sync/warehouses','/sync/orders','/marketing/emails','/orders/archive','/products','/products/sku-aliases','/products/weight-evidence','/accounting/order-costs','/logistics/carriers','/logistics/rates','/logistics/tingon','/kol/affiliatewp','/marketing/traffic','/guides','/guides/videos','/guides/manuals','/settings/users']
  const host=page.locator('[data-pilot-active]')
  const results:{path:string;pass:boolean;status:number|null;detail?:string}[]=[]
  for(const path of paths){
    let status:number|null=null
    try{
      const response=await page.goto(path,{waitUntil:'domcontentloaded'})
      status=response?.status()??null
      await expect(host).toHaveAttribute('data-pilot-active',path,{timeout:5000})
      await expect(page.locator('#main-content')).toHaveCount(1)
      await expect(page.locator('.authenticated-shell')).toHaveCount(1)
      results.push({path,pass:true,status})
    }catch(error){results.push({path,pass:false,status,detail:String(error).slice(0,260)})}
  }
  console.log('T4B_ROUTE_RESULTS',JSON.stringify(results))
  expect(results.filter(r=>!r.pass)).toEqual([])
  // Load each via actual Inertia navigation rather than a browser document GET.
  // Use existing sidebar and domestic view links; no business mutation.
  await page.goto('/logistics/china?view=pending')
  await expect(host).toHaveAttribute('data-pilot-active','/logistics/china?view=pending')
  const warm=['/logistics/china?view=pending','/logistics/china?view=review','/logistics/oversea','/logistics/wait-stock','/sync/warehouses']
  const labels:Record<string,string>={}
  const record=async(path:string)=>{
    await expect(host).toHaveAttribute('data-pilot-active',path,{timeout:15000})
    await page.waitForTimeout(500)
    labels[path]=await page.locator('.erp-workspace-tab-open[aria-current="page"]').innerText()
    await page.locator('#main-content').evaluate((el,path)=>{
      const w=window as unknown as {pilotNodes?:Record<string,Element|null>}
      w.pilotNodes??={};w.pilotNodes[path]=el.firstElementChild
    },path)
  }
  await record(warm[0])
  // DOM UI link if present; use the real Inertia router for paths without sidebar entries.
  for(const path of warm.slice(1)){
    if(path==='/logistics/china?view=review'){
      await page.locator('nav[aria-label="国内发货业务视图"] button').filter({hasText:'待审核'}).first().click()
    }else{
      if(path==='/sync/warehouses'){
        await page.locator('nav.shell-primary-nav a[href="/sync"]').first().click()
        await expect(host).toHaveAttribute('data-pilot-active','/sync')
      }
      const link=page.locator('nav.shell-primary-nav a[href="'+path+'"]').first()
      await expect(link).toBeAttached({timeout:5000})
      await link.click()
    }
    await record(path)
  }
  const requests:string[]=[]
  page.on('request',r=>{if(r.resourceType()==='document'||r.headers()['x-inertia'])requests.push(r.method()+' '+new URL(r.url()).pathname)})
  for(let i=0;i<20;i++){
    const path=warm[i%warm.length]
    await page.locator('.erp-workspace-tab-open').filter({hasText:labels[path]}).first().click()
    await expect(host).toHaveAttribute('data-pilot-active',path)
    await expect.poll(()=>page.locator('#main-content').evaluate((el,path)=>el.firstElementChild===(window as unknown as {pilotNodes:Record<string,Element>}).pilotNodes[path],path)).toBe(true)
  }
  expect(requests).toEqual([])
  console.log('T4B_COMPLEX_KEEPALIVE_PASS',JSON.stringify({routes:results.length,switches:20,requests:requests.length}))
  // A normal, non-retained editor must not discard the warm workspace.
  const path=warm[0]
  await page.locator('.erp-workspace-tab-open').filter({hasText:labels[path]}).first().click()
  await expect(host).toHaveAttribute('data-pilot-active',path)
  // Navigate to the existing customer-order creation screen via UI.
  await page.locator('nav.shell-primary-nav a[href="/orders"]').first().click()
  await expect(host).toHaveAttribute('data-pilot-active','/orders')
  await page.locator('nav.shell-primary-nav a[href="/customers/orders"]').first().click()
  await expect(host).toHaveAttribute('data-pilot-active','/customers/orders')
  const orderGrid=page.locator('#main-content')
  await orderGrid.evaluate(el=>{(window as unknown as {customerNode:Element|null}).customerNode=el.firstElementChild})
  const create=page.locator('a[href="/customers/orders/create"]').first()
  await create.click()
  await expect(host).toHaveAttribute('data-pilot-active','/customers/orders/create')
  await expect(page.locator('.authenticated-shell')).toHaveCount(1)
  const beforeReturn=requests.length
  await page.locator('.erp-workspace-tab-open').filter({hasText:'客户订单'}).filter({hasNotText:'新增'}).first().click()
  await expect(host).toHaveAttribute('data-pilot-active','/customers/orders')
  await expect.poll(()=>orderGrid.evaluate(el=>el.firstElementChild===(window as unknown as {customerNode:Element|null}).customerNode)).toBe(true)
  expect(requests.length).toBe(beforeReturn)
  console.log('T4B_TRANSIENT_FORM_PRESERVES_WARM_PAGE_PASS')

})


test('V3 workspace persists three personal pins across fresh browser sessions',async({browser,page})=>{
  await loginThroughUi(page,syntheticUsers().authorized)
  const nav=page.locator('nav.erp-workspace-tabs')
  const pinned=()=>nav.locator('.erp-workspace-tab:has(.erp-workspace-tab-pin.is-pinned) .erp-workspace-tab-open')
  const key='/ui/preferences/workspace.tabs.v3'
  const pin=async(path:string)=>{
    await page.locator('nav.shell-primary-nav a[href="'+path+'"]').first().click()
    await expect(page).toHaveURL(new RegExp(path+'$'))
    const row=nav.locator('.erp-workspace-tab.is-active')
    await expect(row).toBeVisible()
    await row.locator('.erp-workspace-tab-pin').click()
  }
  for(const path of ['/orders','/customers/orders','/kol/orders'])await pin(path)
  await expect(pinned()).toHaveCount(3)
  // Move the oldest pin to the far right. Its age must not follow position.
  const rowFor=(path:string)=>nav.locator('.erp-workspace-tab[data-workspace-key="'+path+'"]')
  const requests:string[]=[]
  page.on('request',r=>{if(r.resourceType()==='document'||r.headers()['x-inertia'])requests.push(r.url())})
  const beforeUrl=page.url()
  await rowFor('/orders').locator('.erp-workspace-tab-open').dragTo(rowFor('/kol/orders'))
  const keys=()=>nav.locator('.erp-workspace-tab:has(.is-pinned)').evaluateAll(rows=>rows.map(row=>row.getAttribute('data-workspace-key')))
  await expect.poll(keys).toEqual(['/customers/orders','/kol/orders','/orders'])
  expect(page.url()).toBe(beforeUrl)
  expect(requests).toEqual([])
  await expect.poll(async()=>{
    const data=await (await page.request.get(key)).json()
    return data.value.tabs.filter((t:{pinned:boolean})=>t.pinned).map((t:{href:string;pinOrder:number})=>[t.href,t.pinOrder])
  }).toEqual([['/customers/orders',2],['/kol/orders',3],['/orders',1]])
  const names=await pinned().allTextContents()
  await expect(nav.locator('.erp-workspace-tab').nth(0).locator('.is-pinned')).toHaveCount(1)
  await expect(nav.locator('.erp-workspace-tab').nth(2).locator('.is-pinned')).toHaveCount(1)
  await expect(nav.locator('.erp-workspace-tab:has(.is-pinned) .erp-workspace-tab-close[disabled]')).toHaveCount(3)
  await expect.poll(async()=>{
    const data=await (await page.request.get(key)).json()
    return {pins:data.value?.tabs?.filter((t:{pinned:boolean})=>t.pinned).length,active:data.value?.active}
  }).toEqual({pins:3,active:'/kol/orders'})
  const fresh=await browser.newContext()
  try{
    const p=await fresh.newPage()
    await p.goto('/login')
    const creds=syntheticUsers().authorized
    await p.getByLabel('邮箱').fill(creds.email)
    await p.locator('input[name="password"]').fill(creds.password)
    await Promise.all([p.waitForURL(url=>url.pathname==='/kol/orders'),p.getByRole('button',{name:'登录系统'}).click()])
    const nav2=p.locator('nav.erp-workspace-tabs')
    await expect(nav2.locator('.erp-workspace-tab-pin.is-pinned')).toHaveCount(3)
    expect(await nav2.locator('.erp-workspace-tab:has(.is-pinned) .erp-workspace-tab-open').allTextContents()).toEqual(names)
    // The fourth pin releases the original oldest, despite drag and new session.
    await nav2.locator('[data-workspace-key="/dashboard"] .erp-workspace-tab-pin').click()
    await expect(nav2.locator('[data-workspace-key="/orders"] .erp-workspace-tab-pin')).not.toHaveClass(/is-pinned/)
    await expect(nav2.locator('[data-workspace-key="/orders"]')).toHaveCount(1)
    await expect(nav2.locator('.erp-workspace-tab-pin.is-pinned')).toHaveCount(3)
    await expect.poll(async()=>{
      const data=await (await p.request.get(key)).json()
      return data.value?.tabs?.filter((t:{pinned:boolean})=>t.pinned).map((t:{href:string})=>t.href)
    }).toEqual(['/customers/orders','/kol/orders','/dashboard'])
    // Move normal entries left/right, verify no navigation and save order.
    await p.locator('nav.shell-primary-nav a[href="/inventory"]').first().click()
    await expect(p).toHaveURL(/\/inventory$/)
    await nav2.locator('[data-workspace-key="/inventory"] .erp-workspace-tab-open').dragTo(nav2.locator('[data-workspace-key="/orders"]'))
    await expect.poll(async()=>{
      const data=await (await p.request.get(key)).json()
      return data.value.tabs.filter((t:{pinned:boolean})=>!t.pinned).map((t:{href:string})=>t.href)
    }).toEqual(['/inventory','/orders'])
    await expect(p).toHaveURL(/\/inventory$/)
    await nav2.locator('[data-workspace-key="/kol/orders"] .erp-workspace-tab-pin').click()
    await expect.poll(async()=>{
      const data=await (await p.request.get(key)).json()
      return data.value?.tabs?.filter((t:{pinned:boolean})=>t.pinned).length
    }).toBe(2)
    const other=await browser.newContext()
    try{
      const q=await other.newPage()
      await loginThroughUi(q,syntheticUsers().logisticsOperator)
      await expect(q.locator('nav.erp-workspace-tabs')).toBeVisible()
      await expect(q.locator('.erp-workspace-tab-pin.is-pinned')).toHaveCount(0)
      const result=await (await q.request.get(key)).json()
      expect(result.value?.tabs?.filter((t:{pinned:boolean})=>t.pinned)??[]).toEqual([])
    }finally{await other.close()}
  }finally{await fresh.close()}
  console.log('V3_ACCOUNT_WORKSPACE_BROWSER_PASS',JSON.stringify({pins:3,crossBrowserRestore:true,lastPage:'/kol/orders',unpinPersisted:true,otherAccountIsolated:true,pinnedDrag:true,normalDrag:true,oldestPinAutoReleased:true}))
})

test('Grid V2 product preferences migrate and persist exact fixed identities across browser sessions',async({browser,page})=>{
  const ns='grid.products.global.v1', path='/ui/preferences/'+ns
  await page.setViewportSize({width:1450,height:900})
  await loginThroughUi(page,syntheticUsers().authorized)
  // Seed the real account endpoint in the disposable SQLite environment.
  const legacy=await page.evaluate(async path=>{
    const token=decodeURIComponent(document.cookie.split('; ').find(c=>c.startsWith('XSRF-TOKEN='))?.split('=').slice(1).join('=')??'')
    const prior=await (await fetch(path,{headers:{Accept:'application/json'}})).json()
    const ids=['status','sku','cnf','material_name','has_liquid','name','image_url','woo_url','units_per_carton','packaging_dimensions','weight_kg','regular_price','sale_price','available_stock','gtin','barcode_69','label_description','dimensions_cm','shipping_weight_kg','standard_production_cost','standard_packaging_cost','cost_currency','unit','source','parameter_status','parameter_review_status','parameter_assigned_user_id','material','net_weight_kg','color_box_gross_kg','courier_gross_kg','package_dimensions','package_volume_l','carton_dimensions','carton_gross_weight_kg','accessories_count','accessories_summary','actions']
    const visible=new Set(['status','sku','name','barcode_69','actions'])
    const value={version:1,columns:ids.map(colId=>({colId,hide:!visible.has(colId),width:144,sort:null})),pinnedLeft:2,pinnedRight:1,density:'compact',pageSize:50}
    const response=await fetch(path,{method:'PUT',headers:{Accept:'application/json','Content-Type':'application/json','X-XSRF-TOKEN':token},body:JSON.stringify({value,baseRevision:prior.revision})})
    return {status:response.status,value}
  },path)
  expect(legacy.status).toBe(200)
  const open=async(p:typeof page)=>{
    await p.goto('/products/list?global_grid=1',{waitUntil:'domcontentloaded'})
    const grid=p.getByTestId('erp-global-grid-v1')
    await expect(grid.locator('.oms-ag-grid')).toHaveCSS('visibility','visible',{timeout:20000})
    return grid
  }
  const assertPins=async(grid:ReturnType<typeof page.getByTestId>)=>{
    const readPins=async()=>grid.locator('.ag-header-cell[col-id]').evaluateAll(nodes=>nodes.map(n=>({
      id:n.getAttribute('col-id'), cls:n.className, parent:n.parentElement?.parentElement?.className,
      left:!!n.closest('.ag-grid-pinned-left-cells'),right:!!n.closest('.ag-grid-pinned-right-cells'),
    })))
    try{
      await expect.poll(async()=> (await readPins()).filter(n=>n.left).map(n=>n.id),{timeout:10000}).toEqual(['status','sku'])
      await expect.poll(async()=> (await readPins()).filter(n=>n.right).map(n=>n.id)).toEqual(['actions'])
    }catch(error){console.log('GRID_V2_SYNTHETIC_PIN_DIAGNOSTIC',JSON.stringify(await readPins()),await grid.locator('.oms-toolbar').innerText());throw error}
  }
  const grid=await open(page)
  await assertPins(grid)
  await grid.getByRole('button',{name:'⚙ 列设置'}).click()
  await expect(grid.getByLabel('显示69码',{exact:true})).toBeChecked()
  await expect(grid.getByLabel('显示品牌',{exact:true})).not.toBeChecked()
  await expect(grid.getByLabel('显示状态',{exact:true})).toBeDisabled()
  await grid.getByRole('button',{name:'关闭列设置'}).click()
  const read=async(p:typeof page)=>p.evaluate(async path=>(await (await fetch(path,{headers:{Accept:'application/json'}})).json()),path)
  await expect.poll(async()=> (await read(page)).value?.fixedLeftIds).toEqual(['status','sku'])
  const migrated=await read(page)
  expect(migrated.value.fixedRightIds).toEqual(['actions'])
  expect(migrated.value.columns).toEqual(legacy.value.columns)
  await page.setViewportSize({width:900,height:900})
  await assertPins(grid)
  await page.evaluate(()=>localStorage.clear())
  const reopened=await open(page)
  await assertPins(reopened)
  await reopened.getByRole('button',{name:'⚙ 列设置'}).click()
  await expect(reopened.getByLabel('显示69码',{exact:true})).toBeChecked()
  await reopened.getByRole('button',{name:'关闭列设置'}).click()
  const fresh=await browser.newContext({viewport:{width:1450,height:900}})
  try{
    const other=await fresh.newPage()
    await loginThroughUi(other,syntheticUsers().authorized)
    const otherGrid=await open(other)
    await assertPins(otherGrid)
    await otherGrid.getByRole('button',{name:'⚙ 列设置'}).click()
    await expect(otherGrid.getByLabel('显示69码',{exact:true})).toBeChecked()
    expect((await read(other)).value).toEqual(migrated.value)
    await otherGrid.getByRole('button',{name:'关闭列设置'}).click()
  } finally {await fresh.close()}
  console.log('GRID_V2_PRODUCT_REAL_BROWSER_MIGRATION_AND_CROSS_DEVICE_PASS')
})

test('Grid V2 product preferences refuse ambiguous legacy migration and keep the original account row',async({page})=>{
  const path='/ui/preferences/grid.products.global.v1'
  await page.setViewportSize({width:1450,height:900})
  await loginThroughUi(page,syntheticUsers().kolManager)
  // Simulate an old visible field removed from today's authorized catalog.
  // This is a separate disposable test account record, never production data.
  const seeded=await page.evaluate(async path=>{
    const token=decodeURIComponent(document.cookie.split('; ').find(c=>c.startsWith('XSRF-TOKEN='))?.split('=').slice(1).join('=')??'')
    const before=await (await fetch(path,{headers:{Accept:'application/json'}})).json()
    const ids=['old_removed_visible','status','sku','name','barcode_69','actions']
    const value={version:1,columns:ids.map(colId=>({colId,hide:false,width:144,sort:null})),pinnedLeft:2,pinnedRight:1,density:'compact',pageSize:50}
    const r=await fetch(path,{method:'PUT',headers:{Accept:'application/json','Content-Type':'application/json','X-XSRF-TOKEN':token},body:JSON.stringify({value,baseRevision:before.revision})})
    return {status:r.status,...await r.json()}
  },path)
  expect(seeded.status).toBe(200)
  let writes=0
  page.on('request',req=>{if(req.url().endsWith(path)&&req.method()==='PUT')writes++})
  await page.goto('/products/list?global_grid=1',{waitUntil:'domcontentloaded'})
  const grid=page.getByTestId('erp-global-grid-v1')
  await expect(grid.locator('.oms-ag-grid')).toHaveCSS('visibility','visible',{timeout:20000})
  await expect(grid.getByText('历史固定列待核验 · 原配置未覆盖')).toBeVisible()
  await expect(grid.getByRole('button',{name:'⚙ 列设置'})).toBeDisabled()
  await expect(grid.locator('.ag-header-cell[col-id="status"]')).toBeVisible()
  await expect(grid.locator('.ag-header-cell[col-id="sku"]')).toBeVisible()
  const readback=await page.evaluate(async path=>(await (await fetch(path,{headers:{Accept:'application/json'}})).json()),path)
  expect(readback.revision).toBe(seeded.revision)
  expect(readback.value).toEqual(seeded.value)
  expect(writes).toBe(0)
  console.log('GRID_V2_AMBIGUOUS_REAL_BROWSER_FAIL_CLOSED_PASS')
})

test('Domestic barcode69 optional product field copies exact value and preserves existing pins',async({page,context})=>{
  await page.setViewportSize({width:3200,height:1000})
  await context.grantPermissions(['clipboard-read','clipboard-write'])
  await loginThroughUi(page,syntheticUsers().logisticsOperator)
  const path='/ui/preferences/grid.logistics.domestic.pending.global.v1'
  const seed=await page.evaluate(async path=>{
    const token=decodeURIComponent(document.cookie.split('; ').find(c=>c.startsWith('XSRF-TOKEN='))?.split('=').slice(1).join('=')??'')
    const before=await (await fetch(path,{headers:{Accept:'application/json'}})).json()
    const value={version:1,columns:['line','order','status','warehouse_route','sku','quantity','actions'].map(colId=>({colId,hide:false,width:175,sort:null})),pinnedLeft:1,pinnedRight:1,fixedLeftIds:['line'],fixedRightIds:['actions'],density:'compact',pageSize:50}
    const res=await fetch(path,{method:'PUT',headers:{Accept:'application/json','Content-Type':'application/json','X-XSRF-TOKEN':token},body:JSON.stringify({value,baseRevision:before.revision})})
    return res.status
  },path)
  expect(seed).toBe(200)
  const open=async()=>{
    await page.goto('/logistics/china?view=pending&global_grid=1',{waitUntil:'domcontentloaded'})
    const grid=page.getByTestId('erp-global-grid-v1')
    await expect(grid.locator('.oms-ag-grid')).toHaveCSS('visibility','visible',{timeout:20000})
    return grid
  }
  const grid=await open()
  const pins=async()=>grid.locator('.ag-header-cell[col-id]').evaluateAll(nodes=>({
    left:[...new Set(nodes.filter(n=>!!n.closest('.ag-grid-pinned-left-cells')).map(n=>n.getAttribute('col-id')))],
    right:[...new Set(nodes.filter(n=>!!n.closest('.ag-grid-pinned-right-cells')).map(n=>n.getAttribute('col-id')))]
  }))
  const before=await pins()
  expect(before).toEqual({left:['line'],right:['actions']})
  await expect(grid.locator('.ag-header-cell[col-id="barcode_69"]')).toHaveCount(0)
  await grid.getByRole('button',{name:'⚙ 列设置'}).click()
  const dialog=page.getByTestId('grid-v2-settings')
  const group=dialog.locator('.grid-v2-group').filter({has:page.getByText('商品信息',{exact:true})})
  const checkbox=group.getByRole('checkbox',{name:'69码',exact:true})
  await expect(checkbox).not.toBeChecked()
  await checkbox.check()
  await dialog.getByRole('button',{name:'保存设置'}).click()
  const barcode=grid.locator('.ag-cell[col-id="barcode_69"]').filter({hasText:'0697729139053'}).first()
  await expect(barcode).toBeVisible()
  await expect(barcode).toHaveText('0697729139053')
  await barcode.dblclick()
  await expect.poll(async()=>await page.evaluate(()=>navigator.clipboard.readText())).toBe('0697729139053')
  expect(await pins()).toEqual(before)
  await expect.poll(async()=>page.evaluate(async path=>(await (await fetch(path,{headers:{Accept:'application/json'}})).json()).value?.columns?.find((c:any)=>c.colId==='barcode_69')?.hide,path)).toBe(false)
  const reopened=await open()
  await expect(reopened.locator('.ag-cell[col-id="barcode_69"]').filter({hasText:'0697729139053'}).first()).toBeVisible()
  expect(await pins()).toEqual(before)
  console.log('DOMESTIC_BARCODE69_DEFAULT_HIDDEN_COPY_PERSIST_FIXED_PINS_PASS')
})


test('Grid V2.1 domestic preferences survive a fresh session and preserve pinned identities',async({page,browser})=>{
  const route='/logistics/china?view=pending&global_grid=1'
  const pref='/ui/preferences/grid.logistics.domestic.pending.global.v1'
  await page.setViewportSize({width:1440,height:900})
  await loginThroughUi(page,syntheticUsers().logisticsOperator)
  const seed=await page.evaluate(async path=>{
    const token=decodeURIComponent(document.cookie.split('; ').find(c=>c.startsWith('XSRF-TOKEN='))?.split('=').slice(1).join('=')??'')
    const before=await (await fetch(path,{headers:{Accept:'application/json'}})).json()
    const value={version:1,columns:['line','order','status','warehouse_route','sku','quantity','actions'].map(colId=>({colId,hide:false,width:175,sort:null})),pinnedLeft:1,pinnedRight:1,fixedLeftIds:['line'],fixedRightIds:['actions'],density:'compact',pageSize:50}
    const r=await fetch(path,{method:'PUT',headers:{Accept:'application/json','Content-Type':'application/json','X-XSRF-TOKEN':token},body:JSON.stringify({value,baseRevision:before.revision})})
    return r.status
  },pref)
  expect(seed).toBe(200)
  const open=async (p:typeof page)=>{
    await p.goto(route,{waitUntil:'domcontentloaded'})
    const grid=p.getByTestId('erp-global-grid-v1')
    await expect(grid.locator('.oms-ag-grid')).toHaveCSS('visibility','visible',{timeout:20000})
    await grid.getByRole('button',{name:'⚙ 列设置'}).click()
    const dialog=p.getByTestId('grid-v2-settings')
    await expect(dialog).toBeVisible()
    return {dialog,grid}
  }
  const read=async(p:typeof page)=>p.evaluate(async path=>(await(await fetch(path,{headers:{Accept:'application/json'}})).json()).value,pref)
  const {dialog,grid}=await open(page)
  const choice=dialog.getByRole('checkbox',{name:'填写物流',exact:true})
  await expect(choice).toBeChecked()
  await choice.uncheck()
  await dialog.getByRole('button',{name:'保存设置'}).click()
  await expect.poll(async()=> (await read(page))?.actionChoices?.find((x:{id:string;visible:boolean})=>x.id==='fill_logistics')?.visible).toBe(false)
  expect((await read(page)).fixedLeftIds).toEqual(['line'])
  expect((await read(page)).fixedRightIds).toEqual(['actions'])
  const cells=grid.locator('.ag-cell[col-id="actions"]')
  await expect(cells.first()).toBeVisible()
  const menu=cells.getByRole('button',{name:'操作',exact:true}).first()
  if(await menu.count()){
    await menu.click()
    await expect(page.getByRole('button',{name:'填写物流',exact:true})).toHaveCount(0)
    await page.keyboard.press('Escape')
  }else await expect(cells.getByRole('button',{name:'填写物流',exact:true})).toHaveCount(0)
  await grid.getByRole('button',{name:'⚙ 列设置'}).click()
  await dialog.getByRole('checkbox',{name:'操作',exact:true}).uncheck()
  await expect(dialog.getByRole('checkbox',{name:'填写物流',exact:true})).toBeDisabled()
  await dialog.getByRole('button',{name:'保存设置'}).click()
  await expect.poll(async()=> (await read(page))?.columns?.find((x:{colId:string;hide:boolean})=>x.colId==='actions')?.hide).toBe(true)
  await expect(grid.locator('.ag-header-cell[col-id="actions"]')).toHaveCount(0)
  expect((await read(page)).fixedRightIds).toEqual(['actions'])
  await grid.getByRole('button',{name:'⚙ 列设置'}).click()
  await dialog.getByRole('checkbox',{name:'操作',exact:true}).check()
  await expect(dialog.getByRole('checkbox',{name:'填写物流',exact:true})).not.toBeChecked()
  await dialog.getByRole('button',{name:'保存设置'}).click()
  await expect.poll(async()=> (await read(page))?.columns?.find((x:{colId:string;hide:boolean})=>x.colId==='actions')?.hide).toBe(false)
  const peer=await browser.newContext({viewport:{width:680,height:900}})
  try{
    const same=await peer.newPage()
    await loginThroughUi(same,syntheticUsers().logisticsOperator)
    const fresh=await open(same)
    await expect(fresh.dialog.getByRole('checkbox',{name:'填写物流',exact:true})).not.toBeChecked()
    expect((await read(same)).fixedRightIds).toEqual(['actions'])
    await fresh.dialog.getByRole('checkbox',{name:'填写物流',exact:true}).check()
    await fresh.dialog.locator('footer').getByRole('button',{name:'取消',exact:true}).click()
    expect((await read(same)).actionChoices.find((x:{id:string;visible:boolean})=>x.id==='fill_logistics')?.visible).toBe(false)
  }finally{await peer.close()}
  console.log('GRID_V21_DOMESTIC_REAL_BROWSER_ACTION_PIN_AND_SESSION_PASS')
})
