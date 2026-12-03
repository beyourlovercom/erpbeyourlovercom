import { execFileSync } from 'node:child_process'
import { readFileSync } from 'node:fs'
import { expect, test } from '@playwright/test'
import { loginThroughUi, syntheticUsers } from '../support/auth-helpers'
import { installBrowserGuards } from '../support/browser-guards'

// This is a disposable browser preflight, never seller-file or Owner UAT.
test('Amazon FBM development browser import and shipment file download', async ({ context, page }) => {
  test.skip(process.env.ERP_AMAZON_FBM_DEV_ENABLED !== 'true', 'Explicit Amazon Dev gate required')
  if (process.env.APP_ENV !== 'testing' || process.env.BYL_E2E_DISPOSABLE !== 'true' || process.env.DB_CONNECTION !== 'sqlite') {
    throw new Error('Disposable SQLite only')
  }
  const guard = await installBrowserGuards(context, page)
  await page.setViewportSize({ width: 1440, height: 900 })
  await loginThroughUi(page, syntheticUsers().authorized)
  await page.goto('/orders/collaboration?legacy_grid=1', { waitUntil: 'domcontentloaded' })
  await expect(page.getByRole('link', { name: '合作资料', exact: true })).toHaveAttribute('href', '/orders/collaboration/pricing')
  await page.getByRole('button', { name: '导入', exact: true }).click()
  const modal = page.getByRole('dialog', { name: '导入订单' })
  await modal.locator('#oms-import-type').selectOption('collaboration')
  await modal.locator('#oms-import-partner').selectOption({ label: '亚马逊 Jenny（AJ）' })
  await modal.locator('#oms-source-format').selectOption('amazon_fbm')
  const headers = ['order-id', 'order-item-id', 'purchase-date', 'sku', 'quantity-to-ship', 'recipient-name', 'ship-address-1', 'ship-city', 'ship-country', 'ship-state', 'ship-postal-code', 'ship-phone-number']
  const row = ['111-7654321-0987654', '00000000000123', '2026-12-01T12:00:00Z', 'SYNTHETIC-SELLER-SKU', '2', 'Synthetic Buyer', '1 Synthetic Street', 'Boston', 'US', 'MA', '02108', '5550100']
  await modal.locator('#oms-grid-import-file').setInputFiles({ name: 'synthetic-amazon.txt', mimeType: 'text/plain', buffer: Buffer.from([headers, row].map(r => r.join('\t')).join('\r\n') + '\r\n') })
  await modal.getByRole('button', { name: '读取 Amazon SKU' }).click()
  await modal.getByLabel('ERP SKU SYNTHETIC-SELLER-SKU').fill('E2E-SKU-0001')
  await modal.getByLabel('结算单价 SYNTHETIC-SELLER-SKU').fill('20.50')
  await modal.getByLabel('币种 SYNTHETIC-SELLER-SKU').fill('USD')
  await modal.getByRole('button', { name: '上传并预检' }).click()
  await expect(modal.locator('.oms-import-status')).toContainText('预检通过')
  await expect(modal.locator('.oms-import-results .oms-preview-table-wrap')).toContainText(row[0])
  page.once('dialog', d => d.accept())
  const confirmed = page.waitForResponse(r => r.url().endsWith('/orders/oms/import/confirm') && r.request().method() === 'POST')
  await modal.locator('button.oms-import-commit').click()
  const response = await confirmed
  expect(response.status()).toBe(200)
  const result = await response.json() as { created: number; orders: Array<{ id: number; erp_order_id: string }> }
  expect(result.created).toBe(1)
  await expect(modal.getByText('批量创建完成：1 个订单。')).toBeVisible()
  await modal.getByRole('button', { name: '关闭', exact: true }).click()

  // Fixture shipment only: no warehouse API, physical fulfillment or Amazon call.
  const fixture = String.raw`
    require getcwd().'/vendor/autoload.php';
    $app = require getcwd().'/bootstrap/app.php';
    $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    if (!$app->environment('testing') || config('database.default') !== 'sqlite' || getenv('BYL_E2E_DISPOSABLE') !== 'true'
      || realpath(config('database.connections.sqlite.database')) !== realpath(getenv('BYL_E2E_RUN_ROOT').'/database/e2e.sqlite')) exit(91);
    $order = \App\Modules\Orders\Infrastructure\Models\Order::query()->findOrFail((int)$argv[1]);
    if ($order->external_order_number !== '111-7654321-0987654') exit(92);
    $order->shipment()->updateOrCreate([], ['shipment_status'=>'shipped','carrier'=>'USPS','service'=>'Priority Mail','tracking_number'=>'0000012345','shipped_at'=>now()]);
  `
  execFileSync('php', ['-r', fixture, String(result.orders[0].id)], { cwd: process.cwd(), env: process.env, stdio: 'pipe' })
  await page.goto('/orders/collaboration?legacy_grid=1&search=' + row[0], { waitUntil: 'domcontentloaded' })
  await page.getByLabel('选择订单 ' + result.orders[0].id, { exact: true }).check()
  page.once('dialog', d => d.accept())
  const downloadPromise = page.waitForEvent('download')
  await page.getByRole('button', { name: 'Amazon 发货反馈（开发版）' }).click()
  const download = await downloadPromise
  expect(download.suggestedFilename()).toBe('Amazon-Shipment-Confirmation-DEV.txt')
  const output = readFileSync((await download.path())!, 'utf8')
  expect(output).toContain(row[0] + '\t' + row[1] + '\t2\t')
  expect(output).toContain('\t0000012345\t')
  await guard.assertClean()
  console.log('AMAZON_FBM_SYNTHETIC_BROWSER_PREFLIGHT=PASS')
})
