import {createDisposableRun,cleanupDisposableRun,runManagedChild,resolveLocalPlaywrightCli} from './e2e-environment.mjs'
let run
try {
  run=await createDisposableRun()
  const {env}=run
  env.BYL_E2E_SHIPOUT_RETRY='1'
  // Real integrations remain OFF. Only browser-intercepted mock API replies.
  env.SHIPOUT_PRODUCTION_RETRY_ENABLED='false'
  env.SHIPOUT_PRODUCTION_RETRY_CONTRACT_VERIFIED='false'
  env.SHIPOUT_PRODUCTION_DISPATCH_ENABLED='false'
  env.SHIPOUT_PRODUCTION_READ_ENABLED='false'
  env.SHIPOUT_PRODUCTION_V1_READ_ENABLED='false'
  env.SHIPOUT_PRODUCTION_V1_DISPATCH_ENABLED='false'
  env.TRACKING_SYNC_V2_OVERSEA_IMMEDIATE_ENABLED='false'
  for(const [cmd,args] of [
    ['php',['tests/e2e/support/provision-users.php','--runtime-preflight']],
    ['php',['artisan','migrate','--force']],
    ['php',['tests/e2e/support/provision-users.php']],
    ['php',['tests/e2e/support/provision-shipout-retry.php']],
    [process.execPath,[resolveLocalPlaywrightCli(),'test','tests/e2e/global-grid/shipout-retry.spec.ts','--project=chromium','--timeout=45000']],
    ['php',['tests/e2e/support/provision-shipout-retry.php',env.BYL_E2E_MANUAL_RELEASE==='1'?'--verify-manual':'--verify']],
  ]) await runManagedChild(cmd,args,{env,timeout:90000})
} finally {
  if(run){await cleanupDisposableRun(run.runRoot);console.log('R2_DISPOSABLE_CLEANUP_PASS')}
}
