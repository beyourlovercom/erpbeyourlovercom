import {createDisposableRun,cleanupDisposableRun,runManagedChild,resolveLocalPlaywrightCli} from './e2e-environment.mjs'
let run
try {
 run=await createDisposableRun()
 const {env}=run
 Object.assign(env,{
  BYL_E2E_GRID_RESIZE:'1',BYL_E2E_AMAZON_MANUAL:'1',BYL_E2E_SUITE:'global-grid',
  SHIPOUT_PRODUCTION_RETRY_ENABLED:'false',SHIPOUT_PRODUCTION_RETRY_CONTRACT_VERIFIED:'false',
  SHIPOUT_PRODUCTION_DISPATCH_ENABLED:'false',SHIPOUT_PRODUCTION_READ_ENABLED:'false',
  SHIPOUT_PRODUCTION_V1_READ_ENABLED:'false',SHIPOUT_PRODUCTION_V1_DISPATCH_ENABLED:'false',
  TRACKING_SYNC_V2_OVERSEA_IMMEDIATE_ENABLED:'false',
 })
 for(const [cmd,args] of [
  ['php',['tests/e2e/support/provision-users.php','--runtime-preflight']],
  ['php',['artisan','migrate','--force']],
  ['php',['tests/e2e/support/provision-users.php']],
  ['php',['tests/e2e/support/provision-global-grid.php']],
  ['php',['tests/e2e/support/provision-amazon-manual.php']],
  [process.execPath,[resolveLocalPlaywrightCli(),'test','tests/e2e/global-grid/global-grid-column-resize.spec.ts','--project=chromium','--timeout=120000']],
  ['php',['tests/e2e/support/provision-amazon-manual.php','--verify']],
 ]) await runManagedChild(cmd,args,{env,timeout:260000})
}finally{
 if(run){await cleanupDisposableRun(run.runRoot);console.log('GRID_RESIZE_DISPOSABLE_CLEANUP_PASS')}
}
