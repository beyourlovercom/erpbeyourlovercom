<script setup lang="ts">
import type { EmailDetail } from '~/types/mail'
import BylBusinessActions from './BylBusinessActions.vue'
const props=defineProps<{source:EmailDetail,disabled:boolean}>()
const emit=defineEmits<{changed:[]}>()
const bylTicketPreview = ref<{ id:number, number?:string, subject?:string, status?:string, priority?:string, assignee?:string, orders?:Array<{id:number,number:string}> } | null>(null)
const bylTicketNotice = ref('')
let ticketEpoch=0
watch(() => props.source?.id, () => { ticketEpoch++; bylTicketPreview.value = null; bylTicketNotice.value = '' })
async function loadBylTicket(ticketId:number) {
  const epoch = ++ticketEpoch
  const source = props.source?.id
  if (!source) return
  if (bylTicketPreview.value?.id === ticketId) { bylTicketPreview.value = null; return }
  bylTicketNotice.value = '加载中…'
  try {
    const detail = await $fetch<NonNullable<typeof bylTicketPreview.value>>('/api/emails/'+encodeURIComponent(source)+'/byl-ticket/'+ticketId)
    if (props.source?.id===source && ticketEpoch===epoch) { bylTicketPreview.value=detail; bylTicketNotice.value='' }
  } catch {
    if (props.source?.id===source && ticketEpoch===epoch) { bylTicketPreview.value=null; bylTicketNotice.value='工单详情不可用或无权限。' }
  }
}

</script>
<template>
  <div class="min-w-0 space-y-3">
        <section v-if="source?.bylOrders?.length || source?.bylTicket?.tickets?.length || source?.bylBusinessUnavailable" class="rounded-[11px] border border-border/70 bg-[var(--koi-sheet-subtle)] p-4">
          <div class="mb-3 text-xs font-medium text-muted-foreground">ERP 关联业务<span v-if="!source?.bylCanManageBusiness"> · 只读</span></div>
          <p v-if="source?.bylBusinessUnavailable" class="text-xs text-muted-foreground">部分业务详情暂不可用，邮件仍可阅读。</p>
          <div v-for="order in source?.bylOrders || []" :key="order.id" class="py-2 text-sm">
            <a v-if="order.url?.startsWith('https://erp.beyourlover.com/')" :href="order.url" target="_blank" rel="noopener noreferrer" class="font-medium text-blue-600 hover:underline">订单 #{{ order.number }}</a><span v-else class="font-medium">订单 #{{ order.number }}</span> · {{ order.status }} <span class="text-xs text-muted-foreground">{{ order.date }}</span>
            <div v-for="part in order.shipping || []" :key="part.tracking_number" class="mt-1 text-xs text-muted-foreground break-all">
              {{ part.label }} · {{ part.tracking_number }} · {{ part.status }} <span v-if="part.description">{{ part.description }}</span>
            </div>
            <div v-if="!order.shipping?.length" class="mt-1 text-xs text-muted-foreground">暂无可显示的物流轨迹</div>
          </div>
          <div v-for="ticket in source?.bylTicket?.tickets || []" :key="ticket.id" class="py-2 text-sm">
            <a v-if="ticket.url?.startsWith('https://erp.beyourlover.com/')" :href="ticket.url" target="_blank" rel="noopener noreferrer" class="font-medium text-blue-600 hover:underline">工单 #{{ String(ticket.number || ticket.id).replace(/^#/,'') }}</a><span v-else class="font-medium">工单 #{{ String(ticket.number || ticket.id).replace(/^#/,'') }}</span> · {{ ticket.subject || ticket.status }}
            <button type="button" class="ml-2 text-xs text-blue-600 hover:underline" @click="loadBylTicket(ticket.id)">{{ bylTicketPreview?.id===ticket.id ? '收起' : '查看详情' }}</button>
            <div v-if="bylTicketPreview?.id===ticket.id" class="mt-2 rounded-lg border border-border/60 p-2 text-xs leading-relaxed">
              <p>状态：{{ bylTicketPreview.status }}　优先级：{{ bylTicketPreview.priority || '—' }}</p>
              <p>负责人：{{ bylTicketPreview.assignee || '未分配' }}</p>
              <p v-for="o in bylTicketPreview.orders || []" :key="o.id">关联订单 #{{ o.number }}</p>
            </div>
          </div>
          <p v-if="bylTicketNotice" class="text-xs text-muted-foreground">{{ bylTicketNotice }}</p>
        </section>
        <BylBusinessActions v-if="source?.bylCanManageBusiness" :source="source" :disabled="disabled" @changed="emit('changed')" />
  </div>
</template>
