<script setup lang="ts">
import { Head, usePage } from '@inertiajs/vue3'
import type { Page } from '@inertiajs/core'
import { cloneVNode, computed, defineComponent, onBeforeUnmount, onMounted, onUnmounted, onActivated, onDeactivated, provide, reactive, watch, type VNode } from 'vue'
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue'
import { PILOT_MAX_INSTANCES, clearPilotPages, pilotCachedKeys, pilotContentKey, pilotShellMetaKey, type PilotShellMeta, pilotRoutes, pilotTitle, rememberPilotPage } from '../../lib/workspaceKeepAlivePilot'
import { workspaceKey } from '../../lib/workspaceTabs'

const props=defineProps<{ child: VNode }>()
const page=usePage()
const key=computed(()=>workspaceKey(page.url)!)
const meta=reactive<Record<string,PilotShellMeta>>({})
const title=computed(()=>meta[key.value]?.title??pilotTitle[key.value])
const breadcrumbs=computed(()=>meta[key.value]?.breadcrumbs??['BYL ERP',title.value])
const wrappers=Object.fromEntries(pilotRoutes.map((route,i)=>[route,defineComponent({
  name:'WorkspacePilotPage'+i,
  props:{child:{type:Object,required:true}},
  setup(p){provide(pilotContentKey,true);provide(pilotShellMetaKey,value=>{meta[route]=value});onMounted(()=>console.log('PILOT_MOUNT',route));onUnmounted(()=>console.log('PILOT_UNMOUNT',route));onActivated(()=>console.log('PILOT_ACTIVATE',route));onDeactivated(()=>console.log('PILOT_DEACTIVATE',route));return ()=>cloneVNode(p.child as VNode,{key:route})},
})]))
const cachedNames=computed(()=>pilotCachedKeys.value.map(route=>wrappers[route]?.name).filter(Boolean) as string[])
watch(()=>[page.url,page.props,page.version],()=>rememberPilotPage(page as unknown as Page),{immediate:true})
onBeforeUnmount(clearPilotPages)
</script>
<template>
  <Head :title="title+' · BYL ERP'" />
  <AuthenticatedLayout :data-pilot-active="key" :data-pilot-cached="pilotCachedKeys.join(',')" :title="title" :breadcrumbs="breadcrumbs">
    <KeepAlive :include="cachedNames" :max="PILOT_MAX_INSTANCES">
      <component :is="wrappers[key]" :key="key" :child="props.child" />
    </KeepAlive>
  </AuthenticatedLayout>
</template>
