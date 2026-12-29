import assert from 'node:assert/strict'
const {chromium,devices}=await import(process.env.PLAYWRIGHT_MODULE||'playwright')
const base=process.env.MAIL_NATIVE_FIXTURE_URL||'http://127.0.0.1:46786/'
assert.equal(new URL(base).hostname,'127.0.0.1')
const mb='a'.repeat(32)
const browser=await chromium.launch({headless:true,...(process.env.CHROME_PATH?{executablePath:process.env.CHROME_PATH}:{})})
const wait=ms=>new Promise(r=>setTimeout(r,ms))
try{
 for(const mode of ['desktop','mobile']){
  const p=await browser.newPage(mode==='desktop'?{viewport:{width:1440,height:900}}:devices['iPhone 13'])
  const writes=[],errors=[],external=[]
  let inFlight=0,maxInFlight=0,stage='deny',lostId=''
  p.on('pageerror',e=>errors.push(e.message))
  await p.route('**/*',async r=>{
    const u=new URL(r.request().url()),method=r.request().method()
    if(u.hostname!=='127.0.0.1'||u.pathname==='/api/private-leak'){external.push(u.pathname);return r.abort()}
    if(method==='POST'&&u.pathname.endsWith('/send')){writes.push({method,path:u.pathname});return r.abort()}
    if((method==='POST'||method==='PATCH')&&/^\/api\/drafts(?:\/[a-f0-9]{32})?$/.test(u.pathname)){
      const payload=r.request().postDataJSON(),attemptStage=stage
      writes.push({method,path:u.pathname,payload})
      inFlight++;maxInFlight=Math.max(maxInFlight,inFlight)
      try{
        if(attemptStage==='deny')return await r.fulfill({status:403,json:{error:{message:'Synthetic forbidden'}}})
        if(attemptStage==='lost'){
          const response=await r.fetch();assert.equal(response.status(),200)
          lostId=(await response.json()).draft.id
          return await r.fulfill({status:503,json:{error:{message:'Synthetic accepted response lost'}}})
        }
        if(attemptStage==='slow')await wait(900)
        return await r.continue()
      }finally{inFlight--}
    }
    return r.continue()
  })
  await p.goto(base+'_fixture/erp-launch')
  await p.goto(base+'compose?accountId='+mb)
  const subject=p.getByPlaceholder('输入邮件主题...')
  await subject.waitFor()
  await wait(1000)
  assert.equal(writes.length,0,'blank editor must not autosave')
  await subject.fill('Denied '+mode)
  const alert=p.getByRole('alert').filter({hasText:'保存权限未通过'})
  await alert.waitFor()
  await subject.fill('Manual first '+mode);await wait(1300)
  assert.equal(writes.length,1,'403 must latch; editing does not auto retry')
  stage='lost'
  await p.getByRole('button',{name:'手动保存并核对'}).click()
  await p.getByRole('alert').filter({hasText:'保存结果待核实'}).waitFor()
  assert(lostId)
  await subject.fill('Edited after loss '+mode);await wait(1300)
  assert.equal(writes.length,2,'503 must latch without repeat POST')
  stage='ok'
  await p.getByRole('button',{name:'手动保存并核对'}).click()
  await p.waitForURL('**/compose?**draftId='+lostId+'**')
  for(let i=0;i<25&&writes.length<4;i++)await wait(100)
  assert.equal(writes[1].payload.composeToken,writes[2].payload.composeToken)
  assert.equal(writes[1].payload.subject,writes[2].payload.subject,'retry exact lost snapshot, not new content')
  assert.equal(writes[3].method,'PATCH')
  await wait(900)
  const drafts=()=>p.evaluate(async()=> (await (await fetch('/api/drafts')).json()).drafts)
  let current=(await drafts()).find(d=>d.id===lostId)
  assert.equal(current.subject,'Edited after loss '+mode)
  assert.equal((await drafts()).filter(d=>d.subject.endsWith(mode)).length,1,'no duplicate draft after lost POST')
  stage='slow'
  await subject.fill('Concurrent first '+mode)
  for(let i=0;i<30&&writes.length<5;i++)await wait(100)
  await subject.fill('Concurrent final '+mode)
  await p.locator('input[type=file]').setInputFiles({name:'fixture.txt',mimeType:'text/plain',buffer:Buffer.from('synthetic file')})
  for(let i=0;i<40;i++){current=(await drafts()).find(d=>d.id===lostId);if(current?.subject==='Concurrent final '+mode&&current.attachments?.length===1)break;await wait(150)}
  assert.equal(current.subject,'Concurrent final '+mode)
  assert.equal(current.attachments.length,1)
  // Unknown PATCH already committed: read-back must adopt the exact revision, not repeat it.
  stage='lost'; const beforeUnknownPatch=writes.length
  await subject.fill('Lost PATCH '+mode)
  await p.getByRole('alert').filter({hasText:'保存结果待核实'}).waitFor()
  await subject.fill('After PATCH recovery '+mode);await wait(1300)
  assert.equal(writes.length,beforeUnknownPatch+1)
  stage='ok'
  await p.getByRole('button',{name:'手动保存并核对'}).click()
  for(let i=0;i<30;i++){current=(await drafts()).find(d=>d.id===lostId);if(current?.subject==='After PATCH recovery '+mode)break;await wait(100)}
  assert.equal(current.subject,'After PATCH recovery '+mode)
  assert.equal(writes.length,beforeUnknownPatch+2,'one lost PATCH plus one new revision, not a duplicate')
  const stable=writes.length;await wait(1500);assert.equal(writes.length,stable,'successful save may not loop')
  assert.equal(maxInFlight,1)
  await p.reload();await subject.waitFor();await wait(1300)
  assert.equal(await subject.inputValue(),'After PATCH recovery '+mode)
  assert.equal(writes.length,stable,'reloading saved draft may not write')
  // Forced reload after unknown create keeps only opaque identity in URL and exact GET restores.
  await p.goto(base+'compose?accountId='+mb)
  await subject.waitFor()
  stage='lost'
  await subject.fill('Reload lost create '+mode)
  await p.getByRole('alert').filter({hasText:'保存结果待核实'}).waitFor()
  const reloadId=lostId
  assert(/composeToken=[a-f0-9]{32}/.test(p.url()))
  const beforeReload=writes.length
  p.once('dialog',d=>d.accept())
  stage='ok'
  await p.reload()
  await p.waitForURL('**/compose?**draftId='+reloadId+'**')
  await subject.waitFor()
  assert.equal(await subject.inputValue(),'Reload lost create '+mode)
  await wait(1000)
  assert.equal(writes.length,beforeReload,'opaque-token GET recovery may not write')
  assert(!writes.some(w=>w.path.endsWith('/send')))
  assert.equal(errors.length,0,errors.join(';'))
  assert.equal(external.length,0,external.join(';'))
  console.log(JSON.stringify({mode,denyWrites:1,unknownPostWrites:1,exactRetry:true,uniqueDraft:1,maxInFlight,attachmentPreserved:true,concurrentEdit:true,restore:true,unknownPatchReadback:true,unknownCreateReload:true,sends:0,writes:writes.length}))
  await p.unrouteAll({behavior:'wait'});await p.close()
 }
}finally{await browser.close()}
