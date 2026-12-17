<script setup lang="ts">
import {computed,ref,onMounted,onBeforeUnmount,nextTick} from 'vue';
import type {ColumnState} from 'ag-grid-community';
import {resolveGridActionChoices,type GridActionChoice,type GridActionDefinition} from './gridActionPreference';
import {changeDraftVisibility,makeColumnDraft,moveDraft,type GridFieldMeta} from './gridFieldCatalog';
const props=defineProps<{catalog:GridFieldMeta[];state:ColumnState[];requiredIds:string[];left:number;right:number;defaultLeft:number;defaultRight:number;defaultWidths?:Record<string,number|undefined>;defaultOrder?:string[];actionDefinitions?:GridActionDefinition[];actionChoices?:GridActionChoice[]}>();
const emit=defineEmits<{(e:'cancel'):void;(e:'save',value:{columns:ColumnState[];left:number;right:number;actionChoices:GridActionChoice[]}):void}>();
const draft=ref(makeColumnDraft(props.state,props.catalog,props.requiredIds));
const actions=ref(resolveGridActionChoices(props.actionDefinitions??[],props.actionChoices));
const actionMap=computed(()=>new Map((props.actionDefinitions??[]).map(a=>[a.id,a])));
const knownActions=computed(()=>actions.value.filter(a=>actionMap.value.has(a.id)));
function toggleAction(id:string,visible:boolean){actions.value=actions.value.map(a=>a.id===id?{...a,visible}:a)}
function toggleAllActions(visible:boolean){actions.value=actions.value.map(a=>actionMap.value.has(a.id)?{...a,visible}:a)}
let draggedAction='';
function dropAction(e:DragEvent,id:string){e.preventDefault();const from=draggedAction||e.dataTransfer?.getData('text/plain');draggedAction='';const a=actions.value.findIndex(x=>x.id===from),b=actions.value.findIndex(x=>x.id===id);if(a<0||b<0)return;const next=[...actions.value];next.splice(b,0,next.splice(a,1)[0]);actions.value=next}
function moveAction(id:string,delta:number){const i=knownActions.value.findIndex(a=>a.id===id),target=knownActions.value[i+delta];if(!target)return;const next=[...actions.value],from=next.findIndex(a=>a.id===id),to=next.findIndex(a=>a.id===target.id);next.splice(to,0,next.splice(from,1)[0]);actions.value=next}
const left=ref(props.left),right=ref(props.right),query=ref('');
const fields=computed(()=>new Map(props.catalog.map(f=>[f.id,f])));
const groups=computed(()=>{const out=new Map<string,GridFieldMeta[]>();const q=query.value.trim().toLowerCase();for(const f of props.catalog){if(!draft.value.some(c=>c.colId===f.id)||!(f.label+' '+f.id+' '+f.category).toLowerCase().includes(q))continue;const a=out.get(f.category)||[];a.push(f);out.set(f.category,a);}return [...out.entries()];});
const selected=computed(()=>draft.value.filter(c=>!c.hide));
const checked=(id:string)=>draft.value.some(c=>c.colId===id&&!c.hide);
function toggle(id:string,show:boolean){draft.value=changeDraftVisibility(draft.value,id,show,props.requiredIds);}
function toggleGroup(group:GridFieldMeta[],show:boolean){for(const f of group)toggle(f.id,show);}
const dialog=ref<HTMLElement>();let returnFocus:HTMLElement|null=null;
function onKey(e:KeyboardEvent){if(e.key==='Escape'){e.preventDefault();e.stopPropagation();emit('cancel');return}if(e.key!=='Tab'||!dialog.value)return;const els=Array.from(dialog.value.querySelectorAll<HTMLElement>('button:not(:disabled),input:not(:disabled)'));if(!els.length)return;const a=els[0],b=els[els.length-1];if(e.shiftKey&&document.activeElement===a){e.preventDefault();b.focus()}else if(!e.shiftKey&&document.activeElement===b){e.preventDefault();a.focus()}}
onMounted(()=>{returnFocus=document.activeElement as HTMLElement;document.addEventListener('keydown',onKey,true);nextTick(()=>dialog.value?.querySelector('input')?.focus())});onBeforeUnmount(()=>{document.removeEventListener('keydown',onKey,true);returnFocus?.focus()});
let dragged='';
function start(e:DragEvent,id:string){dragged=id;e.dataTransfer?.setData('text/plain',id);if(e.dataTransfer)e.dataTransfer.effectAllowed='move';}
function drop(e:DragEvent,target:string){e.preventDefault();const from=dragged||e.dataTransfer?.getData('text/plain');dragged='';if(from)draft.value=moveDraft(draft.value,from,target);}
function move(id:string,delta:number){const a=selected.value.findIndex(c=>c.colId===id),target=selected.value[a+delta];if(target)draft.value=moveDraft(draft.value,id,target.colId);}
function reset(){const unavailable=actions.value.filter(a=>!actionMap.value.has(a.id));actions.value=[...resolveGridActionChoices(props.actionDefinitions??[]),...unavailable];const fixed=new Map(props.state.filter(c=>c.pinned==='left'||c.pinned==='right').map(c=>[c.colId,c]));draft.value=(props.defaultOrder??props.catalog.map(f=>f.id)).map(id=>props.catalog.find(f=>f.id===id)).filter((f):f is GridFieldMeta=>!!f).map(f=>({colId:f.id,hide:props.requiredIds.includes(f.id)||fixed.has(f.id)?false:!f.defaultVisible,width:fixed.get(f.id)?.width??props.defaultWidths?.[f.id]}));}
function save(){emit('save',{columns:draft.value,left:Number(left.value)||0,right:Number(right.value)||0,actionChoices:actions.value});}
</script>
<template>
 <Teleport to="body"><div class="grid-v2-backdrop" @click.self="emit('cancel')">
 <section ref="dialog" class="grid-v2-dialog" role="dialog" aria-modal="true" aria-label="分类字段设置" data-testid="grid-v2-settings">
  <header><div><strong>表格列设置</strong><small>选择业务字段，拖动调整显示顺序</small></div><button type="button" aria-label="关闭" @click="emit('cancel')">×</button></header>
  <div class="grid-v2-body">
   <section class="grid-v2-panel"><h3>可选字段</h3><input v-model="query" class="grid-v2-search" placeholder="搜索字段名称或分类" aria-label="搜索字段"/>
    <div class="grid-v2-scroll"><div v-for="[category,items] in groups" :key="category" class="grid-v2-group"><div class="grid-v2-group-head"><strong>{{category}}</strong><span><button type="button" @click="toggleGroup(items,true)">全选</button><button type="button" @click="toggleGroup(items,false)">取消</button></span></div>
    <div class="grid-v2-fields"><label v-for="f in items" :key="f.id" class="grid-v2-field"><input type="checkbox" :checked="checked(f.id)" :disabled="requiredIds.includes(f.id)" @change="toggle(f.id,($event.target as HTMLInputElement).checked)"/><span class="grid-v2-field-name" :title="f.label">{{f.label}}</span><small v-if="requiredIds.includes(f.id)">必选</small></label></div><fieldset v-if="items.some(f=>f.id==='actions') && knownActions.length" class="grid-v2-action-children" :disabled="!checked('actions')">
      <label><input type="checkbox" :checked="knownActions.every(a=>a.visible)" :indeterminate="knownActions.some(a=>a.visible) && !knownActions.every(a=>a.visible)" @change="toggleAllActions(($event.target as HTMLInputElement).checked)"/> 操作项</label>
      <div v-for="(action,index) in knownActions" :key="action.id" :draggable="checked('actions')" @dragstart="draggedAction=action.id; $event.dataTransfer?.setData('text/plain',action.id)" @dragover.prevent @drop="dropAction($event,action.id)"><span class="grid-v2-grip">⋮⋮</span> <label><input type="checkbox" :checked="action.visible" @change="toggleAction(action.id,($event.target as HTMLInputElement).checked)"/> {{actionMap.get(action.id)?.label}}</label><button type="button" :aria-label="'上移 '+actionMap.get(action.id)?.label" :disabled="index===0" @click="moveAction(action.id,-1)">↑</button><button type="button" :aria-label="'下移 '+actionMap.get(action.id)?.label" :disabled="index===knownActions.length-1" @click="moveAction(action.id,1)">↓</button></div>
    </fieldset></div><p v-if="!groups.length">没有匹配字段</p></div>
   </section>
   <section class="grid-v2-panel"><h3>已选字段（{{selected.length}}）</h3><small>拖动排序，或使用上下箭头</small><div class="grid-v2-scroll">
    <div v-for="c in selected" :key="c.colId" class="grid-v2-selected" draggable="true" @dragstart="start($event,c.colId)" @dragover.prevent @drop="drop($event,c.colId)"><span class="grid-v2-grip">⋮⋮</span><span class="grid-v2-name" :title="fields.get(c.colId)?.label">{{fields.get(c.colId)?.label}}</span><button type="button" aria-label="上移" @click="move(c.colId,-1)">↑</button><button type="button" aria-label="下移" @click="move(c.colId,1)">↓</button><button type="button" :disabled="requiredIds.includes(c.colId)" aria-label="移除字段" @click="toggle(c.colId,false)">×</button></div>
   </div><div class="grid-v2-pins"><label>左固定 <input v-model.number="left" type="number" min="0" :max="Math.max(0,selected.length-1)"/></label><label>右固定 <input v-model.number="right" type="number" min="0" :max="Math.max(0,selected.length-1)"/></label></div></section>
  </div>
  <footer><button type="button" @click="reset">恢复默认</button><div><button type="button" @click="emit('cancel')">取消</button><button class="grid-v2-primary" type="button" @click="save">保存设置</button></div></footer>
 </section></div></Teleport>
</template>
<style scoped>
.grid-v2-backdrop{position:fixed;inset:0;z-index:10010;background:rgba(15,23,42,.62);display:flex;align-items:center;justify-content:center;padding:12px}
.grid-v2-dialog{color-scheme:light;width:min(1320px,calc(100vw - 24px));height:min(740px,calc(100dvh - 24px));background:#fff;color:#172033;display:flex;flex-direction:column;border:1px solid #cbd5e1;border-radius:10px;box-shadow:0 24px 80px rgba(15,23,42,.35);overflow:hidden;font-size:13px;line-height:1.4}
.grid-v2-dialog header,.grid-v2-dialog footer{display:flex;align-items:center;justify-content:space-between;padding:10px 16px;background:#fff;border-bottom:1px solid #dce2eb;flex-shrink:0}
.grid-v2-dialog header strong{font-size:17px;font-weight:700}.grid-v2-dialog header small{display:inline-block;color:#64748b;margin-left:12px;font-size:12px}
.grid-v2-body{min-height:0;flex:1;display:grid;grid-template-columns:minmax(0,3fr) minmax(264px,1fr);gap:10px;padding:10px 12px;background:#f8fafc}
.grid-v2-panel{background:#fff;color:#172033;border:1px solid #cbd5e1;border-radius:6px;min-height:0;min-width:0;padding:10px;display:flex;flex-direction:column;gap:6px}
.grid-v2-panel h3{font-size:14px;font-weight:700;margin:0}.grid-v2-panel>small{color:#64748b;font-size:11px}
.grid-v2-search{box-sizing:border-box;width:100%;border:1px solid #94a3b8;border-radius:5px;padding:6px 8px;background:#fff;color:#172033;font-size:13px}.grid-v2-search::placeholder{color:#64748b}
.grid-v2-scroll{flex:1;min-height:0;overflow:auto;scrollbar-gutter:stable}
.grid-v2-group{margin-bottom:6px}.grid-v2-group-head{display:flex;justify-content:space-between;align-items:center;background:#eef2f7;color:#243653;padding:3px 8px;border-radius:3px;font-size:13px;gap:6px}.grid-v2-group-head span{display:flex;flex-shrink:0;gap:4px}
.grid-v2-fields{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,156px),1fr));gap:0 4px;padding:3px 0}
.grid-v2-field{display:flex;align-items:center;gap:6px;min-height:28px;min-width:0;padding:3px 6px;color:#172033;cursor:pointer;font-size:13px;border-radius:3px}.grid-v2-field:hover{background:#f1f5f9}.grid-v2-field input{width:14px;height:14px;margin:0;accent-color:#4f46e5;flex-shrink:0}.grid-v2-field-name{min-width:0;overflow-wrap:anywhere}.grid-v2-field small{color:#64748b;font-size:10px;flex-shrink:0}
.grid-v2-action-children{margin:2px 0 6px 24px;padding:0;border:0;display:grid;gap:4px;min-width:0}.grid-v2-action-children input{accent-color:#4f46e5}
.grid-v2-selected{display:flex;gap:4px;align-items:center;min-height:28px;padding:3px 4px;border-bottom:1px solid #e2e8f0;background:#fff;color:#172033;font-size:12px}.grid-v2-selected:hover{background:#f1f5f9}.grid-v2-grip{cursor:grab;color:#64748b;font-weight:700;flex-shrink:0}.grid-v2-name{flex:1;min-width:0;overflow-wrap:anywhere}
.grid-v2-pins{display:flex;gap:8px;color:#172033;font-size:12px;flex-wrap:wrap}.grid-v2-pins label{display:flex;align-items:center;gap:4px;white-space:nowrap}.grid-v2-pins input{width:44px;border:1px solid #94a3b8;border-radius:4px;padding:4px;background:#fff;color:#172033}
.grid-v2-dialog button{border:1px solid #94a3b8;border-radius:4px;padding:4px 8px;background:#fff;color:#243653;font-size:12px;cursor:pointer}.grid-v2-dialog button:hover:not(:disabled){background:#edf2f7}.grid-v2-dialog button:disabled{opacity:.5;cursor:not-allowed}.grid-v2-dialog button:focus-visible,.grid-v2-dialog input:focus-visible{outline:2px solid #4f46e5;outline-offset:2px}
.grid-v2-group-head button{padding:1px 6px;font-size:11px;border-color:#cbd5e1}.grid-v2-selected button{width:22px;height:22px;flex-shrink:0;padding:0;line-height:1;border-color:transparent;color:#475569}.grid-v2-selected button:hover:not(:disabled){border-color:#cbd5e1}
.grid-v2-dialog footer{border-bottom:0;border-top:1px solid #cbd5e1}.grid-v2-dialog footer div{display:flex;gap:8px}.grid-v2-dialog footer button{padding:6px 14px;font-size:13px}.grid-v2-dialog .grid-v2-primary{background:#4f46e5;color:#fff;border-color:#4f46e5;font-weight:600}.grid-v2-dialog .grid-v2-primary:hover{background:#4338ca}
@media(max-width:760px){.grid-v2-backdrop{padding:6px}.grid-v2-dialog{width:100%;height:calc(100dvh - 12px)}.grid-v2-body{grid-template-columns:minmax(0,1fr) minmax(210px,.8fr);gap:6px;padding:6px}.grid-v2-panel{padding:6px}.grid-v2-dialog header,.grid-v2-dialog footer{padding:8px}.grid-v2-dialog header small{display:none}.grid-v2-fields{grid-template-columns:repeat(auto-fill,minmax(min(100%,128px),1fr))}}
@media(max-width:480px){.grid-v2-body{grid-template-columns:minmax(0,1fr);grid-template-rows:minmax(0,3fr) minmax(0,2fr)}.grid-v2-field{min-height:28px}}
</style>
