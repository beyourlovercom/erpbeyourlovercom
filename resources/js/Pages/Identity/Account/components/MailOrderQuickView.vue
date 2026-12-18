<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue'
type Detail = { number?: string; date?: string; status?: string; carrier?: string; tracking?: string;
    items: { sku?: string; summary?: string; quantity: number }[]; more?: boolean }
const props = defineProps<{ path: string; number: string }>()
const emit = defineEmits<{ close: [] }>()
const dialog = ref<HTMLDialogElement>()
const detail = ref<Detail>()
const failed = ref('')
const abort = new AbortController()
const opener = document.activeElement
onMounted(async () => {
    dialog.value?.showModal()
    try {
        if (!new RegExp('^/orders/[1-9][0-9]*$').test(props.path)) throw new Error()
        const res = await fetch(props.path + '?preview=1', {
            headers: { Accept: 'application/json' }, redirect:'error', cache:'no-store', signal:abort.signal,
        })
        if (!res.ok) throw new Error()
        const data = await res.json()
        if (!Array.isArray(data.items)) throw new Error()
        detail.value = data
    } catch {
        if (!abort.signal.aborted) failed.value = '无法加载订单快看，可能没有权限或订单已不可用。'
    }
})
onBeforeUnmount(() => { abort.abort(); dialog.value?.close(); if (opener instanceof HTMLElement) opener.focus() })
</script>

<template>
    <dialog ref="dialog" class="mail-order-drawer" aria-label="订单快看" @cancel.prevent.stop="emit('close')">
        <header><h2>订单快看 · {{ number }}</h2><button type="button" autofocus @click="emit('close')">关闭</button></header>
        <p v-if="failed" role="alert">{{ failed }}</p>
        <p v-else-if="!detail" role="status">正在读取订单…</p>
        <template v-else>
            <dl>
                <dt>订单日期</dt><dd>{{ detail.date || '—' }}</dd>
                <dt>订单状态</dt><dd>{{ detail.status || '—' }}</dd>
                <dt>承运商</dt><dd>{{ detail.carrier || '—' }}</dd>
                <dt>物流单号</dt><dd>{{ detail.tracking || '—' }}</dd>
            </dl>
            <h3>订单商品</h3>
            <p v-if="!detail.items.length">暂无商品明细。</p>
            <ul v-else><li v-for="(item, i) in detail.items" :key="i"><strong>{{ item.sku || '—' }}</strong> {{ item.summary }} × {{ item.quantity }}</li></ul>
            <p v-if="detail.more">仅显示前 50 行；其余请查看完整订单。</p>
        </template>
        <a v-if="detail" :href="path" target="_blank" rel="noopener">在新标签打开完整订单 ↗</a>
    </dialog>
</template>

<style scoped>
.mail-order-drawer{position:fixed;inset:0 0 0 auto;margin:0;width:min(520px,100%);max-width:100%;height:100dvh;max-height:100%;border:0;border-left:1px solid #dfe8e2;padding:16px;background:#fff;color:#182723;box-shadow:-10px 0 36px #123d2c30}
.mail-order-drawer::backdrop{background:#142b2640}
header{display:flex;align-items:center;justify-content:space-between;gap:12px;border-bottom:1px solid #e1e9e4;padding-bottom:12px}
h2{font-size:17px;margin:0;overflow-wrap:anywhere}button{padding:5px 12px;border:1px solid #d4e1da;border-radius:7px}
dl{display:grid;grid-template-columns:auto minmax(0,1fr);gap:8px 16px;margin:16px 0}dd{margin:0;overflow-wrap:anywhere}
li{padding:6px 0;overflow-wrap:anywhere}a{color:#116354}
</style>
