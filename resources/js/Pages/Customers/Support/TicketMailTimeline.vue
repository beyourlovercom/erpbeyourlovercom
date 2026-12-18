<script setup lang="ts">
import type { TicketMailTimelineData } from './ticketDetailTypes'

defineProps<{ timeline: TicketMailTimelineData }>()
const time = new Intl.DateTimeFormat('zh-CN', { timeZone: 'Asia/Shanghai', dateStyle: 'medium', timeStyle: 'short', hourCycle: 'h23' })
function timestamp(value: number) {
    const date = new Date(value * 1000)
    return Number.isFinite(date.valueOf()) ? { iso: date.toISOString(), label: time.format(date) } : null
}
function direction(value: string) {
    return (value === 'inbox' || value === 'received') ? '来信' : value === 'sent' ? '发信' : '邮件'
}
</script>

<template>
  <article class="erp-form-card">
    <h2 class="erp-form-card-title">关联邮件（{{ timeline.total }} 封）</h2>
    <p v-if="!timeline.entries.length" class="mail-timeline-meta">暂无可查看的关联邮件。</p>
    <p v-else class="mail-timeline-meta">
      Support 邮件索引 · 北京时间<span v-if="timeline.total > timeline.entries.length"> · 显示最近 {{ timeline.entries.length }} 封</span>
    </p>
    <ol v-if="timeline.entries.length" class="mail-timeline">
      <li v-for="entry in timeline.entries" :key="entry.id">
        <strong>{{ entry.subject?.trim() || '（无主题）' }}</strong>
        <span>{{ direction(entry.direction) }}<time v-if="timestamp(entry.receivedAt)" :datetime="timestamp(entry.receivedAt)?.iso"> · {{ timestamp(entry.receivedAt)?.label }}</time></span>
      </li>
    </ol>
  </article>
</template>

<style scoped>
.mail-timeline-meta{margin-top:4px;color:#52645d;font-size:12px}
.mail-timeline{list-style:none;padding:0;margin:8px 0 0}
.mail-timeline li{border-top:1px solid #dfe5e7;display:grid;gap:4px;padding:8px 0;overflow-wrap:anywhere}
.mail-timeline li span{color:#52645d;font-size:12px}
</style>
