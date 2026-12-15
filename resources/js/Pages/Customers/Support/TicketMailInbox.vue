<script setup lang="ts">
import {computed,ref} from 'vue'
import {Link} from '@inertiajs/vue3'
import NativeTicketMailPicker from './NativeTicketMailPicker.vue'
defineProps<{mailIntegration?:boolean}>()
const demo=ref(false)
const source=[{id:'DEMO-MAIL-01',sender:'customer@example.invalid',subject:'产品功能异常，需要售后帮助',body:'The product stopped working. Could you help me arrange a replacement?',candidate:'DEMO-ORDER-01',existing:false},{id:'DEMO-MAIL-02',sender:'customer2@example.invalid',subject:'物流包裹尚未收到',body:'The package has not arrived.',candidate:'DEMO-ORDER-02 / DEMO-ORDER-03',existing:true}]
const archived=ref<Record<string,string>>({})
const choice=ref<{id:string;action:string}|null>(null)
const target=ref('DEMO-TKT-01')
const pending=computed(()=>source.filter(m=>!archived.value[m.id]))
const begin=(id:string,action:string)=>{choice.value={id,action};target.value='DEMO-TKT-01'}
const confirm=()=>{if(!choice.value)return;archived.value={...archived.value,[choice.value.id]:choice.value.action==='new'?'DEMO-NEW-'+choice.value.id:target.value};choice.value=null}
const reset=()=>{archived.value={};choice.value=null;demo.value=false}
</script>
<template>
<div class="erp-form-header-row"><div><h1 class="erp-form-title">邮件收件箱</h1><p class="erp-form-subtitle">腾讯企业邮箱 · 来信识别与工单归档</p></div><div class="erp-form-header-actions page-header-actions"><Link href="/ticket-os" class="erp-btn erp-btn-secondary">返回工单中心</Link><button type="button" class="erp-btn erp-btn-secondary" disabled>同步邮件（待接入）</button><button type="button" class="erp-btn erp-btn-primary" @click="demo?reset():demo=true">{{demo?'退出演示':'查看交互演示'}}</button></div></div>
<article class="erp-form-card"><h2 class="erp-form-card-title">待归档来信 {{demo?'('+pending.length+')':''}}</h2><p class="hint">{{mailIntegration?'隔离接口已启用：展示已同步会话候选，不代表待归档队列；请在目标工单核对关联。':'邮件服务尚未接入。仅通过 Mail Center 读取已授权邮箱，邮箱匹配多个订单时由人工核对。'}}</p>
<template v-if="mailIntegration&&!demo"><NativeTicketMailPicker/><p>仅读取已有同步记录；不启动 IMAP 同步。</p></template><template v-else-if="demo"><div class="demo-banner">演示数据 · 不使用真实邮箱、不创建真实工单、不写入 ERP。离开页面自动清空。</div>
<div v-for="m in pending" :key="m.id" class="mail-item"><div class="line"><strong>{{m.subject}}</strong><span>{{m.existing?'多个候选订单':'待识别'}}</span></div><small>{{m.sender}} · {{m.id}}</small><p>{{m.body}}</p><div class="hint">候选订单：{{m.candidate}}（仅凭邮箱不自动绑定）</div><div class="actions"><button type="button" class="erp-btn erp-btn-primary" @click="begin(m.id,'new')">演示转为新工单</button><button type="button" class="erp-btn erp-btn-secondary" @click="begin(m.id,'existing')">演示关联已有工单</button></div></div><p v-if="!pending.length" class="empty">演示来信均已归档。</p>
<div v-if="choice" class="mail-item choice"><h3>{{choice.action==='new'?'演示创建新工单':'演示关联已有工单'}}</h3><label v-if="choice.action==='existing'">选择演示工单<select v-model="target" class="erp-select"><option>DEMO-TKT-01</option><option>DEMO-TKT-02</option></select></label><p>此操作仅改变页面演示状态。</p><div class="actions"><button type="button" class="erp-btn erp-btn-primary" @click="confirm">确认演示归档</button><button type="button" class="erp-btn erp-btn-secondary" @click="choice=null">取消</button></div></div></template><p v-else class="empty">未连接真实邮件，暂无可读取的来信。</p></article>
<article class="erp-form-card"><h2 class="erp-form-card-title">已归档 {{demo?'('+Object.keys(archived).length+')':''}}</h2><template v-if="demo"><div v-for="(v,k) in archived" :key="k" class="mail-item">{{source.find(m=>m.id===k)?.subject}} · {{v}} · 演示归档</div></template><p v-if="!demo||!Object.keys(archived).length" class="empty">暂无已归档记录</p></article>
</template>
<style scoped>.demo-banner{background:#fff3d8;color:#825c18;padding:9px;border-radius:5px;margin:10px 0}.mail-item{border:1px solid #dfe5e7;padding:12px;margin:10px 0;border-radius:6px}.line,.actions{display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap}.actions{justify-content:flex-start;margin-top:8px}.hint,small,.empty{color:#667980;font-size:13px}.empty{text-align:center;padding:24px}.choice label{display:grid;gap:6px;max-width:320px}</style>
