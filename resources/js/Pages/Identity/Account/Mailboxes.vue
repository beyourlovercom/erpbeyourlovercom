<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import axios from 'axios'
import { computed, onBeforeUnmount, onDeactivated, onMounted, ref } from 'vue'
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue'

type Grant = { actor: string; read: boolean; send: boolean; manage: boolean }
type Mailbox = { id: string; address: string; kind: string; enabled: boolean; read: boolean; send: boolean; manage: boolean; default: boolean; sync_days: number; auth_state?: string | null; auth_imap?: boolean; auth_smtp?: boolean; grants?: Grant[] }
type Employee = { id: number; name: string }
const props = defineProps<{ canAdmin: boolean }>()
const rows = ref<Mailbox[]>([])
const shared = ref<Mailbox[]>([])
const employees = ref<Employee[]>([])
const online = ref(false)
const accessState = ref<'loading' | 'online' | 'unauthorized' | 'unavailable'>('loading')
const serviceLabel = computed(() => ({ loading: '正在检查', online: '配置服务在线', unauthorized: '当前账户未获授权', unavailable: '服务不可用' }[accessState.value]))
const admin = ref(false)
const busy = ref(false)
const feedback = ref('')
const error = ref(false)
const tab = ref<'mine' | 'shared'>('mine')
const modal = ref<'create' | 'edit' | 'grant' | null>(null)
const selected = ref<Mailbox | null>(null)
const address = ref('')
const credential = ref('')
const kind = ref('personal')
const days = ref(30)
const confirmAll = ref(false)
const employee = ref<number | null>(null)
const permission = ref({ read: false, send: false, manage: false })
const base = '/account/mailboxes'
const defaultRows = computed(() => rows.value.filter(m => m.send && m.enabled))
const scopeLabel = (days: number) => days === 0 ? '全部（需确认）' : days === 365 ? '最近一年' : '最近' + days + '天'
const kindLabel = (type: string) => (({ personal: '个人工作邮箱', shared: '部门共享邮箱', public: '公司公共邮箱' } as Record<string,string>)[type] ?? type)
const connectionLabel = (m: Mailbox) => m.enabled ? '已启用（连接未验证）' : (({queued:'停用 · 认证排队中',running:'停用 · 正在认证',passed:'停用 · 认证通过',failed:'停用 · 认证失败',interrupted:'停用 · 需重新认证'} as Record<string,string>)[m.auth_state ?? ''] ?? '停用 · 待测试')
const rights = (m: Grant | Mailbox) => [m.read && '读取', m.send && '发送', m.manage && '管理'].filter(Boolean).join(' / ') || '无权限'
const employeeName = (actor: string) => employees.value.find(e => 'erp-' + e.id === actor)?.name ?? actor
const reset = () => { credential.value = ''; modal.value = null; selected.value = null; confirmAll.value = false }
async function refresh() {
    busy.value = true
    try {
        const { data } = await axios.get(base + '/data', { headers: { Accept: 'application/json' } })
        online.value = data.online === true
        accessState.value = online.value ? 'online' : data.access_state === 'unauthorized' ? 'unauthorized' : 'unavailable'
        admin.value = props.canAdmin && data.admin === true
        rows.value = data.mailboxes ?? []; shared.value = admin.value ? data.shared ?? [] : []; employees.value = admin.value ? data.employees ?? [] : []
        if (!admin.value) tab.value = 'mine'
    } catch (e: unknown) { online.value = false; accessState.value = axios.isAxiosError(e) && e.response?.status === 403 ? 'unauthorized' : 'unavailable'; rows.value = []; shared.value = []; employees.value = []; admin.value = false; tab.value = 'mine' }
    finally { busy.value = false }
}
onMounted(refresh)
onBeforeUnmount(reset)
onDeactivated(reset)
function openCreate(type = 'personal') {
    reset(); address.value = ''; kind.value = type; days.value = 30; feedback.value = ''; modal.value = 'create'
}
function openEdit(m: Mailbox) {
    reset(); selected.value = m; address.value = m.address; kind.value = m.kind; days.value = m.sync_days; feedback.value = ''; modal.value = 'edit'
}
function openGrant(m: Mailbox, grant?: Grant) {
    reset(); selected.value = m; employee.value = grant ? Number(grant.actor.replace(/^erp-/, '')) : null
    permission.value = grant ? { read: grant.read, send: grant.send, manage: grant.manage } : { read: false, send: false, manage: false }
    feedback.value = ''; modal.value = 'grant'
}
async function mutate(path: string, data: Record<string, unknown>, close = false) {
    if (busy.value || !online.value) return
    busy.value = true; feedback.value = ''; error.value = false
    try {
        const response = await axios.post(base + path, data, { headers: { Accept: 'application/json' } })
        if (response.data.ok !== true) throw new Error('not confirmed')
        feedback.value = response.data.message
        if (close) reset()
    } catch (e: unknown) {
        error.value = true
        feedback.value = axios.isAxiosError(e) && typeof e.response?.data?.message === 'string' ? e.response.data.message : '操作未确认，请核对权限及服务状态。'
    } finally { credential.value = ''; busy.value = false }
    await refresh()
}
function save() {
    if (!credential.value || (days.value === 0 && !confirmAll.value)) return
    if (modal.value === 'create') void mutate('/provision', { address: address.value, password: credential.value, kind: kind.value, sync_days: days.value, confirm_all: confirmAll.value }, true)
    else if (selected.value) void mutate('/' + selected.value.id + '/settings', { password: credential.value, sync_days: days.value, confirm_all: confirmAll.value }, true)
}
function saveGrant() {
    if (selected.value && employee.value !== null) void mutate('/' + selected.value.id + '/grants', { employee_id: employee.value, ...permission.value }, true)
}
</script>

<template>
  <Head title="邮箱配置 · BYL ERP" />
  <AuthenticatedLayout title="邮箱配置" :breadcrumbs="['BYL ERP', '账户设置', '我的邮箱']">
    <section class="mvp-page mailbox-page">
      <div class="mvp-page-heading"><div><p class="mvp-kicker">企业沟通 · 腾讯企业邮箱</p><h2>邮箱配置</h2></div>
        <div class="mail-actions"><button class="mvp-button" disabled title="邮件工作台将在 M4 开放">进入邮件中心（M4）</button><button class="mvp-button mvp-button-primary" :disabled="!online || busy" @click="openCreate()">＋ 配置邮箱</button></div>
      </div>
      <p v-if="accessState === 'loading'" class="mail-notice" role="status">正在检查邮箱配置权限与服务状态…</p>
      <p v-else-if="accessState === 'unauthorized'" class="mail-warning" role="status">当前 ERP 账户未获邮箱配置授权。请使用获授权的员工账号，或联系管理员；这不代表 Mail Center 离线。</p>
      <p v-else-if="!online" class="mail-warning" role="status">Mail Center 尚未启用或暂时离线。不会影响 ERP 订单、物流与库存；当前不能提交邮箱配置。</p>
      <p v-else class="mail-notice">隔离配置试点：保存不会导入历史邮件或发送真实邮件，所有新邮箱默认停用。</p>
      <p v-if="feedback" :class="error ? 'mail-warning' : 'mail-notice'" role="status">{{ feedback }}</p>
      <div class="mail-tabs"><button class="mvp-button" :class="tab === 'mine' ? 'mvp-button-primary' : ''" @click="tab = 'mine'">我的邮箱</button>
        <button v-if="admin" class="mvp-button" :class="tab === 'shared' ? 'mvp-button-primary' : ''" @click="tab = 'shared'">共享邮箱管理（管理员）</button></div>
      <section v-if="tab === 'mine'" class="mail-panel">
        <header><div><h3>已授权邮箱（{{ rows.length }}）</h3><span class="mvp-muted">个人工作邮箱与已授权共享邮箱统一显示</span></div><span>{{ serviceLabel }}</span></header>
        <div class="mail-scroll"><table><thead><tr><th>邮箱</th><th>类型 / 权限</th><th>连接状态</th><th>同步范围</th><th>默认发件邮箱</th><th>操作</th></tr></thead><tbody>
          <tr v-for="m in rows" :key="m.id"><td>{{ m.address }}</td><td>{{ kindLabel(m.kind) }}<small>{{ rights(m) }}</small></td><td>{{ connectionLabel(m) }}<small v-if="m.auth_state === 'passed' || m.auth_state === 'failed'">IMAP {{ m.auth_imap ? '通过' : '未通过' }} / SMTP {{ m.auth_smtp ? '通过' : '未通过' }}</small></td><td>{{ scopeLabel(m.sync_days) }}</td>
            <td><span v-if="m.default">默认</span><button v-else class="mvp-button" :disabled="!m.send || !m.enabled || busy" @click="mutate('/'+m.id+'/default',{})">设为默认</button></td>
            <td><div class="mail-actions" v-if="m.kind === 'personal' && m.manage"><button class="mvp-button" :disabled="busy || m.enabled" @click="openEdit(m)">配置</button><button class="mvp-button" :disabled="busy || m.auth_state === 'queued' || m.auth_state === 'running'" @click="mutate('/'+m.id+'/test',{})">连接测试</button></div><span v-else class="mvp-muted">由管理员配置</span></td></tr>
          <tr v-if="!rows.length"><td colspan="6" class="mvp-muted">{{ online ? '暂无获授权邮箱，请配置个人邮箱。' : accessState === 'unauthorized' ? '当前账户无邮箱配置权限。' : accessState === 'loading' ? '正在检查权限…' : '服务未连接，无法读取邮箱。' }}</td></tr>
        </tbody></table></div><footer>个人邮箱仅本人及明确授权人员可访问；授权密码不会回显。</footer>
      </section>
      <section v-if="tab === 'shared' && admin" class="mail-panel">
        <header><div><h3>共享邮箱管理</h3><span class="mvp-muted">管理权限不自动授予邮件读取权限。</span></div><button class="mvp-button mvp-button-primary" :disabled="busy" @click="openCreate('shared')">＋ 新增共享邮箱</button></header>
        <div class="mail-scroll"><table><thead><tr><th>邮箱</th><th>类型</th><th>连接状态</th><th>员工授权</th><th>操作</th></tr></thead><tbody>
          <tr v-for="m in shared" :key="m.id"><td>{{ m.address }}</td><td>{{ kindLabel(m.kind) }}</td><td>{{ m.enabled ? '启用（未验证）' : '停用 · 待测试' }}</td><td><button v-for="g in m.grants" :key="g.actor" class="mvp-button" @click="openGrant(m,g)">{{ employeeName(g.actor) }} · {{ rights(g) }}</button><span v-if="!m.grants?.length">尚未授权</span></td>
            <td><div class="mail-actions"><button class="mvp-button" @click="openGrant(m)">管理授权</button><button class="mvp-button" :disabled="m.enabled" @click="openEdit(m)">配置</button><button class="mvp-button" @click="mutate('/'+m.id+'/test',{})">连接测试</button></div></td></tr>
          <tr v-if="!shared.length"><td colspan="5" class="mvp-muted">暂无共享邮箱。</td></tr></tbody></table></div><footer>读取、发送、管理分别授权；取消全部勾选可撤销授权。</footer>
      </section>
      <section class="mail-panel"><header><h3>默认发件设置</h3></header><div class="mail-body mvp-form-grid"><label>默认邮箱<select :disabled="busy || !defaultRows.length" :value="defaultRows.find(m=>m.default)?.id ?? ''" @change="mutate('/'+($event.target as HTMLSelectElement).value+'/default',{})"><option disabled value="">请选择已启用邮箱</option><option v-for="m in defaultRows" :key="m.id" :value="m.id">{{ m.address }}</option></select></label><label>邮件签名（后续 M8）<input readonly value="由邮件中心模板与签名模块管理"></label></div></section>
      <section class="mail-panel"><header><h3>服务状态</h3><button class="mvp-button" :disabled="busy" @click="refresh">刷新状态</button></header><div class="mail-body">{{ online ? '独立配置服务在线；真实收发未开放。' : accessState === 'unauthorized' ? '当前账户未获授权；服务运行状态未判定。' : accessState === 'loading' ? '正在检查…' : '独立服务尚未启用或不可用。' }}</div></section>
      <div v-if="modal" class="mail-overlay" @click.self="!busy && reset()"><section class="mail-dialog mail-panel" role="dialog" aria-modal="true" aria-labelledby="mail-title"><header><h3 id="mail-title">{{ modal === 'grant' ? '共享邮箱授权' : '配置邮箱' }}</h3><button class="mvp-button" :disabled="busy" @click="reset">关闭</button></header>
        <form v-if="modal !== 'grant'" class="mail-body mvp-form" @submit.prevent="save">
          <p v-if="error && feedback" class="mail-warning" role="alert">{{ feedback }}</p>
          <div class="mvp-form-grid"><label>邮箱地址<input v-model="address" type="email" required :readonly="modal==='edit'" autocomplete="off"></label>
          <label>客户端授权密码<input v-model="credential" type="password" required autocomplete="new-password" maxlength="1024"></label>
          <label>IMAP（TLS）<input readonly value="imap.exmail.qq.com:993"></label><label>SMTP（TLS）<input readonly value="smtp.exmail.qq.com:465"></label>
          <label>首次同步范围<select v-model.number="days"><option :value="30">最近30天（建议）</option><option :value="90">最近90天</option><option :value="365">最近一年</option><option :value="0">全部（需确认）</option></select></label>
          <label>邮箱类型<select v-model="kind" :disabled="modal==='edit' || !admin"><option value="personal">个人工作邮箱</option><option v-if="admin" value="shared">部门共享邮箱</option><option v-if="admin" value="public">公司公共邮箱</option></select></label></div>
          <label v-if="days===0"><input v-model="confirmAll" type="checkbox"> 确认选择全部历史邮件范围（暂不导入）</label><p class="mail-warning">保存配置不会自动导入历史邮件或发送邮件。授权密码不回显。</p>
          <div class="mail-actions"><button type="button" class="mvp-button" :disabled="busy" @click="reset">取消</button><button class="mvp-button mvp-button-primary" :disabled="busy || !credential || (days===0 && !confirmAll)">保存配置</button></div>
        </form>
        <form v-else class="mail-body mvp-form" @submit.prevent="saveGrant"><p v-if="error && feedback" class="mail-warning" role="alert">{{ feedback }}</p><p>{{ selected?.address }}</p><label>选择 ERP 员工<select v-model.number="employee" required><option :value="null" disabled>选择员工</option><option v-if="employee !== null && !employees.some(e=>e.id===employee)" :value="employee">已离职或不可用员工（{{ employee }}）</option><option v-for="e in employees" :key="e.id" :value="e.id">{{ e.name }}</option></select></label>
          <div class="mail-actions"><label><input v-model="permission.read" type="checkbox"> 读取邮件</label><label><input v-model="permission.send" type="checkbox"> 发送邮件</label><label><input v-model="permission.manage" type="checkbox"> 管理配置</label></div>
          <div class="mail-actions"><button type="button" class="mvp-button" :disabled="busy" @click="reset">取消</button><button class="mvp-button mvp-button-primary" :disabled="busy || employee===null">保存授权</button></div></form>
      </section></div>
    </section>
  </AuthenticatedLayout>
</template>

<style scoped>
.mailbox-page{display:grid;gap:12px}.mail-actions,.mail-tabs{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.mail-panel{background:var(--byl-surface,#fff);border:1px solid var(--byl-border-subtle,#dce4e7);border-radius:8px;overflow:hidden}
.mail-panel header{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:12px 14px;border-bottom:1px solid var(--byl-border-subtle,#dce4e7)}
.mail-panel h3{margin:0;font-size:14px}.mail-panel footer{padding:10px 14px;font-size:12px;color:var(--byl-text-secondary,#667881);border-top:1px solid var(--byl-border-subtle,#dce4e7)}
.mail-body{padding:14px}.mail-scroll{overflow:auto}.mail-scroll table{border-collapse:collapse;min-width:660px;width:100%;text-align:left}.mail-scroll th,.mail-scroll td{padding:10px 12px;border-bottom:1px solid var(--byl-border-subtle,#dce4e7)}.mail-scroll th{font-size:12px;color:var(--byl-text-secondary,#667881)}.mail-scroll small{display:block;color:var(--byl-text-secondary,#667881)}
.mail-warning,.mail-notice{margin:0;padding:9px 12px;border-radius:6px;border:1px solid var(--byl-border-subtle,#dce4e7);font-size:13px}.mail-warning{color:#805719;background:#fff7e5}.mail-notice{color:var(--byl-accent-hover,#174b50);background:#e8f2f1}
.mail-overlay{position:fixed;inset:0;display:grid;place-items:center;z-index:100;background:#20313b66;padding:16px}.mail-dialog{width:min(650px,100%);max-height:90vh;overflow:auto}.mail-dialog .mvp-form{display:grid;gap:12px}
@media(max-width:700px){.mailbox-page .mvp-page-heading{flex-wrap:wrap}.mail-body.mvp-form-grid{grid-template-columns:1fr}}
</style>
