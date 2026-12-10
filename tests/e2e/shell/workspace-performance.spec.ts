import { expect,test } from '@playwright/test'
import { loginThroughUi,syntheticUsers } from '../support/auth-helpers'
import { installBrowserGuards } from '../support/browser-guards'

test.skip(process.env.BYL_E2E_SUITE!=='workspace-performance','Run via isolated workspace-performance suite')

test('sidebar and local inventory tabs reuse permission-scoped exact snapshots',async({page,context})=>{
  const guard=await installBrowserGuards(context,page)
  const requests:string[]=[]
  page.on('request',req=>{
    if(req.method()==='GET'&&req.headers()['x-inertia']==='true'){
      const u=new URL(req.url());requests.push(u.pathname+u.search)
    }
  })
  await loginThroughUi(page,syntheticUsers().authorized)
  await expect(page.locator('.erp-workspace-tabs')).toBeVisible()
  const nav=page.locator('.shell-primary-nav')
  const go=async(path:string)=>{
    // The existing business concurrency guard must remain active until login
    // and authoritative page visits finish; measure only an available click.
    await expect(page.locator('.erp-workspace-tabs')).toHaveAttribute('aria-busy','false')
    const start=Date.now()
    await nav.locator('a[href="'+path+'"]').first().click()
    await expect.poll(()=>new URL(page.url()).pathname).toBe(path)
    await expect(page.locator('[data-pilot-active]')).toHaveAttribute('data-pilot-active',path)
    await expect(page.locator('.erp-workspace-tabs')).toBeVisible()
    return Date.now()-start
  }
  const cold=await go('/products')
  await go('/inventory')
  await expect(page.locator('[data-pilot-cached]')).toHaveAttribute('data-pilot-cached',/\/products/)
  const before=requests.filter(u=>u==='/products').length
  expect(before).toBeGreaterThan(0)
  const warm=await go('/products')
  expect(requests.filter(u=>u==='/products').length).toBe(before)
  await go('/inventory')
  await go('/inventory/products')
  const logistics=page.getByTestId('inventory-view-logistics')
  const sources=page.getByTestId('inventory-view-sources')
  await logistics.click()
  await expect.poll(()=>new URL(page.url()).searchParams.get('view')).toBe('logistics')
  await expect(logistics).toHaveAttribute('aria-pressed','true')
  await sources.click()
  await expect.poll(()=>new URL(page.url()).searchParams.get('view')).toBe('sources')
  await expect(sources).toHaveAttribute('aria-pressed','true')
  const count=requests.filter(u=>u==='/inventory/products?view=logistics').length
  expect(count).toBeGreaterThan(0)
  const start=Date.now()
  await logistics.click()
  await expect.poll(()=>new URL(page.url()).searchParams.get('view')).toBe('logistics')
  await expect(logistics).toHaveAttribute('aria-pressed','true')
  expect(requests.filter(u=>u==='/inventory/products?view=logistics').length).toBe(count)
  console.log('WORKSPACE_PERFORMANCE',JSON.stringify({coldMs:cold,hotSidebarMs:warm,hotLocalMs:Date.now()-start,hotNavigationRequests:0}))
  await guard.assertClean()
})


// Cold navigation is always allowed to fetch fresh data. The third exact
// view must reuse the lease, with no business GET and no mutation.
test('domestic and overseas local view navigation retains correct route identity',async({page,context})=>{
  const guard=await installBrowserGuards(context,page)
  const requests:string[]=[]
  page.on('request',req=>{
    if(req.method()==='GET'&&req.headers()['x-inertia']==='true'){
      const u=new URL(req.url());requests.push(u.pathname+u.search)
    }
  })
  await loginThroughUi(page,syntheticUsers().authorized)
  for(const [path,aria] of [['/logistics/china','国内发货业务视图'],['/logistics/oversea','海外仓状态视图']]){
    await page.goto(path)
    await expect(page.locator('.erp-workspace-tabs')).toBeVisible()
    const nav=page.getByRole('navigation',{name:aria})
    const first=nav.getByRole('button',{name:/待审核/})
    const second=nav.getByRole('button',{name:/缺货单/})
    // Switch from a different view before recording the review URL. Clicking
    // the already-active initial review can use a different explicit grid mode.
    for(const [button,view] of [[second,'stockout'],[first,'review'],[second,'stockout']] as const){
      await expect(page.locator('.erp-workspace-tabs')).toHaveAttribute('aria-busy','false')
      await button.click()
      await expect.poll(()=>new URL(page.url()).searchParams.get('view')).toBe(view)
      await expect(button).toHaveClass(/active/)
      await page.waitForTimeout(300)
      console.log('VIEW_NAV_DIAGNOSTIC',JSON.stringify(await page.evaluate(()=>({
        url:location.pathname+location.search,
        cached:document.querySelector('[data-pilot-cached]')?.getAttribute('data-pilot-cached'),
        active:document.querySelector('[data-pilot-active]')?.getAttribute('data-pilot-active'),
        tabs:[...document.querySelectorAll('[data-workspace-key]')].map(e=>e.getAttribute('data-workspace-key')),
      }))))
    }
    const a=await page.evaluate(()=>location.pathname+location.search)
    expect(a).toContain('view=stockout')
    const before=requests.length
    await first.click()
    await expect.poll(()=>new URL(page.url()).searchParams.get('view')).toBe('review')
    await expect(first).toHaveClass(/active/)
    expect(requests.slice(before).filter(u=>u.startsWith(path))).toEqual([])
  }
  await guard.assertClean()
})
