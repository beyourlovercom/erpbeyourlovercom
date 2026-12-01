<script lang="ts">
export type AllocationTab = 'pending'|'review'|'frozen'|'rejected'|'recommendation'|'inventory'|'manual'|'gift'|'processed'|'all'
export type AllocationTabCounts = Partial<Record<AllocationTab,number>>
export const allocationTabQuery=(tab:Exclude<AllocationTab,'review'>):Record<string,string> =>
  tab==='rejected'?{rejected:'1'}:['frozen','processed','all'].includes(tab)?{allocation_view:tab}:
  ['recommendation','inventory','manual','gift'].includes(tab)?{allocation_tab:tab}:{}
</script>
<script setup lang="ts">
const props=defineProps<{active:AllocationTab|null;counts:AllocationTabCounts;showReview:boolean}>()
defineEmits<{select:[tab:AllocationTab]}>()
const tabs:{key:AllocationTab;label:string}[]=[
  {key:'pending',label:'待分仓'},{key:'review',label:'分仓审核'},{key:'frozen',label:'冻结分仓'},
  {key:'rejected',label:'⚠ 驳回待处理'},{key:'recommendation',label:'仓库建议'},{key:'inventory',label:'库存待核实'},
  {key:'manual',label:'人工处理'},{key:'gift',label:'礼品待确认'},{key:'processed',label:'已处理'},{key:'all',label:'全部'},
]
</script>
<template>
  <nav class="tabs" aria-label="分仓业务视图">
    <template v-for="tab in tabs" :key="tab.key">
      <button v-if="tab.key!=='review'||showReview" type="button"
        :data-testid="'allocation-'+tab.key+'-tab'" :class="{active:active===tab.key,warning:tab.key==='rejected'&&(counts.rejected??0)>0}"
        :aria-current="active===tab.key?'page':undefined" @click="$emit('select',tab.key)">
        {{ tab.label }} <span v-if="counts[tab.key]!==undefined">{{ counts[tab.key] }}</span>
      </button>
    </template>
  </nav>
</template>
<style scoped>
.tabs{display:flex;gap:6px;border-bottom:1px solid #e6ebf1;overflow-x:auto;white-space:nowrap}
.tabs button{flex-shrink:0;border:0;background:transparent;padding:10px 13px;color:#59677c;cursor:pointer;border-bottom:2px solid transparent;font:inherit}
.tabs button span{color:#8a96a8;margin-left:4px}
.tabs button.active{color:#1261d7;font-weight:750;border-bottom-color:#1d72f2}
.tabs button.warning{color:#b45309;font-weight:800}.tabs button.warning span{color:#b45309}
.tabs button.warning.active{border-bottom-color:#d97706}
.tabs button:focus-visible{outline:2px solid #1261d7;outline-offset:-2px}
</style>
