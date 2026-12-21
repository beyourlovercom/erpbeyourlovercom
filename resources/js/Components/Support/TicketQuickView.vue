<script setup lang="ts">
import { computed,onMounted,onBeforeUnmount,ref } from 'vue'
import { label } from '../../Pages/Customers/Support/ticketWorkbenchLabels'
type Detail={id:number;number:string;subject:string;status:string;priority:string;assignee?:string|null;orders:{id:number;number:string}[];notes:{text:string;date?:string|null}[];conversation?:{total:number;inboundTotal:number;acceptedReplyTotal:number;waiting:string}|null;url:string}
const props=defineProps<{messageId?:string;ticketId:number;number:string;source?:'report'|'mail'}>()
const emit=defineEmits<{close:[];invalid:[]}>()
const dialog=ref<HTMLDialogElement>(),detail=ref<Detail>(),failed=ref('')
const abort=new AbortController(),opener=document.activeElement
const waiting=computed(()=>({
 customer_reply_unconfirmed:'最近可确认记录：客服已发信 · 客户答复待确认',
 newer_customer_mail:'收到较新的客户来信 · 待客服判断',
 reply_history_unknown:'最近记录是来信 · 历史回复状态未知',
 unknown:'暂无可判断的会话状态'
} as Record<string,string>)[detail.value?.conversation?.waiting??'unknown']??'会话状态未知')
const fullPath=computed(()=>detail.value && detail.value.url==='/ticket-os/'+props.ticketId?detail.value.url:null)
onMounted(async()=>{
 dialog.value?.showModal()
 try{
  if(!Number.isSafeInteger(props.ticketId)||props.ticketId<=0)throw Error()
  let res:Response
  if(props.source==='report'){
    res=await fetch('/ticket-os/overview/tickets/'+props.ticketId+'/preview',{
      method:'GET',credentials:'same-origin',redirect:'error',cache:'no-store',signal:abort.signal,headers:{Accept:'application/json'}
    })
  }else{
    if(!props.messageId||!/^[a-f0-9]{32}$/.test(props.messageId))throw Error()
    res=await fetch('/exmail/support-triage/'+encodeURIComponent(props.messageId)+'/tickets',{
      method:'POST',credentials:'same-origin',redirect:'error',cache:'no-store',signal:abort.signal,
      headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content??''},
      body:JSON.stringify({op:'preview',ticket_id:props.ticketId})
    })
  }
  if(!res.ok){if([403,404].includes(res.status))emit('invalid');throw Error(props.source==='report'?'无法读取此工单，权限或数据状态可能已变更。':(res.status===403?'没有权限查看此工单或该邮件关联已解除。':'无法加载工单快看，请返回检查关联。'))}
  const data=await res.json()
  if(data.id!==props.ticketId||typeof data.number!=='string'||!Array.isArray(data.orders)||!Array.isArray(data.notes))throw Error()
  detail.value=data
 }catch(e){if(!abort.signal.aborted)failed.value=e instanceof Error&&e.message?e.message:'无法加载工单快看。'}
})
onBeforeUnmount(()=>{abort.abort();dialog.value?.close();if(opener instanceof HTMLElement)opener.focus({preventScroll:true})})
</script>
<template>
<dialog ref="dialog" class="ticket-quick-view" aria-label="工单快看" @cancel.prevent.stop="emit('close')" @click.self="emit('close')">
 <header class="drawer-head"><div><div class="eyebrow">工单快看</div><div class="title-line"><h2>{{detail?.number||number}}</h2><span v-if="detail" class="pill">{{label(detail.status)}}</span></div><div v-if="detail" class="quick-meta">{{detail.subject}}</div></div><button type="button" autofocus class="close" @click="emit('close')"><span aria-hidden="true">×</span> 关闭</button></header>
 <div class="body"><p v-if="failed" role="alert">{{failed}}</p><p v-else-if="!detail" role="status">正在读取工单…</p>
  <template v-else>
   <section class="section"><div class="section-heading"><h3>01　工单状态</h3><small>只读</small></div><dl class="info"><div class="field"><dt>工单编号</dt><dd>{{detail.number}}</dd></div><div class="field"><dt>状态</dt><dd>{{label(detail.status)}}</dd></div><div class="field"><dt>优先级</dt><dd>{{label(detail.priority)}}</dd></div><div class="field"><dt>负责人</dt><dd>{{detail.assignee||'未分配'}}</dd></div><div class="field wide"><dt>主题</dt><dd>{{detail.subject}}</dd></div></dl></section>
   <section class="section"><div class="section-heading"><h3>02　关联订单</h3><small>{{detail.orders.length}} 笔</small></div><div v-for="o in detail.orders" :key="o.id" class="record">{{o.number}}</div></section>
   <section class="section"><div class="section-heading"><h3>03　沟通状态</h3><small>授权记录</small></div><p v-if="detail.conversation" class="conversation">已关联来信 {{detail.conversation.inboundTotal}} 封 · 已确认客服回信 {{detail.conversation.acceptedReplyTotal}} 封</p><p class="empty">{{waiting}}</p></section>
   <section class="section"><div class="section-heading"><h3>04　近期内部备注</h3><small>最近 3 条</small></div><div v-for="(note,i) in detail.notes" :key="i" class="record"><p class="pre">{{note.text}}</p><small>{{note.date}}</small></div><p v-if="!detail.notes.length" class="empty">暂无内部备注</p></section>
  </template>
 </div>
 <footer class="foot"><small>只读预览 · {{source==='report'?'保留当前总表':'保留当前邮件'}}</small><a v-if="fullPath" class="action" :href="fullPath" target="_blank" rel="noopener">查看完整工单 ↗</a></footer>
</dialog>
</template>
<style scoped>
.ticket-quick-view{box-sizing:border-box;--green:#116354;--green-dark:#164c42;--ink:#24352f;--muted:#718079;--line:#e1e8e4;--pale:#f5f8f6;position:fixed;inset:0 0 0 auto;margin:0;width:min(580px,100%);max-width:100%;height:100dvh;max-height:100%;border:0;border-left:1px solid #dce8e1;padding:0;background:white;color:var(--ink);box-shadow:-12px 0 36px #112d2330;flex-direction:column;overflow:hidden;font:14px/1.44 -apple-system,BlinkMacSystemFont,"Segoe UI","Microsoft YaHei","PingFang SC",sans-serif}.ticket-quick-view[open]{display:flex}.ticket-quick-view::backdrop{background:#18382f42}.ticket-quick-view *{box-sizing:border-box}.ticket-quick-view button{font:inherit;border:1px solid #cddbd3;background:#fff;border-radius:6px;color:inherit;padding:6px 11px;cursor:pointer}.ticket-quick-view button:focus-visible,.ticket-quick-view a:focus-visible{outline:2px solid #16816a;outline-offset:2px}.drawer-head{padding:13px 16px 11px;border-bottom:1px solid var(--line);display:flex;align-items:flex-start;justify-content:space-between;gap:12px;background:#fff;flex:none}.eyebrow{font-size:11px;color:var(--muted);margin-bottom:2px}.title-line{display:flex;align-items:center;gap:9px;flex-wrap:wrap}.title-line h2{font-size:19px;line-height:1.25;margin:0;font-weight:700;overflow-wrap:anywhere}.close{display:flex;align-items:center;gap:5px;font-size:13px;white-space:nowrap}.close span{font-size:17px}.quick-meta{font-size:13px;color:var(--muted);overflow-wrap:anywhere;margin-top:6px}.pill{border-radius:4px;padding:3px 7px;display:inline-block;font-size:12px;background:#e8f4ee;color:var(--green-dark);font-weight:600}.body{padding:12px 16px;overflow-y:auto;flex:1;min-height:0}.section{padding-bottom:12px;margin-bottom:12px;border-bottom:1px solid var(--line)}.section:last-child{border:0}.section-heading{display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:7px}.section-heading h3{margin:0;color:#30453a;font-size:13px;font-weight:700}.section-heading small,.record small{color:var(--muted);font-size:12px}.info{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:6px 15px;margin:0}.field{display:flex;gap:8px;align-items:baseline;min-width:0}.field dt{width:70px;flex:0 0 70px;font-size:12px;color:var(--muted);white-space:nowrap}.field dd{margin:0;font-weight:550;min-width:0;overflow-wrap:anywhere;font-size:13px}.field.wide{grid-column:1/-1}.record{border:1px solid var(--line);border-radius:6px;padding:8px 10px;margin:6px 0;overflow-wrap:anywhere}.record p{margin:0 0 4px}.pre{white-space:pre-wrap;overflow-wrap:anywhere}.empty{color:#718079;font-size:12px}.conversation{font-size:13px}.foot{padding:10px 16px;border-top:1px solid var(--line);background:#fff;display:flex;align-items:center;justify-content:space-between;gap:8px;flex:none}.foot small{color:var(--muted);font-size:11px}.action{color:white;background:var(--green);border:1px solid var(--green);border-radius:6px;font-size:13px;font-weight:550;padding:8px 12px;white-space:nowrap;text-decoration:none}@media(max-width:600px){.drawer-head{padding:12px}.body,.foot{padding:10px 12px}.info{gap:6px 9px}.field{gap:6px}.field dt{width:60px;flex-basis:60px}.title-line h2{font-size:17px}}
</style>
