/** Canonical sync readback is a folder snapshot, not an operation id. */
export type SyncReceipt = {
  state: string
  requested: number | null
  completed: number | null
  pendingCount: number | null
  messageCount: number | null
}
export type SyncOutcome = 'accepted' | 'observed' | 'uncertain' | 'rejected'
export type SyncStatus = {
  receipt: SyncReceipt | null
  stale: boolean
  outcome?: SyncOutcome
}
type SyncTransport = {
  read: () => Promise<SyncReceipt>
  submit: () => Promise<SyncReceipt>
}
function validTimestamp(value: number | null): value is number {
  return typeof value === 'number' && Number.isSafeInteger(value) && value > 0 && value <= 4102444800
}

/**
 * A completion timestamp alone may be for an old queued job or just one page.
 * Fresh requested evidence proves a new observed cycle, not who initiated it.
 */
export function observedNewSyncCycle(before: SyncReceipt | undefined, actual: SyncReceipt): boolean {
  if (!before || !validTimestamp(actual.requested)) return false
  if (actual.state === 'not_started' || (actual.completed !== null && !validTimestamp(actual.completed))) return false
  if (before.completed !== null && (!validTimestamp(before.completed) || !validTimestamp(actual.completed) || actual.completed < before.completed)) return false
  if (before.requested === null) return before.state === 'not_started' && before.completed === null
  if (!validTimestamp(before.requested) || actual.requested <= before.requested) return false
  return before.completed === null || actual.requested >= before.completed
}
export function successfulSyncPoll(previous: SyncStatus | undefined, receipt: SyncReceipt): SyncStatus {
  return {receipt, stale: false, outcome: previous?.outcome}
}
export function failedSyncPoll(previous: SyncStatus | undefined): SyncStatus {
  return {receipt: previous?.receipt ?? null, stale: true, outcome: previous?.outcome}
}
function responseStatus(error: unknown): number | undefined {
  const e = error as {statusCode?:number,status?:number,response?:{status?:number}} | null
  return e?.statusCode ?? e?.status ?? e?.response?.status
}

/** Exactly one POST. Readback can never replay it. Caller supplies already-authorized routes. */
export async function requestFolderSync(transport: SyncTransport, previous?: SyncStatus): Promise<SyncStatus> {
  let before: SyncReceipt | undefined
  let current = previous
  try {
    before = await transport.read()
    current = successfulSyncPoll(current, before)
  } catch {
    current = failedSyncPoll(current)
  }
  try {
    // The native gateway exposes successful POST only on canonical HTTP 202.
    return {receipt: await transport.submit(), stale: false, outcome:'accepted'}
  } catch (error) {
    if ([400,403,404,409,422].includes(responseStatus(error) ?? 0)) {
      return {...(current ?? failedSyncPoll(undefined)), outcome:'rejected'}
    }
    try {
      const actual = await transport.read()
      return {receipt:actual,stale:false,outcome:observedNewSyncCycle(before,actual)?'observed':'uncertain'}
    } catch {
      return {...failedSyncPoll(current),outcome:'uncertain'}
    }
  }
}
export function summarizeSyncAttempts(results: SyncStatus[]): string {
  const accepted=results.filter(r=>r.outcome==='accepted').length
  const observed=results.filter(r=>r.outcome==='observed').length
  const uncertain=results.filter(r=>r.outcome==='uncertain').length
  const rejected=results.filter(r=>r.outcome==='rejected').length
  return '同步任务：已受理 '+accepted+'，待核实 '+uncertain+'，拒绝 '+rejected+'。'
    +(observed?' 状态回读发现 '+observed+' 个新同步周期（无法确认触发者）。':'')
    +'受理不等于同步完成。'
}
const stateLabels:Record<string,string>={queued:'排队',running:'同步中',idle:'空闲',failed:'失败',interrupted:'中断',not_started:'未开始'}
const outcomeLabels:Record<SyncOutcome,string>={accepted:'本次请求已受理',observed:'发现新周期（触发者不明）',uncertain:'本次请求待核实',rejected:'本次请求被拒绝'}
export function syncFolderLabel(folder:string):string {
  return folder==='inbox'?'收件箱':'已发送'
}
export function syncStatusLabel(entry?:SyncStatus):string {
  if (!entry?.receipt) return '待核实'
  if (entry.stale) return '状态待核实'
  return stateLabels[entry.receipt.state] || '待核实'
}
function formatStamp(stamp:number|null):string {
  if (!validTimestamp(stamp)) return '无记录'
  return new Intl.DateTimeFormat('zh-CN',{timeZone:'Asia/Shanghai',year:'numeric',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',second:'2-digit',hour12:false}).format(new Date(stamp*1000))
}
export function syncStatusDetail(folder:string,entry?:SyncStatus):string {
  const parts=[syncFolderLabel(folder)+' '+syncStatusLabel(entry)]
  if (entry?.stale && entry.receipt) parts.push('上次已核实状态 '+(stateLabels[entry.receipt.state]||'未知'))
  const receipt=entry?.receipt
  if(receipt){
    parts.push('请求 '+formatStamp(receipt.requested),'最近处理 '+formatStamp(receipt.completed)+'（北京时间，不代表全部导入完成）')
    if(receipt.pendingCount!==null)parts.push('待导入 '+receipt.pendingCount)
  }
  if(entry?.outcome)parts.push(outcomeLabels[entry.outcome])
  return parts.join(' · ')
}
