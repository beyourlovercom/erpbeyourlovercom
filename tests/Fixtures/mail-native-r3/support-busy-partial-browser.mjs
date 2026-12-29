import assert from 'node:assert/strict'
const {chromium,devices}=await import(process.env.PLAYWRIGHT_MODULE||'playwright')
const base=process.env.MAIL_NATIVE_FIXTURE_URL||'http://127.0.0.1:46223/'
assert.equal(new URL(base).hostname,'127.0.0.1')
const personal='a'.repeat(32),support='f'.repeat(32),A=personal+'~'+'b'.repeat(32)+'~inbox',B=support+'~'+'c'.repeat(32)+'~inbox'
const browser=await chromium.launch({headless:true,...(process.env.CHROME_PATH?{executablePath:process.env.CHROME_PATH}:{})})
const wait=ms=>new Promise(r=>setTimeout(r,ms))
const until=async(predicate,label)=>{for(let i=0;i<140;i++){if(await predicate())return;await wait(50)}throw new Error(label)}
try{
 for(const mode of ['desktop','mobile']){
  const p=await browser.newPage(mode==='desktop'?{viewport:{width:1440,height:900}}:devices['iPhone 13'])
  let busy=false,deny=false,extraPage=false,accountGets=0,detailGets=0
  const omitted=new Set(),unsafe=[],external=[],errors=[]
  p.on('pageerror',e=>errors.push(e.message))
  await p.clock.install()
  await p.route('**/*',async route=>{
   const u=new URL(route.request().url()),method=route.request().method()
   if(u.hostname!=='127.0.0.1'){external.push(u.pathname);return route.abort()}
   if(method!=='GET'&&u.pathname.startsWith('/api/')){unsafe.push([method,u.pathname]);return route.abort()}
   if(u.pathname==='/api/accounts'){
    accountGets++
    if(deny)return route.fulfill({status:503,json:{error:{message:'Synthetic directory denied'}}})
    const raw=await route.fetch(),data=await raw.json(),a=data.accounts[0]
    const a1={...a,id:personal,email:'personal@example.invalid',bylUnreadAvailable:true,access:{...a.access,canRead:true}}
    const a2={...a,id:support,email:'support@example.invalid',bylUnreadAvailable:true,access:{...a.access,canRead:true,canWrite:false,canSend:false}}
    return route.fulfill({response:raw,json:{accounts:busy?[a1]:[a1,a2],bylSupportArchiveBusy:busy}})
   }
   if(u.pathname==='/api/emails'){
    const raw=await route.fetch(),data=await raw.json(),first=data.emails?.[0]
    const a={...first,id:A,accountId:personal,originalMessageId:'b'.repeat(32),subject:'Personal stable synthetic A',isRead:true,isNew:false}
    const b={...a,id:B,accountId:support,originalMessageId:'c'.repeat(32),subject:'Support synthetic B'}
    const extra={...a,id:personal+'~'+'d'.repeat(32)+'~inbox',subject:'Personal frozen extra C'}
    const source=u.searchParams.get('accountId'),session=u.searchParams.get('unreadSession')
    if(busy&&session&&!source)omitted.add(session)
    const partial=!source&&(busy||!!session&&omitted.has(session))
    const later=extraPage&&!partial&&!source&&Number(u.searchParams.get('offset')||0)>0
    return route.fulfill({response:raw,json:{emails:later?[extra]:source===personal||partial?[a]:source===support?[b]:[a,b],hasMore:extraPage&&!partial&&!source&&!later,nextOffset:later?3:2,bylUnreadCounts:partial?{[personal]:4}:{[personal]:4,[support]:3},bylPartialSupport:partial,bylPartialSupportAccountId:partial?support:undefined}})
   }
   if(u.pathname==='/api/emails/'+A){
    detailGets++
    const raw=await route.fetch(),data=await raw.json()
    data.email.bodyHtml='<p>PERSONAL_VERIFIED_BODY</p>';data.email.bodyText='PERSONAL_VERIFIED_BODY';data.email.isRead=true;data.email.isNew=false
    return route.fulfill({response:raw,json:data})
   }
   if(u.pathname==='/api/emails/'+B){
    const raw=await route.fetch({url:base+'api/emails/'+A}),data=await raw.json()
    data.email.id=B;data.email.accountId=support;data.email.bodyHtml='<p>SUPPORT_SYNTHETIC_BODY</p>';data.email.bodyText='SUPPORT_SYNTHETIC_BODY';data.email.isRead=true;data.email.isNew=false
    return route.fulfill({response:raw,json:data})
   }
   return route.continue()
  })
  await p.goto(base+'_fixture/erp-launch?source='+A)
  await p.goto(base+'?view=history&accountId='+personal+'&emailId='+A)
  const body=p.getByText('PERSONAL_VERIFIED_BODY',{exact:true}).last()
  await body.waitFor({state:mode==='mobile'?'attached':'visible',timeout:15000})
  const start=detailGets
  const tick=async()=>{const before=accountGets;await p.clock.fastForward(181000);await until(()=>accountGets>before,'silent accounts read');await wait(250)}
  busy=true
  await tick()
  await p.getByTestId('byl-support-archive-busy').waitFor({state:'attached',timeout:15000})
  assert.equal(await body.count(),1,'freshly authorized disjoint personal original stays readable')
  assert.equal(detailGets,start,'disjoint outage must not re-fetch or invalidate personal original')
  assert.equal(await p.getByText('support@example.invalid',{exact:true}).count(),0)
  assert.equal(await p.getByTestId('byl-unread-total').textContent(),'—')
  await p.goto(base+'?view=new&emailId='+A)
  await p.getByTestId('byl-partial-support-list').waitFor({state:'attached',timeout:15000})
  assert.equal(await p.getByText('Support synthetic B',{exact:true}).count(),0)
  assert.equal(await p.getByText(/已加载全部/).count(),0)
  const allRead=p.getByRole('button',{name:'全部标为已读',exact:true})
  if(await allRead.count())assert(await allRead.first().isDisabled())
  busy=false
  await tick()
  await until(async()=>await p.getByTestId('byl-support-archive-busy').count()===0,'directory recovered')
  assert.equal(await p.getByTestId('byl-partial-support-list').count(),1,'same unavailable frozen source stays omitted for this visit')
  assert.equal(await p.getByText('Support synthetic B',{exact:true}).count(),0)
  await p.goto(base+'?view=new&emailId='+A)
  await until(async()=>await p.getByText('Support synthetic B',{exact:true}).count()>0,'fresh visit includes authorized recovered source')
  assert.equal(await p.getByTestId('byl-partial-support-list').count(),0)
  extraPage=true
  await p.goto(base+'?view=new')
  const loadMore=p.getByRole('button',{name:'加载更多邮件',exact:true})
  await until(async()=>await loadMore.count()>0||await p.getByText('Personal frozen extra C',{exact:true}).count()>0,'load-more available')
  if(await loadMore.count())await loadMore.first().click({timeout:3000}).catch(()=>undefined)
  await until(async()=>await p.getByText('Personal frozen extra C',{exact:true}).count()>0,'later frozen personal page')
  busy=true
  await tick()
  await p.getByTestId('byl-partial-support-list').waitFor({state:'attached',timeout:15000})
  assert.equal(await p.getByText('Personal frozen extra C',{exact:true}).count(),1,'busy source must not hide already loaded disjoint frozen row')
  assert.equal(await p.getByText('Support synthetic B',{exact:true}).count(),0)
  deny=true
  await tick()
  await until(async()=>await body.count()===0,'unknown/denied directory clears original')
  assert.equal(await p.getByTestId('byl-inert-body-preview').count(),0)
  assert(!unsafe.length,JSON.stringify(unsafe));assert(!external.length);assert(!errors.length,errors.join(';'))
  console.log(JSON.stringify({mode,personalReadableDuringSupportBusy:true,disjointNoRefetch:true,incompleteCount:true,partialNoFalseComplete:true,bulkDisabled:true,omittedSourceFrozen:true,sourceRecoveredOnNewVisit:true,previouslyLoadedPersonalPagePreserved:true,unknownDenies:true,apiWrites:0,external:0,errors:0}))
  await p.unrouteAll({behavior:'wait'});await p.close()
 }
}finally{await browser.close()}
