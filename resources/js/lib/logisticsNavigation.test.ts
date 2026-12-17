import { describe, expect, it } from 'vitest'
import { logisticsSelection, progressTabs } from './logisticsNavigation'

describe('logistics menu selection', () => {
    it('maps progress deep links without rewriting workspace URLs', () => {
        expect(progressTabs.map(tab => tab.label)).toEqual(['已发待单号', '运输中', '异常订单', 'Tingon'])
        for (const { path } of progressTabs) {
            expect(logisticsSelection(path + '?view=brand&page=2', false)).toBe('/logistics/awaiting-tracking')
        }
    })
    it('keeps accounting ownership when no logistics billing entry exists', () => {
        for (const path of ['/accounting/billing-manager', '/accounting/billing-manager/warehouse-trends', '/logistics/rates']) {
            expect(logisticsSelection(path, true)).toBe('/logistics/billing')
            expect(logisticsSelection(path, false)).toBe(path)
        }
        expect(logisticsSelection('/accounting/billing-manager-other', true)).toBe('/accounting/billing-manager-other')
        expect(logisticsSelection('/logistics/oversea/ca', true)).toBe('/logistics/oversea/ca')
    })
})
