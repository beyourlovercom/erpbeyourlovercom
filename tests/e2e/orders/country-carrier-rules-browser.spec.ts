import { expect, test } from '@playwright/test'
import { loginThroughUi, syntheticUsers } from '../support/auth-helpers'
import { installBrowserGuards } from '../support/browser-guards'
import { execFileSync } from 'node:child_process'
import path from 'node:path'

test('country carrier rules: search, create, edit, disable and remove', async ({page,context}) => {
  const guard = await installBrowserGuards(context,page)
  await page.setViewportSize({width:1440,height:900})
  await loginThroughUi(page, syntheticUsers().logisticsOperator)
  await page.goto('/logistics/carriers')
  await page.getByRole('link',{name:'国家/地区承运商规则',exact:true}).click()
  await expect(page.getByRole('heading',{name:'国家/地区承运商规则',exact:true})).toBeVisible()
  await expect(page.getByRole('row').filter({hasText:'HK'})).toContainText('顺丰')
  await expect(page.getByRole('row').filter({hasText:'MO'})).toContainText('顺丰')
  const search=page.getByRole('textbox',{name:'搜索规则'})
  for (const q of ['香港','HK','Hong Kong']) {
    await search.fill(q)
    await expect(page.getByRole('row').filter({hasText:'HK'})).toBeVisible()
    await expect(page.getByRole('row').filter({hasText:'MO'})).toHaveCount(0)
  }
  await search.clear()
  await page.getByRole('button',{name:'新增规则'}).click()
  const country=page.getByRole('combobox').filter({hasNot:page.locator('option')}).first()
  for (const q of ['挪威','NO','Norway']) {
    await country.fill(q)
    await expect(page.getByRole('option',{name:/Norway \(NO\)/})).toBeVisible()
  }
  await page.getByRole('option',{name:/Norway \(NO\)/}).click()
  await expect(country).toHaveValue('Norway (NO)')
  await page.locator('form select').selectOption({label:'纬狮'})
  await page.getByRole('button',{name:'保存规则'}).click()
  const row=page.getByRole('row').filter({hasText:'Norway'})
  await expect(row).toContainText('纬狮')
  await page.reload()
  await expect(row).toContainText('纬狮')
  await row.getByRole('button',{name:'编辑 / 启停'}).click()
  await page.getByRole('checkbox',{name:'启用规则'}).uncheck()
  await page.getByRole('button',{name:'保存规则'}).click()
  await expect(row).toContainText('停用')
  await page.getByRole('button',{name:'新增规则'}).click()
  await country.fill('香港')
  await country.press('Tab')
  await expect(page.getByText('该国家/地区已有规则，请编辑原规则。')).toBeVisible()
  await expect(page.getByRole('button',{name:'保存规则'})).toBeDisabled()
  await page.getByRole('button',{name:'取消',exact:true}).click()
  page.once('dialog',d=>d.accept())
  await row.getByRole('button',{name:'删除'}).click()
  await expect(row).toHaveCount(0)
  await guard.assertClean()
  if (process.env.BYL_E2E_DISPOSABLE !== 'true' || process.env.DB_CONNECTION !== 'sqlite') throw Error('Not isolated')
  const root=process.env.BYL_E2E_RUN_ROOT!
  const screenshot=path.join(root,'country-carrier-rules.png')
  await page.screenshot({path:screenshot})
  execFileSync('cp',[screenshot,'public/assets/guides/help-center-v1/country-carrier-rules.png'])
  console.log('COUNTRY_CARRIER_BROWSER_PASS')
})
