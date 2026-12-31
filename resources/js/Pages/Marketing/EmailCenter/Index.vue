<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3'
import { computed, ref, watch } from 'vue'
import axios from 'axios'
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue'
import { pilotPageLayout } from '../../../lib/workspaceKeepAlivePilot'
const PageLayout = pilotPageLayout(AuthenticatedLayout)
const inPilotHost = PageLayout !== AuthenticatedLayout
import KolModuleGrid, {type KolModuleColumn} from '../../Kol/Shared/KolModuleGrid.vue'
import AffiliatePanel from './AffiliatePanel.vue'
import ShippingPanel, {type ShippingSettings,type ShippingRecord} from './ShippingPanel.vue'
import type {GridListRow} from '../../../Components/DataGrid/useGlobalGridListAdapter'

type Field={key:string;label:string;type:string;value:string;description?:string;placeholder?:string;editable?:boolean;options?:{label:string;value:string}[]}
type WooRow=GridListRow & {id:string;label:string;status_label:string;provider:string;recipient:string;content_type:string;editor_label:string;source_id:string;revision:string;settings_writable?:boolean;fields:Field[];unsupported_fields:{key:string;label:string;type:string}[]}
type Affiliate={settings:{enabled:boolean;delay_minutes:number;subject:string;body:string};active:boolean;variables:string[];search:string;tasks:{data:GridListRow[];current_page:number;last_page:number;per_page:number;total:number}}
const props=defineProps<{woo:{status:string;items:WooRow[]};affiliate:Affiliate|null;shipping?:{settings:ShippingSettings;records:ShippingRecord[]}|null;wooWriteEnabled:boolean;canManageWoo?:boolean}>()
const initial=new URLSearchParams(usePage().url.split('?')[1]??'').get('tab')
const tab=ref(initial==='erp'&&props.shipping?'erp':initial==='affiliate'&&props.affiliate?'affiliate':initial==='records'&&props.affiliate?'records':'all')
const selected=ref<WooRow|null>(null)
const manageAffiliate=ref(false)
const manageShipping=ref(false)
const shipping=ref(props.shipping)
watch(()=>props.shipping,value=>{shipping.value=value})
const affiliateRow=computed(()=>props.affiliate?[{id:'affiliate:welcome',label:'Affiliate Welcome',status_label:!props.affiliate.active?'未启用':props.affiliate.settings.enabled?'启用':'关闭',provider:'Affiliate Email',recipient:'Affiliate',content_type:'text/html',editor_label:'ERP'}]:[])
const shippingRow=computed(()=>shipping.value?[{id:'erp:shipping_notice',label:'物流单号通知 · Tracking Ready',status_label:shipping.value.settings.enabled&&shipping.value.settings.runtime_ready?'启用':'关闭',provider:'ERP 自动邮件',recipient:'客户 / 网红',content_type:'text/html',editor_label:'ERP'}]:[])
const rows=computed(()=>tab.value==='woo'?props.woo.items:tab.value==='affiliate'?affiliateRow.value:tab.value==='erp'?shippingRow.value:[...props.woo.items,...affiliateRow.value,...shippingRow.value])
const columns:KolModuleColumn[]=[
 {key:'status_label',label:'状态',width:100,kind:'badge'},{key:'label',label:'邮件名称',width:310},{key:'recipient',label:'收件人',width:230},{key:'content_type',label:'内容格式',width:125},{key:'provider',label:'触发系统',width:155},{key:'editor_label',label:'模板来源',width:175},{key:'actions',label:'操作',kind:'actions',width:110,actionsFor:r=>[{label:'管理',onClick:()=>{if(r.id==='erp:shipping_notice'){manageShipping.value=true;manageAffiliate.value=false;selected.value=null}else if(r.id==='affiliate:welcome'){manageAffiliate.value=true;manageShipping.value=false;selected.value=null}else{manageShipping.value=false;selected.value=props.woo.items.find(x=>x.id===r.id)??null;manageAffiliate.value=false;draft.value={};previewHtml.value='';message.value=''}}}]}
]
const appearance=ref<{fields:Field[];revision:string;writable:boolean}|null>(null)
const busy=ref(false)
const message=ref('')
const previewHtml=ref('')
const previewSubject=ref('')
const recipient=ref('')
const desktop=ref(true)
const draft=ref<Record<string,string>>({})
const visibleFields=computed(()=>tab.value==='appearance'?appearance.value?.fields??[]:selected.value?.fields??[])
const valueFor=(f:Field)=>draft.value[f.key]??f.value
const setValue=(key:string,value:string)=>{draft.value={...draft.value,[key]:value}}
const request=async(payload:Record<string,string>)=>{
 if(busy.value)return null
 busy.value=true;message.value=''
 try{return (await axios.post('/marketing/emails/woo',payload)).data.data}
 catch(e){message.value=axios.isAxiosError(e)?String(e.response?.data?.message??'请求失败，请同步后核查。'):'请求失败，请同步后核查。';return null}
 finally{busy.value=false}
}
const openAppearance=async()=>{appearance.value=null;const data=await request({operation:'appearance'});if(data)appearance.value=data}
const switchTab=(t:string)=>{tab.value=t;selected.value=null;manageAffiliate.value=false;manageShipping.value=false;draft.value={};previewHtml.value='';message.value='';if(t==='appearance')void openAppearance()}
const saveField=async(f:Field)=>{
 if(!props.wooWriteEnabled||!f.editable||busy.value)return
 const global=tab.value==='appearance'
 if(!window.confirm('确认将此字段保存到 WWW 正式邮件配置？'))return
 const payload:Record<string,string>={operation:global?'update_appearance':'update',field:f.key,revision:global?appearance.value?.revision??'':selected.value?.revision??'',value:valueFor(f)}
 if(!global)payload.email_id=selected.value?.source_id??''
 const data=await request(payload)
 if(data){if(global)appearance.value=data;else if(selected.value)selected.value={...selected.value,...data,id:selected.value.id};delete draft.value[f.key];previewHtml.value='';message.value='官网已保存并回读确认。';router.reload({only:['woo']})}
}
const renderPreview=async()=>{if(!selected.value)return;previewHtml.value='';const data=await request({operation:'preview',email_id:selected.value.source_id});if(data){previewSubject.value=data.subject;previewHtml.value='<!doctype html><html><head><meta http-equiv="Content-Security-Policy" content="default-src &apos;none&apos;; style-src &apos;unsafe-inline&apos;; img-src https://www.beyourlover.com data:;"></head><body>'+data.html+'</body></html>'}}
const sendTest=async()=>{if(!selected.value||!recipient.value||!window.confirm('确认只向专用测试邮箱发送一封模拟邮件？'))return;const data=await request({operation:'test',email_id:selected.value.source_id,recipient:recipient.value});if(data)message.value=data.status==='mail_accepted'?'测试邮件已提交 SMTP，需确认收件。':'发送结果待核查，不要重复发送。'}

const refresh=()=>router.reload({only:['woo']})
</script>
<template>
<Head v-if="!inPilotHost" title="网站邮件设置 · BYL ERP"/>
<PageLayout title="网站邮件设置" :breadcrumbs="[{label:'BYL ERP',href:'/dashboard'},{label:'营销',href:'/marketing'},'网站邮件设置']">
<section class="mvp-page">
 <div class="mvp-page-heading"><div class="mvp-actions"><h2>网站邮件设置</h2><button v-for="t in [{id:'all',name:'全部邮件'},{id:'woo',name:'WooCommerce'},...(affiliate?[{id:'affiliate',name:'Affiliate Email'},{id:'records',name:'发送记录'}]:[]),...(shipping?[{id:'erp',name:'ERP 自动邮件'}]:[]),...(canManageWoo!==false?[{id:'appearance',name:'邮件外观'}]:[])]" :key="t.id" class="mvp-button" :class="{'mvp-button-primary':tab===t.id}" @click="switchTab(t.id)">{{t.name}}</button></div><button class="mvp-button" @click="refresh">同步官网配置</button></div>
 <ShippingPanel v-if="shipping&&manageShipping" v-bind="shipping" @close="manageShipping=false" @updated="shipping=$event"/>
 <AffiliatePanel v-else-if="affiliate&&(manageAffiliate||tab==='records')" :key="tab==='records'?'records':'settings'" v-bind="affiliate" :initial-tab="tab==='records'?'records':'settings'"/>
 <div v-else-if="selected||tab==='appearance'" class="mvp-card field-panel">
  <div class="mvp-actions"><h3>{{selected?.label??'邮件外观'}}</h3><button v-if="selected" class="mvp-button" @click="selected=null">返回列表</button><button v-else class="mvp-button" :disabled="busy" @click="openAppearance">重新读取</button></div>
  <p v-if="selected">{{selected.description}}</p>
  <div v-for="field in visibleFields" :key="field.key" class="field-line">
   <label>{{field.label}}
    <textarea v-if="field.type==='textarea'" :value="valueFor(field)" :readonly="!field.editable||!wooWriteEnabled" :placeholder="field.placeholder" rows="3" @input="setValue(field.key,($event.target as HTMLTextAreaElement).value)"/>
    <select v-else-if="field.type==='select'||field.type==='checkbox'" :value="valueFor(field)" :disabled="!field.editable||!wooWriteEnabled" @change="setValue(field.key,($event.target as HTMLSelectElement).value)"><option v-for="opt in field.type==='checkbox'?[{value:'yes',label:'启用'},{value:'no',label:'关闭'}]:field.options??[]" :key="opt.value" :value="opt.value">{{opt.label}}</option></select>
    <input v-else :type="field.type==='color'?'color':field.type==='number'?'number':'text'" :value="valueFor(field)" :placeholder="field.placeholder" :readonly="!field.editable||!wooWriteEnabled" @input="setValue(field.key,($event.target as HTMLInputElement).value)"/>
    <small>{{field.description}}</small>
   </label>
   <button v-if="field.editable&&wooWriteEnabled" class="mvp-button" :disabled="busy||valueFor(field)===field.value" @click="saveField(field)">保存</button>
  </div>
  <p v-if="selected?.unsupported_fields.length">尚未验证的扩展字段：{{selected.unsupported_fields.map(f=>f.label).join('、')}}</p>
  <div v-if="selected&&canManageWoo!==false" class="mvp-actions"><button class="mvp-button" :disabled="busy||!selected.settings_writable" @click="renderPreview">原生预览</button><input v-model="recipient" placeholder="专用测试邮箱" type="email"/><button class="mvp-button" :disabled="busy||!wooWriteEnabled||!selected.settings_writable||!recipient" @click="sendTest">发送测试邮件</button></div>
  <p v-if="message" role="status">{{message}}</p>
  <div v-if="previewHtml"><strong>{{previewSubject}}</strong><div class="mvp-actions"><button class="mvp-button" @click="desktop=true">桌面</button><button class="mvp-button" @click="desktop=false">手机</button></div><iframe :srcdoc="previewHtml" sandbox="" referrerpolicy="no-referrer" title="WooCommerce 原生模拟预览" :style="{width:desktop?'100%':'375px',maxWidth:'100%',height:'650px',border:'1px solid #cbd5e1'}"/></div>
  <small>仅保存明确修改的字段；原生预览使用模拟数据。第三方模板与未验证字段保持只读。{{selected?'模板实际归属：'+selected.editor_label:''}}</small>
 </div>
 <template v-else>
  <KolModuleGrid namespace="grid.settings.global-email.v2" title="邮件通知" :rows="rows" :columns="columns" row-key="id"/>
  <small v-if="woo.status!=='ready'&&tab!=='affiliate'&&tab!=='erp'">官网原生邮件配置暂不可用，未使用静态数据代替；Affiliate 设置仍可独立查看。</small>
 </template>
</section>
</PageLayout>
</template>
<style scoped>
.field-panel{display:grid;gap:12px}.field-panel label{display:grid;gap:5px;font-size:13px}.field-line{display:flex;gap:8px;align-items:end}.field-line label{flex:1}.field-panel input,.field-panel textarea,.field-panel select{border:1px solid #cbd5e1;border-radius:5px;padding:8px;width:100%;background:transparent}.field-panel small{color:#64748b}
</style>
