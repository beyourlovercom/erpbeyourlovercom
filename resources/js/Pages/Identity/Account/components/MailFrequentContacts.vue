<script setup lang="ts">
import axios from 'axios'
import { computed, ref } from 'vue'

type Contact = { name: string; email: string }
const props = defineProps<{ modelValue: string; disabled?: boolean }>()
const emit = defineEmits<{ 'update:modelValue': [value: string] }>()
const contacts = ref<Contact[]>([])
const revision = ref('')
const opened = ref(false), busy = ref(false), message = ref(''), search = ref('')
const editor = ref(false), editing = ref<string | null>(null)
const name = ref(''), email = ref('')
const visible = computed(() => {
    const q = search.value.trim().toLowerCase()
    return contacts.value.filter(c => !q || (c.name + ' ' + c.email).toLowerCase().includes(q))
})
const tokens = () => props.modelValue.split(/[,;，；\s]+/).map(t => t.trim()).filter(Boolean)
const selected = (address: string) => tokens().some(t => t.toLowerCase() === address.toLowerCase())

function accept(data: { contacts: Contact[]; revision: string }) {
    if (!Array.isArray(data.contacts) || typeof data.revision !== 'string') throw new Error('invalid contact response')
    contacts.value = data.contacts
    revision.value = data.revision
}
async function load() {
    if (busy.value) return
    busy.value = true
    message.value = ''
    revision.value = ''
    contacts.value = []
    try { accept((await axios.get('/mail/contacts')).data) }
    catch { message.value = '常用联系人暂时无法读取，仍可手动输入收件人。' }
    finally { busy.value = false }
}
async function toggle() {
    if (props.disabled) return
    opened.value = !opened.value
    if (opened.value) { editor.value = false; search.value = ''; await load() }
}
function choose(contact: Contact) {
    if (props.disabled || busy.value || !revision.value || selected(contact.email)) return
    if (tokens().length >= 20) { message.value = '每封邮件最多20个收件人。'; return }
    const previous = props.modelValue.trim().replace(/[,;，；\s]+$/, '')
    emit('update:modelValue', previous ? previous + ', ' + contact.email : contact.email)
    message.value = ''
}
function edit(contact?: Contact) {
    editor.value = true
    editing.value = contact?.email ?? null
    name.value = contact?.name ?? ''
    email.value = contact?.email ?? ''
    message.value = ''
}
function cancel() {
    editor.value = false
    editing.value = null
    message.value = ''
}
async function persist(next: Contact[]) {
    if (busy.value || !revision.value || props.disabled) return
    busy.value = true
    message.value = ''
    try {
        accept((await axios.put('/mail/contacts', { contacts: next, revision: revision.value })).data)
        cancel()
        message.value = '已保存'
    } catch (error) {
        if (axios.isAxiosError(error) && error.response?.status === 409) {
            busy.value = false
            await load()
            editor.value = false
            message.value = '其他窗口已修改（可能是同事），已刷新，请重新选择或编辑。'
        } else {
            message.value = '保存失败，请检查邮箱格式或稍后重试。'
        }
    } finally { busy.value = false }
}
async function save() {
    const address = email.value.trim()
    const label = name.value.trim()
    if (!address || address.length > 254 || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(address)) { message.value = '请输入有效的邮箱地址。'; return }
    if (label.length > 80) { message.value = '联系人名称最多80个字符。'; return }
    if (contacts.value.some(c => c.email.toLowerCase() === address.toLowerCase() && c.email !== editing.value)) {
        message.value = '此邮箱已存在，请编辑原联系人。'; return
    }
    if (!editing.value && contacts.value.length >= 200) { message.value = '最多保存200个共享联系人。'; return }
    const next = editing.value
        ? contacts.value.map(c => c.email === editing.value ? { name: label, email: address } : c)
        : [...contacts.value, { name: label, email: address }]
    await persist(next)
}
async function remove(contact: Contact) {
    if (props.disabled || busy.value || !revision.value) return
    await persist(contacts.value.filter(c => c.email !== contact.email))
}
</script>

<template>
    <div class="frequent-contacts" @keydown.enter.stop>
        <button class="contact-button" type="button" :aria-expanded="opened" :disabled="disabled" @click="toggle">
            {{ opened ? '收起常用联系人' : '常用联系人' }}
        </button>
        <div v-if="opened" class="contact-panel" aria-label="常用联系人">
            <div class="contact-toolbar">
                <input v-model="search" type="search" placeholder="搜索姓名或邮箱" aria-label="搜索常用联系人" @keydown.enter.prevent />
                <button class="contact-button" type="button" :disabled="busy || !revision || disabled || contacts.length >= 200" @click="edit()">＋ 新增</button>
            </div>
            <div v-if="editor" class="contact-edit">
                <label>姓名<input v-model="name" maxlength="80" placeholder="例如：工厂商务" @keydown.enter.prevent /></label>
                <label>邮箱<input v-model="email" inputmode="email" maxlength="254" placeholder="name@example.com" @keydown.enter.prevent /></label>
                <div class="contact-toolbar">
                    <button type="button" class="contact-button" :disabled="busy" @click="cancel">取消</button>
                    <button type="button" class="contact-button contact-primary" :disabled="busy || disabled" @click="save">保存联系人</button>
                </div>
            </div>
            <p v-if="busy" class="contact-message">处理中…</p>
            <p v-if="!busy && revision && !contacts.length && !editor" class="contact-message">暂无联系人，点击「新增」即可添加。</p>
            <p v-if="!busy && contacts.length && !visible.length" class="contact-message">没有匹配的联系人。</p>
            <ul v-if="visible.length" class="contact-list">
                <li v-for="contact in visible" :key="contact.email">
                    <button type="button" class="contact-select" :title="contact.email" :disabled="busy || disabled || !revision || selected(contact.email)" @click="choose(contact)">
                        <strong>{{ contact.name || contact.email }}</strong><small v-if="contact.name">{{ contact.email }}</small>
                    </button>
                    <button type="button" class="contact-button" :disabled="busy || disabled" @click="edit(contact)">编辑</button>
                    <button type="button" class="contact-button contact-delete" :disabled="busy || disabled" @click="remove(contact)">删除</button>
                </li>
            </ul>
            <p v-if="message" role="status" class="contact-message">{{ message }}</p>
            <p class="contact-message">Mail Center 共用通讯录，所有有邮箱权限的同事均可编辑。点击联系人填入收件人，不会自动发送。</p>
        </div>
    </div>
</template>

<style scoped>
.frequent-contacts{display:grid;gap:6px;justify-items:start}
.contact-panel{display:grid;gap:8px;padding:10px;border:1px solid #dce7e1;border-radius:8px;background:#f8fbf9;width:100%;box-sizing:border-box}
.contact-toolbar,.contact-list li{display:flex;gap:7px;align-items:center}
.contact-toolbar input,.contact-select{min-width:0;flex:1}
.contact-list{list-style:none;margin:0;padding:0;display:grid;gap:4px;max-height:190px;overflow:auto}
.contact-select{display:grid;text-align:left;background:white;border:1px solid #e1e9e4;border-radius:6px;padding:6px 8px;color:#164438;cursor:pointer;overflow-wrap:anywhere}
.contact-select small,.contact-message{font-size:12px;color:#65766d;margin:0}
.contact-button{border:1px solid #dce7e1;background:white;color:#164438;border-radius:6px;padding:5px 8px;white-space:nowrap;cursor:pointer;font-size:12px}
.contact-primary{background:#12675c;color:white}.contact-delete{color:#9d3d37}
.contact-button:disabled,.contact-select:disabled{opacity:.55;cursor:not-allowed}
.contact-edit{display:grid;gap:6px}
.contact-edit label{display:grid;gap:4px;font-size:12px}
.contact-edit input,.contact-toolbar input{width:100%;border:1px solid #dce7e1;border-radius:6px;padding:6px 8px;background:white}
</style>
