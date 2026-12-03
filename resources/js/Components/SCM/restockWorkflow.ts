export type Channel = '海运' | '空运' | '快递' | '铁路'
export type Node = { id: string; label: string; protected?: boolean }
export type Workflow = { version: number; channel: Channel; nodes: Node[] }
export type Milestone = { date: string; actor: string; note: string; source: string; recordedAt?: string }
export type Events = Record<string, Milestone>
const node = (id: string, label: string, locked = false): Node => ({ id, label, protected: locked })
const start = [node('demand','缺货预警'),node('purchase','采购确认'),node('label','蓝标箱唛'),node('pack','工厂装箱'),node('pickup','物流提货')]
const end = [node('delivered','送达海外仓',true),node('received','仓库收货',true),node('putaway','全部上架',true),node('closed','备货结案',true)]
const middle: Record<Channel, Node[]> = {
  海运: [node('depart','实际开船'),node('port','目的港到港'),node('customs','清关完成')],
  空运: [node('depart','实际起飞'),node('port','目的机场到达'),node('customs','清关完成')],
  快递: [node('depart','国际转运'),node('customs','清关完成')],
  铁路: [node('depart','实际发车'),node('port','目的站到达'),node('customs','清关完成')],
}
export const channels: Channel[] = ['海运','空运','快递','铁路']
export function defaultWorkflow(channel: Channel): Workflow {
  return {version:1,channel,nodes:[...start,...middle[channel],...end].map(n=>({...n}))}
}
export function nodeStates(workflow: Workflow, events: Events, historicallyCompleted = false) {
  const frontier = workflow.nodes.reduce((last,n,i)=>events[n.id] ? i : last,-1)
  return workflow.nodes.map((n,i)=>({...n,state: events[n.id] ? 'verified' : (historicallyCompleted || i<frontier) ? 'inferred' : i===frontier+1 ? 'current' : 'pending',event:events[n.id]}))
}
export function workflowError(w: Workflow): string {
  if(w.nodes.some(n=>!n.id || !n.label.trim()) || new Set(w.nodes.map(n=>n.id)).size!==w.nodes.length) return '节点 ID 必须唯一，名称不能为空'
  const protectedIds=end.map(n=>n.id)
  const actual=w.nodes.filter(n=>protectedIds.includes(n.id)).map(n=>n.id)
  if(actual.join()!==protectedIds.join() || w.nodes.at(-1)?.id!=='closed') return '收货、上架与结案核心节点顺序不可变，结案必须在最后'
  return ''
}
