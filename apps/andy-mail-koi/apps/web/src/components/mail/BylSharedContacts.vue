<script setup lang="ts">
import CopyEmail from "./CopyEmail.vue"
import { Menu, Plus, Search, Trash2 } from 'lucide-vue-next'
import { showToast } from '~/composables/useToast'
const props=defineProps<{canCompose:boolean}>()
const emit=defineEmits<{openNavigation:[]}>()
type Contact={name:string,email:string}
type Result={contacts:Contact[],revision:string,canEdit:boolean}
const rows=ref<Contact[]>([]),revision=ref(''),canEdit=ref(false),query=ref(''),busy=ref(false),notice=ref('')
const visible=computed(()=>rows.value.map((c,index)=>({c,index})).filter(({c})=>!query.value||[c.name,c.email].some(x=>x.toLowerCase().includes(query.value.toLowerCase()))))
const router=useRouter(),route=useRoute()
async function load(){busy.value=true;try{const r=await $fetch<Result>('/api/byl-contacts');rows.value=r.contacts;revision.value=r.revision;canEdit.value=r.canEdit;notice.value=''}catch{rows.value=[];canEdit.value=false;notice.value='共享联系人不可用或未授权。'}finally{busy.value=false}}
async function save(){if(!canEdit.value||busy.value)return;busy.value=true;try{const r=await $fetch<Result>('/api/byl-contacts',{method:'PUT',body:{contacts:rows.value,revision:revision.value}});rows.value=r.contacts;revision.value=r.revision;notice.value='共享联系人已保存'}catch{notice.value='不能保存：请检查邮箱、重复联系人或同事修改冲突。刷新前可复制未保存内容。'}finally{busy.value=false}}
function compose(email:string){if(!props.canCompose)return;void router.push({name:'compose',query:{recipient:email,returnTo:route.fullPath}})}
onMounted(load)
</script>
<template>
  <section class="koi-sheet flex h-full min-w-0 flex-1 flex-col overflow-hidden rounded-2xl p-4 sm:p-6" data-testid="byl-shared-contacts">
    <header class="flex flex-wrap items-center justify-between gap-3 border-b border-border pb-4">
      <div class="flex items-center gap-2"><button class="lg:hidden" aria-label="打开导航" @click="emit('openNavigation')"><Menu class="size-5"/></button><div><h2 class="text-lg font-semibold">共享联系人</h2><p class="text-xs text-muted-foreground">与 ERP 原联系人表共用，个人邮件不会自动导入。</p></div></div>
      <div class="flex items-center gap-2"><button class="rounded-lg border border-border px-3 py-1.5 text-sm" :disabled="busy" @click="load">刷新</button><button v-if="canEdit" class="inline-flex items-center gap-1 rounded-lg border border-border px-3 py-1.5 text-sm" @click="rows.push({name:'',email:''})"><Plus class="size-4"/>新增</button><button v-if="canEdit" class="rounded-lg bg-primary px-3 py-1.5 text-sm text-primary-foreground" :disabled="busy" @click="save">保存</button></div>
    </header>
    <label class="my-4 flex items-center gap-2 rounded-xl border border-border px-3 py-2"><Search class="size-4"/><input v-model="query" class="min-w-0 flex-1 bg-transparent text-sm outline-none" placeholder="搜索姓名或邮箱"/></label>
    <div v-if="notice" role="status" class="mb-3 text-sm text-muted-foreground">{{notice}}</div>
    <div class="min-h-0 flex-1 space-y-2 overflow-y-auto">
      <div v-for="{c,index} in visible" :key="index" class="flex flex-wrap items-center gap-2 rounded-xl border border-border/70 p-2 text-sm">
        <input v-model="c.name" aria-label="联系人姓名" :disabled="!canEdit" class="w-32 min-w-0 rounded-lg bg-background p-2" placeholder="姓名"/>
        <input v-if="canEdit" v-model="c.email" aria-label="联系人邮箱" class="min-w-[180px] flex-1 rounded-lg bg-background p-2" placeholder="邮箱"/><div v-else class="min-w-[180px] flex-1 p-2"><CopyEmail :email="c.email"/></div>
        <button v-if="canCompose" class="rounded-lg border border-border px-3 py-1.5" :disabled="!c.email" @click="compose(c.email)">写邮件</button>
        <button v-if="canEdit" class="rounded-md p-2 text-muted-foreground" aria-label="删除联系人" @click="rows.splice(index,1)"><Trash2 class="size-4"/></button>
      </div>
      <div v-if="!busy&&!visible.length" class="p-10 text-center text-sm text-muted-foreground">暂无联系人</div>
    </div>
  </section>
</template>
