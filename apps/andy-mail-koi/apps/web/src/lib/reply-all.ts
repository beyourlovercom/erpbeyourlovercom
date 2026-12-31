import type { AccountSummary, EmailDetail } from '~/types/mail'

const valid = (address: unknown): address is string => typeof address === 'string' && /^[^\s@<>]+@[^\s@<>]+\.[^\s@<>]+$/.test(address)
export const splitRecipients = (raw?: string) => (raw || '').split(/[,;\n]/).map(x=>x.trim()).filter(Boolean)
export type ReplyAllPlan={sourceId:string,accountId:string,to:string,cc:string[]}

/** Only current server-verified target and additional canonical original To/Cc.
 * Never infer From or Bcc; no role expansion beyond generic sender capability.
 */
export function canonicalReplyAll(email: Pick<EmailDetail,'id'|'accountId'|'bylReplyTarget'|'bylReplyAll'> | null, account: AccountSummary | null): ReplyAllPlan | null {
  if(!email||!account||email.accountId!==account.id||account.access?.canSend!==true||account.bylComposeCapabilities?.multipleRecipients!==true||account.bylComposeCapabilities?.aliasOnly||!email.id.startsWith(account.id+'~')||!(/^[a-f0-9]{32}~[a-f0-9]{32}~inbox$/).test(email.id))return null
  if(!valid(email.bylReplyTarget)||!Array.isArray(email.bylReplyAll)||email.bylReplyAll.length>20||!email.bylReplyAll.every(valid))return null
  const target=email.bylReplyTarget
  const self=new Set([account.email,account.bylSenderAddress].filter(valid).map(x=>x.toLowerCase()))
  if(self.has(target.toLowerCase()))return null
  const seen=new Set([...self,target.toLowerCase()])
  const cc:string[]=[]
  for(const address of email.bylReplyAll){const key=address.toLowerCase();if(!seen.has(key)){seen.add(key);cc.push(address)}}
  return cc.length?{sourceId:email.id,accountId:account.id,to:target,cc}:null
}
export function hasAdditionalReplyRecipients(draft:{to?:string,cc?:string,bcc?:string}|null|undefined,target:string|null|undefined):boolean {
  if(!draft)return false
  if(splitRecipients(draft.cc).length||splitRecipients(draft.bcc).length)return true
  const to=splitRecipients(draft.to)
  return to.length>1||!!(to.length===1&&target&&to[0]?.toLowerCase()!==target.toLowerCase())
}
export function missingReplyAllCc(plan:ReplyAllPlan,draft:{to?:string,cc?:string,bcc?:string}):string[] {
  const to=splitRecipients(draft.to)
  if(!to.some(x=>x.toLowerCase()===plan.to.toLowerCase()))return []
  const already=new Set([...to,...splitRecipients(draft.cc),...splitRecipients(draft.bcc)].map(x=>x.toLowerCase()))
  return plan.cc.filter(x=>!already.has(x.toLowerCase()))
}
