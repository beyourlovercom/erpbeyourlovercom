import assert from 'node:assert/strict'
const {chromium,devices}=await import(process.env.PLAYWRIGHT_MODULE||'playwright')
const b=await chromium.launch({headless:true,...(process.env.CHROME_PATH?{executablePath:process.env.CHROME_PATH}:{})})
const base=process.env.MAIL_NATIVE_FIXTURE_URL||'http://127.0.0.1:46215/',mb='a'.repeat(32),source=mb+'~'+'b'.repeat(32)+'~inbox'
assert(new URL(base).hostname==='127.0.0.1','synthetic fixture only');
for(const mode of ['desktop','mobile','partial-order']){
 const p=await b.newPage(mode==='mobile'?devices['iPhone 13']:{viewport:{width:1440,height:900}})
 const errors=[],external=[],writes=[],requests=[]
 p.on('pageerror',e=>errors.push(e.message))
 await p.route('**/*',async r=>{const u=new URL(r.request().url());if(u.protocol==='data:'||u.protocol==='blob:')return r.continue();if(u.hostname!=='127.0.0.1'||u.pathname==='/api/private-leak'){external.push(u.hostname+u.pathname);return r.abort()}
 requests.push([r.request().method(),u.pathname])
 if(r.request().method()==='POST'&&/byl-(orders|tickets)$/.test(u.pathname)){const d=r.request().postDataJSON();if(!['search','list','recommend'].includes(d.op))writes.push(d.op)}
 if(mode==='partial-order'&&u.pathname.endsWith('/byl-business-overview')){const response=await r.fetch(),data=await response.json();data.recommend={state:'unavailable'};data.orders={state:'unavailable',canLink:false};return r.fulfill({response,json:data})}
 return r.continue()})
 await p.goto(base+'_fixture/erp-launch?source='+source)
 const toggle=p.getByTestId('byl-business-toggle')
 await toggle.waitFor({timeout:15000})
 if(mode==='mobile')await toggle.click()
 const panel=p.getByTestId('byl-business-actions')
 await panel.waitFor({timeout:15000})
 await panel.getByRole('button',{name:'新建工单',exact:true}).waitFor({timeout:15000})
 if(mode==='partial-order'){
   await panel.getByText('推荐暂不可用，可手动搜索或刷新。',{exact:true}).waitFor()
   assert(!(await panel.innerText()).includes('暂无匹配'))
 }else{
   await panel.getByText('订单号匹配',{exact:false}).waitFor({timeout:10000})
   assert((await panel.innerText()).includes('43875-TW05C'))
   assert(!(await panel.innerText()).includes('暂无匹配'))
 }
 const search=panel.getByPlaceholder('订单号、邮箱、物流单号')
 await search.fill('43875')
 await panel.getByRole('button',{name:'手动搜索',exact:true}).click()
 await panel.locator('label').filter({hasText:'43875-TW05C'}).last().waitFor({timeout:10000})
 assert(!(await panel.innerText()).includes('订单搜索暂不可用'))
 await panel.locator('label').filter({hasText:'43875-TW05C'}).last().locator('input[type=checkbox]').check()
 assert(!(await panel.getByRole('button',{name:'确认关联所选订单',exact:true}).isDisabled()))
 await panel.getByRole('button',{name:'新建工单',exact:true}).click()
 await panel.getByRole('button',{name:'确认创建工单',exact:true}).waitFor({timeout:10000})
 assert((await panel.locator('select').first().innerText()).includes('43875-TW05C'))
 assert(await panel.getByText('暂不关联订单',{exact:false}).count()>0)
 assert.equal(writes.length,0)
 assert(!requests.some(([method,path])=>method==='POST'&&path.endsWith('/send')))
 assert.equal(errors.length,0,errors.join(';'));assert.equal(external.length,0,external.join(';'))
 assert.equal(await p.evaluate(()=>document.documentElement.scrollWidth-innerWidth),0)
 await p.screenshot({path:'orders-'+mode+'.png'})
 console.log(JSON.stringify({mode,overviewCalls:requests.filter(([_,path])=>path.endsWith('/byl-business-overview')).length,rankedTitle:mode!=='partial-order',manualSearch:true,canCheckAndConfirm:true,newTicketVisible:true,optionalOrder:true,partialFailure:mode==='partial-order',realWrites:0,errors,external,overflow:0}))
 await p.close()
}
await b.close()
