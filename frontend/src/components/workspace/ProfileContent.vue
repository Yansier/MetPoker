<script setup lang="ts">
import { ref, watch } from 'vue'
import { write } from '../../api/client'
import { handReasons, localTime, resourceId } from '../../api/management'
import type { HandDetail, HandRow, LedgerItem, Profile, Session } from '../../api/management'
import { useIdentity } from '../../stores/identity'
import { announceSessionChange } from '../../stores/sessionEvents'
import { useAction, usePage, useResource } from '../../utils/workspace'
import { chips } from '../../utils/poker'
import { signedChips } from '../../utils/handRecords'
import { isValidNewPassword, newPasswordMessage } from '../../utils/password'
import ActionConfirm from './ActionConfirm.vue'
import ActionNotice from './ActionNotice.vue'
import LedgerList from './LedgerList.vue'
import PageNav from './PageNav.vue'
import PlayerStatistics from './PlayerStatistics.vue'
import ReadStatus from './ReadStatus.vue'
import HistoryDetail from './HistoryDetail.vue'

const props = defineProps<{ section: string; handId: string; playerId: string }>()
const emit = defineEmits<{ passwordChanged: [] }>()
const identity = useIdentity()
const profile = useResource<Profile>(() => ['overview', 'account'].includes(props.section) ? '/players/me' : undefined)
const hands = usePage<HandRow>(() => props.section === 'hands' && !props.handId ? '/hands' : undefined, true)
const hand = useResource<HandDetail>(() => props.handId ? '/hands/' + resourceId(props.handId) : undefined)
const ledger = usePage<LedgerItem>(() => props.section === 'ledger' ? '/wallet/me/transactions' : undefined)
const sessions = usePage<Session>(() => props.section === 'account' ? '/auth/sessions' : undefined)
const action = useAction()
const nickname = ref('')
const currentPassword = ref('')
const newPassword = ref('')
const editingPassword = ref(false)
const revoke = ref<Session>()
watch(profile.value, value => { if (value) nickname.value = value.display_name })
async function rename() {
  editingPassword.value = false
  const result = await action.run<Profile>(write('PATCH', '/players/me', { display_name: nickname.value.trim() }), '昵称已保存。')
  if (!result) return
  if (identity.current.kind === 'player' && identity.current.id === props.playerId) identity.current.name = result.display_name
  await profile.refresh()
}
async function changePassword() {
  editingPassword.value = true
  if (!isValidNewPassword(newPassword.value)) {
    action.failed.value = true
    action.notice.value = newPasswordMessage
    return
  }
  const spec = write('POST', '/auth/change-password', { current_password: currentPassword.value, new_password: newPassword.value })
  currentPassword.value = ''
  newPassword.value = ''
  if (await action.run(spec, '密码已修改。')) emit('passwordChanged')
}
async function revokeSession() {
  const session = revoke.value
  revoke.value = undefined
  if (!session) return
  editingPassword.value = false
  if (await action.run(write('DELETE', '/auth/sessions/' + resourceId(session.id)), '会话已撤销。')) {
    if (session.current) {
      identity.expire()
      announceSessionChange()
    } else await sessions.refresh()
  }
}
</script>

<template>
  <div class="workspace-sections">
    <template v-if="section === 'overview'">
      <section class="panel form-stack">
        <h2>永久资产</h2>
        <ReadStatus :loading="profile.loading.value" :problem="profile.problem.value" @retry="profile.refresh" />
        <dl v-if="profile.value.value" class="workspace-metrics">
          <div><dt>钱包余额</dt><dd>{{ chips(profile.value.value.wallet.balance) }}</dd></div>
          <div><dt>正式托管筹码</dt><dd>{{ chips(profile.value.value.wallet.escrow_balance) }}</dd></div>
          <div><dt>总资产</dt><dd>{{ chips(profile.value.value.wallet.total_assets) }}</dd></div>
        </dl>
      </section>
      <section v-if="profile.value.value" class="panel form-stack">
        <h2>正式战绩</h2>
        <p class="muted">战绩以普通房已结算手牌计入，练习筹码单独使用。</p>
        <PlayerStatistics :statistics="profile.value.value.statistics" />
      </section>
    </template>
    <section v-else-if="section === 'hands'" class="panel form-stack">
      <template v-if="handId">
        <RouterLink to="/profile/hands">← 返回正式对局历史</RouterLink>
        <ReadStatus :loading="hand.loading.value" :problem="hand.problem.value" @retry="hand.refresh" />
        <HistoryDetail v-if="hand.value.value" :hand="hand.value.value" :player-id="playerId" />
      </template>
      <template v-else>
        <h2>正式对局历史</h2>
        <ReadStatus :loading="hands.loading.value" :problem="hands.problem.value" :empty="!hands.rows.value.length" empty-text="暂无已结算的正式对局。" @retry="hands.refresh" />
        <div v-if="hands.rows.value.length" class="record-table" tabindex="0" role="region" aria-label="正式历史列表">
          <table>
            <thead><tr><th>结算时间</th><th>房间和手牌</th><th>净投入</th><th>派奖</th><th>净盈亏</th><th>结算</th></tr></thead>
            <tbody><tr v-for="row in hands.rows.value" :key="row.hand_id">
              <td>{{ localTime(row.settled_at) }}</td>
              <td><RouterLink :to="'/profile/hands/' + resourceId(row.hand_id)">查看手牌 {{ row.hand_id.slice(-8) }}</RouterLink><small>{{ row.room_id }}</small></td>
              <td>{{ chips(row.net_committed) }}</td><td>{{ chips(row.pot_awarded) }}</td><td>{{ signedChips(row.net_game_profit) }}</td>
              <td>{{ handReasons[row.end_reason] ?? row.end_reason }}</td>
            </tr></tbody>
          </table>
        </div>
        <PageNav :position="hands.position.value" :next="hands.next.value" :loading="hands.loading.value" @back="hands.back" @forward="hands.forward" />
      </template>
    </section>
    <section v-else-if="section === 'ledger'" class="panel form-stack">
      <h2>永久筹码流水</h2>
      <ReadStatus :loading="ledger.loading.value" :problem="ledger.problem.value" :empty="!ledger.rows.value.length" @retry="ledger.refresh" />
      <LedgerList :items="ledger.rows.value" />
      <PageNav :position="ledger.position.value" :next="ledger.next.value" :loading="ledger.loading.value" @back="ledger.back" @forward="ledger.forward" />
    </section>
    <template v-else>
      <section class="panel form-stack">
        <h2>账号资料</h2>
        <ReadStatus :loading="profile.loading.value" :problem="profile.problem.value" @retry="profile.refresh" />
        <form v-if="profile.value.value" class="form-stack workspace-form" @submit.prevent="rename">
          <label>用户名<input :value="profile.value.value.username" readonly autocomplete="username"></label>
          <label>昵称<input v-model.trim="nickname" required maxlength="32" autocomplete="nickname"></label>
          <button class="btn btn-primary" :disabled="action.busy.value">保存昵称</button>
        </form>
        <ActionNotice v-if="!editingPassword" :text="action.notice.value" :failed="action.failed.value" />
      </section>
      <section class="panel form-stack">
        <h2>修改密码</h2>
        <form class="form-stack workspace-form" @submit.prevent="changePassword">
          <label>当前密码<input v-model="currentPassword" type="password" autocomplete="current-password" required></label>
          <label>新密码<input v-model="newPassword" type="password" autocomplete="new-password"></label>
          <button class="btn btn-primary" :disabled="action.busy.value">保存新密码</button>
        </form>
        <ActionNotice v-if="editingPassword" :text="action.notice.value" :failed="action.failed.value" />
      </section>
      <section class="panel form-stack">
        <h2>我的会话</h2>
        <ReadStatus :loading="sessions.loading.value" :problem="sessions.problem.value" :empty="!sessions.rows.value.length" @retry="sessions.refresh" />
        <div v-for="session in sessions.rows.value" :key="session.id" class="workspace-row">
          <div><strong>{{ session.current ? '当前会话' : '其他会话' }}</strong><small>登录 {{ localTime(session.issued_at) }} · 到期 {{ localTime(session.expires_at) }}</small><small>{{ session.id }}</small></div>
          <button class="btn btn-outline compact" :disabled="action.busy.value" @click="revoke = session">撤销会话</button>
        </div>
        <PageNav :position="sessions.position.value" :next="sessions.next.value" :loading="sessions.loading.value" @back="sessions.back" @forward="sessions.forward" />
      </section>
      <ActionConfirm v-if="revoke" title="撤销该会话" @cancel="revoke = undefined" @accept="revokeSession">
        <p>{{ revoke.current ? '撤销当前会话后将返回登录。' : '该设备需要重新登录。' }}</p>
      </ActionConfirm>
    </template>
  </div>
</template>
