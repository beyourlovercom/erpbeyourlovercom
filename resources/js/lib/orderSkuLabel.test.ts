import { expect, it } from 'vitest'
import { orderSkuLabel } from './orderSkuLabel'
it('shows the canonical display label without changing the raw SKU', () => {
  const item = {sku:'617',sku_display:'617-闹钟',product_summary:'Clock'}
  expect(orderSkuLabel(item)).toBe('617-闹钟')
  expect(item.sku).toBe('617')
  expect(orderSkuLabel({sku:'617',sku_display:'闹钟'})).toBe('闹钟')
  expect(orderSkuLabel({sku:'617',sku_display:'617-617：闹钟'})).toBe('617-617：闹钟')
  expect(orderSkuLabel({sku:'617',sku_display:' ',product_summary:'Clock'})).toBe('617')
  expect(orderSkuLabel({sku:'617'})).toBe('617')
  expect(orderSkuLabel({sku:'实际礼品SKU未登记'})).toBe('实际礼品SKU未登记')
})
