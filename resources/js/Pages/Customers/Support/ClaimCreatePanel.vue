<script setup lang="ts">
import { Link,useForm } from '@inertiajs/vue3'
import { computed } from 'vue'
import { claimKind,claimState } from './claimLabels'
type Order={id:number;number:string;role:string|null;shipment_id?:number|null;tracking:string|null;warehouse:string|null}
type Diagnosis={id:number;responsibility:string;order_item_id:number|null;symptom:string}
const props=defineProps<{ticketId:number;orders:Order[];diagnoses:Diagnosis[];claimLinks:{id:number;kind:string;state:string;counterparty_name:string}[];canManage:boolean}>()
const form=useForm({kind:'logistics',loss_basis:'replacement',factory_proof_type:'',factory_proof_reference:'',replacement_order_id:'' as string|number,original_shipment_id:'' as string|number,diagnosis_id:'' as string|number,company_id:'' as string|number,evidence_reference:'',deadline:''})
const replacements=computed(()=>props.orders.filter(o=>o.role==='replacement'))
const originals=computed(()=>props.orders.filter(o=>o.role!=='replacement'&&o.shipment_id&&o.tracking))
const factoryDiagnoses=computed(()=>props.diagnoses.filter(d=>d.responsibility==='factory'&&d.order_item_id))
const submit=()=>form.transform(d=>({...d,loss_basis:d.kind==='factory'?d.loss_basis:'replacement',replacement_order_id:d.kind==='factory'&&d.loss_basis==='refund_only'?null:d.replacement_order_id,original_shipment_id:d.kind==='logistics'?d.original_shipment_id:null,diagnosis_id:d.kind==='factory'?d.diagnosis_id:null,company_id:d.kind==='factory'?d.company_id:null})).post('/ticket-os/'+props.ticketId+'/claims')
</script>
<template>
<article class="erp-form-card"><h2 class="erp-form-card-title">03 工厂与物流追偿</h2>
<p>工单结案与赔付结清独立。这里只登记实际业务事实，不自动发送索赔或付款。</p>
<div v-for="c in claimLinks" :key="c.id" class="claim-row"><Link :href="'/ticket-os/claims/'+c.id">{{claimKind(c.kind)}} #{{c.id}} · {{c.counterparty_name}}</Link><span>{{claimState(c.state)}}</span></div>
<p v-if="!claimLinks.length">暂无追偿记录</p>
<form v-if="canManage" class="claim-form" @submit.prevent="submit">
<label>追偿类型<select v-model="form.kind" aria-label="追偿类型" class="erp-select"><option value="logistics">物流丢件</option><option value="factory">工厂质量</option></select></label>
<label v-if="form.kind==='factory'">费用来源<select v-model="form.loss_basis" aria-label="费用来源" class="erp-select"><option value="replacement">补发实际费用</option><option value="refund_only">无补发实际退款（单商品已对账）</option></select></label><label v-if="form.kind==='logistics'||form.loss_basis==='replacement'">已关联补发单<select v-model="form.replacement_order_id" aria-label="已关联补发单" class="erp-select" required><option value="">请选择</option><option v-for="o in replacements" :key="o.id" :value="o.id">{{o.number}} · {{o.warehouse??'待分仓'}}</option></select></label>
<template v-if="form.kind==='logistics'"><label>原始丢失包裹<select v-model="form.original_shipment_id" aria-label="原始丢失包裹" class="erp-select" required><option value="">请选择原始包裹</option><option v-for="o in originals" :key="o.id" :value="o.shipment_id">{{o.number}} · {{o.warehouse}} · {{o.tracking}}</option></select></label><p>根据原包裹自动锁定追偿仓库，与补发仓无关。</p></template>
<template v-else><label>已确认的工厂责任记录<select v-model="form.diagnosis_id" aria-label="已确认的工厂责任记录" class="erp-select" required><option value="">请选择</option><option v-for="d in factoryDiagnoses" :key="d.id" :value="d.id">#{{d.id}} · {{d.symptom}}</option></select></label><label>已核实的生产工厂公司 ID<input v-model="form.company_id" type="number" min="1" class="erp-input" required/></label><label>生产工厂证明类型<select v-model="form.factory_proof_type" aria-label="生产工厂证明类型" class="erp-select" required><option value="">请选择</option><option value="purchase_order">采购单</option><option value="production_batch">生产批次</option><option value="invoice">发票</option><option value="factory_confirmation">工厂书面确认</option></select></label><label>生产工厂证明编号<input v-model="form.factory_proof_reference" aria-label="生产工厂证明编号" maxlength="300" required class="erp-input"/></label><Link href="/customers/companies">核对现有公司档案</Link><p>暂未接入 SKU 工厂主数据；不得将品牌、仓库或未经核实的公司自动认作生产工厂。</p></template>
<label>已核实的丢件 / 工厂身份及责任证据<textarea v-model="form.evidence_reference" class="erp-textarea" maxlength="1000" required placeholder="记录实际证明编号、核对结果"/></label>
<label>索赔截止日（按实际合同或仓库规则填写）<input v-model="form.deadline" type="date" class="erp-input"/></label>
<p v-for="(e,k) in form.errors" :key="k" class="erp-field-error">{{e}}</p>
<button class="erp-btn erp-btn-primary" :disabled="form.processing||((form.kind==='logistics'||form.loss_basis==='replacement')&&!replacements.length)">建立待核定追偿</button>
</form>
</article>
</template>
<style scoped>.claim-row{display:flex;flex-direction:column;border-top:1px solid #dfe5e7;padding:8px 0;gap:4px}.claim-form,.claim-form label{display:grid;gap:7px}.claim-form{margin-top:12px}.claim-form p{font-size:12px;color:#667980;margin:0}</style>
