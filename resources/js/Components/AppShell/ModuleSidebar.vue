<script setup lang="ts">
import { Link } from '@inertiajs/vue3'
import { useWorkspaceNavigation } from '../../lib/workspaceNavigation'
const {warm,cancelWarm,cachedClick}=useWorkspaceNavigation()
import type { ShellNavigationItem } from '../../types/navigation'

import { logisticsSelection } from '../../lib/logisticsNavigation'

const props = defineProps<{ item?: ShellNavigationItem; currentPath: string; collapsed: boolean }>()
const isActive = (child: ShellNavigationItem, path: string) => {
  const current = logisticsSelection(path, !!props.item?.children.some(item => item.key === 'logistics-billing'))
  if (child.key === 'logistics-billing') return current === '/logistics/billing'
  return current === child.path || ((child.key === 'mail-workspace' || child.key === 'logistics-oversea')
    && current.startsWith(child.path + '/'))
}
</script>

<template>
  <aside class="shell-module-sidebar" :class="{ 'is-collapsed': collapsed }" :hidden="collapsed" aria-label="模块导航">
    <div v-if="item" class="shell-module-heading"><span>当前模块</span><strong>{{ item.label }}</strong></div>
    <nav v-if="item?.children.length" aria-label="模块页面">
      <component :is="child.full_page ? 'a' : Link" v-for="child in item.children" :key="child.key" :href="child.path" @mouseenter="!child.full_page && warm(child.path)" @mouseleave="!child.full_page && cancelWarm()" @focus="!child.full_page && warm(child.path)" @blur="!child.full_page && cancelWarm()" @click.capture="!child.full_page && cachedClick($event,child.path)" class="shell-module-link" :class="{ 'is-active': isActive(child, currentPath) }" :aria-current="isActive(child, currentPath) ? 'page' : undefined">{{ child.label }}</component>
    </nav>
    <p v-else-if="item" class="shell-module-empty">{{ item.placeholder ? '模块将在后续工作包中实现。' : '模块概览' }}</p>
  </aside>
</template>
