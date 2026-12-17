<script setup lang="ts">
import { Link } from '@inertiajs/vue3'
import { progressTabs } from '../../lib/logisticsNavigation'
import { useWorkspaceNavigation } from '../../lib/workspaceNavigation'

defineProps<{ active: typeof progressTabs[number]['path'] }>()
const { cachedClick, warm, cancelWarm } = useWorkspaceNavigation()
</script>

<template>
  <nav aria-label="订单进度" class="progress-nav">
    <strong>订单进度</strong>
    <template v-for="tab in progressTabs" :key="tab.path">
      <span v-if="active === tab.path" aria-current="page">{{ tab.label }}</span>
      <Link v-else :href="tab.path" @mouseenter="warm(tab.path)" @mouseleave="cancelWarm"
        @click.capture="cachedClick($event, tab.path)">{{ tab.label }}</Link>
    </template>
  </nav>
</template>

<style scoped>
.progress-nav { display:flex; align-items:center; gap:clamp(14px,2vw,24px); overflow-x:auto; white-space:nowrap;
  padding:0 14px; background:white; border-bottom:1px solid #e2e8f0; font-size:14px; color:#475569 }
.progress-nav strong { color:#17233d }
.progress-nav :is(a,span) { padding:11px 0; border-bottom:2px solid transparent }
.progress-nav a:hover,.progress-nav [aria-current] { color:#5040b8; border-color:#6350d1 }
.progress-nav [aria-current] { font-weight:700 }
</style>
