import { publishGlobalFeedback } from './globalFeedback'
import { currentCsrfHeaders } from './csrfHeaders'
import { ManualBusinessRiskChallenge, withManualBusinessRisk } from './withManualBusinessRisk'

/** Keep the workbench in place; report partial downloads and HTTP business errors. */
export async function downloadLogisticsExport(event: MouseEvent): Promise<void> {
    const link = event.currentTarget as HTMLAnchorElement
    const href = link.href
    try {
        const response = await fetch(href, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
        if (!response.ok) {
            const body = await response.json().catch(() => ({}))
            publishGlobalFeedback({ state: 'BLOCKED', title: '订单导出未完成',
                message: typeof body.message === 'string' && body.message ? body.message : '请检查订单状态及发货 SKU（HTTP '+response.status+'）' })
            return
        }
        await saveExportResponse(response)
    } catch (error) {
        publishGlobalFeedback({ state: 'ERROR', title: '订单导出失败',
            message: error instanceof Error ? error.message : '请稍后重试。' })
    }
}


async function saveExportResponse(response: Response): Promise<void> {
        if (!response.headers.get('content-type')?.includes('spreadsheetml')) {
            throw new Error('未收到有效 Excel 文件，请刷新登录状态后重试。')
        }
        const blocked = Number(response.headers.get('X-BYL-Blocked-Orders') || 0)
        const count = response.headers.get('X-BYL-Exported-Orders')
        const details = decodeURIComponent(response.headers.get('X-BYL-Blocked-Details') || '')
        const filename = /filename="([^"]+)"/.exec(response.headers.get('content-disposition') || '')?.[1] || 'ERP-orders.xlsx'
        const url = URL.createObjectURL(await response.blob())
        const download = document.createElement('a')
        download.href = url
        download.download = filename
        document.body.appendChild(download)
        download.click()
        download.remove()
        window.setTimeout(() => URL.revokeObjectURL(url), 1000)
        publishGlobalFeedback({ state: blocked ? 'BLOCKED' : 'SUCCESS',
            title: blocked ? '部分订单未导出' : '订单表已生成',
            message: (count === null ? '' : '导出 '+count+' 单。')+
                (blocked ? '另有 '+blocked+' 单被拦截。\n'+details.replaceAll('；', '\n')+(blocked>5?'（仅显示前5单）':'') : '') })
}

export async function downloadConfirmedStockout(orderIds:number[], merged=false): Promise<void> {
    try {
        const response=await withManualBusinessRisk('缺货订单导出',{order_ids:orderIds,merged},async payload=>{
            const res=await fetch('/logistics/china/stockout/export-selected',{
                method:'POST',credentials:'same-origin',cache:'no-store',
                headers:{Accept:'application/json','Content-Type':'application/json',...currentCsrfHeaders()},
                body:JSON.stringify(payload),
            })
            if(!res.ok){
                const data=await res.json().catch(()=>({}))
                if(res.status===409 && data.error_code==='MANUAL_BUSINESS_RISK_CONFIRMATION_REQUIRED')throw new ManualBusinessRiskChallenge(data)
                throw new Error(typeof data.message==='string'?data.message:'导出未完成，请核对订单状态。')
            }
            return res
        })
        if(response)await saveExportResponse(response)
    }catch(error){
        publishGlobalFeedback({state:'BLOCKED',title:'订单导出未完成',message:error instanceof Error?error.message:'请核对订单状态。'})
    }
}
