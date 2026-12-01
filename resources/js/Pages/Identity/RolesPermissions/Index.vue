<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3'
import { ref, computed, watch } from 'vue'
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue'
import PermissionMatrix from '../../../Components/PermissionMatrix.vue'

type PermissionEntry = { key: string; label: string }
type PermissionGroup = { label: string; permissions: PermissionEntry[] }
type PresetData = { preset: string; label: string; permissions: string[] }
type ModuleEntry = { label: string; permissions: string[] }

const props = defineProps<{
  presets: PresetData[]
  permissionCatalog: Record<string, PermissionGroup>
  moduleCatalog?: Record<string, ModuleEntry>
}>()
const mode = ref<'modules' | 'advanced'>('modules')
const activePreset = ref<string>(props.presets[0]?.preset ?? '')
const busy = ref(false)
const moduleError = ref('')
const currentPreset = computed(() => props.presets.find(p => p.preset === activePreset.value) ?? null)
const permForms = Object.fromEntries(props.presets.map(p => [
  p.preset, useForm({ permissions: [...p.permissions], expected_permissions: [...p.permissions] }),
]))
watch(() => props.presets, presets => {
  for (const p of presets) {
    const form = permForms[p.preset]
    if (form) {
      form.permissions = [...p.permissions]
      form.expected_permissions = [...p.permissions]
    }
  }
})
const moduleEntries = computed(() => Object.entries(props.moduleCatalog ?? {}))
const countPartial = (role: PresetData, module: ModuleEntry) =>
  module.permissions.filter(key => role.permissions.includes(key)).length
function updateModule(role: PresetData, key: string, event: Event) {
  const target = event.target as HTMLInputElement
  const enabled = target.checked
  target.checked = role.permissions.includes(key)
  if (busy.value) return
  busy.value = true
  moduleError.value = ''
  router.patch('/settings/roles-permissions/'+role.preset+'/modules', { module: key, enabled }, {
    preserveScroll: true,
    onError: errors => { moduleError.value = String(errors.module ?? '模块授权保存失败，请刷新重试。') },
    onFinish: () => { busy.value = false },
  })
}
function submitPreset() {
  const form = permForms[activePreset.value]
  if (form) form.put('/settings/roles-permissions/'+activePreset.value)
}
</script>

<template>
  <Head title="角色与权限 · BYL ERP" />
  <AuthenticatedLayout title="角色与权限" :breadcrumbs="['BYL ERP', '设置', '角色与权限']">
    <section class="mvp-page">
      <div class="mvp-page-heading">
        <h2>角色与权限</h2>
        <div class="mvp-form-actions page-header-actions">
          <button type="button" class="mvp-button" :class="{'mvp-button-primary':mode==='modules'}" @click="mode='modules'">模块授权</button>
          <button type="button" class="mvp-button" :class="{'mvp-button-primary':mode==='advanced'}" @click="mode='advanced'">单项权限</button>
          <button v-if="mode==='advanced'&&currentPreset" type="button" class="mvp-button mvp-button-primary" :disabled="permForms[currentPreset.preset].processing" @click="submitPreset">保存权限</button>
        </div>
      </div>
      <template v-if="mode==='modules'">
        <div class="module-rbac-table-wrap">
          <table class="module-rbac-table">
            <thead><tr><th scope="col">一级菜单</th><th v-for="role in presets" :key="role.preset" scope="col">{{role.label}}</th></tr></thead>
            <tbody>
              <tr v-for="[key,module] in moduleEntries" :key="key">
                <th scope="row">{{module.label}}<small>{{module.permissions.length}} 项常规权限</small></th>
                <td v-for="role in presets" :key="role.preset">
                  <label class="module-grant">
                    <input type="checkbox" :checked="role.permissions.includes(key)" :disabled="busy" :aria-label="module.label+' · '+role.label+'完整授权'" @change="updateModule(role,key,$event)" />
                    <span v-if="role.permissions.includes(key)" class="module-full">完整授权</span>
                    <span v-else-if="countPartial(role,module)>0" class="module-partial">单项 {{countPartial(role,module)}}/{{module.permissions.length}}</span>
                    <span v-else class="module-none">未授权</span>
                  </label>
                </td>
              </tr>
              <tr><th scope="row">系统设置<small>独立安全权限</small></th><td v-for="role in presets" :key="role.preset">{{role.permissions.includes('system.permissions.manage')?'有管理权限':'—'}}</td></tr>
            </tbody>
          </table>
        </div>
        <p v-if="moduleError" role="alert" class="mvp-field-error">{{moduleError}}</p>
        <p class="mvp-form-hint">勾选后立即保存完整业务授权；撤销模块授权仅移除模块继承，保留原有单项授权。若需取消这些权限，请在「单项权限」中明确移除。跟随角色的员工生效，自定义权限不受影响。付款审批、永久删除、系统设置、正式费率审批等独立高风险权限不包含在业务模块中。</p>
      </template>
      <template v-else>
        <div class="roles-tab-bar">
          <button v-for="p in presets" :key="p.preset" type="button" class="mvp-button" :class="{'mvp-button-primary':p.preset===activePreset}" @click="activePreset=p.preset">{{p.label}}</button>
        </div>
        <div v-if="currentPreset" class="mvp-form">
          <h3>{{currentPreset.label}} 权限设置</h3>
          <PermissionMatrix v-model="permForms[currentPreset.preset].permissions" :catalog="permissionCatalog" :disabled="false" />
          <span v-if="permForms[currentPreset.preset].errors.permissions" class="mvp-field-error">{{permForms[currentPreset.preset].errors.permissions}}</span>
        </div>
        <p class="mvp-form-hint">原有单项权限及模块完整授权可分别管理。未知历史权限保留，变更须经过单独审计。</p>
      </template>
    </section>
  </AuthenticatedLayout>
</template>

<style scoped>
.module-rbac-table-wrap{overflow-x:auto;border:1px solid var(--byl-border,#e3e9e4);border-radius:7px}
.module-rbac-table{width:100%;border-collapse:collapse;font-size:12px;min-width:840px}
.module-rbac-table th,.module-rbac-table td{padding:9px 8px;border-bottom:1px solid var(--byl-border,#e3e9e4);text-align:center}
.module-rbac-table th:first-child{position:sticky;left:0;z-index:1;text-align:left;min-width:112px;background:var(--byl-surface,#fff)}
.module-rbac-table th small{display:block;font-size:10px;font-weight:400;color:var(--byl-text-muted,#78847d)}
.module-rbac-table thead{background:var(--byl-surface-muted,#f3f7f4)}
.module-grant{display:flex;align-items:center;justify-content:center;gap:5px;white-space:nowrap;cursor:pointer}
.module-grant input{width:16px;height:16px;accent-color:var(--byl-accent,#17694d)}
.module-full{color:var(--byl-accent,#17694d);font-weight:650}.module-partial,.module-none{color:var(--byl-text-muted,#78847d)}
.roles-tab-bar{display:flex;flex-wrap:wrap;gap:6px}
</style>
