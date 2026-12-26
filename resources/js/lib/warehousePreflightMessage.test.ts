import { describe, expect, it } from 'vitest'
import { warehousePreflightMessage } from './warehousePreflightMessage'
describe('warehouse employee preflight guidance', () => {
  it('distinguishes in-progress/unknown from historical attempts, and preserves diagnostics', () => {
    expect(warehousePreflightMessage('US_NY_BATCH_ALREADY_CLAIMED')).toContain('查看本批次进度')
    expect(warehousePreflightMessage('US_NY_EXISTING_PROVIDER_ATTEMPT')).toContain('人工接管或申请改仓')
    expect(warehousePreflightMessage('DE_EXISTING_PROVIDER_ATTEMPT')).toContain('解除异常')
    expect(warehousePreflightMessage('insufficient_warehouse_stock:VA617A')).toContain('VA617A')
    expect(warehousePreflightMessage('OMS_SNAPSHOT_NOT_FRESH')).toContain('刷新库存')
    expect(warehousePreflightMessage('CA_ADDRESS_INCOMPLETE')).toContain('补齐收件人')
    expect(warehousePreflightMessage('CA_HOLD_MISSING')).toContain('单独重新预检')
    expect(warehousePreflightMessage('CA_SPLIT_PARENT_ALREADY_SUBMITTED')).toContain('勿重复发货')
    expect(warehousePreflightMessage('CA_SPLIT_IDENTITY_INVALID')).toContain('母单及子单编号')
    expect(warehousePreflightMessage('CA_ORDER_CHANGED')).toContain('单独重新预检')
    expect(warehousePreflightMessage('CA_REFERENCE_ALREADY_CLAIMED')).toContain('勿重复下单')
    expect(warehousePreflightMessage('FUTURE_CODE')).toContain('未识别具体预检原因')
    expect(warehousePreflightMessage('FUTURE_CODE')).toContain('FUTURE_CODE')
    expect(warehousePreflightMessage('库存未通过')).toBe('库存未通过')
  })
})
