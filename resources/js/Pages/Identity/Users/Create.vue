<script setup lang="ts">
import { computed,watch } from 'vue'
import { Head, useForm } from '@inertiajs/vue3'
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue'

const props=defineProps<{ rolePresets: { value: string; label: string }[]; dealerOptions?:{id:number;name:string;entries:{value:string;label:string}[]}[] }>()
const form = useForm({ name: '', email: '', password: '', password_confirmation: '', role: '',dealer_company_id:null as number|null,dealer_landing_key:'' })
const entries=computed(()=>(props.dealerOptions??[]).find(d=>d.id===form.dealer_company_id)?.entries??[])
watch(()=>form.dealer_company_id,()=>{form.dealer_landing_key=entries.value[0]?.value??''})
const submit = () => form.post('/settings/users')
</script>
<template>
  <Head title="新增用户 · BYL ERP" />
  <AuthenticatedLayout title="新增用户" :breadcrumbs="['BYL ERP', '设置', '用户', '新增']">
    <section class="mvp-page">
      <div class="mvp-page-heading"><div><p class="mvp-kicker">系统设置</p><h2>新增用户</h2></div><div class="mvp-form-actions page-header-actions"><a class="mvp-button" href="/settings/users">取消</a><a class="mvp-button" href="/settings/users">返回列表</a><button type="submit" form="user-create-form" class="mvp-button mvp-button-primary" :disabled="form.processing">保存用户</button></div></div>
      <form id="user-create-form" class="mvp-form" @submit.prevent="submit">
        <div class="mvp-form-grid">
          <label>姓名<input v-model="form.name" required></label>
          <span v-if="form.errors.name" class="mvp-field-error">{{ form.errors.name }}</span>
          <label>邮箱<input v-model="form.email" type="email" required></label>
          <span v-if="form.errors.email" class="mvp-field-error">{{ form.errors.email }}</span>
          <label>密码<input v-model="form.password" type="password" minlength="6" required autocomplete="new-password"></label>
          <span v-if="form.errors.password" class="mvp-field-error">{{ form.errors.password }}</span>
          <label>确认密码<input v-model="form.password_confirmation" type="password" minlength="6" required autocomplete="new-password"></label>
          <label>角色
            <select v-model="form.role" required>
              <option value="" disabled>请选择角色</option>
              <option v-for="preset in rolePresets" :key="preset.value" :value="preset.value">{{ preset.label }}</option>
            </select>
          </label>
          <p v-if="form.role==='collaborator'" class="text-sm text-gray-500">协作者默认仅有工作台权限；创建后在该用户的个人权限中单独授权设计师数据、工厂填报或包装测量。</p>
          <span v-if="form.errors.role" class="mvp-field-error">{{ form.errors.role }}</span>
          <template v-if="form.role==='dealer'">
            <label>关联经销商<select v-model="form.dealer_company_id" required><option :value="null" disabled>请选择 B2B 经销商</option><option v-for="d in dealerOptions" :key="d.id" :value="d.id">{{d.name}}</option></select></label>
            <span v-if="form.errors.dealer_company_id" class="mvp-field-error">{{form.errors.dealer_company_id}}</span>
            <label>默认登录入口<select v-model="form.dealer_landing_key" required><option value="" disabled>请选择入口</option><option v-for="e in entries" :key="e.value" :value="e.value">{{e.label}}</option></select></label>
            <span v-if="form.errors.dealer_landing_key" class="mvp-field-error">{{form.errors.dealer_landing_key}}</span>
          </template>
        </div>
      </form>
    </section>
  </AuthenticatedLayout>
</template>
