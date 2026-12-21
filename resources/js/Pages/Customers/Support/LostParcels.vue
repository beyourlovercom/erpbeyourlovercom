<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import { computed, ref, watch } from 'vue'
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue'

type Row = { id: number; support_ticket_id: number; ticket_number: string | null; warehouse_id: number; order_number: string; tracking_number: string; status: 'open' | 'completed'; created_at: string; completed_at: string | null }
type Page = { data: Row[]; current_page: number; last_page: number; prev_page_url: string | null; next_page_url: string | null }
type ShipmentPair = {order_number: string; tracking_number: string; warehouse: string}
type TicketContext = {id: number; number: string; pairs: ShipmentPair[]}
const props = defineProps<{records: Page; warehouses: Array<{id: number; name: string}>; filters: {warehouse_id?: number; status?: string; ticket_id?: number}; canOperate: boolean; ticketContext: TicketContext | null}>()
const base = '/ticket-os/lost-parcels'
const choice = ref('')
watch(() => props.ticketContext, current => {
    choice.value = current?.pairs.length === 1 ? current.pairs[0].order_number : ''
}, {immediate: true})
const pair = computed(() => props.ticketContext?.pairs.find(p => p.order_number === choice.value))
const form = useForm({ ticket_id: 0, order_number: '', tracking_number: '' })
const outcome = ref('')
const warehouse = ref(String(props.filters.warehouse_id ?? ''))
const status = ref(props.filters.status ?? '')
const exportUrl = computed(() => warehouse.value ? base+'/export?warehouse_id='+encodeURIComponent(warehouse.value) : '')
const csvUrl = computed(()=> {
  const params=new URLSearchParams()
  if(props.filters.warehouse_id) params.set('warehouse_id',String(props.filters.warehouse_id))
  if(props.filters.status) params.set('status',props.filters.status)
  return base+'/export-csv?'+params.toString()
})
const register = () => {
    if (!props.ticketContext || !pair.value || form.processing) return
    form.ticket_id = props.ticketContext.id
    form.order_number = pair.value.order_number
    form.tracking_number = pair.value.tracking_number
    form.post(base,{preserveScroll:true,onSuccess:()=>{outcome.value='已登记。'}})
}
const filter = () => router.get(base,{ticket_id:props.ticketContext?.id,warehouse_id:warehouse.value||undefined,status:status.value||undefined},{preserveScroll:true})
const complete = (row: Row) => {
    if (!window.confirm('已确认仓库赔偿：将运单 '+row.tracking_number+' 标记为已完结？')) return
    router.patch(base+'/'+row.id+'/complete',{confirm_compensated:true},{preserveScroll:true,onSuccess:()=>{outcome.value='已标记为完结。'}})
}
</script>

<template>
    <Head title="物流丢件登记" />
    <AuthenticatedLayout title="物流丢件登记" :breadcrumbs="['工单中心','物流丢件登记']">
        <div class="erp-form-page"><div class="erp-form-content">
            <header class="erp-form-header-row">
                <div><h1 class="erp-form-title">物流丢件登记</h1>
                <p class="erp-form-subtitle">只登记有原始运单的丢件。文件由人工交仓库，确认赔偿后再标记完结。</p></div>
                <Link class="erp-btn erp-btn-secondary" :href="ticketContext ? '/ticket-os/'+ticketContext.id : '/ticket-os'">{{ ticketContext ? '返回当前工单' : '返回工单中心' }}</Link>
            </header>
            <article v-if="canOperate" class="erp-form-card">
                <h2 class="erp-form-card-title">登记原始运单</h2>
                <p v-if="!ticketContext">请从要处理的工单打开丢件登记，以核对已关联订单与原始运单。</p>
                <template v-else>
                    <p>当前工单：{{ ticketContext.number }}</p>
                    <p v-if="!ticketContext.pairs.length">没有可核实的原始运单。请在工单核对关联订单和发货记录。</p>
                    <form v-else class="space-y-3" @submit.prevent="register">
                        <label v-if="ticketContext.pairs.length > 1" class="grid gap-1">
                            选择已关联的订单和原始运单
                            <select v-model="choice" class="erp-select" required>
                                <option disabled value="">选择订单 / 运单</option>
                                <option v-for="p in ticketContext.pairs" :key="p.order_number" :value="p.order_number">{{ p.order_number }} · {{ p.tracking_number }}</option>
                            </select>
                        </label>
                        <dl v-if="pair" class="lost-pair">
                            <div><dt>客户订单号</dt><dd>{{ pair.order_number }}</dd></div>
                            <div><dt>发货仓</dt><dd>{{ pair.warehouse }}</dd></div>
                            <div><dt>原始物流单号</dt><dd>{{ pair.tracking_number }}</dd></div>
                        </dl>
                        <button type="submit" :disabled="!pair || form.processing" class="erp-btn erp-btn-primary">登记丢件</button>
                        <p v-for="(error,key) in form.errors" :key="key" class="text-sm text-red-700">{{ error }}</p>
                    </form>
                </template>
            </article>
            <p aria-live="polite" class="text-sm text-slate-700">{{ outcome }}</p>
            <div class="erp-form-card flex flex-wrap items-end gap-3 text-sm">
                <label class="grid gap-1">发货仓<select v-model="warehouse" class="erp-select" @change="filter"><option value="">全部</option><option v-for="w in warehouses" :key="w.id" :value="String(w.id)">{{ w.name }}</option></select></label>
                <label class="grid gap-1">状态<select v-model="status" class="erp-select" @change="filter"><option value="">全部</option><option value="open">待赔偿</option><option value="completed">已完结</option></select></label>
                <a :href="csvUrl" class="erp-btn erp-btn-secondary">导出当前筛选丢件 CSV</a>
                <a v-if="exportUrl" :href="exportUrl" class="erp-btn erp-btn-secondary">导出此仓待赔偿 XLSX</a>
                <span v-else class="text-slate-600">选择发货仓后可导出待赔偿记录。</span>
            </div>
            <div class="erp-form-card overflow-x-auto">
                <table class="w-full whitespace-nowrap text-left text-sm">
                    <thead class="bg-slate-50"><tr><th class="p-3">工单</th><th class="p-3">客户订单号</th><th class="p-3">物流单号</th><th class="p-3">发货仓</th><th class="p-3">赔偿进度</th><th class="p-3">操作</th></tr></thead>
                    <tbody>
                        <tr v-for="row in records.data" :key="row.id" class="border-t"><td class="p-3"><Link :href="'/ticket-os/'+row.support_ticket_id" class="text-indigo-700">{{ row.ticket_number ?? '—' }}</Link></td><td class="p-3">{{ row.order_number }}</td><td class="p-3">{{ row.tracking_number }}</td><td class="p-3">{{ warehouses.find(w=>w.id===row.warehouse_id)?.name ?? '—' }}</td><td class="p-3">{{ row.status==='completed'?'已完结':'待赔偿' }}</td><td class="p-3"><button v-if="canOperate && row.status==='open'" type="button" class="erp-btn erp-btn-secondary" @click="complete(row)">标记已完结</button></td></tr>
                        <tr v-if="!records.data.length"><td colspan="6" class="p-4 text-slate-600">暂无丢件记录</td></tr>
                    </tbody>
                </table>
            </div>
            <div class="flex gap-4 text-sm"><Link v-if="records.prev_page_url" :href="records.prev_page_url">上一页</Link><span>{{ records.current_page }} / {{ records.last_page }}</span><Link v-if="records.next_page_url" :href="records.next_page_url">下一页</Link></div>
        </div></div>
    </AuthenticatedLayout>
</template>

<style scoped>
.lost-pair{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,160px),1fr));gap:12px}.lost-pair dd{margin:2px 0;font-weight:600;overflow-wrap:anywhere}
</style>
