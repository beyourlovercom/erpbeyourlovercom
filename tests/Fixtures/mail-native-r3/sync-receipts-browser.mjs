import assert from 'node:assert/strict'
const {chromium,devices}=await import(process.env.PLAYWRIGHT_MODULE||'playwright')
const base=process.env.MAIL_NATIVE_FIXTURE_URL||'http://127.0.0.1:46783/'
assert.equal(new URL(base).hostname,'127.0.0.1')
const mb='a'.repeat(32), id=mb+'~'+'b'.repeat(32)+'~inbox'
const b=await chromium.launch({headless:true,...(process.env.CHROME_PATH?{executablePath:process.env.CHROME_PATH}:{})})
try{
 for(const mode of ['desktop','mobile']){
  const p=await b.newPage(mode==='desktop'?{viewport:{width:1440,height:900}}:devices['iPhone 13'])
  const errors=[],posts=[],gets=[],external=[]
  let stalePoll=false
  p.on('pageerror',e=>errors.push(e.message))
  await p.clock.install()
  // Emulate visibilityState only; physical background OS scheduling is out of scope.
  await p.addInitScript(()=>Object.defineProperty(document,'visibilityState',{configurable:true,get:()=>window.__syncHidden?'hidden':'visible'}))
  await p.route('**/*',async r=>{
    const u=new URL(r.request().url())
    if(u.hostname!=='127.0.0.1'||u.pathname==='/api/private-leak'){external.push(u.pathname);return r.abort()}
    if(u.pathname==='/api/accounts'){
      const response=await r.fetch(),data=await response.json()
      for(const a of data.accounts??[])if(a.id===mb)a.bylSyncFolders=['inbox','sent']
      return r.fulfill({response,json:data})
    }
    if(u.pathname.startsWith('/api/byl-sync/')){
      const folder=u.pathname.split('/').at(-1),method=r.request().method()
      const receipt={state:'queued',requested:1800000000,completed:1799999990,pendingCount:1,messageCount:10}
      if(method==='POST'){
        posts.push(folder)
        if(folder==='inbox')return r.abort('failed') // lost response; existing queued state unchanged
        return r.fulfill({status:202,json:{...receipt,requested:1800000010}})
      }
      gets.push(folder)
      if(stalePoll&&folder==='inbox')return r.abort('failed')
      if(stalePoll&&folder==='sent')return r.fulfill({status:200,json:{...receipt,state:'idle',requested:1800000010,completed:1800000020}})
      return r.fulfill({status:200,json:receipt})
    }
    return r.continue()
  })
  await p.goto(base+'_fixture/erp-launch?source='+id)
  if(mode==='mobile'){
    await p.getByRole('button',{name:'返回邮件列表'}).click()
    await p.getByRole('button',{name:'打开邮箱导航'}).click()
  }
  const row=p.getByTestId('byl-folder-sync-status').first()
  await row.waitFor({timeout:15000})
  const button=p.getByRole('button',{name:'同步全部邮箱'})
  assert.equal(gets.length,0,'no immediate status poll')
  await button.click()
  await p.getByText(/同步任务：已受理 1，待核实 1，拒绝 0。受理不等于同步完成。/).waitFor({timeout:10000})
  assert.deepEqual(posts,['inbox','sent'])
  assert.match(await row.innerText(),/收件箱 排队.*已发送 排队/)
  const before=await row.getAttribute('title')
  assert.match(before,/本次请求待核实/)
  assert.match(before,/本次请求已受理/)
  assert.match(before,/请求 .*最近处理 .*北京时间/)
  await button.waitFor({state:'visible'})
  for(let i=0;i<20&&!(await button.isEnabled());i++)await p.waitForTimeout(100)
  assert.equal(await button.isEnabled(),true)
  const selectedBefore=new URL(p.url()).searchParams.get('emailId')
  let draft=null
  if(mode==='desktop'){
    await p.getByRole('button',{name:'回复',exact:true}).click()
    draft=p.getByPlaceholder(/输入回复内容/)
    await draft.fill('Synthetic draft survives read-only status refresh')
    await p.clock.runFor(800)
  }
  const readsBeforeHidden=gets.length
  await p.evaluate(()=>window.__syncHidden=true)
  await p.clock.fastForward(181000)
  assert.equal(gets.length,readsBeforeHidden,'hidden tab must not query status')
  assert.deepEqual(posts,['inbox','sent'])
  await p.evaluate(()=>window.__syncHidden=false)
  stalePoll=true
  await p.clock.fastForward(181000)
  await p.getByText('收件箱 状态待核实',{exact:true}).waitFor({timeout:10000})
  assert.match(await row.innerText(),/收件箱 状态待核实.*已发送 空闲/)
  const after=await row.getAttribute('title')
  assert.match(after,/上次已核实状态 排队/)
  assert.match(after,/本次请求待核实/)
  assert.match(after,/请求 .*最近处理 .*北京时间/)
  assert.deepEqual(posts,['inbox','sent'])
  assert.equal(new URL(p.url()).searchParams.get('emailId'),selectedBefore,'selected original survives poll')
  if(draft)assert.equal(await draft.inputValue(),'Synthetic draft survives read-only status refresh')
  assert.equal(errors.length,0,errors.join(';'))
  assert.equal(external.length,0,external.join(';'))
  assert.equal(await p.evaluate(()=>document.documentElement.scrollWidth-innerWidth),0)
  console.log(JSON.stringify({mode,unchangedQueuedUncertain:true,explicit202Accepted:true,staleLastReceipt:true,folderStates:true,timestamps:true,posts:posts.length,readPolls:gets.length,hiddenGuard:true,noInitialPoll:true,selectedOriginalPreserved:true,desktopDraftPreserved:mode==='desktop',errors:0,external:0,overflow:0,actualSync:0}))
  await p.unrouteAll({behavior:'wait'})
  await p.close()
 }
}finally{await b.close()}
