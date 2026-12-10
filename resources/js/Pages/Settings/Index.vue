<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3'
import { computed } from 'vue'
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue'
import FormField from '../../Components/UI/FormField.vue'
import TextInput from '../../Components/UI/TextInput.vue'
import UiButton from '../../Components/UI/UiButton.vue'

type ReleaseNote = { id:number; version:string; title:string; summary:string|null; released_on:string|null }
const props = withDefaults(defineProps<{ currentRelease:ReleaseNote|null; recentReleases:ReleaseNote[]; orderIdentity?: { prefix_token:string; example:string } }>(), { orderIdentity: () => ({ prefix_token: '007erp', example: '007erp-0901-c3721' }) })
const form = useForm({ prefix_token: props.orderIdentity.prefix_token })
const example = computed(() => `${form.prefix_token.trim().toLowerCase() || '007erp'}-0901-c3721`)
const savePrefix = () => form.put('/settings/order-identity', { preserveScroll: true })
const changelogHref = (date: string | null) => date ? `/settings/changelog?date=${encodeURIComponent(date)}` : '/settings/changelog'
const links = [
  { title:'用户管理', description:'员工账户及人员管理', href:'/settings/users', path:'M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2 M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8 M22 21v-2a4 4 0 0 0-3-3.87 M16 3.13a4 4 0 0 1 0 7.75' },
  { title:'角色与权限', description:'角色及权限配置', href:'/settings/roles-permissions', path:'M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11 M9 12l2 2 4-4' },
  { title:'汇率计算', description:'币种及汇率设置', href:'/settings/fx', path:'M3 7h18m-4-4 4 4-4 4 M21 17H3m4-4-4 4 4 4' },
  { title:'仓库设置', description:'仓库及物流配置', href:'/settings/warehouses', path:'M3 21V8l9-5 9 5v13 M3 21h18 M7 21V11h10v10 M7 16h10' },
  { title:'状态设置', description:'业务状态管理', href:'/settings/statuses', path:'M9 6h12 M9 12h12 M9 18h12 M3 5l1 1 2-2 M3 11l1 1 2-2 M3 17l1 1 2-2' },
  { title:'备份与迁移', description:'系统备份及恢复', href:'/settings/backup', path:'M3 4h18v5H3z M5 9v12h14V9 M10 13h4' },
  { title:'数据库管理', description:'容量、增长趋势及自动归档策略', href:'/settings/database/', path:'M4 6a8 3 0 1 0 16 0 8 3 0 1 0-16 0 M4 6v12a8 3 0 0 0 16 0V6 M4 12a8 3 0 0 0 16 0' },
  { title:'API 管理', description:'接口资产、保护状态及授权管理', href:'/setting/api', path:'M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11 M9 12l2 2 4-4' },
]
const releases = computed(() => props.recentReleases.length ? props.recentReleases : props.currentRelease ? [props.currentRelease] : [])
</script>

<template>
  <Head title="基础设置 · BYL ERP" />
  <AuthenticatedLayout title="基础设置" :breadcrumbs="['BYL ERP', '设置', '基础设置']">
    <section class="mvp-page settings-page">
      <div class="mvp-page-heading settings-heading">
        <h2>基础设置</h2>
        <UiButton tone="primary" :loading="form.processing" form="order-identity-form" type="submit">保存设置</UiButton>
      </div>
      <form id="order-identity-form" class="mvp-card settings-card" @submit.prevent="savePrefix">
        <h3>订单编号设置</h3>
        <div class="identity-fields">
          <FormField id="order-prefix" label="订单编号前缀" :error="form.errors.prefix_token" v-slot="{ controlId, describedBy, invalid }">
            <TextInput :id="controlId" v-model="form.prefix_token" :invalid="invalid" :aria-describedby="describedBy" maxlength="24" pattern="[A-Za-z0-9]+" required :disabled="form.processing" />
          </FormField>
          <div class="example-field">
            <span>订单编号示例</span><output for="order-prefix">{{ example }}</output>
          </div>
        </div>
        <p v-if="form.recentlySuccessful" class="saved" role="status">设置已保存</p>
        <p class="settings-help">仅应用于新生成的订单，不修改历史订单号。</p>
      </form>
      <article class="mvp-card settings-card">
        <h3>常用设置</h3>
        <div class="settings-links">
          <Link v-for="item in links" :key="item.href" :href="item.href" class="settings-link" :class="{ 'database-entry':item.href==='/settings/database/' }">
            <svg class="setting-icon" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path :d="item.path"/></svg>
            <span class="link-copy"><strong>{{ item.title }}</strong><small>{{ item.description }}</small></span>
            <span v-if="item.href==='/settings/database/'" class="entry-action">进入管理</span>
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>
          </Link>
        </div>
      </article>
      <article class="mvp-card settings-card">
        <div class="release-heading"><h3>版本更新</h3><Link class="history-link" href="/settings/changelog">完整版本历史 <span aria-hidden="true">›</span></Link></div>
        <div v-if="releases.length" class="recent-list">
          <Link v-for="(note,index) in releases" :key="note.id" :href="changelogHref(note.released_on)" class="release-row">
            <strong>{{ note.version }}</strong><span>{{ note.title }}</span><small v-if="index===0" class="latest">最新版本</small><span class="release-arrow" aria-hidden="true">›</span>
          </Link>
        </div>
        <p v-else class="settings-help">暂无版本记录。</p>
      </article>
    </section>
  </AuthenticatedLayout>
</template>

<style scoped>
.settings-page{display:grid;gap:var(--byl-space-12);max-width:1120px;margin:0 auto}
.settings-heading{margin:0;min-height:44px}.settings-heading h2{margin:0}
.settings-card{min-width:0;padding:var(--byl-space-16)}
.settings-card h3{margin:0 0 var(--byl-space-12);font-size:var(--byl-font-size-18);font-weight:var(--byl-font-weight-semibold)}
.identity-fields,.settings-links{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:var(--byl-space-12)}
.identity-fields{border-top:1px solid var(--byl-border-subtle);padding-top:var(--byl-space-12);align-items:start}
.example-field{display:grid;gap:var(--byl-space-8);color:var(--byl-text-secondary);font-size:var(--byl-font-size-14)}
.example-field output{display:flex;align-items:center;min-height:var(--byl-control-min-height);border:1px solid var(--byl-border-subtle);border-radius:var(--byl-radius-lg);padding:var(--byl-space-12);background:var(--byl-readonly-bg);color:var(--byl-text);overflow-wrap:anywhere}
.settings-help{font-size:var(--byl-font-size-12);color:var(--byl-text-muted);margin:var(--byl-space-12) 0 0}
.saved{font-size:var(--byl-font-size-12);color:var(--byl-accent);margin:var(--byl-space-8) 0 0}
.settings-link{display:flex;align-items:center;gap:var(--byl-space-12);min-height:64px;min-width:0;padding:var(--byl-space-12);border:1px solid var(--byl-border-subtle);border-radius:var(--byl-radius-lg);text-decoration:none;color:var(--byl-text-secondary)}
.settings-link:hover{border-color:var(--byl-accent);background:var(--byl-readonly-bg)}
.settings-link:focus-visible,.history-link:focus-visible,.release-row:focus-visible{outline:var(--byl-focus-width) solid var(--byl-focus-ring);outline-offset:var(--byl-focus-offset)}
.setting-icon{flex:none;color:var(--byl-accent)}.link-copy{flex:1;min-width:0;display:grid;gap:var(--byl-space-4)}
.link-copy strong{color:var(--byl-text);font-size:var(--byl-font-size-14);font-weight:var(--byl-font-weight-semibold)}
.link-copy small{color:var(--byl-text-muted);font-size:var(--byl-font-size-12)}
.database-entry{min-width:0}.entry-action,.history-link{color:var(--byl-accent);font-size:var(--byl-font-size-12);white-space:nowrap}
.release-heading{display:flex;justify-content:space-between;align-items:center;gap:var(--byl-space-8);margin-bottom:var(--byl-space-8)}
.release-heading h3{margin:0}.history-link{text-decoration:none}
.release-row{display:flex;align-items:center;gap:var(--byl-space-12);padding:var(--byl-space-12) 0;border-top:1px solid var(--byl-border-subtle);text-decoration:none;color:var(--byl-text);font-size:var(--byl-font-size-14)}
.release-row strong{font-variant-numeric:tabular-nums;white-space:nowrap}.release-row span{color:var(--byl-text-secondary)}.release-row .latest{margin-left:auto;color:var(--byl-accent);font-size:var(--byl-font-size-12);white-space:nowrap}.release-arrow{margin-left:auto}.release-row .latest+.release-arrow{margin-left:0}
@media(max-width:767px){.identity-fields,.settings-links{grid-template-columns:minmax(0,1fr)}.settings-card{padding:var(--byl-space-12)}.entry-action{display:none}.release-row{flex-wrap:wrap;gap:var(--byl-space-8)}}
</style>
