<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { resolveCountry } from '../../lib/countryStandard'
import { trackingLink, type TrackingRule } from '../../lib/trackingLinks'
import { writeReadonlyCellText } from '../DataGrid/readonlyCellClipboard'
type Amounts={subtotal?:string|null;discount?:string|null;shipping?:string|null;tax?:string|null;paid?:string|null}
type Contact={name?:string|null;email?:string|null;recipient?:string|null;address?:string[];phone?:string|null}
type Ticket={id:number;number:string;status:string}
type Detail={
  number?:string|null;date?:string|null;status?:string|null;status_label?:string|null;source?:string|null;source_label?:string|null;
  country?:string|null;region?:string|null;warehouse?:string|null;carrier?:string|null;service?:string|null;tracking?:string|null;shipped_at?:string|null;
  currency?:string|null;payment?:'paid'|'paid_with_refund'|null;amounts?:Amounts|null;contact?:Contact|null;tickets?:Ticket[];tickets_more?:boolean;
  items:{sku?:string|null;summary?:string;quantity:number;subtotal?:string|null}[];more?:boolean
}
const props=defineProps<{path:string;number:string}>()
const emit=defineEmits<{close:[]}>()
const page=usePage()
const rules=computed(()=>((page.props??{}) as {trackingRules?:TrackingRule[]}).trackingRules??[])
const dialog=ref<HTMLDialogElement>()
const detail=ref<Detail>()
const failed=ref('')
const loading=ref(false)
const canRetry=ref(false)
const notice=ref('')
const abort=new AbortController()
const opener=document.activeElement
let noticeTimer:ReturnType<typeof setTimeout>|undefined
const number=computed(()=>detail.value?.number||props.number)
const country=computed(()=>resolveCountry(detail.value?.country)?.zh||detail.value?.country||'')
const region=computed(()=>[detail.value?.country,detail.value?.region].filter(Boolean).join(' · '))
const source=computed(()=>({website:'官网订单',woocommerce:'官网订单',kol:'网红订单',manual_other:'其他手工',manual:'手动创建',collaboration:'合作订单'} as Record<string,string>)[detail.value?.source??'']||detail.value?.source_label||'')
const status=computed(()=>detail.value?.status_label||({pending_shipment:'待发货',shipped:'已发货',completed:'已完结',completed_delivered:'完结&送达',cancelled:'已取消'} as Record<string,string>)[detail.value?.status??'']||'—')
const statusClass=computed(()=>detail.value?.status==='pending_shipment'?'wait':detail.value?.status==='cancelled'?'neutral':'')
const shippedAt=computed(()=>{
  const raw=detail.value?.shipped_at
  if(!raw)return ''
  const parsed=new Date(raw)
  return Number.isFinite(parsed.getTime())?new Intl.DateTimeFormat('sv-SE',{timeZone:'Asia/Shanghai',year:'numeric',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',hourCycle:'h23'}).format(parsed):raw
})
const tracking=computed(()=>detail.value?.tracking?trackingLink(detail.value.carrier,detail.value.tracking,rules.value):null)
const gift=(sku?:string|null)=>sku?.trim().toLowerCase()==='gift'
const itemCount=computed(()=>{
  if(detail.value?.more)return '仅显示前 50 行'
  const items=detail.value?.items??[]
  const regular=items.filter(i=>!gift(i.sku)).reduce((n,i)=>n+i.quantity,0)
  const gifts=items.filter(i=>gift(i.sku)).reduce((n,i)=>n+i.quantity,0)
  return regular+' 件商品'+(gifts?' · '+gifts+' 件赠品':'')
})
function money(value?:string|null,discount=false){
  const v=typeof value==='string'?value.trim():''
  const currency=detail.value?.currency
  if(!currency||!/^[-+]?\d+(?:\.\d{1,2})?$/.test(v))return '—'
  const neg=v.startsWith('-') || (discount && !/^\+?0(?:\.0{1,2})?$/.test(v))
  const [whole,fraction='']=v.replace(/^[-+]/,'').split('.')
  const prefix=({USD:'$',EUR:'€',GBP:'£',CNY:'¥'} as Record<string,string>)[currency]??currency+' '
  return (neg?'−':'')+prefix+whole+'.'+fraction.padEnd(2,'0')
}
const paidLabel=computed(()=>{
  const value=money(detail.value?.amounts?.paid)
  const currency=detail.value?.currency
  return value==='—'||!currency||!['USD','EUR','GBP','CNY'].includes(currency)?value:value+' '+currency
})
const ticketStatus=(v:string)=>({open:'待处理',in_progress:'处理中',waiting_customer:'待客户回复',resolved:'已解决',closed:'已关闭'} as Record<string,string>)[v]||v
const ticketPath=(t:Ticket)=>Number.isSafeInteger(t.id)&&t.id>0?'/ticket-os/'+t.id:undefined
async function copy(value:string,label:string){
  const ok=await writeReadonlyCellText(value,dialog.value)
  notice.value=ok?'已复制'+label:'复制不可用，请手动选择文本'
  clearTimeout(noticeTimer);noticeTimer=setTimeout(()=>notice.value='',1800)
}
type LoadFailure={message:string;retryable:boolean;autoRetry:boolean}
type LoadResult={detail:Detail}|{failure:LoadFailure}|null
const connectionFailure:LoadFailure={message:'无法加载订单快看，网络连接或登录会话可能暂时中断。',retryable:true,autoRetry:true}
const invalidResponse:LoadFailure={message:'无法加载订单快看，服务器返回异常内容。',retryable:true,autoRetry:false}
function statusFailure(status:number):LoadFailure{
  if(status===401)return {message:'无法加载订单快看，登录已失效，请重新登录。',retryable:false,autoRetry:false}
  if(status===403)return {message:'无法加载订单快看，当前账号没有访问权限。',retryable:false,autoRetry:false}
  if(status===404||status===410)return {message:'无法加载订单快看，订单已不存在或不可访问。',retryable:false,autoRetry:false}
  if([408,502,503,504].includes(status))return {message:'无法加载订单快看，服务暂时不可用。',retryable:true,autoRetry:true}
  if(status===429)return {message:'无法加载订单快看，请求过于频繁，请稍后再试。',retryable:false,autoRetry:false}
  return {message:'无法加载订单快看，服务器暂时返回异常。',retryable:status>=500,autoRetry:false}
}
async function attempt(path:string):Promise<LoadResult>{
  try{
    const res=await fetch(path+'?preview=1',{headers:{Accept:'application/json'},redirect:'error',cache:'no-store',signal:abort.signal})
    if(!res.ok)return {failure:statusFailure(res.status)}
    const data=await res.json()
    if(!Array.isArray(data?.items))return {failure:invalidResponse}
    return {detail:data}
  }catch(e){
    if(abort.signal.aborted)return null
    return {failure:e instanceof SyntaxError?invalidResponse:connectionFailure}
  }
}
function waitRetry():Promise<boolean>{
  if(abort.signal.aborted)return Promise.resolve(false)
  return new Promise(resolve=>{
    const done=(retry:boolean)=>{clearTimeout(timer);abort.signal.removeEventListener('abort',cancel);resolve(retry)}
    const cancel=()=>done(false)
    const timer=setTimeout(()=>done(true),350)
    abort.signal.addEventListener('abort',cancel,{once:true})
  })
}
async function load(){
  if(loading.value||abort.signal.aborted)return
  const path=props.path
  if(!/^\/orders\/[1-9][0-9]*$/.test(path)){
    failed.value='无法加载订单快看，订单地址无效。'
    canRetry.value=false
    return
  }
  loading.value=true;failed.value='';canRetry.value=false
  try{
    let result=await attempt(path)
    // Only the same read-only GET is retried, once. Do not retry access denials.
    if(result&&'failure'in result&&result.failure.autoRetry&&await waitRetry())result=await attempt(path)
    if(!result||abort.signal.aborted)return
    if('detail'in result){detail.value=result.detail;return}
    failed.value=result.failure.message
    canRetry.value=result.failure.retryable
  }finally{loading.value=false}
}
onMounted(()=>{
  dialog.value?.showModal()
  void load()
})
onBeforeUnmount(()=>{abort.abort();clearTimeout(noticeTimer);dialog.value?.close();if(opener instanceof HTMLElement)opener.focus({preventScroll:true})})
</script>
<template>
  <dialog ref="dialog" class="order-quick-view" aria-label="订单快看" @cancel.prevent.stop="emit('close')" @click.self="emit('close')">
    <header class="drawer-head"><div>
      <div class="eyebrow">订单快看</div>
      <div class="title-line"><h2 :aria-label="'订单快看 · '+number">{{number}}</h2><button v-if="detail" type="button" class="header-copy" aria-label="复制订单号" @click="copy(number,'订单号')">复制</button><span v-if="detail" class="pill" :class="statusClass">{{status}}</span></div>
      <div v-if="detail" class="quick-meta"><span v-if="detail.date">{{detail.date}}</span><span v-if="detail.date&&source" class="sep">·</span><span v-if="source">{{source}}</span><span v-if="country&&source" class="sep">·</span><span v-if="country">{{country}}</span><span v-if="detail.payment" class="pill">{{detail.payment==='paid_with_refund'?'已付款 · 有退款':'已付款'}}</span></div>
    </div><button class="close" type="button" autofocus title="关闭订单预览" @click="emit('close')"><span aria-hidden="true">×</span> 关闭</button></header>
    <div class="body">
      <div v-if="failed" class="load-failed"><p role="alert">{{failed}}</p><button v-if="canRetry" type="button" @click="load">重新加载</button></div><p v-else-if="!detail" role="status">正在读取订单…</p>
      <template v-else>
        <section class="section"><div class="section-heading"><h3>01　发货与物流</h3><small>{{detail.tracking?'物流信息已录入':'未生成物流单号'}}</small></div>
          <dl class="info">
            <div class="field"><dt>发货仓库</dt><dd :class="{empty:!detail.warehouse}">{{detail.warehouse||'—'}}</dd></div>
            <div class="field"><dt>承运商</dt><dd :class="{empty:!detail.carrier}">{{detail.carrier||'—'}}</dd></div>
            <div class="field"><dt>发货时间</dt><dd :class="{empty:!detail.shipped_at}">{{shippedAt||'—'}}</dd></div>
            <div class="field"><dt>服务类型</dt><dd :class="{empty:!detail.service}">{{detail.service||'—'}}</dd></div>
            <div class="field tracking-field"><dt>物流单号</dt><dd><span class="mono" :class="{empty:!detail.tracking}">{{detail.tracking||'尚未生成'}}</span> <button v-if="detail.tracking" type="button" class="inline-copy" aria-label="复制物流单号" @click="copy(detail.tracking,'物流单号')">复制</button> <a v-if="tracking" :href="tracking.url" target="_blank" rel="noopener noreferrer" class="inline-copy" aria-label="查询物流单号">查询 ↗</a></dd></div>
          </dl>
        </section>
        <section class="section"><div class="section-heading"><h3>02　订单商品</h3><small>{{itemCount}}</small></div>
          <p v-if="!detail.items.length" class="empty">暂无商品明细。</p>
          <div v-else class="table-wrap"><table><colgroup><col :style="{width:detail.amounts?'61%':'80%'}"><col :style="{width:detail.amounts?'14%':'20%'}"><col v-if="detail.amounts" style="width:25%"></colgroup><thead><tr><th>SKU / 商品名称</th><th class="qty">数量</th><th v-if="detail.amounts" class="sum">小计 {{detail.currency||''}}</th></tr></thead><tbody><tr v-for="(item,i) in detail.items" :key="i"><td><span class="sku">{{item.sku||'—'}}</span> <span v-if="gift(item.sku)" class="pill neutral">赠品</span><span class="product">{{item.summary||'—'}}</span></td><td class="qty">{{item.quantity}}</td><td v-if="detail.amounts" class="sum">{{money(item.subtotal)}}</td></tr></tbody></table></div>
          <div v-if="detail.amounts" class="summary-grid"><div><span>商品小计</span><strong>{{money(detail.amounts.subtotal)}}</strong></div><div><span>优惠</span><strong>{{money(detail.amounts.discount,true)}}</strong></div><div><span>运费</span><strong>{{money(detail.amounts.shipping)}}</strong></div><div><span>税费</span><strong>{{money(detail.amounts.tax)}}</strong></div><div class="total"><span>订单实付</span><strong>{{paidLabel}}</strong></div></div>
        </section>
        <section v-if="detail.contact||region" class="section"><div class="section-heading"><h3>03　客户与收货</h3><small v-if="detail.contact">授权可见</small></div>
          <dl class="info"><div v-if="detail.contact" class="field"><dt>客户姓名</dt><dd>{{detail.contact.name||'—'}}</dd></div><div class="field"><dt>收货地区</dt><dd>{{region||'—'}}</dd></div><div v-if="detail.contact?.email" class="field address-field"><dt>电子邮箱</dt><dd>{{detail.contact.email}} <button type="button" class="inline-copy" aria-label="复制电子邮箱" @click="copy(detail.contact.email,'电子邮箱')">复制</button></dd></div></dl>
          <details v-if="detail.contact&&(detail.contact.address?.length||detail.contact.phone)" class="contact"><summary><span>完整收货地址 <span class="contact-caption">按需展开</span></span></summary><dl class="info"><div v-if="detail.contact.recipient" class="field address-field"><dt>收件人</dt><dd>{{detail.contact.recipient}}</dd></div><div class="field address-field"><dt>地址</dt><dd>{{detail.contact.address?.join(', ')||'—'}}</dd></div><div class="field address-field"><dt>联系电话</dt><dd>{{detail.contact.phone||'—'}}</dd></div></dl></details>
        </section>
        <section v-if="detail.tickets?.length" class="section"><div class="section-heading"><h3>04　售后关联</h3><small>只读</small></div><dl v-for="ticket in detail.tickets" :key="ticket.id" class="info ticket-row"><div class="field"><dt>关联工单</dt><dd><a v-if="ticketPath(ticket)" class="link-btn" :href="ticketPath(ticket)" target="_blank" rel="noopener">{{ticket.number}} ↗</a><span v-else>{{ticket.number}}</span></dd></div><div class="field"><dt>售后状态</dt><dd><span class="pill neutral">{{ticketStatus(ticket.status)}}</span></dd></div></dl><p v-if="detail.tickets_more" class="empty">仅显示前 10 张工单；更多请查看完整订单。</p></section>
      </template>
    </div>
    <footer class="foot"><small>只读预览 · 不离开当前工作台</small><a v-if="detail" :href="path" target="_blank" rel="noopener" class="action" aria-label="在新标签打开完整订单 ↗">查看完整订单 ↗</a></footer>
    <div v-if="notice" role="status" class="toast">{{notice}}</div>
  </dialog>
</template>
<style scoped>
.order-quick-view{--green:#116354;--green-dark:#164c42;--ink:#24352f;--muted:#718079;--line:#e1e8e4;--pale:#f5f8f6;--warn:#a45b12;--warnbg:#fff5df;position:fixed;inset:0 0 0 auto;margin:0;width:min(580px,100%);max-width:100%;height:100dvh;max-height:100%;border:0;border-left:1px solid #dce8e1;padding:0;background:white;color:var(--ink);box-shadow:-12px 0 36px #112d2330;flex-direction:column;overflow:hidden;font:14px/1.44 -apple-system,BlinkMacSystemFont,"Segoe UI","Microsoft YaHei","PingFang SC",sans-serif}
.order-quick-view[open]{display:flex}.order-quick-view::backdrop{background:#18382f42}.order-quick-view *{box-sizing:border-box}.order-quick-view button,.order-quick-view a{font:inherit;cursor:pointer}.order-quick-view button{border:1px solid #cddbd3;background:#fff;border-radius:6px;color:inherit;padding:6px 11px}.order-quick-view button:hover{background:#f0f6f3}.order-quick-view button:focus-visible,.order-quick-view a:focus-visible{outline:2px solid #16816a;outline-offset:2px}
.drawer-head{padding:13px 16px 11px;border-bottom:1px solid var(--line);display:flex;align-items:flex-start;justify-content:space-between;gap:12px;background:#fff;flex:none}.eyebrow{font-size:11px;color:var(--muted);margin-bottom:2px}.title-line{display:flex;align-items:center;gap:9px;flex-wrap:wrap}.title-line h2{font-size:19px;line-height:1.25;margin:0;font-weight:700;letter-spacing:.01em;overflow-wrap:anywhere}.order-quick-view .header-copy{padding:3px 6px;border:0;color:var(--green);font-size:12px;background:#f2f7f4}.order-quick-view .close{display:flex;align-items:center;gap:5px;font-size:13px;padding:7px 10px;white-space:nowrap}.close span{font-size:17px;line-height:1}.quick-meta{display:flex;align-items:center;gap:7px;flex-wrap:wrap;margin-top:6px;font-size:12px;color:var(--muted)}.sep{color:#b0bdb5}.pill{border-radius:4px;padding:3px 7px;display:inline-block;font-size:12px;line-height:1.4;background:#e8f4ee;color:var(--green-dark);font-weight:600}.pill.wait{background:var(--warnbg);color:var(--warn)}.pill.neutral{background:#f1f4f2;color:#60736a;font-weight:500}
.load-failed p{margin:0 0 10px}.body{padding:12px 16px;overflow-y:auto;flex:1;min-height:0}.section{padding-bottom:12px;margin-bottom:12px;border-bottom:1px solid var(--line)}.section:last-child{border:0;margin-bottom:0;padding-bottom:0}.section-heading{display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:7px}.section-heading h3{margin:0;color:#30453a;font-size:13px;font-weight:700}.section-heading small{color:var(--muted);font-size:12px}.info{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:6px 15px;margin:0}.field{display:flex;gap:8px;align-items:baseline;min-width:0}.field dt{width:70px;flex:0 0 70px;font-size:12px;color:var(--muted);white-space:nowrap}.field dd{margin:0;font-weight:550;min-width:0;overflow-wrap:anywhere;font-size:13px}.tracking-field,.address-field{grid-column:1/-1}.order-quick-view .inline-copy{border:0;background:none;padding:0 3px;color:var(--green);font-size:12px;white-space:nowrap;text-decoration:none}.order-quick-view .inline-copy:hover{background:transparent;text-decoration:underline}.empty{color:#8b9790;font-weight:400!important}.mono{font-variant-numeric:tabular-nums;letter-spacing:.015em}
.table-wrap{border:1px solid var(--line);border-radius:6px;overflow:hidden}table{border-collapse:collapse;width:100%;font-size:13px;table-layout:fixed}th,td{text-align:left;padding:8px 9px;vertical-align:top;border-bottom:1px solid var(--line);overflow-wrap:anywhere}thead th{font-size:11px;color:var(--muted);font-weight:600;background:var(--pale);padding-top:6px;padding-bottom:6px}tr:last-child td{border:0}.sku{font-weight:700;font-size:13px}.product{color:var(--muted);display:block;font-size:12px;margin-top:2px}.qty,.sum{text-align:right;font-variant-numeric:tabular-nums}.summary-grid{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:5px 18px;font-size:13px;margin-top:9px}.summary-grid>div{display:flex;justify-content:space-between;gap:8px}.summary-grid span{color:var(--muted)}.summary-grid strong{font-weight:550;font-variant-numeric:tabular-nums;overflow-wrap:anywhere}.total{grid-column:1/-1;padding-top:7px;border-top:1px dashed var(--line)}.total strong{font-weight:750;font-size:16px;color:var(--green-dark)}
.contact{margin-top:9px;padding:8px 10px;border:1px solid var(--line);border-radius:6px;background:#fafcfb}.contact summary{cursor:pointer;font-weight:600;font-size:13px;list-style:none;display:flex;justify-content:space-between;align-items:center}.contact summary::-webkit-details-marker{display:none}.contact summary:after{content:'展开 ⌄';color:var(--green);font-weight:500;font-size:12px}.contact[open] summary:after{content:'收起 ⌃'}.contact .info{margin-top:9px;padding-top:8px;border-top:1px solid var(--line)}.contact-caption{color:var(--muted);font-weight:400;font-size:12px;margin-left:7px}.ticket-row+.ticket-row{margin-top:5px}.link-btn{color:var(--green);font-weight:650;text-decoration:none}.link-btn:hover{text-decoration:underline}.foot{padding:10px 16px;border-top:1px solid var(--line);background:#fff;display:flex;align-items:center;justify-content:space-between;gap:8px;flex:none}.foot small{color:var(--muted);font-size:11px}.order-quick-view .action{color:white;background:var(--green);border:1px solid var(--green);border-radius:6px;font-size:13px;font-weight:550;padding:8px 12px;white-space:nowrap;text-decoration:none}.order-quick-view .action:hover{background:var(--green-dark)}.toast{position:absolute;right:16px;top:75px;background:#174c40;color:white;z-index:2;border-radius:6px;padding:9px 13px;font-size:12px;pointer-events:none}
@media(max-width:600px){.drawer-head{padding:12px}.body{padding:10px 12px}.foot{padding:10px 12px}.info{gap:6px 9px}.field{gap:6px}.field dt{width:58px;flex-basis:58px}.title-line h2{font-size:17px}.quick-meta{font-size:11px}.section{padding-bottom:10px;margin-bottom:10px}th,td{padding:7px}.contact-caption{display:none}}
</style>
