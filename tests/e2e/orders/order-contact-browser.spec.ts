import { expect, test } from '@playwright/test'
import { syntheticUsers } from '../support/auth-helpers'
import { installBrowserGuards } from '../support/browser-guards'

test('KOL contact selection, create, detail and list work in isolated browser', async ({ context, page }) => {
  const guard = await installBrowserGuards(context, page)
  page.on('requestfailed', request => console.log('R4_REQUEST_FAILURE', new URL(request.url()).pathname, request.failure()?.errorText))
  await context.request.get('/login')
  const login = await context.request.post('/login', {
    form: syntheticUsers().kolEmma,
    headers: { Origin: process.env.BYL_E2E_BASE_URL ?? '', 'Sec-Fetch-Site': 'same-origin' },
    maxRedirects: 0,
  })
  expect(login.status()).toBe(302)
  await page.goto('/kol/orders/create')
  const contact = page.locator('#contact_user_id')
  await expect(contact).toBeVisible()
  await expect(contact).toHaveAttribute('required', '')
  await expect(contact.locator('option')).toHaveCount(4)
  await expect(contact).not.toContainText('E2E Logistics Operator')
  await expect(contact).not.toContainText('E2E Authorized')
  await Promise.all([
    page.waitForResponse(r=>r.url().includes('/kol/orders/kol-search') && r.ok()),
    page.getByTestId('kol-identity-select').focus(),
  ])
  await page.getByTestId('kol-identity-select').fill('Synthetic Contact Creator')
  await page.getByRole('option').filter({hasText:'Synthetic Contact Creator'}).click()
  await expect(contact.locator('option:checked')).toHaveText('E2E KOL Emma')
  await contact.selectOption({ label:'E2E KOL Manager' })
  await page.locator('.sku-combobox-input').first().fill('E2E-SKU-0001')
  await page.getByRole('option').filter({hasText:'E2E-SKU-0001'}).first().click()
  await page.getByTestId('kol-smart-address-confirm').check()
  await page.getByRole('button',{name:'创建订单',exact:true}).click()
  await expect(page).toHaveURL(/\/kol\/orders\/\d+$/)
  await expect(page.getByText('订单联络人',{exact:true})).toBeVisible()
  const summary = page.getByText('订单联络人',{exact:true}).locator('..')
  await expect(summary).toContainText('E2E KOL Manager')
  await summary.getByRole('button',{name:'更换',exact:true}).click()
  const manual = page.getByLabel('订单联络人',{exact:true})
  await expect(manual).toContainText('E2E Logistics Operator')
  await manual.selectOption({label:'E2E Logistics Operator'})
  await summary.getByRole('button',{name:'保存',exact:true}).click()
  await expect(summary).toContainText('E2E Logistics Operator')
  await expect(summary.getByRole('button',{name:'更换',exact:true})).toBeVisible()
  await page.waitForLoadState('networkidle')
  await page.goto('/kol/orders?grid_contact=E2E%20Logistics%20Operator')
  await expect(page.getByText('订单联络人',{exact:true}).first()).toBeVisible()
  await expect(page.locator('tbody')).toContainText('E2E Logistics Operator')
  await page.waitForLoadState('networkidle')
  await guard.assertClean()
  console.log('ORDER_CONTACT_R4_BROWSER_PASS')
})

test('manual customer uses the website identity preview, persists both numbers and rejects a duplicate', async ({ context, page }) => {
  const guard = await installBrowserGuards(context, page)
  await context.request.get('/login')
  const login = await context.request.post('/login', {
    form: syntheticUsers().authorized,
    headers: { Origin: process.env.BYL_E2E_BASE_URL ?? '', 'Sec-Fetch-Site': 'same-origin' },
    maxRedirects: 0,
  })
  expect(login.status()).toBe(302)
  const fillOrder = async () => {
    await page.goto('/customers/orders/create')
    const original = page.locator('#original_customer_order_number')
    const business = page.locator('#external_order_number')
    await expect(original).toBeVisible()
    await expect(business).toHaveValue(/^CUS/)
    await original.fill('47281')
    await expect(business).toHaveValue('C47281-007')
    await expect(business).not.toBeEditable()
    await expect(page.getByRole('button', {name:'编辑订单号'})).toHaveCount(0)
    await page.getByTestId('order-recipient-name').fill('Synthetic number recipient')
    await page.locator('.sku-combobox-input').first().fill('E2E-SKU-0001')
    await page.getByRole('option').filter({hasText:'E2E-SKU-0001'}).first().click()
    await page.getByRole('button', {name:'创建订单',exact:true}).click()
  }
  await fillOrder()
  await expect(page).toHaveURL(/\/customers\/orders\/\d+$/)
  await expect(page.getByRole('heading', {name:'C47281-007',exact:true})).toBeVisible()
  await expect(page.getByTestId('source-order-number')).toContainText('47281')
  const orderPath = new URL(page.url()).pathname
  await page.goto('/customers/orders?search=C47281-007')
  await expect(page.getByRole('link', {name:'C47281-007',exact:true}).first()).toHaveAttribute('href', orderPath)
  await fillOrder()
  await expect(page).toHaveURL(/\/customers\/orders\/create$/)
  await expect(page.getByText('该原始订单号已有 ERP 订单（含归档记录），请先搜索已有订单，避免重复创建。',{exact:true})).toBeVisible()
  await guard.assertClean()
  console.log('MANUAL_CUSTOMER_WEBSITE_IDENTITY_BROWSER_PASS')
})
