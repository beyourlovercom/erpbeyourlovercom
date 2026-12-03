<script setup lang="ts">
import { computed } from 'vue'
import {nodeStates,type Workflow,type Events} from './restockWorkflow'
const props=defineProps<{workflow:Workflow; events:Events; compact?:boolean; selected?:string; historicallyCompleted?:boolean}>()
const emit=defineEmits<{select:[id:string]}>()
const states=computed(()=>nodeStates(props.workflow,props.events,props.historicallyCompleted))
const done=computed(()=>states.value.filter(n=>n.state==='verified'||n.state==='inferred').length)
const names:Record<string,string>={verified:'凭证完成',inferred:'推定完成',current:'待处理',pending:'待完成'}
</script>
<template>
  <div class="scm-stepper" :class="{compact}">
    <div v-if="compact" class="mini" :aria-label="done+' / '+states.length+' 节点已完成'">
      <i v-for="n in states" :key="n.id" :class="n.state" :title="n.label+' · '+names[n.state]"/>
    </div>
    <div v-else class="steps">
      <button v-for="(n,i) in states" :key="n.id" type="button" :class="[n.state,{chosen:selected===n.id}]" @click="emit('select',n.id)">
        <span class="dot">{{n.state==='verified'||n.state==='inferred'?'✓':i+1}}</span>
        <strong>{{n.label}}</strong><small>{{names[n.state]}}</small><small v-if="n.event">{{n.event.date}}</small>
      </button>
    </div>
    <small v-if="compact">{{done}} / {{states.length}} 节点 · {{Math.round(done/states.length*100)}}%</small>
  </div>
</template>
<style scoped>
.scm-stepper{min-width:0}.mini{display:flex;gap:3px;width:150px;margin:0 0 5px}.mini i{height:7px;flex:1;border-radius:2px;background:#e2e8f0}.mini i.verified{background:#27986a}.mini i.inferred{background:repeating-linear-gradient(135deg,#80ba9e 0 3px,#d7eee1 3px 6px)}.mini i.current{background:#6659dc}.steps{display:grid;grid-template-columns:repeat(6,minmax(105px,1fr));gap:10px;padding:18px 0}.steps button{position:relative;display:flex;align-items:center;flex-direction:column;gap:5px;background:#fff;border:1px solid transparent;border-radius:8px;padding:10px 4px;color:#46536a;cursor:pointer}.steps button.chosen{border-color:#8175eb;background:#f5f3ff}.steps button:hover{background:#f8fafc}.dot{width:32px;height:32px;border-radius:50%;background:#e2e8f0;color:#657188;display:grid;place-items:center;font-weight:700}.verified .dot{background:#238b62;color:white}.inferred .dot{background:repeating-linear-gradient(135deg,#80ba9e 0 4px,#d7eee1 4px 8px);color:#145c43}.current .dot{background:#5146cf;color:white}.steps strong{font-size:13px}.steps small,.compact small{font-size:11px;color:#67758a}@media(max-width:850px){.steps{grid-template-columns:repeat(3,minmax(85px,1fr))}}
</style>
