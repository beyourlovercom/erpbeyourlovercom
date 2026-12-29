import assert from 'node:assert/strict'
const {chromium,devices}=await import(process.env.PLAYWRIGHT_MODULE||'playwright')
const base=process.env.MAIL_NATIVE_FIXTURE_URL||'http://127.0.0.1:46223/'
assert.equal(new URL(base).hostname,'127.0.0.1')
const mb='a'.repeat(32),A=mb+'~'+'b'.repeat(32)+'~inbox'
const browser=await chromium.launch({headless:true,...(process.env.CHROME_PATH?{executablePath:process.env.CHROME_PATH}:{})})
const wait=ms=>new Promise(r=>setTimeout(r,ms))
const until=async(predicate,label)=>{for(let i=0;i<120;i++){if(await predicate())return;await wait(50)}throw new Error(label)}
try{
 for(const mode of ['desktop','mobile']){
  const p=await browser.newPage(mode==='desktop'?{viewport:{width:1440,height:900}}:devices['iPhone 13'])
  let reorder=false,accountDown=false,detailGets=0,refreshAccounts=0,refreshLists=0,holdNext=false,releaseHeld=null,denyNext=false
  const errors=[],external=[],unsafe=[]
  p.on('pageerror',e=>errors.push(e.message))
  await p.clock.install()
  await p.addInitScript(()=>Object.defineProperty(document,'visibilityState',{configurable:true,get:()=>window.__silentHidden?'hidden':'visible'}))
  await p.route('**/*',async route=>{
   const u=new URL(route.request().url()),m=route.request().method()
   if (u.hostname!=='127.0.0.1'){external.push(u.pathname);return route.abort()}
   if(m!=='GET'&&u.pathname.startsWith('/api/')){unsafe.push([m,u.pathname]);return route.abort()}
   if(u.pathname==='/api/accounts'){
    refreshAccounts++
    if(accountDown)return route.fulfill({status:503,json:{error:{message:'Synthetic directory unavailable'}}})
    return route.continue()
   }
   if(u.pathname==='/api/emails'){
    if(u.searchParams.get('refresh')==='true')refreshLists++
    const response=await route.fetch(),data=await response.json()
    const first=(data.emails??[]).find(e=>e.id===A)||(data.emails??[])[0]
    if(first&&u.searchParams.get('view')!=='new'){
     const a={...first,id:A,subject:'Silent stable source A',isRead:true,isNew:false}
     const extras=Array.from({length:6},(_,i)=>({...a,id:mb+'~'+String(i+1).repeat(32)+'~inbox',subject:'Synthetic reorder '+(i+1),date:'2026-12-28T00:00:00Z'}))
     data.emails=reorder?[...extras,a]:[a,...extras];data.hasMore=false;data.nextOffset=7
    }
    return route.fulfill({response,json:data})
   }
   if(u.pathname==='/api/emails/'+A){
    detailGets++
    if(denyNext){denyNext=false;return route.fulfill({status:403,json:{error:{message:'Synthetic exact read revoked'}}})}
    const response=await route.fetch(),body=await response.json()
    body.email.bodyHtml='<p>SILENT_STABLE_BODY_A</p>';body.email.bodyText='SILENT_STABLE_BODY_A';body.email.isRead=true;body.email.isNew=false
    if(holdNext){holdNext=false;await new Promise(r=>{releaseHeld=r})}
    return route.fulfill({response,json:body})
   }
   return route.continue()
  })
  await p.goto(base+'_fixture/erp-launch?source='+A)
  await p.goto(base+'?view=history&accountId='+mb+'&emailId='+A)
  const body=p.getByText('SILENT_STABLE_BODY_A',{exact:true}).last()
  await body.waitFor({state:mode==='mobile'?'attached':'visible',timeout:15000})
  const exact=()=>new URL(p.url()).searchParams.get('emailId')===A
  const count=()=>body.count()
  const waiting=()=>p.getByText('正在核实邮件原件...',{exact:true}).count()
  const tick=async()=>{const before=refreshAccounts;await p.clock.fastForward(181000);await until(()=>refreshAccounts>before,'silent accounts read');await wait(250)}
  const baseline=detailGets
  reorder=true
  await tick();await until(async()=>await p.getByText('Synthetic reorder 6',{exact:true}).count()>0,'reordered list')
  const cards=p.locator('.mail-card')
  assert.equal(await cards.count(),7)
  assert.match(await cards.nth(6).innerText(),/Silent stable source A/)
  assert(exact(), 'selected exact original must not change when its index changes')
  assert.equal(await count(),1);assert.equal(await waiting(),0);assert.equal(detailGets,baseline,'normal reorder no unnecessary body GET')
  accountDown=true;await tick();await until(async()=>await count()===0,'directory failure clears body')
  assert(exact());assert.equal(detailGets,baseline);assert.equal(await p.getByTestId('byl-inert-body-preview').count(),0)
  accountDown=false;holdNext=true;await tick();await until(()=>!!releaseHeld,'one fresh recovery detail begins')
  assert.equal(detailGets,baseline+1);assert.equal(await count(),0)
  // A late response after the visible scope changes must not restore body.
  await p.evaluate(()=>{window.__silentHidden=true;document.dispatchEvent(new Event('visibilitychange'))})
  releaseHeld();releaseHeld=null
  await wait(250);assert.equal(await count(),0);assert.equal(await p.getByTestId('byl-inert-body-preview').count(),0)
  await p.evaluate(()=>{window.__silentHidden=false;document.dispatchEvent(new Event('visibilitychange'))})
  await until(async()=>await count()===1,'fresh visible exact recovery')
  assert.equal(detailGets,baseline+2);assert(exact())
  // A new authority outage and restoration may fetch once, but explicit detail
  // denial must clear everything and never be retried by another silent poll.
  accountDown=true;await tick();await until(async()=>await count()===0,'second directory outage')
  accountDown=false;denyNext=true;await tick()
  await p.getByText('邮件详情暂不可用，已清除旧正文。',{exact:true}).waitFor({state:'attached',timeout:15000})
  assert.equal(detailGets,baseline+3);assert.equal(await count(),0)
  await tick();await wait(250)
  assert.equal(detailGets,baseline+3,'403 must not trigger another silent exact GET')
  await p.evaluate(()=>{window.__silentHidden=true;document.dispatchEvent(new Event('visibilitychange'))})
  await p.evaluate(()=>{window.__silentHidden=false;document.dispatchEvent(new Event('visibilitychange'))})
  await wait(250)
  assert.equal(detailGets,baseline+3,'visibility changes cannot silently retry a denied exact original')
  assert(exact());assert.equal(await p.getByTestId('byl-inert-body-preview').count(),0)
  assert(!unsafe.length,JSON.stringify(unsafe));assert(!external.length);assert(!errors.length,errors.join(';'))
  console.log(JSON.stringify({mode,reorderIndex1to7:true,sameOriginal:true,normalNoBodyFetch:true,directory503Clears:true,recovery200OneFreshGet:true,lateHiddenDiscarded:true,visibleFreshGet:true,detail403NoRetry:true,apiWrites:0,external:0,errors:0}))
  await p.unrouteAll({behavior:'wait'});await p.close()
 }
}finally{await browser.close()}
