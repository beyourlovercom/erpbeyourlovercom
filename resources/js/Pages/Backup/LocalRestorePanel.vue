<script setup lang="ts">
import { onMounted, onUnmounted, ref } from 'vue'
type Preview = {id:string;state:string;sha256:string;bytes:number;manifest:{created_at?:string;git_sha?:string}}
type Status = {id:string;state:string;error?:string|null}
const endpoint='/settings/backup/local-restore'
const file=ref<File|null>(null)
const fileInput=ref<HTMLInputElement|null>(null)
const preview=ref<Preview|null>(null)
const run=ref<Status|null>(null)
const busy=ref(false)
const error=ref('')
const key='erp-local-synthetic-restore-run'
const names:Record<string,string>={uploaded:'已上传',compatible:'预检通过',queued:'等待后台执行',starting:'启动恢复',downloading:'读取备份',verifying:'文件校验',decrypting:'认证解密',snapshotting:'创建回滚快照',restoring:'恢复数据库及附件',migrating:'验证版本',health_checking:'健康检查',reconciling:'中断恢复回滚',completed:'恢复成功',failed:'恢复失败',rolled_back:'失败，已回滚'}
let timer:ReturnType<typeof setTimeout>|undefined
let closed=false
function choose(e:Event){file.value=(e.target as HTMLInputElement).files?.[0]??null;preview.value=null;error.value=''}
function headers(){return {Accept:'application/json','X-CSRF-TOKEN':document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content??''}}
async function json(url:string,init:RequestInit={}){
  const res=await fetch(url,{credentials:'same-origin',cache:'no-store',...init,headers:{...headers(),...init.headers}})
  const data=await res.json().catch(()=>({}))
  if(!res.ok) throw Error(data.error??'restore_request_failed')
  return data
}
async function upload(){
  if(!file.value||busy.value)return
  busy.value=true;error.value='';preview.value=null
  try{
    const body=new FormData();body.append('backup',file.value)
    preview.value=await json(endpoint+'/upload',{method:'POST',body})
  }catch(e){error.value=String((e as Error).message)}finally{busy.value=false}
}
async function approve(){
  if(!preview.value||busy.value)return
  busy.value=true;error.value=''
  const p=preview.value
  try{
    run.value=await json(endpoint+'/'+p.id+'/approve',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({sha256:p.sha256})})
    sessionStorage.setItem(key,p.id);preview.value=null;file.value=null
    if(fileInput.value) fileInput.value.value=''
  }catch(e){error.value=String((e as Error).message)}finally{busy.value=false}
}
async function poll(){
  const id=run.value?.id??sessionStorage.getItem(key)
  if(id&&!closed){
    try{run.value=await json(endpoint+'/'+id)}catch(e){error.value=String((e as Error).message)}
  }
  if(!closed)timer=setTimeout(poll,3000)
}
onMounted(poll)
onUnmounted(()=>{closed=true;clearTimeout(timer)})
</script>
<template>
  <section class="mvp-panel local-restore-panel">
    <h3>完整恢复（本机合成数据测试）</h3>
    <p>仅隔离测试环境。恢复会替换目标数据库和附件；系统自动创建回滚快照。</p>
    <input ref="fileInput" type="file" accept=".enc" aria-label="选择加密备份" @change="choose" />
    <button class="erp-btn" type="button" :disabled="!file||busy" @click="upload">上传并预检</button>
    <div v-if="preview">
      <p>预检通过 · {{ (preview.bytes/1000000).toFixed(2) }} MB</p>
      <p>备份版本：{{ preview.manifest.git_sha?.slice(0,8) }} · {{ preview.manifest.created_at }}</p>
      <button class="erp-btn erp-btn-primary" :disabled="busy" @click="approve">一键恢复</button>
    </div>
    <p v-if="run" role="status">{{ names[run.state]??run.state }}<span v-if="run.error"> · {{ run.error }}</span></p>
    <p v-if="error" role="alert" class="erp-field-error">
      {{ error==='restore_password_confirmation_required'?'请先确认现有管理员密码。':error }}
      <a v-if="error==='restore_password_confirmation_required'" href="/user/confirm-password">确认密码</a>
    </p>
  </section>
</template>
<style scoped>
.local-restore-panel{display:grid;justify-items:start;gap:var(--byl-space-12);padding:var(--byl-space-20);border:1px solid var(--byl-border-subtle);border-radius:var(--byl-radius-lg);background:var(--byl-surface)}
.local-restore-panel p,.local-restore-panel h3{margin:0}
</style>

