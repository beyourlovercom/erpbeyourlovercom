<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref } from 'vue'
import {orderGridActions,resolveGridActionChoices,type GridActionChoice,type GridActionDefinition} from '../../../Components/DataGrid/gridActionPreference'

type Row = { id:number; review_status:string; shipment_status?:string; tracking_sync_code?:string; tracking_sync_reason?:string }
type Params = {
  data: Row
  actionDefinitions?:GridActionDefinition[]
  getActionDefinitions?:()=>GridActionDefinition[]
  getActionChoices?:()=>GridActionChoice[]
  view: string
  canReview: boolean
  canOperate: boolean
  busy: boolean
  canResumeHold?:(id:number)=>boolean
  resumeHold?:(id:number)=>void
  holdBusy?:()=>boolean
  canTrackingSync?:boolean
  syncEligible?:(id:number)=>boolean
  syncBusy?:()=>boolean
  syncTracking?:(id:number)=>void
  resolveException?:(row:Row)=>void
  canResolveException?:boolean
  exceptionBusy?:()=>boolean
  canRetryShipOut?:(id:number)=>boolean
  retryShipOut?:(id:number)=>void
  canConfirmTakeoverShip?:(id:number)=>boolean
  confirmTakeoverShip?:(id:number)=>void
  canManualTakeover?:(id:number)=>boolean
  manualTakeover?:(id:number)=>void
  canRiskTracking?:(id:number)=>boolean
  canTransferUnsubmitted?:(id:number)=>boolean
  transferUnsubmitted?:(id:number)=>void
  canTransferCancelledMorePlus?:(id:number)=>boolean
  transferCancelledMorePlus?:(id:number)=>void
  canPrepareCancelledRetry?:(id:number)=>boolean
  prepareCancelledRetry?:(id:number)=>void
  cancelledRetryBusy?:(id:number)=>boolean
  native: (row:Row) => void
  approve: (row:Row) => void
  stockout: (row:Row) => void
  restock: (row:Row) => void
  returnAllocation?: (row:Row) => void
  reopen: (row:Row) => void
  reject: (row:Row,reason:string) => void
}
const props = defineProps<{params:Params}>()
const row = computed(()=>props.params.data)
const pending = computed(()=>['待审核','已通过','缺货'].includes(row.value.review_status))
const review = computed(()=>props.params.canReview && props.params.view==='review' && pending.value)
const stockout = computed(()=>props.params.canReview && props.params.view==='stockout'
  && row.value.review_status==='缺货' && row.value.shipment_status==='pending')
const reopened = computed(()=>props.params.canReview && props.params.view==='pending'
  && row.value.review_status==='已通过')
const dailyProvider = computed(()=>['today','today-4px','today-weship'].includes(props.params.view))
const todayReopen = computed(()=>dailyProvider.value && props.params.canReview
  && row.value.review_status==='已通过' && row.value.shipment_status==='pending')
const todaySync = computed(()=>dailyProvider.value && props.params.canTrackingSync
  && !!props.params.syncEligible?.(row.value.id))
const todayRetry = computed(()=>['failed','retry_wait'].includes(row.value.tracking_sync_code??'')
  || !!row.value.tracking_sync_reason)

const rejectOpen = ref(false)
const reason = ref('')
const reasonInput = ref<HTMLInputElement|null>(null)
const rejectTrigger = ref<HTMLButtonElement|null>(null)
const popover = ref<HTMLElement|null>(null)
const overlay = ref({top:0,left:0})
const popoverWidth = 318
const popoverHeight = 111
const reposition = () => {
  if (!rejectOpen.value || !rejectTrigger.value) return
  const rect = rejectTrigger.value.getBoundingClientRect()
  if (rect.bottom<0 || rect.top>window.innerHeight) { closeReason(); return }
  overlay.value={
    left:Math.max(8,Math.min(rect.right-popoverWidth+16,window.innerWidth-popoverWidth-8)),
    top:rect.bottom+popoverHeight+8<=window.innerHeight
      ? rect.bottom+8
      : Math.max(8,rect.top-popoverHeight-8),
  }
}
const onOutside = (event:PointerEvent) => {
  if (!rejectOpen.value) return
  const target=event.target as Node
  if (popover.value?.contains(target) || rejectTrigger.value?.contains(target)) return
  closeReason()
}
const onKeydown = (event:KeyboardEvent) => {
  if (event.key==='Escape') {event.preventDefault();closeReason()}
}
const removeListeners = () => {
  document.removeEventListener('pointerdown',onOutside,true)
  document.removeEventListener('keydown',onKeydown,true)
  window.removeEventListener('resize',reposition)
  window.removeEventListener('scroll',reposition,true)
}
const revealReason = () => {
  if (props.params.busy || rejectOpen.value) return
  rejectOpen.value=true
  reposition()
  document.addEventListener('pointerdown',onOutside,true)
  document.addEventListener('keydown',onKeydown,true)
  window.addEventListener('resize',reposition)
  window.addEventListener('scroll',reposition,true)
  void nextTick(()=>reasonInput.value?.focus())
}
const closeReason = () => {
  rejectOpen.value=false
  reason.value=''
  removeListeners()
}
const submitReject = () => {
  const value=reason.value.trim()
  if (props.params.busy || value.length<3) return
  const target=row.value
  closeReason()
  props.params.reject(target,value)
}
type Action={id:string;label:string;kind?:string;disabled?:boolean;run:()=>void}
const actions=computed(()=>{
  const p=props.params,r=row.value,a:Action[]=[]
  const add=(id:string,label:string,run:()=>void,disabled=false,kind='')=>a.push({id,label,run,disabled,kind})
  if(p.view==='exceptions' && p.canResolveException && p.canConfirmTakeoverShip?.(r.id)){
    add('confirm_takeover_ship','点击发货',()=>p.confirmTakeoverShip?.(r.id),!!p.exceptionBusy?.(),'approve')
    if(p.canRetryShipOut?.(r.id))add('retry_shipout','API 重推',()=>p.retryShipOut?.(r.id),!!p.exceptionBusy?.(),'approve')
    if(p.canTransferCancelledMorePlus?.(r.id))add('transfer_cancelled','核验转美东',()=>p.transferCancelledMorePlus?.(r.id),!!p.exceptionBusy?.(),'approve')
    if(p.canOperate)add('native_operation','原操作',()=>p.native(r),false,'native')
  }else if(p.view==='exceptions' && p.canPrepareCancelledRetry?.(r.id)){
    add('manual_takeover','人工接管',()=>p.prepareCancelledRetry?.(r.id),!!p.cancelledRetryBusy?.(r.id),'approve')
    if(p.canResolveException && p.canTransferCancelledMorePlus?.(r.id))add('transfer_cancelled','核验转美东',()=>p.transferCancelledMorePlus?.(r.id),!!p.exceptionBusy?.(),'approve')
    if(p.canOperate)add('native_operation','原操作',()=>p.native(r),false,'native')
  }else if(p.view==='exceptions' && p.canResolveException && p.resolveException){
    if(p.canTransferUnsubmitted?.(r.id))add('transfer_unsubmitted','原单改仓',()=>p.transferUnsubmitted?.(r.id),!!p.exceptionBusy?.(),'approve')
    add('resolve_exception','解除异常',()=>p.resolveException?.(r),!!p.exceptionBusy?.(),'approve')
    if(p.canManualTakeover?.(r.id))add('manual_takeover','人工接管',()=>p.manualTakeover?.(r.id),!!p.exceptionBusy?.(),'approve')
    if(p.canTransferCancelledMorePlus?.(r.id))add('transfer_cancelled','核验转美东',()=>p.transferCancelledMorePlus?.(r.id),!!p.exceptionBusy?.(),'approve')
    if(p.canOperate)add('native_operation','原操作',()=>p.native(r),false,'native')
  }else if(p.view==='frozen'){
    if(p.canResumeHold?.(r.id))add('resume_hold','恢复待发货',()=>p.resumeHold?.(r.id),!!p.holdBusy?.())
  }else if(review.value){
    add('approve','通过',()=>p.approve(r),p.busy,'approve')
    if(r.review_status!=='缺货')add('stockout','缺货',()=>p.stockout(r),p.busy,'stockout')
    add('reject','驳回',()=>rejectOpen.value?closeReason():revealReason(),p.busy,'reject')
  }else if(stockout.value){
    add('restock','已到货-可发货',()=>p.restock(r),p.busy,'approve')
    if(p.returnAllocation)add('return_allocation','进待分仓',()=>p.returnAllocation?.(r),p.busy)
    if(p.canRiskTracking?.(r.id))add('record_tracking','录入真实物流',()=>p.native(r),false,'native')
  }else if(p.view==='stockout' && p.canRiskTracking?.(r.id))add('record_tracking','录入真实物流',()=>p.native(r),false,'native')
  else if(reopened.value)add('reopen_review','重新审核',()=>p.reopen(r),p.busy)
  else if(dailyProvider.value){
    if(todayReopen.value)add('reopen_review','重新审核',()=>p.reopen(r),p.busy)
    if(todaySync.value)add('sync_tracking',todayRetry.value?'重新同步':'同步官网物流',()=>p.syncTracking?.(r.id),!!p.syncBusy?.(),'native')
  }else if(p.view!=='stockout' && p.canOperate)add('native_operation','原操作',()=>p.native(r),false,'native')
  const defs=p.getActionDefinitions?.()??p.actionDefinitions??[]
  return orderGridActions(a,defs,p.getActionChoices?.()??resolveGridActionChoices(defs))
})
onBeforeUnmount(removeListeners)
</script>
<template>
  <div class="domestic-grid-cell-actions">
    <div class="domestic-grid-cell-main">
      <button v-for="action in actions" :key="action.id" :ref="el => { if(action.id==='reject') rejectTrigger=el as HTMLButtonElement | null }" type="button" :class="action.kind" :disabled="action.disabled" :aria-expanded="action.id==='reject'?rejectOpen:undefined" @click.stop="action.run()">{{action.label}}</button>
      <span v-if="!actions.length">—</span>
    </div>
    <Teleport to="body">
      <div v-if="review && rejectOpen" ref="popover" class="domestic-grid-reject-popover"
        data-testid="domestic-reject-popover" role="group" aria-label="驳回订单"
        :style="{top:overlay.top+'px',left:overlay.left+'px'}" @pointerdown.stop>
        <div class="domestic-grid-reject-title">填写驳回原因</div>
        <input ref="reasonInput" v-model="reason" type="text" maxlength="500" aria-label="驳回原因"
          placeholder="驳回原因（至少3字）" @keydown.enter.stop.prevent="submitReject" />
        <div class="domestic-grid-reject-controls">
          <button type="button" :disabled="params.busy" @click.stop="closeReason">取消</button>
          <button type="button" class="confirm-reject" :disabled="params.busy || reason.trim().length<3"
            @click.stop="submitReject">确认驳回</button>
        </div>
      </div>
    </Teleport>
  </div>
</template>
<!-- AG Grid's dynamic renderer does not inherit Vue scoped attributes; all selectors are namespaced. -->
<style>
.domestic-grid-cell-actions{display:flex;align-items:center;min-height:100%;width:100%;box-sizing:border-box;padding:0 3px;white-space:nowrap}
.domestic-grid-cell-main{display:flex;align-items:center;gap:8px;min-width:0}
.domestic-grid-cell-actions button{height:25px;border:1px solid #cbd5e1;border-radius:4px;padding:0 9px;font-size:12px;background:#fff;cursor:pointer;flex:0 0 auto;line-height:23px}
.domestic-grid-cell-actions .approve{background:#008f7c;color:white;border-color:#008f7c}
.domestic-grid-cell-actions .stockout{color:#af5b09;border-color:#edb875}
.domestic-grid-cell-actions .reject{color:#d73038;border-color:#eab4b4}
.domestic-grid-cell-actions .native{color:#325475}
.domestic-grid-cell-actions button:disabled,.domestic-grid-reject-popover button:disabled{opacity:.45;cursor:not-allowed}
.domestic-grid-reject-popover{position:fixed;z-index:12050;width:318px;box-sizing:border-box;padding:10px 12px;background:#fff;border:1px solid #cbd5e1;border-radius:8px;box-shadow:0 12px 32px rgba(15,23,42,.24);display:flex;flex-direction:column;gap:7px;color:#26364a;font-size:12px}
.domestic-grid-reject-title{font-weight:600}
.domestic-grid-reject-popover input{box-sizing:border-box;width:100%;height:29px;padding:4px 9px;border:1px solid #cbd5e1;border-radius:5px;font-size:12px}
.domestic-grid-reject-controls{display:flex;justify-content:flex-end;gap:8px}
.domestic-grid-reject-controls button{height:27px;padding:0 10px;border:1px solid #cbd5e1;border-radius:5px;background:white;color:#334155;cursor:pointer;font-size:12px}
.domestic-grid-reject-controls .confirm-reject{border-color:#e1a7a7;color:#b3242d}
</style>
