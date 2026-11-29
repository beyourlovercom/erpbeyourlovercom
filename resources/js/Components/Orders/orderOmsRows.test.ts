import { describe, expect, it } from 'vitest'
import { toOrderOmsRow, toOrderOmsItemRows, type OrderGridOrder } from './orderOmsRows'

const base = (overrides: Partial<OrderGridOrder> = {}): OrderGridOrder => ({
  id: 7870,
  erp_order_id: '007-1105-40223',
  external_order_number: 'WEB-40223',
  currency: 'USD',
  items: [],
  ...overrides,
})

it('uses the original Excel number as the main visible order number without overwriting ERP identity', () => {
  const row = toOrderOmsRow({
    id: 9903,
    erp_order_id: '007-1109-c99999',
    external_order_number: 'ORIGINAL-KOL-0007',
    source_type: 'kol',
    order_kind: 'kol_fulfillment',
  })
  expect(row.display_order_number).toBe('ORIGINAL-KOL-0007')
  expect(row.display_order_kind_label).toBe('网红订单')
  expect(row.source_label).toBe('网红订单')
  expect(toOrderOmsRow({ id: 9905, erp_order_id: 'ERP-5', source_type: 'website', source_label: 'Website' }).source_label).toBe('网站订单')
  expect(toOrderOmsRow({ id: 9906, erp_order_id: 'ERP-6', source_type: 'manual_other', source_label: 'Manual Other' }).source_label).toBe('外采订单')
  expect(row.erp_order_id).toBe('007-1109-c99999')
  const native = toOrderOmsRow({
    id: 9904, erp_order_id: '007-1109-c99998', external_order_number: 'Woo-010',
    source_type: 'woocommerce', source_label: 'WooCommerce',
  })
  expect(native.display_order_number).toBe('007-1109-c99998')
  expect(native.source_label).toBe('WooCommerce')
})

describe('OMS order-column projection', () => {
  it('shows SKU separately from total ordered units across multiple item lines', () => {
    const row = toOrderOmsRow(base({ items: [
      { sku: 'MF414A', product_summary: 'Product One', quantity: 2, unit_price: '79.00', line_revenue: '158.00' },
      { sku: 'A1', product_summary: 'Product Two', quantity: 3, unit_price: '29.00', line_revenue: '87.00' },
      { sku: 'MF414A', product_summary: 'Product One', quantity: 1, unit_price: '79.00', line_revenue: '79.00' },
    ] }))
    expect(row.sku_list).toBe('MF414A, A1')
    expect(row.order_quantity).toBe(6)
    expect(row.item_line_count).toBe(3)
    expect(row.sku_type_count).toBe(2)
    expect(row.sku_quantity_detail).toBe('MF414A × 2; A1 × 3; MF414A × 1')
    expect(row.product_names).toBe('Product One, Product Two')
    expect(row.item_subtotal).toBe(324)
  })
  it('renders one visual row per SKU while the order ID and total units stay shared', () => {
    const rows = toOrderOmsItemRows(base({ items: [
      { sku: 'MF414A', product_summary: 'Main', quantity: 2, unit_price: '79.00', line_revenue: '158.00' },
      { sku: 'A1', product_summary: 'Gift', quantity: 1, unit_price: '0', line_revenue: '0' },
    ] }))
    expect(rows).toHaveLength(2)
    expect(rows.map(row => row.erp_order_id)).toEqual(['007-1105-40223', '007-1105-40223'])
    expect(rows.map(row => row.sku_list)).toEqual(['MF414A', 'A1'])
    expect(rows.map(row => row.order_quantity)).toEqual([2, 1])
    expect(rows.map(row => row.order_total_quantity)).toEqual([3, 3])
    expect(rows.map(row => row._is_additional_item)).toEqual([false, true])
    expect(rows.map(row => row.item_subtotal)).toEqual([158, 0])
  })
  it('shows only matching SKU lines while preserving full-order totals and first-row actions', () => {
    const order = base({items: [
      { id: 11, sku: 'MF414A', product_summary: 'Main product', quantity: 2, line_revenue: '158.00' },
      { id: 12, sku: 'A1', product_summary: 'Gift item', quantity: 1, line_revenue: '0.00' },
    ]})
    const match = toOrderOmsItemRows(order, {sku: 'a1', quantity: '1'})
    expect(match).toHaveLength(1)
    expect(match[0].sku_list).toBe('A1')
    expect(match[0].order_quantity).toBe(1)
    expect(match[0].order_total_quantity).toBe(3)
    expect(match[0]._is_additional_item).toBe(false)
    expect(toOrderOmsItemRows(order, {sku: 'MF414A', quantity: '1'})).toHaveLength(0)
    expect(toOrderOmsItemRows(order, {product_names: 'gift'})).toHaveLength(1)
  })

  it('retains a single row for historic orders without SKU lines', () => {
    const rows = toOrderOmsItemRows(base())
    expect(rows).toHaveLength(1)
    expect(rows[0].sku_list).toBe('—')
    expect(rows[0].order_quantity).toBeNull()
  })

  it('does not invent zero units or order totals when no order items are provided', () => {
    const row = toOrderOmsRow(base())
    expect(row.order_quantity).toBeNull()
    expect(row.sku_list).toBe('—')
    expect(row.item_subtotal).toBeNull()
    expect(row.item_line_count).toBeNull()
  })
  it('keeps known zero-price gift line quantity and finance values distinct', () => {
    const row = toOrderOmsRow(base({ currency: 'EUR', items: [
      { sku: 'GIFT', quantity: 1, line_revenue: '0', unit_price: '0' },
      { sku: 'A1', quantity: 2, line_revenue: null },
    ] }))
    expect(row.sku_list).toBe('GIFT, A1')
    expect(row.order_quantity).toBe(3)
    expect(row.item_subtotal).toBe(0)
    expect(row.currency).toBe('EUR')
    expect(row.unit_price_detail).toContain('GIFT EUR 0.00')
  })
  it('flattens existing address, shipment, source, sync and notes without additional API reads', () => {
    const row = toOrderOmsRow(base({
      address: { recipient_name: 'Emma', country: 'US', city: 'Los Angeles', postal_code: '90001' },
      shipment: { warehouse_name: 'US-NY', carrier: 'USPS', tracking_number: '9400' },
      manual_sync: { status: 'synced', synced_at: '2026-11-05' },
      order_note: 'Handle with care',
      latest_order_note: '最新：今天发货',
      operational_markers: ['exception'],
    }))
    expect(row).toMatchObject({
      recipient: 'Emma', country: 'US', city: 'Los Angeles', postal_code: '90001',
      warehouse_name: 'US-NY', carrier: 'USPS', tracking_number: '9400',
      manual_sync_status: 'synced', order_note: '最新：今天发货',
      operational_markers_label: 'exception',
    })
  })
})

import { toOrderOmsRow as skuSummaryRow, toOrderOmsItemRows as skuItemRows } from './orderOmsRows'

it('uses inventory labels for visible sku cells while still filtering and counting raw SKUs',()=>{
  const order={id:1,erp_order_id:'TEST',items:[{sku:'617',sku_display:'617-闹钟',quantity:2},{sku:'618',sku_display:'618-Clock',quantity:1}]}
  expect(skuSummaryRow(order).sku_list).toBe('617-闹钟, 618-Clock')
  expect(skuSummaryRow(order).sku_type_count).toBe(2)
  expect(skuItemRows(order,{sku:'617'}).map(r=>r.sku_list)).toEqual(['617-闹钟'])
  expect(order.items[0].sku).toBe('617')
})
