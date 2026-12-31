import {createDisposableRun,cleanupDisposableRun,runManagedChild,resolveLocalPlaywrightCli} from './e2e-environment.mjs'
let run
try {
 run=await createDisposableRun()
 const {env}=run
 Object.assign(env,{
  BYL_E2E_SHIPPING_EMAIL:'1',BYL_E2E_SUITE:'global-grid',
  BYL_SHIPPING_EMAIL_VERIFIED_SENDERS:'andy@beyourlover.com',BYL_SHIPPING_EMAIL_ENABLED:'false',BYL_SHIPPING_EMAIL_SENDER_VERIFIED:'false',
  BYL_SHIPPING_EMAIL_DUPLICATES_REVIEWED:'false',BYL_MAIL_SHIPPING_TRANSPORT_ENABLED:'false',
  ANDY_CORE_URL:'',ANDY_CORE_KEY_ID:'',ANDY_CORE_SHARED_SECRET:'',
  KOL_EMAIL_CENTER_ENABLED:'false',KOL_WOO_EMAIL_MANAGEMENT_ENABLED:'false',
  SHIPOUT_PRODUCTION_DISPATCH_ENABLED:'false',SHIPOUT_PRODUCTION_READ_ENABLED:'false',
 })
 for(const [cmd,args] of [
  ['php',['tests/e2e/support/provision-users.php','--runtime-preflight']],
  ['php',['artisan','migrate','--force']],
  ['php',['tests/e2e/support/provision-users.php']],
  ['php',['tests/e2e/support/provision-shipping-email.php']],
  [process.execPath,[resolveLocalPlaywrightCli(),'test','tests/e2e/global-grid/shipping-email.spec.ts','--project=chromium','--timeout=120000']],
  ['php',['tests/e2e/support/provision-shipping-email.php','--verify']],
 ]) await runManagedChild(cmd,args,{env,timeout:260000})
}finally{
 if(run){await cleanupDisposableRun(run.runRoot);console.log('SHIPPING_EMAIL_DISPOSABLE_CLEANUP_PASS')}
}
