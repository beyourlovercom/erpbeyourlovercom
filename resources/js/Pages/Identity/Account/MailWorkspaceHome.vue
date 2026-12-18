<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3'
import { computed } from 'vue'
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue'
import './ExmailDirectory.css'

type Entry = { key: string; name: string; address: string; description: string; status: string; url: string; sourceKey: string | null; sourceLabel: string | null }
const props = defineProps<{ canSwitch?: boolean; state: 'unavailable' | 'offline' | 'ready'; entries?: Entry[] }>()
const entries = computed(() => props.entries ?? [])
const accessible = computed(() => entries.value.filter(entry => entry.status !== 'unavailable'))
const sources = computed(() => new Set(accessible.value.flatMap(entry => entry.sourceKey ? [entry.sourceKey] : [])).size)
const stateLabel = (state: string) => ({ verified: '最近认证通过', unverified: '已接入 · 未验证', disabled: '已停用', indexed: '收件索引已启用', unavailable: '未配置或未授权' } as Record<string, string>)[state] ?? '未验证'
</script>

<template>
    <Head title="企业邮箱 · BYL ERP" />
    <AuthenticatedLayout title="企业邮箱" :breadcrumbs="['BYL ERP', '邮件', '邮箱总览']">
      <section class="exmail-directory">
        <header class="directory-hero"><div><div class="eyebrow">TENCENT EXMAIL / DIRECTORY</div><h1>企业邮箱</h1>
          <p class="sub">ERP 只显示获准的工作台入口。不同入口可能复用同一份归档。</p></div>
          <Link v-if="canSwitch" class="directory-btn primary" href="/mail/settings">邮箱配置</Link>
        </header>
        <div class="directory-stats">
          <div class="directory-stat"><span>可访问入口</span><b>{{ accessible.length }} 个</b></div>
          <div class="directory-stat"><span>已识别邮箱来源</span><b>{{ sources }} 个</b></div>
          <div class="directory-stat"><span>存储</span><b>复用现有邮箱归档</b></div>
        </div>
        <p v-if="state === 'offline'" class="directory-notice warn" role="status">配置服务暂不可用。状态未验证，不代表已停用。</p>
        <div v-if="entries.length" class="directory-cards" aria-label="企业邮箱入口">
          <Link v-for="entry in entries" :key="entry.key" :href="entry.url" class="directory-card" :data-mail-entry="entry.key">
            <div class="directory-actions card-head">
              <span class="letter" aria-hidden="true">{{ entry.name.charAt(0) }}</span>
              <span class="directory-tag" :class="{ neutral: !['verified','indexed'].includes(entry.status) }">{{ stateLabel(entry.status) }}</span>
            </div>
            <h2>{{ entry.name }}</h2>
            <div class="muted">{{ entry.address }} · {{ entry.description }}</div>
            <div class="card-bottom"><span class="muted small">{{ entry.sourceLabel ?? (entry.status === 'unavailable' ? '仅查看页面框架' : '企业邮箱工作台') }}</span>
              <strong>{{ entry.status === 'unavailable' ? '查看空状态 →' : '打开工作台 →' }}</strong></div>
          </Link>
        </div>
        <div v-else class="directory-box directory-empty" role="status">当前身份未获企业邮箱工作台权限。</div>
        <p v-if="canSwitch" class="directory-foot muted small">占位入口不加载邮件、不赋予权限，也不会建立新的同步来源。</p>
      </section>
    </AuthenticatedLayout>
</template>
