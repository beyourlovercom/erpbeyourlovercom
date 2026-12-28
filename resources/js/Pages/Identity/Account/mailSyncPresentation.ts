export type SyncReceipt = {
    state: string
    requested?: number | null
    completed?: number | null
    error?: string | null
    pending_count?: number
    pending?: { uid: number; reason: string }[]
    message_count?: number
    latest_indexed_at?: number | null
    unknown_time_count?: number
    retry_at?: number | null
    retry_attempt?: number
    recent_reconcile?: {
        checked_at: number
        provider_count: number
        imported: number
        pending: number
        missing: number
        latest_arrival: number | null
    } | null
}
export type SyncRequestState = 'accepted' | 'uncertain' | 'status_unavailable' | 'rejected'
export function validSyncReceipt(value: unknown): value is SyncReceipt {
    return !!value && typeof value === 'object' && 'state' in value &&
        typeof value.state === 'string' && ['not_started','queued','running','idle','failed','interrupted'].includes(value.state)
}
// Without a POST receipt, a newly observed timestamp or new running/queued
// state can prove work was accepted; an unchanged old idle result cannot.
export function syncRequestReadback(previous: SyncReceipt | undefined, actual: SyncReceipt) {
    const progressed = !!previous && ((typeof actual.requested==='number' && actual.requested>(previous?.requested??0))
        || (typeof actual.completed==='number' && actual.completed>(previous?.completed??0)))
    return progressed || ['queued','running'].includes(actual.state) ? 'accepted' : 'uncertain'
}
export type MailTimeSource = 'date_header' | 'provider_internaldate' | 'unknown'
export interface MailTimeEvidence { sort_at?: number | null; time_source?: MailTimeSource }
export function trustedMailTime(raw: string, evidence?: MailTimeEvidence) {
    const stamp=evidence?.sort_at
    if (evidence?.time_source==='unknown') return { ms: null, title: '原邮件日期缺少可信时区，接收时间待核实' }
    if (typeof stamp==='number' && Number.isSafeInteger(stamp) && stamp>0 && stamp<4102444800 &&
        ['provider_internaldate','date_header'].includes(evidence?.time_source ?? '')) {
        return { ms: stamp*1000, title: evidence?.time_source==='provider_internaldate'
            ? '腾讯邮箱服务器确认接收时间（INTERNALDATE）；原邮件日期保留于详情' : '邮件原始日期（含时区）' }
    }
    const title = '邮件原始日期'
    const t=Date.parse(raw || '')
    return { ms: Number.isFinite(t) ? t : null, title }
}
