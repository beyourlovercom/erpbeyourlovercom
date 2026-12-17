<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue'

type Row = { id: number; support_ticket_id: number; warehouse_id: number; order_number: string; tracking_number: string; status: 'open' | 'completed'; created_at: string; completed_at: string | null }
type Page = { data: Row[]; current_page: number; last_page: number; prev_page_url: string | null; next_page_url: string | null }
const props = defineProps<{records: Page; warehouses: Array<{id: number; name: string}>; filters: {warehouse_id?: number; status?: string}; canOperate: boolean}>()
const base = '/ticket-os/lost-parcels'
const query = new URLSearchParams(typeof window === 'undefined' ? '' : window.location.search)
const form = useForm({ ticket_id: query.get('ticket_id') ?? '', order_number: '', tracking_number: '' })
const outcome = ref('')
const warehouse = ref(String(props.filters.warehouse_id ?? ''))
const status = ref(props.filters.status ?? '')
const exportUrl = computed(() => warehouse.value ? base+'/export?warehouse_id='+encodeURIComponent(warehouse.value) : '')
const register = () => form.post(base,{preserveScroll:true,onSuccess:()=>{form.reset('order_number','tracking_number');outcome.value='已登记。'}})
const filter = () => router.get(base,{warehouse_id:warehouse.value||undefined,status:status.value||undefined},{preserveScroll:true})
const complete = (row: Row) => {
    if (!window.confirm('已确认仓库赔偿：将运单 '+row.tracking_number+' 标记为已完结？')) return
    router.patch(base+'/'+row.id+'/complete',{confirm_compensated:true},{preserveScroll:true,onSuccess:()=>{outcome.value='已标记为完结。'}})
}
</script>

<template>
    <Head title="物流丢件登记" />
    <AuthenticatedLayout title="物流丢件登记" :breadcrumbs="['工单中心','物流丢件登记']">
        <div class="mx-auto max-w-screen-xl space-y-4 p-4 sm:p-6">
            <header>
                <Link href="/ticket-os" class="text-sm text-indigo-700">返回工单中心</Link>
                <h1 class="mt-2 text-2xl font-semibold">物流丢件登记</h1>
                <p class="text-sm text-slate-600">只登记有原始运单的丢件。文件由人工交仓库，确认赔偿后再标记完结。</p>
            </header>
            <form v-if="canOperate" class="grid gap-3 rounded border bg-white p-4 sm:grid-cols-[1fr_1fr_1fr_auto]" @submit.prevent="register">
                <label class="grid gap-1 text-sm">工单 ID<input v-model="form.ticket_id" required type="number" min="1" class="rounded border px-2 py-1" /></label>
                <label class="grid gap-1 text-sm">完整客户订单号<input v-model="form.order_number" required maxlength="128" class="rounded border px-2 py-1" /></label>
                <label class="grid gap-1 text-sm">原始物流单号<input v-model="form.tracking_number" required maxlength="128" class="rounded border px-2 py-1" /></label>
                <button type="submit" :disabled="form.processing" class="self-end rounded bg-indigo-700 px-3 py-1.5 text-sm text-white">登记丢件</button>
                <p v-for="(error,key) in form.errors" :key="key" class="text-sm text-red-700 sm:col-span-4">{{ error }}</p>
            </form>
            <p aria-live="polite" class="text-sm text-slate-700">{{ outcome }}</p>
            <div class="flex flex-wrap items-end gap-3 rounded border bg-white p-4 text-sm">
                <label class="grid gap-1">发货仓<select v-model="warehouse" class="rounded border px-2 py-1" @change="filter"><option value="">全部</option><option v-for="w in warehouses" :key="w.id" :value="String(w.id)">{{ w.name }}</option></select></label>
                <label class="grid gap-1">状态<select v-model="status" class="rounded border px-2 py-1" @change="filter"><option value="">全部</option><option value="open">待赔偿</option><option value="completed">已完结</option></select></label>
                <a v-if="exportUrl" :href="exportUrl" class="rounded border px-3 py-1.5 text-indigo-700">导出此仓待赔偿 XLSX</a>
                <span v-else class="text-slate-600">选择发货仓后可导出待赔偿记录。</span>
            </div>
            <div class="overflow-x-auto rounded border bg-white">
                <table class="w-full whitespace-nowrap text-left text-sm">
                    <thead class="bg-slate-50"><tr><th class="p-3">工单</th><th class="p-3">客户订单号</th><th class="p-3">物流单号</th><th class="p-3">发货仓</th><th class="p-3">赔偿进度</th><th class="p-3">操作</th></tr></thead>
                    <tbody>
                        <tr v-for="row in records.data" :key="row.id" class="border-t"><td class="p-3"><Link :href="'/ticket-os/'+row.support_ticket_id" class="text-indigo-700">#{{ row.support_ticket_id }}</Link></td><td class="p-3">{{ row.order_number }}</td><td class="p-3">{{ row.tracking_number }}</td><td class="p-3">{{ warehouses.find(w=>w.id===row.warehouse_id)?.name ?? '—' }}</td><td class="p-3">{{ row.status==='completed'?'已完结':'待赔偿' }}</td><td class="p-3"><button v-if="canOperate && row.status==='open'" type="button" class="text-indigo-700" @click="complete(row)">标记已完结</button></td></tr>
                        <tr v-if="!records.data.length"><td colspan="6" class="p-4 text-slate-600">暂无丢件记录</td></tr>
                    </tbody>
                </table>
            </div>
            <div class="flex gap-4 text-sm"><Link v-if="records.prev_page_url" :href="records.prev_page_url">上一页</Link><span>{{ records.current_page }} / {{ records.last_page }}</span><Link v-if="records.next_page_url" :href="records.next_page_url">下一页</Link></div>
        </div>
    </AuthenticatedLayout>
</template>
