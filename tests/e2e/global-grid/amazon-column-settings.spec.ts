import {expect,test} from '@playwright/test'
import {loginThroughUi,syntheticUsers} from '../support/auth-helpers'
test.skip(process.env.BYL_E2E_AMAZON_MANUAL!=='1','Requires disposable Amazon fixture')
test('Amazon restores editable independent settings without changing shared or another actor preferences',async({page,browser})=>{
 await page.setViewportSize({width:1528,height:992})
 await loginThroughUi(page,syntheticUsers().logisticsOperator)
 const oldKey='/ui/preferences/grid.logistics.oversea.pending.global.v1'
 const newKey='/ui/preferences/grid.logistics.oversea.us-amz.pending.global.v1'
 const url='/logistics/oversea/us-amz?view=pending&global_grid=1'
 const seed=await page.evaluate(async key=>{
 const token=decodeURIComponent(document.cookie.split('; ').find(c=>c.startsWith('XSRF-TOKEN='))?.split('=').slice(1).join('=')??'')
 const before=await (await fetch(key,{headers:{Accept:'application/json'}})).json()
 const value={version:1,columns:['order','contact','line','order_date','status','route','review','reviewer','reviewed_at','shipment','warehouse','dispatch','oms_order','carrier','service','tracking','note','recipient','country','sku','material_full_name','quantity','sync','shipped_at','actions'].map(colId=>({colId,hide:colId==='material_full_name',width:175,sort:null})),pinnedLeft:1,pinnedRight:1,density:'compact',pageSize:50}
 return (await fetch(key,{method:'PUT',headers:{Accept:'application/json','Content-Type':'application/json','X-XSRF-TOKEN':token},body:JSON.stringify({value,baseRevision:before.revision})})).status
 },oldKey)
 expect(seed).toBe(200)
 const read=(path:string)=>page.evaluate(async path=>(await fetch(path,{headers:{Accept:'application/json'}})).json(),path)
 const original=await read(oldKey)
 const amazonReads:string[]=[]
 page.on('request',r=>{if(r.method()==='GET'&&r.url().includes('/ui/preferences/grid.logistics.oversea.'))amazonReads.push(new URL(r.url()).pathname)})
 const grid=page.getByTestId('erp-global-grid-v1')
 const settings=grid.getByRole('button',{name:'⚙ 列设置'})
 const dialog=page.getByTestId('grid-v2-settings')
 const open=async()=>{
   await page.goto(url)
   await expect(grid.locator('.oms-ag-grid')).toHaveCSS('visibility','visible',{timeout:20000})
   await expect(settings).toBeEnabled()
   await settings.click();await expect(dialog).toBeVisible()
 }
 await open()
 expect(amazonReads).toContain(newKey)
 expect(amazonReads).not.toContain(oldKey)
 await expect(dialog.getByRole('checkbox',{name:'OMS 单号',exact:true})).toHaveCount(0)
 const note=dialog.getByRole('checkbox',{name:'备注',exact:true})
 await expect(note).toBeChecked()
 const save=async()=>{
   const saved=page.waitForResponse(r=>r.request().method()==='PUT'&&new URL(r.url()).pathname===newKey&&r.status()===200)
   await dialog.getByRole('button',{name:'保存设置'}).click()
   await saved;await expect(dialog).toBeHidden()
 }
 await note.uncheck();await save()
 await open();await expect(note).not.toBeChecked()
 await note.check();await save()
 await open();await expect(note).toBeChecked()
 expect(await read(oldKey)).toEqual(original)
 const amazon=await read(newKey)
 expect(amazon.value).toBeTruthy()
 const viewer=await browser.newContext();try{
   const p=await viewer.newPage();await loginThroughUi(p,syntheticUsers().unauthorized);await p.goto(url)
   await expect(p.getByTestId('erp-global-grid-v1').locator('.oms-ag-grid')).toHaveCSS('visibility','visible',{timeout:20000})
   await expect(p.getByRole('button',{name:'填写物流',exact:true})).toHaveCount(0)
   await expect(p.getByRole('button',{name:'确认发货',exact:true})).toHaveCount(0)
   const other=await p.evaluate(async key=>(await fetch(key,{headers:{Accept:'application/json'}})).json(),newKey)
   expect(other.value).toBeFalsy()
 }finally{await viewer.close()}
 expect(await read(newKey)).toEqual(amazon)
 expect(await read(oldKey)).toEqual(original)
 await dialog.getByRole('button',{name:'取消',exact:true}).last().click()
 amazonReads.length=0
 await page.goto('/logistics/oversea/us-moreplus?view=pending&global_grid=1')
 await expect(grid.locator('.oms-ag-grid')).toHaveCSS('visibility','visible',{timeout:20000})
 await expect(settings).toBeEnabled()
 await settings.click();await expect(dialog).toBeVisible()
 expect(amazonReads).toContain(oldKey)
 expect(amazonReads).not.toContain(newKey)
 expect(await read(newKey)).toEqual(amazon)
 console.log('AMAZON_COLUMN_REGRESSION_PASS: own key, persisted hide/show, shared V1 untouched by Amazon, old warehouse key, actor isolation')
})
