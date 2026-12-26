<script setup lang="ts">
import { computed } from 'vue'
import type { TicketMailTimelineData, TicketNote } from './ticketDetailTypes'

const props=withDefaults(defineProps<{ timeline: TicketMailTimelineData; notes?: TicketNote[]; ticketStatus?: string }>(), { notes:()=>[], ticketStatus:'' })
const time = new Intl.DateTimeFormat('zh-CN', { timeZone: 'Asia/Shanghai', dateStyle: 'medium', timeStyle: 'short', hourCycle: 'h23' })
function timestamp(value: number) {
    const date = new Date(value * 1000)
    return value > 0 && Number.isFinite(date.valueOf()) ? { iso: date.toISOString(), label: time.format(date) } : null
}
const records=computed(()=>[
    ...props.timeline.entries.map(entry=>({key:'mail:'+entry.id,when:entry.receivedAt,kind:entry.direction==='sent'?'sent':'inbox',
        text:entry.subject?.trim()||'（无主题）',actor:entry.actorId,url:entry.url})),
    ...props.notes.map(note=>({key:'note:'+note.id,when:note.recordedAt??0,kind:'note',text:note.body,actor:note.recorded_by,url:undefined}))
].sort((a,b)=>b.when-a.when||a.key.localeCompare(b.key)))
const waiting=computed(()=>{
    if(['resolved','closed'].includes(props.ticketStatus))return '工单已结案'
    switch(props.timeline.waiting){
        case 'customer_reply_unconfirmed':return '最近可确认记录：客服已发信 · 客户答复待确认'
        case 'newer_customer_mail':return '已有更新来信 · 待客服查看或继续处理'
        case 'reply_history_unknown':return '最近记录是来信 · 历史回复状态未知'
        default:return '尚无可确认的邮件往来状态'
    }
})
</script>

<template>
  <article class="erp-form-card">
    <h2 class="erp-form-card-title">关联邮件（{{ timeline.total }} 封）与内部备注</h2>
    <p class="mail-timeline-meta">{{ waiting }}</p>
    <p class="mail-timeline-meta">
      来信 {{ timeline.inboundTotal ?? timeline.total }} · 可确认回复 {{ timeline.acceptedReplyTotal ?? 0 }} · 北京时间<span v-if="timeline.total > timeline.entries.length"> · 邮件显示最近 {{ timeline.entries.length }} 封</span>
    </p>
    <p class="mail-timeline-meta">历史发件无可靠关联的保持未知；已接收仅代表发信服务回执，不代表送达或已读。</p>
    <p v-if="!records.length" class="mail-timeline-meta">暂无可查看的关联邮件或内部备注。</p>
    <ol v-else class="mail-timeline">
      <li v-for="entry in records" :key="entry.key">
        <span><strong>{{ entry.kind==='note'?'内部备注':entry.kind==='sent'?'Vita 回复 · 发信服务已接收':'客户来信' }}</strong><template v-if="entry.kind==='note'"> · 员工 #{{entry.actor}}</template><time v-if="timestamp(entry.when)" :datetime="timestamp(entry.when)?.iso"> · {{ timestamp(entry.when)?.label }}</time></span>
        <p :class="{note:entry.kind==='note'}"><template v-if="entry.kind==='sent'">回复关联原邮件：</template>{{entry.text}} <a v-if="entry.url" :href="entry.url" target="_blank" rel="noopener">查看原邮件 ↗</a></p>
      </li>
    </ol>
  </article>
</template>

<style scoped>
.mail-timeline-meta{margin-top:4px;color:#52645d;font-size:12px}
.mail-timeline{list-style:none;padding:0;margin:8px 0 0}
.mail-timeline li{border-top:1px solid #dfe5e7;display:grid;gap:4px;padding:8px 0;overflow-wrap:anywhere}
.mail-timeline li span{color:#52645d;font-size:12px}.mail-timeline p{margin:0}.mail-timeline p.note{white-space:pre-wrap}
</style>
