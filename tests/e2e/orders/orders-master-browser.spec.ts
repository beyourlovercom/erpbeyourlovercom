import { execFileSync } from 'node:child_process'
import path from 'node:path'
import { expect, test } from '@playwright/test'
import { loginThroughUi, syntheticUsers } from '../support/auth-helpers'
import { installBrowserGuards } from '../support/browser-guards'

test('R5 isolated browser: compact all-order master searches canonical orders on server', async ({ context, page }) => {
  const guard = await installBrowserGuards(context, page)
  await page.setViewportSize({ width: 1440, height: 900 })
  await loginThroughUi(page, syntheticUsers().authorized)

  await page.goto('/orders/master', { waitUntil: 'domcontentloaded' })
  await expect(page.locator('.orders-master')).toBeVisible({ timeout: 20000 })
  await expect(page.locator('.orders-master h2', { hasText: '订单总表' })).toBeVisible()
  await expect(page.locator('[data-testid="erp-global-grid-v1"]')).toBeVisible({ timeout: 20000 })
  await expect(page.getByText('全部可查看记录 4 单')).toBeVisible()
  await expect(page.getByText('007erp-1009-c999', { exact: true }).first()).toBeVisible()
  await expect(page.getByText('E2E-KOL-EMMA', { exact: true }).first()).toBeVisible()

  // Owner removed the extra top tab bar; only the quick-filter strip remains.
  await expect(page.locator('.orders-master .quick-filters')).toBeVisible()
  await expect(page.locator('.orders-master .master-toolbar')).toHaveCount(1)
  await expect(page.locator('.orders-master .archive-tabs')).toHaveCount(0)
  await expect(page.locator('.orders-master .top-tabs')).toHaveCount(0)

  await page.getByRole('combobox', { name: '订单类型' }).selectOption('kol_fulfillment')
  await expect(page).toHaveURL(/kind=kol_fulfillment/)
  await expect(page.getByText('E2E-KOL-EMMA', { exact: true }).first()).toBeVisible()
  await expect(page.getByText('007erp-1009-c999', { exact: true })).toHaveCount(0)

  await page.getByRole('combobox', { name: '订单类型' }).selectOption('all')
  const search = page.getByRole('textbox', { name: '搜索所有订单' })
  await search.fill('E2E-CUSTOMER-PRIVATE')
  await expect(page).toHaveURL(/search=E2E-CUSTOMER-PRIVATE/, { timeout: 15000 })
  await expect(page.getByText('007erp-1009-c999', { exact: true }).first()).toBeVisible()
  await expect(page.getByText('E2E-KOL-EMMA', { exact: true })).toHaveCount(0)

  await search.fill('NO-SUCH-ORDER-999999')
  await expect(page).toHaveURL(/search=NO-SUCH-ORDER-999999/)
  await expect(page.getByText('007erp-1009-c999', { exact: true })).toHaveCount(0)
  await page.getByRole('button', { name: '清空搜索' }).click()
  await expect(page.getByText('007erp-1009-c999', { exact: true }).first()).toBeVisible()

  await page.goto('/orders/archive', { waitUntil: 'domcontentloaded' })
  await expect(page.getByRole('textbox', { name: '搜索全部归档订单' })).toBeVisible()
  await expect(page.getByText('搜索覆盖全部分页')).toBeVisible()
  await guard.assertClean()
  console.log('ORDER_MASTER_R5_BROWSER_PASS=compact,search,kind,empty,clear,archive-search')
})


test('R6 isolated Dev: canonical /orders shows XLSX import and previews without creating an order', async ({ context, page }) => {
  // A successful XLSX attachment download aborts its navigation request in Chrome.
  const guard = await installBrowserGuards(context, page, { allowedNavigationAbortPaths: ['/orders/oms/import/template'] })
  await page.setViewportSize({ width: 1440, height: 900 })
  await loginThroughUi(page, syntheticUsers().authorized)

  await page.goto('/orders/master?view=normal', { waitUntil: 'domcontentloaded' })
  await expect(page).toHaveURL(/\/orders\?view=normal/)
  await page.goto('/orders', { waitUntil: 'domcontentloaded' })
  await expect(page.locator('.orders-master')).toBeVisible({ timeout: 20000 })
  await expect(page.getByText('全部可查看记录 4 单')).toBeVisible()
  await expect(page.getByRole('button', { name: '导入', exact: true })).toBeVisible({ timeout: 20000 })
  await expect(page.locator('.orders-master').getByRole('link', { name: '归档清单' })).toBeVisible()

  await page.getByRole('button', { name: '导入', exact: true }).click()
  const modal = page.getByRole('dialog', { name: '导入订单' })
  await expect(modal).toBeVisible()
  await expect(modal.getByRole('button', { name: '上传并预检' })).toBeDisabled()
  await expect(modal.locator('button.oms-import-commit')).toBeDisabled()
  const [download] = await Promise.all([
    page.waitForEvent('download'),
    modal.getByRole('link', { name: '下载导入模板 XLSX' }).click(),
  ])
  expect(download.suggestedFilename()).toMatch(/\.xlsx$/)

  // Disposable synthetic XLSX only: preflight never calls the create/confirm endpoint.
  const runRoot = process.env.BYL_E2E_RUN_ROOT
  if (!runRoot || process.env.BYL_E2E_DISPOSABLE !== 'true' || process.env.DB_CONNECTION !== 'sqlite') {
    throw new Error('Refusing import preview outside disposable SQLite Dev')
  }
  const file = path.join(runRoot, 'artifacts', 'R6-ORDER-MASTER-PREVIEW-ONLY.xlsx')
  const script = String.raw`
    require getcwd().'/vendor/autoload.php';
    $columns = \App\Modules\Orders\Application\OrderOmsBatchImport::FIELDS;
    $row = array_fill_keys($columns, '');
    $row['external_order_number'] = 'E2E-MASTER-PREVIEW-ONLY-20261119';
    $row['order_date'] = '2026-11-09';
    $row['recipient_name'] = 'Dev Preview Only';
    $row['phone'] = '5551234567';
    $row['country'] = 'US';
    $row['province_state'] = 'CA';
    $row['city'] = 'Los Angeles';
    $row['address_line_1'] = '123 Synthetic Street';
    $row['postal_code'] = '90001';
    $row['currency'] = 'USD';
    $row['sku'] = 'E2E-SKU-0001';
    $row['quantity'] = '2';
    $row['unit_price'] = '19.50';
    $writer = new \App\Modules\Logistics\Application\OverseaFiles\ProviderXlsxWriter;
    file_put_contents($argv[1], $writer->write('Synthetic Preview', $columns, [array_values($row)]));
  `
  execFileSync('php', ['-r', script, file], { cwd: process.cwd(), env: process.env, stdio: 'pipe' })

  let confirms = 0
  page.on('request', request => {
    if (request.url().includes('/orders/oms/import/confirm')) confirms++
  })
  await modal.locator('#oms-import-type').selectOption('manual_other')
  await modal.locator('#oms-grid-import-file').setInputFiles(file)
  await modal.getByRole('button', { name: '上传并预检' }).click()
  await expect(modal.locator('.oms-import-status')).toContainText('预检通过', { timeout: 15000 })
  await expect(modal.locator('.oms-preview-table')).toContainText('E2E-MASTER-PREVIEW-ONLY-20261119')
  await expect(modal.locator('button.oms-import-commit')).toBeEnabled()
  expect(confirms).toBe(0)
  await modal.getByRole('button', { name: '关闭', exact: true }).click()
  await expect(page.getByText('全部可查看记录 4 单')).toBeVisible()
  expect(confirms).toBe(0)
  await guard.assertClean()
  console.log('ORDER_MASTER_R6_DEV_PREVIEW_PASS=canonical,redirect,toolbar,template,xlsx,preview,no-confirm')
})

test('server filters: 4PX and 速达 OR across pages, no local filter and real pager', async ({ context, page }) => {
  test.skip(process.env.BYL_E2E_SUITE !== 'orders-master', 'adds disposable order fixtures only in dedicated suite')
  const guard = await installBrowserGuards(context, page)
  if (process.env.BYL_E2E_DISPOSABLE !== 'true' || process.env.DB_CONNECTION !== 'sqlite') throw new Error('Disposable SQLite required')
  const seed = String.raw`
    $customer = \App\Modules\Orders\Infrastructure\Models\Order::where('internal_order_number','E2E-CUSTOMER-PRIVATE')->firstOrFail();
    $customer->shipment()->update(['carrier'=>'4PX']);
    for ($i=0;$i<23;$i++) {
      $o = \App\Modules\Orders\Infrastructure\Models\Order::create([
        'internal_order_number'=>'E2E-FILTER-'.$i, 'erp_order_id'=>'E2E-FILTER-'.$i,
        'external_order_number'=>'E2E-FILTER-'.$i, 'source_type'=>'manual', 'order_kind'=>'customer',
        'order_date'=>'2026-12-10', 'order_status'=>'pending_shipment', 'currency'=>'USD', 'owner_id'=>$customer->owner_id
      ]);
      $o->shipment()->create(['shipment_status'=>'pending','carrier'=>'USPS']);
    }
  `
  execFileSync('php',['artisan','tinker','--execute='+seed],{cwd:process.cwd(),env:process.env,stdio:'pipe'})
  await page.setViewportSize({width:1440,height:900})
  await loginThroughUi(page, syntheticUsers().authorized)
  await page.goto('/orders?per_page=20',{waitUntil:'domcontentloaded'})
  const grid = page.locator('[data-testid="erp-global-grid-v1"]')
  const footer = grid.locator('.oms-server-pagination')
  await expect(footer).toContainText('共 27 条')
  await expect(grid.getByText('007erp-1009-c999',{exact:true})).toHaveCount(0)
  await grid.getByRole('button',{name:/列设置/}).click()
  const settings = page.getByRole('dialog',{name:'分类字段设置'})
  await settings.getByRole('textbox',{name:'搜索字段'}).fill('物流商')
  await settings.locator('label.grid-v2-field').filter({hasText:'物流商'}).getByRole('checkbox').check()
  await settings.getByRole('button',{name:'保存设置'}).click()
  const scrollRight = async () => {
    await grid.locator('.ag-body-horizontal-scroll-viewport').evaluate(el => {el.scrollLeft=el.scrollWidth})
  }
  await scrollRight()
  const input = grid.getByRole('textbox',{name:'筛选列 物流商',exact:true})
  await expect(input).toBeVisible()
  // Wait for the newly selected registry column's server projection to finish.
  await expect(grid.locator('.ag-cell[col-id="of__shipments__carrier"]').filter({hasText:'USPS'}).first()).toBeVisible()
  await expect(grid.locator('.ag-floating-filter-button:visible')).toHaveCount(0)
  await input.fill('速达')
  await input.press('Enter')
  await expect(footer).toContainText('共 1 条')
  await expect(grid.getByText('007erp-1009-c999',{exact:true}).first()).toBeVisible()
  await scrollRight()
  await grid.getByRole('button',{name:'组合筛选 物流商',exact:true}).click()
  await page.getByRole('textbox',{name:'第二条件'}).fill('4')
  await page.getByRole('button',{name:'应用全局筛选'}).click()
  await expect(page).toHaveURL(/%40grid%3A|@grid:/)
  await expect(footer).toContainText('共 1 条')
  await scrollRight()
  await grid.getByRole('button',{name:'清空物流商筛选'}).click()
  await expect(footer).toContainText('共 27 条')
  await guard.assertClean()
})
