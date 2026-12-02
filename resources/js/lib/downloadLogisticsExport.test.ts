import { afterEach, describe, expect, it, vi } from 'vitest'
import { globalFeedback } from './globalFeedback'
import { downloadLogisticsExport, downloadConfirmedStockout } from './downloadLogisticsExport'

const event = () => {
    const link = document.createElement('a')
    link.href = '/logistics/china/pending-batch/export'
    return { currentTarget: link } as unknown as MouseEvent
}

afterEach(() => {
    vi.unstubAllGlobals()
    vi.restoreAllMocks()
})

describe('logistics download feedback', () => {
    it('keeps the page in place and shows a 422 business error', async () => {
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response(JSON.stringify({message:'订单 SKU 未核验'}), {status:422})))
        await downloadLogisticsExport(event())
        expect(globalFeedback.value.state).toBe('BLOCKED')
        expect(globalFeedback.value.message).toBe('订单 SKU 未核验')
    })

    it('requires explicit confirmation for the exact selected stockout orders', async () => {
        const click=vi.spyOn(HTMLAnchorElement.prototype,'click').mockImplementation(()=>{})
        const confirm=vi.spyOn(window,'confirm').mockReturnValue(true)
        const api=vi.fn().mockResolvedValueOnce(new Response(JSON.stringify({
            error_code:'MANUAL_BUSINESS_RISK_CONFIRMATION_REQUIRED',confirmation:'scope-token',warnings:['缺货记录'],
        }),{status:409})).mockResolvedValueOnce(new Response('PK',{headers:{
            'Content-Type':'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','X-BYL-Exported-Orders':'1',
        }}))
        vi.stubGlobal('fetch',api)
        await downloadConfirmedStockout([12])
        expect(confirm).toHaveBeenCalledTimes(1)
        expect(api.mock.calls.map(call=>JSON.parse(call[1].body))).toEqual([{order_ids:[12],merged:false},{order_ids:[12],merged:false,risk_confirmation:'scope-token'}])
        expect(click).toHaveBeenCalledOnce()
    })

    it('does not export when the employee declines',async()=>{
        const confirm=vi.spyOn(window,'confirm').mockReturnValue(false)
        const click=vi.spyOn(HTMLAnchorElement.prototype,'click').mockImplementation(()=>{})
        const api=vi.fn().mockResolvedValue(new Response(JSON.stringify({error_code:'MANUAL_BUSINESS_RISK_CONFIRMATION_REQUIRED',confirmation:'scope-token',warnings:['缺货记录']}),{status:409}))
        vi.stubGlobal('fetch',api)
        await downloadConfirmedStockout([12])
        expect(confirm).toHaveBeenCalledOnce()
        expect(api).toHaveBeenCalledOnce()
        expect(click).not.toHaveBeenCalled()
    })

    it('downloads the healthy batch and identifies isolated orders', async () => {
        const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {})
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response('PK', {
            headers:{
                'Content-Type':'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition':'attachment; filename="orders.xlsx"',
                'X-BYL-Exported-Orders':'4',
                'X-BYL-Blocked-Orders':'1',
                'X-BYL-Blocked-Details':encodeURIComponent('BAD-001：SKU未核验'),
            },
        })))
        await downloadLogisticsExport(event())
        expect(click).toHaveBeenCalledOnce()
        expect(globalFeedback.value.state).toBe('BLOCKED')
        expect(globalFeedback.value.message).toContain('导出 4 单')
        expect(globalFeedback.value.message).toContain('BAD-001')
    })
})
