<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3'
import { ref } from 'vue'
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue'
import { currentCsrfHeaders } from '../../lib/csrfHeaders'

type Settings = {enabled:boolean; threshold_usd:number; revision:number}
type Cost = { total_cny:number|null; known_subtotal_cny:number|null; groups?:Array<{warehouse_name:string; status:string; amount_cny:number|null}> }
type Review = { fingerprint:string; reasons:string[]; estimated_total_usd:number|null; threshold_usd:number }
type Row = {id:number; order_id:number; order_number:string|null; submitter:string|null; submitted_at:string|null; review:Review|null; cost:Cost|null}
const props = defineProps<{configuration:Settings; integrationReady:boolean; reviews:{data:Row[]; total:number; current_page:number; last_page:number}}>()
const configuration = ref({...props.configuration})
const saving = ref(false)
const feedback = ref('')
const notes = ref<Record<number,string>>({})
const actuals = ref<Record<number,string>>({})
const deciding = ref<number|null>(null)
type Comparison={selected_estimated_usd:number|null;alternatives:Array<{plan_key:string;label:string;warehouses:string[];estimated_usd:number;estimated_savings_usd:number|null}>;unverified_count:number;unexamined_count:number;message:string}
const comparisons=ref<Record<number,Comparison>>({})
const comparing=ref<number|null>(null)
async function compare(row:Row){
  if(comparing.value!==null||!row.review?.fingerprint)return
  comparing.value=row.id;feedback.value=''
  try{
    const response=await fetch('/logistics/allocation-cost-review/'+row.order_id+'/alternatives?fingerprint='+encodeURIComponent(row.review.fingerprint),{credentials:'same-origin',headers:{Accept:'application/json'}})
    const result=await response.json()
    if(!response.ok)throw new Error(result.message||'费用比较失败')
    comparisons.value[row.id]=result
  }catch(e){feedback.value=e instanceof Error?e.message:'费用比较失败'}
  finally{comparing.value=null}
}

async function decide(row:Row,decision:'approve'|'reject'){
  if(deciding.value!==null||!row.review?.fingerprint)return
  if(!notes.value[row.id]?.trim()){feedback.value='请填写审核原因';return}
  deciding.value=row.id;feedback.value=''
  try{
    const response=await fetch('/logistics/allocation-cost-review/'+row.order_id+'/decide',{
      method:'POST',credentials:'same-origin',
      headers:{Accept:'application/json','Content-Type':'application/json',...currentCsrfHeaders()},
      body:JSON.stringify({decision,note:notes.value[row.id],fingerprint:row.review.fingerprint,actual_usd:actuals.value[row.id]||null}),
    })
    const result=await response.json()
    if(!response.ok)throw new Error(Object.values(result.errors??{}).flat().join('；')||result.message||'审核失败')
    feedback.value=decision==='approve'?'审核通过，已进入原有物流流程':'已驳回，请运营重新分仓'
    router.reload({only:['reviews']})
  }catch(e){feedback.value=e instanceof Error?e.message:'审核失败'}
  finally{deciding.value=null}
}
const labels:Record<string,string> = {above_threshold:'预计运费超标',multiple_warehouses:'多仓分仓',incomplete_cost:'运费无法完整估算',usd_fx_unavailable:'美元汇率缺失'}
async function save(){
  if(saving.value)return
  const returnPending=!configuration.value.enabled && props.reviews.total>0
  if(returnPending&&!window.confirm('关闭审核将撤回全部待审核方案，退回待分仓，不会自动发货。确认关闭？'))return
  saving.value=true; feedback.value=''
  try{
    const response=await fetch('/logistics/allocation-cost-review/settings',{
      method:'PATCH',credentials:'same-origin',
      headers:{Accept:'application/json','Content-Type':'application/json',...currentCsrfHeaders()},
      body:JSON.stringify({enabled:configuration.value.enabled,threshold_usd:configuration.value.threshold_usd,expected_revision:configuration.value.revision,return_pending:returnPending}),
    })
    const result=await response.json()
    if(!response.ok)throw new Error(Object.values(result.errors??{}).flat().join('；')||result.message||'设置保存失败')
    configuration.value=result
    feedback.value='已保存审核配置'
    router.reload({only:['configuration','reviews']})
  }catch(e){feedback.value=e instanceof Error?e.message:'设置保存失败'}
  finally{saving.value=false}
}
</script>
<template>
  <Head title="分仓费用审核 · BYL ERP"/>
  <AuthenticatedLayout title="分仓费用审核" :breadcrumbs="['BYL ERP','物流','分仓费用审核']">
    <section class="mx-auto space-y-3 p-4">
      <header class="flex flex-wrap items-center gap-3">
        <Link href="/logistics/wait-stock" class="text-sm underline">待分仓</Link>
        <h1 class="font-semibold">分仓费用审核 ({{ reviews.total }})</h1>
        <label class="flex items-center gap-2 text-sm"><input v-model="configuration.enabled" type="checkbox" :disabled="saving||(!integrationReady&&!configuration.enabled)">启用审核</label>
        <label class="flex items-center gap-2 text-sm">阈值 USD <input v-model.number="configuration.threshold_usd" type="number" min="0" max="999999" step="0.01" class="w-24 rounded border p-1"></label>
        <button type="button" class="rounded border px-3 py-1 text-sm" :disabled="saving" @click="save">保存</button>
      </header>
      <p v-if="feedback" role="status" class="text-sm">{{ feedback }}</p>
      <div class="overflow-x-auto">
        <table class="w-full border-collapse text-left text-sm">
          <thead><tr class="border-b"><th>订单</th><th>提交人 / 时间</th><th>预计 USD</th><th>审核原因</th><th>当前方案费用明细</th><th>操作</th></tr></thead>
          <tbody>
            <tr v-for="row in reviews.data" :key="row.id" class="border-b align-top">
              <td class="p-2">{{ row.order_number||row.order_id }}</td>
              <td class="p-2">{{ row.submitter||'未确认' }} · {{ row.submitted_at }}</td>
              <td class="p-2">{{ row.review?.estimated_total_usd==null?'未知':'$'+row.review.estimated_total_usd.toFixed(2) }}</td>
              <td class="p-2">{{ row.review?.reasons.map(r=>labels[r]||r).join(' / ')||'需核实' }}</td>
              <td class="p-2"><div v-for="(group,i) in row.cost?.groups??[]" :key="i">{{ group.warehouse_name }} · {{ group.amount_cny==null?'未知':'¥'+group.amount_cny.toFixed(2) }} · {{ group.status==='estimated'?'完整估算':'费用不完整' }}</div>
                <button type="button" class="mt-1 rounded border px-2 py-1" :disabled="comparing!==null" @click="compare(row)">比较可行方案</button>
                <div v-if="comparisons[row.id]" class="mt-2 space-y-1 text-xs">
                  <div>当前实时估算：{{ comparisons[row.id].selected_estimated_usd==null?'未知':'$'+comparisons[row.id].selected_estimated_usd!.toFixed(2) }}</div>
                  <div v-for="alternative in comparisons[row.id].alternatives" :key="alternative.plan_key">
                    {{ alternative.warehouses.join(' + ') }} · ${{ alternative.estimated_usd.toFixed(2) }}
                    <strong v-if="alternative.estimated_savings_usd!==null&&alternative.estimated_savings_usd>0" class="text-green-700">预计节省 ${{ alternative.estimated_savings_usd.toFixed(2) }}</strong>
                  </div>
                  <div v-if="!comparisons[row.id].alternatives.length">暂无完整可比报价</div>
                  <div v-if="comparisons[row.id].unverified_count||comparisons[row.id].unexamined_count">未核实 {{ comparisons[row.id].unverified_count }}；未测算 {{ comparisons[row.id].unexamined_count }}</div>
                </div>
              </td>
              <td class="p-2 min-w-48">
                <textarea v-model="notes[row.id]" placeholder="审核原因（必填）" maxlength="1000" class="w-full rounded border p-1" rows="2"></textarea>
                <input v-model="actuals[row.id]" type="number" min="0" step="0.01" placeholder="已核实费用 USD（可选）" class="w-full rounded border p-1">
                <div class="mt-1 flex gap-2">
                  <button type="button" class="rounded border px-2 py-1" :disabled="deciding!==null" @click="decide(row,'reject')">驳回</button>
                  <button type="button" class="rounded border px-2 py-1" :disabled="deciding!==null" @click="decide(row,'approve')">通过</button>
                </div>
              </td>
            </tr>
            <tr v-if="!reviews.data.length"><td colspan="6" class="p-3 text-center">暂无待审核订单</td></tr>
          </tbody>
        </table>
      </div>
      <div class="flex items-center justify-end gap-3 text-sm">
        <Link v-if="reviews.current_page>1" :href="'?page='+(reviews.current_page-1)">上一页</Link>
        {{ reviews.current_page }} / {{ reviews.last_page }}
        <Link v-if="reviews.current_page<reviews.last_page" :href="'?page='+(reviews.current_page+1)">下一页</Link>
      </div>
      <p v-if="!integrationReady" class="text-xs text-gray-500">当前为开发候选：全链路验收前禁止启用审核。</p>
      <p class="text-xs text-gray-500">未知费用不能作为零成本；预估费用不是实际物流账单。</p>
    </section>
  </AuthenticatedLayout>
</template>
