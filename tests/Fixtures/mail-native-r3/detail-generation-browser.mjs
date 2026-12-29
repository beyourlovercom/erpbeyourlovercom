import assert from 'node:assert/strict'
const {chromium,devices}=await import(process.env.PLAYWRIGHT_MODULE||'playwright')
const base=process.env.MAIL_NATIVE_FIXTURE_URL||'http://127.0.0.1:46223/'
assert.equal(new URL(base).hostname,'127.0.0.1')
const mb='a'.repeat(32),other='f'.repeat(32),third='e'.repeat(32),id=mb+'~'+'b'.repeat(32)+'~inbox'
const browser=await chromium.launch({headless:true,...(process.env.CHROME_PATH?{executablePath:process.env.CHROME_PATH}:{})})
const wait=ms=>new Promise(r=>setTimeout(r,ms))
try {
 for(const mode of ['desktop','mobile']){
  const p=await browser.newPage(mode==='desktop'?{viewport:{width:1440,height:900}}:devices['iPhone 13'])
  let detailGets=0,deny=false
  const external=[],errors=[],writes=[]
  p.on('pageerror',e=>errors.push(e.message))
  await p.route('**/*',async r=>{
   const u=new URL(r.request().url()),m=r.request().method()
   if(u.hostname!=='127.0.0.1'){external.push(u.pathname);return r.abort()}
   if(m!=='GET'&&u.pathname.startsWith('/api/')){writes.push([m,u.pathname]);return r.abort()}
   if(u.pathname==='/api/accounts'){
    const response=await r.fetch(),body=await response.json(),a=body.accounts[0]
    body.accounts=[a,{...a,id:other,email:'other@example.invalid'},{...a,id:third,email:'third@example.invalid'}]
    return r.fulfill({response,json:body})
   }
   if(u.pathname==='/api/emails/'+id){
    detailGets++
    if(deny)return r.fulfill({status:403,json:{error:{message:'Synthetic exact read revoked'}}})
    const response=await r.fetch(),body=await response.json()
    body.email.bodyHtml='<p>GENERATION_BODY</p>';body.email.bodyText='GENERATION_BODY'
    return r.fulfill({response,json:body})
   }
   return r.continue()
  })
  const body=p.getByText('GENERATION_BODY',{exact:true}).last()
  await p.goto(base+'_fixture/erp-launch?source='+id)
  await body.waitFor({state:mode==='mobile'?'attached':'visible',timeout:15000})
  await p.goto(base+'?view=all&emailId='+id)
  await body.waitFor({state:mode==='mobile'?'attached':'visible',timeout:15000});await wait(600)
  const before=detailGets
  async function routeAccount(accountId){
   await p.evaluate(({id,accountId})=>{
    const u=new URL(location.href);u.searchParams.set('view','all');u.searchParams.set('emailId',id);u.searchParams.set('accountId',accountId)
    history.pushState(history.state,'',u);dispatchEvent(new PopStateEvent('popstate',{state:history.state}))
   },{id,accountId})
  }
  await routeAccount(other)
  for(let i=0;i<100&&detailGets===before;i++)await wait(25)
  assert.equal(detailGets,before+1,'same original after authorized account change must revalidate once')
  await body.waitFor({state:mode==='mobile'?'attached':'visible',timeout:15000})
  await wait(500);assert.equal(detailGets,before+1)
  assert.equal(await p.getByText('正在核实邮件原件...',{exact:true}).count(),0)
  deny=true
  await routeAccount(third)
  await p.getByText('邮件详情暂不可用，已清除旧正文。',{exact:true}).waitFor({state:mode==='mobile'?'attached':'visible',timeout:15000})
  await wait(400)
  assert.equal(detailGets,before+2,'denial must not cause automatic revalidation loop')
  assert.equal(await body.count(),0)
  assert.equal(await p.getByTestId('byl-inert-body-preview').count(),0)
  assert(!writes.length,JSON.stringify(writes))
  assert(!errors.length,errors.join(';'))
  assert(!external.length,external.join(';'))
  console.log(JSON.stringify({mode,sameOriginalRevalidatedOnce:true,denialNoRetry:true,bodyCleared:true,apiWrites:0,external:0,errors:0}))
  await p.unrouteAll({behavior:'wait'});await p.close()
 }
}finally{await browser.close()}
