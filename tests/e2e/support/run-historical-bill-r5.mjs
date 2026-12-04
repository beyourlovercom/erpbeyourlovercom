import {createDisposableRun,cleanupDisposableRun,runManagedChild} from './e2e-environment.mjs'
import {mkdir} from 'node:fs/promises'
let run
try{
  run=await createDisposableRun()
  const {env}=run
  env.BYL_E2E_BILL_R5='1'
  env.LARAVEL_STORAGE_PATH=run.runRoot+'/storage'
  for(const d of ['app/private','app/public','framework/cache/data','framework/sessions','framework/views','logs'])await mkdir(env.LARAVEL_STORAGE_PATH+'/'+d,{recursive:true,mode:0o700})
  for(const [cmd,args] of [
    ['php',['tests/e2e/support/provision-users.php','--runtime-preflight']],
    ['php',['artisan','migrate','--force']],
    ['php',['tests/e2e/support/provision-users.php']],
    ['php',['tests/e2e/support/provision-historical-bill-r5.php']],
    [process.execPath,['tests/e2e/support/historical-bill-r5-browser.mjs']],
    ['php',['tests/e2e/support/provision-historical-bill-r5.php','--verify']],
  ])await runManagedChild(cmd,args,{env,timeout:120000})
}finally{if(run){await cleanupDisposableRun(run.runRoot);console.log('R5_BILL_DISPOSABLE_CLEANUP_PASS')}}
