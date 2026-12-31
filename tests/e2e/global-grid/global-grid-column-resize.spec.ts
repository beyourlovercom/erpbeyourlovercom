import {expect,test,type Page,type Locator,type BrowserContext} from '@playwright/test'
import {loginThroughUi,syntheticUsers} from '../support/auth-helpers'

test.skip(process.env.BYL_E2E_GRID_RESIZE!=='1','Requires isolated global grid resize fixture')
type Layout = {columns?:{colId:string;width?:number;hide?:boolean;sort?:string|null}[];compactColumns?:[string,number,number|null,string|null][];fixedLeftIds?:string[];fixedRightIds?:string[]}
const amazon='/ui/preferences/grid.logistics.oversea.us-amz.pending.global.v1'
const shared='/ui/preferences/grid.logistics.oversea.pending.global.v1'
const amazonReview='/ui/preferences/grid.logistics.oversea.us-amz.review.global.v1'
const amazonPage='/logistics/oversea/us-amz?view=pending&global_grid=1'
const grid=(p:Page)=>p.getByTestId('erp-global-grid-v1').locator('.oms-ag-grid').first()
const col=(g:Locator,id:string)=>g.locator('.ag-header-cell[col-id="'+id+'"]').first()
const pref=(page:Page,path:string)=>page.evaluate(async p=>(await (await fetch(p,{headers:{Accept:'application/json'}})).json()),path)
const savedWidth=(layout:Layout|null,id:string)=>layout?.columns?.find(x=>x.colId===id)?.width??layout?.compactColumns?.find(x=>x[0]===id)?.[2]??null
const waitReady=async(page:Page,url:string)=>{
  await page.goto(url)
  const g=grid(page)
  await expect(g).toHaveCSS('visibility','visible',{timeout:20000})
  await expect(page.getByTestId('erp-global-grid-v1').getByRole('button',{name:'⚙ 列设置'}).first()).toBeEnabled()
  return g
}
const width=async(g:Locator,id:string)=>Math.round((await col(g,id).boundingBox())!.width)
const pos=async(g:Locator,id:string)=>{const b=await col(g,id).boundingBox();if(!b)throw Error('Header missing '+id);return b}
const sortState=(g:Locator)=>g.locator('.ag-header-cell[aria-sort]').evaluateAll(els=>els.map(e=>[e.getAttribute('col-id'),e.getAttribute('aria-sort')]).sort())
async function forbidBusinessWrites(context:BrowserContext){
 const attempted:string[]=[]
 await context.route('**/*',async route=>{
   const req=route.request(), u=new URL(req.url())
   if(u.hostname!=='127.0.0.1'){attempted.push('external');return route.abort('blockedbyclient')}
   if(!['GET','HEAD','OPTIONS'].includes(req.method()) && !((u.pathname==='/login'&&req.method()==='POST') || (u.pathname.startsWith('/ui/preferences/')&&req.method()==='PUT'))){
     attempted.push(req.method()+' '+u.pathname);return route.abort('blockedbyclient')
   }
   return route.continue()
 })
 return attempted
}
// Drag the actual native header handle, not AG Grid API or a synthetic event.
// Deliberately pause during an unfinished gesture: there must be no preference PUT.
async function drag(page:Page,g:Locator,id:string,delta:number,key:string,expected:number){
  const header=col(g,id),handle=header.locator('.ag-header-cell-resize')
  await expect(handle).toBeVisible()
  // Let Playwright prepare the real actionability target. Recompute after
  // hover because changing pages can leave fractional shell/header geometry.
  let target:{x:number;y:number}|null=null
  for(const offset of [4,6,2,5,3]){
    await handle.hover({position:{x:offset,y:15},timeout:5000}).catch(()=>{})
    const point=await handle.evaluate((e,offset)=>{
      const b=e.getBoundingClientRect(),x=Math.floor(b.left+offset),y=Math.floor(b.top+15)
      return document.elementFromPoint(x,y)===e?{x,y}:null
    },offset)
    if(point){
      await page.mouse.move(point.x,point.y)
      if(await handle.evaluate((e,{x,y})=>document.elementFromPoint(x,y)===e,point)){
        target=point;break
      }
    }
  }
  if(!target)throw Error('No hit-testable native resize pixel '+id)
  const {x,y}=target
  const before=await pos(g,id)
  const oldUrl=page.url(),oldSort=await sortState(g)
  const requests:number[]=[]
  const listener=(r:import('@playwright/test').Request)=>{if(r.method()==='PUT'&&new URL(r.url()).pathname===key)requests.push(1)}
  page.on('request',listener)
  try {
    await page.mouse.down()
    await page.mouse.move(x+delta,y,{steps:12})
    await page.waitForTimeout(600)
    await expect.poll(()=>width(g,id)).toBe(expected)
    expect(requests).toHaveLength(0)
    const response=page.waitForResponse(r=>r.request().method()==='PUT'&&new URL(r.url()).pathname===key&&r.status()===200)
    await page.mouse.up()
    await response
    await expect.poll(()=>width(g,id)).toBe(expected)
    await page.waitForTimeout(650)
    expect(requests).toHaveLength(1)
    expect(page.url()).toBe(oldUrl)
    // Virtualized neighboring headers can appear/disappear; compare the sorting
    // only of headers which remain rendered, and no new active sort is allowed.
    const newSort=await sortState(g)
    for(const c of newSort)expect(c[1]).toBe(oldSort.find(x=>x[0]===c[0])?.[1]??'none')
    await expect.poll(async()=>savedWidth((await pref(page,key)).value,id)).toBe(expected)
    console.log('GRID_NATIVE_WIDTH_PASS',JSON.stringify({key,id,before:Math.round(before.width),during:expected,after:await width(g,id),put:requests.length}))
  }finally{
    await page.mouse.up();page.off('request',listener)
  }
}

test('Global grid native resize persists ten pixels and 5000+; preserves pins, scroll, view and account scopes',async({page,context,browser})=>{
 test.setTimeout(120000)
 const attempted=await forbidBusinessWrites(context)
 await page.setViewportSize({width:1528,height:992})
 await loginThroughUi(page,syntheticUsers().logisticsOperator)
 let g=await waitReady(page,amazonPage)
 expect((await pref(page,amazon)).value).toBeFalsy()
 const sharedBefore=await pref(page,shared),reviewBefore=await pref(page,amazonReview)
 const originalContact=await width(g,'contact')
 await drag(page,g,'contact',100,amazon,originalContact+100)
 // Left pin grows while the center stays accessible; neighboring header offsets
 // and grid cell widths are recalculated by the AG native layout.
 const orderWidth=await width(g,'order'), contactBefore=await pos(g,'contact')
 await drag(page,g,'order',45,amazon,orderWidth+45)
 const orderAfter=await pos(g,'order'), contactAfter=await pos(g,'contact')
 expect(Math.round(contactAfter.x-contactBefore.x)).toBe(45)
 expect(Math.round(contactAfter.x-orderAfter.x-orderAfter.width)).toBeGreaterThanOrEqual(0)
 const cell=g.locator('.ag-cell[col-id="order"]').first()
 await expect.poll(async()=>Math.round((await cell.boundingBox())!.width)).toBe(orderWidth+45)
 // Right pinned handle is on its left edge; moving right shrinks the pin.
 const actionWidth=await width(g,'actions')
 await drag(page,g,'actions',100,amazon,actionWidth-100)
 // Minimum exact width, then a normal reload proves it survives the server.
 const currentContact=await width(g,'contact')
 await drag(page,g,'contact',-(currentContact-5),amazon,10)
 g=await waitReady(page,amazonPage)
 expect(await width(g,'contact')).toBe(10)
 await expect.poll(async()=>Math.round((await g.locator('.ag-cell[col-id="contact"]').first().boundingBox())!.width)).toBe(10)
 // A very wide desktop is simply a real Chromium viewport; no force-set width
 // or API resize. Browser input produces a real >5000px center column.
 await page.setViewportSize({width:7000,height:992})
 await drag(page,g,'contact',5200,amazon,5210)
 const wide=await pref(page,amazon)
 expect(savedWidth(wide.value,'contact')).toBe(5210)
 await page.setViewportSize({width:1528,height:992})
 g=await waitReady(page,amazonPage)
 expect(await width(g,'contact')).toBe(5210)
 expect(await width(g,'order')).toBe(orderWidth+45)
 expect(await width(g,'actions')).toBe(actionWidth-100)
 const leftPinned=await pos(g,'order'),rightPinned=await pos(g,'actions'),centerBefore=await pos(g,'contact')
 const viewport=g.locator('.ag-grid-viewport').first()
 const scrollMax=await viewport.evaluate((e:HTMLElement)=>e.scrollWidth-e.clientWidth)
 expect(scrollMax).toBeGreaterThan(5000)
 const vb=await viewport.boundingBox()
 if(!vb)throw Error('Grid viewport not visible')
 await page.mouse.move(vb.x+vb.width/2,vb.y+vb.height/2)
 await page.mouse.wheel(2400,0)
 await expect.poll(()=>viewport.evaluate((e:HTMLElement)=>e.scrollLeft)).toBeGreaterThan(0)
 console.log('GRID_NATIVE_HORIZONTAL_SCROLL_PASS',scrollMax,await viewport.evaluate((e:HTMLElement)=>e.scrollLeft))
 await expect.poll(async()=>Math.round((await pos(g,'order')).x)).toBe(Math.round(leftPinned.x))
 await expect.poll(async()=>Math.round((await pos(g,'actions')).x)).toBe(Math.round(rightPinned.x))
 await expect.poll(async()=>Math.round((await pos(g,'contact')).x)).toBeLessThan(Math.round(centerBefore.x))
 expect(await pref(page,shared)).toEqual(sharedBefore)
 expect(await pref(page,amazonReview)).toEqual(reviewBefore)
 // New view receives independent defaults; no write to the pending view.
 g=await waitReady(page,'/logistics/oversea/us-amz?view=review&global_grid=1')
 expect(await width(g,'contact')).toBe(originalContact)
 await drag(page,g,'contact',45,amazonReview,originalContact+45)
 expect(await pref(page,amazon)).toEqual(wide)
 // Another legitimate synthetic actor has separate account-scoped preferences.
 const other=await browser.newContext({viewport:{width:1528,height:992}})
 try{
   const otherAttempted=await forbidBusinessWrites(other)
   const p=await other.newPage();await loginThroughUi(p,syntheticUsers().unauthorized)
   const otherGrid=await waitReady(p,amazonPage)
   expect(await width(otherGrid,'contact')).toBe(originalContact)
   expect((await pref(p,amazon)).value).toBeFalsy()
   expect(otherAttempted).toEqual([])
 }finally{await other.close()}
 expect(await pref(page,amazon)).toEqual(wide)
 expect(attempted).toEqual([])
})

test('Native real drag works on all overseas, MorePlus, master order, domestic and inventory pages',async({page,context})=>{
 test.setTimeout(120000)
 const attempted=await forbidBusinessWrites(context)
 await page.setViewportSize({width:1528,height:992})
 await loginThroughUi(page,syntheticUsers().authorized)
 for(const item of [
   {path:'/logistics/oversea?view=pending&global_grid=1',id:'contact',key:shared},
   {path:'/logistics/oversea/us-moreplus?view=pending&global_grid=1',id:'contact',key:shared},
   {path:'/orders?global_grid=1',id:'contact',key:'/ui/preferences/grid.orders.master.v1'},
   {path:'/logistics/china?view=pending&global_grid=1',id:'contact',key:'/ui/preferences/grid.logistics.domestic.pending.global.v1'},
   {path:'/inventory/products?view=warehouse&global_grid=1',id:'name',key:'/ui/preferences/grid.inventory.products.global.v1'},
 ]) {
   let g=await waitReady(page,item.path)
   const initial=await width(g,item.id)
   await drag(page,g,item.id,67,item.key,initial+67)
   g=await waitReady(page,item.path)
   expect(await width(g,item.id)).toBe(initial+67)
 }
 // Old table route remains old; no injected resize behavior into legacy views.
 await page.goto('/inventory/products?view=warehouse&global_grid=0')
 await expect(page.getByTestId('erp-global-grid-v1')).toHaveCount(0)
 await expect(page.locator('.table-wrap table')).toBeVisible()
 expect(attempted).toEqual([])
})
