<script setup lang="ts">
import {Head,Link} from '@inertiajs/vue3'
import {ref,watch} from 'vue'
import axios from 'axios'
import ChunyiMinimalLayout from '../../Components/Orders/ChunyiMinimalLayout.vue'
import DealerLingxingSettings from '../../Components/Orders/DealerLingxingSettings.vue'
type Connection={configured:boolean;enabled:boolean;url:string|null}
const props=defineProps<{workspace:{key:string;name:string;prefix:string;base:string};external:boolean;canImport:boolean;canPrice:boolean;canAccounting:boolean;wooConnection:Connection;lingxingConnection?:{configured:boolean;verified_at:string|null;expires_at:string|null}|null}>()
const saved=ref({...props.wooConnection})
const url=ref(saved.value.url??''),key=ref(''),secret=ref(''),enabled=ref(saved.value.enabled),show=ref(false)
const busy=ref(false),message=ref(''),success=ref(false)
watch([url,key,secret,enabled],()=>{if(!busy.value){message.value='';success.value=false}},{flush:'sync'})
function payload(){return {url:url.value.trim(),consumer_key:key.value.trim()||null,consumer_secret:secret.value.trim()||null}}
function failure(e:unknown){const response=(e as {response?:{data?:{errors?:Record<string,string[]>}}})?.response;success.value=false;message.value=Object.values(response?.data?.errors??{}).flat().join('；')||'操作失败，请检查配置后重试。'}
async function testConnection(){
 if(busy.value)return
 busy.value=true;message.value='';success.value=false
 try{const {data}=await axios.post(props.workspace.base+'/settings/woo/test',payload());success.value=data.ok===true;message.value=data.message}
 catch(e){failure(e)}finally{busy.value=false}
}
async function save(){
 if(busy.value)return
 busy.value=true;message.value='';success.value=false
 try{
  const {data}=await axios.post(props.workspace.base+'/import/woo/configure',{...payload(),enabled:enabled.value})
  saved.value=data;url.value=data.url??'';enabled.value=data.enabled;key.value='';secret.value='';show.value=false
  success.value=true;message.value='设置已保存。可测试连接或返回导入页读取订单。'
 }catch(e){failure(e)}finally{busy.value=false}
}
</script>
<template>
<Head :title="workspace.name+' · 设置'"/>
<ChunyiMinimalLayout :dealer-name="workspace.name" :prefix="workspace.prefix" :base="workspace.base" active="settings" :external="external" :can-import="canImport" :can-price="canPrice" :can-accounting="canAccounting">
<main class="woo-settings">
 <h2>设置</h2>
 <DealerLingxingSettings v-if="workspace.key==='cy' && lingxingConnection" :base="workspace.base" :connection="lingxingConnection"/>
 <section class="panel">
  <header><div><h3>WooCommerce 网站连接</h3><p>仅配置本经销商网站的订单读取权限。</p></div><span class="state">{{saved.configured?(saved.enabled?'已配置 · 已启用':'已配置 · 未启用'):'尚未配置'}}</span></header>
  <form @submit.prevent="save">
   <label>网站域名<input v-model="url" type="url" placeholder="https://yourwebsite.com" :disabled="saved.configured||busy" required maxlength="260"></label>
   <small>{{saved.configured?'域名已绑定；如需更换请联系管理员审核。':'请输入公开 HTTPS 网站根域名，建议先测试连接再保存。'}}</small>
   <label>Consumer Key<input v-model="key" :type="show?'text':'password'" autocomplete="off" :required="!saved.configured" :disabled="busy" maxlength="43" :placeholder="saved.configured?'已保存，留空保留原密钥':'ck_...'"></label>
   <label>Consumer Secret<input v-model="secret" :type="show?'text':'password'" autocomplete="new-password" :required="!saved.configured" :disabled="busy" maxlength="43" :placeholder="saved.configured?'已保存，留空保留原密钥':'cs_...'"></label>
   <small>密钥加密保存，不回显。更换时必须同时填写两个密钥。</small>
   <label class="inline"><input type="checkbox" v-model="show" :disabled="busy">显示正在填写的密钥</label>
   <div class="enable"><div><strong>启用 WooCommerce 订单读取</strong><p>仅允许手动读取及确认导入，不启用自动同步或官网回写。</p></div><label class="inline"><input type="checkbox" v-model="enabled" :disabled="busy">启用读取</label></div>
   <div class="buttons"><button type="button" class="mvp-button" :disabled="busy||!url.trim()||(!saved.configured&&(!key||!secret))" @click="testConnection">测试连接</button><button type="submit" class="mvp-button mvp-button-primary" :disabled="busy">保存设置</button></div>
   <p v-if="message" role="status" :class="success?'ok':'notice'">{{message}}</p>
  </form>
  <footer><Link :href="workspace.base+'/import'">返回订单导入</Link><a href="https://woocommerce.com/document/woocommerce-rest-api/" target="_blank" rel="noopener noreferrer">WooCommerce API 配置教程</a></footer>
 </section>
</main>
</ChunyiMinimalLayout>
</template>
<style scoped>
.woo-settings{max-width:760px;margin:0 auto}.woo-settings h2{font-size:18px;margin:14px 0}.panel{background:#fff;border:1px solid #dfe3eb;border-radius:8px;padding:24px}.panel header,.enable,.buttons,footer{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}.panel h3{margin:0;font-size:17px}.panel p,small{font-size:12px;color:#64748b;margin:6px 0}.state{font-size:12px;border:1px solid #dfe3eb;border-radius:12px;padding:4px 10px;color:#596579}form{display:flex;flex-direction:column;gap:9px;margin-top:22px}form label:not(.inline){display:flex;flex-direction:column;gap:6px;font-weight:600;font-size:13px}input:not([type=checkbox]){width:100%;box-sizing:border-box;padding:10px;border:1px solid #d6dbe5;border-radius:5px;font-weight:400}.inline{display:flex;align-items:center;gap:7px;font-size:13px}.enable{border-top:1px solid #e8ebf0;margin-top:8px;padding:14px 0}.buttons{justify-content:flex-end}.ok,.notice{padding:10px;border-radius:5px}.panel p.ok{background:#edf8f1;color:#18794e}.panel p.notice{background:#fff8e9;color:#855e20}footer{margin-top:20px;font-size:13px;color:#6751a6}footer a{color:inherit}@media(max-width:600px){.panel{padding:15px}.buttons button{flex:1}}
</style>
