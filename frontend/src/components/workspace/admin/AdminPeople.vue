<script setup lang="ts">
import { computed, ref } from 'vue'
import { write } from '../../../api/client'
import type { RequestSpec } from '../../../api/client'
import { localTime, resourceId } from '../../../api/management'
import type { Account, Invitation, Issued } from '../../../api/management'
import { useIdentity } from '../../../stores/identity'
import { chips } from '../../../utils/poker'
import { useAction, usePage } from '../../../utils/workspace'
import ActionConfirm from '../ActionConfirm.vue'
import ActionNotice from '../ActionNotice.vue'
import PageNav from '../PageNav.vue'
import ReadStatus from '../ReadStatus.vue'

const props = defineProps<{ section: string }>()
const identity = useIdentity()
const invites = computed(() => props.section === 'invitations')
const accounts = usePage<Account>(() => invites.value ? undefined : '/admin/accounts', true)
const invitations = usePage<Invitation>(() => invites.value ? '/admin/invitations' : undefined, true)
const page = computed(() => invites.value ? invitations : accounts)
const action = useAction(true)
const form = ref({ username: '', display_name: '', role: 'player' })
const showCreate = ref(false)
const confirmation = ref<{ type: 'status' | 'reset'; account: Account } | { type: 'revoke'; invitation: Invitation }
  | { type: 'create'; input: typeof form.value }>()
const secret = ref<{ value: string; label: string; expires?: string }>()
const copyProblem = ref('')
const outcome = ref('')
const disabled = computed(() => action.busy.value || !!action.uncertain.value || !!secret.value)

function isSelf(account: Account) {
  const current = identity.current
  return current.kind === 'player' && current.role === 'admin' && current.account === account.account_id
}

function invitationStatus(row: Invitation) {
  if (row.used_at) return '已使用'
  if (row.revoked_at) return '已撤销'
  return Date.parse(row.expires_at) <= Date.now() ? '已过期' : '未使用'
}

async function submit(spec: RequestSpec) {
  secret.value = undefined
  copyProblem.value = ''
  outcome.value = ''
  const result = await action.run<Issued>(spec, '操作已完成。')
  if (!result) return
  if (result.invitation_code || result.reset_credential) {
    secret.value = { value: result.invitation_code ?? result.reset_credential!,
      label: result.invitation_code ? '新邀请码' : '一次性密码重置凭证', expires: result.expires_at }
  } else if (result.operation_status === 'completed') {
    outcome.value = '原请求已完成，凭证原文无法再次读取。请核对列表后主动撤销或重新签发。'
  }
  if (spec.method === 'POST' && spec.path === '/admin/accounts') {
    showCreate.value = false
    form.value = { username: '', display_name: '', role: 'player' }
  }
  await page.value.refresh()
}

async function confirm(reason: string) {
  const target = confirmation.value
  confirmation.value = undefined
  if (!target) return
  if (target.type === 'create') {
    await submit(write('POST', '/admin/accounts', target.input))
  } else if (target.type === 'revoke') {
    await submit(write('DELETE', '/admin/invitations/' + resourceId(target.invitation.id)))
  } else {
    const path = '/admin/accounts/' + resourceId(target.account.account_id)
    if (target.type === 'reset') {
      if (!isSelf(target.account)) await submit(write('POST', path + '/password-reset', { reason }))
    }
    else await submit(write('PATCH', path + '/status', { status: target.account.status === 'active' ? 'disabled' : 'active', reason }))
  }
}

async function copySecret() {
  const selected = secret.value
  if (!selected) return
  try {
    await navigator.clipboard.writeText(selected.value)
    if (secret.value === selected) { secret.value = undefined; outcome.value = '已复制凭证。' }
  } catch {
    if (secret.value === selected) copyProblem.value = '无法访问剪贴板，可选择凭证文字手动复制。'
  }
}
</script>

<template>
  <div class="workspace-sections">
    <section class="panel form-stack">
      <div class="control-row">
        <button v-if="invites" class="btn btn-primary" :disabled="disabled" @click="submit(write('POST', '/admin/invitations'))">生成邀请码</button>
        <button v-else class="btn btn-primary" :disabled="disabled" :aria-expanded="showCreate" @click="showCreate = !showCreate">创建账号</button>
        <button class="btn btn-outline" :disabled="page.loading.value" @click="page.refresh()">刷新</button>
      </div>
      <form v-if="showCreate && !invites" class="workspace-inline" @submit.prevent="confirmation = { type: 'create', input: { ...form } }">
        <label>新账号用户名<input v-model.trim="form.username" required pattern="[a-zA-Z0-9_]{3,32}" autocomplete="off"></label>
        <label>新账号昵称<input v-model.trim="form.display_name" required maxlength="32"></label>
        <label>账号角色<select v-model="form.role"><option value="player">注册玩家</option><option value="admin">管理员</option></select></label>
        <button class="btn btn-primary" :disabled="disabled">创建并签发重置凭证</button>
      </form>
      <ActionNotice :text="action.notice.value" :failed="action.failed.value" />
      <p v-if="outcome" class="notice" role="status">{{ outcome }}</p>
      <button v-if="action.uncertain.value" class="btn btn-outline" :disabled="action.busy.value" @click="submit(action.uncertain.value)">核对原请求</button>
      <div v-if="secret" class="secret-issue form-stack" role="status">
        <strong>{{ secret.label }} · 到期 {{ localTime(secret.expires) }}</strong>
        <code>{{ secret.value }}</code>
        <p v-if="copyProblem" class="muted">{{ copyProblem }}</p>
        <div class="control-row">
          <button class="btn btn-primary compact" @click="copySecret">复制并关闭</button>
          <button class="btn btn-outline compact" @click="secret = undefined">关闭凭证</button>
        </div>
      </div>
    </section>
    <section class="panel form-stack">
      <ReadStatus :loading="page.loading.value" :problem="page.problem.value" :empty="!page.rows.value.length" @retry="page.refresh" />
      <div v-if="invites && invitations.rows.value.length" class="record-table" tabindex="0" role="region" aria-label="邀请码列表">
        <table>
          <thead><tr><th>邀请码标识</th><th>状态</th><th>签发时间</th><th>到期时间</th><th>操作</th></tr></thead>
          <tbody><tr v-for="row in invitations.rows.value" :key="row.id">
            <td>{{ row.id }}<small>签发者 {{ row.created_by }}</small></td>
            <td>{{ invitationStatus(row) }}</td><td>{{ localTime(row.created_at) }}</td><td>{{ localTime(row.expires_at) }}</td>
            <td><button v-if="invitationStatus(row) === '未使用'" class="btn btn-outline compact"
              :disabled="disabled" @click="confirmation = { type: 'revoke', invitation: row }">撤销邀请</button></td>
          </tr></tbody>
        </table>
      </div>
      <div v-else-if="!invites && accounts.rows.value.length" class="record-table" tabindex="0" role="region" aria-label="玩家账户列表">
        <table>
          <thead><tr><th>账号与玩家</th><th>角色</th><th>状态</th><th>钱包余额</th><th>操作</th></tr></thead>
          <tbody><tr v-for="row in accounts.rows.value" :key="row.account_id">
            <td><strong>{{ row.display_name }}</strong> · {{ row.username }}
              <span v-if="isSelf(row)" class="pill">当前账号</span><small>{{ row.player_id }}</small></td>
            <td>{{ row.role === 'admin' ? '管理员' : '注册玩家' }}</td>
            <td>{{ row.status === 'active' ? '启用' : '禁用' }}<small v-if="row.must_change_password">待设置密码</small></td>
            <td>{{ chips(row.wallet_balance) }}</td>
            <td><div class="control-row">
              <button class="btn btn-outline compact" :disabled="disabled" @click="confirmation = { type: 'status', account: row }">{{ row.status === 'active' ? '禁用账号' : '启用账号' }}</button>
              <RouterLink v-if="isSelf(row)" class="btn btn-outline compact" to="/profile/account">修改本人密码</RouterLink>
              <button v-else class="btn btn-outline compact" :disabled="disabled || row.status === 'disabled'" @click="confirmation = { type: 'reset', account: row }">重置密码</button>
              <RouterLink class="btn btn-quiet compact" :to="{ path: '/admin/chips', query: { player: row.player_id } }">查看筹码</RouterLink>
            </div></td>
          </tr></tbody>
        </table>
      </div>
      <PageNav :position="page.position.value" :next="page.next.value" :loading="page.loading.value" @back="page.back" @forward="page.forward" />
    </section>
    <ActionConfirm v-if="confirmation" :title="confirmation.type === 'create' ? '确认创建账号' : confirmation.type === 'revoke' ? '撤销邀请码'
      : confirmation.type === 'reset' ? '签发重置凭证' : '更改账号状态'"
      :require-reason="confirmation.type === 'status' || confirmation.type === 'reset'" @cancel="confirmation = undefined" @accept="confirm">
      <p v-if="confirmation.type === 'revoke'" class="id-text">{{ confirmation.invitation.id }}</p>
      <p v-else-if="confirmation.type === 'create'">{{ confirmation.input.display_name }} · {{ confirmation.input.username }} ·
        {{ confirmation.input.role === 'admin' ? '管理员' : '注册玩家' }}。将签发一次性初始化凭证。</p>
      <p v-else>{{ confirmation.account.display_name }} · {{ confirmation.account.username }}。
        {{ confirmation.type === 'reset' || confirmation.account.status === 'active' ? '操作会撤销该账号的现有会话。' : '确认重新启用此账号。' }}</p>
    </ActionConfirm>
  </div>
</template>
