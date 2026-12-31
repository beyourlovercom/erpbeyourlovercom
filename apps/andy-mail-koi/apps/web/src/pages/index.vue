<script setup lang="ts">
import { scopeStorageKey } from '~/lib/vita-scope'
import { hasAdditionalReplyRecipients } from '~/lib/reply-all'
import { useDark, useToggle, useMediaQuery } from '@vueuse/core'
import { defineAsyncComponent, h } from 'vue'
import type { AiDigestRequest } from '~/components/mail/AiDigestModal.vue'
import { confirmDialog } from '~/composables/useConfirmDialog'
import type { EmailDetail } from '~/types/mail'
import BylSharedContacts from '~/components/mail/BylSharedContacts.vue'
import BylBusinessPanel from '~/components/mail/BylBusinessPanel.vue'
import { showToast } from '~/composables/useToast'

const loadSettingsPanel = () => import('~/components/settings/SettingsPanel.vue')
const LazySettingsPanel = defineAsyncComponent({
  loader: loadSettingsPanel,
  delay: 0,
  timeout: 15_000,
  loadingComponent: {
    render() {
      return h('div', { class: 'flex h-full items-center justify-center text-xs text-muted-foreground' }, '正在打开偏好设置...')
    },
  },
  errorComponent: {
    render() {
      return h('div', { class: 'flex h-full flex-col items-center justify-center gap-2 p-6 text-center text-xs text-muted-foreground' }, [
        h('div', '加载偏好设置失败，请关闭后重试或刷新页面'),
      ])
    },
  },
})
const router = useRouter()

const route = useRoute()
const mobilePane = ref<'list' | 'detail'>(typeof route.query.emailId==='string' ? 'detail':'list')
const mobileDrawerOpen = ref(false)
const sidebarCollapsed = ref(false)
const showSettingsModal = ref(false)
const activeWorkspace = ref<'mail' | 'today' | 'attachments' | 'contacts'>(
  route.query.label || route.query.emailId || route.query.view
    ? 'mail'
    : 'today',
)
const settingsInitialAccountId = ref<string | null>(null)
const settingsInitialAccountView = ref<'list' | 'detail' | 'connect' | null>(null)
const settingsInitialAccountTab = ref<'config' | 'sync' | 'diagnostics' | null>(null)
const showAiDigestModal = ref(false)
const aiDigestRequest = ref<AiDigestRequest | null>(null)

const businessDrawer = ref(false)
const businessCollapsed = ref(false)
const businessDesktop = useMediaQuery('(min-width: 1200px)')
const businessCompact = useMediaQuery('(max-width: 1399px)')
const showBusinessPanel = computed(() => businessDesktop.value ? !businessCollapsed.value : businessDrawer.value)
function expandBusiness(){ businessDesktop.value ? businessCollapsed.value=false : businessDrawer.value=true }
function collapseBusiness(){ businessDesktop.value ? businessCollapsed.value=true : businessDrawer.value=false }
const mailListRef = ref<{
  focusSearch?: () => void
  getScrollTop?: () => number
  setScrollTop?: (top: number) => void
} | null>(null)
const mailDetailRef = ref<{ focusReply?: () => void } | null>(null)
let savedListScrollTop = 0

const isDark = useDark({ storageKey: scopeStorageKey('vueuse-color-scheme') })
const toggleDark = useToggle(isDark)

const {
  searchInput,
  advancedFilters,
  agentQueueFilters,
  mailboxView,
  selectedLabel,
  userLabels,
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
} = useMailbox()
const businessCache = shallowRef<EmailDetail|null>(null)
watch([selectedEmail,selectedEmailId,detailVerified],()=>{
  const e=selectedEmail.value as EmailDetail|null
  if(!detailVerified.value||businessCache.value?.id!==selectedEmailId.value)businessCache.value=null
  if(e?.id===selectedEmailId.value && detailVerified.value && (e?.bylCanManageBusiness||e?.bylOrders?.length||e?.bylTicket?.tickets?.length||e?.bylBusinessUnavailable)) businessCache.value=e
},{immediate:true,flush:'sync'})
const businessSource = computed(()=>detailVerified.value&&businessCache.value?.id===selectedEmailId.value?businessCache.value:null)

watch(selectedEmailId, () => { businessDrawer.value=false }, {flush:'sync'})


const activeMailAccount=computed(()=>accounts.value.find(a=>a.id===selectedEmail.value?.accountId)??null)
function toggleSidebar() {
  sidebarCollapsed.value = !sidebarCollapsed.value
  try {
    localStorage.setItem(scopeStorageKey('koi:sidebar-collapsed'), sidebarCollapsed.value ? '1' : '0')
  } catch {}
}

type HistoryOverlayLayer = 'detail' | 'settings'

function pushOverlayHistory(layer: HistoryOverlayLayer) {
  if (typeof window === 'undefined') return
  const currentState = (window.history.state && typeof window.history.state === 'object')
    ? window.history.state as Record<string, unknown>
    : {}
  if (currentState.koiLayer === layer) return
  const currentFullPath = `${window.location.pathname}${window.location.search}${window.location.hash}`
  window.history.pushState(
    { ...currentState, current: currentFullPath, koiLayer: layer },
    '',
    currentFullPath,
  )
}

function restoreListScrollPosition() {
  const targetTop = savedListScrollTop
  if (targetTop <= 0) return
  nextTick(() => {
    requestAnimationFrame(() => {
      mailListRef.value?.setScrollTop?.(targetTop)
    })
  })
}

function closeOverlayWithHistory(layer: HistoryOverlayLayer, applyClose: () => void) {
  if (typeof window !== 'undefined' && window.history.state?.koiLayer === layer) {
    window.history.back()
    return
  }
  applyClose()
}

function handlePopstate() {
  if (showSettingsModal.value) {
    showSettingsModal.value = false
    return
  }
  if (mobileDrawerOpen.value) {
    mobileDrawerOpen.value = false
    return
  }
  if (mobilePane.value === 'detail') {
    mobilePane.value = 'list'
    restoreListScrollPosition()
  }
}

function openSettings() {
  mobileDrawerOpen.value = false
  settingsInitialAccountId.value = selectedAccountId.value
  settingsInitialAccountView.value = null
  settingsInitialAccountTab.value = null
  if (!showSettingsModal.value) {
    showSettingsModal.value = true
    pushOverlayHistory('settings')
  }
}

function openAddAccountModal() {
  mobileDrawerOpen.value = false
  settingsInitialAccountId.value = selectedAccountId.value
  settingsInitialAccountView.value = 'connect'
  settingsInitialAccountTab.value = null
  if (!showSettingsModal.value) {
    showSettingsModal.value = true
    pushOverlayHistory('settings')
  }
}

function openAccountDiagnostics(accountId: string) {
  mobileDrawerOpen.value = false
  settingsInitialAccountId.value = accountId
  settingsInitialAccountView.value = 'detail'
  settingsInitialAccountTab.value = 'diagnostics'
  if (!showSettingsModal.value) {
    showSettingsModal.value = true
    pushOverlayHistory('settings')
  }
}

async function handleMarkAllRead() {
  const scopeLabel = mailboxView.value === 'history'
    ? (selectedAccount.value?.alias?.trim() || selectedAccount.value?.email || '当前邮箱')
    : mailboxView.value === 'new'
      ? '新邮件'
      : mailboxView.value === 'starred'
        ? '星标邮件'
        : mailboxView.value === 'archive'
          ? '归档邮件'
          : '全部邮箱'
  const confirmed = await confirmDialog({
    title: '标记当前已加载邮件为已读',
    description: `确定将「${scopeLabel}」中已加载且有权限的未读邮件标为已读？远端状态由原邮件同步服务更新。`,
    confirmText: '确认标记当前已加载邮件',
    cancelText: '取消',
  })
  if (!confirmed) {
    return
  }
  const msg = await markAllRead()
  if (msg) showToast(msg)
}

function closeSettings() {
  closeOverlayWithHistory('settings', () => {
    showSettingsModal.value = false
  })
}

function openMobileDrawer() {
  mobileDrawerOpen.value = true
}

function closeMobileDrawer() {
  mobileDrawerOpen.value = false
}

function handleSidebarSelectView() {
  if(activeWorkspace.value !== 'mail' && mailboxView.value === 'new') restartUnreadSession()
  activeWorkspace.value = 'mail'
  selectLabel(null)
  mobileDrawerOpen.value = false
  mobilePane.value = 'list'
}

function handleSelectLabel(name: string) {
  activeWorkspace.value = 'mail'
  selectLabel(name)
  mobileDrawerOpen.value = false
  mobilePane.value = 'list'
}

async function handleCreateLabel(payload: { name: string; color?: string }) {
  try {
    await createUserLabel(payload)
    showToast(`已创建标签「${payload.name.trim()}」`, { type: 'success' })
  } catch (error) {
    showToast(getErrorMessage(error) || '创建标签失败', { type: 'error' })
  }
}

async function handleDeleteLabel(name: string) {
  try {
    await deleteUserLabel(name)
    showToast(`已删除标签「${name}」`, { type: 'success' })
  } catch (error) {
    showToast(getErrorMessage(error) || '删除标签失败', { type: 'error' })
  }
}

async function handleToggleEmailLabel(name: string) {
  try {
    await toggleSelectedEmailLabel(name)
  } catch (error) {
    showToast(getErrorMessage(error) || '更新标签失败', { type: 'error' })
  }
}

function openTodayCenter() {
  activeWorkspace.value = 'today'
  mobileDrawerOpen.value = false
}

function openAttachmentsCenter() {
  activeWorkspace.value = 'attachments'
  mobileDrawerOpen.value = false
}

function openContactsCenter() {
  activeWorkspace.value = 'contacts'
  mobileDrawerOpen.value = false
}

function openEmailFromHub(payload: { emailId: string; accountId: string }) {
  activeWorkspace.value = 'mail'
  selectLabel(null)
  mailboxView.value = 'all'
  // 必须带上 accountId：附件可能属于其它邮箱，只设 emailId 会被列表 watcher 改写成第一封。
  selectEmailById(payload.emailId, payload.accountId)
  if (typeof window !== 'undefined' && window.innerWidth < 1024) {
    mobilePane.value = 'detail'
    pushOverlayHistory('detail')
  }
}

function filterMailboxBySender(emailAddress: string) {
  activeWorkspace.value = 'mail'
  selectLabel(null)
  mailboxView.value = 'all'
  advancedFilters.value.from = emailAddress
  mobilePane.value = 'list'
}

async function openEmail(email: Parameters<typeof selectEmail>[0]) {
  if (mobilePane.value !== 'detail') {
    savedListScrollTop = mailListRef.value?.getScrollTop?.() ?? 0
    mobilePane.value = 'detail'
    pushOverlayHistory('detail')
  }
  await selectEmail(email)
}

function searchAllOriginals(){
  activeWorkspace.value='mail'
  mailboxView.value='all'
  selectedFolder.value='all'
  selectLabel(null)
  mobilePane.value='list'
}
function openReceiptOriginal(id:string) {
  if (!/^[a-f0-9]{32}~[a-f0-9]{32}~sent$/.test(id)||!accounts.value.some(a=>a.id===id.split('~')[0]&&a.access?.canRead===true)) return
  selectEmailById(id,id.split('~')[0]!)
  if(mobilePane.value!=='detail'){savedListScrollTop=mailListRef.value?.getScrollTop?.()??0;mobilePane.value='detail';pushOverlayHistory('detail')}
}
function backToList() {
  closeOverlayWithHistory('detail', () => {
    mobilePane.value = 'list'
    restoreListScrollPosition()
  })
}

async function handleDeleteSelectedEmail() {
  const email = selectedEmail.value
  if (!detailVerified.value || !email) return
  const confirmed = await confirmDialog({
    title: '删除邮件',
    description: `确定删除「${email.subject || '(无主题)'}」吗？`,
    confirmText: '确认删除',
    cancelText: '取消',
    variant: 'destructive',
  })
  if (!confirmed || !detailVerified.value || selectedEmail.value?.id!==email.id) return
  await updateSelectedEmail({ isDeleted: true })
  showToast('邮件已删除')
  if (mobilePane.value === 'detail') {
    backToList()
  }
}

async function handlePullRefresh() {
  await syncAllMailboxes()
  if(operationNotice.value)showToast(operationNotice.value)
}

function openAiReview() {
  aiDigestRequest.value = {
    mode: 'review',
    accountId: mailboxView.value === 'history' ? selectedAccountId.value : null,
    range: 'week',
  }
  showAiDigestModal.value = true
}

function openAiDigestSelection() {
  const ids = [...selectedBatchEmailIds.value]
  if (!ids.length) return
  aiDigestRequest.value = {
    mode: 'selection',
    emailIds: ids,
    title: `多封邮件要点整理（${ids.length} 封）`,
  }
  showAiDigestModal.value = true
}

function openAiDigestSender(payload: { fromAddress: string; fromName: string | null }) {
  aiDigestRequest.value = {
    mode: 'sender',
    fromExact: payload.fromAddress,
    accountId: mailboxView.value === 'history' ? selectedAccountId.value : null,
    title: `与 ${payload.fromName || payload.fromAddress} 的往来整理`,
  }
  showAiDigestModal.value = true
}

function draftFromAiMarkdown(payload: { subject: string; bodyText: string }) {
  try {
    sessionStorage.setItem(scopeStorageKey('koi-ai-draft'), JSON.stringify(payload))
  } catch {}
  void router.push({
    name: 'compose',
    query: {
      ...(selectedAccountId.value ? { accountId: selectedAccountId.value } : {}),
      aiDraft: '1',
      returnTo: router.currentRoute.value.fullPath,
    },
  })
}

function stepEmail(delta: number) {
  const list = visibleEmails.value
  if (!list.length) return
  const index = list.findIndex((item) => item.id === selectedEmailId.value)
  const nextIndex = index === -1 ? 0 : Math.max(0, Math.min(list.length - 1, index + delta))
  const target = list[nextIndex]
  if (target) {
    void openEmail(target)
  }
}

async function handleQuickReply(bodyText: string,sourceId:string,confirmedRecipient:string): Promise<boolean> {
  const email=selectedEmail.value
  if(!email||email.id!==sourceId||selectedEmailId.value!==sourceId||!detailVerified.value||detailPending.value||!bodyText.trim()||activeMailAccount.value?.access?.canSend!==true)return false
  const target='bylReplyTarget' in email?email.bylReplyTarget:null
  if(!target||target!==confirmedRecipient){showToast('原件回复地址无法核实，请人工核对。');return false}
  const stillCurrent=()=>selectedEmailId.value===sourceId&&selectedEmail.value?.id===sourceId&&detailVerified.value&&activeMailAccount.value?.id===email.accountId&&activeMailAccount.value?.access?.canSend===true
  const subject=/^re:/i.test(email.subject||'')?email.subject:`Re: ${email.subject||'(无主题)'}`
  type Draft={id:string,revision:number,sendState:string,to?:string,cc?:string,bcc?:string,bodyText?:string,bodyHtml?:string,quoteHtml?:string,quoteText?:string,includeSignature?:boolean,kind?:'compose'|'reply'|'forward',sourceNativeId?:string}
  try{
    const existing=await $fetch<{drafts:Draft[]}>('/api/drafts')
    let draft=existing.drafts.find(d=>d.sourceNativeId===email.id&&(d.kind??'reply')==='reply')
    if(!stillCurrent())return false
    if(draft&&hasAdditionalReplyRecipients(draft,target)){showToast('已有多收件人或密送草稿，请在完整编辑器核对；快捷回复不会覆盖或发送。');return false}
    if(draft&&draft.sendState!=='draft'){
      const res=await $fetch<{draft:Draft}>('/api/drafts/'+draft.id+'/recover',{method:'POST',body:{}})
      showToast(res.draft.sendState==='accepted'?'SMTP 已受理（不代表已送达）':'原发送结果待核实，没有重复提交。')
      return res.draft.sendState==='accepted'
    }
    const payload={accountId:email.accountId,sourceNativeId:email.id,kind:'reply',to:target,subject,bodyText:bodyText.trim(),bodyHtml:draft?.bodyText===bodyText.trim()?draft.bodyHtml||'':'',quoteHtml:draft?.quoteHtml||'',quoteText:draft?.quoteText||'',includeSignature:draft?.includeSignature===true,revision:draft?.revision}
    const saved=await $fetch<{draft:Draft}>(draft?'/api/drafts/'+draft.id:'/api/drafts',{method:draft?'PATCH':'POST',body:payload})
    draft=saved.draft
    if(draft.bodyText!==bodyText.trim()||(draft.kind??'reply')!=='reply'||draft.sourceNativeId!==sourceId){showToast('已存在另一份草稿，请打开完整编辑器核对。');return false}
    if(!stillCurrent()){showToast('原件已切换，仅保留草稿，未发送。');return false}
    const res=await $fetch<{draft:Draft}>('/api/drafts/'+draft.id+'/send',{method:'POST',body:{revision:draft.revision}})
    showToast(res.draft.sendState==='accepted'?'SMTP 已受理（不代表已送达）':res.draft.sendState==='failed'?'原发送明确失败，草稿已保留。':'发送结果待核实，禁止重复提交。')
    return res.draft.sendState==='accepted'
  }catch(error){showToast('发送结果待核实：'+getErrorMessage(error));return false}
}

function handleKeydown(event: KeyboardEvent) {
  if (event.key === 'Escape') {
    if (showSettingsModal.value) {
      closeSettings()
      return
    }
    if (mobileDrawerOpen.value) {
      closeMobileDrawer()
      return
    }
    return
  }

  if ((event.metaKey || event.ctrlKey) && event.altKey && event.key.toLowerCase() === 'a') {
    event.preventDefault()
    openContactsCenter()
    return
  }

  if ((event.metaKey || event.ctrlKey) && event.key === ',') {
    event.preventDefault()
    if (showSettingsModal.value) closeSettings()
    else openSettings()
    return
  }

  if (showSettingsModal.value || event.isComposing || event.keyCode === 229) return

  const target = event.target as HTMLElement | null
  const tag = target?.tagName
  if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || target?.isContentEditable) {
    return
  }

  if (event.key === '[') {
    event.preventDefault()
    toggleSidebar()
  } else if (event.key === 'j' || event.key === 'J') {
    stepEmail(1)
  } else if (event.key === 'k' || event.key === 'K') {
    stepEmail(-1)
  } else if (event.key === 'c' || event.key === 'C') {
    event.preventDefault()
    openComposeDialog()
  } else if (event.key === 'r' || event.key === 'R') {
    event.preventDefault()
    mailDetailRef.value?.focusReply?.()
  } else if (event.key === 's' || event.key === 'S') {
    if(detailVerified.value)void toggleFlag()
  } else if (event.key === 'u' || event.key === 'U') {
    if(detailVerified.value)void markUnread()
  } else if (event.key === 'e' || event.key === 'E') {
    if(detailVerified.value)void archiveEmail()
  } else if (event.key === '/') {
    event.preventDefault()
    mailListRef.value?.focusSearch?.()
  }
}

onMounted(() => {
  try {
    sidebarCollapsed.value = localStorage.getItem(scopeStorageKey('koi:sidebar-collapsed')) === '1'
  } catch {}
  window.addEventListener('keydown', handleKeydown)
  window.addEventListener('popstate', handlePopstate)
  window.setTimeout(() => {
    void loadSettingsPanel().catch(() => undefined)
  }, 800)
})

onBeforeUnmount(() => {
  window.removeEventListener('keydown', handleKeydown)
  window.removeEventListener('popstate', handlePopstate)
})
</script>

<template>
  <div class="koi-canvas relative flex h-dvh w-full overflow-x-auto overflow-y-hidden text-foreground lg:py-2.5 lg:pr-2.5">
    <!-- Mobile Drawer Backdrop -->
    <div
      v-if="mobileDrawerOpen"
      class="fixed inset-0 z-40 bg-black/30 backdrop-blur-[4px] transition-opacity lg:hidden"
      @click="closeMobileDrawer"
    />

    <!-- 1. Collapsible Desktop Sidebar / Mobile Slide-Over Drawer -->
    <MailSidebar
      :style="businessSource && showBusinessPanel && businessDesktop && businessCompact && !sidebarCollapsed ? {width: '176px'} : undefined"
      v-model:selected-account-id="selectedAccountId"
      v-model:mailbox-view="mailboxView"
      :accounts="accounts"
      :accounts-pending="accountsPending"
      :accounts-error="Boolean(accountsError)"
      :support-archive-busy="supportArchiveBusy"
      @retry-accounts="refreshAccounts().catch(() => undefined)"
      :selected-account="selectedAccount"
      :total-unread="totalUnread"
      :starred-count="starredCount"
      :is-syncing="isSyncing" :sync-status="syncStatus"
      :is-dark="isDark"
      :collapsed="sidebarCollapsed"
      :mobile-open="mobileDrawerOpen"
      :user-labels="userLabels"
      :selected-label="selectedLabel"
      :active-workspace="activeWorkspace"
      @sync-all="handlePullRefresh"
      @compose="openComposeDialog"
      @toggle-dark="toggleDark"
      @toggle-collapse="toggleSidebar"
      @open-settings="openSettings"
      @open-account-diagnostics="openAccountDiagnostics"
      @add-account="openAddAccountModal"
      @close-navigation="closeMobileDrawer"
      @select-view="handleSidebarSelectView"
      @open-ai-review="openAiReview"
      @open-today="openTodayCenter"
      @open-attachments="openAttachmentsCenter"
      @open-contacts="openContactsCenter"
      @select-label="handleSelectLabel"
      @create-label="handleCreateLabel"
      @delete-label="handleDeleteLabel"
    />

    <!-- 2. Workspace Hub Views OR Email Stream + Reading Sheet -->
    <div v-if="activeWorkspace === 'today'" class="relative flex min-w-0 flex-1 overflow-hidden">
      <TodayCenter
        @open-navigation="openMobileDrawer"
        @open-email="openEmailFromHub"
        @draft-from-markdown="draftFromAiMarkdown"
      />
    </div>

    <div v-else-if="activeWorkspace === 'attachments'" class="relative flex min-w-0 flex-1 overflow-hidden">
      <AttachmentsCenter
        :accounts="accounts"
        @open-navigation="openMobileDrawer"
        @open-email="openEmailFromHub"
      />
    </div>

    <div v-else-if="activeWorkspace === 'contacts'" class="relative flex min-w-0 flex-1 overflow-hidden">
      <BylSharedContacts :can-compose="accounts.some(a=>a.access?.canSend)" @open-navigation="openMobileDrawer" />
    </div>

    <div v-else class="relative flex min-w-0 flex-1 overflow-hidden lg:gap-2.5">
      <div :class="mobilePane === 'list' ? 'flex min-w-0 flex-1 lg:flex-none' : 'hidden lg:flex'">
        <MailList
          ref="mailListRef"
          :style="businessSource && showBusinessPanel && businessDesktop ? {width: businessCompact ? '208px' : 'clamp(245px, 22vw, 330px)'} : undefined"
          v-model:selected-folder="selectedFolder"
          v-model:search-input="searchInput"
          v-model:advanced-filters="advancedFilters"
          v-model:agent-queue-filters="agentQueueFilters"
          :accounts="accounts"
          :view-title="viewTitle"
          :partial-support-list="partialSupportList"
          :mailbox-view="mailboxView"
          :folders="folders"
          :dedicated-agent-accounts="dedicatedAgentAccounts"
          :visible-emails="visibleEmails"
          :selected-email-id="selectedEmailId"
          :selected-account-id="selectedAccountId"
          :selected-batch-email-ids="selectedBatchEmailIds"
          :accounts-pending="accountsPending"
          :emails-pending="emailsPending"
          :has-more-emails="hasMoreEmails"
          :loaded-email-cap-reached="loadedEmailCapReached"
          :is-loading-more-emails="isLoadingMoreEmails"
          :is-marking-all-read="isMarkingAllRead"
          :is-syncing="isSyncing"
          :is-refreshing-boot-cache="isRefreshingBootCache"
          :sidebar-collapsed="sidebarCollapsed"
          :group-by-sender="groupBySender"
          :selected-sender-address="selectedSenderAddress"
          :sender-groups="senderGroups"
          :sender-groups-pending="senderGroupsPending"
          @select-email="openEmail"
          @open-receipt-original="openReceiptOriginal"
          @search-all-originals="searchAllOriginals"
          @toggle-batch-email="toggleBatchEmail"
          @clear-batch-selection="clearBatchSelection"
          @batch-operation="runBatchOperation"
          @batch-ticket-operation="runBatchTicketOperation"
          @assign-to-agent-mailbox="assignSelectedToAgentMailbox"
          @email-operation="runEmailOperation"
          @reset-filters="resetAdvancedFilters"
          @open-navigation="openMobileDrawer"
          @expand-sidebar="toggleSidebar"
          @compose="openComposeDialog"
          @toggle-group-by-sender="groupBySender = !groupBySender"
          @select-sender="selectedSenderAddress = $event"
          @ai-digest-selection="openAiDigestSelection"
          @ai-digest-sender="openAiDigestSender"
          @load-more="loadMoreEmails"
          @mark-all-read="handleMarkAllRead"
          @pull-refresh="handlePullRefresh"
        />
      </div>

      <div :class="mobilePane === 'detail' ? 'flex min-w-0 flex-1 flex-col' : 'hidden lg:flex lg:min-w-0 lg:flex-1 lg:flex-col'">
        <MailDetail
          ref="mailDetailRef"
          :selected-email="selectedEmail"
          :ticket-history="selectedTicketHistory"
          :selected-account="activeMailAccount"
          :detail-pending="detailPending" :detail-verified="detailVerified" :detail-error="!!detailError" :cached-body-preview="cachedBodyPreview"
          :business-available="!!businessSource"
          :business-expanded="showBusinessPanel"
          @toggle-business="showBusinessPanel ? collapseBusiness() : expandBusiness()"
          :email-body-html="emailBodyHtml"
          :has-remote-images="selectedEmailHasRemoteImages"
          :loads-remote-images="selectedEmailLoadsRemoteImages"
          :on-quick-reply="handleQuickReply"
          :user-labels="userLabels"
          @toggle-flag="toggleFlag"
          @mark-unread="markUnread"
          @reply="replyToSelectedEmail"
          @archive="archiveEmail"
          @delete="handleDeleteSelectedEmail"
          @load-remote-images="loadRemoteImagesForSelectedEmail"
          @always-load-remote-images="alwaysLoadRemoteImagesForSelectedEmail"
          @select-related-email="selectEmail"
          @refresh-business="refreshDetail()"
          @update-ticket="updateSelectedTicket"
          @back-to-list="backToList"
          @step-prev="stepEmail(-1)"
          @step-next="stepEmail(1)"
          @toggle-label="handleToggleEmailLabel"
          @create-label="handleCreateLabel"
          @filter-by-sender="filterMailboxBySender"
        />
      </div>
      <aside v-if="businessSource" v-show="showBusinessPanel" :class="businessDesktop ? businessCompact ? 'static w-[240px] shrink-0 rounded-2xl' : 'static w-[290px] shrink-0 rounded-2xl 2xl:w-[338px]' : 'fixed inset-0 z-40'" class="flex min-w-0 flex-col overflow-hidden bg-[var(--koi-sheet)]" aria-label="ERP 关联业务">
        <header class="flex shrink-0 items-center justify-between border-b border-border/60 px-4 py-3 text-sm font-medium">
          ERP 关联业务 <button v-if="!businessDesktop" class="rounded-lg border border-border px-3 py-1.5 text-xs" type="button" aria-label="返回邮件" @click="collapseBusiness">返回邮件</button>
        </header>
        <div class="min-h-0 flex-1 overflow-y-auto overflow-x-hidden p-3">
          <BylBusinessPanel :key="businessSource.id" :source="businessSource"  :disabled="!detailVerified || detailPending" @changed="refreshDetail()" />
        </div>
      </aside>
    </div>

    <!-- 4. Floating Crafted Preferences Modal -->
    <div
      v-if="showSettingsModal"
      class="fixed inset-0 z-50 flex items-center justify-center bg-black/30 p-0 backdrop-blur-[8px] lg:p-6"
      @click.self="closeSettings"
    >
      <div class="h-dvh w-full overflow-hidden bg-[var(--koi-sheet)] lg:h-[660px] lg:max-h-[calc(100dvh/var(--koi-font-scale,1)-48px)] lg:w-[960px] lg:max-w-full lg:rounded-[18px] lg:shadow-[var(--koi-shadow-modal)]">
        <LazySettingsPanel
          embedded
          :initial-accounts="accounts"
          :initial-account-id="settingsInitialAccountId ?? selectedAccountId"
          :initial-account-view="settingsInitialAccountView"
          :initial-account-tab="settingsInitialAccountTab"
          @accounts-changed="refreshMailboxState"
          @close="closeSettings"
        />
      </div>
    </div>

    <!-- 5. AI Multi-Email Digest & Work Review Modal -->
    <AiDigestModal
      :open="showAiDigestModal"
      :request="aiDigestRequest"
      @close="showAiDigestModal = false"
      @draft-from-markdown="draftFromAiMarkdown"
    />
  </div>
</template>
