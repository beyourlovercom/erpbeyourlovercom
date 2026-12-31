import { scopeStorageKey } from '~/lib/vita-scope'
import { useDebounceFn, useIntervalFn } from '@vueuse/core'
import { computed, nextTick, onScopeDispose, ref, shallowRef, watch } from 'vue'
import DOMPurify from 'dompurify'
import { bodyPreviewScope, InertBodyPreviewCache, type BodyPreview } from '~/lib/inert-body-preview-cache'
import { getErrorMessage } from '~/composables/useMailFormatters'
import { textToHtml } from '~/composables/compose-utils'
import { failedSyncPoll, requestFolderSync, successfulSyncPoll, summarizeSyncAttempts, type SyncReceipt, type SyncStatus } from '~/lib/sync-receipts'
import type {
  AccountSummary,
  AccountsResponse,
  EmailDetail,
  EmailDetailResponse,
  EmailListItem,
  EmailsResponse,
  FolderItem,
  FoldersResponse,
  NotificationRulesResponse,
  TicketHistoryResponse,
} from '~/types/mail'

type MailboxView = 'new' | 'all' | 'history' | 'starred' | 'sent' | 'archive'

export type UserLabelItem = {
  name: string
  color?: string
  count: number
  unreadCount: number
}

const MAILBOX_STATE_KEY = 'koi-mailbox-state'
const MAILBOX_CACHE_KEY = 'koi-mailbox-cache-v1'
const MAILBOX_CACHE_VERSION = 1
const MAILBOX_CACHE_MAX_AGE_MS = 7 * 24 * 60 * 60 * 1000
const MAILBOX_CACHE_MAX_EMAILS = 120

type MailboxStateSnapshot = {
  view: MailboxView
  accountId: string | null
  folder: string
}

type MailboxCacheSnapshot = {
  version: typeof MAILBOX_CACHE_VERSION
  savedAt: string
  ownerUserId: string | null
  state: MailboxStateSnapshot
  accounts: AccountSummary[]
  emails: EmailListItem[]
  folders: FolderItem[]
}

function normalizeMailboxView(value: unknown): MailboxView | null {
  return value === 'new' || value === 'all' || value === 'history' || value === 'starred' || value === 'sent' || value === 'archive'
    ? value
    : null
}

function readStoredMailboxState() {
  if (!import.meta.client) {
    return null
  }

  try {
    const parsed = JSON.parse(localStorage.getItem(scopeStorageKey(MAILBOX_STATE_KEY)) || '{}')
    return {
      view: normalizeMailboxView(parsed.view),
      accountId: typeof parsed.accountId === 'string' && parsed.accountId ? parsed.accountId : null,
      emailId: typeof parsed.emailId === 'string' && parsed.emailId ? parsed.emailId : null,
      folder: typeof parsed.folder === 'string' && parsed.folder ? parsed.folder : 'all',
    }
  } catch {
    return null
  }
}

// Shared mailboxes can be withdrawn while the browser is closed.
function canCacheMailbox() {
  // R2: never keep mail bodies, subjects or address snippets in browser persistence.
  return false
}

function readStoredMailboxCache(expectedState: MailboxStateSnapshot): MailboxCacheSnapshot | null {
  if (!import.meta.client) {
    return null
  }

  try {
    if (!canCacheMailbox()) {
      localStorage.removeItem(scopeStorageKey(MAILBOX_CACHE_KEY))
      return null
    }
    const parsed = JSON.parse(localStorage.getItem(scopeStorageKey(MAILBOX_CACHE_KEY)) || 'null') as Partial<MailboxCacheSnapshot> | null
    if (!parsed || parsed.version !== MAILBOX_CACHE_VERSION || !parsed.savedAt) {
      return null
    }

    const savedAt = new Date(parsed.savedAt)
    if (!Number.isFinite(savedAt.getTime()) || Date.now() - savedAt.getTime() > MAILBOX_CACHE_MAX_AGE_MS) {
      return null
    }

    // 缓存必须属于当前登录用户：会话过期后直接换账号登录（未点登出）时，
    // 不能把上一用户的邮件列表闪现出来。
    if ((parsed.ownerUserId ?? null) !== currentAuthUserId()) {
      return null
    }

    if (
      parsed.state?.view !== expectedState.view
      || (parsed.state.accountId ?? null) !== expectedState.accountId
      || (parsed.state.folder || 'all') !== expectedState.folder
      || !Array.isArray(parsed.accounts)
      || !Array.isArray(parsed.emails)
      || !Array.isArray(parsed.folders)
    ) {
      return null
    }

    return {
      version: MAILBOX_CACHE_VERSION,
      savedAt: parsed.savedAt,
      ownerUserId: parsed.ownerUserId ?? null,
      state: expectedState,
      accounts: parsed.accounts,
      emails: parsed.emails,
      folders: parsed.folders,
    }
  } catch {
    return null
  }
}

function writeStoredMailboxCache(snapshot: Omit<MailboxCacheSnapshot, 'version' | 'savedAt' | 'ownerUserId'>) {
  if (!import.meta.client) {
    return
  }

  try {
    if (!canCacheMailbox()) return
    localStorage.setItem(scopeStorageKey(MAILBOX_CACHE_KEY), JSON.stringify({
      version: MAILBOX_CACHE_VERSION,
      savedAt: new Date().toISOString(),
      ownerUserId: currentAuthUserId(),
      state: snapshot.state,
      accounts: snapshot.accounts,
      emails: snapshot.emails.slice(0, MAILBOX_CACHE_MAX_EMAILS),
      folders: snapshot.folders,
    } satisfies MailboxCacheSnapshot))
  } catch {
    // Browser storage may be disabled or full; the live API path remains authoritative.
  }
}

const activeBodyPreviewClearers=new Set<()=>void>()
export function clearMailboxClientCache() {
  for(const clear of activeBodyPreviewClearers)clear()
  if (!import.meta.client) return
  try {
    // 缓存里含主题/发件人/摘要，登出必须清除，否则共享浏览器上下一用户会看到上一用户的邮件。
    localStorage.removeItem(scopeStorageKey(MAILBOX_CACHE_KEY))
    localStorage.removeItem(scopeStorageKey(MAILBOX_STATE_KEY))
    sessionStorage.removeItem(scopeStorageKey('koi-reply-draft'))
    sessionStorage.removeItem(scopeStorageKey('koi-ai-draft'))
  } catch {
    // Storage may be unavailable; nothing to clear.
  }
}

function currentAuthUserId(): string | null {
  return useState<{ user?: { id?: string } | null } | null>('auth-me').value?.user?.id ?? null
}

export function useMailbox() {
  const route = useRoute()
  const router = useRouter()
  const storedState = readStoredMailboxState()
  const initialView = normalizeMailboxView(route.query.view) ?? storedState?.view ?? 'new'
  const initialAccountId = typeof route.query.accountId === 'string'
    ? route.query.accountId
    : storedState?.accountId ?? null
  const initialEmailId = typeof route.query.emailId === 'string'
    ? route.query.emailId
    : storedState?.emailId ?? null
  const initialFolder = typeof route.query.folder === 'string'
    ? route.query.folder
    : storedState?.folder ?? 'all'
  const initialMailboxState = {
    view: initialView,
    accountId: initialView === 'history' ? initialAccountId : null,
    folder: initialFolder,
  } satisfies MailboxStateSnapshot
  const bootCache = readStoredMailboxCache(initialMailboxState)

  const searchInput = ref('')
  const searchQuery = ref('')
  const advancedFilters = ref({
    accountId: 'all',
    from: '',
    to: '',
    subject: '',
    dateFrom: '',
    dateTo: '',
    hasAttachment: 'all',
  })
  const agentQueueFilters = ref({
    status: 'all' as 'all' | 'open' | 'in_progress' | 'waiting' | 'closed',
    assignee: '',
    assignedOnly: false,
    sort: 'date_desc' as 'date_desc' | 'sla_asc' | 'sla_desc',
  })
  const mailboxView = ref<MailboxView>(initialView)
  const selectedLabel = ref<string | null>(
    typeof route.query.label === 'string' && route.query.label.trim()
      ? route.query.label.trim()
      : null,
  )
  const groupBySender = ref(import.meta.client ? localStorage.getItem(scopeStorageKey('koi:group-by-sender')) === '1' : false)
  const selectedSenderAddress = ref<string | null>(null)
  watch(groupBySender, (enabled) => {
    if (!enabled) selectedSenderAddress.value = null
    if (import.meta.client) {
      try { localStorage.setItem(scopeStorageKey('koi:group-by-sender'), enabled ? '1' : '0') } catch {}
    }
  })
  const selectedAccountId = ref<string | null>(initialAccountId)
  const selectedEmailId = ref<string | null>(initialEmailId)
  // 从附件中心/联系人等外部入口跳转时，目标邮件可能不在当前列表页内。
  // 钉住这个 id，避免列表 watcher 把选中项改写成 list[0]。
  const pinnedEmailId = ref<string | null>(initialEmailId)
  const selectedBatchEmailIds = ref<Set<string>>(new Set())
  const selectedFolder = ref(initialFolder)
  const isSyncing = ref(false)
  const isLiveRefreshing = ref(false)
  const operationNotice = ref('')
  const knownNewEmailIds = ref<Set<string>>(new Set())
  const hasInitializedNewMailMonitor = ref(false)
  const remoteImagesEnabledEmailIds = ref<Set<string>>(new Set())
  const remoteImagesRefreshKey = ref(0)
  const notificationRules = ref<NotificationRulesResponse['rules']>([])
  const hasBootCache = ref(Boolean(bootCache))

  watch(() => route.query, (query) => {
    const oauth = typeof query.oauth === 'string' ? query.oauth : ''
    if (oauth !== 'success' && oauth !== 'error') {
      return
    }

    const provider = typeof query.provider === 'string' ? query.provider : 'OAuth'
    const message = typeof query.message === 'string' ? query.message : ''
    operationNotice.value = oauth === 'success'
      ? `${provider} 已连接${message ? `：${message}` : ''}`
      : `${provider} OAuth 失败${message ? `：${message}` : ''}`

    const { oauth: _oauth, provider: _provider, message: _message, ...restQuery } = query
    void router.replace({ query: restQuery })
  }, { immediate: true })

  const applySearch = useDebounceFn((value: string) => {
    searchQuery.value = value.trim()
  }, 220)

  watch(searchInput, (value) => applySearch(value))

  watch(() => route.query, (query) => {
    const nextView = normalizeMailboxView(query.view)
    if (nextView && nextView !== mailboxView.value) {
      mailboxView.value = nextView
    }
    if (typeof query.accountId === 'string' && query.accountId !== selectedAccountId.value) {
      selectedAccountId.value = query.accountId
    }
    if (typeof query.emailId === 'string' && query.emailId !== selectedEmailId.value) {
      // 深链进入时目标邮件可能不在当前邮箱列表里，同样需要钉住。
      pinnedEmailId.value = query.emailId
      selectedEmailId.value = query.emailId
    }
    if (typeof query.folder === 'string' && query.folder !== selectedFolder.value) {
      selectedFolder.value = query.folder
    }
  })

  watch([mailboxView, selectedAccountId, selectedEmailId, selectedFolder], () => {
    const state = {
      view: mailboxView.value,
      accountId: selectedAccountId.value,
      emailId: selectedEmailId.value,
      folder: selectedFolder.value,
    }

    if (import.meta.client) {
      localStorage.setItem(scopeStorageKey(MAILBOX_STATE_KEY), JSON.stringify(state))
    }

    const nextQuery = { ...route.query }
    nextQuery.view = mailboxView.value

    if (mailboxView.value === 'history' && selectedAccountId.value) {
      nextQuery.accountId = selectedAccountId.value
    } else {
      delete nextQuery.accountId
    }

    if (selectedEmailId.value) {
      nextQuery.emailId = selectedEmailId.value
    } else {
      delete nextQuery.emailId
    }

    if (selectedFolder.value !== 'all') {
      nextQuery.folder = selectedFolder.value
    } else {
      delete nextQuery.folder
    }
    if (selectedLabel.value) {
      nextQuery.label = selectedLabel.value
    } else {
      delete nextQuery.label
    }

    if (
      nextQuery.view !== route.query.view
      || nextQuery.accountId !== route.query.accountId
      || nextQuery.emailId !== route.query.emailId
      || nextQuery.folder !== route.query.folder
      || nextQuery.label !== route.query.label
    ) {
      const currentLayer = typeof window !== 'undefined' ? window.history.state?.koiLayer : undefined
      void router.replace({
        query: nextQuery,
        ...(currentLayer ? { state: { koiLayer: currentLayer } } : {}),
      })
    }
  })

  const folderAccountId = computed(() => mailboxView.value === 'history'
    ? selectedAccountId.value
    : advancedFilters.value.accountId !== 'all'
      ? advancedFilters.value.accountId
      : null)

  const accountsFetch = useFetch<AccountsResponse>('/api/accounts', {
    default: () => ({ accounts: bootCache?.accounts ?? [] }),
  })

  const labelsFetch = useFetch<{ labels: UserLabelItem[] }>('/api/labels', {
    default: () => ({ labels: [] }),
  })
  const userLabels = computed(() => labelsFetch.data.value?.labels ?? [])
  const refreshLabels = labelsFetch.refresh

  const EMAIL_PAGE_SIZE = 50
  const MAX_LOADED_EMAILS = 600
  const newUnreadToken=()=>Array.from(crypto.getRandomValues(new Uint8Array(16)),x=>x.toString(16).padStart(2,'0')).join('')
  const unreadSession=ref(newUnreadToken())
  function restartUnreadSession(){ unreadSession.value=newUnreadToken() }
  watch(mailboxView,(view,previous)=>{if(view==='new'&&previous!=='new')restartUnreadSession()},{flush:'sync'})
  const emailsBaseQuery = computed(() => ({
    view: mailboxView.value,
    unreadSession: mailboxView.value==='new'?unreadSession.value:undefined,
    accountId: mailboxView.value === 'history'
      ? selectedAccountId.value ?? undefined
      : advancedFilters.value.accountId !== 'all'
        ? advancedFilters.value.accountId
        : undefined,
    folder: mailboxView.value !== 'sent' && mailboxView.value !== 'archive' && selectedFolder.value !== 'all' ? selectedFolder.value : undefined,
    label: selectedLabel.value || undefined,
    q: searchQuery.value || undefined,
    from: advancedFilters.value.from || undefined,
    fromExact: (groupBySender.value && selectedSenderAddress.value) ? selectedSenderAddress.value : undefined,
    to: advancedFilters.value.to || undefined,
    subject: advancedFilters.value.subject || undefined,
    dateFrom: advancedFilters.value.dateFrom || undefined,
    dateTo: advancedFilters.value.dateTo || undefined,
    hasAttachment: advancedFilters.value.hasAttachment !== 'all' ? advancedFilters.value.hasAttachment : undefined,
    agentTicketStatus: agentQueueFilters.value.status !== 'all' ? agentQueueFilters.value.status : undefined,
    agentTicketAssignee: agentQueueFilters.value.assignee || undefined,
    assignedOnly: agentQueueFilters.value.assignedOnly ? 'true' : undefined,
    sort: agentQueueFilters.value.sort !== 'date_desc' ? agentQueueFilters.value.sort : undefined,
  }))

  const freshList=ref(false)
  const emailsFetch = useFetch<EmailsResponse>('/api/emails', {
    query: computed(() => ({
      ...emailsBaseQuery.value,
      refresh: freshList.value?'true':undefined,
      limit: EMAIL_PAGE_SIZE,
      offset: 0,
    })),
    watch: [mailboxView, unreadSession, selectedAccountId, selectedFolder, selectedLabel, searchQuery, advancedFilters, agentQueueFilters, groupBySender, selectedSenderAddress],
    default: () => ({ emails: bootCache?.emails ?? [], hasMore: false, nextOffset: bootCache?.emails?.length ?? 0 }),
  })

  const extraEmails = ref<EmailListItem[]>([])
  const hasMoreEmails = ref(false)
  const loadedEmailCapReached = ref(false)
  const nextEmailsOffset = ref(0)
  const isLoadingMoreEmails = ref(false)
  const isMarkingAllRead = ref(false)
  let skipNextEmailsDataReset = false
  let lastLoadedSignature = ''
  const emailsQuerySignature = computed(() => JSON.stringify(emailsBaseQuery.value))

  type SenderGroupItem = {
    fromAddress: string
    fromName: string | null
    totalCount: number
    unreadCount: number
    latestDate: string
    latestSubject: string
    latestSnippet: string | null
    latestEmailId: string
  }

  const senderGroupsFetch = useAsyncData<{ senders: SenderGroupItem[] }>(
    'mailbox-sender-groups',
    async () => {
      if (!groupBySender.value) {
        return { senders: [] }
      }
      return await $fetch<{ senders: SenderGroupItem[] }>('/api/emails/senders', {
        query: {
          view: mailboxView.value,
          accountId: mailboxView.value === 'history'
            ? selectedAccountId.value ?? undefined
            : advancedFilters.value.accountId !== 'all'
              ? advancedFilters.value.accountId
              : undefined,
          folder: mailboxView.value !== 'sent' && mailboxView.value !== 'archive' && selectedFolder.value !== 'all' ? selectedFolder.value : undefined,
          q: searchQuery.value || undefined,
          from: advancedFilters.value.from || undefined,
          to: advancedFilters.value.to || undefined,
          subject: advancedFilters.value.subject || undefined,
          dateFrom: advancedFilters.value.dateFrom || undefined,
          dateTo: advancedFilters.value.dateTo || undefined,
          hasAttachment: advancedFilters.value.hasAttachment !== 'all' ? advancedFilters.value.hasAttachment : undefined,
        },
      }).catch(() => ({ senders: [] }))
    },
    {
      watch: [groupBySender, mailboxView, selectedAccountId, selectedFolder, searchQuery, advancedFilters],
      default: () => ({ senders: [] }),
    },
  )
  const senderGroups = computed(() => senderGroupsFetch.data.value?.senders ?? [])
  const senderGroupsPending = senderGroupsFetch.pending

  // Separate bounded body-only cache. No cached detail or permission data enters the live API model.
  const bodyCache=new InertBodyPreviewCache()
  const bodyPreview=shallowRef<BodyPreview|null>(null)
  const verifiedSource=shallowRef<{id:string,actor:string,epoch:number}|null>(null)
  const pageVisible=ref(typeof document==='undefined'||document.visibilityState==='visible')
  let previewTimer:ReturnType<typeof setTimeout>|undefined
  let bodyScope=bodyPreviewScope(currentAuthUserId(),selectedEmailId.value)
  let cacheEpoch=0, detailRun=0
  let pendingDetailRequest:Promise<EmailDetailResponse>|null=null
  let detailRecovery:{id:string,actor:string,epoch:number}|null=null
  function clearActivePreview(){
    if(previewTimer)clearTimeout(previewTimer)
    bodyPreview.value=null
  }
  function clearBodyCache(){
    cacheEpoch++;detailRecovery=null;bodyCache.clear();clearActivePreview();verifiedSource.value=null
  }
  function showCachedBody(id:string){
    clearActivePreview()
    const scope=bodyPreviewScope(currentAuthUserId(),id)
    if(!pageVisible.value||!scope||scope!==bodyScope)return
    const cached=bodyCache.get(scope+':'+id)
    if(!cached)return
    bodyPreview.value=cached
    previewTimer=setTimeout(()=>{if(bodyPreview.value===cached)clearActivePreview()},Math.max(0,cached.expiresAt-Date.now()))
  }
  function inertMarkup(email:EmailDetail){
    const html=email.bodyHtml?.trim()||textToHtml(email.bodyText??'')
    if(!html||html.length>1024*1024)return ''
    // Static structural markup only: absolutely no attributes, URLs, media, style or links.
    return DOMPurify.sanitize(html,{
      ALLOWED_TAGS:['p','div','span','br','hr','table','thead','tbody','tfoot','tr','td','th','strong','b','em','i','u','s','blockquote','ul','ol','li','pre','code','h1','h2','h3','h4','h5','h6'],
      ALLOWED_ATTR:[],ALLOW_DATA_ATTR:false,ALLOW_ARIA_ATTR:false,
      FORBID_TAGS:['script','style','svg','math','iframe','form','object','embed','img','video','audio','link','meta','input','button'],
    })
  }
  const selectedEmailFetch = useAsyncData<EmailDetailResponse | null>(
    'selected-email',
    async () => {
      const id=selectedEmailId.value,actor=currentAuthUserId(),epoch=cacheEpoch,run=++detailRun
      verifiedSource.value=null
      if (!id) { clearActivePreview();return null }
      if(!pageVisible.value)return null
      showCachedBody(id)
      const work=$fetch<EmailDetailResponse>(`/api/emails/${id}`, {
        query: remoteImagesEnabledEmailIds.value.has(id) ? { loadImages:'true' } : undefined,
      })
      pendingDetailRequest=work
      const result=await work
      // The compatibility layer independently rejects stale request results.
      // Never let a stale response repopulate even the separate preview cache.
      if(run!==detailRun||id!==selectedEmailId.value||actor!==currentAuthUserId()||epoch!==cacheEpoch||!pageVisible.value)return null
      if(!actor||result.email?.id!==id||result.email.accountId!==id.split('~')[0])throw new Error('邮件原件校验失败')
      verifiedSource.value={id,actor,epoch}
      clearActivePreview()
      const scope=bodyPreviewScope(actor,id)
      if(scope&&scope===bodyScope){try{bodyCache.put(scope+':'+id,inertMarkup(result.email))}catch{/* no preview on sanitizer failure */}}
      return result
    },
    {
      watch: [selectedEmailId, remoteImagesRefreshKey],
      default: () => null,
    },
  )

  const ticketHistoryFetch = useAsyncData<TicketHistoryResponse>(
    'selected-email-ticket-history',
    async () => {
      if (!selectedEmailId.value) {
        return { history: [] }
      }

      // R2 uses ERP-linked ticket projection on the message, never native agent-ticket history.
      return { history: [] } as TicketHistoryResponse
    },
    {
      watch: [selectedEmailId],
      default: () => ({ history: [] }),
    },
  )

  const foldersFetch = useAsyncData<FoldersResponse>(
    'mailbox-folders',
    async () => {
      try {
        return await $fetch<FoldersResponse>('/api/folders', {
          query: folderAccountId.value ? { accountId: folderAccountId.value } : undefined,
        })
      } catch {
        return { folders: [] }
      }
    },
    {
      watch: [folderAccountId],
      default: () => ({ folders: bootCache?.folders ?? [] }),
    },
  )

  const [
    { data: accountsData, pending: accountsPending, error: accountsError, refresh: refreshAccounts },
    { data: emailsData, pending: emailsPending, refresh: refreshEmails },
    { data: selectedEmailData, pending: detailPending, error: detailError, refresh: refreshDetail },
    { data: ticketHistoryData, refresh: refreshTicketHistory },
    { data: foldersData, refresh: refreshFolders },
  ] = [accountsFetch, emailsFetch, selectedEmailFetch, ticketHistoryFetch, foldersFetch]

  if (import.meta.client) {
    $fetch<NotificationRulesResponse>('/api/notifications/rules')
      .then((response) => {
        notificationRules.value = response.rules
      })
      .catch(() => undefined)
  }

  // Counts come only from existing authorized unfiltered unread responses.
  // No persisted mailbox content and no false 0 before a count is verified.
  const unreadCounts = ref<Record<string, number>>({})
  function applyUnreadCounts(counts: Record<string, number> | undefined) {
    if (!counts) return
    const next = {...unreadCounts.value}
    for (const [id, count] of Object.entries(counts)) {
      if (/^[a-f0-9]{32}$/.test(id) && Number.isSafeInteger(count) && count >= 0) next[id] = count
    }
    unreadCounts.value = next
  }
  const unreadIncomplete = ref(false)
  const supportArchiveBusy = computed(() => accountsData.value?.bylSupportArchiveBusy === true && !accountsError.value)
  const partialSupportList = computed(() => emailsData.value?.bylPartialSupport === true)
  const partialSupportAccountId = computed(() => partialSupportList.value ? emailsData.value?.bylPartialSupportAccountId ?? null : null)
  watch(currentAuthUserId, () => { unreadCounts.value = {}; unreadIncomplete.value = false })
  const accounts = computed(() => accountsError.value ? [] : (accountsData.value?.accounts ?? []).map(account => ({
    ...account, unreadCount: account.bylUnreadAvailable === false ? null : unreadCounts.value[account.id] ?? null,
  })))

  const detailVerified=computed(()=>{
    const key=verifiedSource.value,id=selectedEmailId.value
    return !!(key&&id&&key.id===id&&key.actor===currentAuthUserId()&&key.epoch===cacheEpoch&&pageVisible.value&&!detailPending.value&&!detailError.value&&selectedEmailData.value?.email?.id===id&&id.split('~')[0]!==partialSupportAccountId.value&&accounts.value.some(a=>a.id===id.split('~')[0]&&a.access?.canRead===true))
  })
  const cachedBodyPreview=computed(()=>!detailVerified.value&&!detailError.value&&pageVisible.value?bodyPreview.value?.html??'':'')
  function invalidateBodyScope(clearDetail=true){
    clearBodyCache()
    if(clearDetail)selectedEmailData.value=null
  }
  watch(selectedEmailId,(id)=>{
    detailRun++
    const scope=bodyPreviewScope(currentAuthUserId(),id)
    verifiedSource.value=null
    clearActivePreview()
    if(scope!==bodyScope||!scope){clearBodyCache();bodyScope=scope}
    if(id&&scope&&accounts.value.some(a=>a.id===id.split('~')[0]&&a.access?.canRead===true))showCachedBody(id)
  },{flush:'sync'})
  watch(detailError,(error)=>{if(error)invalidateBodyScope()},{flush:'sync'})
  watch(currentAuthUserId,(actor,previous)=>{
    if(actor===previous)return
    invalidateBodyScope()
    bodyScope=bodyPreviewScope(actor,selectedEmailId.value)
    if(actor&&selectedEmailId.value&&pageVisible.value)void refreshDetail().catch(()=>undefined)
  },{flush:'sync'})
  function queueExactDetailRecovery(id:string|null,actor:string|null,epoch=cacheEpoch){
    if(!id||!actor||id!==selectedEmailId.value||actor!==currentAuthUserId()||epoch!==cacheEpoch)return
    detailRecovery={id,actor,epoch}
    void nextTick().then(recoverExactDetail)
  }
  function recoverExactDetail(){
    const intent=detailRecovery
    if(!intent)return
    const {id,actor,epoch}=intent
    if(id!==selectedEmailId.value||actor!==currentAuthUserId()||epoch!==cacheEpoch||!pageVisible.value||detailError.value){
      detailRecovery=null;return
    }
    // Wait for the existing authoritative directory/detail requests to settle.
    // Never reveal invalidated content or issue duplicate exact reads.
    if(accountsPending.value||detailPending.value||accountsError.value||id.split('~')[0]===partialSupportAccountId.value)return
    if(!accounts.value.some(a=>a.id===id.split('~')[0]&&a.access?.canRead===true)||detailVerified.value){
      detailRecovery=null;return
    }
    detailRecovery=null
    void refreshDetail().catch(()=>undefined)
  }
  watch(partialSupportAccountId,(unavailable,previous)=>{
    const id=selectedEmailId.value,actor=currentAuthUserId()
    if(!id||!actor)return
    if(unavailable&&id.split('~')[0]===unavailable){
      invalidateBodyScope()
      queueExactDetailRecovery(id,actor)
    }else if(previous&&id.split('~')[0]===previous&&!detailError.value){
      queueExactDetailRecovery(id,actor)
    }
  },{flush:'sync'})
  watch([accountsPending,detailPending,accountsError,detailVerified],()=>{
    if(detailRecovery)void nextTick().then(recoverExactDetail)
  },{flush:'post'})
  watch(selectedAccountId,(id,previous)=>{
    if(!previous||id===previous)return
    // The exact original may remain selected in a global-list view.
    const original=selectedEmailId.value,actor=currentAuthUserId()
    invalidateBodyScope()
    bodyScope=bodyPreviewScope(actor,original)
    queueExactDetailRecovery(original,actor)
  },{flush:'sync'})
  watch([accounts,accountsPending,accountsError],([list,pending,error])=>{
    const id=selectedEmailId.value,actor=currentAuthUserId()
    if(pending||!id||!actor)return
    if(!list.some(a=>a.id===id.split('~')[0]&&a.access?.canRead===true)){
      // The error is set before pending becomes false; observe both. A transient
      // directory failure clears the old body now and needs a new exact read on recovery.
      if(detailRecovery?.id===id&&detailRecovery.actor===actor&&detailRecovery.epoch===cacheEpoch&&error)return
      invalidateBodyScope()
      if(error)queueExactDetailRecovery(id,actor)
    }else if(detailRecovery){
      void nextTick().then(recoverExactDetail)
    }
  },{flush:'sync'})
  function onBodyVisibility(){
    pageVisible.value=document.visibilityState==='visible'
    if(!pageVisible.value){
      // Keep current-source identity/recipient for an active draft, not its body or attachments.
      clearBodyCache()
      const current=selectedEmailData.value
      if(current?.email)selectedEmailData.value={...current,email:{...current.email,bodyHtml:null,bodyText:'',attachments:[],remoteImages:[]}}
    }else if(selectedEmailId.value&&!detailError.value){
      queueExactDetailRecovery(selectedEmailId.value,currentAuthUserId())
    }
  }
  const purgeOnLogout=()=>invalidateBodyScope()
  activeBodyPreviewClearers.add(purgeOnLogout)
  if(import.meta.client){
    document.addEventListener('visibilitychange',onBodyVisibility)
    window.addEventListener('pagehide',purgeOnLogout)
  }
  onScopeDispose(()=>{
    clearBodyCache();activeBodyPreviewClearers.delete(purgeOnLogout)
    if(import.meta.client){document.removeEventListener('visibilitychange',onBodyVisibility);window.removeEventListener('pagehide',purgeOnLogout)}
  })

  watch(
    [accounts, accountsPending, accountsError],
    ([list, pending, error]) => {
      if(pending || error)return
      const allowed = new Set(list.map(account=>account.id))
      const retained = Object.fromEntries(Object.entries(unreadCounts.value).filter(([id])=>allowed.has(id)))
      if(Object.keys(retained).length !== Object.keys(unreadCounts.value).length) unreadCounts.value = retained
      if (selectedEmailId.value && !allowed.has(selectedEmailId.value.split('~')[0]!)) {
        pinnedEmailId.value=null; selectedEmailId.value=null; selectedEmailData.value=null
      }
      if(emailsData.value) { const filtered=emailsData.value.emails.filter(email=>allowed.has(email.accountId)); if(filtered.length!==emailsData.value.emails.length)emailsData.value={...emailsData.value,emails:filtered} }
      extraEmails.value=extraEmails.value.filter(email=>allowed.has(email.accountId))
      if (!list.length) { selectedAccountId.value=null; return }

      if (!selectedAccountId.value || !list.some((account) => account.id === selectedAccountId.value)) {
        selectedAccountId.value = list[0].id
      }
    },
    { immediate: true },
  )

  watch(
    emailsData,
    (payload) => {
      if (skipNextEmailsDataReset) {
        skipNextEmailsDataReset = false
        return
      }
      if (mailboxView.value === 'new') {
        applyUnreadCounts(payload?.bylUnreadCounts)
        unreadIncomplete.value=payload?.bylPartialSupport === true
      }
      const signature = emailsQuerySignature.value
      // A silent first-page refresh must not remove later unread pages that
      // belong to the same frozen visit. Changing view/search/account resets.
      const preserveUnreadPages = mailboxView.value === 'new' && lastLoadedSignature === signature && extraEmails.value.length > 0
      lastLoadedSignature = signature
      if (!preserveUnreadPages) {
        extraEmails.value = []
        const pageItems = payload?.emails ?? []
        hasMoreEmails.value = !payload?.bylPartialSupport && Boolean(payload?.hasMore)
        nextEmailsOffset.value = typeof payload?.nextOffset === 'number' ? payload.nextOffset : pageItems.length
      }
      if(payload?.bylPartialSupport){
        // Keep already loaded frozen personal rows, never unavailable source
        // rows or a cross-account page offset that falsely looks complete.
        const unavailable=payload.bylPartialSupportAccountId
        extraEmails.value=extraEmails.value.filter(e=>e.accountId!==unavailable)
        hasMoreEmails.value=false
      }
    },
    { immediate: true },
  )

  watch(emailsQuerySignature, () => {
    extraEmails.value = []
    hasMoreEmails.value = false
    loadedEmailCapReached.value = false
    nextEmailsOffset.value = 0
  })

  async function loadMoreEmails() {
    if (isLoadingMoreEmails.value || emailsPending.value || !hasMoreEmails.value) {
      return
    }
    // DOM 无虚拟化，累积渲染上千行会卡顿；在数据层设硬上限并如实告知用户。
    if (emails.value.length >= MAX_LOADED_EMAILS) {
      hasMoreEmails.value = false
      loadedEmailCapReached.value = true
      return
    }

    const requestSignature = emailsQuerySignature.value
    const requestOffset = nextEmailsOffset.value
    isLoadingMoreEmails.value = true
    try {
      const response = await $fetch<EmailsResponse>('/api/emails', {
        query: {
          ...emailsBaseQuery.value,
          limit: EMAIL_PAGE_SIZE,
          offset: requestOffset,
        },
      })
      if (emailsQuerySignature.value !== requestSignature) {
        return
      }
      const incoming = response.emails ?? []
      if (incoming.length) {
        extraEmails.value = [...extraEmails.value, ...incoming]
      }
      const reachedCap = emails.value.length >= MAX_LOADED_EMAILS
      loadedEmailCapReached.value = reachedCap
      hasMoreEmails.value = !reachedCap && Boolean(response.hasMore) && incoming.length > 0
      nextEmailsOffset.value = typeof response.nextOffset === 'number'
        ? response.nextOffset
        : requestOffset + incoming.length
    } catch {
      // Keep current list intact; user can scroll again to retry.
    } finally {
      isLoadingMoreEmails.value = false
    }
  }

  const emails = computed(() => {
    const allowed=new Set(accounts.value.filter(a=>a.access?.canRead===true&&a.id!==partialSupportAccountId.value).map(a=>a.id))
    const firstPage = (emailsData.value?.emails ?? []).filter(e=>allowed.has(e.accountId))
    if (!extraEmails.value.length) return firstPage
    const seen = new Set(firstPage.map((item) => item.id))
    const merged = [...firstPage]
    for (const item of extraEmails.value) {
      if (allowed.has(item.accountId) && !seen.has(item.id)) {
        seen.add(item.id)
        merged.push(item)
      }
    }
    return merged
  })

  watch(
    emails,
    (list) => {
      const visibleIds = new Set(list.map((email) => email.id))
      selectedBatchEmailIds.value = new Set([...selectedBatchEmailIds.value].filter((id) => visibleIds.has(id)))
      // 外部跳转的目标邮件由详情接口按 id 独立加载，不依赖它出现在列表里。
      if (pinnedEmailId.value && selectedEmailId.value === pinnedEmailId.value) {
        return
      }
      if (!list.length) {
        if (!emailsPending.value) {
          selectedEmailId.value = null
          selectedEmailData.value = null
        }
        return
      }

      if (!selectedEmailId.value || !list.some((email) => email.id === selectedEmailId.value)) {
        selectedEmailId.value = list[0].id
      }
    },
    { immediate: true },
  )

  // Keep an explicit original pinned until an explicit selection or mailbox navigation.
  // A slow list refresh must never silently replace a linked order/ticket's source.


  const selectedAccount = computed(() => accounts.value.find((account) => account.id === selectedAccountId.value) ?? null)
  const dedicatedAgentAccounts = computed(() => accounts.value.filter((account) => account.isAgentDedicated))
  const selectedEmail = computed<EmailDetail | null>(() => {
    const detail = selectedEmailData.value?.email ?? null
    if (detail && detail.id === selectedEmailId.value) {
      return detail
    }
    return emails.value.find((email) => email.id === selectedEmailId.value) ?? null
  })
  const selectedTicketHistory = computed(() => ticketHistoryData.value?.history ?? [])
  const folders = computed(() => foldersData.value?.folders ?? [])
  const isRefreshingBootCache = computed(() => Boolean(hasBootCache.value && (accountsPending.value || emailsPending.value)))
  const selectedEmailHasRemoteImages = computed(() => Boolean(selectedEmail.value?.remoteImages?.length))
  const selectedEmailLoadsRemoteImages = computed(() => Boolean(
    selectedEmail.value && (remoteImagesEnabledEmailIds.value.has(selectedEmail.value.id) || selectedEmail.value.remoteImagesAutoLoaded),
  ))
  const emailBodyHtml = computed(() => {
    const email = selectedEmail.value
    if (!email || !detailVerified.value) {
      return ''
    }

    return email.bodyHtml?.trim()
      ? email.bodyHtml
      // 纯文本邮件也要保留换行，否则阅读时整封挤成一行。
      : textToHtml(email.bodyText ?? email.snippet ?? '') || '<p>暂无内容。</p>'
  })
  const totalUnread = computed(() => {
    const eligible = accounts.value.filter(account => account.bylUnreadAvailable !== false)
    if (supportArchiveBusy.value || unreadIncomplete.value || (mailboxView.value === 'new' && partialSupportList.value) || !eligible.length || eligible.some(account => account.unreadCount === null)) return null
    return eligible.reduce((sum,account) => sum + (account.unreadCount ?? 0),0)
  })
  const starredCount = computed(() => emails.value.filter((email) => email.isFlagged).length)
  const viewTitle = computed(() => {
    if (selectedLabel.value) return `# ${selectedLabel.value}`
    if (mailboxView.value === 'new') return '未读邮件'
    if (mailboxView.value === 'all') return '全部邮件'
    if (mailboxView.value === 'starred') return '星标邮件'
    if (mailboxView.value === 'sent') return '已发送'
    if (mailboxView.value === 'archive') return '归档邮件'
    return selectedAccount.value?.alias?.trim() || selectedAccount.value?.email || '邮箱'
  })
  const visibleEmails = computed(() => emails.value.filter((email) => !email.isDeleted))

  watch([accountsPending, emailsPending], ([isLoadingAccounts, isLoadingEmails]) => {
    if (!isLoadingAccounts && !isLoadingEmails) {
      hasBootCache.value = false
    }
  })

  watch(
    [accounts, emails, folders, mailboxView, selectedAccountId, selectedFolder],
    ([accountList, emailList, folderList]) => {
      if (!accountList.length && !emailList.length && !folderList.length) {
        return
      }

      writeStoredMailboxCache({
        state: {
          view: mailboxView.value,
          accountId: mailboxView.value === 'history' ? selectedAccountId.value : null,
          folder: mailboxView.value === 'sent' ? 'all' : selectedFolder.value,
        },
        accounts: accountList,
        emails: emailList,
        folders: folderList,
      })
    },
    { deep: true },
  )

  function updateNewMailMonitor(list: EmailListItem[], notify = true) {
    const ids = new Set(list.map((email) => email.id))

    if (!hasInitializedNewMailMonitor.value) {
      knownNewEmailIds.value = ids
      hasInitializedNewMailMonitor.value = true
      return
    }

    const incoming = list.filter((email) => !knownNewEmailIds.value.has(email.id))
    knownNewEmailIds.value = ids

    if (notify && incoming.length) {
      const accountCount = new Set(incoming.map((email) => email.accountId)).size
      operationNotice.value = `${accountCount} 个邮箱收到 ${incoming.length} 封新邮件`
      notifyBrowser(incoming)
    }
  }

  function notifyBrowser(incoming: EmailListItem[]) {
    if (!import.meta.client || !('Notification' in window)) return
    const matched = incoming.filter((email) => notificationRules.value.some((rule) => matchesNotificationRule(rule, email)))
    if (!matched.length) return

    const send = () => {
      for (const email of matched.slice(0, 5)) {
        new Notification(email.subject || '新邮件', {
          body: `${email.fromName ?? email.fromAddress}\n${email.snippet ?? email.account.email}`,
          tag: `mail-${email.id}`,
        })
      }
    }

    if (Notification.permission === 'granted') {
      send()
    } else if (Notification.permission === 'default') {
      Notification.requestPermission().then((permission) => {
        if (permission === 'granted') send()
      }).catch(() => undefined)
    }
  }

  function matchesNotificationRule(rule: NotificationRulesResponse['rules'][number], email: EmailListItem) {
    if (rule.status !== 'active' || !rule.browserEnabled) return false
    if (rule.accountId && rule.accountId !== email.accountId) return false
    if (rule.fromContains && !contains(`${email.fromName ?? ''} ${email.fromAddress}`, rule.fromContains)) return false
    if (rule.subjectContains && !contains(email.subject, rule.subjectContains)) return false
    if (rule.keyword && !contains(`${email.subject} ${email.snippet ?? ''}`, rule.keyword)) return false
    return true
  }

  function contains(value: string, query: string) {
    return value.toLowerCase().includes(query.toLowerCase())
  }

  function shouldKeepEmailInCurrentList(email: EmailListItem) {
    if (email.isDeleted) return false
    if (mailboxView.value === 'new') return true // exact server frozen membership, read mark updates in place
    if (mailboxView.value === 'starred') return email.isFlagged
    if (mailboxView.value === 'archive') return email.folder.toLowerCase().includes('archive') || email.folder.includes('归档') || email.folder.toLowerCase().includes('all mail')
    if (mailboxView.value === 'history' && selectedAccountId.value && email.accountId !== selectedAccountId.value) return false
    if (selectedFolder.value !== 'all' && email.folder !== selectedFolder.value) return false
    return true
  }

  function updateAccountUnreadCount(accountId: string, delta: number) {
    const previous = unreadCounts.value[accountId]
    if (!delta || previous === undefined) return
    unreadCounts.value = {...unreadCounts.value, [accountId]:Math.max(0, previous + delta)}
  }

  function takeMailboxSnapshot() {
    return {
      accounts: accountsData.value,
      unreadCounts: {...unreadCounts.value},
      emails: emailsData.value,
      extraEmails: [...extraEmails.value],
      selectedEmail: selectedEmailData.value,
    }
  }

  function restoreMailboxSnapshot(snapshot: ReturnType<typeof takeMailboxSnapshot>) {
    accountsData.value = snapshot.accounts
    unreadCounts.value = snapshot.unreadCounts
    skipNextEmailsDataReset = true
    emailsData.value = snapshot.emails
    extraEmails.value = snapshot.extraEmails
    selectedEmailData.value = snapshot.selectedEmail
  }

  // Canonical PATCH confirms mutable flags only; preserve the separately verified original.
  function confirmedStatePatch(id:string,payload:Partial<EmailDetail>,email?:EmailDetail):Partial<EmailDetail> {
    if(email?.id!==id)return payload // transport acknowledgment only, no unbound response fields
    return {
      ...payload,
      ...(payload.isRead!==undefined?{isRead:email.isRead??payload.isRead}:{}),
      ...(payload.isNew!==undefined?{isNew:email.isNew??payload.isNew}:{}),
      ...(payload.isFlagged!==undefined?{isFlagged:email.isFlagged??payload.isFlagged}:{}),
      ...(payload.isDeleted!==undefined?{isDeleted:email.isDeleted??payload.isDeleted}:{}),
      ...(payload.folder!==undefined?{folder:email.folder??payload.folder}:{}),
      ...(payload.labels!==undefined?{labels:email.labels??payload.labels}:{}),
    }
  }

  function patchEmailInLocalState(id: string, patch: Partial<EmailDetail>) {
    const currentList = emailsData.value?.emails ?? []
    const previousFirstPageEmail = currentList.find((email) => email.id === id)
    const previousExtraEmail = extraEmails.value.find((email) => email.id === id)
    const previousDetailEmail = selectedEmailData.value?.email?.id === id ? selectedEmailData.value.email : null
    const previousEmail = previousFirstPageEmail ?? previousExtraEmail ?? previousDetailEmail
    const updatedEmail = previousEmail ? { ...previousEmail, ...patch } : null

    if (previousFirstPageEmail && updatedEmail) {
      skipNextEmailsDataReset = true
      emailsData.value = {
        ...(emailsData.value ?? { emails: [] }),
        emails: currentList
          .map((email) => email.id === id ? { ...email, ...patch } : email)
          .filter(shouldKeepEmailInCurrentList),
      }
    }

    if (previousExtraEmail && updatedEmail) {
      extraEmails.value = extraEmails.value
        .map((email) => email.id === id ? { ...email, ...patch } : email)
        .filter(shouldKeepEmailInCurrentList)
    }

    if (previousDetailEmail && updatedEmail && selectedEmailData.value) {
      selectedEmailData.value = {
        ...selectedEmailData.value,
        email: { ...previousDetailEmail, ...patch },
      }
    }

    if (previousEmail && updatedEmail && previousEmail.isRead !== updatedEmail.isRead) {
      updateAccountUnreadCount(updatedEmail.accountId, updatedEmail.isRead ? -1 : 1)
    }
  }

  watch(
    [emails, mailboxView],
    ([list, view]) => {
      if (view === 'new') {
        updateNewMailMonitor(list)
      }
    },
    { immediate: true },
  )

  watch([selectedAccountId, mailboxView], ([nextAccountId, nextView], [prevAccountId, prevView]) => {
    const viewChanged = nextView !== prevView
    const historyAccountChanged = nextView === 'history' && nextAccountId !== prevAccountId
    if (!viewChanged && !historyAccountChanged) {
      return
    }
    selectedFolder.value = 'all'
    if (nextView === 'history') {
      advancedFilters.value.accountId = 'all'
    }
    emailsData.value = { emails: [] }
    pinnedEmailId.value = null
    selectedEmailId.value = null
    selectedEmailData.value = null
    selectedSenderAddress.value = null
  }, {flush:'sync'})

  watch(folders, (list) => {
    if (selectedFolder.value !== 'all' && !list.some((folder) => folder.path === selectedFolder.value)) {
      selectedFolder.value = 'all'
    }
  })

  async function refreshMailboxState() {
    await Promise.all([refreshEmails(), refreshAccounts(), refreshDetail(), refreshTicketHistory(), refreshFolders()])
  }

  async function markAllRead(): Promise<string> {
    if (partialSupportList.value) return '当前列表不完整，请切换单个邮箱后操作。'
    if(isMarkingAllRead.value)return ''
    const ids=emails.value.filter(e=>!e.isRead&&e.folder==='inbox'&&accounts.value.some(a=>a.id===e.accountId&&a.access?.canWrite)).map(e=>e.id)
    if(!ids.length)return '当前已加载范围没有可标记的未读邮件'
    isMarkingAllRead.value=true
    let success=0,failed=0
    try{
      for(let i=0;i<ids.length;i+=100){
        const batch=ids.slice(i,i+100)
        try{const result=await $fetch<{successCount:number,failureCount:number}>('/api/emails/batch',{method:'POST',body:{ids:batch,action:'mark-read'}});success+=result.successCount;failed+=result.failureCount}catch{failed+=batch.length}
      }
      await Promise.allSettled([refreshEmails(),refreshAccounts()])
      return `已提交 ${success} 封已读，${failed} 封未确认；远端状态由原邮件同步服务更新。`
    }finally{isMarkingAllRead.value=false}
  }

  async function updateSelectedEmail(payload: {
    isRead?: boolean
    isFlagged?: boolean
    isDeleted?: boolean
    isNew?: boolean
    folder?: string
    labels?: string[]
  }) {
    if (!detailVerified.value || !selectedEmail.value) {
      return
    }

    if (selectedEmail.value.accountId && accounts.value.find(a => a.id === selectedEmail.value?.accountId)?.access?.canWrite === false) return
    const emailId = selectedEmail.value.id
    const actor=currentAuthUserId(),epoch=cacheEpoch
    const snapshot = takeMailboxSnapshot()
    patchEmailInLocalState(emailId, payload)

    const response = await $fetch<{ email?: EmailDetail, remoteSync?: { ok: boolean, skipped?: boolean, error?: string } }>(`/api/emails/${emailId}`, {
      method: 'PATCH',
      body: payload,
    }).catch((error) => {
      if(actor!==currentAuthUserId()||epoch!==cacheEpoch)return null
      if(selectedEmailId.value===emailId&&detailVerified.value)restoreMailboxSnapshot(snapshot)
      else void refreshEmails().catch(()=>undefined)
      operationNotice.value = `更新失败：${getErrorMessage(error)}`
      return null
    })

    if (!response||actor!==currentAuthUserId()||epoch!==cacheEpoch) {
      return
    }

    if (response.remoteSync?.error) {
      operationNotice.value = `已在本地更新；远端同步失败：${response.remoteSync.error}`
    }

    patchEmailInLocalState(emailId, confirmedStatePatch(emailId,payload,response.email))
  }

  async function updateSelectedTicket(payload: {
    status: 'open' | 'in_progress' | 'waiting' | 'closed'
    assignee?: string | null
    note?: string | null
    closedReason?: string | null
    slaAt?: string | null
  }) {
    if (!selectedEmail.value) {
      return
    }

    const response = await $fetch<EmailDetailResponse>(`/api/emails/${selectedEmail.value.id}/ticket`, {
      method: 'PATCH',
      body: payload,
    }).catch((error) => {
      operationNotice.value = `处理状态更新失败：${getErrorMessage(error)}`
      return null
    })

    if (!response) {
      return
    }

    operationNotice.value = '处理状态已更新'
    await refreshMailboxState()
  }

  /** 外部入口（附件中心、联系人）按 id 跳转：必须同时切到邮件所属邮箱，否则列表里没有它。 */
  function selectEmailById(emailId: string, accountId?: string | null) {
    if (accountId) {
      selectedAccountId.value = accountId
    }
    pinnedEmailId.value = emailId
    selectedEmailId.value = emailId
  }

  const autoReadInFlight=new Set<string>()
  async function selectEmail(email: EmailListItem) {
    pinnedEmailId.value=email.id
    const isSameId = selectedEmailId.value === email.id
    if (selectedEmailData.value?.email?.id !== email.id) {
      selectedEmailData.value = null
      ticketHistoryData.value = { history: [] }
    }
    selectedEmailId.value = email.id
    if (isSameId && !detailPending.value)void refreshDetail().catch(()=>undefined)
    await nextTick()
    try{if(pendingDetailRequest)await pendingDetailRequest}catch{return}
    await nextTick()
    if(selectedEmailId.value!==email.id||!detailVerified.value)return

    const account = accounts.value.find(item => item.id === email.accountId)
    if (account?.access?.canWrite === false) return
    const current=selectedEmailData.value?.email
    const actor=currentAuthUserId(),epoch=cacheEpoch,readKey=JSON.stringify([actor,epoch,email.id])
    if (current?.id===email.id&&(!current.isRead||current.isNew)&&!autoReadInFlight.has(readKey)) {
      autoReadInFlight.add(readKey)
      const snapshot = takeMailboxSnapshot()
      patchEmailInLocalState(email.id, { isRead: true, isNew: false })

      const response = await $fetch<{ email?: EmailDetail, remoteSync?: { ok: boolean, skipped?: boolean, error?: string } }>(`/api/emails/${email.id}`, {
        method: 'PATCH',
        body: { isRead: true, isNew: false },
      }).catch((error) => {
        if(actor!==currentAuthUserId()||epoch!==cacheEpoch)return null
        if(selectedEmailId.value===email.id&&detailVerified.value)restoreMailboxSnapshot(snapshot)
        operationNotice.value = `已读状态更新失败：${getErrorMessage(error)}`
        return null
      }).finally(()=>autoReadInFlight.delete(readKey))

      if (response&&actor===currentAuthUserId()&&epoch===cacheEpoch) {
        // The read-mark receipt changes state, not the freshly verified original.
        // Never replace an exact detail with a list row or a concurrent PATCH body.
        patchEmailInLocalState(email.id, confirmedStatePatch(email.id,{isRead:true,isNew:false},response.email))
        if (response.remoteSync?.error) {
          operationNotice.value = `已在本地标记为已读；远端同步失败并已加入重试：${response.remoteSync.error}`
        }
      }
    }
  }

  function toggleBatchEmail(email: EmailListItem) {
    const next = new Set(selectedBatchEmailIds.value)
    if (next.has(email.id)) {
      next.delete(email.id)
    } else {
      next.add(email.id)
    }
    selectedBatchEmailIds.value = next
  }

  function clearBatchSelection() {
    selectedBatchEmailIds.value = new Set()
  }

  async function runBatchOperation(action: 'mark-read' | 'mark-unread' | 'flag' | 'unflag' | 'archive' | 'delete') {
    const ids = [...selectedBatchEmailIds.value]
    if (!ids.length || action==='archive'||action==='delete') { operationNotice.value='原邮件服务未授权归档/删除。';return }

    try {
      const response = await $fetch<{ successCount: number, failureCount: number }>('/api/emails/batch', {
        method: 'POST',
        body: { ids, action },
      })
      operationNotice.value = response.failureCount
        ? `批量操作完成：成功 ${response.successCount} 封，失败 ${response.failureCount} 封`
        : `批量操作完成：成功 ${response.successCount} 封`
      clearBatchSelection()
      await refreshMailboxState()
    } catch (error) {
      operationNotice.value = `批量操作失败：${getErrorMessage(error)}`
    }
  }

  async function runBatchTicketOperation(payload: {
    status: 'open' | 'in_progress' | 'waiting' | 'closed'
    assignee?: string | null
    closedReason?: string | null
    slaAt?: string | null
  }) {
    const ids = [...selectedBatchEmailIds.value]
    if (!ids.length) {
      return
    }

    try {
      const response = await $fetch<{ successCount: number, failureCount: number }>('/api/emails/tickets/batch', {
        method: 'POST',
        body: { ids, ...payload },
      })
      operationNotice.value = response.failureCount
        ? `批量处理状态完成：成功 ${response.successCount} 封，失败 ${response.failureCount} 封`
        : `批量处理状态完成：成功 ${response.successCount} 封`
      clearBatchSelection()
      await refreshMailboxState()
    } catch (error) {
      operationNotice.value = `批量处理状态失败：${getErrorMessage(error)}`
    }
  }

  async function runEmailOperation(email: EmailListItem, action: 'mark-read' | 'mark-unread' | 'flag' | 'unflag' | 'archive' | 'delete') {
    if(action==='archive'||action==='delete'){operationNotice.value='原邮件服务未授权归档/删除。';return}
    const payload = {
      'mark-read': { isRead: true, isNew: false },
      'mark-unread': { isRead: false },
      flag: { isFlagged: true },
      unflag: { isFlagged: false },
      archive: { folder: 'Archive', isDeleted: false, isNew: false, labels: ['Archive'] },
      delete: { isDeleted: true },
    }[action]

    const actor=currentAuthUserId(),epoch=cacheEpoch
    const snapshot = takeMailboxSnapshot()
    patchEmailInLocalState(email.id, payload)

    try {
      const response = await $fetch<{ email?: EmailDetail, remoteSync?: { ok: boolean, skipped?: boolean, error?: string } }>(`/api/emails/${email.id}`, {
        method: 'PATCH',
        body: payload,
      })
      if(actor!==currentAuthUserId()||epoch!==cacheEpoch)return
      patchEmailInLocalState(email.id, confirmedStatePatch(email.id,payload,response.email))
      if (response.remoteSync?.error) {
        operationNotice.value = `已在本地更新；远端同步失败：${response.remoteSync.error}`
      }
    } catch (error) {
      if(actor!==currentAuthUserId()||epoch!==cacheEpoch)return
      if(selectedEmailId.value===snapshot.selectedEmail?.email?.id&&detailVerified.value)restoreMailboxSnapshot(snapshot)
      else void refreshEmails().catch(()=>undefined)
      operationNotice.value = `邮件操作失败：${getErrorMessage(error)}`
    }
  }

  async function assignSelectedToAgentMailbox(targetAccountId: string) {
    const ids = [...selectedBatchEmailIds.value]
    if (!ids.length || !targetAccountId) {
      return
    }

    try {
      const response = await $fetch<{
        successCount: number
        skippedCount: number
        failureCount: number
        targetAccount: { email: string }
      }>('/api/emails/assign-to-agent-mailbox', {
        method: 'POST',
        body: { ids, targetAccountId },
      })
      operationNotice.value = response.failureCount
        ? `人工分派完成：成功 ${response.successCount} 封，跳过 ${response.skippedCount} 封，失败 ${response.failureCount} 封`
        : `已分派 ${response.successCount} 封邮件到 ${response.targetAccount.email}${response.skippedCount ? `，跳过 ${response.skippedCount} 封重复邮件` : ''}`
      clearBatchSelection()
      await refreshMailboxState()
    } catch (error) {
      operationNotice.value = `人工分派失败：${getErrorMessage(error)}`
    }
  }

  async function loadRemoteImagesForSelectedEmail() {
    if (!detailVerified.value || !selectedEmail.value) {
      return
    }

    remoteImagesEnabledEmailIds.value = new Set([...remoteImagesEnabledEmailIds.value, selectedEmail.value.id])
    remoteImagesRefreshKey.value += 1
    await refreshDetail()
  }

  async function alwaysLoadRemoteImagesForSelectedEmail(scope: 'sender' | 'account') {
    if (!detailVerified.value || !selectedEmail.value) {
      return
    }

    try {
      await $fetch('/api/remote-images/preferences', {
        method: 'POST',
        body: {
          emailId: selectedEmail.value.id,
          scope,
        },
      })
      operationNotice.value = scope === 'sender'
        ? '已设置：始终显示此发件人的远程图片'
        : '已设置：始终显示此邮箱的远程图片'
      remoteImagesEnabledEmailIds.value = new Set([...remoteImagesEnabledEmailIds.value, selectedEmail.value.id])
      remoteImagesRefreshKey.value += 1
      await refreshDetail()
    } catch (error) {
      operationNotice.value = `保存图片偏好失败：${getErrorMessage(error)}`
    }
  }

  const markUnread = async () => updateSelectedEmail({ isRead: false })
  const toggleFlag = async () => updateSelectedEmail({ isFlagged: !selectedEmail.value?.isFlagged })
  const archiveEmail = async () => {if(detailVerified.value)operationNotice.value='原邮件服务未授权归档。'}

  const syncStatus=ref<Record<string,SyncStatus>>({})
  let syncGeneration=0
  const authorizedSyncFolder=(j:{id:string,folder:string})=>accounts.value.some(a=>a.id===j.id&&(a.bylSyncFolders??[]).includes(j.folder as 'inbox'|'sent'))
  async function pollSyncStatus(){
    if(isSyncing.value)return
    const generation=syncGeneration
    const jobs=accounts.value.flatMap(a=>(a.bylSyncFolders??[]).map(folder=>({id:a.id,folder})))
    await Promise.all(jobs.map(async j=>{
      const key=j.id+'/'+j.folder
      const current=()=>generation===syncGeneration&&!isSyncing.value&&authorizedSyncFolder(j)
      try{const result=await $fetch<SyncReceipt>('/api/byl-sync/'+key);if(current())syncStatus.value[key]=successfulSyncPoll(syncStatus.value[key],result)}
      catch{if(current())syncStatus.value[key]=failedSyncPoll(syncStatus.value[key])}
    }))
  }
  async function syncAllMailboxes() {
    if(isSyncing.value)return
    syncGeneration++
    isSyncing.value=true;operationNotice.value=''
    const selected=mailboxView.value==='history'?selectedAccountId.value:null
    const jobs=accounts.value.filter(a=>!selected||a.id===selected).flatMap(a=>(a.bylSyncFolders??[]).map(folder=>({id:a.id,folder})))
    if(!jobs.length){operationNotice.value='当前邮箱没有同步操作权限。';isSyncing.value=false;return}
    const results:SyncStatus[]=[]
    try{
      for(const j of jobs){
        if(!authorizedSyncFolder(j))continue
        const key=j.id+'/'+j.folder
        const result=await requestFolderSync({
          read:()=>$fetch<SyncReceipt>('/api/byl-sync/'+key),
          submit:()=>$fetch<SyncReceipt>('/api/byl-sync/'+key,{method:'POST',body:{}}),
        },syncStatus.value[key])
        if(authorizedSyncFolder(j))syncStatus.value[key]=result
        results.push(result)
      }
      operationNotice.value=summarizeSyncAttempts(results)
      freshList.value=true;try{await refreshEmails()}finally{freshList.value=false}
    }finally{isSyncing.value=false}
  }

  function openComposeDialog() {
    const selected=accounts.value.find(a=>a.id===selectedAccountId.value&&a.access?.canSend)
    const accountId=selected?.id??accounts.value.find(a=>a.access?.canSend)?.id
    if(!accountId)return
    void router.push({
      name: 'compose',
      query: {
        ...(accountId ? { accountId } : {}),
        returnTo: route.fullPath,
      },
    })
  }

  function selectLabel(name: string | null) {
    selectedLabel.value = name
    if (name) {
      mailboxView.value = 'all'
      selectedFolder.value = 'all'
    }
  }

  async function createUserLabel(payload: { name: string; color?: string }) {
    const trimmed = payload.name.trim()
    if (!trimmed) return false
    await $fetch('/api/labels', {
      method: 'POST',
      body: { name: trimmed, color: payload.color },
    })
    await refreshLabels()
    return true
  }

  async function deleteUserLabel(name: string) {
    await $fetch(`/api/labels/${encodeURIComponent(name)}`, { method: 'DELETE' })
    if (selectedLabel.value === name) {
      selectedLabel.value = null
    }
    await Promise.all([refreshLabels(), refreshEmails(), refreshDetail()])
  }

  async function toggleSelectedEmailLabel(name: string) {
    const email = selectedEmail.value
    if (!email) return
    const current = Array.isArray(email.labels) ? email.labels : []
    const exists = current.includes(name)
    const nextLabels = exists ? current.filter((item) => item !== name) : [...current, name]
    await updateSelectedEmail({ labels: nextLabels })
    await refreshLabels()
  }

  function resetAdvancedFilters() {
    advancedFilters.value = {
      accountId: 'all',
      from: '',
      to: '',
      subject: '',
      dateFrom: '',
      dateTo: '',
      hasAttachment: 'all',
    }
  }

  function replyToSelectedEmail(initialBodyText?: string) {
    const email = selectedEmail.value
    if (!detailVerified.value || !email) {
      return
    }

    // R2: keep original message key in memory only; no stored reply body.
    if (typeof window !== 'undefined') sessionStorage.removeItem(scopeStorageKey('koi-reply-draft'))

    void router.push({
      name: 'compose',
      query: {
        replyTo: email.id,
        returnTo: route.fullPath,
      },
    })
  }

  async function refreshLiveMailboxState() {
    if (isLiveRefreshing.value) {
      return
    }

    if (import.meta.client && document.visibilityState === 'hidden') {
      return
    }

    isLiveRefreshing.value = true
    const original=selectedEmailId.value,actor=currentAuthUserId()
    try {
      freshList.value=true
      const [newMail] = await Promise.allSettled([
        $fetch<EmailsResponse>('/api/emails', { query: { view: 'new', refresh:'true' } })
          .then(result=>{applyUnreadCounts(result.bylUnreadCounts);unreadIncomplete.value=result.bylPartialSupport===true;return result})
          .catch(error=>{unreadCounts.value={};unreadIncomplete.value=true;throw error}),
        refreshEmails(),
        refreshAccounts(),
        pollSyncStatus(),
      ])
      if(newMail.status==='fulfilled')updateNewMailMonitor(newMail.value.emails)
    } finally {
      freshList.value=false
      isLiveRefreshing.value = false
      // Reordering alone never reloads a body. Reconcile only an invalidated
      // original that still belongs to the same exact selection and actor.
      if(original&&actor&&original===selectedEmailId.value&&actor===currentAuthUserId()
        &&pageVisible.value&&!detailVerified.value&&!detailError.value){
        queueExactDetailRecovery(original,actor)
      }
    }
  }

  // Start the existing read-only refresh timer without an immediate network request.
  useIntervalFn(refreshLiveMailboxState, 180_000, {
    immediate: true, immediateCallback: false,
  })

  // R2 does not enable native EventSource jobs. Existing authoritative mailbox reads remain polled.

  return {
    searchInput,
    advancedFilters,
    agentQueueFilters,
    mailboxView,
    selectedLabel,
    userLabels,
    refreshLabels,
    selectLabel,
    createUserLabel,
    deleteUserLabel,
    toggleSelectedEmailLabel,
    groupBySender,
    selectedSenderAddress,
    senderGroups,
    senderGroupsPending,
    selectedAccountId,
    selectedEmailId,
    selectedBatchEmailIds,
    selectedFolder,
    isSyncing,
    operationNotice,
    accountsPending,
    accountsError,
    supportArchiveBusy, partialSupportList,
    refreshAccounts,
    emailsPending,
    hasMoreEmails,
    loadedEmailCapReached,
    isLoadingMoreEmails,
    isMarkingAllRead,
    loadMoreEmails,
    markAllRead,
    refreshMailboxState,
    restartUnreadSession,
    refreshDetail,
    detailPending, detailVerified, detailError, cachedBodyPreview,
    isRefreshingBootCache,
    accounts,
    selectedAccount,
    dedicatedAgentAccounts,
    selectedEmail,
    selectedTicketHistory,
    folders,
    emailBodyHtml,
    selectedEmailHasRemoteImages,
    selectedEmailLoadsRemoteImages,
    totalUnread,
    starredCount,
    viewTitle,
    visibleEmails,
    selectEmail,
    selectEmailById,
    toggleBatchEmail,
    clearBatchSelection,
    runBatchOperation,
    runBatchTicketOperation,
    runEmailOperation,
    assignSelectedToAgentMailbox,
    markUnread,
    toggleFlag,
    archiveEmail,
    updateSelectedEmail,
    updateSelectedTicket,
    syncAllMailboxes,
    syncStatus,
    openComposeDialog,
    replyToSelectedEmail,
    loadRemoteImagesForSelectedEmail,
    alwaysLoadRemoteImagesForSelectedEmail,
    resetAdvancedFilters,
  }
}
