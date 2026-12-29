import { safeQuotedHtml } from '~/composables/compose-utils'
import { canonicalReplyAll, missingReplyAllCc, splitRecipients, type ReplyAllPlan } from '~/lib/reply-all'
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
  const manualReplyNotice = ref(route.query.manualReply === '1')
  const replyAllGate=ref<'pending'|'blocked'|'ready'|null>('replyAllTo' in route.query?'pending':null)
  const replyAllNotice=ref('')
  const replyAllPlan=ref<ReplyAllPlan|null>(null)
  let replyAllInFlight=''
  const replyAllBlocked=computed(()=>replyAllGate.value==='pending'||replyAllGate.value==='blocked')
  const isSending = ref(false)
  const isSavingDraft = ref(false)
  const draftSaveStatus = ref<'idle' | 'pending' | 'saving' | 'saved' | 'error' | 'blocked'>('idle')
  const draftSaveError = ref('')
  const lastDraftSavedAt = ref<string | null>(null)
  const deletingDraftId = ref<string | null>(null)
  const initializedQueryKey = ref('')
  const appliedDefaultSignatureKey = ref('')
  const compose = ref<ComposeState>(createEmptyCompose())
  if(!replyAllGate.value&&!manualReplyNotice.value&&typeof route.query.recipient==='string'&&/^[^\s@<>]+@[^\s@<>]+\.[^\s@<>]+$/.test(route.query.recipient))compose.value.to=route.query.recipient
  let lastSavedContent = ''
  const fingerprint = () => JSON.stringify([composeAccountId.value,compose.value.sourceNativeId,compose.value.kind,compose.value.to,compose.value.subject,compose.value.bodyText,compose.value.bodyHtml,compose.value.quoteHtml,compose.value.quoteText,compose.value.includeSignature,compose.value.cc,compose.value.bcc,compose.value.attachments.map(a=>[a.id,a.cid,a.size])])
  const pendingRecoverySnapshot = ref<ComposeRecoverySnapshot | null>(null)
  const recoveryConflict = ref<ComposeRecoveryConflict | null>(null)
  const retryableAttachmentFiles = new Map<string, File>()
  const restoredRecoverySnapshot = readComposeRecoverySnapshot()
  if (false) {
  } else if (restoredRecoverySnapshot && !route.query.draftId && !route.query.replyTo && !route.query.forwardTo && !replyAllGate.value && !manualReplyNotice.value) {
    composeAccountId.value = restoredRecoverySnapshot.composeAccountId
    selectedAccountId.value = restoredRecoverySnapshot.selectedAccountId
    pendingRecoverySnapshot.value = restoredRecoverySnapshot
    appliedDefaultSignatureKey.value = 'recovered'
  }

  const accountsFetch = useFetch<AccountsResponse>('/api/accounts', {
    default: () => ({ accounts: [] }),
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
    { data: draftMessagesData, refresh: refreshDraftMessages },
    { data: contactsData, refresh: refreshContacts },
    { data: signaturesData, refresh: refreshSignatures },
    { data: templatesData, refresh: refreshTemplates },
  ] = [accountsFetch, draftMessagesFetch, contactsFetch, signaturesFetch, templatesFetch]

  const accounts = computed(() => accountsData.value?.accounts ?? [])
  const composeAccount = computed(() => replyAllBlocked.value?null:accounts.value.find((account) => account.id === composeAccountId.value) ?? null)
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

  const validReplyAllRoute=(source:string)=>typeof route.query.replyAllTo==='string'&&route.query.replyAllTo===source&&/^[a-f0-9]{32}~[a-f0-9]{32}~inbox$/.test(source)&&!['draftId','replyTo','forwardTo','recipient','accountId','manualReply'].some(key=>key in route.query)
  function rejectReplyAll(){
    replyAllGate.value='blocked'
    replyAllNotice.value='无法核实当前原件或全部回复权限，未写入收件人或发送。请返回原邮件重新操作。'
  }
  async function verifyReplyAll(source:string,email?:EmailDetailResponse['email']){
    if(!validReplyAllRoute(source))return null
    const exact=email??(await $fetch<EmailDetailResponse>(`/api/emails/${source}`)).email
    const directory=await $fetch<AccountsResponse>('/api/accounts')
    if(!validReplyAllRoute(source)||exact.id!==source)return null
    return canonicalReplyAll(exact,directory.accounts.find(a=>a.id===exact.accountId)??null)
  }
  const canApplyReplyAll=computed(()=>replyAllGate.value==='ready'&&!!replyAllPlan.value&&validReplyAllRoute(replyAllPlan.value.sourceId)&&!!compose.value.draftId&&compose.value.sourceNativeId===replyAllPlan.value.sourceId&&composeAccountId.value===replyAllPlan.value.accountId&&compose.value.sendState==='draft'&&missingReplyAllCc(replyAllPlan.value,compose.value).length>0)
  async function applyReplyAllRecipients(){
    const current=compose.value, source=replyAllPlan.value?.sourceId
    if(!source||!canApplyReplyAll.value)return
    try{
      const plan=await verifyReplyAll(source)
      if(!plan||compose.value!==current||!canApplyReplyAll.value||current.sourceNativeId!==plan.sourceId||composeAccountId.value!==plan.accountId){replyAllNotice.value='原件或回复权限已变化，保留原草稿，未添加抄送。';return}
      const extra=missingReplyAllCc(plan,current)
      if(extra.length)current.cc=[...splitRecipients(current.cc),...extra].join(', ')
      replyAllPlan.value=plan
      replyAllNotice.value=extra.length?'已按人工确认补充核实的抄送地址；原草稿正文、原收件人及密送保留。':'原草稿收件人未改变。'
    }catch{replyAllNotice.value='无法核实当前原件，原草稿未改变。'}
  }
  async function initializeFromQuery() {
    const draftId = typeof route.query.draftId === 'string' ? route.query.draftId : ''
    const isReplyAll='replyAllTo' in route.query
    const forward=typeof route.query.forwardTo==='string'
    const replyTo = isReplyAll ? String(route.query.replyAllTo??'') : forward ? String(route.query.forwardTo) : typeof route.query.replyTo === 'string' ? route.query.replyTo : ''
    const kind=forward?'forward':'reply'
    const queryKey = isReplyAll ? `reply-all:${replyTo}` : draftId ? `draft:${draftId}` : replyTo ? `${kind}:${replyTo}` : ''
    if(isReplyAll&&!validReplyAllRoute(replyTo)){rejectReplyAll();return}
    if(isReplyAll&&replyAllInFlight===queryKey)return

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

    if(isReplyAll)replyAllInFlight=queryKey
    try {
      const response = await $fetch<EmailDetailResponse>(`/api/emails/${replyTo}`)
      const email = response.email
      const allPlan=isReplyAll?await verifyReplyAll(replyTo,email):null
      if(isReplyAll&&!allPlan){rejectReplyAll();return}
      if (!forward && !email.bylReplyTarget) {
        // Never bind an ambiguous or self-addressed original as a reply.
        // Deliberate independent compose with no guessed address or copied quote.
        composeAccountId.value=email.accountId
        selectedAccountId.value=email.accountId
        compose.value=createEmptyCompose()
        manualReplyNotice.value=true
        initializedQueryKey.value=queryKey
        return
      }
      const prefix=forward?'Fwd:':'Re:'
      const subject = email.subject.toLowerCase().startsWith(prefix.toLowerCase()) ? email.subject : `${prefix} ${email.subject}`

      let initialReplyText = ''
      const freshDrafts=await $fetch<DraftMessagesResponse>('/api/drafts')
      const serverDraft=(freshDrafts.drafts??[]).find(d=>d.sourceNativeId===email.id&&(d.kind??'reply')===kind)
      if(isReplyAll&&!validReplyAllRoute(replyTo)){rejectReplyAll();return}
      if(serverDraft){
        loadDraft(serverDraft,false)
        if(allPlan){replyAllPlan.value=allPlan;replyAllGate.value='ready';replyAllNotice.value='已打开原回复草稿，未覆盖原收件人或正文。可人工确认补充核实的抄送地址。'}
        initializedQueryKey.value=queryKey;return
      }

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
      const forwardHeader=forward?`From: ${email.fromAddress}\nDate: ${email.date}\nSubject: ${email.subject}\nTo: ${email.to}\n\n`:''
      const quotedBodyText = cleanedQuoteText
        ? (forwardHeader+cleanedQuoteText).split('\n').map((line) => (line.trim() ? `> ${line}` : '>')).join('\n')
        : ''

      const replyBodyText = initialReplyText
        ? (quotedBodyText ? `${initialReplyText}\n\n${quotedBodyText}` : initialReplyText)
        : (quotedBodyText ? `\n\n${quotedBodyText}` : '')

      const originalHtml=(forwardHeader?textToHtml(forwardHeader):'')+safeQuotedHtml(email.bodyHtml,cleanedQuoteText)
      const replyBodyHtml = initialReplyText
        ? `${textToHtml(initialReplyText)}${cleanedQuoteText ? `<p></p><hr><blockquote>${originalHtml}</blockquote>` : ''}`
        : (cleanedQuoteText ? `<p></p><p></p><hr><blockquote>${originalHtml}</blockquote>` : '')

      composeAccountId.value = email.accountId
      selectedAccountId.value = email.accountId
      compose.value = {
        draftId: '',
        sourceNativeId: email.id,
        kind,
        to: forward?'':allPlan?.to??email.bylReplyTarget??'',
        cc: allPlan?.cc.join(', ')??'',
        bcc: '',
        subject,
        bodyText: initialReplyText,
        bodyHtml: textToHtml(initialReplyText),
        quoteText: quotedBodyText,
        quoteHtml: originalHtml,
        attachments: [],
        inReplyTo: forward?undefined:email.messageId,
        references: !forward&&email.messageId ? [email.messageId] : [],
      }
      if(allPlan){replyAllPlan.value=allPlan;replyAllGate.value='ready';replyAllNotice.value='已填入核实的回复地址和原件抄送地址，请人工核对；密送未自动添加。'}
      initializedQueryKey.value = queryKey
      appliedDefaultSignatureKey.value = ''
    } catch (error) {
      if(isReplyAll)rejectReplyAll()
      else operationNotice.value = `加载回复邮件失败：${getErrorMessage(error)}`
    } finally {
      if(isReplyAll)replyAllInFlight=''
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
      kind: message.kind??(message.sourceNativeId?'reply':'compose'),
      quoteHtml: message.quoteHtml, quoteText:message.quoteText,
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
      replyAllGate.value=null;replyAllPlan.value=null;replyAllNotice.value=''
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

    const hasContent = compose.value.to || compose.value.cc || compose.value.bcc || compose.value.subject || compose.value.bodyText || compose.value.bodyHtml || compose.value.quoteHtml || compose.value.quoteText || compose.value.attachments.length
    if (!hasContent) {
      draftSaveStatus.value = 'idle'
      draftSaveError.value = ''
      if (!options.silent) {
        operationNotice.value = '草稿为空'
      }
      return
    }

    if(composeAccount.value?.bylComposeCapabilities?.inlineImages)compose.value.attachments=compose.value.attachments.filter(a=>!a.inline||!a.cid||compose.value.bodyHtml.includes('cid:'+a.cid))
    draftSaveStatus.value = 'saving'
    draftSaveError.value = ''
    if (!options.silent) {
      isSavingDraft.value = true
    }
    try {
      const payload = {
        accountId,
        sourceNativeId: compose.value.sourceNativeId || null,
        kind: compose.value.kind??(compose.value.sourceNativeId?'reply':'compose'),
        revision: compose.value.revision,
        includeSignature: compose.value.includeSignature===true,
        to: compose.value.to,
        cc: compose.value.cc,
        bcc: compose.value.bcc,
        subject: compose.value.subject,
        bodyText: compose.value.bodyText,
        bodyHtml: compose.value.bodyHtml,
        quoteHtml:compose.value.quoteHtml||'', quoteText:compose.value.quoteText||'',
        draftAttachmentIds: compose.value.attachments
          .filter((attachment) => attachment.id && !attachment.contentBase64 && attachment.status === 'saved')
          .map((attachment) => attachment.id),
        attachments: compose.value.attachments
          .filter((attachment) => attachment.contentBase64)
          .map((attachment) => ({
            id:attachment.id, cid:attachment.cid||null, inline:attachment.inline===true,
            filename: attachment.filename,
            contentType: attachment.contentType,
            size: attachment.size,
            contentBase64: attachment.contentBase64,
          })),
      }
      const savedFingerprint=fingerprint()
      const expectedAttachments=compose.value.attachments.map(a=>a.id).sort().join('|')
      const response = compose.value.draftId
        ? await $fetch<{ draft: DraftMessageItem }>(`/api/drafts/${compose.value.draftId}`, {
            method: 'PATCH',
            body: payload,
          })
        : await $fetch<{ draft: DraftMessageItem }>('/api/drafts', {
            method: 'POST',
            body: payload,
      })

      // A concurrent editor may already own the source-scoped draft. Never
      // send its content just because the create POST returned a valid ID.
      const returned=response.draft
      const kind=returned.kind??(returned.sourceNativeId?'reply':'compose')
      if(kind!==payload.kind || (returned.sourceNativeId||null)!==payload.sourceNativeId || (returned.to||'')!==payload.to
        || (returned.subject||'')!==payload.subject || (returned.bodyText||'')!==payload.bodyText || (returned.bodyHtml||'')!==payload.bodyHtml
        || (returned.quoteHtml||'')!==payload.quoteHtml || (returned.quoteText||'')!==payload.quoteText || (returned.includeSignature===true)!==payload.includeSignature || (returned.cc||'')!==payload.cc || (returned.bcc||'')!==payload.bcc
        ||(returned.attachments??[]).map(a=>a.id).sort().join('|')!==expectedAttachments){
        draftSaveStatus.value='blocked';draftSaveError.value='已存在另一份草稿；请载入核对。';operationNotice.value=draftSaveError.value
        return
      }
      compose.value.draftId = response.draft.id
      compose.value.revision = response.draft.revision
      compose.value.sendState = response.draft.sendState
      lastSavedContent=savedFingerprint
      const saved=new Map((response.draft.attachments??[]).map(a=>[a.id,mapStoredAttachmentToCompose(a)]))
      compose.value.attachments=compose.value.attachments.map(a=>saved.get(a.id)??a)
      if (!options.silent) {
        operationNotice.value = '草稿已保存'
      }
      await refreshDraftMessages()
      initializedQueryKey.value = options.updateRoute===false&&typeof route.query.replyAllTo==='string' ? `reply-all:${route.query.replyAllTo}` : `draft:${response.draft.id}`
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
    if (!accountId || composeAccount.value?.access?.canSend!==true || !compose.value.to || !compose.value.subject || (!compose.value.bodyText && !compose.value.bodyHtml && !compose.value.quoteHtml && !compose.value.quoteText && !compose.value.attachments.length)) return
    if ((!composeAccount.value?.bylComposeCapabilities?.multipleRecipients&&(compose.value.cc||compose.value.bcc))||(!composeAccount.value?.bylComposeCapabilities?.attachments&&compose.value.attachments.length)||compose.value.scheduledAt||compose.value.followUpAt) {
      operationNotice.value='该发件身份不允许抄送、密送、附件或计划发信。'
      return
    }
    if(isSending.value || draftSaveStatus.value==='saving') return
    isSending.value=true
    try {
      if (compose.value.sendState==='draft'||!compose.value.sendState) {
        await saveDraft({updateRoute:false})
        if(draftSaveStatus.value!=='saved'||lastSavedContent!==fingerprint()||!compose.value.draftId||compose.value.revision===undefined)throw new Error('草稿尚未确认保存')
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

  function bytesToBase64(bytes:Uint8Array){let value='';for(let offset=0;offset<bytes.length;offset+=16384)value+=String.fromCharCode(...bytes.subarray(offset,offset+16384));return btoa(value)}
  function opaqueId(){return Array.from(crypto.getRandomValues(new Uint8Array(16)),x=>x.toString(16).padStart(2,'0')).join('')}
  async function addFile(file:File,inline=false):Promise<ComposeState['attachments'][number]|null>{
    const account=composeAccount.value, state=compose.value
    if(!account?.bylComposeCapabilities?.attachments||account.access?.canSend!==true||(inline&&!account.bylComposeCapabilities.inlineImages)){
      operationNotice.value='当前发件身份不允许附件或内嵌图片。';return null
    }
    if(file.size<1||state.attachments.length>=8||file.size+state.attachments.reduce((n,a)=>n+a.size,0)>5242880||!file.name||file.name.length>200||/[\x00-\x1F\x7F/\\]/.test(file.name)){operationNotice.value='附件超出原邮件服务限制（8个，合计5MiB）或文件名无效。';return null}
    if(inline&&!['image/png','image/jpeg','image/gif'].includes(file.type)){operationNotice.value='内嵌图片仅支持 PNG/JPEG/GIF。';return null}
    const bytes=new Uint8Array(await file.arrayBuffer())
    if(compose.value!==state||composeAccountId.value!==account.id||composeAccount.value?.access?.canSend!==true)return null
    if(state.attachments.length>=8||file.size+state.attachments.reduce((n,a)=>n+a.size,0)>5242880)return null
    const id=opaqueId(),attachment:ComposeState['attachments'][number]={id,clientId:id,filename:file.name,contentType:file.type||'application/octet-stream',size:bytes.length,contentBase64:bytesToBase64(bytes),status:'local',inline,cid:inline?'byl-'+opaqueId()+'@inline.local':null}
    state.attachments.push(attachment);return attachment
  }
  async function addAttachments(files:FileList|File[]){for(const file of Array.from(files))await addFile(file)}
  async function addInlineImage(file:File){return addFile(file,true)}
  function removeAttachment(index:number){compose.value.attachments.splice(index,1)}
  async function replaceAttachment(index:number,file:File){
    const old=compose.value.attachments[index];if(!old||old.inline)return
    compose.value.attachments.splice(index,1)
    const added=await addFile(file);if(!added)compose.value.attachments.splice(index,0,old)
  }
  async function retryAttachment(_index:number){operationNotice.value='请重新选择原文件。'}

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
    if (!snapshot || route.query.draftId || route.query.replyTo || route.query.forwardTo || replyAllGate.value || manualReplyNotice.value || recoveryConflict.value) {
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
      if (replyAllBlocked.value || pendingRecoverySnapshot.value || recoveryConflict.value) {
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
    manualReplyNotice,
    replyAllNotice,
    canApplyReplyAll,
    applyReplyAllRecipients,
    isSending,
    isSavingDraft,
    draftSaveStatus,
    draftSaveLabel,
    draftSaveError,
    lastDraftSavedAt,
    deletingDraftId,
    compose,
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
    resolveRecoveryConflict,
    addAttachments,
    addInlineImage,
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
