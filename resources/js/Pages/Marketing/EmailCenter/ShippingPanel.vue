<script setup lang="ts">
import { computed, ref } from 'vue'
import axios from 'axios'
export type SenderChoice={sender:string;suggested:boolean;manual_authorized:boolean;verified:boolean;selectable:boolean}
export type ScopeOrder='customer'|'kol_fulfillment'
export type ScopeRules=Record<ScopeOrder,string[]>
export type ScopeChannel={key:string;label:string}
export type ShippingSettings={sender:string;sender_choices:SenderChoice[];scope_rules:ScopeRules;scope_channels:ScopeChannel[];enabled:boolean;runtime_ready:boolean;subject:string;html:string;plain:string;activated_at:string|null}
export type ShippingRecord={id:number;root_order_id:number;sender:string;order_type:ScopeOrder|null;logistics_channel:string|null;fulfillment_order_id:number;shipment_id:number;external_order_number:string|null;erp_order_id:string|null;status:string;result_code:string|null;created_at:string;accepted_at:string|null}
const props=defineProps<{settings:ShippingSettings;records:ShippingRecord[]}>()
const emit=defineEmits<{(e:'close'):void;(e:'updated',data:{settings:ShippingSettings;records:ShippingRecord[]}):void}>()
const cloneScope=(rules:ScopeRules):ScopeRules=>({customer:[...rules.customer],kol_fulfillment:[...rules.kol_fulfillment]})
const scopeKey=(rules:ScopeRules)=>JSON.stringify({customer:[...rules.customer].sort(),kol_fulfillment:[...rules.kol_fulfillment].sort()})
const scopeRows:{key:ScopeOrder;label:string}[]=[{key:'customer',label:'客户订单'},{key:'kol_fulfillment',label:'网红订单'}]
const local=ref({...props.settings,scope_rules:cloneScope(props.settings.scope_rules)})
const savedSender=ref(props.settings.sender)
const savedScope=ref(scopeKey(props.settings.scope_rules))
const scopeChanged=computed(()=>scopeKey(local.value.scope_rules)!==savedScope.value)
const records=ref([...props.records])
const busy=ref(false),message=ref(''),view=ref<'template'|'records'>('template')
const mode=ref('domestic'),desktop=ref(true)
const preview=ref<{subject:string;html:string;text:string;from:string;reply_to:string}|null>(null)
const selectedSender=computed(()=>local.value.sender_choices.find(x=>x.sender===local.value.sender))
const changeSender=()=>{local.value.enabled=false;preview.value=null}
const changeScope=()=>{local.value.enabled=false;preview.value=null}
const payload=()=>({sender:local.value.sender,scope_rules:cloneScope(local.value.scope_rules),enabled:local.value.enabled,subject:local.value.subject,html:local.value.html,plain:local.value.plain})
const url='/marketing/emails/erp/shipping'
const previewHtml=computed(()=>preview.value?'<!doctype html><html><head><meta http-equiv="Content-Security-Policy" content="default-src &apos;none&apos;; style-src &apos;unsafe-inline&apos;; object-src &apos;none&apos;; base-uri &apos;none&apos;; form-action &apos;none&apos;"></head><body>'+preview.value.html+'</body></html>':'')
const error=(e:unknown)=>axios.isAxiosError(e)?String(e.response?.data?.errors?.template?.[0]??e.response?.data?.message??'请求失败，请核对。'):'请求失败，请核对。'
async function render(){if(busy.value)return;busy.value=true;message.value='';preview.value=null
 try{const r=await axios.post(url+'/preview',{...payload(),mode:mode.value});preview.value=r.data}
 catch(e){message.value=error(e)}finally{busy.value=false}}
async function save(){if(busy.value)return;busy.value=true;message.value=''
 try{const r=await axios.patch(url+'/settings',payload());local.value={...r.data.settings,scope_rules:cloneScope(r.data.settings.scope_rules)};savedSender.value=r.data.settings.sender;savedScope.value=scopeKey(r.data.settings.scope_rules);records.value=r.data.records;emit('updated',r.data);message.value='ERP 模板已保存；未发送邮件。'}
 catch(e){message.value=error(e)}finally{busy.value=false}}
const labels:Record<string,string>={pending:'待发送',sending:'发送中',submitted:'已提交待回执',accepted:'SMTP 已接受',uncertain:'结果待核查',failed:'失败（不重试）',skipped:'已跳过',cancelled:'已取消'}
const reasons:Record<string,string>={AUTO_DISABLED:'自动通知关闭',ORDER_NOT_ELIGIBLE:'订单状态/退款/归档不符合',RECIPIENT_UNVERIFIED:'真实收件邮箱缺失或未核实',RECIPIENT_CONFLICT:'收件邮箱不一致',ORDER_NUMBER_UNVERIFIED:'订单号未确认',ORDER_IDENTITY_UNVERIFIED:'网站订单身份未确认',CARRIER_UNVERIFIED:'仓库或物流商未确认',TRACKING_INVALID:'单号无效或占位符',PACKAGE_ITEMS_UNVERIFIED:'包裹商品未核实',PACKAGE_IDENTITY_UNVERIFIED:'包裹身份未核实',PACKAGE_OR_RECIPIENT_CHANGED:'包裹或收件邮箱已变化',PACKAGE_ALREADY_REGISTERED:'同包裹已登记',SCOPE_OR_CLASSIFICATION_CHANGED:'通知范围或物流分类已变化',EVENT_EXPIRED:'事件过期',PROVIDER_FAILED_NO_RETRY:'发送失败，禁止自动重试',SEND_UNCERTAIN:'发送结果不明，禁止重试',INTERRUPTED_NO_RETRY:'发送中断，禁止重试',RECEIPT_IDENTITY_MISMATCH:'回执不匹配',SMTP_ACCEPTED:'SMTP 已接受，不代表确认收件'}
</script>
<template>
<div class="mvp-card shipping-panel" data-testid="shipping-email-panel">
  <div class="mvp-actions"><h3>ERP 自动邮件 · 物流单号通知</h3><button class="mvp-button" @click="emit('close')">返回列表</button></div>
  <div class="mvp-actions"><button class="mvp-button" :class="{'mvp-button-primary':view==='template'}" @click="view='template'">模板设置</button><button class="mvp-button" :class="{'mvp-button-primary':view==='records'}" @click="view='records'">发送记录</button></div>
  <div class="shipping-meta"><div><small>发件人</small><b>BeYourLover &lt;{{local.sender}}&gt;</b></div><div><small>回复地址</small><b>support@beyourlover.com</b></div><div><small>触发</small><b>首次有效真实物流单号保存 / 真实仓库回填</b></div></div>
  <div v-if="view==='template'">
    <label>发件邮箱<select v-model="local.sender" aria-label="发件邮箱" :disabled="busy" @change="changeSender"><option v-for="s in local.sender_choices" :key="s.sender" :value="s.sender" :disabled="!s.selectable">{{s.sender}} · {{s.verified?'自动通知已验证':s.manual_authorized?'已有人工发信 / 自动通知未验证':s.suggested?'推荐 / 未验证':'不可用'}}</option></select></label>
    <p class="shipping-note">切换发件邮箱会先关闭自动通知，保存后按独立发信验证结果启用。原任务发件身份及回执不会改变。</p>
    <div class="shipping-scope" data-testid="shipping-scope-matrix">
      <h4>通知范围 · 订单类型 × 物流渠道</h4>
      <p class="shipping-note">默认客户只通知 WY 单号，网红通知所有物流渠道（含其他/未来物流）。WY 按有效单号前缀识别，优先使用 17TRACK，不改变 ERP 原物流商记录。</p>
      <fieldset v-for="row in scopeRows" :key="row.key" :disabled="busy">
        <legend>{{row.label}}</legend>
        <div class="scope-options"><label v-for="channel in local.scope_channels" :key="channel.key" class="shipping-toggle"><input v-model="local.scope_rules[row.key]" type="checkbox" :value="channel.key" :data-testid="'shipping-scope-'+row.key+'-'+channel.key" @change="changeScope"/> {{channel.label}}</label></div>
      </fieldset>
      <p class="shipping-note">修改范围会先关闭自动通知。保存后才能重新启用；新设置仅对以后首次取得有效单号的包裹生效，不补发历史，不重复发送。</p>
    </div>
    <label class="shipping-toggle"><input v-model="local.enabled" type="checkbox" :disabled="!local.runtime_ready||!selectedSender?.verified||local.sender!==savedSender||scopeChanged||busy"/> 启用自动通知</label>
    <p class="shipping-note" v-if="!local.runtime_ready" role="status">默认关闭：需完成当前专用发件身份验证和开启批准。现有 AfterShip 各运输阶段通知保持不变。模板编辑和模拟预览可独立使用。</p>
    <p class="shipping-note">客户及网红订单按实际包裹一次。仅明确真实单号保存或仓库有效自动回填，不从普通草稿、历史数据或重复同步触发。</p>
    <label>邮件主题<input v-model="local.subject" aria-label="邮件主题" maxlength="250"/></label>
    <label>HTML 正文<textarea v-model="local.html" aria-label="HTML 正文" rows="12" spellcheck="false"/></label>
    <label>纯文本正文<textarea v-model="local.plain" aria-label="纯文本正文" rows="7"/></label>
    <p class="shipping-note">变量：<code v-pre>{{order_number}}</code>、<code v-pre>{{carrier_name}}</code>、<code v-pre>{{tracking_number}}</code>、<code v-pre>{{tracking_url}}</code>、HTML商品行 <code v-pre>{{items_rows_html}}</code>、纯文本商品 <code v-pre>{{items_plain_text}}</code>。</p>
    <div class="mvp-actions"><button class="mvp-button mvp-button-primary" :disabled="busy" @click="save">保存 ERP 模板</button>
      <select v-model="mode" aria-label="模拟配送方式"><option value="domestic">国内 / 17TRACK</option><option value="usps">海外 / USPS</option><option value="dhl">海外 / DHL</option><option value="ups">海外 / UPS</option></select>
      <button class="mvp-button" :disabled="busy" @click="render">模拟预览（不发送）</button></div>
    <div v-if="preview" class="shipping-preview"><strong>{{preview.subject}}</strong><div class="mvp-actions"><button class="mvp-button" @click="desktop=true">桌面</button><button class="mvp-button" @click="desktop=false">手机</button></div><iframe :srcdoc="previewHtml" sandbox="" referrerpolicy="no-referrer" title="ERP 物流通知模拟预览" :style="{width:desktop?'100%':'375px',maxWidth:'100%',height:'730px',border:'1px solid #ddd'}"/><details><summary>纯文本预览</summary><pre>{{preview.text}}</pre></details></div>
  </div>
  <div v-else class="shipping-records">
    <p v-if="!records.length">暂无自动通知任务。</p>
    <table v-else><thead><tr><th>订单号</th><th>包裹 ID</th><th>订单类型</th><th>物流渠道</th><th>发件人</th><th>状态</th><th>结果</th><th>时间</th></tr></thead><tbody><tr v-for="r in records" :key="r.id"><td>{{r.external_order_number||r.erp_order_id||r.root_order_id}}</td><td>{{r.shipment_id}}</td><td>{{r.order_type?(scopeRows.find(x=>x.key===r.order_type)?.label??'—'):'—'}}</td><td>{{r.logistics_channel?(local.scope_channels.find(x=>x.key===r.logistics_channel)?.label??r.logistics_channel):'—'}}</td><td>{{r.sender}}</td><td>{{labels[r.status]??r.status}}</td><td>{{r.result_code?(reasons[r.result_code]??'待核查'):'—'}}</td><td>{{r.accepted_at||r.created_at}}</td></tr></tbody></table>
    <p class="shipping-note">发送结果不明时仅核对原回执，不自动重发。记录不显示客户邮箱、地址或邮件正文。</p>
  </div>
  <p v-if="message" role="status">{{message}}</p>
</div>
</template>
<style scoped>
.shipping-panel{display:grid;gap:14px}.shipping-meta{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:8px;padding:12px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px}.shipping-meta div{display:grid;gap:4px;overflow-wrap:anywhere}.shipping-meta small,.shipping-note{color:#64748b;font-size:13px}.shipping-panel label{display:grid;gap:5px;margin:12px 0;font-weight:600}.shipping-panel label.shipping-toggle{display:flex;align-items:center;gap:8px}.shipping-panel input:not([type=checkbox]),.shipping-panel textarea,.shipping-panel select{border:1px solid #cbd5e1;border-radius:5px;padding:8px;width:100%;background:transparent}.shipping-panel textarea[aria-label="HTML 正文"]{font-family:monospace;font-size:12px}.shipping-panel .mvp-actions select{width:auto}.shipping-scope{padding:12px;border:1px solid #e2e8f0;border-radius:8px}.shipping-scope h4{margin:0 0 5px;font-size:14px;font-weight:650}.shipping-scope fieldset{margin:10px 0;border:1px solid #e2e8f0;border-radius:6px;padding:8px 12px;min-width:0}.shipping-scope legend{font-weight:600;padding:0 4px}.scope-options{display:grid;grid-template-columns:repeat(auto-fit,minmax(155px,1fr));gap:6px}.shipping-panel .scope-options label{margin:3px 0;font-weight:400;overflow-wrap:anywhere}.shipping-preview{display:grid;gap:8px;margin-top:15px}.shipping-preview pre{white-space:pre-wrap}.shipping-records{overflow:auto}.shipping-records table{width:100%;border-collapse:collapse}.shipping-records th,.shipping-records td{padding:8px;border-bottom:1px solid #e2e8f0;text-align:left}
</style>
