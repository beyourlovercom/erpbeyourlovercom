<script setup lang="ts">
import { Link } from '@inertiajs/vue3'
import { useWorkspaceNavigation } from '../../lib/workspaceNavigation'
const {warm,cancelWarm,cachedClick}=useWorkspaceNavigation()
import type { ShellNavigationItem } from '../../types/navigation'

defineProps<{ item: ShellNavigationItem; currentPath: string; collapsed: boolean }>()

const isActive = (item: ShellNavigationItem, currentPath: string): boolean => {
    if (item.group) return false
    if (item.key === 'logistics-billing') return currentPath === '/logistics/billing'
    return item.path === '/dashboard'
        ? currentPath === '/dashboard'
        : currentPath === item.path || currentPath.startsWith(`${item.path}/`)
}

const hasActiveChild = (item: ShellNavigationItem, currentPath: string): boolean => item.children.some((child) => isActive(child, currentPath) || hasActiveChild(child, currentPath))
</script>

<template>
  <div class="shell-navigation-group">
    <component :is="item.full_page ? 'a' : Link" v-if="!item.group" :href="item.path" @mouseenter="!item.full_page && warm(item.path)" @mouseleave="!item.full_page && cancelWarm()" @focus="!item.full_page && warm(item.path)" @blur="!item.full_page && cancelWarm()" @click.capture="!item.full_page && cachedClick($event,item.path)" class="shell-primary-link" :class="{ 'is-active': isActive(item, currentPath) }" :aria-current="isActive(item, currentPath) ? 'page' : undefined" :aria-label="collapsed ? item.label : undefined" :title="collapsed ? item.label : undefined">
      <span class="shell-nav-marker" aria-hidden="true"></span>
      <span class="shell-primary-emoji" aria-hidden="true">{{ item.emoji ?? '' }}</span>
      <span class="shell-primary-label">{{ item.label }}</span>
    </component>
    <div v-else class="shell-primary-link shell-primary-link-group" role="presentation">
      <span class="shell-nav-marker" aria-hidden="true"></span>
      <span class="shell-primary-emoji" aria-hidden="true">{{ item.emoji ?? '' }}</span>
      <span class="shell-primary-label">{{ item.label }}</span>
    </div>
    <nav v-if="!collapsed && item.children.length && (isActive(item, currentPath) || hasActiveChild(item, currentPath))" class="shell-child-links" :aria-label="`${item.label}子导航`">
      <NavigationItem v-for="child in item.children" :key="child.key" :item="child" :current-path="currentPath" :collapsed="false" />
    </nav>
  </div>
</template>
