/** Owner-only, temporary loopback UAT. Never point at an existing DB or use real credentials. */
import {writeFile,rm,stat} from 'node:fs/promises'
import path from 'node:path'
import {createDisposableRun,assertRuntimeEnvironment,cleanupDisposableRun,runManagedChild} from './e2e-environment.mjs'

const output=process.argv[2]
if(!output||!path.isAbsolute(output))throw new Error('Provide an absolute owner-only access-file path outside the repository.')
const dir=await stat(path.dirname(output))
if(!dir.isDirectory()||(dir.mode&0o077)!==0)throw new Error('Access-file directory must be owner-only.')
process.env.BYL_E2E_BROWSER='chrome'
process.env.BYL_E2E_SUITE='ticket-os-claims'
const stop=new AbortController()
for(const sig of ['SIGINT','SIGTERM','SIGHUP'])process.once(sig,()=>stop.abort())
const run=await createDisposableRun()
const env={...run.env,ERP_TICKET_OS_ENABLED:'true',SESSION_COOKIE:'ticket_ui8_'+run.runId.replace(/-/g,'')}
let served
let ready=false
try{
  assertRuntimeEnvironment(env,run.runRoot)
  const opts={env,signal:stop.signal}
  await runManagedChild('npm',['run','build'],opts)
  await runManagedChild('php',['tests/e2e/support/provision-users.php','--runtime-preflight'],opts)
  await runManagedChild('php',['artisan','migrate','--force'],opts)
  assertRuntimeEnvironment(env,run.runRoot,{allowPopulatedDatabase:true})
  await runManagedChild('php',['tests/e2e/support/provision-users.php'],opts)
  await runManagedChild('php',['tests/e2e/support/provision-ticket-owner-preview.php'],opts)
  served=runManagedChild('php',['artisan','serve','--host=127.0.0.1','--port='+run.port],{...opts,timeout:4*3600*1000,stdio:'ignore'}).catch(error=>{if(!stop.signal.aborted)console.error(error.message);stop.abort()})
  for(let i=0;i<60&&!stop.signal.aborted;i++){
    try{const r=await fetch(env.APP_URL+'/login',{signal:AbortSignal.timeout(1000)});if(r.ok){ready=true;break}}catch{}
    await new Promise(resolve=>setTimeout(resolve,500))
  }
  if(!ready)throw new Error('Loopback preview did not become ready.')
  const email='authorized-'+run.runId.replace(/[^a-z0-9]/gi,'')+'@byl-e2e.invalid'
  await writeFile(output,JSON.stringify({url:env.APP_URL+'/ticket-os',login:env.APP_URL+'/login',email,password:env.BYL_E2E_ACTIVE_PASSWORD,process_id:process.pid,expires_at:new Date(Date.now()+4*3600*1000).toISOString(),scope:'synthetic loopback only'},null,2),{mode:0o600,flag:'wx'})
  console.log('OWNER_PREVIEW_READY '+env.APP_URL+'/ticket-os')
  await served
}finally{
  stop.abort()
  if(served)await served
  if(ready)await rm(output,{force:true})
  await cleanupDisposableRun(run.runRoot)
  console.log('OWNER_PREVIEW_CLEANUP=PASS')
}
