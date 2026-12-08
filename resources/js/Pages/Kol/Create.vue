<script setup lang="ts">
import CountrySelect from '../../Components/CountrySelect.vue';
import { resolveCountry } from '../../lib/countryStandard'

import { Head, useForm } from '@inertiajs/vue3'
import { computed, ref, watch, onMounted, onUnmounted } from 'vue'
import axios from 'axios'
import { useWorkspaceDraftGuard } from '../../Composables/useWorkspaceDraftGuard'
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue'
import SkuCombobox from '../../Components/Products/SkuCombobox.vue'
import RecipientCustomsField from '../../Components/RecipientCustomsField.vue'
import KolSmartInput from '../../Components/Kol/KolSmartInput.vue'
import { parseKolQuickOrder, type QuickOrderDraft } from '../../lib/kol/kolQuickOrderParser'
import { plusThreeYears, localTodayDate } from './couponExpiryDate'

type OwnerOption = { value: number; label: string }

const languageOptions = [
  { value: 'en', label: 'English' },
  { value: 'es', label: 'Spanish' },
  { value: 'de', label: 'German' },
  { value: 'fr', label: 'French' },
  { value: 'it', label: 'Italian' },
  { value: 'zh', label: 'Chinese' },
  { value: 'other', label: '其他' },
]

const props = withDefaults(defineProps<{
  accountLocalFirst?: boolean
  ownerOptions: OwnerOption[]
  onboardingToken?: string|null
  onboardingSmartDraft?: QuickOrderDraft|null
  approvalManagerOptions?: OwnerOption[]
  financeOwnerOptions?: OwnerOption[]
  currentUserId: number
  canManageViews: boolean
}>(), { approvalManagerOptions: () => [], financeOwnerOptions: () => [] })

const form = useForm({
  onboarding_token: props.onboardingToken ?? null,
  display_name: '',
  country_code: '',
  language: 'en',
  status: 'active',
  owner_id: String(props.currentUserId),
  approval_manager_id: '',
  finance_owner_id: '',
  relationship_stage: 'prospect',
  cooperation_type: '免费发帖',
  joined_at: localTodayDate(),
  notes: '',
  contact_email: '',
  wordpress_username: '',
  reuse_existing_account: false,
  affiliate_name: '',
  affiliate_url_slug: '',
  wordpress_password: '',
  wordpress_password_confirmation: '',
  affiliate_coupon_code: '',
  affiliate_coupon_expiry: plusThreeYears(localTodayDate()),
  kol_profile_url: '',
  contact_phone: '',
  contact_whatsapp: '',
  other_contact: '',
  preferred_contact_method: 'email' as 'phone' | 'email' | 'whatsapp' | 'other',
  tax_id: '',
  payout_method: '' as '' | 'paypal' | 'bank' | 'other',
  payout_account: '',
  shipping_recipient_name: '',
  shipping_country: '',
  shipping_customs_id: '',
  shipping_province_state: '',
  shipping_city: '',
  shipping_postal_code: '',
  shipping_address_line_1: '',
  shipping_address_line_2: '',
  level: '' as '' | '头部' | '腰部' | '尾部' | '素人',
  gender: '' as '' | '男' | '女' | '女同' | '男同' | '其他',
  categories: '',
  products: '',
  content_format: '' as '' | '图文' | '短视频' | '直播' | '图文+视频' | '混合',
  product_quantity: '',
  internal_contact: '',
  mcn_agency: '',
  is_mcn_managed: false,
  social_accounts: [
    { platform: 'instagram', handle: '', profile_url: '', is_active: true, followers: '', raw_followers_value: '' },
    { platform: 'twitter', handle: '', profile_url: '', is_active: true, followers: '', raw_followers_value: '' },
  ] as Array<{
    platform: string
    handle: string
    profile_url: string
    is_active: boolean
    followers: string
    raw_followers_value: string
  }>,
  sales_performance_entries: [] as Array<{
    order_count: string
    recorded_at: string
    source: string
    note: string
  }>,
})

// Only publish the unsaved boolean; no KOL or payment details are stored.
useWorkspaceDraftGuard(() => form.isDirty)

type DuplicateResult = { exists: boolean; message?: string | null; existing_url?: string | null; historical_account?: { wordpress_user_id: number; affiliate_id: number } | null }
const duplicate = ref<DuplicateResult>({ exists: false })
const duplicateChecking = ref(false)
const duplicateUnavailable = ref(false)
let duplicateRequestId = 0
let duplicateTimer: ReturnType<typeof setTimeout> | null = null
const onboardingIdentity=computed(()=>{
  const draft=props.onboardingSmartDraft
  if(!props.onboardingToken||!draft)return ''
  return draft.social_accounts?.length===1?draft.social_accounts[0].handle:draft.username_hint??''
})
const lookupInput=ref(onboardingIdentity.value)
const lookupState=ref<'idle'|'checking'|'existing'|'clear'|'error'>('idle')
const lookupResult=ref<DuplicateResult>({exists:false})
const lookupError=ref('')
const verifiedUsername=ref('')
let lookupSequence=0
const smartInputVersion=ref(0)
const identityReady=computed(()=>lookupState.value==='clear' && !!verifiedUsername.value &&
  form.wordpress_username.trim().toLowerCase()===verifiedUsername.value.toLowerCase())
const historicalAccount=computed(()=>lookupResult.value.historical_account ?? duplicate.value.historical_account ?? null)
const reuseExisting=computed(()=>!!historicalAccount.value || form.reuse_existing_account)
const visibleDuplicate=computed(()=>lookupResult.value.exists?lookupResult.value:duplicate.value)
const resetLookup=()=>{
  lookupSequence++
  lookupState.value='idle'
  lookupResult.value={exists:false}
  lookupError.value=''
}
const checkBeforeFill=async(draft?:QuickOrderDraft)=>{
  const parsed=draft??parseKolQuickOrder(lookupInput.value.trim())
  const raw=lookupInput.value.trim().replace(/^@/,'')
  const handle=parsed.social_accounts.length===1?parsed.social_accounts[0].handle:
    parsed.username_hint??(!draft&&/^[A-Za-z0-9_.-]{1,100}$/.test(raw)?raw:'')
  if(!handle || parsed.social_accounts.length>1){
    lookupError.value='请输入一个明确的 Username 或社媒主页链接。'
    return
  }
  if(onboardingIdentity.value && onboardingIdentity.value.toLowerCase()!==handle.toLowerCase()){
    lookupError.value='该账号与订单草稿不一致，请返回订单重新检索。'
    return
  }
  if(verifiedUsername.value && verifiedUsername.value.toLowerCase()!==handle.toLowerCase()){
    lookupError.value='如需更换网红账号，请先点击「更换账号」清空当前草稿。'
    return
  }
  lookupInput.value=handle
  const seq=++lookupSequence
  lookupState.value='checking'
  lookupError.value=''
  lookupResult.value={exists:false}
  try {
    const response=await axios.get<DuplicateResult>('/kol/library/duplicate-check',{
      params:{wordpress_username:handle,display_name:''},
    })
    if(seq!==lookupSequence)return
    if(typeof response.data?.exists!=='boolean')throw new Error('invalid duplicate result')
    lookupResult.value=response.data
    if(response.data.exists && !props.accountLocalFirst){lookupState.value='existing';return}
    verifiedUsername.value=handle
    form.wordpress_username=handle
    if(!form.display_name)form.display_name=handle
    usernameManuallyEdited.value=true
    lookupState.value='clear'
    if(draft)fillSmartDraft(draft)
  }catch{
    if(seq!==lookupSequence)return
    if(props.accountLocalFirst){
      verifiedUsername.value=handle
      form.wordpress_username=handle
      if(!form.display_name)form.display_name=handle
      usernameManuallyEdited.value=true
      lookupState.value='clear'
      lookupError.value='查重暂不可用，仍可保存网红档案；后台将重新核查。'
      if(draft)fillSmartDraft(draft)
    }else{
      lookupState.value='error'
      lookupError.value='查重暂不可用，请重试；暂不展开创建表单。'
    }
  }
}
const changeIdentity=()=>{
  if(props.onboardingToken)return
  if(!window.confirm('更换账号将清空当前已填写的网红资料，是否继续？'))return
  if(duplicateTimer)clearTimeout(duplicateTimer)
  duplicateRequestId++
  duplicateChecking.value=false
  duplicateUnavailable.value=false
  duplicate.value={exists:false}
  verifiedUsername.value=''
  lookupInput.value=''
  usernameManuallyEdited.value=false
  affiliateNameManuallyEdited.value=false
  affiliateUrlManuallyEdited.value=false
  couponExpiryManuallyEdited.value=false
  smartProductHint.value=''
  smartWarning.value=''
  form.reset()
  smartInputVersion.value++
  resetLookup()
}


const checkDuplicate = async (): Promise<boolean> => {
  const username = form.wordpress_username
  const displayName = form.display_name
  if (!username.trim() && !displayName.trim()) {
    duplicate.value = { exists: false }
    duplicateUnavailable.value = false
    return false
  }
  const requestId = ++duplicateRequestId
  duplicateChecking.value = true
  duplicateUnavailable.value = false
  try {
    const response = await axios.get<DuplicateResult>('/kol/library/duplicate-check', {
      params: { wordpress_username: username, display_name: displayName },
    })
    if (requestId !== duplicateRequestId) return true
    duplicate.value = response.data
    return response.data.exists
  } catch {
    if (requestId === duplicateRequestId) duplicateUnavailable.value = true
    return true // Fail closed rather than create an account without a duplicate preflight.
  } finally {
    if (requestId === duplicateRequestId) duplicateChecking.value = false
  }
}
watch([() => form.wordpress_username, () => form.display_name], () => {
  duplicateRequestId++
  duplicateChecking.value = false
  duplicate.value = { exists: false }
  duplicateUnavailable.value = false
  if (duplicateTimer) clearTimeout(duplicateTimer)
  duplicateTimer = setTimeout(() => { void checkDuplicate() }, 420)
})
onUnmounted(() => { lookupSequence++; duplicateRequestId++; if (duplicateTimer) clearTimeout(duplicateTimer) })

const couponExpiryManuallyEdited = ref(false)
watch(() => form.joined_at, date => {
  if (!couponExpiryManuallyEdited.value) form.affiliate_coupon_expiry = plusThreeYears(date)
})

const usernameManuallyEdited = ref(false)
const affiliateNameManuallyEdited = ref(false)
const affiliateUrlManuallyEdited = ref(false)
watch(() => form.wordpress_username, (value) => {
  if (!affiliateNameManuallyEdited.value) form.affiliate_name = value
  if (!affiliateUrlManuallyEdited.value) form.affiliate_url_slug = value
})
watch(() => form.display_name, (value) => {
  if (!usernameManuallyEdited.value) {
    form.wordpress_username = value
  }
})

const smartProductHint = ref('')
const smartWarning = ref('')
const fillSmartDraft = (draft: QuickOrderDraft) => {
  const account = draft.social_accounts.length === 1 ? draft.social_accounts[0] : undefined
  const handle = account?.handle ?? draft.username_hint
  smartWarning.value=''
  if ((handle && form.wordpress_username && handle.toLowerCase()!==form.wordpress_username.toLowerCase()) ||
      (draft.social_accounts.length>1 && !form.wordpress_username)) {
    smartWarning.value='账号存在冲突或多个候选，未自动填充；请先核对网红身份。'
    return
  }
  if (!form.wordpress_username && !form.display_name && handle) form.display_name = handle
  if (!form.wordpress_username && handle) form.wordpress_username = handle
  if (!form.kol_profile_url && account) form.kol_profile_url = account.profile_url
  for (const item of draft.social_accounts) {
    const existing = form.social_accounts.find(a => a.platform === item.platform && !a.handle && !a.profile_url)
    const value = { platform: item.platform, handle: item.handle, profile_url: item.profile_url, is_active: true, followers: item.followers === undefined ? '' : String(item.followers), raw_followers_value: '' }
    if (form.social_accounts.some(a => a.platform === item.platform && a.handle === item.handle)) continue
    if (existing) Object.assign(existing, value)
    else form.social_accounts.push(value)
  }
  const fields = { recipient_name:'shipping_recipient_name', country:'shipping_country', province_state:'shipping_province_state', city:'shipping_city', address_line_1:'shipping_address_line_1', address_line_2:'shipping_address_line_2', postal_code:'shipping_postal_code', email:'contact_email', phone:'contact_phone', coupon_code:'affiliate_coupon_code' } as const
  const oldCountry=resolveCountry(form.shipping_country)?.code ?? form.shipping_country
  const draftCountry=resolveCountry(draft.country)?.code ?? draft.country
  for (const [source,target] of Object.entries(fields) as [keyof typeof fields, typeof fields[keyof typeof fields]][]) {
    const value=source==='country' ? draftCountry : draft[source]
    if (value && !form[target]) form[target]=value
  }
  if (draft.recipient_customs_id && draftCountry && (!oldCountry || oldCountry===draftCountry) && !form.shipping_customs_id) form.shipping_customs_id=draft.recipient_customs_id
  smartProductHint.value=draft.product_hint ?? ''
  if (duplicateTimer) clearTimeout(duplicateTimer)
  void checkDuplicate()
}

const applySmartDraft=(draft:QuickOrderDraft)=>{
  if(identityReady.value){
    fillSmartDraft(draft)
  }else{
    void checkBeforeFill(draft)
  }
}
onMounted(()=>{if(props.onboardingSmartDraft)applySmartDraft({...props.onboardingSmartDraft,social_accounts:props.onboardingSmartDraft.social_accounts??[],unparsed:[]})})

const addSocialAccount = () => {
  form.social_accounts.push({ platform: 'instagram', handle: '', profile_url: '', is_active: true, followers: '', raw_followers_value: '' })
}
const removeSocialAccount = (index: number) => {
  form.social_accounts.splice(index, 1)
}

const addSalesPerformance = () => {
  form.sales_performance_entries.push({ order_count: '', recorded_at: localTodayDate(), source: '', note: '' })
}
const removeSalesPerformance = (index: number) => {
  form.sales_performance_entries.splice(index, 1)
}

const submit = async () => {
  if(!identityReady.value || (!props.accountLocalFirst && lookupResult.value.exists))return
  if (duplicateTimer) clearTimeout(duplicateTimer)
  if (!props.accountLocalFirst && await checkDuplicate()) return
  form.transform(data => ({
    ...data,
    reuse_existing_account: reuseExisting.value,
    ...(reuseExisting.value ? { wordpress_password: '', wordpress_password_confirmation: '', affiliate_coupon_code: '', affiliate_coupon_expiry: null } : {}),
    owner_id: data.owner_id ? Number(data.owner_id) : null,
    approval_manager_id: data.approval_manager_id ? Number(data.approval_manager_id) : null,
    finance_owner_id: data.finance_owner_id ? Number(data.finance_owner_id) : null,
    level: data.level || null,
    content_format: data.content_format || null,
    product_quantity: data.product_quantity !== '' ? Number(data.product_quantity) : null,
    gender: data.gender || null,
    categories: data.categories ? [data.categories] : [],
    products: data.products ? [data.products] : [],
    social_accounts: data.social_accounts.map(sa => ({
      ...sa,
      followers: sa.followers !== '' ? Number(sa.followers) : null,
    })),
    sales_performance_entries: data.sales_performance_entries
      .filter(e => e.order_count !== '')
      .map(e => ({ ...e, order_count: Number(e.order_count) })),
  })).post('/kol/library')
}

const platformOptions = [
  { value: 'instagram', label: 'Instagram' },
  { value: 'tiktok', label: 'TikTok' },
  { value: 'youtube', label: 'YouTube' },
  { value: 'xiaohongshu', label: '小红书' },
  { value: 'weibo', label: '微博' },
  { value: 'wechat', label: '微信' },
  { value: 'twitter', label: 'X/Twitter' },
  { value: 'facebook', label: 'Facebook' },
  { value: 'other', label: '其他' },
]

const providerValidationError = computed(() =>
  [form.errors.contact_email, form.errors.affiliate_coupon_code].find(
    message => message && /WordPress|AffiliateWP|WooCommerce|Connector|Coupon/i.test(message),
  ) ?? '',
)

const breadcrumbs = [{ label: 'BYL ERP', href: '/dashboard' }, { label: '红人库', href: '/kol/library' }, '新建 KOL']
</script>

<template>
  <Head title="新建 KOL · BYL ERP" />
  <AuthenticatedLayout title="新建 KOL" :breadcrumbs="breadcrumbs">
    <div class="erp-form-page">
      <div class="erp-form-content">

        <!-- Page header -->
        <div class="erp-form-header-row kol-sticky-header">
          <div>
            <p class="kol-kicker">KOL Master</p>
            <h1 class="erp-form-title">新建 KOL</h1>
            <p class="erp-form-subtitle">先查重，再填写网红资料；已有档案直接使用，不重复开户。</p>
          </div>
          <div class="kol-header-actions page-header-actions">
            <a href="/kol/library" class="erp-btn erp-btn-secondary">返回列表</a>
            <a href="/kol/library" class="erp-btn erp-btn-secondary">取消</a>
            <button type="submit" form="kol-create-form" class="erp-btn erp-btn-primary" :disabled="!identityReady || form.processing || (!accountLocalFirst && (visibleDuplicate.exists || duplicateChecking || duplicateUnavailable))">{{ form.processing ? '创建中…' : reuseExisting ? '创建并绑定已有账号' : '保存 KOL' }}</button>
          </div>
        </div>

        <section v-if="providerValidationError" class="kol-create-provider-blocked" role="alert" aria-live="assertive" data-testid="kol-create-provider-blocked">
          <strong>自动开户已阻止：未创建新的 WordPress / AffiliateWP 账号</strong>
          <p>{{ providerValidationError }}。请先检查网站上的现有账号与优惠券，禁止重复开户。</p>
          <a href="https://www.beyourlover.com/wp-admin/admin.php?page=affiliate-wp-affiliates" target="_blank" rel="noopener noreferrer">核查 WordPress 联盟账号 ↗</a>
          <a href="https://www.beyourlover.com/wp-admin/edit.php?post_type=shop_coupon" target="_blank" rel="noopener noreferrer">核查 WooCommerce 优惠券 ↗</a>
        </section>

        <form id="kol-create-form" @submit.prevent="submit">
          <p v-if="onboardingToken" data-testid="kol-onboarding-resume" role="status">订单草稿已保留。创建网红并完成开户后返回订单，仍需确认收件地址及商品。</p>
          <section class="erp-form-card" data-testid="kol-preflight">
            <h2 class="erp-form-card-title">第一步：网红账号查重</h2>
            <label class="erp-form-label" for="kol-preflight-username">Username 或社媒主页链接</label>
            <div class="kol-preflight-row">
              <input id="kol-preflight-username" v-model="lookupInput" type="text" class="erp-input" autocomplete="off" placeholder="输入 Username，例如 demo_creator" :readonly="!!verifiedUsername || !!onboardingIdentity" data-testid="kol-preflight-username" @input="resetLookup" @keydown.enter.prevent="!verifiedUsername && checkBeforeFill()">
              <button v-if="!verifiedUsername" type="button" class="erp-btn erp-btn-primary" :disabled="!lookupInput.trim() || lookupState==='checking'" data-testid="kol-preflight-search" @click="checkBeforeFill()">{{lookupState==='checking'?'正在查重…':'查询网红'}}</button>
              <a v-else-if="onboardingToken" href="/kol/orders/create" class="erp-btn erp-btn-secondary">返回订单重新检索</a>
              <button v-else type="button" class="erp-btn erp-btn-secondary" @click="changeIdentity">更换账号</button>
            </div>
            <p v-if="lookupState==='checking'" role="status">正在查询已有网红档案…</p>
            <p v-if="lookupError" role="alert" class="erp-field-error">{{lookupError}}</p>
            <p v-if="identityReady && !visibleDuplicate.exists && !duplicateChecking && !duplicateUnavailable" role="status" data-testid="kol-preflight-clear" class="kol-preflight-success">{{ historicalAccount ? '检测到已有官网账号，填写原账号邮箱后即可建档绑定；不会重复开户或重置密码。' : '未发现重复网红，可以填写资料。' }}</p>
            <p v-else-if="lookupState==='idle'" class="erp-form-helper">先查询是否已有网红，再填写资料。</p>
          </section>
          <KolSmartInput :key="smartInputVersion" @apply="applySmartDraft" />
          <section v-if="visibleDuplicate.exists" data-testid="kol-duplicate-warning" class="erp-form-card" role="status">
            <h2 class="erp-form-card-title">已有网红档案</h2>
            <p>已经存在这个网红，是否重复创建账号？<template v-if="accountLocalFirst">仍可保存独立档案，系统不会重复开户或抢占已有推广账号。</template><template v-else>请使用已有档案。</template></p>
            <a v-if="visibleDuplicate.existing_url" class="erp-btn erp-btn-primary" :href="visibleDuplicate.existing_url + (props.onboardingToken ? '?onboarding_token='+encodeURIComponent(props.onboardingToken) : '')">打开网红档案</a>
            <p v-else class="erp-form-helper">该档案不在你的查看权限内，请联系负责人。</p>
          </section>
          <p v-if="smartWarning" role="alert" data-testid="kol-smart-warning">{{smartWarning}}</p>
          <p v-if="smartProductHint" data-testid="kol-smart-product-hint">产品候选：{{ smartProductHint }}（请在产品选择器核对 SKU）</p>

          <fieldset v-show="identityReady" :disabled="!identityReady" class="kol-preflight-fields" data-testid="kol-create-fields">
          <h2 class="erp-form-card-title">第二步：填写网红资料</h2>
          <!-- Card 1: 基本信息 -->
          <div class="erp-form-card">
            <h2 class="erp-form-card-title">基本信息</h2>
            <div class="erp-form-grid">
              <div class="erp-form-field">
                <label class="erp-form-label">显示名称 <span class="erp-form-required">*</span></label>
                <input v-model="form.display_name" type="text" class="erp-input" :class="{ 'has-error': form.errors.display_name }" maxlength="255" required>
                <p v-if="form.errors.display_name" class="erp-field-error">{{ form.errors.display_name }}</p>
              </div>
              <div class="erp-form-field">
                <label for="kol-nationality-country" class="erp-form-label">国籍地</label>
                <CountrySelect id="kol-nationality-country" v-model="form.country_code" data-testid="kol-nationality-country" class="erp-input" :class="{ 'has-error': form.errors.country_code }" placeholder="搜索国家名称 / 代码" />
                <small>国籍地与实际物流收件国家分别记录。</small>
                <p v-if="form.errors.country_code" class="erp-field-error">{{ form.errors.country_code }}</p>
              </div>
              <div class="erp-form-field">
                <label class="erp-form-label">语言</label>
                <select v-model="form.language" class="erp-select" :class="{ 'has-error': form.errors.language }">
                  <option v-for="language in languageOptions" :key="language.value" :value="language.value">{{ language.label }}</option>
                </select>
                <p v-if="form.errors.language" class="erp-field-error">{{ form.errors.language }}</p>
              </div>
              <div class="erp-form-field">
                <label class="erp-form-label">合作类型</label>
                <select v-model="form.cooperation_type" class="erp-select" :class="{ 'has-error': form.errors.cooperation_type }">
                  <option value="免费发帖">免费发帖</option>
                  <option value="长期合作">长期合作</option>
                  <option value="付费发帖">付费发帖</option>
                </select>
                <p v-if="form.errors.cooperation_type" class="erp-field-error">{{ form.errors.cooperation_type }}</p>
              </div>
              <div class="erp-form-field">
                <label class="erp-form-label">加入时间</label>
                <input v-model="form.joined_at" type="date" class="erp-input" :class="{ 'has-error': form.errors.joined_at }">
                <p v-if="form.errors.joined_at" class="erp-field-error">{{ form.errors.joined_at }}</p>
              </div>
              <div class="erp-form-field">
                <label class="erp-form-label">状态 <span class="erp-form-required">*</span></label>
                <div class="erp-segmented">
                  <button type="button" class="erp-segmented-option" :class="{ selected: form.status === 'active' }" @click="form.status = 'active'">活跃</button>
                  <button type="button" class="erp-segmented-option" :class="{ selected: form.status === 'inactive' }" @click="form.status = 'inactive'">停用</button>
                </div>
                <p v-if="form.errors.status" class="erp-field-error">{{ form.errors.status }}</p>
              </div>
              <div class="erp-form-field">
                <label class="erp-form-label">合作阶段 <span class="erp-form-required">*</span></label>
                <select v-model="form.relationship_stage" class="erp-select" :class="{ 'has-error': form.errors.relationship_stage }">
                  <option value="prospect">潜在</option>
                  <option value="contacted">已联系</option>
                  <option value="negotiating">谈判中</option>
                  <option value="cooperating">合作中</option>
                  <option value="long_term">长期合作</option>
                  <option value="paused">暂停</option>
                  <option value="ended">已结束</option>
                </select>
                <p v-if="form.errors.relationship_stage" class="erp-field-error">{{ form.errors.relationship_stage }}</p>
              </div>
              <div v-if="canManageViews" class="erp-form-field">
                <label class="erp-form-label">负责人</label>
                <select v-model="form.owner_id" class="erp-select" :class="{ 'has-error': form.errors.owner_id }">
                  <option v-for="o in ownerOptions" :key="o.value" :value="String(o.value)">{{ o.label }}</option>
                </select>
                <p v-if="form.errors.owner_id" class="erp-field-error">{{ form.errors.owner_id }}</p>
              </div>
              <div v-if="canManageViews" class="erp-form-field">
                <label class="erp-form-label">审批经理</label>
                <select v-model="form.approval_manager_id" class="erp-select"><option value="">未分配</option><option v-for="o in approvalManagerOptions" :key="o.value" :value="String(o.value)">{{ o.label }}</option></select>
                <p class="erp-form-helper">只有该负责人可查看和处理此 KOL 的审批。</p>
              </div>
              <div v-if="canManageViews" class="erp-form-field">
                <label class="erp-form-label">财务负责人</label>
                <select v-model="form.finance_owner_id" class="erp-select"><option value="">未分配</option><option v-for="o in financeOwnerOptions" :key="o.value" :value="String(o.value)">{{ o.label }}</option></select>
                <p class="erp-form-helper">只有该负责人可查看并完成此 KOL 的佣金付款。</p>
              </div>
            </div>
          </div>

          <!-- Card 2: 收件地址 -->
          <div class="erp-form-card">
            <h2 class="erp-form-card-title">收件地址</h2>
            <p class="erp-form-card-helper">联系方式与收件信息集中维护。</p>
            <div class="erp-form-grid kol-address-grid">
              <div class="erp-form-field">
                <label class="erp-form-label">电话</label>
                <input v-model="form.contact_phone" type="text" class="erp-input" :class="{ 'has-error': form.errors.contact_phone }" maxlength="64" placeholder="可选">
                <p v-if="form.errors.contact_phone" class="erp-field-error">{{ form.errors.contact_phone }}</p>
              </div>
              <div class="erp-form-field">
                <label class="erp-form-label">收件人</label>
                <input v-model="form.shipping_recipient_name" type="text" class="erp-input" :class="{ 'has-error': form.errors.shipping_recipient_name }" maxlength="255" placeholder="可选">
                <p v-if="form.errors.shipping_recipient_name" class="erp-field-error">{{ form.errors.shipping_recipient_name }}</p>
              </div>
              <div class="erp-form-field">
                <label class="erp-form-label">现居国家（收件地址）</label>
                <CountrySelect v-model="form.shipping_country" data-testid="kol-shipping-country" class="erp-input" :class="{ 'has-error': form.errors.shipping_country }" placeholder="搜索国家名称 / 代码" />
                <p v-if="form.errors.shipping_country" class="erp-field-error">{{ form.errors.shipping_country }}</p>
              </div>
              <RecipientCustomsField
                :country="form.shipping_country"
                v-model="form.shipping_customs_id"
                :error="form.errors.shipping_customs_id"
              />
              <div class="erp-form-field">
                <label class="erp-form-label">省/州</label>
                <input v-model="form.shipping_province_state" type="text" class="erp-input" :class="{ 'has-error': form.errors.shipping_province_state }" maxlength="128" placeholder="可选">
                <p v-if="form.errors.shipping_province_state" class="erp-field-error">{{ form.errors.shipping_province_state }}</p>
              </div>
              <div class="erp-form-field">
                <label class="erp-form-label">城市</label>
                <input v-model="form.shipping_city" type="text" class="erp-input" :class="{ 'has-error': form.errors.shipping_city }" maxlength="128" placeholder="可选">
                <p v-if="form.errors.shipping_city" class="erp-field-error">{{ form.errors.shipping_city }}</p>
              </div>
              <div class="erp-form-field">
                <label class="erp-form-label">邮政编码</label>
                <input v-model="form.shipping_postal_code" type="text" class="erp-input" :class="{ 'has-error': form.errors.shipping_postal_code }" maxlength="32" placeholder="可选">
                <p v-if="form.errors.shipping_postal_code" class="erp-field-error">{{ form.errors.shipping_postal_code }}</p>
              </div>
              <div class="erp-form-field">
                <label class="erp-form-label">详细地址</label>
                <input v-model="form.shipping_address_line_1" type="text" class="erp-input" :class="{ 'has-error': form.errors.shipping_address_line_1 }" maxlength="255" placeholder="可选">
                <p v-if="form.errors.shipping_address_line_1" class="erp-field-error">{{ form.errors.shipping_address_line_1 }}</p>
              </div>
            </div>
          </div>

          <!-- Card 3: WordPress / Affiliate 账号 -->
          <div class="erp-form-card kol-account-card">
            <h2 class="erp-form-card-title">WordPress / Affiliate 账号</h2>
            <p class="erp-form-card-helper">请统一从 ERP 开户：成功须确认 WordPress、AffiliateWP Active 与 Coupon 全部完成；直接在 WordPress 手工创建可能进入 Pending，需人工审核。已有官网账号身份一致时，复用历史账号及优惠码；身份冲突只阻止，不覆盖。</p>
            <div v-if="!historicalAccount" data-testid="kol-unsynced-reuse" class="mb-3">
              <div class="erp-segmented" role="group" aria-label="官网账号处理方式">
                <button type="button" :aria-pressed="!form.reuse_existing_account" :class="{ active: !form.reuse_existing_account }" @click="form.reuse_existing_account = false">新建官网账号</button>
                <button type="button" :aria-pressed="form.reuse_existing_account" :class="{ active: form.reuse_existing_account }" @click="form.reuse_existing_account = true">绑定已有官网账号</button>
              </div>
              <p v-if="form.reuse_existing_account" class="erp-form-helper">填写原账号邮箱，提交时实时核验并绑定；不新建官网账号。</p>
            </div>
            <div class="kol-credential-rows">
              <div class="erp-form-field">
                <label class="erp-form-label">Username <span class="erp-form-required">*</span></label>
                <input v-model="form.wordpress_username" type="text" autocomplete="username" class="erp-input" :class="{ 'has-error': form.errors.wordpress_username }" required readonly placeholder="已查重的网红用户名">
                <p v-if="form.errors.wordpress_username" class="erp-field-error">{{ form.errors.wordpress_username }}</p>
                <p v-if="duplicateChecking" class="erp-form-helper">正在检查是否已有相同网红…</p>

                <p v-if="duplicateUnavailable" class="erp-field-error" role="alert">{{ accountLocalFirst ? "查重暂不可用，仍可保存档案。" : "暂时无法检查网红是否重复，已停止创建，请稍后重试。" }}</p>
              </div>
              <div v-if="!reuseExisting" class="erp-form-field">
                <label class="erp-form-label">Affiliate Name <span class="erp-form-required">*</span></label>
                <input v-model="form.affiliate_name" type="text" autocomplete="off" class="erp-input" :class="{ 'has-error': form.errors.affiliate_name }" :required="!accountLocalFirst" placeholder="默认与 Username 相同" @input="affiliateNameManuallyEdited = true">
                <p v-if="form.errors.affiliate_name" class="erp-field-error">{{ form.errors.affiliate_name }}</p>
              </div>
              <div v-if="!reuseExisting" class="erp-form-field">
                <label class="erp-form-label">Affiliate URL <span class="erp-form-required">*</span></label>
                <input v-model="form.affiliate_url_slug" type="text" autocomplete="off" class="erp-input" :class="{ 'has-error': form.errors.affiliate_url_slug }" :required="!accountLocalFirst" placeholder="推广链接标识" @input="affiliateUrlManuallyEdited = true">
                <p v-if="form.errors.affiliate_url_slug" class="erp-field-error">{{ form.errors.affiliate_url_slug }}</p>
              </div>
              <div v-if="!reuseExisting" class="kol-password-pair">
                <div class="erp-form-field">
                  <label class="erp-form-label">Password <span class="erp-form-required">*</span></label>
                  <input v-model="form.wordpress_password" type="password" autocomplete="new-password" class="erp-input" :class="{ 'has-error': form.errors.wordpress_password }" minlength="7" pattern="[A-Za-z].{6,}" :required="!accountLocalFirst">
                  <p class="erp-form-helper">英文字母开头，长度大于 6 个字符。</p>
                  <p v-if="form.errors.wordpress_password" class="erp-field-error">{{ form.errors.wordpress_password }}</p>
                </div>
                <div class="erp-form-field">
                  <label class="erp-form-label">确认 Password <span class="erp-form-required">*</span></label>
                  <input v-model="form.wordpress_password_confirmation" type="password" autocomplete="new-password" class="erp-input" :class="{ 'has-error': form.errors.wordpress_password_confirmation }" minlength="7" :required="!accountLocalFirst">
                  <p v-if="form.errors.wordpress_password_confirmation" class="erp-field-error">{{ form.errors.wordpress_password_confirmation }}</p>
                </div>
              </div>
              <div class="erp-form-field kol-credential-secondary">
                <label class="erp-form-label">Email <span class="erp-form-required">*</span></label>
                <input v-model="form.contact_email" type="email" autocomplete="email" class="erp-input" :class="{ 'has-error': form.errors.contact_email }" maxlength="255" required placeholder="name@example.com">
                <p v-if="form.errors.contact_email" class="erp-field-error">{{ form.errors.contact_email }}</p>
              </div>
              <div v-if="!reuseExisting" class="erp-form-field kol-credential-newrow">
                <label class="erp-form-label">Code <span class="erp-form-required">*</span></label>
                <input v-model="form.affiliate_coupon_code" type="text" autocomplete="off" class="erp-input" :class="{ 'has-error': form.errors.affiliate_coupon_code }" maxlength="255" :required="!accountLocalFirst" placeholder="例如 ANDY15">
                <p v-if="form.errors.affiliate_coupon_code" class="erp-field-error">{{ form.errors.affiliate_coupon_code }}</p>
              </div>
              <div v-if="!reuseExisting" class="erp-form-field kol-credential-metadata">
                <label class="erp-form-label">Code 有效期 <span class="erp-form-required">*</span></label>
                <input v-model="form.affiliate_coupon_expiry" type="date" class="erp-input" :class="{ 'has-error': form.errors.affiliate_coupon_expiry }" :required="!accountLocalFirst" @input="couponExpiryManuallyEdited = true">
                <p v-if="form.errors.affiliate_coupon_expiry" class="erp-field-error">{{ form.errors.affiliate_coupon_expiry }}</p>
                <p class="erp-form-helper">默认加入日期顺延三年，可自行修改。</p>
              </div>
              <div class="erp-form-field kol-credential-metadata">
                <label class="erp-form-label">网红链接 <span class="erp-form-required">*</span></label>
                <input v-model="form.kol_profile_url" type="url" class="erp-input" :class="{ 'has-error': form.errors.kol_profile_url }" maxlength="500" required placeholder="https://www.instagram.com/username/">
                <p v-if="form.errors.kol_profile_url" class="erp-field-error">{{ form.errors.kol_profile_url }}</p>
              </div>
            </div>
            <p class="erp-form-helper">前三项默认继承网红 Username，可单独覆盖；Affiliate URL 为推广链接标识，独立标识需 Custom Affiliate Slugs 支持。用户名开户后不可修改；密码不保存到 ERP。</p>
            <p v-if="historicalAccount" class="erp-form-helper kol-historical-account-note" data-testid="kol-historical-account" role="status">已有 WordPress #{{ historicalAccount.wordpress_user_id }} / AffiliateWP #{{ historicalAccount.affiliate_id }}。历史推广链接及优惠码保持不变。</p>
          </div>

          <!-- Card 4: 社交账号 -->
          <div class="erp-form-card">
            <div class="kol-card-header-row">
              <h2 class="erp-form-card-title">社交账号</h2>
              <button type="button" class="erp-btn erp-btn-secondary" @click="addSocialAccount">添加账号</button>
            </div>
            <p v-if="form.social_accounts.length === 0" class="kol-empty-state">暂无社交账号，点击「添加账号」新增。</p>
            <div v-for="(sa, idx) in form.social_accounts" :key="idx" class="kol-sa-row">
              <div class="erp-form-field">
                <label class="erp-form-label">平台</label>
                <select v-model="sa.platform" class="erp-select">
                  <option v-for="p in platformOptions" :key="p.value" :value="p.value">{{ p.label }}</option>
                </select>
                <p v-if="(form.errors as Record<string, string>)[`social_accounts.${idx}.platform`]" class="erp-field-error">{{ (form.errors as Record<string, string>)[`social_accounts.${idx}.platform`] }}</p>
              </div>
              <div class="erp-form-field">
                <label class="erp-form-label">账号名 / Handle</label>
                <input v-model="sa.handle" type="text" class="erp-input" placeholder="可选">
              </div>
              <div class="erp-form-field">
                <label class="erp-form-label">主页链接</label>
                <input v-model="sa.profile_url" type="url" class="erp-input" placeholder="可选">
                <p v-if="(form.errors as Record<string, string>)[`social_accounts.${idx}.profile_url`]" class="erp-field-error">{{ (form.errors as Record<string, string>)[`social_accounts.${idx}.profile_url`] }}</p>
              </div>
              <div class="erp-form-field">
                <label class="erp-form-label">粉丝数</label>
                <input v-model="sa.followers" type="number" min="0" class="erp-input" placeholder="整数，可选">
              </div>
              <div class="erp-form-field">
                <label class="erp-form-label">原始值</label>
                <input v-model="sa.raw_followers_value" type="text" class="erp-input" maxlength="32" placeholder="如 318.2K">
              </div>
              <div class="erp-form-field kol-sa-status">
                <label class="erp-form-label">状态</label>
                <div class="erp-segmented">
                  <button type="button" class="erp-segmented-option" :class="{ selected: sa.is_active }" @click="sa.is_active = true">启用</button>
                  <button type="button" class="erp-segmented-option" :class="{ selected: !sa.is_active }" @click="sa.is_active = false">停用</button>
                </div>
              </div>
              <div class="kol-sa-remove">
                <button type="button" class="erp-btn erp-btn-secondary" @click="removeSocialAccount(idx)">删除</button>
              </div>
            </div>
          </div>

          <!-- Card 5: 业务画像 -->
          <div class="erp-form-card">
            <h2 class="erp-form-card-title">业务画像</h2>
            <div class="erp-form-grid">
              <div class="erp-form-field">
                <label class="erp-form-label">网红分级</label>
                <select v-model="form.level" class="erp-select"><option value="">未分级</option><option value="头部">头部</option><option value="腰部">腰部</option><option value="尾部">尾部</option><option value="素人">素人</option></select>
              </div>
              <div class="erp-form-field">
                <label class="erp-form-label">性别</label>
                <select v-model="form.gender" class="erp-select"><option value="">未指定</option><option value="男">男</option><option value="女">女</option><option value="女同">女同</option><option value="男同">男同</option><option value="其他">其他</option></select>
              </div>
              <div class="erp-form-field">
                <label class="erp-form-label">主营品类</label>
                <select v-model="form.categories" class="erp-select"><option value="">未指定</option><option value="Lifestyle">Lifestyle</option><option value="Beauty">Beauty</option><option value="Fitness">Fitness</option><option value="漫画">漫画</option><option value="家居">家居</option><option value="色情">色情</option><option value="其他">其他</option></select>
              </div>
              <div class="erp-form-field">
                <label class="erp-form-label">内容形式</label>
                <select v-model="form.content_format" class="erp-select"><option value="">未指定</option><option value="图文">图文</option><option value="短视频">短视频</option><option value="直播">直播</option><option value="图文+视频">图文+视频</option><option value="混合">混合</option></select>
              </div>
              <div class="erp-form-field">
                <label class="erp-form-label">主推产品</label>
                <SkuCombobox v-model="form.products" :search-hint="smartProductHint" />
                <p v-if="form.errors.products" class="erp-field-error">{{ form.errors.products }}</p>
              </div>
              <div class="erp-form-field">
                <label class="erp-form-label">产品数量</label>
                <input v-model="form.product_quantity" type="number" min="0" class="erp-input" placeholder="可选">
              </div>
            </div>
          </div>

          <!-- Card 6: 税务与收款 -->
          <div class="erp-form-card">
            <h2 class="erp-form-card-title">税务与收款</h2>
            <p class="erp-form-card-helper">税务标识符和收款账户为敏感信息，不会显示在红人列表中。</p>
            <div class="erp-form-grid">
              <div class="erp-form-field">
                <label class="erp-form-label">税务标识符（Tax ID）</label>
                <input v-model="form.tax_id" type="text" class="erp-input" :class="{ 'has-error': form.errors.tax_id }" maxlength="128" placeholder="可选">
                <p v-if="form.errors.tax_id" class="erp-field-error">{{ form.errors.tax_id }}</p>
              </div>
              <div class="erp-form-field">
                <label class="erp-form-label">收款方式</label>
                <select v-model="form.payout_method" class="erp-select" :class="{ 'has-error': form.errors.payout_method }">
                  <option value="">不指定</option>
                  <option value="paypal">PayPal</option>
                  <option value="bank">银行转账</option>
                  <option value="other">其他</option>
                </select>
                <p v-if="form.errors.payout_method" class="erp-field-error">{{ form.errors.payout_method }}</p>
              </div>
              <div class="erp-form-field kol-span-2">
                <label class="erp-form-label">收款账户</label>
                <input v-model="form.payout_account" type="text" class="erp-input" :class="{ 'has-error': form.errors.payout_account }" maxlength="512" placeholder="PayPal 邮箱 / 银行账号等，可选">
                <p v-if="form.errors.payout_account" class="erp-field-error">{{ form.errors.payout_account }}</p>
              </div>
            </div>
          </div>

          <!-- Card 7: 历史带货记录 -->
          <div class="erp-form-card">
            <div class="kol-card-header-row">
              <h2 class="erp-form-card-title">历史带货记录</h2>
              <button type="button" class="erp-btn erp-btn-secondary" @click="addSalesPerformance">添加记录</button>
            </div>
            <p class="erp-form-card-helper">每条记录代表一次可归因带货事件的数量；历史带货数量为所有记录之和，记录一经保存不可修改。</p>
            <p v-if="form.sales_performance_entries.length === 0" class="kol-empty-state">暂无带货记录，点击「添加记录」新增。</p>
            <div v-for="(perf, idx) in form.sales_performance_entries" :key="idx" class="kol-perf-row">
              <div class="erp-form-field">
                <label class="erp-form-label">数量</label>
                <input v-model="perf.order_count" type="number" min="1" class="erp-input" placeholder="订单数量">
              </div>
              <div class="erp-form-field">
                <label class="erp-form-label">日期</label>
                <input v-model="perf.recorded_at" type="date" class="erp-input">
              </div>
              <div class="erp-form-field">
                <label class="erp-form-label">来源</label>
                <input v-model="perf.source" type="text" class="erp-input" maxlength="64" placeholder="可选">
              </div>
              <div class="erp-form-field">
                <label class="erp-form-label">备注</label>
                <input v-model="perf.note" type="text" class="erp-input" maxlength="1000" placeholder="可选">
              </div>
              <div class="kol-sa-remove">
                <button type="button" class="erp-btn erp-btn-secondary" @click="removeSalesPerformance(idx)">删除</button>
              </div>
            </div>
          </div>

          <!-- Card 8: 内部运营信息 -->
          <div class="erp-form-card">
            <h2 class="erp-form-card-title">内部运营信息</h2>
            <div class="erp-form-grid">
              <div class="erp-form-field">
                <label class="erp-form-label">内部联系人</label>
                <input v-model="form.internal_contact" type="text" class="erp-input" maxlength="255" placeholder="可选">
              </div>
              <div class="erp-form-field">
                <label class="erp-form-label">MCN 机构</label>
                <input v-model="form.mcn_agency" type="text" class="erp-input" maxlength="255" placeholder="可选">
              </div>
              <div class="erp-form-field">
                <label class="erp-form-label">是否 MCN 管理</label>
                <div class="erp-segmented">
                  <button type="button" class="erp-segmented-option" :class="{ selected: form.is_mcn_managed }" @click="form.is_mcn_managed = true">是</button>
                  <button type="button" class="erp-segmented-option" :class="{ selected: !form.is_mcn_managed }" @click="form.is_mcn_managed = false">否</button>
                </div>
              </div>
            </div>
          </div>

          <!-- Card 9: 备注 -->
          <div class="erp-form-card">
            <h2 class="erp-form-card-title">备注</h2>
            <div class="erp-form-field">
              <label class="erp-form-label">备注内容</label>
              <textarea v-model="form.notes" class="erp-textarea" maxlength="5000" placeholder="可选" />
              <p v-if="form.errors.notes" class="erp-field-error">{{ form.errors.notes }}</p>
            </div>
          </div>

          </fieldset>
        </form>
      </div>
    </div>
  </AuthenticatedLayout>
</template>

<style scoped>
.kol-preflight-row{display:flex;gap:10px;align-items:center;flex-wrap:wrap}
.kol-preflight-row input{flex:1;min-width:180px}
.kol-preflight-fields{border:0;padding:0;margin:0;min-width:0}
.kol-preflight-success{color:#22806b;margin:10px 0 0}

.kol-create-provider-blocked { border: 1px solid #f59e0b; border-left: 4px solid #d97706; border-radius: 8px; background: #fffbeb; padding: 12px 14px; margin: 8px 0 16px; color: #78350f; font-size: 13px; }
.kol-create-provider-blocked strong { font-size: 14px; }
.kol-create-provider-blocked p { margin: 5px 0; }
.kol-create-provider-blocked a { color: #92400e; text-decoration: underline; font-weight: 600; margin-right: 16px; }

.kol-sticky-header {
  position: sticky;
  top: 0;
  z-index: 30;
  background: var(--erp-page-bg, #f8fafc);
  padding-block: 12px;
}

.kol-header-actions {
  display: flex;
  gap: 8px;
  align-items: center;
  justify-content: flex-end;
}

.kol-kicker {
  font-size: 13px;
  color: #7a8c94;
  margin: 0 0 4px;
}

.kol-address-column {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 12px;
  max-width: 760px;
}

.kol-card-header-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 12px;
}

.kol-card-header-row .erp-form-card-title {
  margin: 0;
}

.kol-empty-state {
  font-size: 13px;
  color: #7a8c94;
  padding: 8px 0;
}

.kol-sa-row {
  display: grid;
  grid-template-columns: 1fr 1fr 1fr 1fr 1fr auto auto;
  gap: 12px;
  align-items: end;
  padding: 12px 0;
  border-top: 1px solid #e4eaed;
}

.kol-sa-row:first-of-type {
  border-top: none;
}

.kol-perf-row {
  display: grid;
  grid-template-columns: 1fr 1fr 1fr 2fr auto;
  gap: 12px;
  align-items: end;
  padding: 12px 0;
  border-top: 1px solid #e4eaed;
}

.kol-perf-row:first-of-type {
  border-top: none;
}

.kol-sa-status {
  min-width: 100px;
}

.kol-sa-remove {
  display: flex;
  align-items: flex-end;
  padding-bottom: 0;
}

.kol-address-grid {
  grid-template-columns: repeat(2, minmax(0, 1fr));
}

.kol-span-2 {
  grid-column: span 2;
}

.kol-action-bar {
  justify-content: flex-end;
}

@media (max-width: 767px) {
  .kol-address-grid {
  grid-template-columns: repeat(2, minmax(0, 1fr));
}

.kol-span-2 {
    grid-column: span 1;
  }

  .kol-sa-row,
  .kol-perf-row {
    grid-template-columns: 1fr;
  }
}
.kol-historical-account-note { display: block; width: 100%; margin-top: 8px; white-space: normal; overflow-wrap: anywhere; }
.kol-credential-rows { display: grid; grid-template-columns: repeat(12, minmax(0, 1fr)); gap: 12px 18px; align-items: start; }
.kol-credential-rows > .erp-form-field { grid-column: span 4; min-width: 0; }
.kol-credential-rows > .kol-credential-secondary { grid-column: span 6; }
.kol-credential-rows > .kol-credential-newrow { grid-column: 1 / span 4; }
.kol-credential-rows > .kol-credential-metadata { grid-column: span 4; }
.kol-password-pair { grid-column: span 6; display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
@media (max-width: 900px) { .kol-credential-rows > .erp-form-field { grid-column: span 6; } .kol-credential-rows > .kol-credential-newrow { grid-column: 1 / span 6; } .kol-password-pair { grid-column: span 12; } }
@media (max-width: 560px) { .kol-credential-rows > .erp-form-field, .kol-credential-rows > .kol-credential-newrow { grid-column: span 12; } .kol-password-pair { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
</style>
