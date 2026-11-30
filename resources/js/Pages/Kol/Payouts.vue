<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { Head, router, useForm } from '@inertiajs/vue3'
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue'
import { pilotPageLayout } from '../../lib/workspaceKeepAlivePilot'
const PageLayout = pilotPageLayout(AuthenticatedLayout)
const inPilotHost = PageLayout !== AuthenticatedLayout
import KolModuleGrid, { type KolModuleColumn } from './Shared/KolModuleGrid.vue'
import ColumnSettingsHeader from '../../Components/DataGrid/ColumnSettingsHeader.vue'
import { useAccountGridPreferences, type GridColumnDefinition } from '../../Composables/useAccountGridPreferences'

type Eligible = { referral_id:number; affiliate_id:number; kol_id:number; amount:string; currency:string; order_number:string|null; source_order_number:string|null; order_reference:string; referral_date:string|null }
type RequestRow = { id:number; kol_id:number; affiliate_id:number; amount:string; currency:string; status:string; provider_payout_id:number|null; payout_recipient:string|null; can_approve?:boolean; can_complete?:boolean; paid_at:string|null; requested_by_user_id:number; approved_by_user_id:number|null; referral_ids:number[]; created_at:string|null }
const props = defineProps<{ connectionKey:string; eligible:Eligible[]; requests:RequestRow[]; canRequest:boolean; canApprove:boolean; canManage:boolean }>()
const selected = ref<number[]>([])
const createForm = useForm<{ referral_ids:number[]; payout_request?:string }>({ referral_ids: [] })
const evidence = reactive<Record<number,{transaction:string;paidAt:string}>>({})
const rejectReason = reactive<Record<number,string>>({})
const breadcrumbs = [{ label:'BYL ERP', href:'/dashboard' }, '网红', '结算工作流']
const selectedRows = computed(() => props.eligible.filter(row => selected.value.includes(row.referral_id)))
const selectedTotal = computed(() => selectedRows.value.reduce((sum,row) => sum + Number(row.amount), 0).toFixed(2))
const legacyEligible = ref(false)
const legacyRequests = ref(false)
const eligibleGridRows = computed(() => props.eligible.map(r=>({
  id:r.referral_id, referral_id:r.referral_id, referral:'#'+r.referral_id,
  order:r.order_number || r.source_order_number || '—',
  kol:'KOL #'+r.kol_id, affiliate:'#'+r.affiliate_id,
  amount:r.currency+' '+r.amount, currency:r.currency, date:r.referral_date ? new Date(r.referral_date).toLocaleDateString() : '—',
})))
const eligibleGridColumns:KolModuleColumn[]=[
  {key:'referral',label:'Referral',width:130},{key:'order',label:'ERP订单号',width:185},
  {key:'kol',label:'KOL',width:140},{key:'affiliate',label:'Affiliate',width:120},
  {key:'amount',label:'佣金',width:145},{key:'date',label:'时间',width:140},
]
const requestGridRows = computed(() => props.requests.map(r=>({
  id:r.id, request:'#'+r.id, kol:'KOL #'+r.kol_id, affiliate:'#'+r.affiliate_id,
  amount:r.currency+' '+r.amount, status:r.status, referrals:r.referral_ids.map(id=>'#'+id).join('、'),
  requester:'User #'+r.requested_by_user_id, approver:r.approved_by_user_id ? 'User #'+r.approved_by_user_id : '—',
  provider_payout:r.provider_payout_id ? '#'+r.provider_payout_id : '—', paid_at:r.paid_at || '—',
  can_act:Boolean(r.can_approve || r.can_complete),
})))
const requestGridColumns:KolModuleColumn[]=[
  {key:'request',label:'申请',width:110},{key:'kol',label:'KOL',width:140},
  {key:'affiliate',label:'Affiliate',width:130},{key:'amount',label:'结算金额',width:165},
  {key:'status',label:'状态',width:160,kind:'badge'},
  {key:'referrals',label:'Referral IDs',width:240},
  {key:'requester',label:'申请人',width:150},{key:'approver',label:'审批人',width:150},
  {key:'provider_payout',label:'Provider Payout',width:155},
  {key:'paid_at',label:'付款时间',width:145},
]
const payoutActionRows = computed(() => props.requests.filter(r =>
  (r.can_approve && r.status==='pending_approval') ||
  (r.can_complete && ['approved','provider_error','readback_mismatch'].includes(r.status))))
const updateSelectedFromGrid = (rows:Record<string,unknown>[]) => {
  selected.value=rows.map(r=>Number(r.referral_id)).filter(id=>Number.isSafeInteger(id) && id>0)
}

type ColumnKey = 'order_number' | 'affiliate' | 'commission' | 'date'
const definitions: GridColumnDefinition<ColumnKey>[] = [
  { key: 'order_number', label: 'ERP订单号' }, { key: 'affiliate', label: 'Affiliate / KOL' }, { key: 'commission', label: '佣金' }, { key: 'date', label: '时间' },
]
const { columns, visibleColumns, syncState, toggle, startDrag, drop, reset } = useAccountGridPreferences<ColumnKey>({ namespace: 'grid.kol.payouts.eligible-referrals.v1', definitions, requiredKeys: ['order_number'] })
const selectionValid = computed(() => selectedRows.value.length > 0 && selectedRows.value.length === selected.value.length && new Set(selectedRows.value.map(r=>`${r.affiliate_id}|${r.kol_id}|${r.currency}`)).size === 1)
function submitRequest():void { if(!props.canRequest || !selectionValid.value || createForm.processing) return; createForm.referral_ids=selectedRows.value.map(r=>r.referral_id).sort((a,b)=>a-b); createForm.post('/kol/payouts',{preserveScroll:true,onSuccess:()=>{selected.value=[]}}) }
function syncPayouts():void { if(props.canManage) router.post('/kol/payouts/sync',{}, { preserveScroll:true }) }
function approve(id:number):void { if(props.canApprove) router.post(`/kol/payouts/${id}/approve`,{}, { preserveScroll:true }) }
function reject(id:number):void { const reason=(rejectReason[id]||'').trim(); if(props.canApprove && reason) router.post(`/kol/payouts/${id}/reject`,{reason},{preserveScroll:true}) }
function complete(id:number):void { const e=evidence[id]; if(props.canManage && e?.transaction && e?.paidAt) router.post(`/kol/payouts/${id}/complete`,{paypal_transaction_id:e.transaction,paid_at:e.paidAt},{preserveScroll:true}) }
function ensureEvidence(id:number):{transaction:string;paidAt:string} { return evidence[id] ??= {transaction:'',paidAt:new Date().toISOString().slice(0,10)} }
function money(currency:string,amount:string):string { return `${currency} ${amount}` }
</script>

<template>
  <Head v-if="!inPilotHost" title="结算工作流 · BYL ERP" />
  <PageLayout title="结算工作流" :breadcrumbs="breadcrumbs">
    <section class="mvp-page payout-page">
      <div class="mvp-page-heading payout-heading">
        <div><p class="mvp-kicker">KOL · Payout</p><h2>Commission Payout Workflow</h2><p>Referral 是佣金事实；ERP 先创建结算申请并审批，批准后才允许把人工 PayPal 付款证据写回 AffiliateWP。</p></div>
        <button v-if="canManage" type="button" @click="syncPayouts">同步 Provider Payout</button>
      </div>

      <div v-if="canRequest" class="mvp-card request-card">
        <div class="request-head"><div><strong>新建结算申请</strong><p>只能选择同一 KOL / Affiliate / Currency 的 eligible unpaid Referral。</p></div><div class="request-total"><span>{{ selected.length }} 条</span><strong>{{ selectedRows[0]?.currency || '—' }} {{ selectedTotal }}</strong></div></div>
        <div v-if="createForm.errors.payout_request" class="error">{{ createForm.errors.payout_request }}</div>
        <div class="kol-grid-switch"><span>待结算 Referral · {{ eligible.length }} 条已加载</span>
          <button type="button" data-testid="kol-payout-eligible-grid-toggle" @click="legacyEligible=!legacyEligible">{{ legacyEligible?'切回新表':'查看原表' }}</button>
        </div>
        <KolModuleGrid v-if="!legacyEligible" namespace="grid.kol.payouts.eligible.global.v1"
          title="待结算 Referral" :rows="eligibleGridRows" :columns="eligibleGridColumns"
          :row-key="'referral_id'" :enable-selection="canRequest" :selected-ids="selected"
          @selection-change="updateSelectedFromGrid" />
        <div v-else class="eligible-wrap">
          <table><thead><tr><th></th><th>Referral</th><th v-for="column in visibleColumns" :key="column.key">{{ column.label }}</th><ColumnSettingsHeader :columns="columns" :required-keys="['order_number']" :sync-state="syncState" @toggle="toggle" @start-drag="startDrag" @drop="drop" @reset="reset" /></tr></thead>
            <tbody><tr v-for="row in eligible" :key="row.referral_id"><td><input v-model="selected" type="checkbox" :value="row.referral_id"></td><td>#{{ row.referral_id }}</td><td v-for="column in visibleColumns" :key="column.key"><template v-if="column.key === 'order_number'"><strong>{{ row.order_number ?? '—' }}</strong></template><template v-else-if="column.key === 'affiliate'">Affiliate #{{ row.affiliate_id }} · KOL #{{ row.kol_id }}</template><template v-else-if="column.key === 'commission'">{{ money(row.currency,row.amount) }}</template><template v-else>{{ row.referral_date ? new Date(row.referral_date).toLocaleDateString() : '—' }}</template></td></tr></tbody>
          </table>
        </div>
        <div class="request-actions"><span v-if="selected.length && !selectionValid" class="error">选择项必须属于同一 Affiliate / KOL / Currency。</span><button type="button" :disabled="!selectionValid || createForm.processing" @click="submitRequest">提交审批</button></div>
      </div>

      <div class="mvp-card requests-card">
        <div class="section-title"><strong>结算申请</strong><span>{{ connectionKey }}</span></div>
        <div class="kol-grid-switch"><span>结算申请 · {{ requests.length }} 条已加载</span>
          <button type="button" data-testid="kol-payout-requests-grid-toggle" @click="legacyRequests=!legacyRequests">{{ legacyRequests?'切回新表':'查看原表' }}</button>
        </div>
        <KolModuleGrid v-if="!legacyRequests && requests.length" namespace="grid.kol.payouts.requests.global.v1"
          title="结算申请" :rows="requestGridRows" :columns="requestGridColumns" />
        <div v-if="legacyRequests || payoutActionRows.length" class="requests-list">
          <p v-if="!legacyRequests" class="payout-action-note">待审批 / 待付款证据：以下操作保留原有独立审批与回写校验。</p>
          <article v-for="row in (legacyRequests ? requests : payoutActionRows)" :key="row.id" class="request-row">
            <div class="request-main"><div><strong>#{{ row.id }} · {{ row.status }}</strong><p>Affiliate #{{ row.affiliate_id }} · KOL #{{ row.kol_id }} · Referral {{ row.referral_ids.map(id=>`#${id}`).join(', ') }}</p></div><strong>{{ money(row.currency,row.amount) }}</strong></div>
            <div class="meta"><span>申请人 User #{{ row.requested_by_user_id }}</span><span v-if="row.approved_by_user_id">审批人 User #{{ row.approved_by_user_id }}</span><span v-if="row.provider_payout_id">Provider Payout #{{ row.provider_payout_id }}</span><span v-if="row.can_complete === true && row.payout_recipient">PayPal 收款：{{ row.payout_recipient }}</span></div>
            <div v-if="row.can_approve === true && row.status==='pending_approval'" class="approval-actions"><button type="button" @click="approve(row.id)">批准</button><input v-model="rejectReason[row.id]" placeholder="驳回原因"><button type="button" :disabled="!(rejectReason[row.id]||'').trim()" @click="reject(row.id)">驳回</button></div>
            <div v-if="row.can_complete === true && ['approved','provider_error','readback_mismatch'].includes(row.status)" class="complete-actions"><input v-model="ensureEvidence(row.id).transaction" autocomplete="off" placeholder="PayPal Transaction ID"><input v-model="ensureEvidence(row.id).paidAt" type="date"><button type="button" @click="complete(row.id)">{{ row.status==='approved' ? '确认已付款并写回' : '按原证据重试写回' }}</button></div>
          </article>
        </div>
        <div v-else-if="requests.length === 0" class="empty">暂无结算申请。</div>
      </div>
    </section>
  </PageLayout>
</template>

<style scoped>
.kol-grid-switch{display:flex;justify-content:space-between;align-items:center;gap:10px;margin-top:12px}.kol-grid-switch button{border:1px solid #cbd5e1;border-radius:7px;background:#fff;padding:7px 12px;cursor:pointer}.payout-action-note{font-size:12px;color:#64748b;margin:6px 0}

.payout-page{display:grid;gap:14px}.payout-heading{display:flex;justify-content:space-between;gap:18px;align-items:flex-start}.payout-heading p{max-width:800px}.payout-heading button,.request-actions button,.approval-actions button,.complete-actions button{border:1px solid #cbd5e1;border-radius:8px;background:#fff;padding:9px 13px;cursor:pointer}.request-card,.requests-card{padding:16px}.request-head,.request-main,.section-title,.meta,.request-actions,.approval-actions,.complete-actions{display:flex;align-items:center;gap:12px}.request-head,.request-main,.section-title{justify-content:space-between}.request-head p,.request-main p{margin:4px 0 0;color:#64748b;font-size:12px}.request-total{text-align:right}.request-total span,.request-total strong{display:block}.eligible-wrap{overflow:auto;max-height:420px;margin-top:14px;border:1px solid #e2e8f0;border-radius:8px}.eligible-wrap table{width:100%;min-width:850px;border-collapse:collapse}.eligible-wrap th,.eligible-wrap td{padding:10px 12px;border-bottom:1px solid #e2e8f0;text-align:left;font-size:12px}.request-actions{justify-content:flex-end;margin-top:12px}.error{color:#991b1b;font-size:12px}.section-title span,.meta{color:#64748b;font-size:12px}.requests-list{display:grid;gap:10px;margin-top:12px}.request-row{border:1px solid #e2e8f0;border-radius:10px;padding:13px}.meta{margin-top:8px;flex-wrap:wrap}.approval-actions,.complete-actions{margin-top:10px;flex-wrap:wrap}.approval-actions input,.complete-actions input{border:1px solid #cbd5e1;border-radius:8px;padding:8px 10px;min-width:180px}.empty{padding:42px;text-align:center;color:#64748b}button:disabled{cursor:not-allowed;color:#94a3b8}@media(max-width:900px){.payout-heading,.request-head,.request-main{flex-direction:column;align-items:flex-start}.request-total{text-align:left}}
</style>
