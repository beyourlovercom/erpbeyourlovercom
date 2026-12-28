import {createDisposableRun,cleanupDisposableRun,runManagedChild,resolveLocalPlaywrightCli} from './e2e-environment.mjs'
import {mkdir} from 'node:fs/promises'
let run
try{
  run=await createDisposableRun()
  const {env}=run
  env.BYL_E2E_ALLOCATION_BATCH='1'
  env.LARAVEL_STORAGE_PATH=run.runRoot+'/storage'
  for(const d of ['app/private','app/public','framework/cache/data','framework/sessions','framework/views','logs'])await mkdir(env.LARAVEL_STORAGE_PATH+'/'+d,{recursive:true,mode:0o700})
  for(const [cmd,args] of [
    ['php',['tests/e2e/support/provision-users.php','--runtime-preflight']],
    ['php',['artisan','migrate','--force']],
    ['php',['tests/e2e/support/provision-users.php']],
    ['php',['tests/e2e/support/provision-allocation-clean-review.php']],
    [process.execPath,[resolveLocalPlaywrightCli(),'test','tests/e2e/global-grid/allocation-review-batch.spec.ts','--project=chromium','--timeout=45000']],
    ['php',['tests/e2e/support/provision-allocation-clean-review.php','--verify-batch']],
  ])await runManagedChild(cmd,args,{env,timeout:90000})
}finally{if(run){await cleanupDisposableRun(run.runRoot);console.log('BATCH_REVIEW_DISPOSABLE_CLEANUP_PASS')}}
