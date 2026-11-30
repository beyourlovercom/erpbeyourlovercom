<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3'
import GlobalGridTemplates from '../../../Components/DataGrid/GlobalGridTemplates.vue'
import type { TemplateRow } from '../../../Components/DataGrid/GridTemplateCell'
import type { ColDef } from 'ag-grid-community'
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue'
import { pilotPageLayout } from '../../../lib/workspaceKeepAlivePilot'
const PageLayout = pilotPageLayout(AuthenticatedLayout)
const inPilotHost = PageLayout !== AuthenticatedLayout

type UserRow = {
  id: number
  name: string
  email: string
  is_active: boolean
  role: { key: string; label: string; preset: string | null } | null
  created_at: string | null
  permission_mode?:string
}
const props = defineProps<{ users: UserRow[]; rolePresets: { value: string; label: string }[]; selfId: number | null; orderRegistryPilotEnabled?:boolean }>()

const isSelf = (user: UserRow): boolean => props.selfId !== null && user.id === props.selfId

const toggleActive = (user: UserRow) => {
  if (isSelf(user) && user.is_active) return
  const action = user.is_active ? '停用' : '启用'
  if (!window.confirm(`确认${action}用户「${user.name}」？`)) return
  router.post(`/settings/users/${user.id}/${user.is_active ? 'disable' : 'enable'}`)
}

const destroy = (user: UserRow) => {
  if (isSelf(user)) return
  if (!window.confirm(`确认删除用户「${user.name}」？此操作不可恢复。`)) return
  router.delete(`/settings/users/${user.id}`)
}
const col=(colId:string,headerName:string,width:number,read:(r:UserRow)=>unknown,extra:Partial<ColDef<TemplateRow>>={}):ColDef<TemplateRow>=>({colId,headerName,width,valueGetter:p=>p.data?read(p.data as unknown as UserRow):null,...extra})
const columns=[
 col('name','姓名',180,r=>r.name),col('email','邮箱',250,r=>r.email),
 col('role','角色',180,r=>r.role?.label??'未分配'),col('status','状态',120,r=>r.is_active?'已启用':'已停用'),
 col('role_key','角色代码',200,r=>r.role?.key,{initialHide:true}),
 col('role_preset','角色模板',160,r=>r.role?.preset,{initialHide:true}),
 col('permission_mode','权限模式',140,r=>r.permission_mode,{initialHide:true}),
 col('created_at','创建时间',190,r=>r.created_at,{initialHide:true}),
 col('actions','操作',255,()=>null,{sortable:false,filter:false,lockVisible:true}),
]
const toggleRow=(row:TemplateRow)=>{const u=props.users.find(u=>u.id===row.id);if(u)toggleActive(u)}
const destroyRow=(row:TemplateRow)=>{const u=props.users.find(u=>u.id===row.id);if(u)destroy(u)}
</script>
<template>
  <Head v-if="!inPilotHost" title="用户 · BYL ERP" />
  <PageLayout title="用户" :breadcrumbs="['BYL ERP', '设置', '用户']">
    <section class="mvp-page">
      <div class="mvp-page-heading">
        <div><p class="mvp-kicker">系统设置</p><h2>用户</h2><p>管理 ERP 用户账户、状态与角色权限模板。</p></div>
        <Link class="mvp-button mvp-button-primary" href="/settings/users/create">新增用户</Link>
      </div>
      <GlobalGridTemplates v-if="orderRegistryPilotEnabled" namespace="grid.identity.users.v2" title="用户" :columns="columns" :rows="users" :required-column-ids="['actions']" row-identity-key="id" :default-pinned-right="1" cell-text-selection>
        <template #cell-status="{row}"><span class="mvp-status">{{row.is_active?'已启用':'已停用'}}</span></template>
        <template #cell-actions="{row}"><Link :href="'/settings/users/'+row.id+'/edit'">编辑</Link><button class="mvp-button" type="button" :disabled="row.id===selfId && !!row.is_active" @click="toggleRow(row)">{{row.is_active?'停用':'启用'}}</button><button class="mvp-button" type="button" :disabled="row.id===selfId" @click="destroyRow(row)">删除</button></template>
      </GlobalGridTemplates>
      <div v-else class="mvp-table-wrap">
        <table class="mvp-table">
          <thead><tr><th>姓名</th><th>邮箱</th><th>角色</th><th>状态</th><th></th></tr></thead>
          <tbody>
            <tr v-for="user in users" :key="user.id">
              <td>{{ user.name }}</td>
              <td>{{ user.email }}</td>
              <td>{{ user.role?.label ?? '未分配' }}</td>
              <td><span class="mvp-status">{{ user.is_active ? '已启用' : '已停用' }}</span></td>
              <td>
                <Link :href="`/settings/users/${user.id}/edit`">编辑</Link>
                <button class="mvp-button" type="button" :disabled="isSelf(user) && user.is_active" @click="toggleActive(user)">
                  {{ user.is_active ? '停用' : '启用' }}
                </button>
                <button class="mvp-button" type="button" :disabled="isSelf(user)" @click="destroy(user)">删除</button>
              </td>
            </tr>
            <tr v-if="users.length === 0"><td colspan="5" class="mvp-empty">暂无用户</td></tr>
          </tbody>
        </table>
      </div>
    </section>
  </PageLayout>
</template>
