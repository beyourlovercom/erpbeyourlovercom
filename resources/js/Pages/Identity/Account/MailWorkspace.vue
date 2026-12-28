<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3'
import axios from 'axios'
import { computed, nextTick, onMounted, ref, onBeforeUnmount, watch } from 'vue'
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue'
import ExmailWorkspace from './components/ExmailWorkspace.vue'
import OrderQuickView from '../../../Components/Orders/OrderQuickView.vue'
import TicketQuickView from '../../../Components/Support/TicketQuickView.vue'
import MailReplyQuote from './components/MailReplyQuote.vue'
import MailHtmlBody from './components/MailHtmlBody.vue'
import MailConversation from './components/MailConversation.vue'
import type {ConversationCard,ConversationBody} from './components/mailConversationTypes'
import DraftMailSignature from './components/DraftMailSignature.vue'
import MailFrequentContacts from './components/MailFrequentContacts.vue'
import { buildOutgoingMail } from './mailOutgoingHtml'
import MailComposeEditor from './components/MailComposeEditor.vue'
import { inlinePreviewHtml, type ComposeAttachment } from './mailComposeBody'
import MailTicketManualFlow from './components/MailTicketManualFlow.vue'
import SupportTicketSuggestion from './components/SupportTicketSuggestion.vue'
import { orderDetailPath } from './components/mailOrderDestination'
import type { ExmailAction, ExmailMessage, ExmailRow, MailTicketAssociation, MailTicketLink } from './components/exmailWorkspaceTypes'
import { mailForwardAttribution, mailQuoteAttribution, mailSenderPresentation, mailSnippet, makeMailQuote } from './mailWorkspacePresentation'
import { replyRecipient, sendFailureText } from './mailReplyRecipient'
import { createMailReadCache } from './mailReadCache'
import { syncRequestReadback, validSyncReceipt, trustedMailTime, type SyncReceipt, type SyncRequestState, type MailTimeEvidence } from './mailSyncPresentation'

type Tag = { id: string; name: string; color: string; count: number }
type Row = {
    id: string
    thread_id?:string
    subject: string
    from: string
    to: string
    date_header: string
    sort_at?: number
    time_source?: MailTimeEvidence["time_source"]
    snippet: string
    files: number
    state?: string
    failure_reason?: string | null
    smtp_code?: number | null
    reply_target?: string | null
    reply_target_error?: string | null
    text?: string | null
    body_html?: string | null
    format?: "html" | "plain" | null
    folder?: 'inbox' | 'sent'
    unread?: boolean | null
    starred?: boolean | null
    reply_accepted_at?: number | null
    forward_accepted_at?: number | null
    send_pending?: boolean
    send_failed?: boolean
    ticket_linked?: boolean
    reply_unknown?: boolean
}
type Detail = Row & { text: string; body_html?: string; attachments: { part: number; name: string }[]; message_id: string; reply_all_addresses?:string[] }
type Order = { id: number; number: string; customer: string; date: string; status: string; url: string; match?: 'exact_order_and_sender' }
type DetailResponse = Partial<Detail> & { linked_orders?: Order[]; orders_unavailable?: boolean; ticket_association?:MailTicketAssociation|null }
type Cursor = { epoch: number; before: number } | number
type Sync = SyncReceipt
const syncRequestState = ref<Record<string, SyncRequestState | undefined>>({})
const props = defineProps<{
    conversationEnabled?: boolean
    customerCommunicationEnabled?: boolean
    signatureEnabled?: boolean
    inlineImagesEnabled?: boolean
    statusIconsEnabled?: boolean
    readOnlySupport?: boolean
    initialFolder?: string
    initialMessage?: string|null
    account: { id: string; address: string; send: boolean; manage: boolean; sync_days: number; enabled: boolean; support_readonly?: boolean; support_sync?: boolean; send_address?: string }
    canOrders: boolean
    canSwitch?: boolean
    canOpenSupportAllMail?: boolean
    canSuggestTickets?: boolean
    canLinkTickets?: boolean
    canShareWithGreta?: boolean
}>()
const base = '/account/mailboxes/' + props.account.id + '/workspace'
const pageContext = usePage()
const authId = computed(() => (pageContext.props as { auth?: { user?: { id?: string | number } } }).auth?.user?.id)
const folders: Record<string, string> = { inbox: '收件箱', sent: '已发送', all_mail: '全部已同步邮件', unread: '未读', outbox: '发送记录' }
const states: Record<string, string> = {
    not_started: '未开始',
    queued: '排队中',
    running: '同步中',
    idle: '本轮完成',
    failed: '失败',
    interrupted: '已中断',
    uncertain: '发送结果不确定，请先核实',
    sending: '发送中',
    accepted: 'SMTP 已接受，待确认收件',
    submitted: '已提交',
    pending: '等待 SMTP 回执',
    unknown: '结果未核实',
    not_claimed: 'ERP 尚无发送登记，可原编号重试',
    cancelled: '未登记请求已取消',
}
const syncErrors: Record<string, string> = {
    imap_body_incomplete: '邮件未完整返回，未保存',
    imap_body_uid: '邮件 UID 校验失败，未保存',
    imap_message_too_large: '邮件超过 10 MiB 上限，未保存',
    imap_body_size: '邮件大小校验失败，未保存',
    imap_login: '邮箱认证失败',
    imap_search: '无法读取邮箱中的邮件列表',
    support_incremental_task_failed: '本轮 Support 自动同步失败，原邮件仍保留在腾讯邮箱，可重试。',
    support_sync_unavailable: '暂时无法获取 Support 同步状态，请稍后重试。',
    imap_uidvalidity_changed: '腾讯邮箱目录标识已变化：已暂停此目录，保留原邮件，需核对后恢复。',
    imap_reconcile_metadata: '腾讯邮箱返回的接收时间或 UID 元数据不完整，未确认本轮对账。',
    imap_reconcile_window_limit: '近48小时邮件数超过本轮安全核对上限，需拆分核查。',
    imap_reconcile_future_arrival: '腾讯邮箱返回异常接收时间，已暂停本轮核对。',
    imap_connect: '腾讯邮箱连接暂时不可用',
    imap_fetch_body: '腾讯邮箱读取邮件暂时中断',
    imap_reconcile_bad_uid: '腾讯邮箱返回异常 UID，已暂停本轮核对。',
}
function syncError(error?: string | null) {
    return (error && syncErrors[error]) || '同步未完成，未通过的邮件未保存'
}
const tags = ref<Tag[]>([]),
    total = ref(0),
    marks = ref<Record<string, string[]>>({})
const rows = ref<Row[]>([]),
    view = ref('inbox'),
    q = ref(''),
    appliedQuery = ref(''),
    searchAll = ref(true),
    searchOrigin = ref('inbox'),
    pageSize = ref(20),
    folderTotal = ref<number | null>(null),
    selected = ref<Detail>(),
    next = ref<Cursor>(),
    history = ref<Cursor[]>([]),
    openedOutbox = ref<Row>(),
    selectedSort = ref<'asc'|'desc'>('desc')
const activeRow = ref<Row>(), loadingMessage = ref(false), readerNotice = ref(''), orderNotice = ref('')
const busy = ref(false),
    error = ref(''),
    notice = ref(''),
    panel = ref(''),
    sync = ref<Record<string, Sync>>({})
const composeExpanded=ref(false),composeMinimized=ref(false),composeRecipientsOpen=ref(false)
function replyAllAddresses(m:Detail|undefined){
    if(!m||sendMode.value.vita||!sendMode.value.write||(activeRow.value?.folder||view.value)==='sent'||!Array.isArray(m.reply_all_addresses))return []
    const target=replyRecipient(m,'inbox',false)
    if(target.warning||!target.recipient)return []
    const excluded=new Set([sendMode.value.address,props.account.address,target.recipient].map(v=>v.toLowerCase()))
    return [...new Map(m.reply_all_addresses.filter(a=>typeof a==='string'&&/^[^\s@<>;,]+@[^\s@<>;,]+$/.test(a)&&!excluded.has(a.toLowerCase())).map(a=>[a.toLowerCase(),a])).values()].slice(0,19)
}
const inlineCompose=computed(()=>['回复','转发'].includes(panel.value)&&!!selected.value)
function closeComposePanel(){
    if(busy.value||ticketBusy.value||imageReading.value)return
    if(uncertain.value&&['写邮件','回复','转发'].includes(panel.value)){error.value='发送结果尚未核实，请保留本次草稿并核对发送记录。';return}
    if(['写邮件','回复','转发'].includes(panel.value)&&(draft.value.body.trim()||draft.value.rich||files.value.length||include.value.length)&&!window.confirm('放弃本次未发送草稿？'))return
    panel.value=''
}
const chosen = ref<string[]>([]),
    name = ref(''),
    color = ref('teal'),
    edit = ref('')
const orders = ref<Order[]>([]),
    results = ref<Order[]>([]),
    recommended = ref<Order[]>([]), recommendationError=ref(''), recommendationLoading=ref(false),
    term = ref(''),
    picked = ref<number[]>([])
const colors: Record<string, string> = {
    teal: '#277d78',
    blue: '#447bcc',
    orange: '#c68122',
    purple: '#8568b1',
    red: '#bd5050',
    gray: '#677a84',
}
const isOutboxView = (key: string) => key === 'outbox' || key === 'vita_sent'
const filtered = computed(() =>
    isOutboxView(view.value) ? rows.value.filter((r) =>
        [r.subject, r.from, r.to, r.id, r.snippet, r.state]
            .join(' ')
            .toLowerCase()
            .includes(q.value.toLowerCase()),
    ) : rows.value,
)
const labels = (id: string) => tags.value.filter((t) => marks.value[id]?.includes(t.id))
const sendMode = computed(() => mailSenderPresentation(props.account))
const statusIcons = computed(() => props.statusIconsEnabled === true && props.account.support_readonly === true)
const statusFilter = ref('')
// Membership is fixed only for this open Unread workspace. Read status and
// mailbox authorization still come from the real backend on every operation.
const unreadSessionIds=ref<string[]|null>(null)
function validUnreadIds(value:unknown):value is string[]{
    return Array.isArray(value)&&value.length<=1000&&value.every(id=>typeof id==='string'&&/^[a-f0-9]{32}$/.test(id))
        &&new Set(value).size===value.length
}
function unreadRowsValid(value:unknown,ids:string[]):value is Row[]{
    if(!Array.isArray(value))return false
    const allowed=new Set(ids)
    return value.every(row=>row&&typeof row.id==='string'&&allowed.has(row.id)&&row.folder==='inbox')
        &&new Set(value.map(row=>row.id)).size===value.length
}

const statusFilters = [{id:'',label:'全部'},{id:'unread',label:'✉ 未读'},{id:'replied',label:'↩ 已回复'},{id:'attachments',label:'📎 有附件'},{id:'pending',label:'◷ 待确认'},{id:'failed',label:'! 失败'},{id:'forwarded',label:'↪ 已转发'},{id:'star',label:'★ 星标'},{id:'ticket',label:'▣ 工单'}]
const canStatusFilter = computed(()=>statusIcons.value && ['inbox','all_mail','unread','sent'].includes(view.value))
function statusFields(r:Row) {
    if(statusIcons.value && r.state) return {replyAcceptedAt:r.reply_accepted_at,forwardAcceptedAt:r.forward_accepted_at}
    return statusIcons.value ? {replyAcceptedAt:r.reply_accepted_at,forwardAcceptedAt:r.forward_accepted_at,
        sendPending:r.send_pending,sendFailed:r.send_failed,ticketLinked:r.ticket_linked,replyUnknown:r.reply_unknown} : {}
}
type StatusPatch = Partial<Pick<Row,'reply_accepted_at'|'forward_accepted_at'|'send_pending'|'send_failed'|'starred'|'ticket_linked'|'reply_unknown'|'unread'>>
function statusPatch(id:string,patch:StatusPatch) {
    rows.value=rows.value.map(r=>r.id===id?{...r,...patch}:r)
    if(activeRow.value?.id===id)activeRow.value={...activeRow.value,...patch}
    if(selected.value?.id===id)selected.value={...selected.value,...patch}
    conversationCards.value=conversationCards.value.map(r=>r.id===id?{...r,...patch}:r)
}
let statusRefreshBusy=false
async function refreshStatuses(signal?: AbortSignal) {
    if(!statusIcons.value||isOutboxView(view.value)||blocked.value||statusRefreshBusy||!rows.value.length)return
    const scope=accountRevision,folder=view.value,readRevision=readStateRevision; statusRefreshBusy=true
    try {
        const data=await post('/statuses',{ids:rows.value.map(r=>r.id)},signal)
        if(signal?.aborted||scope!==accountRevision||blocked.value||folder!==view.value||readRevision!==readStateRevision)return
        const patches = data.items || {}
        const update = <T extends Row>(row: T): T => {
            const patch = patches[row.id] as StatusPatch | undefined
            if(!patch || !Object.keys(patch).some(k => row[k as keyof StatusPatch] !== patch[k as keyof StatusPatch]))return row
            return {...row,...patch}
        }
        const updated=rows.value.map(update)
        if(updated.some((row,i)=>row!==rows.value[i]))rows.value=updated
        if(activeRow.value)activeRow.value=update(activeRow.value)
        if(selected.value)selected.value=update(selected.value)
        const receiptChanged=conversationCards.value.some(c=>patches[c.id]?.reply_accepted_at&&patches[c.id].reply_accepted_at!==c.reply_accepted_at)
        conversationCards.value=conversationCards.value.map(c=>patches[c.id]?{...c,...patches[c.id]}:c)
        if(receiptChanged&&activeRow.value&&props.conversationEnabled&&!panel.value)void loadConversation(activeRow.value.id)
        if(data.receipt_available===false)notice.value='发送回执暂不可核验，保留已确认状态。'
    } catch(e) {if(!signal?.aborted&&scope===accountRevision&&accessDenied(e))invalidateAccess()}
    finally{statusRefreshBusy=false}
}

const folderOptions = computed(() => Object.entries(folders)
    .filter(([id]) => (id !== 'outbox' || sendMode.value.showOutbox) && (id !== 'unread' || !props.canOpenSupportAllMail))
    .flatMap(([id, label]) => {
        if (sendMode.value.vita && id === 'sent') return [
            { id: 'vita_sent', label: '已发送' },
            { id: 'sent', label: 'Support 历史已发送', count: sync.value.sent?.message_count },
        ]
        return [{ id, label, count: sync.value[id]?.message_count }]
    }))
const sentHistoryLabel = computed(() => sendMode.value.vita ? 'Support 历史已发送' : folders.sent)

const ticketBusy = ref(false)
const orderKnown=ref(false),ticketAssociation=ref<MailTicketAssociation|null>(null)
const ticketActionLabel=computed(()=>ticketAssociation.value?.tickets.length?'看工单':ticketAssociation.value?.restricted?'工单已关联':ticketAssociation.value?'转工单':props.canLinkTickets?'工单':'转工单')
const orderActionLabel=computed(()=>orders.value.length?'看订单':orderKnown.value?'连订单':props.canOrders?'订单':'连订单')
function updateTicketAssociation(value:MailTicketAssociation|null){if(selected.value&&!loadingMessage.value){ticketAssociation.value=value;if(statusIcons.value&&value)statusPatch(selected.value.id,{ticket_linked:value.tickets.length>0})}}
const supportSyncAvailable = computed(() => props.account.support_readonly === true && props.account.support_sync === true)
const supportSyncActive = computed(() => supportSyncAvailable.value && ['queued','running'].includes(sync.value.inbox?.state || ''))
const syncStatusText = computed(() => {
    const current = sync.value.inbox
    if (supportSyncActive.value) return current?.state === 'queued' ? '同步请求已提交' : '同步中…'
    if (syncRequestState.value.inbox==='uncertain' || syncRequestState.value.sent==='uncertain') return '已请求同步 · 等待核实'
    const checked=current?.completed
    if (checked) return '最近同步检查 ' + new Date(checked*1000).toLocaleString('zh-CN',{timeZone:'Asia/Shanghai'})
    return undefined
})
const methods = computed(() => ({
    star: statusIcons.value && !isOutboxView(view.value),
    pageRead: statusIcons.value && view.value==='inbox',
    bulkRead: statusIcons.value && ['inbox','all_mail','unread'].includes(view.value),
    bulkUnread: statusIcons.value && ['inbox','all_mail','unread'].includes(view.value),
    sync: props.account.enabled && (!props.account.support_readonly || supportSyncAvailable.value) && !supportSyncActive.value,
    compose: sendMode.value.write,
    reply: sendMode.value.write && (showCustomer.value?!!selected.value?.message_id&&(activeRow.value?.folder||view.value)!=='sent':(!!selected.value?.message_id || (conversationMode.value&&conversationCards.value.some(r=>r.folder==='inbox')))),
    forward: sendMode.value.forward && !!selected.value,
    tag: props.account.manage && !!selected.value, order: props.canOrders && !!selected.value,
    ticket: props.canLinkTickets === true && !!selected.value && (activeRow.value?.folder || view.value) === 'inbox',
    download: !!selected.value?.attachments?.length,
    read: !props.readOnlySupport && !!selected.value && !!selected.value.unread && (activeRow.value?.folder || view.value) !== 'sent',
    unread: !props.readOnlySupport && !!selected.value && selected.value.unread === false && (activeRow.value?.folder || view.value) !== 'sent',
}))
const dates = new Intl.DateTimeFormat('zh-CN', { timeZone: 'Asia/Shanghai', year: 'numeric', month: '2-digit', day: '2-digit' })
const times = new Intl.DateTimeFormat('zh-CN', { timeZone: 'Asia/Shanghai', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' })
function mailTime(raw: string, evidence?: MailTimeEvidence) {
    const t=trustedMailTime(raw,evidence)
    return t.ms!==null ? {datetime:new Date(t.ms).toISOString(),time:times.format(t.ms),day:dates.format(t.ms),timeTitle:t.title}
        : {time:evidence?.time_source==='unknown'?'时间待核实':raw||undefined,timeTitle:t.title}
}
function viewLabels(id: string) {
    return labels(id).map(t => ({text: t.name, color: colors[t.color]}))
}
const viewRows = computed<ExmailRow[]>(() => {
    const arr = filtered.value.slice()
    if (view.value === 'vita_sent') {
        const direction = selectedSort.value === 'asc' ? 1 : -1
        arr.sort((a,b) => direction * ((Date.parse(a.date_header) || 0) - (Date.parse(b.date_header) || 0)))
    } else if (view.value === 'outbox' && selectedSort.value === 'asc') arr.reverse()
    return arr.map(r => ({
        id: r.id, subject: r.state && !(sendMode.value.vita && isOutboxView(view.value)) ? (states[r.state] || r.state) : (r.subject || '（无主题）'),
        person: (r.folder || view.value) === 'sent' || (sendMode.value.vita && isOutboxView(view.value)) ? r.to : r.from,
        snippet: r.state ? (sendMode.value.vita && isOutboxView(view.value) ? states[r.state] || r.state : r.id) : mailSnippet(r.snippet),
        ...mailTime(r.date_header,r), unread: view.value === 'vita_sent' ? false : typeof r.unread === 'boolean' ? r.unread : null,
        starred: typeof r.starred === 'boolean' ? r.starred : null,
        hasAttachments: typeof r.files === 'number' ? r.files > 0 : null,
        ...statusFields(r), labels: viewLabels(r.id), status: r.state ? (states[r.state] || r.state) : undefined,
    }))
})
const viewMessage = computed<ExmailMessage | undefined>(() => {
    if (isOutboxView(view.value) && openedOutbox.value) {
        const o = openedOutbox.value
        return { id: o.id, subject: o.subject || '发送记录', status: states[o.state || ''] || o.state,
            ...mailTime(o.date_header), direction: 'outbox', person:sendMode.value.vita ? '收件人：' + o.to : o.from,address:sendMode.value.vita ? o.from : o.to,
            labels:[...(sendMode.value.vita ? [{text:'发件人：' + o.from}] : []), ...(o.format?[{text:o.format==='html'?'HTML · SMTP 接受不等于送达':'纯文本 · SMTP 接受不等于送达'}]:[])],
            body:o.state==='accepted'&&o.text?o.text:sendFailureText(o.failure_reason,o.smtp_code,o.state)||'发送记录反映提交状态；SMTP 接受不代表对方已收到。',bodyHtml:o.state==='accepted'?o.body_html||null:null }
    }
    const m = selected.value
    if (!m) {
        const row = activeRow.value
        return row ? { id: row.id, subject: row.subject || '（无主题）', person: (row.folder || view.value) === 'sent' ? row.to : row.from,
            ...mailTime(row.date_header,row), ...statusFields(row), unread: row.unread, labels: viewLabels(row.id), direction: (row.folder || view.value) === 'sent' ? 'sent' : 'inbox' } : undefined
    }
    return { id: m.id, subject: m.subject || '（无主题）', person: (activeRow.value?.folder || view.value) === 'sent' ? m.to : m.from,
        ...mailTime(m.date_header,m.time_source?m:activeRow.value), ...statusFields(m), unread: (activeRow.value?.folder || view.value) === 'sent' ? false : m.unread, labels: [...viewLabels(m.id), ...(m.time_source==='provider_internaldate'||m.time_source==='unknown'? [{text:m.time_source==='provider_internaldate'?'腾讯接收时间':'时间待核实'},{text:'原邮件日期：'+(m.date_header||'缺失')}] : [])], body: m.text || null, bodyHtml: m.body_html || null,
        direction: (activeRow.value?.folder || view.value) === 'sent' ? 'sent' : 'inbox',
        attachments: loadingMessage.value ? [] : (m.attachments || []).map(a => ({id: a.part, label: a.name, href: attachment(a.part)})) }
})
const quickOrder = ref<{ path: string; number: string }>()
const quickTicket=ref<{messageId:string;ticketId:number;number:string}>()
const ticketModalKey=ref(0),ticketPreviewInvalid=ref(false)
function closeTicketPreview(){
    quickTicket.value=undefined
    if(ticketPreviewInvalid.value){ticketPreviewInvalid.value=false;ticketAssociation.value=null;ticketModalKey.value++}
}
function viewTicket(row:MailTicketLink){if(selected.value && ticketAssociation.value?.tickets.some(t=>t.id===row.id)){ticketPreviewInvalid.value=false;quickTicket.value={messageId:selected.value.id,ticketId:row.id,number:row.number}}}
function viewOrder(row: Order) {
    const path = linkedOrderPath(row)
    if (path) quickOrder.value = { path, number: row.number }
}
function cancelOrder(row: Order) {
    if (!busy.value && selected.value && window.confirm('取消此邮件与订单 ' + row.number + ' 的关联？不会删除邮件或订单。'))
        return run(() => change('remove', [row.id]))
}
const gretaShareBusy = ref(false)
const gretaShareStatus = ref('')
async function shareWithGreta(mid: string, share: boolean, attachments = false) {
    if (!props.canShareWithGreta || gretaShareBusy.value || !mid
        || !window.confirm(share ? (attachments ? '共享该邮件正文和附件给 Greta？' : '仅共享该邮件正文给 Greta？') : '撤销 Greta 对该邮件的手动共享？')) return
    gretaShareBusy.value = true
    gretaShareStatus.value = ''
    try {
        await axios.post('/exmail/greta/share/' + props.account.id + '/' + mid, { share, attachments })
        gretaShareStatus.value = share ? '已共享给 Greta' : '已撤销手动共享'
    } catch {
        gretaShareStatus.value = '未能确认结果，请重试'
    } finally {
        gretaShareBusy.value = false
    }
}
function toolbarAction(action: ExmailAction) {
    if (busy.value || loadingMessage.value || panel.value) return
    if (action.kind === 'sync' && methods.value.sync) return run(() => poll(true))
    if (action.kind === 'compose' && methods.value.compose) return compose('写邮件')
    if(action.kind==='star'&&methods.value.star&&action.messageId&&rows.value.some(r=>r.id===action.messageId))return run(async()=>{
        const id=action.messageId!,data=await post('/messages/'+id+'/star',{starred:!!action.value});statusPatch(id,{starred:data.starred});
        if(statusFilter.value==='star'&&!data.starred)await load(view.value,history.value,true)
    })
    if(['pageRead','bulkRead','bulkUnread'].includes(action.kind)&&statusIcons.value&&action.ids?.length&&!isOutboxView(view.value))return run(async()=>{
        const data=await post('/bulk-read-state',{ids:action.ids,read:action.kind!=='bulkUnread'})
        readStateRevision++
        for(const [id,unread] of Object.entries(data.items||{}))if(typeof unread==='boolean')statusPatch(id,{unread})
        if(view.value!=='unread'&&statusFilter.value==='unread')await load(view.value,history.value,true)
        if(data.skipped)notice.value='部分邮件不属于收件箱，未修改。'
    })
    if (!selected.value || action.messageId !== selected.value.id) return
    if (action.kind === 'read' && methods.value.read) return run(() => setReadState(action.messageId!, true))
    if (action.kind === 'unread' && methods.value.unread) return run(() => setReadState(action.messageId!, false))
    if (action.kind === 'reply' && methods.value.reply) {
        if(conversationMode.value&&!showCustomer.value)return run(()=>replyConversation())
        compose('回复')
    }
    if (action.kind === 'forward' && methods.value.forward) compose('转发')
    if (action.kind === 'tag' && methods.value.tag) open('标注')
    if (action.kind === 'ticket' && methods.value.ticket) open('关联工单')
    if (action.kind === 'order' && methods.value.order) return run(async () => {
        const messageId = selected.value?.id
        if(!orderKnown.value){
            const data = await link('list')
            if (!Array.isArray(data.orders) || selected.value?.id !== messageId) return
            orders.value = data.orders;orderKnown.value=true
        }
        open('关联订单')
        recommendationLoading.value=true
        recommendationError.value=''
        try {
            const data=await link('recommend')
            if(selected.value?.id===messageId&&panel.value==='关联订单'){
                if(!Array.isArray(data.orders))throw Error('候选格式异常')
                recommended.value=data.orders.filter((o:Order)=>o.match==='exact_order_and_sender')
            }
        } catch { recommendationError.value='暂未读取推荐订单，仍可手动搜索。' }
        finally { recommendationLoading.value=false }
    })
}
function page(dir: 'previous'|'next') {
    if (dir === 'previous' && history.value.length) return run(() => load(view.value, history.value.slice(0,-1)))
    if (dir === 'next' && next.value != null) return run(() => load(view.value, [...history.value,next.value!]))
}
function openRow(id: string) {
    if (busy.value || panel.value || blocked.value) return
    const row = rows.value.find(item => item.id === id)
    if (!row) return
    gretaShareStatus.value = ''
    if (isOutboxView(view.value)) {
        clearConversation()
        if (sendMode.value.vita) {
            const scope = accountRevision, revision = ++readRevision
            openedOutbox.value = undefined
            return run(async () => {
                const detail = (await axios.get(base + '/outbox/' + row.id)).data
                if (scope !== accountRevision || revision !== readRevision || blocked.value) return
                if (detail.id !== row.id) throw Error('发送记录核验失败，请刷新')
                if (view.value === 'vita_sent' && detail.state !== 'accepted') {
                    rows.value = rows.value.filter(r => r.id !== row.id)
                    folderTotal.value = rows.value.length
                    notice.value = '发送状态已更新，请查看完整发送记录。'
                    return
                }
                openedOutbox.value = detail
            })
        }
        openedOutbox.value = row
        return
    }
    void read(row)
}
const post = async (path: string, data: object, signal?: AbortSignal) => (await (signal ? axios.post(base + path, data, {signal}) : axios.post(base + path, data))).data
const mark = (data: object) => post('/tags', data)
const link = (op: string, data: object = {}) =>
    post('/messages/' + selected.value!.id + '/orders', { op, ...data })
async function run(fn: () => Promise<void>) {
    if (busy.value || blocked.value) return
    cancelBackground()
    const scope = accountRevision
    busy.value = true
    error.value = ''
    notice.value = ''
    try {
        await fn()
    } catch (e) {
        if (scope !== accountRevision) return
        const status = axios.isAxiosError(e) ? e.response?.status : 0
        if (accessDenied(e)) {
            invalidateAccess()
            return
        }
        error.value =
            e instanceof Error && !axios.isAxiosError(e)
                ? e.message
                : status === 403
                  ? '没有访问权限'
                  : status === 400
                    ? '请检查输入、标签重名或分页游标'
                    : status === 409
                      ? '邮箱工作台未启用或状态不允许'
                      : status === 422
                        ? '请检查填写内容'
                        : '操作未完成，请刷新后核实结果'
    } finally {
        if (scope === accountRevision) {
            busy.value = false
            if (!activeRow.value && rows.value.length && !panel.value && !blocked.value) schedulePrefetch()
        }
    }
}
async function refreshTags() {
    if (props.account.support_readonly) { tags.value = []; marks.value = {}; return }
    const scope = accountRevision
    const data = (await axios.get(base + '/tags')).data
    if (scope !== accountRevision || blocked.value) return
    tags.value = data.tags
    total.value = data.total
    if (rows.value.length && !isOutboxView(view.value)) {
        const projected = (await mark({ op: 'marks', ids: rows.value.map((r) => r.id) })).marks
        if (scope === accountRevision && !blocked.value) marks.value = projected
    }
}
async function submitFolderSearch() {
    appliedQuery.value = q.value.trim()
    if (view.value !== 'all_mail') searchOrigin.value = view.value
    const target = view.value === 'unread' ? 'unread' : (sendMode.value.vita && view.value === 'sent') ? 'sent' : searchAll.value && folders[view.value] && !isOutboxView(view.value) && appliedQuery.value
        ? 'all_mail' : !appliedQuery.value && view.value === 'all_mail' ? searchOrigin.value : view.value
    await load(target, [], true)
}
function statusSearch(){
    return statusIcons.value&&statusFilter.value&&statusFilter.value!=='unread'?{status_filter:statusFilter.value}:{}
}
function searchFor(cursors:Cursor[]){
    const cursor=cursors.at(-1)
    return {query:appliedQuery.value,page:typeof cursor==='number'?cursor:0,limit:pageSize.value,sort:selectedSort.value}
}
async function load(key: string, cursors: Cursor[] = [], keepQuery = false) {
    if (key === 'vita_sent' && !sendMode.value.vita) return
    const scope = accountRevision
    const enteringUnread=key==='unread'&&(view.value!=='unread'||unreadSessionIds.value===null)
    if(key!=='unread'||enteringUnread)unreadSessionIds.value=null
    stopPrefetch()
    closeReader()
    readCache.clear()
    if (view.value !== key && !keepQuery) { q.value = ''; appliedQuery.value = ''; searchOrigin.value = key; statusFilter.value='' }
    if(enteringUnread){q.value='';appliedQuery.value='';searchOrigin.value='unread';statusFilter.value='';cursors=[]}
    view.value = key
    openedOutbox.value = undefined
    rows.value = []
    folderTotal.value = null
    next.value = undefined
    history.value = cursors
    const search=searchFor(cursors)
    const statusQuery=statusSearch()
    const unreadFilter=key==='unread'||statusFilter.value==='unread'
    const unreadParams=key==='unread'
        ? enteringUnread?{unread_only:true,capture_unread_session:true}:{unread_session_ids:unreadSessionIds.value!}
        : unreadFilter?{unread_only:true}:{}
    let data
    try{
        data = isOutboxView(key)
            ? (await axios.get(base + '/outbox')).data
            : folders[key] ? await post('/folders/' + (unreadFilter ? 'all_mail' : key) + '/search', {...search,...statusQuery,...unreadParams})
            : await mark({ op: 'view', tag: key, ...search })
    }catch(e){
        if(enteringUnread&&!accessDenied(e))throw new Error('未能完整建立本次未读清单，请稍后刷新或先在收件箱处理。')
        throw e
    }
    if (scope !== accountRevision || blocked.value) return
    if(key==='unread'){
        if(enteringUnread){
            if(!validUnreadIds(data.unread_session_ids)||data.total!==data.unread_session_ids.length
                ||!unreadRowsValid(data.items,data.unread_session_ids))throw new Error('未读清单未能完整核实，请刷新后重试。')
            unreadSessionIds.value=[...data.unread_session_ids]
        }else if(!unreadRowsValid(data.items,unreadSessionIds.value!))throw new Error('未读清单返回异常，请刷新后重试。')
    }
    rows.value = key === 'vita_sent' ? (data.items as Row[]).filter(r => r.state === 'accepted') : data.items
    next.value = key === 'vita_sent' ? undefined : data.next
    folderTotal.value = key === 'vita_sent' ? rows.value.length : typeof data.total === 'number' ? data.total : null
    await refreshTags()
    if (scope === accountRevision && !blocked.value) schedulePrefetch()
}

/** Refresh the same unread session page, not the changing unread predicate.
 * Keep active reader, draft and current page. A genuinely removed/inaccessible
 * row is never reinserted just because it was in the entry membership.
 */
async function refreshUnreadPage(signal?:AbortSignal,manual=false):Promise<boolean>{
    if(view.value!=='unread'||signal?.aborted||blocked.value||panel.value||loadingMessage.value||(!manual&&busy.value))return false
    const ids=unreadSessionIds.value
    if(ids===null){
        if(manual){await load('unread');return true}
        return false
    }
    const scope=accountRevision,revision=readStateRevision,search=searchFor(history.value),status=statusSearch()
    const active=activeRow.value?.id
    const oldVisible=active?rows.value.some(r=>r.id===active):false
    const unchanged=()=>!signal?.aborted&&scope===accountRevision&&!blocked.value&&view.value==='unread'
        &&unreadSessionIds.value===ids&&revision===readStateRevision&&!panel.value&&!loadingMessage.value
        &&JSON.stringify(searchFor(history.value))===JSON.stringify(search)&&JSON.stringify(statusSearch())===JSON.stringify(status)
        &&activeRow.value?.id===active
    const data=await post('/folders/all_mail/search',{...search,...status,unread_session_ids:ids,refresh:true},signal)
    if(!unchanged())return false
    if(!unreadRowsValid(data.items,ids))throw new Error('未读清单返回异常，原视图已保留。')
    if(JSON.stringify(rows.value)!==JSON.stringify(data.items))rows.value=data.items
    next.value=data.next
    folderTotal.value=typeof data.total==='number'?data.total:null
    if(active&&oldVisible){
        const fresh=(data.items as Row[]).find(r=>r.id===active)
        if(fresh){
            statusPatch(active,{unread:fresh.unread,starred:fresh.starred,reply_accepted_at:fresh.reply_accepted_at,
                forward_accepted_at:fresh.forward_accepted_at,send_pending:fresh.send_pending,send_failed:fresh.send_failed,
                ticket_linked:fresh.ticket_linked,reply_unknown:fresh.reply_unknown})
        }else{
            // A missing row can also mean an explicit filter/page shift.
            // Reauthorize the original ID instead of guessing that it is deleted.
            try{
                const {data:detail}=await axios.get(base+'/messages/'+active)
                if(unchanged()&&detail&&typeof detail.unread==='boolean')statusPatch(active,{unread:detail.unread})
            }catch(e){
                if(unchanged()){
                    if(accessDenied(e))invalidateAccess()
                    else if(axios.isAxiosError(e)&&e.response?.status===404){closeReader();readCache.clear()}
                    else notice.value='未能重新核实原邮件，请稍后刷新。'
                }
            }
        }
    }
    if(manual&&active&&unchanged()&&props.conversationEnabled)void loadConversation(active)
    return true
}
// Never persist mail in browser storage. A cached body is a previously authorized
// projection in this open mailbox, not authorization for further operations.
// Each click revalidates against the current ERP/007 permission gates.
let readRevision = 0, accountRevision = 0, prefetchRevision = 0
let prefetchTimer: number | undefined
const blocked = ref(false)
function accessDenied(e: unknown) {
    return axios.isAxiosError(e) && [401, 403, 409, 419].includes(e.response?.status ?? 0)
}
function stopPrefetch() {
    prefetchRevision++
    if (prefetchTimer !== undefined) window.clearTimeout(prefetchTimer)
    prefetchTimer = undefined
}
function closeReader() {
    clearConversation()
    readRevision++
    stopPrefetch()
    readCache.cancelExcept()
    activeRow.value = undefined
    selected.value = undefined
    openedOutbox.value = undefined
    orders.value = [];orderKnown.value=false;ticketAssociation.value=null
    quickOrder.value = undefined;quickTicket.value=undefined
    loadingMessage.value = false
    readerNotice.value = ''
    orderNotice.value = ''
}
function invalidateAccess() {
    blocked.value = true
    unreadSessionIds.value=null
    closeReader()
    readCache.clear()
    rows.value = []
    orders.value = []
    tags.value = []
    marks.value = {}
    sync.value = {}
    syncRequestState.value={}
    total.value = 0
    folderTotal.value = null
    appliedQuery.value = ''
    q.value = ''
    results.value = []
    draft.value = { to: '', cc: '', bcc: '', subject: '', body: '', rich:'', key: '' }
    pendingSends.value = []
    clearQuote()
    files.value = []
    include.value = []
    panel.value = ''
    confirmation.value = false
    gretaShareStatus.value = ''
    error.value = '邮箱访问权限已变更，请刷新后重新确认'
}
// A separate, cancellable projection: ordinary reader opens first, and
// fetching thread metadata/bodies never calls the read-state mutation.
const conversationCards=ref<ConversationCard[]>([]),conversationMembers=ref<string[]>([]),conversationLoadedIds=ref<string[]>([]),conversationRelated=ref<(Row&{relation:string[]})[]>([])
const conversationBodies=ref<Record<string,ConversationBody & Partial<Detail>>>({})
const conversationErrors=ref<Record<string,string>>({}),conversationBusyIds=ref<string[]>([])
const conversationNext=ref<number|null>(null),conversationComplete=ref(false)
const conversationLoading=ref(false),conversationError=ref('')
const showCustomer=ref(false),customerChoices=ref<string[]>([]),customerAddress=ref(''),customerOrder=ref<number|null>(null)
const customerCards=ref<ConversationCard[]>([]),customerMemberIds=ref<string[]>([]),customerAllMemberIds=ref<string[]>([]),customerOrders=ref<{id:number;number:string}[]>([])
const customerNext=ref<number|null>(null),customerLoading=ref(false),customerComplete=ref(false),customerError=ref(''),customerSenderRecent=ref(false)
const relatedUnavailable=ref<string[]>([])
const customerAnchor=computed(()=>activeRow.value&&selected.value?.id===activeRow.value.id?{id:activeRow.value.id,kind:'archive'}:
    openedOutbox.value?.state==='accepted'&&sendMode.value.vita?{id:openedOutbox.value.id,kind:'receipt'}:null)
const conversationMode=computed(()=>props.conversationEnabled&&conversationCards.value.length>1)
const readerContextMode=computed(()=>conversationMode.value||showCustomer.value)
let customerAbort:AbortController|undefined
let conversationRevision=0,conversationAbort:AbortController|undefined
const detailControllers=new Map<string,AbortController>()
function clearConversation(){
    conversationRevision++
    customerAbort?.abort();customerAbort=undefined
    showCustomer.value=false;customerChoices.value=[];customerAddress.value='';customerOrder.value=null;customerCards.value=[];customerMemberIds.value=[];customerAllMemberIds.value=[];customerOrders.value=[];customerNext.value=null;customerLoading.value=false;customerComplete.value=false;customerError.value='';customerSenderRecent.value=false;relatedUnavailable.value=[]
    conversationAbort?.abort();conversationAbort=undefined
    for(const ctrl of detailControllers.values())ctrl.abort()
    detailControllers.clear();conversationCards.value=[];conversationMembers.value=[];conversationLoadedIds.value=[];conversationRelated.value=[];conversationBodies.value={}
    conversationErrors.value={};conversationBusyIds.value=[];conversationNext.value=null;conversationComplete.value=false
    conversationLoading.value=false;conversationError.value=''
}
const relatedSearchRows=computed(()=>props.conversationEnabled&&appliedQuery.value.trim()&&selected.value
    ? rows.value.filter(r=>!r.state&&r.id!==selected.value?.id&&!(showCustomer.value?customerAllMemberIds.value:conversationMembers.value).includes(r.id)&&!conversationRelated.value.some(c=>c.id===r.id)):[])
const relatedCards=computed<ConversationCard[]>(()=>[
    ...conversationRelated.value.map(r=>({...r,folder:r.folder||'inbox'} as ConversationCard)),
    ...relatedSearchRows.value.map(r=>({...r,folder:r.folder||'inbox',origin:'search' as const}))
].filter(r=>!relatedUnavailable.value.includes(r.id)&&(!showCustomer.value||!customerAllMemberIds.value.includes(r.id))))
function findContextCard(id:string){return conversationCards.value.find(r=>r.id===id)||customerCards.value.find(r=>r.id===id)||relatedCards.value.find(r=>r.id===id)}
async function openCustomer(){
    if(!props.customerCommunicationEnabled||!customerAnchor.value||panel.value||blocked.value)return
    showCustomer.value=true
    if(customerAddress.value)await loadCustomer(customerAddress.value)
    else if(!customerChoices.value.length)await loadCustomer()
}
function showConversation(){
    customerAbort?.abort();customerAbort=undefined;customerLoading.value=false;showCustomer.value=false
}
async function chooseCustomer(address:string){
    if(!customerChoices.value.includes(address))return
    customerOrder.value=null;customerAddress.value=address;customerCards.value=[];customerMemberIds.value=[];customerAllMemberIds.value=[];customerOrders.value=[];customerNext.value=null
    await loadCustomer(address)
}
async function loadCustomer(address?:string,append=false){
    const anchor=customerAnchor.value
    if(!props.customerCommunicationEnabled||!anchor||blocked.value||!showCustomer.value||panel.value)return
    if(append&&customerNext.value===null)return
    customerAbort?.abort();const ctrl=new AbortController();customerAbort=ctrl
    const revision=conversationRevision,scope=accountRevision
    const current=()=>!ctrl.signal.aborted&&scope===accountRevision&&revision===conversationRevision&&!blocked.value&&showCustomer.value&&customerAnchor.value?.id===anchor.id
    customerLoading.value=true;customerError.value=''
    try{
        const data=await post('/messages/'+anchor.id+'/customer-communication',{kind:anchor.kind,page:append?customerNext.value:0,
            ...(address?{address}:{}),...(customerOrder.value!==null?{order_id:customerOrder.value}:{})},ctrl.signal)
        if(!current())return
        if(!Array.isArray(data.choices)||data.choices.some((v:unknown)=>typeof v!=='string'||!v.includes('@'))||data.choices.length>20
            ||!Array.isArray(data.items)||!Array.isArray(data.outgoing)||!validUnreadIds(data.member_ids)||!validUnreadIds(data.all_member_ids)
            ||data.member_ids.some((id:string)=>!data.all_member_ids.includes(id))||data.items.some((r:ConversationCard)=>!data.member_ids.includes(r.id))
            ||data.outgoing.some((r:ConversationCard)=>!r.job_id||r.id!=='reply:'+r.job_id||!r.accepted_at))
            throw Error('客户身份或邮件列表未核实')
        customerChoices.value=data.choices
        if(!address){
            if(data.choices.length===1){customerAddress.value=data.choices[0];await loadCustomer(customerAddress.value)}
            return
        }
        if(data.address!==address||!data.choices.includes(address))throw Error('客户邮箱不一致')
        const next=new Map<string,ConversationCard>()
        if(append)for(const c of customerCards.value)if(data.member_ids.includes(c.id)||data.outgoing.some((r:ConversationCard)=>r.id===c.id))next.set(c.id,c)
        for(const c of [...data.items,...data.outgoing] as ConversationCard[])next.set(c.id,c)
        customerCards.value=[...next.values()];customerMemberIds.value=data.member_ids;customerAllMemberIds.value=data.all_member_ids
        customerAddress.value=address;customerNext.value=typeof data.next==='number'?data.next:null
        customerOrders.value=Array.isArray(data.order_options)?data.order_options:[]
        customerComplete.value=data.complete===true;customerSenderRecent.value=data.sender_recent_only===true
        if(selected.value&&data.member_ids.includes(selected.value.id))conversationBodies.value={...conversationBodies.value,[selected.value.id]:selected.value}
        if(openedOutbox.value&&next.has('reply:'+openedOutbox.value.id))conversationBodies.value={...conversationBodies.value,['reply:'+openedOutbox.value.id]:{text:openedOutbox.value.text??undefined,body_html:openedOutbox.value.body_html??undefined,from:openedOutbox.value.from,to:openedOutbox.value.to,subject:openedOutbox.value.subject,attachments:[]}}
    }catch(e){
        if(!current())return
        if(axios.isAxiosError(e)&&e.response?.status===404){closeReader();readCache.clear();notice.value='原邮件已不可用。';return}
        if(axios.isAxiosError(e)&&[401,403,419].includes(e.response?.status??0)){invalidateAccess();return}
        customerError.value='客户沟通记录暂未核实，请稍后重试。'
    }finally{if(current())customerLoading.value=false}
}
async function setCustomerOrder(id:string){
    customerOrder.value=id?Number(id):null
    customerCards.value=[];customerMemberIds.value=[];customerNext.value=null
    if(customerAddress.value)await loadCustomer(customerAddress.value)
}
async function loadConversation(anchor:string,append=false){
    if(!props.conversationEnabled||blocked.value||activeRow.value?.id!==anchor)return
    if(append&&conversationNext.value===null)return
    conversationAbort?.abort()
    const ctrl=new AbortController();conversationAbort=ctrl
    const revision=conversationRevision,scope=accountRevision
    const current=()=>!ctrl.signal.aborted&&revision===conversationRevision&&scope===accountRevision&&!blocked.value&&activeRow.value?.id===anchor
    conversationLoading.value=true;conversationError.value=''
    try{
        const data=await post('/messages/'+anchor+'/conversation',{page:append?conversationNext.value:0},ctrl.signal)
        if(!current())return
        if(!Array.isArray(data.items)||!Array.isArray(data.outgoing)||!validUnreadIds(data.member_ids)
            ||!data.member_ids.includes(anchor)||data.items.some((r:ConversationCard)=>!data.member_ids.includes(r.id))
            ||data.outgoing.some((r:ConversationCard)=>!r.job_id||r.id!=='reply:'+r.job_id||!data.member_ids.includes(r.source_id)))
            throw Error('会话身份未核实')
        const entries=[...data.items,...data.outgoing] as ConversationCard[]
        const nextCards=new Map<string,ConversationCard>()
        if(append)for(const c of conversationCards.value)if(data.member_ids.includes(c.id)||data.outgoing.some((r:ConversationCard)=>r.id===c.id))nextCards.set(c.id,c)
        for(const c of entries)nextCards.set(c.id,c)
        // Preserve the active original even if its old message lies outside
        // the first 20 cards; never invent a member not confirmed by the provider.
        if(selected.value?.id===anchor&&!nextCards.has(anchor))nextCards.set(anchor,{...selected.value,folder:activeRow.value?.folder||'inbox'})
        conversationCards.value=[...nextCards.values()];conversationMembers.value=data.member_ids
        conversationLoadedIds.value=[...new Set([...(append?conversationLoadedIds.value.filter(id=>data.member_ids.includes(id)):[]),...data.items.map((r:ConversationCard)=>r.id)])]
        if(!append)conversationRelated.value=Array.isArray(data.related)?data.related.filter((r:Row)=>/^[a-f0-9]{32}$/.test(r.id)&&!data.member_ids.includes(r.id)):[]
        conversationNext.value=typeof data.next==='number'?data.next:null
        conversationComplete.value=data.complete===true
        const retained=new Set([...conversationCards.value,...customerCards.value,...relatedCards.value].map(c=>c.id))
        conversationBodies.value=Object.fromEntries(Object.entries(conversationBodies.value).filter(([id])=>retained.has(id)))
        if(selected.value?.id===anchor)conversationBodies.value={...conversationBodies.value,[anchor]:selected.value}
    }catch(e){
        if(!current())return
        if(axios.isAxiosError(e)&&[401,403,419].includes(e.response?.status??0)){invalidateAccess();return}
        if(axios.isAxiosError(e)&&e.response?.status===404){closeReader();readCache.clear();notice.value='原邮件已不可用。';return}
        conversationError.value='会话暂未完整读取，仍可查看原邮件。'
    }finally{if(current())conversationLoading.value=false}
}
async function refreshConversation(){
    const anchor=activeRow.value?.id
    if(!anchor||blocked.value||panel.value||!props.conversationEnabled)return
    await refreshStatuses()
    if(activeRow.value?.id===anchor&&!blocked.value)await loadConversation(anchor)
}
async function expandConversation(id:string):Promise<(ConversationBody & Partial<Detail>)|undefined>{
    const row=findContextCard(id)
    if(!row||blocked.value)return
    if(conversationBodies.value[id])return conversationBodies.value[id]
    if(detailControllers.has(id))return
    const ctrl=new AbortController();detailControllers.set(id,ctrl)
    const scope=accountRevision,revision=conversationRevision,anchor=activeRow.value?.id??openedOutbox.value?.id
    const current=()=>!ctrl.signal.aborted&&scope===accountRevision&&revision===conversationRevision&&!blocked.value&&(activeRow.value?.id??openedOutbox.value?.id)===anchor&&!!findContextCard(id)
    conversationBusyIds.value=[...conversationBusyIds.value,id]
    conversationErrors.value={...conversationErrors.value,[id]:''}
    try{
        const {data}=await axios.get(row.job_id?base+'/outbox/'+row.job_id:base+'/messages/'+id,{signal:ctrl.signal})
        if(!current())return
        if(row.job_id&&(data.id!==row.job_id||data.state!=='accepted'||data.accepted_at!==row.accepted_at))throw Error('发送回执仍未核实')
        const detail={...data,id,attachments:row.job_id?[]:(data.attachments||[])}
        conversationBodies.value={...conversationBodies.value,[id]:detail}
        return detail
    }catch(e){
        if(!current())return
        if(axios.isAxiosError(e)&&[401,403,419].includes(e.response?.status??0)){invalidateAccess();return}
        if(axios.isAxiosError(e)&&e.response?.status===404){
            if(row.job_id){
                // The durable accepted receipt remains true even if its old
                // sender body is no longer retained. Do not fabricate text.
                conversationBodies.value={...conversationBodies.value,[id]:{}}
            }else{
                conversationCards.value=conversationCards.value.filter(c=>c.id!==id);customerCards.value=customerCards.value.filter(c=>c.id!==id);relatedUnavailable.value=[...relatedUnavailable.value,id]
                const next={...conversationBodies.value};delete next[id];conversationBodies.value=next
            }
        }else conversationErrors.value={...conversationErrors.value,[id]:'正文暂不可用，请重试。'}
    }finally{
        if(detailControllers.get(id)===ctrl)detailControllers.delete(id)
        if(scope===accountRevision&&revision===conversationRevision)conversationBusyIds.value=conversationBusyIds.value.filter(x=>x!==id)
    }
}
async function replyConversation(id?:string,mode:'回复'|'转发'|'回复全部'='回复'){
    if(!sendMode.value.write||panel.value||blocked.value)return
    const candidateSet=id?[findContextCard(id)].filter((r):r is ConversationCard=>!!r):conversationCards.value
    const candidates=candidateSet.filter(c=>c.folder==='inbox'&&(id?id===c.id:conversationLoadedIds.value.includes(c.id)))
        .sort((a,b)=>(b.sort_at||Date.parse(b.date_header||'')/1000||0)-(a.sort_at||Date.parse(a.date_header||'')/1000||0)||b.id.localeCompare(a.id))
    for(const candidate of candidates){
        let body:(ConversationBody & Partial<Detail>)|undefined=conversationBodies.value[candidate.id]
        if(!body&&detailControllers.has(candidate.id)){error.value='正在读取来信，请稍后重试回复。';return}
        if(!body)body=await expandConversation(candidate.id)
        if(!body){error.value='来信暂未成功读取，请重试。';return}
        if(!body.message_id||(mode!=='转发'&&replyRecipient(body as Detail,'inbox',sendMode.value.vita).warning))continue
        if(selected.value?.id!==candidate.id){
            if(isOutboxView(view.value))await load('inbox')
            // Only this deliberate reply choice opens/marks that exact incoming
            // message. Other expanded cards remain at their own true read state.
            await read({...candidate,...body,id:candidate.id,folder:'inbox',files:candidate.files||0,snippet:'',subject:candidate.subject||'',from:candidate.from||'',to:candidate.to||'',date_header:candidate.date_header||''} as Row)
        }
        if(selected.value?.id===candidate.id&&!blocked.value){if(mode==='回复全部'){openReplyAll()}else compose(mode);return}
    }
    error.value=!id&&conversationNext.value!==null?'请先加载更早邮件，核实最近一封可回复的来信。':'未核实可回复的来信，请选择具体邮件重新读取。'
}
const readCache = createMailReadCache<DetailResponse>(async (id, signal) => {
    const response = await axios.get<DetailResponse>(base + '/messages/' + id, { signal })
    return response.data
}, { limit: 6, ttlMs: 30_000, revoked: accessDenied, onRevoked: invalidateAccess })

function schedulePrefetch() {
    stopPrefetch()
    if (document.hidden || blocked.value || isOutboxView(view.value) || !props.account.enabled) return
    const scope = accountRevision, revision = prefetchRevision
    const ids = rows.value.filter(row => !row.state).slice(0, 3).map(row => row.id)
    prefetchTimer = window.setTimeout(async () => {
        prefetchTimer = undefined
        // One request at a time, no attachment bytes or send calls, stop at user interaction.
        for (const id of ids) {
            if (scope !== accountRevision || revision !== prefetchRevision || blocked.value || document.hidden || busy.value || panel.value || loadingMessage.value) break
            if (readCache.peek(id) !== undefined) continue
            try { await readCache.load(id) } catch { break }
        }
    }, 1500)
}
function observeRender(start: number, kind: 'cache' | 'fresh') {
    // Browser performance entries contain only duration, never IDs or email data.
    void nextTick(() => {
        if (typeof performance.measure === 'function') {
            const label = 'mail-reader-' + kind
            try {
                performance.clearMeasures(label)
                performance.measure(label, { start, end: performance.now() })
            } catch { /* Performance telemetry must not affect reading. */ }
        }
    })
}
let readStateRevision = 0
async function setReadState(id: string, read: boolean) {
    const scope = accountRevision, folder = view.value, revision = ++readStateRevision
    try {
        const data = await post('/messages/' + id + '/read-state', {read})
        if (scope !== accountRevision || blocked.value || typeof data.unread !== 'boolean') return
        const unread = data.unread
        const stillLatest=revision===readStateRevision
        // Invalidate any earlier silent status/list response after the confirmed
        // local mark. Never remove an entry just because it is now read.
        readStateRevision++
        statusPatch(id,{unread})
        if (folder!=='unread'&&statusFilter.value==='unread'&&view.value===folder&&stillLatest) {
            const cursor = history.value.at(-1), query = appliedQuery.value, sort = selectedSort.value
            const result = await post('/folders/all_mail/search', {query, page: typeof cursor === 'number' ? cursor : 0, limit: pageSize.value, sort, unread_only: true,...(statusFilter.value&&statusFilter.value!=='unread'?{status_filter:statusFilter.value}:{})})
            if (scope === accountRevision && !blocked.value && view.value === folder && revision + 1 === readStateRevision && history.value.at(-1) === cursor && appliedQuery.value === query && selectedSort.value === sort) {
                rows.value = result.items; next.value = result.next
                folderTotal.value = typeof result.total === 'number' ? result.total : null
            }
        }
    } catch (e) {
        if (scope !== accountRevision) return
        if (accessDenied(e)) invalidateAccess()
        else if (activeRow.value?.id === id) notice.value = '未能确认邮件已读状态，请重试'
    }
}
async function read(row: Row) {
    if (row.state || blocked.value) return
    cancelBackground()
    const started = performance.now(), revision = ++readRevision
    const scope = accountRevision
    const current = () => revision === readRevision && scope === accountRevision && activeRow.value?.id === row.id && !blocked.value
    clearConversation()
    stopPrefetch()
    readCache.cancelExcept(row.id)
    activeRow.value = row
    selected.value = undefined
    orders.value = [];orderKnown.value=false;ticketAssociation.value=null
    quickOrder.value = undefined;quickTicket.value=undefined
    readerNotice.value = ''
    orderNotice.value = ''
    error.value = ''
    notice.value = ''
    loadingMessage.value = true
    const cached = readCache.peek(row.id)
    if (cached) {
        // Order links and attachment operations are never restored from cached data.
        selected.value = { ...row, ...cached, attachments: [], id: row.id } as Detail
        observeRender(started, 'cache')
    }
    try {
        const data = await readCache.load(row.id)
        if (!current()) return
        selected.value = { ...row, ...data, id: row.id } as Detail
        // Association state is applied only from the fresh response, never cached body.
        ticketAssociation.value=data.ticket_association??null
        if(statusIcons.value)statusPatch(row.id,{reply_accepted_at:data.reply_accepted_at,forward_accepted_at:data.forward_accepted_at,send_pending:data.send_pending,send_failed:data.send_failed,starred:data.starred,ticket_linked:data.ticket_linked,reply_unknown:data.reply_unknown})
        loadingMessage.value = false
        observeRender(started, 'fresh')
        if(props.conversationEnabled)void loadConversation(row.id)
        if (!props.readOnlySupport && (row.folder || view.value) !== 'sent' && data.unread === true) void setReadState(row.id, true)
        else if ((row.folder || view.value) !== 'sent' && data.unread === false) rows.value = rows.value.map(r => r.id === row.id ? {...r, unread: false} : r)
        if (props.canOrders) {
            if (Array.isArray(data.linked_orders)) {orders.value = data.linked_orders;orderKnown.value=true}
            else if (data.orders_unavailable) orderNotice.value = '暂未加载关联订单，点击连订单重试'
            else {
                // Rolling deployment compatibility: older ERP has no combined response.
                const linked = await post('/messages/' + row.id + '/orders', { op: 'list' })
                if (current() && Array.isArray(linked.orders)) {orders.value = linked.orders;orderKnown.value=true}
            }
        }
    } catch (e) {
        if (accessDenied(e) && scope === accountRevision) {
            if (!blocked.value) invalidateAccess()
            return
        }
        if (!current()) return
        if (loadingMessage.value) {
            selected.value = undefined
            orders.value = [];orderKnown.value=false;ticketAssociation.value=null
            readCache.clear()
            readerNotice.value = '邮件读取失败，请重新点击邮件'
        } else {
            orderKnown.value=false;orderNotice.value = '暂未加载关联订单，点击订单重试'
        }
    } finally {
        if (current()) loadingMessage.value = false
    }
}
function forgetCachedOnHide() {
    if (document.hidden) {
        cancelBackground()
        stopPrefetch()
        // Preserve only the open, already authorized reader/draft; discard cache
        // and all background requests while tab is hidden.
        readCache.clear()
        clearConversation()
        if (loadingMessage.value) closeReader()
    } else if (activeRow.value && !panel.value && !busy.value && !blocked.value) {
        void read(activeRow.value)
    } else {
        void runBackgroundCheck(true)
    }
}
function forgetOnExit() { cancelBackground(); closeReader(); readCache.clear() }
function returnFromHistory(event: PageTransitionEvent) {
    if (!event.persisted) return
    // Cached pages can outlive session logout. Reload the authenticated route.
    forgetOnExit()
    window.location.reload()
}
// Owner Fast Mode: three-minute check only; never cause a foreground load.
const AUTO_POLL_MS=180_000
let background: AbortController | undefined
let listRefreshPending=false
const recoverBackground=()=>{void runBackgroundCheck(true)}
function cancelBackground(){background?.abort()}
function backgroundAllowed(){
    return !busy.value && !loadingMessage.value && !blocked.value && !activeRow.value &&
        !panel.value && !document.hidden && props.account.enabled
}
async function refreshFolderSilently(key:string,signal?:AbortSignal,manual=false){
    if(key==='unread')return refreshUnreadPage(signal,manual)
    if(signal?.aborted||blocked.value||view.value!==key||activeRow.value||panel.value||
        history.value.length||q.value||appliedQuery.value||statusFilter.value||loadingMessage.value||
        (!manual&&busy.value))return false
    const scope=accountRevision,limit=pageSize.value,sort=selectedSort.value
    const data=await post('/folders/'+key+'/search',{query:'',page:0,limit,sort,refresh:true},signal)
    if(signal?.aborted||scope!==accountRevision||blocked.value||view.value!==key||
        activeRow.value||panel.value||history.value.length||q.value||appliedQuery.value||
        statusFilter.value||loadingMessage.value||(!manual&&busy.value)||pageSize.value!==limit||selectedSort.value!==sort)return false
    if(!Array.isArray(data.items))throw new Error('mail_refresh_invalid')
    // Leave list/scroll/selection/cache in place; commit only actual changed rows.
    if(JSON.stringify(data.items)!==JSON.stringify(rows.value))rows.value=data.items
    next.value=data.next
    folderTotal.value=typeof data.total==='number'?data.total:null
    return true
}
async function poll(start = false, signal?:AbortSignal) {
    if ((props.account.support_readonly && !supportSyncAvailable.value) || blocked.value) return
    const scope = accountRevision
    // Support aliases share a single existing INBOX incremental task. Never start
    // a second poller or pretend that the historical Sent archive is being synced.
    for (const key of (props.account.support_readonly ? ['inbox'] : ['inbox', 'sent'])) {
        const old = sync.value[key]
        if(signal?.aborted||(!start&&signal&&!backgroundAllowed()))return
        let result:SyncReceipt
        if(start){
            try {
                const receipt=await axios.post(base+'/sync/'+key,{})
                if(scope!==accountRevision||blocked.value)return
                if(!validSyncReceipt(receipt.data) || (typeof receipt.status==='number' && receipt.status!==202))throw new Error('sync_receipt_invalid')
                result=receipt.data
                syncRequestState.value[key]='accepted'
            }catch(e){
                if(scope!==accountRevision||blocked.value)return
                if(accessDenied(e)){invalidateAccess();return}
                const status=axios.isAxiosError(e)?e.response?.status:undefined
                // 400/409/422 is a known rejection, not an unconfirmed request.
                if(status && [400,409,422].includes(status)){
                    syncRequestState.value[key]='rejected'
                    continue
                }
                syncRequestState.value[key]='uncertain'
                try {
                    const readback=(await axios.get(base+'/sync/'+key)).data
                    if(scope!==accountRevision||blocked.value)return
                    if(!validSyncReceipt(readback))continue
                    result=readback
                    syncRequestState.value[key]=syncRequestReadback(old,result)
                }catch(readError){
                    if(accessDenied(readError)){invalidateAccess();return}
                    continue
                }
            }
        } else {
            try{
                const status=(await(signal?axios.get(base+'/sync/'+key,{signal}):axios.get(base+'/sync/'+key))).data
                if(signal?.aborted||scope!==accountRevision||blocked.value)return
                if(!validSyncReceipt(status))throw new Error('sync_status_invalid')
                result=status
                if(syncRequestState.value[key]==='uncertain')syncRequestState.value[key]=syncRequestReadback(old,result)
                else if(syncRequestState.value[key]==='status_unavailable')syncRequestState.value[key]=undefined
            }catch(e){
                if(signal?.aborted||scope!==accountRevision||blocked.value)return
                if(accessDenied(e)){invalidateAccess();return}
                if(syncRequestState.value[key]!=='uncertain')syncRequestState.value[key]='status_unavailable'
                listRefreshPending=true
                continue
            }
        }
        if (signal?.aborted||scope !== accountRevision || blocked.value) return
        sync.value[key] = result
        if(signal && !start && old && (result.completed??0) > 0 && result.completed !== old.completed)listRefreshPending=true
        if (
            (start || !signal) && ((!start && old && result.completed !== old.completed
                && (!props.account.support_readonly || (result.completed??0) > 0))
                || (start && supportSyncAvailable.value && result.state === 'idle')) &&
            view.value === key &&
            !activeRow.value &&
            !history.value.length &&
            !q.value
        )
            try{await refreshFolderSilently(key,signal,start)}
            catch(e){if(accessDenied(e)){invalidateAccess();return};listRefreshPending=true}
    }
}
async function runBackgroundCheck(force=false){
    if(force)listRefreshPending=true
    if(background||!backgroundAllowed())return
    const controller=new AbortController()
    background=controller
    try{
        try{await poll(false,controller.signal)}
        catch(e){
            if(controller.signal.aborted)return
            if(accessDenied(e)){invalidateAccess();return}
            listRefreshPending=true
            // A failed status read is not evidence that the provider sync failed;
            // keep last successful timestamps and existing mail on screen.
            for(const key of(props.account.support_readonly?['inbox']:['inbox','sent'])){
                if(syncRequestState.value[key]!=='uncertain')syncRequestState.value[key]='status_unavailable'
            }
        }
        if(listRefreshPending&&!controller.signal.aborted&&backgroundAllowed()&&(['inbox','all_mail','unread'].includes(view.value)||(!props.account.support_readonly&&view.value==='sent'))){
            try{
                if(await refreshFolderSilently(view.value,controller.signal))listRefreshPending=false
            }catch(e){
                if(accessDenied(e)){invalidateAccess();return}
                // Retain existing rows and retry the list on next check even without another sync timestamp.
            }
        }
        if(!controller.signal.aborted&&backgroundAllowed())await refreshStatuses(controller.signal)
        if(!controller.signal.aborted&&backgroundAllowed())await backgroundRecovery(controller.signal)
    }finally{if(background===controller)background=undefined}
}
let timer: number
onMounted(() => {
    // Render the initial list before any background request; do not hold busy
    // while checking the sync task or reconciling receipt icons.
    void run(() => load(props.initialFolder === 'unread' ? 'unread' : 'inbox'))
        .then(async()=>{
            const mid=props.initialMessage
            if(mid && /^[a-f0-9]{32}$/.test(mid) && !blocked.value){
                // The existing exact-message endpoint rechecks mailbox read access.
                const row=rows.value.find(r=>r.id===mid) ?? {id:mid,subject:'',from:'',to:'',date_header:'',snippet:'',files:0,folder:'inbox' as const}
                await read(row)
            }
            void runBackgroundCheck()
        })
    timer = window.setInterval(() => {void runBackgroundCheck()}, AUTO_POLL_MS)
    document.addEventListener('visibilitychange', forgetCachedOnHide)
    window.addEventListener('online', recoverBackground)
    window.addEventListener('pagehide', forgetOnExit)
    window.addEventListener('pageshow', returnFromHistory)
})
watch([() => props.account.id, () => props.account.enabled, authId], ([id, enabled, actor], [oldId, oldEnabled, oldActor]) => {
    if (id === oldId && enabled === oldEnabled && actor === oldActor) return
    accountRevision++
    syncRequestState.value={}
    cancelBackground()
    invalidateAccess()
    busy.value = false
    // No old row/cached attachment/order may survive an identity or account change.
    // Normal Inertia navigation remounts this page. If it is reused instead,
    // fail closed until the user refreshes; never reuse the old mailbox base.
}, { flush: 'sync' })
onBeforeUnmount(() => {
    clearInterval(timer)
    document.removeEventListener('visibilitychange', forgetCachedOnHide)
    window.removeEventListener('online', recoverBackground)
    window.removeEventListener('pagehide', forgetOnExit)
    window.removeEventListener('pageshow', returnFromHistory)
    forgetOnExit()
})
function linkedOrderPath(order: Order) { return orderDetailPath(order, window.location.origin) }
function open(p: string) {
    composeExpanded.value=false;composeMinimized.value=false;composeRecipientsOpen.value=false
    panel.value = p
    error.value = ''
    notice.value = ''
    edit.value = ''
    name.value = ''
    color.value = 'teal'
    chosen.value = [...(marks.value[selected.value?.id || ''] || [])]
    picked.value = []
    term.value = ''
    results.value = []
    recommended.value=[];recommendationError.value='';recommendationLoading.value=false
}
function editTag(t: Tag) {
    edit.value = t.id
    name.value = t.name
    color.value = t.color
}
async function saveTag() {
    const data = await mark({ op: 'save', name: name.value, color: color.value, id: edit.value || undefined })
    if (!edit.value && panel.value === '标注')
        chosen.value.push(data.tags.find((t: Tag) => !tags.value.some((x) => x.id === t.id)).id)
    tags.value = data.tags
    edit.value = ''
    name.value = ''
}
async function remove(t: Tag) {
    if (!confirm('移除「' + t.name + '」将解除 ' + t.count + ' 封邮件的标注，保留邮件和附件。')) return
    await mark({ op: 'delete', id: t.id })
    panel.value = ''
    await load(view.value === t.id ? 'all' : view.value)
}
async function assign() {
    await mark({ op: 'assign', mid: selected.value!.id, ids: chosen.value })
    panel.value = ''
    if (folders[view.value]) await refreshTags()
    else await load(view.value)
}
async function change(op: string, ids: number[]) {
    try {
        const data=await link(op,{ids})
        if(!Array.isArray(data.orders))throw new Error('订单关联状态未能确认，请刷新')
        orders.value=data.orders;orderKnown.value=true
        if (op === 'remove') notice.value = '已取消关联。'
        else panel.value = ''
    } catch(e){orders.value=[];orderKnown.value=false;throw e}
}
const draft = ref({ to: '', cc: '', bcc: '', subject: '', body: '', rich:'', key: '' }),
    files = ref<ComposeAttachment[]>([]),
    imageReading=ref(false),
    include = ref<number[]>([]),
    uncertain = ref(false),
    confirmation = ref(false),
    quote = ref(''),
    quoteHtml = ref(''),
    quoteAttribution = ref(''),
    outgoing = ref<{plain:string;html:string}|null>(null)
const signature=ref<{html:string;text:string}|null>(null), signatureLoading=ref(false), signatureError=ref(''), signatureSkipped=ref(false)
function omitSignature(){signatureSkipped.value=true;signatureLoading.value=false;signatureError.value='';signature.value=null}
async function loadDraftSignature(key:string){
    signatureSkipped.value=false;signature.value=null;signatureError.value='';signatureLoading.value=Boolean(props.signatureEnabled)
    if(!props.signatureEnabled)return
    try{
        const {data}=await axios.get('/mail/signatures/current/'+props.account.id)
        if(draft.value.key!==key||signatureSkipped.value)return
        if(data.sender!==sendMode.value.address||typeof data.html!=='string'||typeof data.text!=='string')throw Error('signature scope')
        signature.value={html:data.html,text:data.text}
    }catch{if(draft.value.key===key&&!signatureSkipped.value)signatureError.value='签名暂时无法读取，可关闭重试或选择本封不附签名。'}
    finally{if(draft.value.key===key)signatureLoading.value=false}
}

// Only opaque operation metadata survives a refresh, scoped to this browser tab,
// authenticated actor and mailbox. Mail body, address, subject and attachments
// remain in volatile component memory and are never persisted in browser storage.
type SendKind='reply'|'forward'|'compose'
type SendState='unknown'|'not_claimed'|'pending'|'uncertain'|'failed'|'accepted'|'cancelled'
type SendPayload={idempotency_key:string;message:{to:string[];cc:string[];bcc:string[];subject:string;body:string;body_html:string;attachments:{name:string;data:string;cid?:string;mime?:string}[]};reply_to?:string;forward_source?:string}
type DraftSnapshot={draft:typeof draft.value;mode:string;quote:string;quoteHtml:string;quoteAttribution:string;signature:typeof signature.value}
type SendOperation={key:string;kind:SendKind;source:string|null;at:number;state:SendState;job?:string;failureReason?:string|null;smtpCode?:number|null;payload?:SendPayload;snapshot?:DraftSnapshot}
const RECOVERY_TTL=48*60*60*1000
const storageKey=authId.value==null?'':'byl-mail-send-identities-v1:'+authId.value+':'+props.account.id
function loadOperationMetadata():SendOperation[]{
    if(!storageKey||!sendMode.value.vita)return []
    try{
        const raw=JSON.parse(sessionStorage.getItem(storageKey)||'[]')
        if(!Array.isArray(raw))return []
        return raw.filter(r=>typeof r?.key==='string'&&/^[A-Za-z0-9_-]{1,128}$/.test(r.key)
            &&['reply','forward','compose'].includes(r.kind)&&typeof r.at==='number'
            &&r.at<=Date.now()
            &&(r.kind==='compose'?r.source===null:typeof r.source==='string'&&/^[a-f0-9]{32}$/.test(r.source)))
            .map(r=>({key:r.key,kind:r.kind,source:r.source,at:r.at,state:'unknown'}))
    }catch{return []}
}
const pendingSends=ref<SendOperation[]>(loadOperationMetadata())
const activeRecoveryKey=ref('')
const activeRecovery=computed(()=>pendingSends.value.find(r=>r.key===activeRecoveryKey.value))
const checkingRecovery=ref('')
function persistOperations(){
    if(!storageKey||!sendMode.value.vita)return
    try{sessionStorage.setItem(storageKey,JSON.stringify(pendingSends.value.map(({key,kind,source,at})=>({key,kind,source,at}))))}catch{/* ephemeral only if browser denies storage */}
}
function updateOperation(op:SendOperation,patch:Partial<SendOperation>){
    pendingSends.value=pendingSends.value.map(r=>r.key===op.key?{...r,...patch}:r);persistOperations()
}
function removeOperation(key:string){pendingSends.value=pendingSends.value.filter(r=>r.key!==key);persistOperations()}
function operationLabel(op:SendOperation){
    const subject=op.snapshot?.draft.subject||rows.value.find(r=>r.id===op.source)?.subject
    return (op.kind==='reply'?'回复':op.kind==='forward'?'转发':'新邮件')+' · '+(states[op.state]||op.state)+' · '+new Date(op.at).toLocaleTimeString('zh-CN',{hour:'2-digit',minute:'2-digit'})+(subject?' · '+subject:'')
}
function openRecovery(op:SendOperation){
    activeRecoveryKey.value=op.key
    open('发送结果')
}
async function openRecoverySource(op:SendOperation){
    if(!op.source||!/^[a-f0-9]{32}$/.test(op.source))return
    const row=rows.value.find(r=>r.id===op.source&&!r.state)??{id:op.source,subject:'',from:'',to:'',date_header:'',snippet:'',files:0,folder:'inbox' as const}
    if(isOutboxView(view.value))await load('inbox')
    await read(row)
    if(selected.value?.id===op.source&&!blocked.value)openRecovery(op)
}
function applyRecovery(op:SendOperation,result:{state?:unknown;id?:unknown;accepted_at?:unknown;failure_reason?:unknown;smtp_code?:unknown}){
    if(!pendingSends.value.some(r=>r.key===op.key))return
    const state=result?.state
    if(state==='accepted'&&typeof result.id==='string'&&/^[a-f0-9]{32}$/.test(result.id)&&typeof result.accepted_at==='number'&&Number.isInteger(result.accepted_at)&&result.accepted_at>0){
        if(op.source&&op.kind!=='compose')statusPatch(op.source,{[op.kind==='reply'?'reply_accepted_at':'forward_accepted_at']:result.accepted_at,reply_unknown:false})
        removeOperation(op.key)
        if(activeRecoveryKey.value===op.key&&panel.value==='发送结果')panel.value=''
        notice.value='原发送编号已核实：SMTP 已接受（不代表已送达），无需重发。'
        if(props.conversationEnabled&&op.kind==='reply'&&activeRow.value&&(op.source===activeRow.value.id||conversationMembers.value.includes(op.source||'')))void loadConversation(activeRow.value.id)
        return
    }
    if(state==='cancelled'){
        removeOperation(op.key)
        if(activeRecoveryKey.value===op.key&&panel.value==='发送结果')panel.value=''
        notice.value='未登记的原操作已取消，可重新编辑发送。'
        return
    }
    updateOperation(op,{state:state==='not_claimed'||state==='pending'||state==='uncertain'||state==='failed'?state:'unknown',
        failureReason:typeof result.failure_reason==='string'?result.failure_reason:null,
        smtpCode:typeof result.smtp_code==='number'?result.smtp_code:null,
        ...(typeof result.id==='string'&&/^[a-f0-9]{32}$/.test(result.id)?{job:result.id}:{})})
}
async function reconcileOperation(op:SendOperation,signal?:AbortSignal,cancelUnclaimed=false){
    if(!sendMode.value.vita||blocked.value||checkingRecovery.value)return
    const scope=accountRevision
    checkingRecovery.value=op.key
    try{
        const result=await post('/outbox/recover',{idempotency_key:op.key,kind:op.kind,source_message_id:op.source,...(cancelUnclaimed?{cancel_unclaimed:true}:{})},signal)
        if(scope!==accountRevision||signal?.aborted||blocked.value)return
        applyRecovery(op,result)
    }catch(e){
        if(scope!==accountRevision||signal?.aborted)return
        if(accessDenied(e)){invalidateAccess();return}
        updateOperation(op,{state:'unknown'})
        if(!signal)error.value='暂时无法核对原发送编号，请稍后再查。没有重复提交。'
    }finally{if(scope===accountRevision)checkingRecovery.value=''}
}
let recoveryCursor=0
async function backgroundRecovery(signal:AbortSignal){
    const pending=pendingSends.value.filter(r=>r.state!=='failed'&&Date.now()-r.at<RECOVERY_TTL)
    if(!pending.length||!sendMode.value.vita)return
    await reconcileOperation(pending[recoveryCursor++%pending.length],signal)
}
function captureOperation(payload:SendPayload):SendOperation{
    const kind:SendKind=panel.value==='回复'?'reply':panel.value==='转发'?'forward':'compose'
    const op:SendOperation={key:payload.idempotency_key,kind,source:kind==='compose'?null:selected.value!.id,at:Date.now(),state:'unknown',payload,
        snapshot:{draft:{...draft.value},mode:panel.value,quote:quote.value,quoteHtml:quoteHtml.value,quoteAttribution:quoteAttribution.value,signature:signature.value?{...signature.value}:null}}
    pendingSends.value=[...pendingSends.value,op];persistOperations()
    return op
}
async function dispatchOperation(op:SendOperation){
    if(!op.payload||blocked.value||!sendMode.value.vita)return
    const scope=accountRevision
    updateOperation(op,{state:'unknown'})
    try{
        const result=await post('/outbox',op.payload)
        if(scope!==accountRevision||blocked.value)return
        if(result.status==='cancelled'){applyRecovery(op,{state:'cancelled'});return}
        if(['submitted','queued','sending','pending'].includes(result.status)&&typeof result.id==='string'){
            updateOperation(op,{state:'pending',job:result.id})
            panel.value='';confirmation.value=false
            notice.value='发送记录 '+result.id+' · 等待 SMTP 回执'
            await refreshStatuses()
            return
        }
        // A POST ACK alone must never become a confirmed accepted receipt.
        openRecovery(op)
        await reconcileOperation(op)
    }catch(e){
        if(scope!==accountRevision||blocked.value)return
        if(axios.isAxiosError(e)&&e.response?.status===422){
            removeOperation(op.key) // Controller validation before admission; draft still editable.
            confirmation.value=false
            throw e
        }
        if(accessDenied(e)){invalidateAccess();return}
        openRecovery(op)
        await reconcileOperation(op) // Exact read only. Never repeat a POST automatically.
        if(pendingSends.value.some(r=>r.key===op.key))error.value='提交结果需要核实，原草稿已保留。可关闭此窗口处理其他邮件。'
    }
}
function retryOriginal(op:SendOperation){
    const current=pendingSends.value.find(r=>r.key===op.key)
    if(!current||current.state!=='not_claimed'||!current.payload)return Promise.resolve()
    return dispatchOperation(current)
}
function restoreFailed(op:SendOperation){
    if(op.state!=='failed'||(op.source!==null&&selected.value?.id!==op.source))return
    removeOperation(op.key)
    const saved=op.snapshot
    if(!saved){panel.value='';notice.value='原发送已确认失败，可重新编辑邮件。';return}
    open(saved.mode);draft.value={...saved.draft,key:crypto.randomUUID()}
    uncertain.value=false;confirmation.value=false;outgoing.value=null;files.value=[];include.value=[]
    quote.value=saved.quote;quoteHtml.value=saved.quoteHtml;quoteAttribution.value=saved.quoteAttribution
    signature.value=saved.signature;signatureLoading.value=false;signatureError.value=''
    notice.value='已恢复原草稿，修正后请重新确认发送。'
}
function clearQuote() {
    quote.value = ''
    quoteHtml.value = ''
    quoteAttribution.value = ''
}
watch(panel, value => { if (value !== '回复' && value !== '转发') clearQuote();if(!['写邮件','回复','转发'].includes(value))omitSignature() })
function openReplyAll(){
    const addresses=replyAllAddresses(selected.value)
    if(!addresses.length)return
    compose('回复')
    if(panel.value==='回复'){
        draft.value.cc=addresses.join(', ')
        composeRecipientsOpen.value=true
    }
}
function compose(mode: string) {
    if (props.account.support_readonly && !sendMode.value.write) return
    if (mode === '转发' && (!sendMode.value.forward || !selected.value || loadingMessage.value)) return
    if(sendMode.value.vita&&selected.value&&(mode==='回复'||mode==='转发')){
        const pending=pendingSends.value.find(r=>r.source===selected.value!.id&&r.kind===(mode==='回复'?'reply':'forward'))
        if(pending){openRecovery(pending);return}
    }
    open(mode)
    files.value = []
    include.value = []
    uncertain.value = false
    confirmation.value = false
    outgoing.value = null
    clearQuote()
    const m = selected.value,
        reply = mode === '回复',
        forward = mode === '转发'
    const target = replyRecipient(m, activeRow.value?.folder || view.value, sendMode.value.vita)
    draft.value = {
        key: crypto.randomUUID(),
        to: reply ? target.recipient : '',
        cc: '',
        bcc: '',
        subject: m && (reply || forward) ? (reply ? (/^re:/i.test(m.subject) ? '' : 'Re: ') : 'Fwd: ') + m.subject : '',
        rich:'',
        body: '',
    }
    if (reply && m) {
        if (target.warning) error.value = target.warning
        quote.value = makeMailQuote(m.from, m.date_header, m.text)
        quoteHtml.value = typeof m.body_html === 'string' ? m.body_html : ''
        quoteAttribution.value = mailQuoteAttribution(m.from, m.date_header)
    }
    if (forward && m) {
        quoteAttribution.value = mailForwardAttribution(m.from, m.date_header, m.subject, m.to || '')
        quote.value = makeMailQuote(m.from, m.date_header, m.text, quoteAttribution.value)
        quoteHtml.value = typeof m.body_html === 'string' ? m.body_html : ''
    }
    void loadDraftSignature(draft.value.key)
}
const attachment = (part: number) => base + '/messages/' + selected.value!.id + '/attachments/' + part
async function encoded(file: Blob) {
    return new Promise<string>((resolve, reject) => {
        const reader = new FileReader()
        reader.onload = () => resolve(String(reader.result).split(',')[1])
        reader.onerror = () => reject(new Error('附件读取失败'))
        reader.readAsDataURL(file)
    })
}
function confirmCompose() {
    if (!props.account.send || !props.account.enabled || uncertain.value || busy.value || imageReading.value) return
    if(!draft.value.to.trim()){composeRecipientsOpen.value=true;error.value='请输入收件人。';return}
    if (panel.value === '转发' && !draft.value.body.trim() && !quote.value && !quoteHtml.value) { error.value='请输入转发说明或保留原邮件正文。';return }
    if (panel.value === '回复' && sendMode.value.vita) {
        const target=replyRecipient(selected.value,activeRow.value?.folder || view.value,true)
        if (target.warning || draft.value.to.trim().toLowerCase()!==target.recipient.toLowerCase()) {
            error.value=target.warning || '回复地址必须与原邮件一致，请重新打开原邮件。';return
        }
    }
    if(signatureLoading.value||signatureError.value){error.value='请等签名读取完成，或选择本封不附签名。';return}
    if(files.value.length+include.value.length>8||files.value.reduce((n,f)=>n+f.file.size,0)>5242880){error.value='附件与正文图片合计最多 8 件、5 MB';return}
    error.value = ''
    try { outgoing.value = buildOutgoingMail(draft.value.body,quote.value,quoteHtml.value,quoteAttribution.value,signature.value||'',panel.value==='转发',draft.value.rich) }
    catch(e) { error.value=e instanceof Error?e.message:'邮件预览失败';return }
    confirmation.value = true
}
async function send() {
    if (!confirmation.value || !outgoing.value || !props.account.send || !props.account.enabled || uncertain.value) return
    const d = draft.value
    if (panel.value === '回复' && sendMode.value.vita) {
        const target=replyRecipient(selected.value,activeRow.value?.folder || view.value,true)
        if (target.warning || d.to.trim().toLowerCase()!==target.recipient.toLowerCase()) throw new Error(target.warning || '回复地址已变化，请重新确认。')
    }
    const addresses = (s: string) => s.split(/[,;，；\s]+/).filter(Boolean)
    const items = props.account.send_address ? [] : [...files.value]
    const check = () => {
        if (items.length > 8 || items.reduce((n, f) => n + f.file.size, 0) > 5242880)
            throw new Error('附件最多 8 件，合计 5 MB')
    }
    check()
    for (const part of props.account.send_address ? [] : include.value) {
        const blob = (await axios.get(attachment(part), { responseType: 'blob' })).data
        items.push({file:new File([blob], selected.value!.attachments.find((a) => a.part === part)!.name)})
        check()
    }
    const attachments = await Promise.all(items.map(async (f) => ({ name: f.file.name, data: await encoded(f.file), ...(f.cid?{cid:f.cid,mime:f.file.type}:{}) })))
    const message = {
        to: addresses(d.to),
        cc: addresses(d.cc),
        bcc: addresses(d.bcc),
        subject: d.subject,
        body: outgoing.value.plain,
        body_html: outgoing.value.html,
        attachments,
    }
    const payload:SendPayload={
        idempotency_key: d.key, message,
        reply_to: panel.value === '回复' ? selected.value?.id : undefined,
        forward_source: panel.value === '转发' && sendMode.value.vita ? selected.value?.id : undefined,
    }
    if(sendMode.value.vita)return dispatchOperation(captureOperation(payload))
    try {
        const result = await post('/outbox', payload)
        panel.value = ''
        confirmation.value = false
        notice.value = '发送记录 ' + result.id + ' · ' + (states[result.status] || result.status)
        await refreshStatuses()
    } catch (e) {
        if (!axios.isAxiosError(e) || !e.response || e.response.status >= 500) {
            uncertain.value = true
            throw new Error('提交结果不确定，请先核对发送记录，切勿重复发送。')
        }
        throw e
    }
}
</script>
<template>
  <Head title="邮件工作台 · BYL ERP" />
  <AuthenticatedLayout title="邮件工作台" :breadcrumbs="['BYL ERP', '邮件', '邮件工作台']">
    <OrderQuickView v-if="quickOrder" v-bind="quickOrder" @close="quickOrder = undefined" />
    <TicketQuickView v-if="quickTicket" :key="quickTicket.ticketId" v-bind="quickTicket" @invalid="ticketPreviewInvalid = true" @close="closeTicketPreview" />
    <ExmailWorkspace title="邮件工作台" :address="account.address"
      :subtitle="account.support_readonly ? (supportSyncAvailable ? 'Support 邮件 · 每 5 分钟自动同步' : 'Support 邮件 · 同步状态暂不可用') : account.sync_days ? '最近 ' + account.sync_days + ' 天' : '全部'"
      :folders="folderOptions"
      :folder="view" :rows="viewRows" :active-id="activeRow?.id ?? viewMessage?.id" :message="viewMessage"
      :inline-panel="inlineCompose" :conversation-mode="readerContextMode" :loading-message="loadingMessage" :body-unavailable-text="readerNotice || '此入口未提供正文，请到企业邮箱查看。'"
      :search="q"  :search-placeholder="view === 'vita_sent' ? '搜索已发送邮件' : view === 'outbox' ? '搜索当前发送记录' : sendMode.vita && view === 'sent' ? '搜索 Support 历史已发送' : (searchAll && folders[view] ? '搜索全部已同步邮件' : '搜索此文件夹全部已同步邮件')" :submit-search="!isOutboxView(view)" :sort-direction="selectedSort" :total-count="view === 'vita_sent' && folderTotal !== null ? filtered.length : folderTotal"
      :folder-link-selected="canOpenSupportAllMail && view === 'unread'" :capabilities="methods" :ticket-action-label="ticketActionLabel" :order-action-label="orderActionLabel" :busy="busy || loadingMessage || inlineCompose" :loading="busy && !rows.length" :error="panel ? '' : error"
      :notice="notice" :status-icons="statusIcons" :show-outbox-body="sendMode.vita && view === 'vita_sent'" :can-select="view !== 'vita_sent'" :can-previous="!!history.length" :can-next="!!next"
      :status-text="syncStatusText"
      @folder="!panel && run(async()=>{if($event==='unread'&&view==='unread')await refreshUnreadPage(undefined,true);else await load($event)})" @search="q = $event" @submit-search="!panel && run(submitFolderSearch)" @sort="!panel && run(async () => { selectedSort = $event; await load(view) })"
      @open="openRow" @close="!panel && closeReader()" @page="!panel && page($event)" @action="toolbarAction"
    >
      <template #header-actions>
        <Link v-if="canSwitch" class="exmail-button" href="/mail?view=mailboxes">切换邮箱</Link>
        <Link class="exmail-button" href="/mail/settings#mail-signatures">邮箱配置 / 签名</Link>
      </template>
      <template #folder-links>
        <Link v-if="canOpenSupportAllMail" class="exmail-tab support-folder-link" href="/exmail/support-triage?view=all">全部邮件</Link>
        <button v-if="canOpenSupportAllMail" type="button" class="exmail-tab support-folder-link" :aria-current="view === 'unread' ? 'page' : undefined" @click="run(() => load('unread'))">未读</button>
      </template>
      <template #alerts>
        <p v-if="view==='unread' && unreadSessionIds!==null" class="mail-notice" role="status">本次未读处理清单（{{ unreadSessionIds.length }} 封）已固定。已读状态照常更新；已删除或撤权的邮件不显示；退出未读后重新进入才显示新到邮件。</p>
        <div v-if="pendingSends.length && sendMode.vita" class="mail-notice" role="status">
          <strong>待核实或失败的发送操作（{{ pendingSends.length }}）</strong>
          <div v-for="op in pendingSends" :key="op.key" class="reader-extra">
            <span>{{ operationLabel(op) }}</span>
            <button type="button" class="exmail-button" :disabled="busy" @click="openRecovery(op)">查看原操作</button>
            <button type="button" class="exmail-button" :disabled="busy || !!checkingRecovery" @click="run(()=>reconcileOperation(op))">核对发送结果</button>
          </div>
          <small>这些状态不影响其他邮件的回复和转发。</small>
        </div>
        <p v-if="view === 'vita_sent'" class="mail-notice">仅显示当前 Vita 发送记录中 SMTP 已接受的邮件（不代表已送达）。最多读取最近 100 条发送记录。</p>
        <p v-if="!account.enabled" class="mail-notice">邮箱未启用，无法同步或发送。</p>
        <p v-else-if="statusIcons && !account.send" class="mail-notice">Vita 发件通道暂不可用，仍可阅读和处理邮件。恢复后请刷新工作台。</p>
        <template v-for="key in ['inbox','sent']" :key="key">
          <p v-if="syncRequestState[key]==='uncertain'" class="mail-notice" role="status">{{ folders[key] }}：请求回执未确认，后台继续核实，无需重复点击同步。</p>
          <p v-else-if="syncRequestState[key]==='status_unavailable'" class="mail-notice" role="status">{{ folders[key] }}：暂未取得同步状态，保留最近成功记录。</p>
          <p v-else-if="syncRequestState[key]==='rejected'" class="mail-notice" role="status">{{ folders[key] }}：同步请求未被接受，请核对邮箱启用状态。</p>
          <p v-else-if="syncRequestState[key]==='accepted' && ['queued','running'].includes(sync[key]?.state || '')" class="mail-notice" role="status">{{ folders[key] }}：同步已受理。</p>
          <p v-if="sync[key]?.state === 'failed'" class="mail-notice" role="status">{{ key === 'sent' ? sentHistoryLabel : folders[key] }}：{{ syncError(sync[key]?.error) }}<span v-if="sync[key]?.retry_at">；将于 {{ new Date(sync[key].retry_at!*1000).toLocaleString('zh-CN',{timeZone:'Asia/Shanghai'}) }} 自动重试</span></p>
          <details v-if="sync[key]?.recent_reconcile" class="mail-notice">
            <summary>{{ folders[key] }} · 最近48小时核对 {{ sync[key].recent_reconcile!.imported }}/{{ sync[key].recent_reconcile!.provider_count }} 封</summary>
            <p>待处理 {{ sync[key].recent_reconcile!.pending }} 封；待补 {{ sync[key].recent_reconcile!.missing }} 封。最近核对：{{ new Date(sync[key].recent_reconcile!.checked_at*1000).toLocaleString('zh-CN',{timeZone:'Asia/Shanghai'}) }}</p>
            <p v-if="sync[key].recent_reconcile!.latest_arrival">腾讯最近接收：{{ new Date(sync[key].recent_reconcile!.latest_arrival!*1000).toLocaleString('zh-CN',{timeZone:'Asia/Shanghai'}) }}</p>
            <p v-if="sync[key].latest_indexed_at">已归档最近日期：{{new Date(sync[key].latest_indexed_at!*1000).toLocaleString('zh-CN',{timeZone:'Asia/Shanghai'})}}</p>
            <p v-if="sync[key].unknown_time_count">另有 {{sync[key].unknown_time_count}} 封邮件日期待核实。</p>
          </details>
          <details v-if="(sync[key]?.pending_count ?? 0) > 0" class="mail-notice">
            <summary>{{ key === 'sent' ? sentHistoryLabel : folders[key] }} · 待处理 {{ sync[key]?.pending_count }} 封（未导入）</summary>
            <p>原邮件保留在腾讯邮箱，正常邮件继续同步。只显示最近 20 条。</p>
            <p v-for="item in sync[key]?.pending" :key="item.uid">UID {{ item.uid }} · {{ syncError(item.reason) }}</p>
          </details>
        </template>
      </template>
      <template #list-tools>
        <div v-if="canStatusFilter" class="mail-status-filters" role="group" aria-label="邮件状态筛选">
          <button v-for="f in statusFilters" :key="f.id" type="button" class="exmail-button" :aria-pressed="statusFilter===f.id" :disabled="busy" @click="run(async()=>{if(f.id==='unread'){statusFilter='';await load('unread')}else{statusFilter=f.id;await load(view,[],true)}})">{{f.label}}</button>
        </div>
        <label v-if="folders[view] && !isOutboxView(view) && !(sendMode.vita && view === 'sent')" class="tag-filter">
          <select aria-label="邮件搜索范围" v-model="searchAll" :disabled="busy">
            <option :value="true">全邮箱搜索</option><option :value="false">当前文件夹搜索</option>
          </select>
        </label>
        <label v-if="!isOutboxView(view)" class="tag-filter">每页
          <select aria-label="每页邮件数" :value="pageSize" :disabled="busy" @change="run(async () => { pageSize = Number(($event.target as HTMLSelectElement).value); await load(view) })">
            <option v-for="size in [20,50,100,200]" :key="size" :value="size">{{ size }}</option>
          </select>
        </label>
        <label v-if="!account.support_readonly" class="tag-filter">标签
          <select :value="view" :disabled="busy" @change="run(() => load(($event.target as HTMLSelectElement).value))">
            <option :value="view">{{ folders[view] || tags.find(t=>t.id===view)?.name || '全部标签' }}</option>
            <option v-if="view !== 'all'" value="all">全部标签</option>
            <option v-for="t in tags.filter(t=>t.id!==view)" :key="t.id" :value="t.id">{{ t.name }} · {{ t.count }}</option>
          </select>
        </label>
        <button v-if="!account.support_readonly" class="exmail-button" type="button" :disabled="!account.manage || busy" @click="open('管理标签')">管理标签</button>
        <button class="exmail-button" type="button" :disabled="busy" @click="run(async()=>{if(view==='unread')await refreshUnreadPage(undefined,true);else await load(view)})">刷新</button>
      </template>
      <template #reader-context-tabs>
        <div v-if="customerCommunicationEnabled&&customerAnchor" class="mail-status-filters" role="group" aria-label="邮件阅读模式">
          <button type="button" class="exmail-button" :aria-pressed="!showCustomer" :disabled="busy||!!panel" @click="showConversation">{{activeRow?'邮件会话（回复链）':'原邮件'}}</button>
          <button type="button" class="exmail-button" :aria-pressed="showCustomer" :disabled="busy||!!panel" @click="openCustomer">客户沟通（按邮箱）</button>
        </div>
      </template>
      <template #reader-conversation>
        <section v-if="showCustomer" aria-label="客户沟通记录">
          <p>同一完整客户邮箱的来信和已发送邮件；不同订单可同时存在，不等同于同一回复链。仅限已同步及可核实的发件记录。</p>
          <p v-if="customerLoading" role="status">正在读取客户沟通记录…</p>
          <p v-if="customerError" role="alert">{{customerError}} <button class="exmail-button" @click="loadCustomer(customerAddress||undefined)">重试</button></p>
          <div v-if="customerChoices.length>1" class="mail-status-filters" role="group" aria-label="选择明确客户邮箱">
             <span>选择客户：</span><button v-for="address in customerChoices" :key="address" type="button" class="exmail-button" :aria-pressed="customerAddress===address" :disabled="customerLoading" @click="chooseCustomer(address)">{{address}}</button>
          </div>
          <p v-if="!customerLoading&&!customerError&&!customerChoices.length">原邮件没有可核实的外部联系人邮箱。</p>
          <template v-if="customerAddress">
            <strong>{{customerAddress}}</strong>
            <label v-if="customerOrders.length" class="tag-filter">已关联订单
               <select aria-label="客户沟通订单筛选" :disabled="customerLoading" :value="customerOrder??''" @change="setCustomerOrder(($event.target as HTMLSelectElement).value)">
                 <option value="">全部订单</option><option v-for="order in customerOrders" :key="order.id" :value="order.id">{{order.number}}</option>
               </select>
            </label>
            <small v-if="customerSenderRecent">独立发件通道仅展示最近可核实的已发送回执；不补同步历史。</small>
            <MailConversation v-if="customerCards.length" :anchor="customerAnchor?.id+':'+customerAddress+':'+(customerOrder??'')" :entries="customerCards" :bodies="conversationBodies"
                 :busy-ids="conversationBusyIds" :errors="conversationErrors" :base="base" :can-reply="sendMode.write&&!busy&&!panel" :can-forward="sendMode.forward&&!busy&&!panel" :can-reply-all="!sendMode.vita&&sendMode.write&&!busy&&!panel" :reply-all-excluded="[sendMode.address.toLowerCase(),account.address.toLowerCase()]" :complete="customerComplete"
                 heading="客户往来" aria-label="客户往来邮件" :has-more="customerNext!==null" :loading="customerLoading"
                 @expand="expandConversation" @reply="id=>run(()=>replyConversation(id))" @forward="id=>run(()=>replyConversation(id,'转发'))" @reply-all="id=>run(()=>replyConversation(id,'回复全部'))" @more="loadCustomer(customerAddress,true)" />
            <p v-else-if="!customerLoading">当前已同步范围没有匹配邮件，或暂未完整核实。</p>
            <button type="button" class="exmail-button" :disabled="customerLoading||!!panel" @click="loadCustomer(customerAddress)">刷新客户沟通</button>
          </template>
        </section>
        <template v-else>
        <MailConversation v-if="activeRow" :anchor="activeRow.id" :entries="conversationCards" :bodies="conversationBodies"
          :busy-ids="conversationBusyIds" :errors="conversationErrors" :base="base" :can-reply="sendMode.write&&!busy&&!panel" :can-forward="sendMode.forward&&!busy&&!panel" :can-reply-all="!sendMode.vita&&sendMode.write&&!busy&&!panel" :reply-all-excluded="[sendMode.address.toLowerCase(),account.address.toLowerCase()]"
          :complete="conversationComplete" :has-more="conversationNext!==null" :loading="conversationLoading"
          @expand="expandConversation" @reply="id=>run(()=>replyConversation(id))" @forward="id=>run(()=>replyConversation(id,'转发'))" @reply-all="id=>run(()=>replyConversation(id,'回复全部'))" @more="activeRow&&loadConversation(activeRow.id,true)" />
        <button type="button" class="exmail-button" :disabled="busy||conversationLoading||!!panel" @click="run(refreshConversation)">刷新会话</button>
        </template>
      </template>
      <template #reader-extra>
        <div v-if="selected && !loadingMessage" class="reader-extra">
          <button v-if="conversationEnabled&&!conversationMode&&!conversationError&&!conversationLoading" type="button" class="exmail-button" :disabled="busy||!!panel" @click="run(refreshConversation)">刷新会话</button>
          <p v-if="conversationError" role="status">{{ conversationError }} <button class="exmail-button" type="button" @click="loadConversation(selected.id)">重新读取会话</button></p>
          <p v-else-if="conversationLoading&&!conversationMode" role="status">正在读取邮件会话…</p>
          <p v-else-if="conversationEnabled&&conversationCards.length&&!conversationComplete&&!conversationMode">仅当前已同步的可核实邮件，可能还有历史邮件未同步。</p>
          <section v-if="relatedCards.length" aria-label="其他相关邮件">
            <p v-if="relatedCards.filter(r=>r.relation?.length).length">已关联订单或工单的其他邮件（{{ relatedCards.filter(r=>r.relation?.length).length }} 封，不属于本会话）</p>
            <p v-if="relatedCards.filter(r=>r.origin==='search').length">当前搜索的其他邮件（{{ relatedCards.filter(r=>r.origin==='search').length }} 封，未确认为同一会话）</p>
            <MailConversation :anchor="selected.id+':related'" :entries="relatedCards" :bodies="conversationBodies"
              :busy-ids="conversationBusyIds" :errors="conversationErrors" :base="base" :can-reply="sendMode.write&&!busy&&!panel" :can-forward="sendMode.forward&&!busy&&!panel" :can-reply-all="!sendMode.vita&&sendMode.write&&!busy&&!panel" :reply-all-excluded="[sendMode.address.toLowerCase(),account.address.toLowerCase()]"
              heading="相关邮件（单独辅助区）" aria-label="相关邮件卡片" :default-expand="false" :complete="true" :has-more="false" :loading="false"
              @expand="expandConversation" @reply="id=>run(()=>replyConversation(id))" @forward="id=>run(()=>replyConversation(id,'转发'))" @reply-all="id=>run(()=>replyConversation(id,'回复全部'))" />
          </section>
          <SupportTicketSuggestion v-if="canSuggestTickets && panel !== '关联工单' && !ticketAssociation?.tickets.length && !ticketAssociation?.restricted && (activeRow?.folder || view) === 'inbox'" :message-id="selected.id" :initial-snapshot="ticketAssociation" @association="updateTicketAssociation"/>
          <small v-if="orderNotice" role="status">{{ orderNotice }}</small>
          <details v-if="canShareWithGreta && (activeRow?.folder || view) === 'inbox' && selected.message_id" :key="'greta-'+selected.id" class="more-actions">
            <summary>共享给 Greta</summary><div>
              <button :disabled="gretaShareBusy" @click="shareWithGreta(selected.message_id, true)">仅共享正文</button>
              <button :disabled="gretaShareBusy" @click="shareWithGreta(selected.message_id, true, true)">共享正文及附件</button>
              <button :disabled="gretaShareBusy" @click="shareWithGreta(selected.message_id, false)">撤销共享</button>
            </div>
          </details>
          <small v-if="gretaShareStatus" role="status">{{ gretaShareStatus }}</small>
          <span v-for="o in orders" :key="o.id" class="order-chip">
            <a :href="o.url">{{ o.number }}</a> {{ o.status }}
            <button type="button" aria-label="解除关联" :disabled="busy" @click="run(() => change('remove', [o.id]))">×</button>
          </span>
        </div>
      </template>
      <template #reader-bottom>
        <div v-if="selected && !loadingMessage && !panel" class="gmail-bottom-actions">
          <button v-if="methods.reply" type="button" class="exmail-button" @click="toolbarAction({kind:'reply',messageId:selected.id})">↩ 回复</button>
          <button v-if="methods.reply&&replyAllAddresses(selected).length" type="button" class="exmail-button" @click="openReplyAll">↩ 回复全部</button>
          <button v-if="methods.forward" type="button" class="exmail-button" @click="toolbarAction({kind:'forward',messageId:selected.id})">➦ 转发</button>
        </div>

      </template>
      <template #panels>
            <div
                v-if="panel"
                class="dialog open" :class="{'ticket-dialog-shell':panel==='关联工单','gmail-compose-inline':inlineCompose&&!composeExpanded,'gmail-compose-expanded':inlineCompose&&composeExpanded}"
                role="dialog"
                :aria-modal="!inlineCompose || composeExpanded"
                 :aria-label="panel === '关联工单' ? ticketActionLabel : panel==='关联订单'?orderActionLabel:panel"
                @keydown.esc="inlineCompose ? (composeExpanded=false) : closeComposePanel()"
            >
                <section class="modal" :class="{'ticket-modal':panel==='关联工单'}">
                    <header class="modalheader">
                        <div><h2>{{ panel === '关联工单' ? ticketActionLabel : panel==='关联订单'?orderActionLabel:panel }}</h2><small v-if="panel === '关联工单'">针对订单的售后问题，由人工发起或关联</small></div>
                        <div class="gmail-compose-controls">
                          <button v-if="inlineCompose" type="button" :disabled="busy||imageReading" :aria-label="composeMinimized?'展开草稿':'收起草稿'" @click="composeMinimized=!composeMinimized">{{composeMinimized?'＋':'−'}}</button>
                          <button v-if="inlineCompose" type="button" :disabled="busy||imageReading" :aria-label="composeExpanded?'还原回复窗口':'放大回复窗口'" @click="composeExpanded=!composeExpanded;composeMinimized=false">{{composeExpanded?'↙':'⤢'}}</button>
                          <button :disabled="busy || ticketBusy" @click="closeComposePanel">关闭</button>
                        </div>
                    </header>
                    <div v-show="!inlineCompose||!composeMinimized" class="modalbody" :inert="busy">
                        <p role="alert">{{ error }}</p>
                        <p v-if="panel === '关联订单' && notice" role="status">{{ notice }}</p>
                        <template v-if="panel==='发送结果' && activeRecovery">
                            <div class="send-confirm">
                              <h3>{{ operationLabel(activeRecovery) }}</h3>
                              <p>原编号：{{ activeRecovery.key }}</p>
                              <p v-if="activeRecovery.job">发送记录：{{ activeRecovery.job }}</p>
                              <p v-if="activeRecovery.state==='not_claimed'">ERP 尚无该操作登记。原编号重试由服务器唯一登记保护；不会重新提交已经登记的请求。</p>
                              <p v-else-if="activeRecovery.state==='failed'">发送已明确失败，可重新编辑草稿。没有成功回执。</p>
                              <p v-else>尚无可信的终态回执。可以继续核对，不可盲目重复发送相同操作。</p>
                              <p v-if="activeRecovery.state==='failed'||activeRecovery.state==='uncertain'">{{ sendFailureText(activeRecovery.failureReason,activeRecovery.smtpCode,activeRecovery.state) }}</p>
                              <div v-if="activeRecovery.payload" class="reply-send-preview">
                                  <strong>保留的原草稿 / {{ activeRecovery.payload.message.subject }}</strong>
                                  <MailHtmlBody :html="activeRecovery.payload.message.body_html" :plain="activeRecovery.payload.message.body" outgoing />
                              </div>
                              <p v-else>刷新后仅保留原操作编号，不在浏览器存储邮件正文。</p>
                              <div class="modalfooter">
                                <button type="button" :disabled="busy || !!checkingRecovery" @click="run(()=>reconcileOperation(activeRecovery!))">核对发送结果</button>
                                <button type="button" v-if="activeRecovery.state==='not_claimed' && activeRecovery.payload" :disabled="busy || !!checkingRecovery" @click="run(()=>retryOriginal(activeRecovery!))">原编号重试</button>
                                <button type="button" v-if="activeRecovery.state==='not_claimed' && !activeRecovery.payload" :disabled="busy || !!checkingRecovery" @click="run(()=>reconcileOperation(activeRecovery!,undefined,true))">取消未登记请求，重新编辑</button>
                                <button type="button" v-if="activeRecovery.source!==null && selected?.id!==activeRecovery.source" :disabled="busy" @click="run(()=>openRecoverySource(activeRecovery!))">打开原邮件</button>
                                <button type="button" v-if="activeRecovery.state==='failed'" :disabled="busy || (activeRecovery.source!==null && selected?.id!==activeRecovery.source)" @click="restoreFailed(activeRecovery)">恢复编辑失败草稿</button>
                              </div>
                              <p v-if="activeRecovery.state==='failed' && activeRecovery.source!==null && selected?.id!==activeRecovery.source">请先打开对应原邮件，再恢复编辑。</p>
                            </div>
                        </template>
                        <template v-else-if="['标注', '管理标签'].includes(panel)">
                            <div v-for="t in tags" :key="t.id" class="actions">
                                <label :style="{ color: colors[t.color] }"
                                    ><input
                                        v-if="panel === '标注'"
                                        v-model="chosen"
                                        type="checkbox"
                                        :value="t.id"
                                    />{{ t.name }} · {{ t.count }}</label
                                >
                                <template v-if="panel === '管理标签'"
                                    ><button
                                        @click="editTag(t)"
                                    >
                                        编辑</button
                                    ><button @click="run(() => remove(t))">移除</button></template
                                >
                            </div>
                            <form class="actions" @submit.prevent="run(saveTag)">
                                <input v-model.trim="name" required maxlength="24" placeholder="标签名称" /><select
                                    v-model="color"
                                    aria-label="颜色"
                                    :style="{ color: colors[color] }"
                                >
                                    <option v-for="(hex, c) in colors" :key="c" :value="c" :style="{ color: hex }">
                                        ● {{ c }}
                                    </option></select
                                ><button>{{ edit ? '更新' : '新建' }}</button>
                            </form>
                            <div class="modalfooter">
                                <button @click="panel = ''">取消</button
                                ><button v-if="panel === '标注'" class="primary" @click="run(assign)">保存</button>
                            </div></template
                        >
                        <MailTicketManualFlow v-else-if="panel === '关联工单' && selected && methods.ticket" :key="ticketModalKey" :message-id="selected.id" :subject="selected.subject || ''" :sender="selected.from" :date="selected.date_header" :initial-snapshot="ticketAssociation" @association="updateTicketAssociation" @view="viewTicket" @busy="ticketBusy = $event" @close="panel = ''" />
                        <template v-else-if="panel === '关联订单'">
                            <div v-if="orders.length" aria-label="已关联订单">
                                <strong>已关联订单</strong>
                                <div v-for="o in orders" :key="'linked-' + o.id" class="field">
                                    <span>{{ o.number }}</span>
                                    <div class="actions">
                                        <button v-if="linkedOrderPath(o)" type="button" @click="viewOrder(o)">看订单</button>
                                        <button type="button" :disabled="busy" @click="cancelOrder(o)">取消关联</button>
                                    </div>
                                </div>
                            </div>
                            <section aria-label="推荐订单" class="gmail-recommendations">
                              <strong>推荐订单</strong><small>按邮件中的订单号及发件人邮箱精确匹配，仅供选择。</small>
                              <p v-if="recommendationLoading" role="status">读取候选…</p>
                              <p v-else-if="recommendationError" role="status">{{recommendationError}}</p>
                              <label v-for="o in recommended" :key="'recommended-'+o.id" class="field">
                                <input type="checkbox" v-model="picked" :value="o.id" />{{o.number}} · {{o.customer}} · {{o.status}} · {{o.date}}
                                <small>✓ 订单号精确匹配 · 邮箱匹配</small>
                              </label>
                              <small v-if="!recommendationLoading&&!recommendationError&&!recommended.length">没有同时满足订单号和邮箱的授权候选。可手动查找。</small>
                            </section>
                            <details open class="gmail-manual-search">
                            <summary>手动搜索</summary>
                            <form
                                class="search"
                                @submit.prevent="
                                    run(async () => {
                                        const data = await link('search', { query: term })
                                        if (!Array.isArray(data.orders)) throw Error('订单搜索结果未能确认，请重试')
                                        results = data.orders
                                        picked = picked.filter(id=>recommended.some(o=>o.id===id))
                                    })
                                "
                            >
                                <input v-model.trim="term" type="search" required maxlength="100" aria-label="搜索关联订单" placeholder="邮箱、订单号（支持部分）、物流单号、客户名称" /><button :disabled="busy || !term.trim()">
                                    搜索
                                </button>
                            </form>
                            <label v-for="o in results.filter(o=>!recommended.some(r=>r.id===o.id)&&!orders.some(r=>r.id===o.id))" :key="o.id" class="field"
                                ><input type="checkbox" v-model="picked" :value="o.id" />{{ o.number }} ·
                                {{ o.customer }} · {{ o.status }} · {{ o.date }}</label
                            ><small v-if="!results.length">暂无候选，可输入邮箱、部分订单号或物流单号查找。</small>
                            </details>
                            <div class="modalfooter">
                                <button :disabled="!picked.length" @click="run(() => change('add', picked))">
                                    保存关联 ({{ picked.length }})
                                </button><button type="button" :disabled="!picked.length" @click="picked=[]">清除</button>
                            </div></template
                        >
                        <div v-else-if="confirmation" class="send-confirm">
                            <h3>确认发送</h3>
                            <dl><dt>发件人</dt><dd>{{ sendMode.address }}</dd><dt>收件人</dt><dd>{{ draft.to }}</dd>
                                <template v-if="draft.cc"><dt>抄送</dt><dd>{{ draft.cc }}</dd></template>
                                <template v-if="draft.bcc"><dt>密送</dt><dd>{{ draft.bcc }}</dd></template>
                                <dt>主题</dt><dd>{{ draft.subject }}</dd><dt>附件</dt><dd>{{ files.length + include.length }} 个</dd></dl>
                            <div v-if="outgoing" class="reply-send-preview">
                                <strong>本次实际发送正文（HTML，附纯文本兼容版）</strong>
                                <MailHtmlBody :html="inlinePreviewHtml(outgoing.html,files)" :plain="outgoing.plain" outgoing />
                            </div>
                            <p>提交结果不确定时，请先查发送记录，不要重复提交。</p>
                            <div class="modalfooter"><button type="button" @click="confirmation = false">返回编辑</button>
                                <button class="primary" type="button" :disabled="uncertain || busy || !account.send" @click="run(send)">确认发送</button></div>
                        </div>
                        <form v-else @submit.prevent="confirmCompose">
                            <button v-if="inlineCompose&&!composeRecipientsOpen" type="button" class="gmail-recipient-line" @click="composeRecipientsOpen=true">↩ {{draft.to || '编辑收件人'}}{{draft.cc ? ' · 抄送 ' + draft.cc : ''}} ▾</button>
                            <button v-if="inlineCompose&&composeRecipientsOpen" type="button" class="gmail-recipient-line" @click="composeRecipientsOpen=false">收起收件人详情 ⌃</button>
                            <div v-show="!inlineCompose||composeRecipientsOpen||!draft.to.trim()">
                            <small>发件人 {{ sendMode.address }}</small>
                            <label class="field"
                                >收件人<input
                                    v-model="draft.to"
                                    :readonly="sendMode.vita && panel==='回复'"
                                    required
                                    placeholder="多个地址以逗号分隔" /></label
                            >
                            <MailFrequentContacts v-if="panel !== '回复'" v-model="draft.to" :disabled="busy || uncertain" />
                            <details v-if="!sendMode.vita" :key="draft.key" class="compose-copy-fields">
                                <summary>抄送 / 密送<span v-if="draft.cc.trim() || draft.bcc.trim()" class="compose-copy-indicator">（{{ draft.cc.trim() && draft.bcc.trim() ? '均已填写' : draft.cc.trim() ? '抄送已填写' : '密送已填写' }}）</span></summary>
                                <label class="field">抄送<input v-model="draft.cc" /></label>
                                <label class="field">密送<input v-model="draft.bcc" /></label>
                            </details>
                            <label class="field"
                                >主题<input v-model="draft.subject" required maxlength="250" /></label
                            >
                            </div><MailComposeEditor :key="draft.key" v-model="draft.body" v-model:rich="draft.rich" v-model:files="files" :allow-attachments="!account.send_address" :allow-inline-images="inlineImagesEnabled && !account.send_address" :forwarded-count="include.length" :disabled="uncertain" @update:reading="imageReading=$event" />
                            <DraftMailSignature :key="draft.key" :signature="signature" :loading="signatureLoading" :error="signatureError" @remove="omitSignature" />
                            <MailReplyQuote v-if="quote || quoteHtml" :html="quoteHtml" :plain="quote"
                                :attribution="quoteAttribution" @remove="clearQuote" />
                            <template v-if="panel === '转发' && !account.send_address"
                                ><label v-for="a in selected?.attachments" :key="a.part"
                                    ><input v-model="include" type="checkbox" :value="a.part" />附带
                                    {{ a.name }}</label
                                ></template
                            >
                            <div class="modalfooter">
                                <button type="button" @click="panel = ''">取消</button
                                ><button class="primary" :disabled="uncertain || busy || imageReading">下一步：确认发送</button>
                            </div>
                        </form>
                    </div>
                </section>
            </div>
      </template>
    </ExmailWorkspace>
  </AuthenticatedLayout>
</template>
<style scoped>
.support-folder-link{display:inline-flex;align-items:center;text-decoration:none;white-space:nowrap}
.exmail-button{border:1px solid #e1e9e4;border-radius:7px;background:white;color:#182723;padding:4px 8px;font-size:12px;text-decoration:none;white-space:nowrap}
.exmail-button:disabled,.dialog button:disabled{opacity:.55;color:#59615c;cursor:not-allowed}
.tag-filter{font-size:11px;color:#52645d;display:inline-flex;align-items:center;gap:4px}.tag-filter select{border:1px solid #e1e9e4;border-radius:6px;background:white;max-width:120px;font:inherit;padding:3px 5px}
.mail-notice{padding:7px 10px;margin:4px 0;background:#fff4de;border:1px solid #efddbb;border-radius:8px;color:#885610;font-size:12px}
.mail-status-filters{display:flex;gap:4px;flex-wrap:wrap;align-items:center}.mail-status-filters button[aria-pressed=true]{background:#e3f0e9;color:#17633f;border-color:#7bb69a}.reader-extra,.actions{display:flex;gap:6px;align-items:center;flex-wrap:wrap}.reader-extra{margin-top:5px;font-size:12px}.order-chip{display:inline-flex;align-items:center;gap:4px;background:#e7f4ed;color:#164438;border-radius:8px;padding:2px 6px}.order-chip a{color:inherit;text-decoration:underline}
.more-actions{font-size:12px}.more-actions button{background:white;border:1px solid #e1e9e4;padding:3px 6px;border-radius:5px;margin:2px}
.dialog{position:fixed;inset:0;z-index:10020;display:grid;place-items:center;background:#142b2675;padding:12px}
.modal{width:min(565px,100%);max-height:92dvh;overflow:auto;background:white;border:1px solid #e1e9e4;border-radius:16px;color:#182723;box-shadow:0 20px 55px #10291d48}
.modalheader,.modalfooter{display:flex;justify-content:space-between;align-items:center;gap:8px;padding:11px 15px}.modalheader{border-bottom:1px solid #e1e9e4}.modalheader h2{font-size:19px;margin:0}
.ticket-modal{width:min(650px,100%);max-height:calc(100dvh - 24px);border-radius:12px;display:flex;flex-direction:column;overflow:hidden}.ticket-modal>.modalheader{padding:16px 18px;flex-shrink:0}.ticket-modal>.modalheader small{display:block;color:#718079;font-size:12px;margin-top:4px}.ticket-modal>.modalbody{overflow-y:auto;min-height:0;padding:13px 18px}@media(max-width:600px){.dialog.ticket-dialog-shell{padding:0;place-items:end center}.ticket-modal{width:100%;max-height:95dvh;border-radius:12px 12px 0 0}.ticket-modal>.modalheader,.ticket-modal>.modalbody{padding-left:12px;padding-right:12px}}
.modalbody{padding:12px 15px}.modalbody p[role=alert]:empty{display:none}.modalbody p[role=alert]{color:#903422}.modalbody label.field{display:grid;gap:3px;margin:7px 0;font-size:13px}
.modalbody input:not([type=checkbox]),.modalbody textarea,.modalbody select{border:1px solid #e1e9e4;border-radius:7px;padding:6px 8px;width:100%;min-width:0;background:#fff;color:#182723}.modalbody textarea{min-height:112px}
.modalbody .actions input:not([type=checkbox]),.modalbody .actions select{width:auto}.modalbody form.search{display:flex;gap:6px;margin-bottom:8px}.modalbody button,.modalheader button{border:1px solid #e1e9e4;border-radius:7px;background:white;padding:5px 9px;white-space:nowrap}.modalbody button.primary{color:white;background:#116354}.modalfooter{padding:8px 0 0;justify-content:flex-end}
.compose-copy-fields{margin:6px 0;color:#435e55;font-size:12px}.compose-copy-fields summary{cursor:pointer;width:fit-content;padding:3px 0}.compose-copy-indicator{color:#17633f;font-weight:600}
.reply-send-preview{margin:10px 0;color:#52645d}.reply-send-preview>pre{max-height:180px;overflow:auto;white-space:pre-wrap;overflow-wrap:anywhere;font:inherit;padding:6px;border-left:2px solid #e1e9e4}
.send-confirm dl{display:grid;grid-template-columns:48px minmax(0,1fr);gap:3px 8px}.send-confirm dd{overflow-wrap:anywhere}.send-confirm h3{margin-top:0}
.gmail-recommendations{display:grid;gap:5px;padding:8px 0;border-bottom:1px solid #e1e9e4}.gmail-recommendations small{color:#52645d}.gmail-manual-search{margin:10px 0}.gmail-manual-search summary{cursor:pointer;margin-bottom:8px}.gmail-bottom-actions,.gmail-compose-controls{display:flex;gap:6px;align-items:center}
.gmail-bottom-actions{margin:12px 0}.gmail-compose-inline.dialog{position:static;inset:auto;z-index:auto;padding:0;display:block;background:none;margin:12px 0}.gmail-compose-inline .modal{width:100%;max-height:none;overflow:visible;border-radius:9px;box-shadow:0 1px 6px #10291d20}.gmail-compose-inline .modalheader{padding:7px 10px}.gmail-compose-inline .modalheader h2{font-size:13px}.gmail-compose-inline .modalbody{padding:6px 10px}.gmail-compose-inline .modalbody button.gmail-recipient-line{display:block;width:100%;border:none;text-align:left;text-overflow:ellipsis;overflow:hidden;color:#465b54;padding:4px 0}.gmail-compose-expanded .modal{width:min(850px,100%)}.gmail-compose-inline :deep([contenteditable]){min-height:86px}
</style>
