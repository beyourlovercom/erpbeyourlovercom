import {createDisposableRun,cleanupDisposableRun,runManagedChild,resolveLocalPlaywrightCli} from './e2e-environment.mjs'
import {mkdir} from 'node:fs/promises'
import path from 'node:path'
let run
try {
  run=await createDisposableRun()
  const {env}=run
  env.BYL_E2E_ALLOCATION_FREEDOM='1'
  env.XLWMS_US_NY_INVENTORY_PHYSICAL_APPLY_ENABLED='true'
  env.WLWY_CA_INVENTORY_APPLY_ENABLED='true'
  env.BYL_E2E_FREEDOM_WAREHOUSE=process.env.BYL_E2E_FREEDOM_WAREHOUSE||'US-NY'
  if(!['US-NY','CA'].includes(env.BYL_E2E_FREEDOM_WAREHOUSE))throw new Error('Unsupported synthetic warehouse')
  env.WAREHOUSE_FINAL_SKU_REQUIRE_VERIFIED_MAPPING='true'
  const evidence=process.env.BYL_E2E_VISUAL_EVIDENCE_DIR
  if(evidence) {
    if(!path.isAbsolute(evidence)) throw new Error('Absolute evidence directory required')
    await mkdir(evidence,{recursive:true,mode:0o700})
    env.BYL_E2E_VISUAL_EVIDENCE_DIR=evidence
  }
  for(const [cmd,args] of [
    ['php',['tests/e2e/support/provision-users.php','--runtime-preflight']],
    ['php',['artisan','migrate','--force']],
    ['php',['tests/e2e/support/provision-users.php']],
    ['php',['tests/e2e/support/provision-manual-allocation-freedom.php']],
    [process.execPath,[resolveLocalPlaywrightCli(),'test','tests/e2e/global-grid/manual-allocation-freedom.spec.ts','--project=chromium','--timeout=45000']],
    ['php',['tests/e2e/support/provision-manual-allocation-freedom.php','--verify']],
  ]) await runManagedChild(cmd,args,{env,timeout:90000})
} finally {
  if(run){await cleanupDisposableRun(run.runRoot);console.log('FREEDOM_DISPOSABLE_CLEANUP_PASS')}
}
