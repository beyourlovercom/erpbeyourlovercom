<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { computed, onBeforeUnmount, onDeactivated, ref } from 'vue'
import axios from 'axios'
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue'
type Asset = { id:string; name:string; category:string; host:string|null; configured:boolean; partial?:boolean; storage:string; editable:boolean; locked:boolean; last_verified:string|null; health?:string|null; write_health?:string|null; fields?:{key:string;label:string}[] }
const props=defineProps<{assets:Asset[];owner:boolean;provisioned:boolean;vaultStatus:string}>()
const search=ref(''), category=ref(''), selected=ref<Asset|null>(null), unlocked=ref(false), key=ref(''), secret=ref(''), confirm=ref(false), busy=ref(false), message=ref('')
const envValues=ref<Record<string,string>>({}), allowAdmin=ref(false)
const categories=computed(()=>[...new Set(props.assets.map(a=>a.category))])
const rows=computed(()=>props.assets.filter(a=>(!category.value||a.category===category.value)&&[a.name,a.host,a.id].join(' ').toLowerCase().includes(search.value.toLowerCase())))
function reset(){allowAdmin.value=false;envValues.value={};key.value='';secret.value='';confirm.value=false;unlocked.value=false}
onBeforeUnmount(reset)
onDeactivated(reset)
function choose(a:Asset){if(busy.value)return;reset();selected.value=a;message.value=''}
async function unlock(){if(!selected.value||busy.value||!props.owner||!props.provisioned||!selected.value.editable)return;busy.value=true;message.value='';try{await axios.post('/setting/api/unlock',{scope:selected.value.id,confirm:true},{headers:{Accept:'application/json'}});unlocked.value=true;confirm.value=false}catch{message.value='解锁未成功，请检查当前登录账号是否为 Owner，以及凭据库状态。'}finally{busy.value=false}}
async function save(){if(!selected.value||!confirm.value||!unlocked.value)return;busy.value=true;try{if(selected.value.fields?.length&&selected.value.id!=='andy-core'){await axios.put('/setting/api/environment/'+selected.value.id,{values:Object.fromEntries(Object.entries(envValues.value).filter(([,v])=>v.trim()!=='')),confirm:true,...(selected.value.id==='wordpress-rest'?{allow_admin:allowAdmin.value}:{})},{headers:{Accept:'application/json'}})}else{await axios.put((selected.value.id==='andy-core'?'/setting/api/andy-core':'/setting/api/warehouse/'+selected.value.id.replace('warehouse-','')),{app_key:key.value,app_secret:secret.value,confirm:true},{headers:{Accept:'application/json'}})};message.value='已保存，自动重新上锁。请重新核验连接。'}catch{message.value='保存未确认，请重新核对并解锁。'}finally{reset();busy.value=false}}
async function testWordPressRest(){if(busy.value)return;busy.value=true;message.value='';try{const {data}=await axios.post('/setting/api/wordpress-rest/test',{}, {headers:{Accept:'application/json'}});message.value='认证成功 · API 用户 ID '+data.actor_id+' · 作者 ID '+data.author_id+' · Rank Math '+(data.seo_ready?'接口可用':'待核验')+' · 未写入文章'}catch{message.value='连接未通过，请核对已保存的应用密码及账号权限。'}finally{busy.value=false}}
</script>
<template>
  <Head title="API 管理 · BYL ERP"/>
  <AuthenticatedLayout title="API 管理" :breadcrumbs="['BYL ERP','设置','API 管理']">
    <section class="mvp-page api-page">
      <div class="mvp-page-heading"><h2>API 管理</h2></div>
      <article class="mvp-card api-card">
        <h3>配置保护</h3><p>所有凭证默认锁定。正常业务 API 调用不受配置锁影响。连接配置不展示明文凭证。</p>
        <p v-if="!provisioned">Owner 身份尚未配置，所有修改保持禁止。</p>
        <p>目标环境凭证库：{{ vaultStatus==='ready'?'已封存':vaultStatus==='unavailable'?'不可用（禁止使用未核验凭证）':'尚未配置' }}。站点身份和连接地址不随凭证轮换。</p>

        <div class="filters"><input v-model="search" placeholder="搜索 API 名称、域名" aria-label="搜索 API"/><select v-model="category" aria-label="API 分类"><option value="">全部分类</option><option v-for="c in categories" :key="c">{{ c }}</option></select></div>
        <div class="scroll"><table><thead><tr><th>接口</th><th>分类</th><th>域名</th><th>凭证</th><th>保护</th><th>连接状态 / 最近核验</th><th>操作</th></tr></thead><tbody><tr v-for="a in rows" :key="a.id"><td>{{ a.name }}<small>{{ a.storage }}</small></td><td>{{ a.category }}</td><td>{{ a.host||'—' }}</td><td>{{ a.configured?'已配置（隐藏）':a.partial?'部分配置':'未配置' }}</td><td>🔒 已锁定</td><td>{{ a.health||'待核验' }}<small>{{ a.write_health||'' }}</small><small>{{ a.last_verified||'未记录' }}</small></td><td><button class="mvp-button" @click="choose(a)" :disabled="busy">详情</button></td></tr></tbody></table></div>
      </article>
      <article v-if="selected" class="mvp-card api-card">
        <h3>{{ selected.name }}</h3><p>{{ selected.storage }} · {{ selected.configured?'已配置':'未配置' }} · {{ unlocked?'本次修改授权有效':'已锁定' }}</p>
        <div v-if="selected.id==='wordpress-rest'"><p>网站：https://www.beyourlover.com · 文章作者：Andy（ID 7）。仅保存凭据，不启用博客自动发布。独立于 WooCommerce 和 Andy Core。</p><button v-if="owner&&vaultStatus==='ready'" class="mvp-button" :disabled="busy" @click="testWordPressRest">测试连接（只读）</button></div>
        <p v-if="!selected.editable">现阶段此接口为只读配置资产，不可通过本页修改。</p>
        <template v-else-if="owner&&provisioned">
          <div v-if="!unlocked" class="fields"><p>点击后仅解锁当前 API，一次保存有效，10 分钟后自动失效。</p><button class="mvp-button mvp-button-primary" :disabled="busy" @click="unlock">解锁</button></div>
          <form v-else @submit.prevent="save" class="fields"><template v-if="selected.fields?.length&&selected.id!=='andy-core'"><label v-for="field in selected.fields" :key="field.key">{{ field.label }}<input v-model="envValues[field.key]" :type="selected.id==='wordpress-rest'&&field.key.endsWith('native_username')?'text':'password'" autocomplete="new-password" :required="selected.id==='wordpress-rest'" :placeholder="selected.id==='wordpress-rest'?'请输入':'留空保持原值'"/></label></template><template v-else><label>新 App Key<input v-model="key" type="password" autocomplete="new-password" required/></label><label>新 App Secret<input v-model="secret" type="password" autocomplete="new-password" required/></label></template><label v-if="selected.id==='wordpress-rest'"><input v-model="allowAdmin" type="checkbox"/> 我明确授权使用 Andy 管理员的应用密码（凭据继承该账号权限，建议使用权限较小的账号）</label><label><input v-model="confirm" type="checkbox"/> 确认修改并重新上锁</label><button class="mvp-button mvp-button-primary" :disabled="busy||!confirm">保存并上锁</button></form>
        </template>
        <p v-else>仅经过配置的 Owner 可以解锁。</p><p v-if="message" role="status">{{ message }}</p>
      </article>
    </section>
  </AuthenticatedLayout>
</template>
<style scoped>
.api-page{display:grid;gap:12px;max-width:1280px;margin:auto}.api-card{padding:16px;min-width:0}.api-card p{color:var(--byl-text-secondary)}.filters{display:flex;gap:12px;margin:12px 0;flex-wrap:wrap}.filters input,.filters select,.fields input:not([type=checkbox]){border:1px solid var(--byl-border-subtle);border-radius:8px;padding:8px;background:var(--byl-readonly-bg);color:var(--byl-text)}.scroll{overflow:auto}table{width:100%;border-collapse:collapse;white-space:nowrap}th,td{text-align:left;padding:10px;border-bottom:1px solid var(--byl-border-subtle);font-size:14px}td small{display:block;color:var(--byl-text-muted)}.fields{display:grid;gap:12px;max-width:480px}.fields label{display:grid;gap:4px}.fields label:has(input[type=checkbox]){display:flex;align-items:center}
</style>
