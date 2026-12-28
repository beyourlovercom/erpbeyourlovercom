import { expect, test } from '@playwright/test'
import { execFileSync } from 'node:child_process'
import { loginThroughUi, syntheticUsers } from '../support/auth-helpers'
test.skip(process.env.BYL_E2E_ALLOCATION_BATCH!=='1','Disposable isolated allocation review required')
test('lost batch admission response resumes the original operation through the real UI',async({page})=>{
  await page.setViewportSize({width:1528,height:992})
  await loginThroughUi(page,syntheticUsers().authorized)
  let posted=0
  await page.route('**/logistics/allocation-cost-review/batches',async route=>{
    if(route.request().method()!=='POST')return route.continue()
    posted++
    const response=await route.fetch()
    expect(response.status()).toBe(202)
    // Source already committed the admission. Intentionally drop the response.
    await route.abort('failed')
  })
  await page.goto('/logistics/allocation-cost-review?search=E2E-CLEAN-REVIEW')
  await expect(page.getByText('E2E-CLEAN-REVIEW',{exact:true}).first()).toBeVisible()
  await page.locator('.ag-row .ag-selection-checkbox').first().click()
  await page.getByRole('combobox',{name:'批量执行'}).selectOption('approve')
  page.once('dialog',dialog=>dialog.accept())
  await page.locator('.apply-batch').click()
  await expect(page.getByTestId('cost-review-batch-result')).toContainText('后台处理中')
  expect(posted).toBe(1)
  // Simulate leaving/re-entering using the same browser session and original durable receipt.
  await page.reload()
  await expect(page.getByTestId('cost-review-batch-result')).toContainText('后台处理中')
  // Explicit isolated fixture worker; runtime environment was validated by disposable runner.
  execFileSync('php',['artisan','logistics:allocation-review-batch-recover'],{env:process.env,timeout:30000})
  await expect(page.getByTestId('cost-review-batch-result')).toContainText('已处理成功 1 条',{timeout:15000})
  expect(posted).toBe(1)
  await expect(page.getByText('E2E-CLEAN-REVIEW',{exact:true})).toHaveCount(0)
  console.log('BATCH_REVIEW_REAL_BROWSER_PASS: one admission, response dropped, reload, worker receipt, no duplicate approval')
})
