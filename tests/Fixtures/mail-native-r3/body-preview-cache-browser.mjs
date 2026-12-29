import assert from 'node:assert/strict'
const {chromium,devices}=await import(process.env.PLAYWRIGHT_MODULE||'playwright')
const base=process.env.MAIL_NATIVE_FIXTURE_URL||'http://127.0.0.1:46785/'
assert.equal(new URL(base).hostname,'127.0.0.1')
const mb='a'.repeat(32),id=c=>mb+'~'+c.repeat(32)+'~inbox',a=id('b'),b=id('d')
const browser=await chromium.launch({headless:true,...(process.env.CHROME_PATH?{executablePath:process.env.CHROME_PATH}:{})})
const wait=ms=>new Promise(r=>setTimeout(r,ms))
try{
 for(const mode of (process.env.MAIL_NATIVE_CACHE_TEST_MODE?[process.env.MAIL_NATIVE_CACHE_TEST_MODE]:['desktop','mobile'])){
  const p=await browser.newPage(mode==='desktop'?{viewport:{width:1440,height:900}}:devices['iPhone 13'])
  const errors=[],external=[],gets=[],writes=[]
  let deny=false,delay=900
  const readMarkResponses=[]
  p.on('response',response=>{if(response.request().method()==='PATCH'&&new URL(response.url()).pathname==='/api/emails/'+b)readMarkResponses.push(response.status())})
  await p.addInitScript(()=>Object.defineProperty(document,'visibilityState',{configurable:true,get:()=>window.__previewHidden?'hidden':'visible'}))
  p.on('pageerror',e=>errors.push(e.message))
  await p.route('**/*',async route=>{
    const u=new URL(route.request().url()),method=route.request().method()
    if(u.hostname!=='127.0.0.1'||u.pathname==='/api/private-leak'){external.push(u.pathname);return route.abort()}
    if(method!=='GET')writes.push([method,u.pathname])
    if(method==='POST'&&u.pathname.endsWith('/send'))return route.abort()
    if(method==='GET'&&[a,b].some(x=>u.pathname==='/api/emails/'+x)){
      const source=u.pathname.endsWith(a)?a:b,label=source===a?'A_BODY_FIXTURE':'B_BODY_FIXTURE'
      gets.push(source)
      const denied=deny&&source===a
      const response=denied?null:await route.fetch()
      await wait(delay)
      if(denied)return route.fulfill({status:403,json:{error:{message:'Synthetic access revoked'}}})
      const body=await response.json()
      if(body.email){body.email.bodyHtml='<p>'+label+'</p><table><tr><td>Exact table</td></tr></table><a href="https://example.invalid">Inert link text</a><img src="data:image/png;base64,iVBORw0KGgo="><script>window.previewXss=1</script>';body.email.bodyText=label}
      return route.fulfill({response,json:body})
    }
    return route.continue()
  })
  const preview=p.getByTestId('byl-inert-body-preview')
  const read=label=>p.getByText(label,{exact:true}).last()
  async function verified(label){
    await read(label).waitFor({timeout:15000})
    await p.getByRole('button',{name:'转发原邮件',exact:true}).waitFor({timeout:15000})
    assert.equal(await preview.count(),0)
  }
  async function clickSource(subject){
    if(mode==='mobile')await p.getByRole('button',{name:'返回邮件列表'}).click()
    await p.getByText(subject,{exact:true}).first().click()
  }
  await p.goto(base+'_fixture/erp-launch?source='+a)
  await verified('A_BODY_FIXTURE')
  const aInitial=gets.filter(x=>x===a).length
  await clickSource('Order #58242')
  assert.equal(await preview.count(),0,'unviewed B must not have preview')
  await verified('B_BODY_FIXTURE')
  if(process.env.MAIL_NATIVE_REQUIRE_UNREAD==='1'){
    // GET intentionally injects a distinct body; PATCH returns the untouched canonical body.
    // The read-state receipt must not overwrite the freshly verified original.
    const deadline=Date.now()+5000
    while(!readMarkResponses.length&&Date.now()<deadline)await wait(25)
    assert(writes.some(([method,path])=>method==='PATCH'&&path==='/api/emails/'+b),'fresh B selected: exact unread mark must be requested')
    assert.equal(readMarkResponses[0],200,'canonical read mark must be accepted')
    await wait(150)
    await verified('B_BODY_FIXTURE')
  }
  const bInitial=gets.filter(x=>x===b).length
  // Returning to A: cached body is visible before the delayed exact GET.
  const start=Date.now()
  await clickSource('Shipping update #58241')
  await preview.waitFor({timeout:500})
  const firstPaintMs=Date.now()-start
  assert((await preview.innerText()).includes('A_BODY_FIXTURE'))
  assert.equal(await preview.locator('a,img,script,iframe,form,button,[href],[src],[style]').count(),0)
  assert.equal(await preview.locator('table').count(),1)
  assert.equal(await p.getByRole('button',{name:'转发原邮件',exact:true}).count(),0)
  assert.equal(await p.getByRole('link',{name:'导出 .eml'}).count(),0)
  assert.equal(await p.getByTestId('byl-business-actions').count(),0)
  const reply=p.getByRole('button',{name:'回复',exact:true})
  if(await reply.count())assert.equal(await reply.isEnabled(),false)
  await p.keyboard.press('R')
  assert(!p.url().includes('/compose'))
  await verified('A_BODY_FIXTURE')
  assert.equal(gets.filter(x=>x===a).length,aInitial+1)
  assert.equal(gets.filter(x=>x===b).length,bInitial)
  // Denial clears body, all actionable detail and the prior-viewed cache.
  await clickSource('Order #58242');await verified('B_BODY_FIXTURE')
  deny=true
  await clickSource('Shipping update #58241');await preview.waitFor()
  await p.getByText('邮件详情暂不可用，已清除旧正文。',{exact:true}).waitFor()
  assert.equal(await preview.count(),0)
  assert.equal(await read('A_BODY_FIXTURE').count(),0)
  assert.equal(await p.getByTestId('byl-business-actions').count(),0)
  deny=false
  // Re-open previously visited A: denial invalidated its cache; no immediate cached preview.
  await clickSource('Order #58242');await verified('B_BODY_FIXTURE')
  await clickSource('Shipping update #58241')
  assert.equal(await preview.count(),0)
  await verified('A_BODY_FIXTURE')
  // A pending cached view must be removed synchronously on hidden tab; late result cannot expose it.
  await clickSource('Order #58242');await verified('B_BODY_FIXTURE')
  await clickSource('Shipping update #58241');await preview.waitFor()
  await p.evaluate(()=>{window.__previewHidden=true;document.dispatchEvent(new Event('visibilitychange'))})
  assert.equal(await preview.count(),0)
  await wait(delay+150)
  assert.equal(await read('A_BODY_FIXTURE').count(),0)
  await p.evaluate(()=>{window.__previewHidden=false;document.dispatchEvent(new Event('visibilitychange'))})
  await verified('A_BODY_FIXTURE')
  assert.equal(await p.evaluate(()=>!!window.previewXss),false)
  assert.equal(await p.evaluate(()=>document.documentElement.scrollWidth-innerWidth),0)
  assert.equal(errors.length,0,errors.join(';'))
  assert.equal(external.length,0,external.join(';'))
  assert(!writes.some(([method,path])=>method==='POST'&&path.endsWith('/send')))
  if(process.env.MAIL_NATIVE_REQUIRE_UNREAD==='1')assert.equal(writes.filter(([method,path])=>method==='PATCH'&&path==='/api/emails/'+b).length,1,'no duplicate automatic read mark')
  console.log(JSON.stringify({mode,firstPaintMs,artificialExactGetDelayMs:delay,oneFullGetPerSelection:true,bodyOnlyInert:true,denialClears:true,hiddenClears:true,revalidateOnVisible:true,noActionsPending:true,send:0,errors:0,external:0,overflow:0}))
  await p.unrouteAll({behavior:'wait'});await p.close()
 }
}finally{await browser.close()}
