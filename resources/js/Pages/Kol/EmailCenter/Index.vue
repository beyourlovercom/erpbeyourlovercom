<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue'
import KolModuleGrid, { type KolModuleColumn } from '../Shared/KolModuleGrid.vue'
import type { GridListRow } from '../../../Components/DataGrid/useGlobalGridListAdapter'

const props = defineProps<{
  settings: { enabled: boolean; delay_minutes: number; subject: string; body: string }
  active: boolean
  variables: string[]
  search: string
  tasks: {data: GridListRow[]; current_page: number; last_page: number; per_page: number; total: number}
}>()
const form = useForm({...props.settings})
const tab = ref<'settings'|'records'>('settings')
const preview = ref(false)
const values: Record<string,string> = {user_name:'ExampleCreator',name:'Example Creator',initial_password:'DemoPassword123',coupon_code:'DEMO20',referral_rate:'20%',login_url:'https://www.beyourlover.com/affiliate-login/',referral_url:'https://www.beyourlover.com/ref/examplecreator/'}
const demoBody = computed(()=> '<!doctype html><html><head><meta charset="UTF-8"><meta http-equiv="Content-Security-Policy" content="default-src &apos;none&apos;; style-src &apos;unsafe-inline&apos;;"></head><body>'+ form.body.replace(/\{([^{}]+)\}/g,(_,key:string)=>values[key]??'['+key+']').replace(/\n/g,'<br>') +'</body></html>')
const navigate=(params: Record<string,string|number>)=>router.get('/kol/email-center',{search:props.search,per_page:props.tasks.per_page,...params},{preserveState:true,preserveScroll:true,replace:true})
const cancel=(row:GridListRow)=>{if(window.confirm('确定取消这封尚未发送的欢迎邮件？取消后不自动重发。'))router.post('/kol/email-center/tasks/'+String(row.id)+'/cancel',{}, {preserveScroll:true})}
const columns: KolModuleColumn[]=[
 {key:'kol_id',label:'网红 ID',kind:'link',hrefFor:r=>'/kol/library/'+String(r.kol_id),width:100},
 {key:'recipient',label:'收件邮箱',width:240},{key:'coupon_code',label:'优惠码',width:145},{key:'status_label',label:'邮件状态',width:130},
 {key:'due_at',label:'计划发送（北京时间）',width:185},{key:'sent_at',label:'提交 SMTP 时间',width:185},
 {key:'result_code',label:'结果代码',width:175},{key:'affiliate_id',label:'Affiliate ID',hidden:true},{key:'id',label:'任务编号',hidden:true},{key:'created_at',label:'创建时间',hidden:true},
 {key:'actions',label:'操作',kind:'actions',actionsFor:r=>r.status==='pending'?[{label:'取消发送',onClick:()=>cancel(r)}]:[]}
]
const appendVariable=(v:string)=>{form.body+=' {'+v+'}'}
</script>
<template>
 <Head title="网红邮件管理 · BYL ERP" />
 <AuthenticatedLayout title="网红邮件管理" :breadcrumbs="[{label:'BYL ERP',href:'/dashboard'},{label:'网红',href:'/kol'},'邮件管理']">
  <section class="mvp-page email-center">
   <div class="mvp-page-heading"><div class="mvp-actions"><h2>邮件管理</h2><button class="mvp-button" :class="{'mvp-button-primary':tab==='settings'}" @click="tab='settings'">欢迎邮件</button><button class="mvp-button" :class="{'mvp-button-primary':tab==='records'}" @click="tab='records'">发送记录 · {{tasks.total}}</button></div>
    <div v-if="tab==='settings'" class="mvp-actions"><button class="mvp-button" @click="preview=!preview">{{preview?'关闭预览':'模拟预览'}}</button><button class="mvp-button mvp-button-primary" :disabled="form.processing" @click="form.patch('/kol/email-center/settings',{preserveScroll:true})">保存设置</button></div>
   </div>
   <div v-if="tab==='settings'" class="mail-editor">
    <div class="mvp-card mail-fields">
     <div class="mail-line"><label><input type="checkbox" v-model="form.enabled"> 自动发送欢迎邮件</label><label>发送延时 <select v-model.number="form.delay_minutes"><option :value="0">立即</option><option :value="10">10 分钟</option><option :value="30">30 分钟</option><option :value="60">60 分钟</option><option :value="120">120 分钟</option></select></label></div>
     <label>邮件主题<input v-model="form.subject" maxlength="250"></label><small v-if="form.errors.subject" class="mail-error">{{form.errors.subject}}</small>
     <label>动态变量</label><div class="mail-line variables"><button v-for="v in variables" :key="v" class="mvp-button" type="button" @click="appendVariable(v)">{{'{'+v+'}'}}</button></div>
     <label>邮件正文（HTML）<textarea v-model="form.body" rows="20" spellcheck="false"></textarea></label><small v-if="form.errors.body" class="mail-error">{{form.errors.body}}</small>
    </div>
    <div v-if="preview" class="mvp-card"><strong>模拟预览（非真实账号）</strong><p>{{form.subject}}</p><iframe :srcdoc="demoBody" sandbox="" title="欢迎邮件模拟预览" referrerpolicy="no-referrer"></iframe></div>
   </div>
   <KolModuleGrid v-else namespace="grid.kol.email-center.v1" title="欢迎邮件发送记录" :rows="tasks.data" :columns="columns" :page="tasks" :search="search" row-key="id" @page-change="navigate({page:$event})" @page-size-change="$event!=='all'&&navigate({per_page:$event,page:1})" @search-change="navigate({search:$event,page:1})" />
   <small class="mail-note">{{active?'邮件中心联动已启用':'邮件中心尚未正式启用，保存设置不会发送邮件。'}} 预览仅使用虚构数据；密码不会出现在发送记录中。已提交 SMTP 不等于已送达。暂停自动发送时已排队任务暂停，超期转待核查。</small>
  </section>
 </AuthenticatedLayout>
</template>
<style scoped>
.email-center{display:grid;gap:12px}.mail-editor{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,440px),1fr));gap:12px}.mail-fields{display:grid;gap:10px}.mail-fields label{display:grid;gap:6px;font-size:13px}.mail-line{display:flex;gap:12px;align-items:center;flex-wrap:wrap}.mail-line label{display:flex;align-items:center;gap:8px}.mail-fields input:not([type=checkbox]),.mail-fields textarea,.mail-fields select{border:1px solid #cbd5e1;border-radius:5px;padding:8px;width:100%;background:transparent}.mail-fields textarea{font-family:monospace;font-size:12px;resize:vertical}.variables{gap:5px}.variables button{font-size:11px;padding:4px 7px}.mail-error{color:#b91c1c}.mail-note{color:#64748b}.mail-editor iframe{height:650px;width:100%;border:1px solid #e2e8f0;background:white}
</style>
