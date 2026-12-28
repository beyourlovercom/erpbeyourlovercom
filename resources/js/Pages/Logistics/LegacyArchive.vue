<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3'
import { ref, watch } from 'vue'
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue'
import LegacyArchiveRows from '../../Components/Logistics/LegacyArchiveRows.vue'
import type { LegacyRow } from '../../lib/legacyArchive'

type Batch = { id:number;filename:string;state:string;row_count:number;evidence_only?:boolean;source_sha256:string;manifest_sha256:string;groups:Record<string,number> }
type BatchList = Pick<Batch,'id'|'filename'|'state'|'row_count'>
const props=defineProps<{rows:{data:LegacyRow[];total:number;current_page:number;last_page:number;per_page:number};filters:{q:string;batch:number|null;per_page:number};batch:Batch|null;batches:BatchList[];canManage:boolean;previewEnabled:boolean;commitEnabled:boolean}>()
const q=ref(props.filters.q)
const perPage=ref(props.filters.per_page)
const file=ref<File|null>(null)
const evidenceOnly=ref(false)
const confirmation=ref('')
const busy=ref(false)
const error=ref('')
watch(()=>props.filters.q,v=>q.value=v)
watch(()=>props.batch?.manifest_sha256,()=>confirmation.value='')
const choose=(e:Event)=>{file.value=(e.target as HTMLInputElement).files?.[0]??null}
const go=(page=1)=>router.get('/logistics/historical-archive',{q:q.value.trim(),batch:props.filters.batch,per_page:perPage.value,page},{preserveScroll:true,preserveState:true,replace:true})
const request=(url:string,payload:Record<string,string|File|number>)=>{busy.value=true;error.value='';router.post(url,payload,{preserveScroll:true,onError:e=>{error.value=Object.values(e).join('；')},onSuccess:()=>{confirmation.value='';file.value=null},onFinish:()=>{busy.value=false}})}
const preview=()=>{if(file.value&&props.previewEnabled&&!busy.value)request('/logistics/historical-archive/preview',{file:file.value,evidence_only:evidenceOnly.value?1:0})}
const refresh=()=>{if(props.batch&&props.previewEnabled&&!busy.value)request('/logistics/historical-archive/'+props.batch.id+'/refresh',{})}
const decide=(action:'commit'|'rollback')=>{
  const b=props.batch;if(!b||!props.commitEnabled||busy.value)return
  const code=(action==='commit'?'ARCHIVE-':'ROLLBACK-')+b.manifest_sha256.slice(0,12)
  if(confirmation.value!==code)return
  request('/logistics/historical-archive/'+b.id+'/'+action,{manifest_sha256:b.manifest_sha256,confirmation:confirmation.value})
}
const stateLabels:Record<string,string>={preview:'未提交预览',committed:'已归档',rolled_back:'已撤回'}
const label=(state:string)=>stateLabels[state]??state
const groupLabels:Record<string,string>={exact_order_tracking:'精确已存在',order_only_review:'仅订单匹配',tracking_only_review:'仅运单匹配',unmatched:'未匹配',identity_conflict:'身份冲突',missing_tracking:'缺运单',missing_order:'缺订单',missing_order_and_tracking:'缺订单与运单',tracking_requires_review:'非标准运单',source_variant_review:'补充分歧证据'}
const groupLabel=(kind:string)=>groupLabels[kind]??kind
</script>
<template>
  <Head title="历史物流档案 · BYL ERP"/>
  <AuthenticatedLayout title="历史物流档案" :breadcrumbs="['BYL ERP','物流','历史物流档案']">
    <section class="mvp-page legacy-page">
      <header class="legacy-heading"><div><h2>历史物流档案 V1</h2><p>仅保存历史证据；不创建订单、Shipment、发货任务，不扣库存、不通知、不计入运营报表。录入时间原样保留，缺年份不补造。</p></div><div class="mvp-actions"><Link class="mvp-button" href="/orders">订单总表</Link><Link class="mvp-button" href="/logistics/historical-import">历史物流控制台</Link></div></header>
      <div v-if="canManage" class="mvp-card legacy-section">
        <h3>归档批次</h3><p>同一文件校验值只建立一个批次。仅 Owner 可预览和明确审批，正式写入闸门默认关闭。</p>
        <div class="legacy-filters"><input type="file" accept=".xlsx" :disabled="!previewEnabled||busy" @change="choose"/><label><input type="checkbox" v-model="evidenceOnly" :disabled="!previewEnabled||busy"/> 补充分歧证据（禁止自动关联订单）</label><button type="button" class="mvp-button" :disabled="!file||!previewEnabled||busy" @click="preview">读取 8 列生成预览</button><span v-if="!previewEnabled">预览尚未授权</span></div>
        <p v-if="error" class="legacy-error" role="alert">{{error}}</p>
        <div class="legacy-batches"><Link class="mvp-button" href="/logistics/historical-archive">全部已归档记录</Link><Link v-for="b in batches" :key="b.id" class="mvp-button" :href="'/logistics/historical-archive?batch='+b.id">#{{b.id}} {{b.filename}} · {{label(b.state)}} · {{b.row_count}}行</Link></div>
        <template v-if="batch">
          <h3>批次 #{{batch.id}} · {{label(batch.state)}} · {{batch.row_count}} 行<template v-if="batch.evidence_only"> · 仅补充证据</template></h3>
          <p>源 SHA-256 <code>{{batch.source_sha256}}</code></p><p>清单 SHA-256 <code>{{batch.manifest_sha256}}</code></p>
          <div class="legacy-batches"><span v-for="(count,k) in batch.groups" :key="k">{{groupLabel(k)}}：{{count}}</span></div>
          <button v-if="batch.state==='preview'" type="button" class="mvp-button" :disabled="!previewEnabled||busy" @click="refresh">重新核验 ERP 关联并刷新预览</button>
          <div v-if="batch.state==='preview'||batch.state==='committed'" class="legacy-filters"><label>精确审批码 <code>{{batch.state==='preview'?'ARCHIVE-':'ROLLBACK-'}}{{batch.manifest_sha256.slice(0,12)}}</code> <input v-model="confirmation" :disabled="!commitEnabled||busy"/></label><button type="button" class="mvp-button" :disabled="!commitEnabled||busy||confirmation!==(batch.state==='preview'?'ARCHIVE-':'ROLLBACK-')+batch.manifest_sha256.slice(0,12)" @click="decide(batch.state==='preview'?'commit':'rollback')">{{batch.state==='preview'?'正式归档（无发货动作）':'撤回此档案批次'}}</button><span v-if="!commitEnabled">提交/回滚尚未授权</span></div>
        </template>
      </div>
      <form class="legacy-filters" role="search" @submit.prevent="go(1)"><input v-model="q" maxlength="120" aria-label="历史物流搜索" placeholder="原订单号 / ERP订单号 / 物流单号 / 邮箱 / SKU / 仓库"/><button class="mvp-button" type="submit">搜索</button><select v-model.number="perPage" aria-label="每页行数" @change="go(1)"><option :value="20">20</option><option :value="50">50</option><option :value="100">100</option></select><span>{{rows.total.toLocaleString('en-US')}} 条证据行</span></form>
      <p v-if="batch&&batch.state!=='committed'" class="legacy-warning">当前仅为 Owner 批次预览或已撤回记录，并未进入正式历史搜索结果。</p>
      <LegacyArchiveRows :rows="rows.data"/>
      <nav class="legacy-filters" aria-label="分页"><button class="mvp-button" :disabled="rows.current_page<=1" @click="go(rows.current_page-1)">上一页</button><span>{{rows.current_page}} / {{rows.last_page}}</span><button class="mvp-button" :disabled="rows.current_page>=rows.last_page" @click="go(rows.current_page+1)">下一页</button></nav>
    </section>
  </AuthenticatedLayout>
</template>
<style scoped>
.legacy-heading,.legacy-filters,.legacy-batches{display:flex;gap:12px;align-items:center;flex-wrap:wrap}.legacy-heading{justify-content:space-between}.legacy-heading p,.legacy-section p{color:#65717e;margin:5px 0 12px}.legacy-section{padding:16px;margin:12px 0}.legacy-filters{margin:12px 0}.legacy-filters input:not([type=file]){min-width:280px;padding:8px;border:1px solid #d9dfdf;border-radius:5px}.legacy-batches{margin:12px 0}.legacy-batches span{background:#f5f7f6;border-radius:5px;padding:5px 9px}.legacy-warning,.legacy-error{color:#a46315}code{overflow-wrap:anywhere}
</style>
