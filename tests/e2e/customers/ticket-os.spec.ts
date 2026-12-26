import { expect, test } from '@playwright/test';
import { loginThroughUi, syntheticUsers, authenticateUnauthorizedThroughFortify } from '../support/auth-helpers';
import { installBrowserGuards } from '../support/browser-guards';

test.skip(process.env.BYL_E2E_SUITE !== 'ticket-os', 'Dedicated opt-in Ticket OS workspace suite.');

test('Ticket OS creates, diagnoses, updates and reloads a real local support ticket', async ({ context, page }) => {
    const guard = await installBrowserGuards(context, page);
    await loginThroughUi(page, syntheticUsers().authorized);
    await page.goto('/ticket-os');
    await expect(page.getByRole('heading', { name: '全部工单', exact: true })).toBeVisible();
    await page.getByRole('button', { name: '新建工单', exact: true }).click();
    await page.getByLabel('主题', { exact: true }).fill('E2E synthetic complaint');
    await page.getByLabel('搜索关联订单',{exact:true}).fill('TICKET-E2E-ORDER');
    await page.getByRole('button',{name:'搜索',exact:true}).first().click();
    await page.getByRole('button',{name:'选择',exact:true}).click();
    await page.getByLabel('客户反馈与处理描述').fill('Synthetic failure');
    await page.getByRole('button', { name: '保存工单', exact: true }).click();
    await expect(page).toHaveURL(/\/ticket-os\/\d+$/u);
    await expect(page.getByRole('heading', { name: 'E2E synthetic complaint', exact: true })).toBeVisible();
    await page.getByLabel('问题分类').selectOption('function');
    await page.getByLabel('故障现象').fill('Synthetic malfunction');
    await page.getByLabel('根因').fill('Synthetic inspection finding');
    await page.getByLabel('责任方').selectOption('factory');
    await page.getByLabel('证据编号或说明').fill('TEST-EVIDENCE-01');
    await page.getByRole('button', { name: '登记归因记录' }).click();
    await expect(page.getByText('Synthetic malfunction', { exact: true })).toBeVisible();
    await page.getByPlaceholder('仅限 ERP 内部处理记录').fill('Synthetic internal note');
    await page.getByRole('button', { name: '添加备注' }).click();
    await expect(page.getByText('Synthetic internal note', { exact: true })).toBeVisible();
    await page.getByLabel('状态', { exact: true }).selectOption('resolved');
    await page.getByRole('button', { name: '保存工单', exact: true }).click();
    await expect(page.getByLabel('状态', { exact: true })).toHaveValue('resolved');
    await page.reload();
    await expect(page.getByLabel('状态', { exact: true })).toHaveValue('resolved');
    await expect(page.getByText('Synthetic malfunction', { exact: true })).toBeVisible();
    await expect(page.getByText('Synthetic internal note', { exact: true })).toBeVisible();
    await page.goto('/ticket-os?q=E2E-ORDER');
    await expect(page.getByRole('button',{name:'E2E synthetic complaint',exact:true})).toBeVisible();
    await page.goto('/ticket-os/quality');
    await expect(page.locator('#main-content').getByRole('heading', {name:'产品质量分析',exact:true})).toBeVisible();
    await expect(page.getByRole('row').filter({hasText:'功能失效'}).filter({hasText:'工厂'})).toHaveCount(1);
    await guard.assertClean();
});

test('Core workspace preview and release boundary', async ({ context,page })=>{
    page.on('console',msg=>{if(msg.type()==='error')console.error('Ticket browser error:',msg.text())})
    const guard=await installBrowserGuards(context,page,{allowedNavigationAbortPaths:['/ticket-os/reports/export']})
    await loginThroughUi(page,syntheticUsers().authorized)
    for(const name of ['UI8 preview A','UI8 preview B']){
      await page.goto('/ticket-os')
      await page.getByRole('button',{name:'新建工单',exact:true}).click()
      await page.getByLabel('主题',{exact:true}).fill(name)
      await page.getByLabel('搜索关联订单',{exact:true}).fill('TICKET-E2E-ORDER')
    await page.getByRole('button',{name:'搜索',exact:true}).first().click()
    await page.getByRole('button',{name:'选择',exact:true}).click()
      await page.getByRole('button',{name:'保存工单',exact:true}).click()
      await expect(page).toHaveURL(/\/ticket-os\/\d+$/u)
    }
    // Real persisted account layout from the old UI: number, status and creation date visible,
    // subject explicitly hidden, unrelated widths and pinned identity already personalized.
    const prefPath='/ui/preferences/grid.ticket-os.all.v1'
    const legacyLayout={version:1,columns:[
      {colId:'number',hide:false,width:132,sort:null},
      {colId:'status',hide:false,width:106,sort:null},
      {colId:'opened_at',hide:false,width:116,sort:null},
      {colId:'subject',hide:true,width:180,sort:null},
      ...['order_number','assignee','customer_name','priority'].map(colId=>({colId,hide:true,width:125,sort:null})),
    ],pinnedLeft:1,pinnedRight:0,fixedLeftIds:['number'],fixedRightIds:[],density:'compact',pageSize:20}
    const saved=await page.evaluate(async ({path,value})=>{
      const prior=await (await fetch(path,{headers:{Accept:'application/json'}})).json()
      const token=decodeURIComponent(document.cookie.split('; ').find(c=>c.startsWith('XSRF-TOKEN='))?.split('=').slice(1).join('=')??'')
      const response=await fetch(path,{method:'PUT',headers:{Accept:'application/json','Content-Type':'application/json','X-XSRF-TOKEN':token},body:JSON.stringify({value,baseRevision:prior.revision})})
      return response.status
    },{path:prefPath,value:legacyLayout})
    expect(saved).toBe(200)
    await page.setViewportSize({width:1600,height:1000})
    await page.goto('/ticket-os?q=UI8%20preview')
    const pane=page.getByTestId('ticket-detail-pane')
    await expect(pane.getByRole('heading',{name:'UI8 preview B',exact:true})).toBeVisible()
    await expect(page.getByLabel('右侧处理工单')).toHaveCount(0)
    await expect(page.locator('.ag-header-cell[col-id="subject"]')).toHaveText('工单主题')
    await expect(page.locator('.ag-grid-pinned-left-cells .ag-header-cell[col-id="number"]')).toBeVisible()
    await expect(page.locator('.ag-header-cell[col-id="status"]')).toBeVisible()
    await expect(page.locator('.ag-header-cell[col-id="opened_at"]')).toBeVisible()
    await expect(page.locator('.ag-header-cell[col-id="subject"]')).toBeVisible()
    await expect(page.locator('.ag-header-cell[col-id="order_number"]')).toHaveCount(0)
    const before=await page.evaluate(async path=>(await (await fetch(path,{headers:{Accept:'application/json'}})).json()).value,prefPath)
    expect(before.columns.map((c:{colId:string;hide:boolean;width:number})=>({colId:c.colId,hide:c.hide,width:c.width}))).toEqual(legacyLayout.columns.map(({colId,hide,width})=>({colId,hide,width})))
    for(const col of legacyLayout.columns.filter(c=>!c.hide||c.colId==='subject')){
      await expect(page.locator('.ag-header-cell[col-id="'+col.colId+'"]')).toHaveCSS('width',col.width+'px')
    }
    expect(before.fixedLeftIds).toEqual(['number'])
    await page.getByRole('button',{name:'UI8 preview A',exact:true}).click()
    await expect(pane.getByRole('heading',{name:'UI8 preview A',exact:true})).toBeVisible()
    await expect(pane.locator('.ticket-mail-panel')).toHaveCount(0)
    const next = page.locator('.ag-cell[col-id="subject"]').filter({hasText:'UI8 preview B'}).first()
    await expect(next).toBeVisible()
    await pane.getByPlaceholder('仅限 ERP 内部处理记录').fill('Synthetic unsaved draft')
    page.once('dialog', d=>d.dismiss())
    await next.getByRole('button',{name:'UI8 preview B',exact:true}).click()
    await expect(pane.getByRole('heading',{name:'UI8 preview A',exact:true})).toBeVisible()
    await expect(pane.getByPlaceholder('仅限 ERP 内部处理记录')).toHaveValue('Synthetic unsaved draft')
    await pane.getByRole('button',{name:'添加备注'}).click()
    await expect(pane.getByText('Synthetic unsaved draft',{exact:true})).toBeVisible()
    await expect(page).toHaveURL(/\/ticket-os\?[^#]*preview=/)
    await next.focus()
    await next.press('Enter')
    await expect(pane.getByRole('heading',{name:'UI8 preview B',exact:true})).toBeVisible()
    page.once('dialog',d=>d.accept())
    await pane.getByRole('button',{name:'标记已解决',exact:true}).click()
    await expect(pane.getByLabel('状态',{exact:true})).toHaveValue('resolved')
    await expect(page).toHaveURL(/\/ticket-os\?[^#]*preview=/)
    // The existing draft guard intentionally rejects switches while a mutation is in flight.
    await expect(pane.getByRole('button',{name:'重新打开',exact:true})).toBeEnabled()
    await page.setViewportSize({width:390,height:844})
    await page.locator('.ag-body-horizontal-scroll-viewport').evaluate(el=>{el.scrollLeft=el.scrollWidth})
    await page.getByRole('button',{name:'UI8 preview A',exact:true}).click()
    await expect(pane.getByRole('heading',{name:'UI8 preview A',exact:true})).toBeVisible()
    await expect(pane.getByRole('heading',{name:'UI8 preview A',exact:true})).toBeInViewport()
    await expect(page.getByLabel('右侧处理工单')).toHaveCount(0)
    const dark = ['/ticket-os?view=mail','/ticket-os?view=settings','/ticket-os/claims']
    if (process.env.BYL_E2E_TICKET_SIMPLE !== '1') dark.push('/ticket-os/reports','/ticket-os/lost-parcels')
    for (const path of dark) expect((await context.request.get(path)).status()).toBe(404)
    await guard.assertClean()
})

test('Linked order side drawer opens from both list and ticket detail without replacing the workbench', async ({ context,page })=>{
    page.on('console',msg=>{if(msg.type()==='error')console.error('Ticket browser error:',msg.text())})
    const guard=await installBrowserGuards(context,page)
    await context.grantPermissions(['clipboard-read','clipboard-write'])
    await loginThroughUi(page,syntheticUsers().authorized)
    await page.setViewportSize({width:1600,height:1000})
    await page.goto('/ticket-os')
    await page.getByRole('button',{name:'新建工单',exact:true}).click()
    await page.getByLabel('主题',{exact:true}).fill('Quick order drawer synthetic')
    await page.getByLabel('搜索关联订单',{exact:true}).fill('TICKET-E2E-ORDER')
    await page.getByRole('button',{name:'搜索',exact:true}).first().click()
    await page.getByRole('button',{name:'选择',exact:true}).click()
    await page.getByRole('button',{name:'保存工单',exact:true}).click()
    await expect(page).toHaveURL(/\/ticket-os\/\d+$/u)
    const prefPath='/ui/preferences/grid.ticket-os.all.v1'
    const saved=await page.evaluate(async path=>{
      const prior=await (await fetch(path,{headers:{Accept:'application/json'}})).json()
      const token=decodeURIComponent(document.cookie.split('; ').find(c=>c.startsWith('XSRF-TOKEN='))?.split('=').slice(1).join('=')??'')
      const value={version:1,columns:[
        {colId:'number',hide:false,width:132,sort:null},
        {colId:'subject',hide:false,width:180,sort:null},
        {colId:'order_number',hide:false,width:170,sort:null},
        ...['status','opened_at','assignee','customer_name','priority'].map(colId=>({colId,hide:true,width:125,sort:null})),
      ],pinnedLeft:1,pinnedRight:0,fixedLeftIds:['number'],fixedRightIds:[],density:'compact',pageSize:20}
      return (await fetch(path,{method:'PUT',headers:{Accept:'application/json','Content-Type':'application/json','X-XSRF-TOKEN':token},body:JSON.stringify({value,baseRevision:prior.revision})})).status
    },prefPath)
    expect(saved).toBe(200)
    await page.goto('/ticket-os?q=Quick%20order%20drawer%20synthetic')
    const pane=page.getByTestId('ticket-detail-pane')
    await expect(pane.getByRole('heading',{name:'Quick order drawer synthetic',exact:true})).toBeVisible()
    const url=page.url()
    const draft=pane.getByPlaceholder('仅限 ERP 内部处理记录')
    await draft.fill('Keep this unsaved note while viewing order')
    const drawer=page.getByRole('dialog',{name:'订单快看'})
    const left=page.locator('.ag-cell[col-id="order_number"]').getByRole('button',{name:'TICKET-E2E-ORDER',exact:true})
    const right=pane.locator('.order-summary').getByRole('button',{name:'TICKET-E2E-ORDER',exact:true})
    const preview=()=>page.waitForResponse(r=>/\/orders\/\d+\?preview=1$/.test(r.url())&&r.request().method()==='GET')
    const response1=preview()
    await left.click()
    const one=await response1
    expect(one.ok()).toBeTruthy()
    await expect(drawer.getByRole('heading',{name:'订单快看 · TICKET-E2E-ORDER'})).toBeVisible()
    await expect(drawer.getByText('2026-12-17',{exact:true})).toBeVisible()
    await expect(drawer.getByText('E2E Quick View Warehouse',{exact:true})).toBeVisible()
    await expect(drawer.getByText('$25.00 USD',{exact:true})).toBeVisible()
    await expect(drawer.getByText('已付款',{exact:true})).toBeVisible()
    await expect(drawer.getByRole('link',{name:'查询物流单号'})).toHaveAttribute('href','https://t.17track.net/en#nums=WY123456')
    await drawer.getByRole('button',{name:'复制订单号',exact:true}).click()
    await expect.poll(()=>page.evaluate(()=>navigator.clipboard.readText())).toBe('TICKET-E2E-ORDER')
    await drawer.getByRole('button',{name:'复制物流单号',exact:true}).click()
    await expect.poll(()=>page.evaluate(()=>navigator.clipboard.readText())).toBe('WY 123456')
    await expect(drawer.getByText('E2E Fixture Address',{exact:false})).toBeHidden()
    await drawer.locator('details summary').click()
    await expect(drawer.getByText('E2E Fixture Address',{exact:false})).toBeVisible()
    await expect(drawer.getByRole('link',{name:'在新标签打开完整订单 ↗'})).toHaveAttribute('href',/\/orders\/\d+$/)
    expect(page.url()).toBe(url)
    await drawer.getByRole('button',{name:'关闭',exact:true}).click()
    await expect(drawer).toHaveCount(0)
    await expect(draft).toHaveValue('Keep this unsaved note while viewing order')
    const response2=preview()
    await right.click()
    const two=await response2
    expect(two.url()).toBe(one.url())
    expect(two.ok()).toBeTruthy()
    await expect(drawer.getByText('2026-12-17',{exact:true})).toBeVisible()
    await page.keyboard.press('Escape')
    await expect(drawer).toHaveCount(0)
    await expect(draft).toHaveValue('Keep this unsaved note while viewing order')
    expect(page.url()).toBe(url)
    await pane.getByRole('button',{name:'查看 / 关联',exact:true}).click()
    const response3=preview()
    await pane.locator('article[id$="-orders"]').getByRole('button',{name:'TICKET-E2E-ORDER',exact:true}).click()
    expect((await response3).url()).toBe(one.url())
    await expect(drawer.getByText('2026-12-17',{exact:true})).toBeVisible()
    await drawer.getByRole('button',{name:'关闭',exact:true}).click()
    await page.setViewportSize({width:390,height:844})
    await page.locator('.ag-body-horizontal-scroll-viewport').evaluate(el=>{el.scrollLeft=el.scrollWidth})
    const response4=preview()
    await left.click()
    expect((await response4).ok()).toBeTruthy()
    await expect(drawer.getByText('2026-12-17',{exact:true})).toBeVisible()
    expect((await drawer.boundingBox())?.width).toBeLessThanOrEqual(390)
    await drawer.getByRole('button',{name:'关闭',exact:true}).click()
    await expect(drawer).toHaveCount(0)
    await pane.getByRole('button',{name:'会话记录',exact:true}).click()
    await expect(draft).toHaveValue('Keep this unsaved note while viewing order')
    expect(page.url()).toBe(url)
    await draft.fill('')
    await guard.assertClean()
})

test('Ticket OS rejects an unauthorized active account', async ({ context, page }) => {
    const guard = await installBrowserGuards(context, page);
    await authenticateUnauthorizedThroughFortify(context, syntheticUsers().unauthorized);
    expect((await context.request.get('/ticket-os')).status()).toBe(403);
    expect((await context.request.get('/ticket-os/quality')).status()).toBe(403);
    if (process.env.BYL_E2E_TICKET_SIMPLE === '1') {
        expect((await context.request.get('/ticket-os/lost-parcels')).status()).toBe(403);
        expect((await context.request.get('/ticket-os/reports')).status()).toBe(403);
    }
    await guard.assertClean();
});

test('T5–T7 uses the existing ERP workspace and keeps external send and finance out', async ({ context,page }) => {
    test.skip(process.env.BYL_E2E_TICKET_SIMPLE !== '1','Opt-in operational pages only.')
    const guard=await installBrowserGuards(context,page)
    await loginThroughUi(page,syntheticUsers().authorized)
    await page.setViewportSize({width:1440,height:900})
    await page.goto('/ticket-os')
    const ticketNav=page.getByRole('navigation',{name:'工单子导航'})
    const checkTicketMenu=async()=>{
      await expect(ticketNav.getByRole('link').first()).toHaveText('工单总表')
      await expect(ticketNav.getByRole('link').first()).toHaveAttribute('href','/ticket-os/overview')
      await expect(ticketNav.getByRole('link',{name:'全部工单',exact:true})).toHaveCount(0)
      await expect(ticketNav.getByRole('link',{name:'产品质量分析',exact:true})).toBeVisible()
      await expect(ticketNav.getByRole('link',{name:'物流丢件',exact:true})).toBeVisible()
      await expect(ticketNav.getByRole('link',{name:'周/月报表',exact:true})).toBeVisible()
      await expect(page.getByRole('navigation',{name:'ERP主导航'}).getByRole('link',{name:'工单',exact:true})).toHaveAttribute('href','/ticket-os')
    }
    await checkTicketMenu()
    await page.setViewportSize({width:390,height:844})
    await page.getByRole('button',{name:'打开导航',exact:true}).click()
    await checkTicketMenu()
    // Reset the transient mobile overlay before continuing the existing desktop flow.
    await page.reload()
    await expect(page.getByRole('button',{name:'打开导航',exact:true})).toBeVisible()
    await page.setViewportSize({width:1440,height:900})
    await page.getByRole('button',{name:'新建工单',exact:true}).click()
    await page.getByLabel('主题',{exact:true}).fill('T57 browser fixture')
    await page.getByLabel('搜索关联订单',{exact:true}).fill('TICKET-E2E-ORDER')
    await page.getByRole('button',{name:'搜索',exact:true}).first().click()
    await page.getByRole('button',{name:'选择',exact:true}).click()
    await page.getByRole('button',{name:'保存工单',exact:true}).click()
    await expect(page).toHaveURL(/\/ticket-os\/\d+$/u)
    await expect(page.getByRole('heading',{name:'中国工厂补产品',exact:true})).toBeVisible()
    await page.getByRole('link',{name:'打开物流丢件登记',exact:true}).click()
    await expect(page.locator('#main-content').getByRole('heading',{name:'物流丢件登记',exact:true})).toBeVisible()
    await page.goto('/ticket-os')
    await page.locator('#main-content').getByRole('link',{name:'工单总表',exact:true}).click()
    await expect(page.locator('#main-content').getByRole('heading',{name:'工单总表',exact:true})).toBeVisible()
    await page.getByLabel('搜索',{exact:true}).fill('T57 browser fixture')
    await page.getByRole('button',{name:'查询',exact:true}).click()
    await page.waitForURL(url=>url.pathname==='/ticket-os/overview'&&url.searchParams.get('q')==='T57 browser fixture')
    await expect(page.getByRole('button',{name:'查询',exact:true})).toBeEnabled()
    await expect(page.getByRole('button',{name:'T57 browser fixture',exact:true})).toBeVisible()
    await page.getByRole('button',{name:'T57 browser fixture',exact:true}).click()
    const ticketPreview=page.getByRole('dialog',{name:'工单快看'})
    await expect(ticketPreview.getByText('T57 browser fixture',{exact:true}).first()).toBeVisible()
    await expect(ticketPreview.getByRole('link',{name:'查看完整工单 ↗'})).toHaveAttribute('target','_blank')
    await ticketPreview.getByRole('button',{name:'关闭'}).click()
    await expect(ticketPreview).toHaveCount(0)
    await expect(page.getByLabel('搜索',{exact:true})).toHaveValue('T57 browser fixture')
    await page.setViewportSize({width:390,height:844})
    await page.getByRole('button',{name:'T57 browser fixture',exact:true}).click()
    await expect(ticketPreview).toBeVisible()
    await expect(ticketPreview.getByText('T57 browser fixture',{exact:true}).first()).toBeVisible()
    expect((await ticketPreview.boundingBox())?.width).toBeLessThanOrEqual(390)
    await page.keyboard.press('Escape')
    await expect(ticketPreview).toHaveCount(0)
    await page.setViewportSize({width:1440,height:900})
    await expect(page.locator('.summary-line')).toBeVisible()
    await expect(page.locator('.summary-cards')).toHaveCount(0)
    for(const name of ['下载周报 CSV','下载月报 CSV','下载工厂质量 CSV','下载物流丢件 CSV'])
        await expect(page.getByRole('button',{name,exact:true})).toHaveCount(0)
    await page.getByLabel('统计范围').selectOption('period')
    await page.getByRole('button',{name:'查询',exact:true}).click()
    await page.waitForURL(url=>url.pathname==='/ticket-os/overview'&&url.searchParams.get('scope')==='period')
    await page.locator('#main-content').getByRole('link',{name:'周/月报表',exact:true}).click()
    await expect(page).toHaveURL(/\/ticket-os\/reports$/u)
    await expect(page.locator('#main-content').getByRole('heading',{name:'工单报表',exact:true})).toBeVisible()
    await expect(page.getByLabel('统计方式')).toHaveValue('week')
    const weekDownload=await context.request.get((await page.getByRole('link',{name:'下载周报 CSV',exact:true}).getAttribute('href'))!)
    expect(weekDownload.ok()).toBeTruthy()
    expect(Array.from((await weekDownload.body()).subarray(0,3))).toEqual([239,187,191])
    await page.getByLabel('统计方式').selectOption('month')
    await expect(page.getByRole('button',{name:'下载月报 CSV',exact:true})).toBeDisabled()
    await expect(page.getByRole('link',{name:'下载月报 CSV'})).toHaveCount(0)
    await page.getByRole('button',{name:'查看',exact:true}).click()
    await expect(page).toHaveURL(/period=month/u)
    await expect(page.getByRole('link',{name:'下载月报 CSV'})).toHaveAttribute('href', /period=month/u)
    await expect(page.getByText('T57 browser fixture')).toHaveCount(0)
    for (const label of ['期初结转','本期新增','本期完结（次数）','期末待办']) await expect(page.locator('.report-grid article').first().getByText(label,{exact:true})).toBeVisible()
    const downloadHref=await page.getByRole('link',{name:'下载月报 CSV',exact:true}).getAttribute('href')
    const download=await context.request.get(downloadHref!)
    expect(download.ok()).toBeTruthy()
    expect(download.headers()['content-disposition']).toMatch(/\.csv/u)
    const csv=await download.body()
    expect(Array.from(csv.subarray(0,3))).toEqual([239,187,191])
    expect(csv.toString('utf8')).toContain('T57 browser fixture')
    for(const name of ['下载工厂质量 CSV','下载物流丢件 CSV']) {
        const link=page.getByRole('link',{name,exact:true})
        await expect(link).toHaveAttribute('href', /period=month/u)
        const response=await context.request.get((await link.getAttribute('href'))!)
        expect(response.ok()).toBeTruthy()
        expect(response.headers()['content-disposition']).toMatch(/\.csv/u)
        expect(Array.from((await response.body()).subarray(0,3))).toEqual([239,187,191])
    }
    await expect(page.locator('#main-content').getByRole('link',{name:'返回工单中心',exact:true})).toHaveAttribute('href','/ticket-os')
    await expect(page.locator('#main-content').getByRole('link',{name:'下载月报 CSV',exact:true})).toBeVisible()
    await guard.assertClean()
})

test('R4–R5 authorized conversation suggestions, confirmation, withdrawal and manual relink', async ({ context,page })=>{
    test.skip(process.env.BYL_E2E_TICKET_MAIL !== '1','Isolated Support evidence fixture only.')
    const guard=await installBrowserGuards(context,page)
    await loginThroughUi(page,syntheticUsers().authorized)
    const all='/exmail/support-triage?view=all'
    await page.goto(all)
    const open=async (text:string)=>{await page.locator('.exmail-mailtap').filter({hasText:text}).click()}
    const related=page.getByRole('region',{name:'相关工单'})
    await open('E2E parent #SUPPORT-E2E-ORDER')
    await page.getByRole('button',{name:'连订单',exact:true}).click()
    const association=page.getByRole('dialog',{name:'关联订单'})
    const quick=page.getByRole('dialog',{name:'订单快看'})
    await association.getByRole('button',{name:'看订单',exact:true}).click()
    await expect(quick.getByRole('heading',{name:'订单快看 · SUPPORT-E2E-ORDER'})).toBeVisible()
    await expect(quick.getByText('2026-12-17',{exact:true})).toBeVisible()
    await expect(quick.getByRole('heading',{name:'01　发货与物流'})).toBeVisible()
    await quick.getByRole('button',{name:'关闭',exact:true}).click()
    await expect(association).toBeVisible()
    await page.setViewportSize({width:390,height:844})
    await association.getByRole('button',{name:'看订单',exact:true}).click()
    await expect(quick.getByText('2026-12-17',{exact:true})).toBeVisible()
    expect((await quick.boundingBox())?.width).toBeLessThanOrEqual(390)
    await quick.getByRole('button',{name:'关闭',exact:true}).click()
    await association.getByRole('button',{name:'关闭',exact:true}).click()
    await page.setViewportSize({width:1600,height:1000})
    await open('E2E exact #SUPPORT-E2E-ORDER')
    await expect(related.getByText('找到多个未结工单，请选择。')).toBeVisible()
    await expect(related.getByRole('button',{name:'确认关联',exact:true})).toHaveCount(2)
    await open('E2E followup #SUPPORT-E2E-ORDER')
    await expect(related.getByText('推荐原因：邮件是已关联来信的回复（待人工核实）', {exact:false})).toBeVisible()
    await expect(related.getByRole('button',{name:'确认关联',exact:true})).toHaveCount(1)
    const path=await related.getByRole('link').first().getAttribute('href')
    expect(path).toMatch(/\/ticket-os\/\d+$/)
    page.once('dialog', d=>d.accept())
    const linkedResponse=page.waitForResponse(r=>r.url().includes('/tickets') && r.request().method()==='POST' &&
        r.request().postDataJSON()?.op==='confirm_candidate')
    await related.getByRole('button',{name:'确认关联',exact:true}).click()
    expect((await linkedResponse).ok()).toBeTruthy()
    await page.goto(path!)
    const timeline=page.locator('.ticket-mail-panel')
    await expect(timeline.getByText('关联邮件（3 封）与内部备注',{exact:true})).toBeVisible()
    await expect(timeline.getByText('Vita 回复 · 发信服务已接收',{exact:true})).toBeVisible()
    await expect(timeline.getByText('E2E private note',{exact:true})).toHaveCount(1)
    await expect(timeline.getByText('已有更新来信 · 待客服查看或继续处理',{exact:true})).toBeVisible()
    await page.goto(all);await open('E2E followup #SUPPORT-E2E-ORDER')
    await expect(related.getByRole('button',{name:'解除关联',exact:true})).toBeVisible()
    page.once('dialog', d=>d.accept())
    const removedResponse=page.waitForResponse(r=>r.url().includes('/tickets') && r.request().method()==='POST' &&
        r.request().postDataJSON()?.op==='remove')
    await related.getByRole('button',{name:'解除关联',exact:true}).click()
    expect((await removedResponse).ok()).toBeTruthy()
    await page.goto(all);await open('E2E followup #SUPPORT-E2E-ORDER')
    await expect(related.getByText('暂无可靠推荐，可手工搜索。',{exact:true})).toBeVisible()
    await related.getByRole('button',{name:'手工关联',exact:true}).click()
    await related.getByRole('textbox',{name:'搜索订单编号'}).fill('SUPPORT-E2E')
    await related.getByRole('button',{name:'搜索',exact:true}).click()
    await expect(related.getByRole('button',{name:'确认关联',exact:true})).toHaveCount(2)
    page.once('dialog', d=>d.accept())
    const relinkResponse=page.waitForResponse(r=>r.url().includes('/tickets') && r.request().method()==='POST' &&
        r.request().postDataJSON()?.op==='add')
    await related.getByRole('button',{name:'确认关联',exact:true}).first().click()
    expect((await relinkResponse).ok()).toBeTruthy()
    await guard.assertClean()
})

test('V1.1 mobile unbound ticket can bind an order later and is searchable by number',async({context,page})=>{
    const guard=await installBrowserGuards(context,page)
    await loginThroughUi(page,syntheticUsers().authorized)
    await page.setViewportSize({width:390,height:844})
    await page.goto('/ticket-os')
    await page.getByRole('button',{name:'新建工单',exact:true}).click()
    await page.getByLabel('主题',{exact:true}).fill('V11 mobile unbound fixture')
    await page.getByRole('button',{name:'保存工单',exact:true}).click()
    await expect(page).toHaveURL(/\/ticket-os\/\d+$/)
    await expect(page.getByRole('heading',{name:'关联订单 (0)',exact:true})).toBeVisible()
    await page.getByLabel('搜索关联订单',{exact:true}).fill('E2E-ORDER')
    await page.getByRole('button',{name:'搜索',exact:true}).click()
    await page.getByRole('button',{name:'选择',exact:true}).click()
    await page.getByRole('button',{name:'绑定订单',exact:true}).click()
    await expect(page.getByRole('heading',{name:'关联订单 (1)',exact:true})).toBeVisible()
    await page.goto('/ticket-os?q=E2E-ORDER')
    await expect(page.getByRole('button',{name:'V11 mobile unbound fixture',exact:true})).toBeVisible()
    await guard.assertClean()
});
