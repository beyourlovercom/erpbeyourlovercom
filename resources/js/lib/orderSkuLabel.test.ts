import { expect, it } from 'vitest'
import { orderSkuLabel, compactMaterialName, orderMaterialNames } from './orderSkuLabel'
it('shows the canonical display label without changing the raw SKU', () => {
  const item = {sku:'617',sku_display:'617-闹钟',product_summary:'Clock'}
  expect(orderSkuLabel(item)).toBe('617')
  expect(item.sku).toBe('617')
  expect(orderSkuLabel({sku:'617',sku_display:'闹钟'})).toBe('617')
  expect(orderSkuLabel({sku:'617',sku_display:'617-617：闹钟'})).toBe('617')
  expect(orderSkuLabel({sku:'617',sku_display:' ',product_summary:'Clock'})).toBe('617')
  expect(orderSkuLabel({sku:'617'})).toBe('617')
  expect(orderSkuLabel({sku:'实际礼品SKU未登记'})).toBe('实际礼品SKU未登记')
})

it('caps each inventory name independently and adds no SKU prefix', () => {
  const name = '中'.repeat(21)
  expect(compactMaterialName(name)).toBe('中'.repeat(19) + '…')
  expect(compactMaterialName('A'.repeat(20))).toBe('A'.repeat(20))
  expect(orderMaterialNames([{material_full_name:name},{material_full_name:'617闹钟'}])).toBe('中'.repeat(19)+'…；617闹钟')
  expect(orderMaterialNames([{material_full_name:null}])).toBe('—')
})
