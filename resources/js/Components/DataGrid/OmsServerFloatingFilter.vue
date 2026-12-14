<script setup lang="ts">
import { onBeforeUnmount, ref, watch } from 'vue'

type Params = {
  filterValue?: string
  compoundEnabled?: boolean
  onServerFilter?: (value: string) => void
  displayName?: string
  column?: { getColDef?: () => { headerName?: string } }
}
const props = defineProps<{ params: Params }>()
const prefix = '@grid:'
type Compound = { op: 'and' | 'or'; terms: [string, string] }
function decode(value: string): Compound | null {
  if (!props.params.compoundEnabled || !value.startsWith(prefix)) return null
  try {
    const model = JSON.parse(value.slice(prefix.length))
    if (['and','or'].includes(model.op) && Array.isArray(model.terms) && model.terms.length === 2 && model.terms.every((v: unknown) => typeof v === 'string')) return model
  } catch { /* malformed server value is rejected by backend */ }
  return null
}
const initial = props.params.filterValue ?? ''
const compound = ref(decode(initial))
const current = ref(compound.value?.terms[0] ?? initial)
const open = ref(false)
const first = ref('')
const second = ref('')
const operator = ref<'and' | 'or'>('or')
const popupStyle = ref({ left: '0px', top: '0px' })
function showAdvanced(event: MouseEvent) {
  if (timer) clearTimeout(timer)
  const rect = (event.currentTarget as HTMLElement).getBoundingClientRect()
  popupStyle.value = { left: Math.max(8, Math.min(rect.left, window.innerWidth - 278)) + 'px', top: Math.max(8, Math.min(rect.bottom + 5, window.innerHeight - 205)) + 'px' }
  first.value = current.value
  second.value = compound.value?.terms[1] ?? ''
  operator.value = compound.value?.op ?? 'or'
  open.value = true
}
function applyAdvanced() {
  const a = first.value.trim(), b = second.value.trim()
  if (!a || !b || a.length > 120 || b.length > 120) return
  const model: Compound = { op: operator.value, terms: [a, b] }
  compound.value = model
  current.value = a
  open.value = false
  props.params.onServerFilter?.(prefix + JSON.stringify(model))
}
const columnLabel = props.params.column?.getColDef?.()?.headerName ?? props.params.displayName ?? '当前列'
let timer: ReturnType<typeof setTimeout> | undefined
watch(() => props.params.filterValue, value => {
  compound.value = decode(value ?? '')
  current.value = compound.value?.terms[0] ?? value ?? ''
})
function submit() {
  if (timer) clearTimeout(timer)
  if (compound.value) return
  const value = current.value.trim()
  if (value !== (props.params.filterValue ?? '').trim()) props.params.onServerFilter?.(value)
}
function onInput() {
  compound.value = null
  if (timer) clearTimeout(timer)
  timer = setTimeout(submit, 450)
}
function clearFilter() {
  compound.value = null
  current.value = ''
  submit()
}
onBeforeUnmount(() => { if (timer) clearTimeout(timer) })
</script>

<template>
  <div class="oms-server-floating" @click.stop @mousedown.stop @keydown.stop>
    <input
      v-model="current"
      type="text"
      :aria-label="'筛选列 ' + columnLabel"
      :placeholder="'筛选...'"
      autocomplete="off"
      :readonly="!!compound"
      :title="compound ? compound.terms.join(compound.op === 'and' ? ' AND ' : ' OR ') : undefined"
      :maxlength="params.compoundEnabled ? 120 : undefined"
      @input="onInput"
      @keydown.enter.stop.prevent="submit"
    />
    <button v-if="params.compoundEnabled" type="button" class="oms-advanced-trigger" :aria-label="'组合筛选 ' + columnLabel" :title="compound ? '组合筛选已启用' : 'AND / OR 全局组合筛选'" @click.stop="showAdvanced">{{ compound ? compound.op.toUpperCase() : '⋯' }}</button>
    <button v-if="current" type="button" :aria-label="'清空' + columnLabel + '筛选'" @click.stop="clearFilter">×</button>
  </div>
  <Teleport to="body">
    <div v-if="open" class="oms-advanced-overlay" @click.self="open = false" @keydown.esc.stop="open = false">
      <form class="oms-advanced-popup" :style="popupStyle" @submit.prevent="applyAdvanced">
        <strong>{{ columnLabel }} · 全局包含筛选</strong>
        <input v-model="first" aria-label="第一条件" maxlength="120" placeholder="包含" required>
        <div class="oms-advanced-logic"><label><input v-model="operator" type="radio" value="and"> AND</label><label><input v-model="operator" type="radio" value="or"> OR</label></div>
        <input v-model="second" aria-label="第二条件" maxlength="120" placeholder="包含" required>
        <div class="oms-advanced-logic"><button type="button" @click="open = false">取消</button><button type="submit" :disabled="!first.trim() || !second.trim()">应用全局筛选</button></div>
      </form>
    </div>
  </Teleport>
</template>

<style scoped>
.oms-server-floating{height:24px;width:100%;min-width:0;display:flex;align-items:center;border:1px solid #cbd5e1;background:#fff;border-radius:3px}
.oms-server-floating:focus-within{border-color:#2563eb}
.oms-server-floating input{width:100%;height:22px;min-width:0;padding:0 5px;border:0;outline:0;background:transparent;font-size:11px;color:#253146}
.oms-server-floating button{font-size:13px;line-height:20px;flex:none;padding:0 5px;background:transparent;border:0;color:#64748b;cursor:pointer}
.oms-advanced-trigger{font-size:10px!important;color:#2563eb!important}
.oms-advanced-overlay{position:fixed;inset:0;z-index:10000}
.oms-advanced-popup{position:fixed;width:265px;display:grid;gap:8px;padding:12px;background:white;color:#253146;border:1px solid #cbd5e1;border-radius:6px;box-shadow:0 6px 24px #0002;font-size:12px}
.oms-advanced-popup>input{width:100%;border:1px solid #cbd5e1;border-radius:3px;padding:5px}
.oms-advanced-logic{display:flex;justify-content:space-between;align-items:center;gap:10px}
.oms-advanced-logic button{padding:4px 8px;border:1px solid #cbd5e1;border-radius:3px}
</style>
