import { useDebounceFn } from '@vueuse/core'
import { computed, ref, watch, onMounted, onBeforeUnmount } from 'vue'
import { onBeforeRouteLeave } from 'vue-router'
import { formatEmailDate, getErrorMessage } from '~/composables/useMailFormatters'
import {
  classifyAttachmentRisk,
  clearComposeRecoverySnapshot,
  createAttachmentClientId,
  createEmptyCompose,
  createRecoveryConflict,
  findRecoveryServerDraft,
  formatDuration,
  formatTime,
  formatUploadSpeed,
  getAttachmentRetryKey,
  hasComposeContent,
  isRecoveredComposeEquivalentToDraft,
  mapStoredAttachmentToCompose,
  readComposeRecoverySnapshot,
  runLimitedAttachmentUploads,
  sanitizeRecoveredCompose,
  textToHtml,
  uploadAttachmentFile,
  validateAttachmentFile,
  writeComposeRecoverySnapshot,
  type ComposeRecoveryConflict,
  type ComposeRecoverySnapshot,
  type UploadProgressSnapshot,
} from './compose-utils'
import type {
  AccountsResponse,
  ContactItem,
  ContactsResponse,
  ComposeState,
  DraftMessageItem,
  DraftMessagesResponse,
  EmailDetailResponse,
  MailSignatureItem,
  MailTemplateItem,
  SignaturesResponse,
  SentMessageItem,
  SentMessagesResponse,
  TemplatesResponse,
} from '~/types/mail'

export type SentMessageFilters = {
  status: 'all' | 'sent' | 'sent-local' | 'error'
  hasAttachment: 'all' | 'true' | 'false'
  hasPdf: 'all' | 'true' | 'false'
  q: string
}

export function useCompose() {
  const route = useRoute()
  const router = useRouter()

  const composeAccountId = ref<string | null>(typeof route.query.accountId === 'string' ? route.query.accountId : null)
  const selectedAccountId = ref<string | null>(typeof route.query.accountId === 'string' ? route.query.accountId : null)
  const operationNotice = ref('')
  const isSending = ref(false)
  const isSavingDraft = ref(false)
  const draftSaveStatus = ref<'idle' | 'pending' | 'saving' | 'saved' | 'error' | 'blocked'>('idle')
  const draftSaveError = ref('')
  const lastDraftSavedAt = ref<string | null>(null)
  const deletingDraftId = ref<string | null>(null)
  const retryingSentMessageId = ref<string | null>(null)
  const sentFilters = ref<SentMessageFilters>({
    status: 'all',
    hasAttachment: 'all',
    hasPdf: 'all',
    q: '',
  })
  const initializedQueryKey = ref('')
  const appliedDefaultSignatureKey = ref('')
  const compose = ref<ComposeState>(createEmptyCompose())
  let lastSavedContent = ''
  const fingerprint = () => JSON.stringify([composeAccountId.value,compose.value.sourceNativeId,compose.value.to,compose.value.subject,compose.value.bodyText,compose.value.bodyHtml,compose.value.includeSignature])
  const pendingRecoverySnapshot = ref<ComposeRecoverySnapshot | null>(null)
  const recoveryConflict = ref<ComposeRecoveryConflict | null>(null)
  const retryableAttachmentFiles = new Map<string, File>()
  const restoredRecoverySnapshot = readComposeRecoverySnapshot()
  if (false) {
  } else if (restoredRecoverySnapshot && !route.query.draftId && !route.query.replyTo) {
    composeAccountId.value = restoredRecoverySnapshot.composeAccountId
    selectedAccountId.value = restoredRecoverySnapshot.selectedAccountId
    pendingRecoverySnapshot.value = restoredRecoverySnapshot
    appliedDefaultSignatureKey.value = 'recovered'
  }

  const accountsFetch = useFetch<AccountsResponse>('/api/accounts', {
    default: () => ({ accounts: [] }),
  })
  const sentMessagesFetch = useFetch<SentMessagesResponse>('/api/sent', {
    query: computed(() => ({
      accountId: selectedAccountId.value ?? undefined,
      status: sentFilters.value.status,
      hasAttachment: sentFilters.value.hasAttachment === 'all' ? undefined : sentFilters.value.hasAttachment,
      hasPdf: sentFilters.value.hasPdf === 'all' ? undefined : sentFilters.value.hasPdf,
      q: sentFilters.value.q.trim() || undefined,
      take: 20,
    })),
    watch: [selectedAccountId, sentFilters],
    default: () => ({ messages: [] }),
  })
  const draftMessagesFetch = useFetch<DraftMessagesResponse>('/api/drafts', {
    query: computed(() => ({
      accountId: selectedAccountId.value ?? undefined,
    })),
    watch: [selectedAccountId],
    default: () => ({ drafts: [] }),
  })
  const contactsFetch = useFetch<ContactsResponse>('/api/contacts', {
    query: { take: 100 },
    default: () => ({ contacts: [] }),
  })
  const signaturesFetch = useFetch<SignaturesResponse>('/api/signatures', {
    default: () => ({ signatures: [] }),
  })
  const templatesFetch = useFetch<TemplatesResponse>('/api/templates', {
    default: () => ({ templates: [] }),
  })
  const [
    { data: accountsData, refresh: refreshAccounts },
    { data: sentMessagesData, refresh: refreshSentMessages },
    { data: draftMessagesData, refresh: refreshDraftMessages },
    { data: contactsData, refresh: refreshContacts },
    { data: signaturesData, refresh: refreshSignatures },
    { data: templatesData, refresh: refreshTemplates },
  ] = [accountsFetch, sentMessagesFetch, draftMessagesFetch, contactsFetch, signaturesFetch, templatesFetch]

  const accounts = computed(() => accountsData.value?.accounts ?? [])
  const composeAccount = computed(() => accounts.value.find((account) => account.id === composeAccountId.value) ?? null)
  const sentMessages = computed(() => sentMessagesData.value?.messages ?? [])
  const draftMessages = computed(() => draftMessagesData.value?.drafts.filter(d=>d.sendState!=='accepted').slice(0,10)??[])
  const contacts = computed(() => contactsData.value?.contacts ?? [])
  const signatures = computed(() => signaturesData.value?.signatures ?? [])
  const templates = computed(() => templatesData.value?.templates ?? [])
  const draftSaveLabel = computed(() => {
    if (draftSaveStatus.value === 'saving') return '正在保存'
    if (draftSaveStatus.value === 'pending') return '等待自动保存'
    if (draftSaveStatus.value === 'saved') return lastDraftSavedAt.value ? `已自动保存 ${formatTime(lastDraftSavedAt.value)}` : '已自动保存'
    if (draftSaveStatus.value === 'error') return draftSaveError.value ? `保存失败：${draftSaveError.value}` : '保存失败'
    if (draftSaveStatus.value === 'blocked') return draftSaveError.value || '等待附件上传完成'
    return '尚未保存'
  })
  const defaultSignature = computed(() => {
    const accountId = composeAccountId.value
    return signatures.value.find((signature) => signature.isDefault && signature.accountId === accountId)
      ?? signatures.value.find((signature) => signature.isDefault && !signature.accountId)
      ?? null
  })

  if (import.meta.client) {
    $fetch('/api/contacts/import-history', { method: 'POST' })
      .then(() => refreshContacts())
      .catch(() => undefined)
  }

  watch(
    accounts,
    (list) => {
      if (!list.length) {
        composeAccountId.value = null
        selectedAccountId.value = null
        return
      }

      if (!composeAccountId.value || !list.some((account) => account.id === composeAccountId.value)) {
        composeAccountId.value = selectedAccountId.value ?? list[0].id
      }
      if (!selectedAccountId.value || !list.some((account) => account.id === selectedAccountId.value)) {
        selectedAccountId.value = composeAccountId.value ?? list[0].id
      }
    },
    { immediate: true },
  )

  watch(composeAccountId, (accountId) => {
    if (accountId) {
      selectedAccountId.value = accountId
    }
    applyDefaultSignature()
  })

  watch(signatures, () => applyDefaultSignature())

  async function initializeFromQuery() {
    const draftId = typeof route.query.draftId === 'string' ? route.query.draftId : ''
    const replyTo = typeof route.query.replyTo === 'string' ? route.query.replyTo : ''
    const queryKey = draftId ? `draft:${draftId}` : replyTo ? `reply:${replyTo}` : ''

    if (!queryKey || initializedQueryKey.value === queryKey) {
      return
    }

    if (draftId) {
      let draft:DraftMessageItem|undefined
      try{draft=(await $fetch<{draft:DraftMessageItem}>('/api/drafts/'+draftId)).draft}catch{draft=undefined}
      if (draft) {
        loadDraft(draft, false)
        initializedQueryKey.value = queryKey
      }
      return
    }

    try {
      const response = await $fetch<EmailDetailResponse>(`/api/emails/${replyTo}`)
      const email = response.email
      const subject = email.subject.toLowerCase().startsWith('re:')
        ? email.subject
        : `Re: ${email.subject}`

      let initialReplyText = ''
      const freshDrafts=await $fetch<DraftMessagesResponse>('/api/drafts')
      const serverDraft=(freshDrafts.drafts??[]).find(d=>d.sourceNativeId===email.id)
      if(serverDraft){loadDraft(serverDraft,false);initializedQueryKey.value=queryKey;return}

      const rawOriginalText = email.bodyText?.trim()
        ? email.bodyText
        : email.bodyHtml?.trim()
          ? stripHtmlToPlainText(email.bodyHtml)
          : (email.snippet || '')

      const cleanedQuoteText = rawOriginalText
        .replace(/\r\n?/g, '\n')
        .replace(/\[https?:\/\/[^\]]+\](https?:\/\/\S+)/gi, '$1')
        .replace(/^[ \t]*[-_=]{6,}[ \t]*$/gm, '')
        .replace(/\n{3,}/g, '\n\n')
        .trim()
      const quotedBodyText = cleanedQuoteText
        ? cleanedQuoteText.split('\n').map((line) => (line.trim() ? `> ${line}` : '>')).join('\n')
        : ''

      const replyBodyText = initialReplyText
        ? (quotedBodyText ? `${initialReplyText}\n\n${quotedBodyText}` : initialReplyText)
        : (quotedBodyText ? `\n\n${quotedBodyText}` : '')

      const replyBodyHtml = initialReplyText
        ? `${textToHtml(initialReplyText)}${cleanedQuoteText ? `<p></p><hr><blockquote>${textToHtml(cleanedQuoteText)}</blockquote>` : ''}`
        : (cleanedQuoteText ? `<p></p><p></p><hr><blockquote>${textToHtml(cleanedQuoteText)}</blockquote>` : '')

      composeAccountId.value = email.accountId
      selectedAccountId.value = email.accountId
      compose.value = {
        draftId: '',
        sourceNativeId: email.id,
        to: email.bylReplyTarget || '',
        cc: '',
        bcc: '',
        subject,
        bodyText: replyBodyText,
        bodyHtml: replyBodyHtml,
        attachments: [],
        inReplyTo: email.messageId,
        references: email.messageId ? [email.messageId] : [],
      }
      initializedQueryKey.value = queryKey
      appliedDefaultSignatureKey.value = ''
    } catch (error) {
      operationNotice.value = `加载回复邮件失败：${getErrorMessage(error)}`
    }
  }

  watch(draftMessagesData, () => {
    void initializeFromQuery()
    resolvePendingRecoverySnapshot()
  }, { immediate: true })

  function clearCompose() {
    compose.value = createEmptyCompose()
    retryableAttachmentFiles.clear()
    initializedQueryKey.value = ''
    appliedDefaultSignatureKey.value = ''
    clearComposeRecoverySnapshot()
    applyDefaultSignature()
    void router.replace({ query: composeAccountId.value ? { accountId: composeAccountId.value } : {} })
  }

  function loadDraft(message: DraftMessageItem, updateRoute = true) {
    pendingRecoverySnapshot.value = null
    recoveryConflict.value = null
    composeAccountId.value = message.accountId
    selectedAccountId.value = message.accountId
    compose.value = {
      draftId: message.id,
      sourceNativeId: message.sourceNativeId,
      revision: message.revision,
      sendState: message.sendState,
      includeSignature: message.includeSignature,
      to: message.to ?? '',
      cc: message.cc ?? '',
      bcc: message.bcc ?? '',
      subject: message.subject ?? '',
      bodyText: message.bodyText ?? '',
      bodyHtml: message.bodyHtml || textToHtml(message.bodyText||''),
      attachments: message.attachments?.map(mapStoredAttachmentToCompose) ?? [],
      inReplyTo: undefined,
      references: [],
    }
    lastSavedContent=fingerprint()
    retryableAttachmentFiles.clear()
    operationNotice.value = '草稿已载入'
    appliedDefaultSignatureKey.value = ''
    lastDraftSavedAt.value = message.updatedAt
    draftSaveStatus.value = 'saved'
    draftSaveError.value = ''
    if (updateRoute) {
      initializedQueryKey.value = `draft:${message.id}`
      void router.replace({ query: { draftId: message.id } })
    }
  }

  async function saveDraft(options: { silent?: boolean, updateRoute?: boolean } = {}) {
    const accountId = composeAccountId.value || selectedAccountId.value
    if (!accountId || composeAccount.value?.access?.canSend!==true) return
    if(compose.value.sendState && compose.value.sendState!=='draft')return
    if(compose.value.draftId && fingerprint()===lastSavedContent){draftSaveStatus.value='saved';return}

    if (hasPendingAttachments()) {
      draftSaveStatus.value = 'blocked'
      draftSaveError.value = '附件仍在上传或扫描，稍后自动保存'
      if (!options.silent) {
        operationNotice.value = '附件仍在上传或扫描，稍后再保存草稿'
      }
      return
    }

    const hasContent = compose.value.to || compose.value.cc || compose.value.bcc || compose.value.subject || compose.value.bodyText || compose.value.bodyHtml || compose.value.attachments.length
    if (!hasContent) {
      draftSaveStatus.value = 'idle'
      draftSaveError.value = ''
      if (!options.silent) {
        operationNotice.value = '草稿为空'
      }
      return
    }

    draftSaveStatus.value = 'saving'
    draftSaveError.value = ''
    if (!options.silent) {
      isSavingDraft.value = true
    }
    try {
      const payload = {
        accountId,
        sourceNativeId: compose.value.sourceNativeId || null,
        revision: compose.value.revision,
        includeSignature: compose.value.includeSignature===true,
        to: compose.value.to,
        cc: compose.value.cc,
        bcc: compose.value.bcc,
        subject: compose.value.subject,
        bodyText: compose.value.bodyText,
        bodyHtml: compose.value.bodyHtml,
        draftAttachmentIds: compose.value.attachments
          .filter((attachment) => attachment.id && !attachment.contentBase64 && attachment.status === 'saved')
          .map((attachment) => attachment.id),
        attachments: compose.value.attachments
          .filter((attachment) => attachment.contentBase64)
          .map((attachment) => ({
            filename: attachment.filename,
            contentType: attachment.contentType,
            size: attachment.size,
            contentBase64: attachment.contentBase64,
          })),
      }
      const savedFingerprint=fingerprint()
      const response = compose.value.draftId
        ? await $fetch<{ draft: DraftMessageItem }>(`/api/drafts/${compose.value.draftId}`, {
            method: 'PATCH',
            body: payload,
          })
        : await $fetch<{ draft: DraftMessageItem }>('/api/drafts', {
            method: 'POST',
            body: payload,
      })

      compose.value.draftId = response.draft.id
      compose.value.revision = response.draft.revision
      compose.value.sendState = response.draft.sendState
      lastSavedContent=savedFingerprint
      compose.value.attachments = response.draft.attachments?.map(mapStoredAttachmentToCompose) ?? []
      if (!options.silent) {
        operationNotice.value = '草稿已保存'
      }
      await refreshDraftMessages()
      initializedQueryKey.value = `draft:${response.draft.id}`
      if (options.updateRoute !== false) {
        void router.replace({ query: { draftId: response.draft.id } })
      }
      lastDraftSavedAt.value = new Date().toISOString()
      draftSaveStatus.value = 'saved'
      draftSaveError.value = ''
    } catch (error) {
      draftSaveStatus.value = 'error'
      draftSaveError.value = getErrorMessage(error)
      if (!options.silent) {
        operationNotice.value = `保存草稿失败：${getErrorMessage(error)}`
      }
    } finally {
      if (!options.silent) {
        isSavingDraft.value = false
      }
    }
  }

  async function sendMessage() {
    const accountId = composeAccountId.value || selectedAccountId.value
    if (!accountId || !compose.value.to || !compose.value.subject || (!compose.value.bodyText && !compose.value.bodyHtml)) return
    if (compose.value.cc || compose.value.bcc || compose.value.attachments.length || compose.value.scheduledAt || compose.value.followUpAt) {
      operationNotice.value='该发件身份不允许抄送、密送、附件或计划发信。'
      return
    }
    if(isSending.value || draftSaveStatus.value==='saving') return
    isSending.value=true
    try {
      if (compose.value.sendState==='draft'||!compose.value.sendState) {
        await saveDraft({updateRoute:false})
        if(draftSaveStatus.value!=='saved'||!compose.value.draftId||compose.value.revision===undefined)throw new Error('草稿尚未确认保存')
      }
      const id=compose.value.draftId
      if(!id)throw new Error('未找到原发送草稿')
      const state=compose.value.sendState
      const response = state==='pending'||state==='uncertain'
        ? await $fetch<{draft:DraftMessageItem}>('/api/drafts/'+id+'/recover',{method:'POST',body:{}})
        : await $fetch<{draft:DraftMessageItem}>('/api/drafts/'+id+'/send',{method:'POST',body:{revision:compose.value.revision}})
      compose.value.sendState=response.draft.sendState
      compose.value.revision=response.draft.revision
      if(response.draft.sendState==='accepted'){
        operationNotice.value='SMTP 已受理（不代表已送达），无需重发。'
        clearCompose()
      }else if(response.draft.sendState==='failed'){
        operationNotice.value='原操作明确失败。保留草稿；请明确确认后创建新发送操作。'
      }else{
        operationNotice.value='发送结果尚未确认。再次操作仅核对原编号，禁止重复提交。'
      }
      await refreshDraftMessages()
    }catch(error){operationNotice.value='发送结果待核实，请保留原草稿并核对。'+getErrorMessage(error)}
    finally{isSending.value=false}
  }

  async function deleteDraft(message: DraftMessageItem) {
    deletingDraftId.value = message.id
    const previousDrafts = draftMessagesData.value
    if (previousDrafts?.drafts) {
      draftMessagesData.value = {
        ...previousDrafts,
        drafts: previousDrafts.drafts.filter((item) => item.id !== message.id),
      }
    }
    try {
      await $fetch(`/api/drafts/${message.id}`, { method: 'DELETE', body:{ revision:message.revision } })
      if (compose.value.draftId === message.id) {
        clearCompose()
      }
      operationNotice.value = ''
      await nextTick()
      operationNotice.value = '草稿已删除'
      await refreshDraftMessages()
    } catch (error) {
      draftMessagesData.value = previousDrafts
      operationNotice.value = ''
      await nextTick()
      operationNotice.value = `删除草稿失败：${getErrorMessage(error)}`
    } finally {
      deletingDraftId.value = null
    }
  }

  async function retrySentMessage(message: SentMessageItem) {
    retryingSentMessageId.value = message.id
    try {
      const response = await $fetch<{
        message?: SentMessageItem
        result?: { messageId?: string, appendOnly?: boolean, remoteAppend?: { ok: boolean, folder?: string, error?: string } }
        messageId?: string
        appendOnly?: boolean
        remoteAppend?: { ok: boolean, folder?: string, error?: string }
      }>(`/api/sent/${message.id}/retry`, {
        method: 'POST',
      })
      const result = response.result ?? response
      operationNotice.value = result.appendOnly
        ? result.remoteAppend?.ok
          ? `已保存发送副本到 ${result.remoteAppend.folder ?? '已发送'}`
          : `发送副本仍仅保存在本地${result.remoteAppend?.error ? `（${result.remoteAppend.error}）` : ''}`
        : result.remoteAppend?.ok
          ? `邮件已重新发送并保存到 ${result.remoteAppend.folder ?? '已发送'}`
          : `邮件已重新发送；本地发送记录已更新${result.remoteAppend?.error ? `（${result.remoteAppend.error}）` : ''}`
      await refreshSentMessages()
    } catch (error) {
      operationNotice.value = `重试失败：${getErrorMessage(error)}`
      await refreshSentMessages()
    } finally {
      retryingSentMessageId.value = null
    }
  }

  function editSentMessage(message: SentMessageItem) {
    pendingRecoverySnapshot.value = null
    recoveryConflict.value = null
    composeAccountId.value = message.accountId
    selectedAccountId.value = message.accountId
    compose.value = {
      draftId: '',
      to: message.to,
      cc: message.cc ?? '',
      bcc: message.bcc ?? '',
      subject: message.subject,
      bodyText: message.bodyText ?? '',
      bodyHtml: message.bodyHtml || textToHtml(message.bodyText||''),
      attachments: message.attachments?.map(mapStoredAttachmentToCompose) ?? [],
      inReplyTo: undefined,
      references: [],
    }
    retryableAttachmentFiles.clear()
    initializedQueryKey.value = `sent:${message.id}`
    appliedDefaultSignatureKey.value = 'sent-edit'
    operationNotice.value = '已载入发送记录，可修改后重新发送'
    void router.replace({ query: { accountId: message.accountId } })
  }

  async function addAttachments(_files: FileList | File[]) {
    operationNotice.value='当前 Vita 发件身份不允许附件。'
  }

  function removeAttachment(index: number) {
    const [removed] = compose.value.attachments.splice(index, 1)
    if (removed) {
      retryableAttachmentFiles.delete(getAttachmentRetryKey(removed))
    }
  }

  async function replaceAttachment(index: number, file: File) {
    const accountId = composeAccountId.value || selectedAccountId.value
    if (!accountId) {
      operationNotice.value = '请先选择发件邮箱'
      return
    }

    const current = compose.value.attachments[index]
    if (!current) return

    const accepted = compose.value.attachments.filter((item, itemIndex) => itemIndex !== index && item.status !== 'error')
    const currentCount = accepted.length
    const currentTotal = accepted.reduce((total, item) => total + (item.size || 0), 0)
    const validationError = validateAttachmentFile(file, currentCount, currentTotal)
    const replacement = {
      clientId: createAttachmentClientId(),
      filename: file.name || 'attachment',
      contentType: file.type || 'application/octet-stream',
      size: file.size,
      status: validationError ? 'error' as const : 'uploading' as const,
      error: validationError,
      canRetry: Boolean(validationError),
      progress: validationError ? 0 : 1,
      uploadSpeedText: '',
      uploadEtaText: '',
      ...classifyAttachmentRisk(file.name || 'attachment', file.type || 'application/octet-stream'),
    }
    compose.value.attachments[index] = replacement

    if (validationError) {
      retryableAttachmentFiles.set(getAttachmentRetryKey(replacement), file)
      operationNotice.value = validationError
      return
    }

    try {
      const uploaded = await uploadAttachmentFile(accountId, file, (progress) => updateAttachmentUploadProgress(index, progress))
      compose.value.attachments[index] = mapStoredAttachmentToCompose(uploaded)
      retryableAttachmentFiles.delete(getAttachmentRetryKey(current))
      operationNotice.value = `附件 ${uploaded.filename} 已替换`
    } catch (error) {
      compose.value.attachments[index] = {
        ...replacement,
        status: 'error',
        error: getErrorMessage(error),
        canRetry: true,
        uploadSpeedText: '',
        uploadEtaText: '',
      }
      retryableAttachmentFiles.set(getAttachmentRetryKey(compose.value.attachments[index]), file)
      operationNotice.value = `附件替换失败：${getErrorMessage(error)}`
    }
  }

  async function retryAttachment(index: number) {
    const accountId = composeAccountId.value || selectedAccountId.value
    if (!accountId) {
      operationNotice.value = '请先选择发件邮箱'
      return
    }

    const attachment = compose.value.attachments[index]
    if (!attachment || attachment.status !== 'error') {
      return
    }

    const retryKey = getAttachmentRetryKey(attachment)
    const file = retryableAttachmentFiles.get(retryKey)
    if (!file) {
      operationNotice.value = '无法重试该附件，请重新选择文件'
      return
    }

    const accepted = compose.value.attachments.filter((item, itemIndex) => itemIndex !== index && item.status !== 'error')
    const currentCount = accepted.length
    const currentTotal = accepted.reduce((total, item) => total + (item.size || 0), 0)
    const validationError = validateAttachmentFile(file, currentCount, currentTotal)
    if (validationError) {
      compose.value.attachments[index] = {
        ...attachment,
        error: validationError,
        canRetry: true,
      }
      operationNotice.value = validationError
      return
    }

    compose.value.attachments[index] = {
      ...attachment,
      status: 'uploading',
      error: '',
      canRetry: false,
      progress: 1,
      uploadSpeedText: '',
      uploadEtaText: '',
    }

    try {
      const uploaded = await uploadAttachmentFile(accountId, file, (progress) => updateAttachmentUploadProgress(index, progress))
      compose.value.attachments[index] = mapStoredAttachmentToCompose(uploaded)
      retryableAttachmentFiles.delete(retryKey)
      operationNotice.value = `附件 ${uploaded.filename} 已重新上传`
    } catch (error) {
      compose.value.attachments[index] = {
        ...attachment,
        status: 'error',
        error: getErrorMessage(error),
        canRetry: true,
        uploadSpeedText: '',
        uploadEtaText: '',
      }
      retryableAttachmentFiles.set(retryKey, file)
      operationNotice.value = `附件重试失败：${getErrorMessage(error)}`
    }
  }

  function addRecipient(field: 'to' | 'cc' | 'bcc', contact: ContactItem) {
    const current = compose.value[field]
    const addresses = current
      .split(/[,;]/)
      .map((item) => item.trim())
      .filter(Boolean)
    if (addresses.some((address) => address.toLowerCase().includes(contact.email.toLowerCase()))) {
      return
    }

    const label = contact.displayName ? `${contact.displayName} <${contact.email}>` : contact.email
    compose.value[field] = [...addresses, label].join(', ')
  }

  function applyDefaultSignature() {
    if(defaultSignature.value && !compose.value.draftId)compose.value.includeSignature=true
  }
  function insertSignature(signature: MailSignatureItem) {
    if(signature.accountId!==composeAccountId.value)return
    compose.value.includeSignature=true
    operationNotice.value='已选择当前发件签名；发送时由原邮件服务内嵌经校验的签名图。'
  }

  function insertTemplate(template: MailTemplateItem) {
    if (!compose.value.subject && template.subject) {
      compose.value.subject = template.subject
    }
    if (!template.bodyText.trim() && !template.bodyHtml?.trim()) {
      operationNotice.value = template.subject ? '模板主题已填入' : '模板内容为空'
      return
    }
    operationNotice.value = '模板已插入'
  }

  function hasBlockingAttachments() {
    return compose.value.attachments.some((attachment) => !attachment.id || attachment.status === 'queued' || attachment.status === 'uploading' || attachment.status === 'scanning' || attachment.status === 'error' || attachment.status === 'blocked')
  }

  function hasPendingAttachments() {
    return compose.value.attachments.some((attachment) => attachment.status === 'queued' || attachment.status === 'uploading' || attachment.status === 'scanning')
  }

  function updateAttachmentUploadProgress(index: number, snapshot: UploadProgressSnapshot) {
    const attachment = compose.value.attachments[index]
    if (!attachment) return

    compose.value.attachments[index] = {
      ...attachment,
      status: snapshot.progress >= 100 ? 'scanning' : 'uploading',
      progress: Math.min(snapshot.progress, 95),
      uploadSpeedText: snapshot.speedBytesPerSecond > 0 ? formatUploadSpeed(snapshot.speedBytesPerSecond) : '',
      uploadEtaText: snapshot.remainingSeconds === null ? '' : formatDuration(snapshot.remainingSeconds),
    }
  }

  function resolvePendingRecoverySnapshot() {
    const snapshot = pendingRecoverySnapshot.value
    if (!snapshot || route.query.draftId || route.query.replyTo || recoveryConflict.value) {
      return
    }

    if (!hasComposeContent(snapshot.compose)) {
      pendingRecoverySnapshot.value = null
      clearComposeRecoverySnapshot()
      return
    }

    const drafts = draftMessagesData.value?.drafts ?? []
    const serverDraft = findRecoveryServerDraft(snapshot, drafts)
    if (!serverDraft) {
      applyRecoverySnapshot(snapshot, '已恢复本地草稿')
      return
    }

    if (isRecoveredComposeEquivalentToDraft(snapshot.compose, serverDraft)) {
      pendingRecoverySnapshot.value = null
      clearComposeRecoverySnapshot()
      loadDraft(serverDraft, false)
      operationNotice.value = '已恢复服务端草稿'
      return
    }

    recoveryConflict.value = createRecoveryConflict(snapshot, serverDraft)
  }

  function resolveRecoveryConflict(action: 'local' | 'server' | 'discard') {
    const snapshot = pendingRecoverySnapshot.value
    const serverDraft = recoveryConflict.value?.serverDraft

    if (action === 'local' && snapshot) {
      applyRecoverySnapshot(snapshot, '已恢复本地版本')
      return
    }

    if (action === 'server' && serverDraft) {
      pendingRecoverySnapshot.value = null
      recoveryConflict.value = null
      clearComposeRecoverySnapshot()
      loadDraft(serverDraft)
      operationNotice.value = '已使用服务端草稿'
      return
    }

    pendingRecoverySnapshot.value = null
    recoveryConflict.value = null
    clearComposeRecoverySnapshot()
    retryableAttachmentFiles.clear()
    compose.value = createEmptyCompose()
    initializedQueryKey.value = ''
    appliedDefaultSignatureKey.value = ''
    draftSaveStatus.value = 'idle'
    draftSaveError.value = ''
    lastDraftSavedAt.value = null
    operationNotice.value = '已丢弃本地恢复内容'
    void router.replace({ query: composeAccountId.value ? { accountId: composeAccountId.value } : {} })
  }

  function applyRecoverySnapshot(snapshot: ComposeRecoverySnapshot, notice: string) {
    pendingRecoverySnapshot.value = null
    recoveryConflict.value = null
    composeAccountId.value = snapshot.composeAccountId
    selectedAccountId.value = snapshot.selectedAccountId
    compose.value = sanitizeRecoveredCompose(snapshot.compose)
    retryableAttachmentFiles.clear()
    initializedQueryKey.value = compose.value.draftId ? `recovered:${compose.value.draftId}` : 'recovered:local'
    appliedDefaultSignatureKey.value = 'recovered'
    lastDraftSavedAt.value = snapshot.savedAt
    draftSaveStatus.value = 'pending'
    draftSaveError.value = ''
    operationNotice.value = notice
  }

  const saveLocalRecovery = useDebounceFn(() => {
    writeComposeRecoverySnapshot({
      version: 1,
      savedAt: new Date().toISOString(),
      composeAccountId: composeAccountId.value,
      selectedAccountId: selectedAccountId.value,
      compose: compose.value,
    })
  }, 250)

  const saveServerDraft = useDebounceFn(() => {
    if (isSending.value || isSavingDraft.value || (compose.value.sendState && compose.value.sendState!=='draft') || !hasComposeContent(compose.value)) {
      return
    }
    if (hasPendingAttachments()) {
      draftSaveStatus.value = 'blocked'
      draftSaveError.value = '附件仍在上传或扫描，稍后自动保存'
      return
    }
    void saveDraft({ silent: true, updateRoute: false })
  }, 500)

  watch(
    [compose, composeAccountId, selectedAccountId],
    () => {
      if (pendingRecoverySnapshot.value || recoveryConflict.value) {
        return
      }

      if (hasComposeContent(compose.value)) {
        if (draftSaveStatus.value !== 'saving') {
          draftSaveStatus.value = hasPendingAttachments() ? 'blocked' : 'pending'
          draftSaveError.value = hasPendingAttachments() ? '附件仍在上传或扫描，稍后自动保存' : ''
        }
        saveLocalRecovery()
        saveServerDraft()
      } else {
        draftSaveStatus.value = 'idle'
        draftSaveError.value = ''
        lastDraftSavedAt.value = null
        clearComposeRecoverySnapshot()
      }
    },
    { deep: true },
  )

  const unsaved=()=>hasComposeContent(compose.value)&&(!compose.value.sendState||compose.value.sendState==='draft')&&fingerprint()!==lastSavedContent
  const protectUnsaved=(e:BeforeUnloadEvent)=>{if(unsaved()){e.preventDefault();e.returnValue=''}}
  onMounted(()=>window.addEventListener('beforeunload',protectUnsaved))
  onBeforeUnmount(()=>window.removeEventListener('beforeunload',protectUnsaved))
  onBeforeRouteLeave(async()=>{
    if(!unsaved())return true
    await saveDraft({silent:true,updateRoute:false})
    return !unsaved()
  })

  return {
    accounts,
    composeAccount,
    composeAccountId,
    selectedAccountId,
    operationNotice,
    isSending,
    isSavingDraft,
    draftSaveStatus,
    draftSaveLabel,
    draftSaveError,
    lastDraftSavedAt,
    deletingDraftId,
    retryingSentMessageId,
    sentFilters,
    compose,
    sentMessages,
    draftMessages,
    recoveryConflict,
    contacts,
    signatures,
    templates,
    clearCompose,
    loadDraft,
    saveDraft,
    sendMessage,
    deleteDraft,
    retrySentMessage,
    editSentMessage,
    resolveRecoveryConflict,
    addAttachments,
    removeAttachment,
    replaceAttachment,
    retryAttachment,
    addRecipient,
    insertSignature,
    insertTemplate,
    refreshSignatures,
    refreshTemplates,
  }
}

function stripHtmlToPlainText(html: string) {
  if (!html) return ''
  if (typeof window !== 'undefined' && typeof DOMParser !== 'undefined') {
    try {
      const doc = new DOMParser().parseFromString(html, 'text/html')
      doc.querySelectorAll('style, script, head').forEach((node) => node.remove())
      return (doc.body?.innerText || doc.body?.textContent || '').trim()
    } catch {}
  }
  return html
    .replace(/<(style|script)[^>]*>[\s\S]*?<\/\1>/gi, '')
    .replace(/<br\s*\/?>/gi, '\n')
    .replace(/<\/(p|div|li|tr|h[1-6])>/gi, '\n')
    .replace(/<[^>]+>/g, '')
    .replace(/&nbsp;/gi, ' ')
    .replace(/&lt;/gi, '<')
    .replace(/&gt;/gi, '>')
    .replace(/&amp;/gi, '&')
    .trim()
}
