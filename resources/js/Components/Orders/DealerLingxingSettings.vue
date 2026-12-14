<script setup lang="ts">
import {ref} from 'vue'
import axios from 'axios'

type Connection = {configured:boolean;verified_at:string|null;expires_at:string|null}
const props = defineProps<{base:string;connection:Connection}>()
const saved = ref({...props.connection})
const appId = ref(''), appSecret = ref(''), consent = ref(false)
const busy = ref(false), message = ref(''), success = ref(false)
function failure(e:unknown) {
 const response = (e as {response?:{data?:{errors?:Record<string,string[]>}}})?.response
 success.value = false
 message.value = Object.values(response?.data?.errors??{}).flat().join('；') || '操作失败，请检查配置后重试。'
}
async function configure() {
 if (busy.value || !consent.value || !appId.value.trim() || !appSecret.value.trim()) return
 busy.value = true; message.value = ''; success.value = false
 try {
  const {data} = await axios.post<Connection>(props.base+'/settings/lingxing/configure',{app_id:appId.value.trim(),app_secret:appSecret.value.trim(),consent:true})
  saved.value = data; appId.value = ''; appSecret.value = ''; consent.value = false
  success.value = true; message.value = '凭据已加密保存，领星认证通过。订单同步尚未开放。'
 } catch(e) { failure(e) } finally { busy.value = false }
}
async function testSaved() {
 if (busy.value || !saved.value.configured) return
 busy.value = true; message.value = ''; success.value = false
 try {
  const {data} = await axios.post<Connection>(props.base+'/settings/lingxing/test')
  saved.value = data; success.value = true; message.value = '领星认证通过。'
 } catch(e) { failure(e) } finally { busy.value = false }
}
</script>
<template>
 <section class="lx-panel">
  <header><div><h3>领星 ERP API 接入</h3><p>仅用于春意合作业务授权；当前仅开放认证配置。</p></div><span class="state">{{saved.configured?'已验证并保存':'尚未配置'}}</span></header>
  <div class="info">请在领星 ERP「设置 → 业务配置 → 全局 → 开放接口」获取 App ID 和 App Secret，并联系我方管理员添加 ERP 服务器公网 IP 白名单。</div>
  <form @submit.prevent="configure">
   <label>App ID<input v-model="appId" type="password" autocomplete="off" maxlength="256" required :disabled="busy" :placeholder="saved.configured?'已保存；更换时填写新 App ID':'请输入 App ID'"></label>
   <label>App Secret<input v-model="appSecret" type="password" autocomplete="new-password" maxlength="2048" required :disabled="busy" :placeholder="saved.configured?'已保存；更换时填写新 App Secret':'请输入 App Secret'"></label>
   <small>密钥仅在服务器加密存储，不回显。更换时必须同时填写两项；认证成功后才替换原配置。</small>
   <label class="inline"><input v-model="consent" type="checkbox" required :disabled="busy">我确认已获得春意授权，知悉领星企业凭据可能访问企业全部数据，仅授权本合作业务使用。</label>
   <div v-if="saved.verified_at" class="info">最近认证：{{saved.verified_at}}（ERP 服务器时间）</div>
   <div class="buttons">
    <button v-if="saved.configured" type="button" class="mvp-button" :disabled="busy" @click="testSaved">测试已保存连接</button>
    <button type="submit" class="mvp-button mvp-button-primary" :disabled="busy||!consent||!appId.trim()||!appSecret.trim()">{{busy?'处理中…':'保存并测试连接'}}</button>
   </div>
   <p v-if="message" role="status" :class="success?'ok':'notice'">{{message}}</p>
  </form>
  <footer><a href="https://apidoc.lingxing.com/new/guides/app-id/" target="_blank" rel="noopener noreferrer">领星 API 配置教程</a><small>订单读取、SKU 绑定、物流回传：未开放</small></footer>
 </section>
</template>
<style scoped>
.lx-panel{background:#fff;border:1px solid #dfe3eb;border-radius:8px;padding:24px;margin-bottom:16px}.lx-panel header,.buttons,footer{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}.lx-panel h3{margin:0;font-size:17px}.lx-panel p,small{font-size:12px;color:#64748b;margin:6px 0}.state{font-size:12px;border:1px solid #dfe3eb;border-radius:12px;padding:4px 10px;color:#596579}.info{font-size:12px;color:#596579;background:#f5f7fb;padding:10px;border-radius:5px;margin:12px 0}form{display:flex;flex-direction:column;gap:9px;margin-top:16px}form label:not(.inline){display:flex;flex-direction:column;gap:6px;font-weight:600;font-size:13px}input:not([type=checkbox]){width:100%;box-sizing:border-box;padding:10px;border:1px solid #d6dbe5;border-radius:5px;font-weight:400}.inline{display:flex;align-items:flex-start;gap:7px;font-size:13px}.buttons{justify-content:flex-end}.ok,.notice{padding:10px;border-radius:5px}.lx-panel p.ok{background:#edf8f1;color:#18794e}.lx-panel p.notice{background:#fff8e9;color:#855e20}footer{margin-top:20px;font-size:13px;color:#6751a6}footer a{color:inherit}@media(max-width:600px){.lx-panel{padding:15px}.buttons button{flex:1}}
</style>
