import assert from 'node:assert/strict'
const {chromium,devices}=await import(process.env.PLAYWRIGHT_MODULE||'playwright')
const base=process.env.MAIL_NATIVE_FIXTURE_URL||'http://127.0.0.1:46784/'
assert.equal(new URL(base).hostname,'127.0.0.1')
const mb='a'.repeat(32),id=c=>mb+'~'+c.repeat(32)+'~inbox'
const browser=await chromium.launch({headless:true,...(process.env.CHROME_PATH?{executablePath:process.env.CHROME_PATH}:{})})
async function pageFor(mode,role='generic'){
 const p=await browser.newPage(mode==='desktop'?{viewport:{width:1440,height:900}}:devices['iPhone 13'])
 const calls=[],errors=[],external=[]
 let expired=false
 p.on('pageerror',e=>errors.push(e.message))
 await p.route('**/*',async r=>{
  const u=new URL(r.request().url()),method=r.request().method()
  if(u.hostname!=='127.0.0.1'||u.pathname==='/api/private-leak'){external.push(u.pathname);return r.abort()}
  calls.push([method,u.pathname])
  if(method==='POST'&&u.pathname.endsWith('/send'))return r.abort()
  if(expired&&u.pathname==='/api/emails/'+id('b'))return r.fulfill({status:404,json:{error:{message:'Synthetic expired'}}})
  if(role!=='generic'&&u.pathname==='/api/accounts'){
    const response=await r.fetch(),data=await response.json()
    for(const a of data.accounts??[])if(a.id===mb)a.bylComposeCapabilities={...a.bylComposeCapabilities,multipleRecipients:false,aliasOnly:role==='greta'}
    return r.fulfill({response,json:data})
  }
  return r.continue()
 })
 return {p,calls,errors,external,expire:()=>{expired=true}}
}
async function draft(p,source){
 return p.evaluate(async source=>(await (await fetch('/api/drafts')).json()).drafts.find(d=>d.sourceNativeId===source&&d.kind==='reply'),source)
}
async function awaitDraft(p,source,predicate){
 for(let i=0;i<30;i++){const d=await draft(p,source);if(d&&predicate(d))return d;await p.waitForTimeout(150)}
 assert.fail('expected synthetic draft not observed')
}
async function finish(t){assert(!t.calls.some(([method,path])=>method==='POST'&&path.endsWith('/send')));assert.equal(t.errors.length,0,t.errors.join(';'));assert.equal(t.external.length,0,t.external.join(';'));assert.equal(await t.p.evaluate(()=>document.documentElement.scrollWidth-innerWidth),0);await t.p.unrouteAll({behavior:'wait'});await t.p.close()}
try{
 const t=await pageFor('desktop'),p=t.p
 await p.goto(base+'_fixture/erp-launch?source='+id('b'))
 await p.getByRole('button',{name:'回复全部',exact:true}).click()
 await p.waitForURL('**/compose?**')
 const notice=p.getByTestId('byl-reply-all-notice')
 await notice.getByText(/已填入核实的回复地址/).waitFor()
 const first=await awaitDraft(p,id('b'),d=>d.to==='buyer@example.invalid'&&d.cc?.toLowerCase()==='cc@example.invalid'&&!d.bcc)
 assert.equal(first.kind,'reply');assert.equal(first.sourceNativeId,id('b'))
 // Existing normal reply stays unchanged until explicit user action.
 await p.goto(base+'_fixture/erp-launch?source='+id('c'))
 await p.getByRole('button',{name:'回复全部',exact:true}).waitFor()
 const seeded=await p.evaluate(async source=>(await (await fetch('/api/drafts',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({accountId:'a'.repeat(32),sourceNativeId:source,kind:'reply',to:'new@example.invalid',subject:'Re: Existing',bodyText:'Existing synthetic draft',bodyHtml:'',cc:'',bcc:''})})).json()).draft,id('c'))
 assert(seeded?.id)
 await p.getByRole('button',{name:'回复全部',exact:true}).click()
 await notice.getByText(/已打开原回复草稿/).waitFor()
 const unchanged=await draft(p,id('c'));assert.equal(unchanged.id,seeded.id);assert.equal(unchanged.cc,'');assert.equal(unchanged.bodyText,'Existing synthetic draft')
 await p.getByRole('button',{name:'添加核实的全部抄送地址'}).click()
 await notice.getByText(/原草稿正文、原收件人及密送保留/).waitFor()
 const updated=await awaitDraft(p,id('c'),d=>d.cc?.toLowerCase()==='cc@example.invalid')
 assert.equal(updated.id,seeded.id);assert.equal(updated.to,seeded.to);assert.equal(updated.bodyText,seeded.bodyText);assert.equal(updated.bcc,'')
 await p.goto(base+'_fixture/erp-launch?source='+id('c'))
 await p.getByText(/已有多收件人或密送草稿/).waitFor()
 await p.getByRole('button',{name:'回复',exact:true}).click()
 await p.waitForURL('**/compose?**')
 await p.getByText('CC@example.invalid',{exact:false}).first().waitFor()
 assert.equal((await draft(p,id('c'))).cc?.toLowerCase(),'cc@example.invalid')
 await finish(t)
 console.log(JSON.stringify({mode:'desktop',canonicalReplyAll:true,existingDraftUnchanged:true,explicitCcMerge:true,quickReplyProtected:true,send:0}))
 const m=await pageFor('mobile')
 await m.p.goto(base+'_fixture/erp-launch?source='+id('b'))
 await m.p.getByRole('button',{name:'回复全部',exact:true}).click()
 await m.p.getByTestId('byl-reply-all-notice').getByText(/已打开原回复草稿/).waitFor()
 assert.equal((await draft(m.p,id('b'))).id,first.id)
 await finish(m); console.log(JSON.stringify({mode:'mobile',nativeAction:true,existingDraftPreserved:true,send:0}))
 for(const role of ['vita','greta']){
  const v=await pageFor('desktop',role)
  await v.p.goto(base+'_fixture/erp-launch?source='+id('b'))
  await v.p.getByRole('button',{name:'回复',exact:true}).waitFor()
  assert.equal(await v.p.getByRole('button',{name:'回复全部',exact:true}).count(),0)
  await v.p.goto(base+'compose?replyAllTo='+encodeURIComponent(id('b')))
  await v.p.getByTestId('byl-reply-all-notice').getByText(/无法核实当前原件或全部回复权限/).waitFor()
  assert(!v.calls.some(([method,path])=>method==='POST'&&path==='/api/drafts'))
  await finish(v);console.log(JSON.stringify({role,hidden:true,forgedRouteDenied:true,send:0}))
 }
 const f=await pageFor('desktop')
 await f.p.goto(base+'_fixture/erp-launch?source='+id('b'))
 await f.p.getByRole('button',{name:'回复全部',exact:true}).waitFor()
 await f.p.goto(base+'compose?replyAllTo='+encodeURIComponent(id('b'))+'&recipient=forged%40example.invalid')
 await f.p.getByTestId('byl-reply-all-notice').getByText(/无法核实当前原件或全部回复权限/).waitFor()
 f.expire()
 await f.p.goto(base+'compose?replyAllTo='+encodeURIComponent(id('b')))
 await f.p.getByTestId('byl-reply-all-notice').getByText(/无法核实当前原件或全部回复权限/).waitFor()
 assert(!f.calls.some(([method,path])=>method==='POST'&&path==='/api/drafts'))
 await finish(f);console.log(JSON.stringify({forgedRecipientDenied:true,expiredSourceDenied:true,noDraftWrite:true,send:0}))
}finally{await browser.close()}
