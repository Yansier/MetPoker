<script setup lang="ts">
import { computed, inject, onScopeDispose, ref, shallowRef, watch } from 'vue'
import { useRoute } from 'vue-router'
import { api, ApiError, errorLabel, requestId } from '../../../api/client'
import { ledgerTypes, resourceId } from '../../../api/management'
import type { LedgerItem, Statistics, Wallet } from '../../../api/management'
import { useIdentity } from '../../../stores/identity'
import { chipNumber, chips } from '../../../utils/poker'
import { clearPendingWallet, readPendingWallet, reservePendingWallet } from '../../../utils/walletAdjustment'
import type { PendingWalletAdjustment } from '../../../utils/walletAdjustment'
import { useAction, usePage, useResource, workspaceFailure } from '../../../utils/workspace'
import ActionConfirm from '../ActionConfirm.vue'
import ActionNotice from '../ActionNotice.vue'
import LedgerList from '../LedgerList.vue'
import PageNav from '../PageNav.vue'
import PlayerStatistics from '../PlayerStatistics.vue'
import ReadStatus from '../ReadStatus.vue'

type Target = { player_id: string; display_name: string; kind: 'human' | 'bot'; wallet: Wallet }
type AdminStats = Statistics & Pick<Target, 'display_name' | 'kind'>
const props = defineProps<{ section: string }>()
const route = useRoute()
const stats = computed(() => props.section === 'stats')
const identity = useIdentity()
const administrator = computed(() => identity.current.kind === 'player' && identity.current.role === 'admin' ? identity.current.account : '')
// The parent only mounts this workspace after checking the server session and recent authentication.
const account = administrator.value
const saved = shallowRef<PendingWalletAdjustment | null>(null)
const storageProblem = ref('')
if (!stats.value && account) {
  try { saved.value = readPendingWallet(account) }
  catch { storageProblem.value = '无法读取当前账号的钱包待确认记录，请恢复本标签页的会话存储后再试。' }
}
const pending = computed(() => administrator.value === account ? saved.value : null)
const initial = pending.value?.player_id ?? (typeof route.query.player === 'string' ? route.query.player : '')
const playerInput = ref(initial)
const walletId = ref(initial)
const lookup = useResource<Target>(() => !stats.value && walletId.value ? '/admin/players/' + resourceId(walletId.value) + '/wallet' : undefined)
const form = ref({ player: initial, type: '', from: '', to: '' })
const query = ref(initial ? '?' + new URLSearchParams({ player_id: initial }) : '')
const rangeError = ref('')
const ledger = usePage<LedgerItem>(() => stats.value ? undefined : '/admin/ledger-transactions' + query.value)
const statistics = usePage<AdminStats>(() => stats.value ? '/admin/player-stats' + query.value : undefined)
const action = useAction()
const reportFailure = inject(workspaceFailure, () => {})
const refreshingCsrf = ref(false)
let mounted = true
onScopeDispose(() => { mounted = false })
const busy = computed(() => refreshingCsrf.value || action.busy.value)
const blocked = computed(() => !!storageProblem.value || !!pending.value || busy.value)
const result = ref<{ balance: number; transaction_id: string }>()
const amount = ref('')
const direction = ref('credit')
const reason = ref('')
const invalid = ref('')
const review = ref<{ target: Target; delta: number; reason: string }>()

watch(walletId, () => { amount.value = ''; reason.value = ''; invalid.value = ''; result.value = undefined })
function filter() {
  rangeError.value = ''
  const params = new URLSearchParams()
  if (form.value.player.trim()) params.set('player_id', form.value.player.trim())
  if (!stats.value) {
    if (form.value.type) params.set('type', form.value.type)
    const from = form.value.from ? new Date(form.value.from) : null
    const to = form.value.to ? new Date(form.value.to) : null
    if ((from && !Number.isFinite(+from)) || (to && !Number.isFinite(+to)) || (from && to && from > to)) {
      rangeError.value = '请输入有效的时间范围。'
      return
    }
    if (from) params.set('from', from.toISOString().slice(0, 19) + 'Z')
    if (to) params.set('to', to.toISOString().slice(0, 19) + 'Z')
  }
  const next = params.size ? '?' + params : ''
  if (query.value === next) void (stats.value ? statistics : ledger).refresh()
  else query.value = next
}
function lookupWallet() {
  const id = playerInput.value.trim()
  if (id === walletId.value) void lookup.refresh()
  else walletId.value = id
}
function prepare() {
  if (blocked.value) return
  const target = lookup.value.value
  const parsed = chipNumber(amount.value)
  const comment = reason.value.trim()
  invalid.value = ''
  if (!target || target.player_id !== playerInput.value.trim() || parsed === null || parsed === 0 || !comment
    || new TextEncoder().encode(comment).length > 800) {
    invalid.value = '请确认目标，并输入大于零的整数金额与调整原因。'
    return
  }
  if (direction.value === 'debit' && parsed > target.wallet.balance) {
    invalid.value = '扣除金额超过当前可用钱包余额。'
    return
  }
  review.value = { target, delta: direction.value === 'credit' ? parsed : -parsed, reason: comment }
}
function confirm() {
  const operation = review.value
  review.value = undefined
  if (!operation || blocked.value || !account || administrator.value !== account) return
  const request = { id: requestId(), player_id: operation.target.player_id, amount: operation.delta, reason: operation.reason }
  try {
    saved.value = reservePendingWallet(account, request)
  } catch {
    storageProblem.value = '无法在本标签页保存原请求编号，本次调整尚未发送。'
    return
  }
  if (saved.value.id === request.id) void submit()
}
function resolve(request: PendingWalletAdjustment) {
  if (pending.value !== request) return
  try {
    clearPendingWallet(account, request.id)
    saved.value = null
  } catch {
    storageProblem.value = '无法清除本标签页的待确认记录，可用原编号再次核对。'
  }
}
async function submit(retry = false) {
  const request = pending.value
  if (!request || busy.value) return
  if (retry) {
    refreshingCsrf.value = true
    try { await api('/auth/csrf') }
    catch (error) {
      if (mounted && pending.value === request) {
        action.failed.value = true
        action.notice.value = errorLabel(error) + ' 保留原请求编号 ' + request.id
        reportFailure(error)
      }
      return
    } finally { refreshingCsrf.value = false }
    if (!mounted || pending.value !== request) return
  }
  result.value = undefined
  const { id, player_id, amount: delta, reason: comment } = request
  const receipt = await action.run<{ balance: number; transaction_id: string }>({
    method: 'POST', path: '/admin/wallet-adjustments', id, expectedAccountId: account,
    body: { player_id, amount: delta, reason: comment },
  }, '钱包调整已入账。', error => {
    if (pending.value !== request) return
    // These terminal domain rejections leave the wallet unchanged. Authorization and transport failures leave the receipt unresolved.
    if (error instanceof ApiError && ['INSUFFICIENT_WALLET_BALANCE', 'RESOURCE_NOT_FOUND', 'VALIDATION_ERROR'].includes(error.code)) {
      resolve(request)
    } else action.notice.value += ' 保留原请求编号 ' + request.id
  })
  if (!receipt || pending.value !== request) return
  if (typeof receipt.transaction_id !== 'string' || !receipt.transaction_id
    || typeof receipt.balance !== 'number' || chipNumber(receipt.balance) === null) {
    action.failed.value = true
    action.notice.value = '服务端回执无法确认。保留原请求编号 ' + id
    return
  }
  resolve(request)
  result.value = receipt
  amount.value = ''
  reason.value = ''
  await Promise.all([lookup.refresh(), ledger.refresh()])
}
</script>

<template>
  <div class="workspace-sections">
    <section v-if="!stats" class="panel form-stack">
      <h3>永久钱包调整</h3>
      <form class="workspace-inline" @submit.prevent="lookupWallet">
        <label>目标 Player ID<input v-model.trim="playerInput" required maxlength="128" :disabled="blocked"></label>
        <button class="btn btn-outline" :disabled="blocked || lookup.loading.value">查找钱包</button>
      </form>
      <ReadStatus :loading="lookup.loading.value" :problem="lookup.problem.value" @retry="lookup.refresh" />
      <template v-if="lookup.value.value">
        <p class="id-text"><strong>{{ lookup.value.value.display_name }}</strong> · {{ lookup.value.value.kind === 'human' ? '真人' : '机器人' }} · {{ lookup.value.value.player_id }}</p>
        <p>当前钱包余额 <strong>{{ chips(lookup.value.value.wallet.balance) }}</strong> · 正式托管 {{ chips(lookup.value.value.wallet.escrow_balance) }}</p>
        <form class="workspace-inline" @submit.prevent="prepare">
          <label>调整方向<select v-model="direction" :disabled="blocked"><option value="credit">增加</option><option value="debit">扣除</option></select></label>
          <label>调整金额<input v-model.trim="amount" inputmode="numeric" required maxlength="13" :disabled="blocked"></label>
          <label>调整原因<input v-model.trim="reason" required maxlength="250" :disabled="blocked"></label>
          <button class="btn btn-primary" :disabled="blocked">检查调整</button>
        </form>
        <p v-if="invalid" class="notice error" role="alert">{{ invalid }}</p>
      </template>
      <p v-if="storageProblem" class="notice error" role="alert">{{ storageProblem }}</p>
      <ActionNotice :text="action.notice.value" :failed="action.failed.value" />
      <div v-if="pending" class="notice" role="status">
        <p class="id-text">原请求 {{ pending.id }} · {{ pending.player_id }} · {{ pending.amount }} · {{ pending.reason }}</p>
        <p class="fine">核对沿用原请求编号。服务端已入账时返回原回执，尚未入账时按原参数执行。</p>
        <button class="btn btn-outline compact" :disabled="busy" @click="submit(true)">使用原请求确认结果</button>
      </div>
      <p v-if="result" class="id-text">回执钱包余额 {{ chips(result.balance) }} · 事务 {{ result.transaction_id }}</p>
    </section>
    <section class="panel form-stack">
      <h3>{{ stats ? '正式玩家统计' : '永久筹码流水' }}</h3>
      <form class="workspace-inline" @submit.prevent="filter">
        <label>筛选 Player ID<input v-model.trim="form.player" maxlength="128"></label>
        <template v-if="!stats">
          <label>流水类型<select v-model="form.type"><option value="">全部</option><option v-for="(label, key) in ledgerTypes" :key="key" :value="key">{{ label }}</option></select></label>
          <label>起始时间（本地）<input v-model="form.from" type="datetime-local" step="1"></label>
          <label>结束时间（本地）<input v-model="form.to" type="datetime-local" step="1"></label>
        </template>
        <button class="btn btn-outline">应用筛选</button>
      </form>
      <p v-if="rangeError" class="notice error" role="alert">{{ rangeError }}</p>
      <template v-if="stats">
        <ReadStatus :loading="statistics.loading.value" :problem="statistics.problem.value" :empty="!statistics.rows.value.length" @retry="statistics.refresh" />
        <details v-for="row in statistics.rows.value" :key="row.player_id" class="workspace-details">
          <summary>{{ row.display_name }} · {{ row.kind === 'human' ? '真人' : '机器人' }} · {{ row.hands_played }} 手</summary>
          <p class="id-text muted">{{ row.player_id }}</p>
          <PlayerStatistics :statistics="row" />
        </details>
        <PageNav :position="statistics.position.value" :next="statistics.next.value" :loading="statistics.loading.value" @back="statistics.back" @forward="statistics.forward" />
      </template>
      <template v-else>
        <ReadStatus :loading="ledger.loading.value" :problem="ledger.problem.value" :empty="!ledger.rows.value.length" @retry="ledger.refresh" />
        <LedgerList :items="ledger.rows.value" />
        <PageNav :position="ledger.position.value" :next="ledger.next.value" :loading="ledger.loading.value" @back="ledger.back" @forward="ledger.forward" />
      </template>
    </section>
    <ActionConfirm v-if="review" title="确认永久钱包调整" @cancel="review = undefined" @accept="confirm">
      <p class="id-text">{{ review.target.display_name }} · {{ review.target.kind === 'human' ? '真人' : '机器人' }} · {{ review.target.player_id }}</p>
      <p>当前钱包 {{ chips(review.target.wallet.balance) }}。{{ review.delta > 0 ? '增加' : '扣除' }} {{ chips(Math.abs(review.delta)) }} 筹码。</p>
      <p>调整原因 {{ review.reason }}</p>
    </ActionConfirm>
  </div>
</template>
