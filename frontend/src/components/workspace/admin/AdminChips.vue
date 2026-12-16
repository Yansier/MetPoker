<script setup lang="ts">
import { computed, inject, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { ApiError, write } from '../../../api/client'
import { ledgerTypes, resourceId } from '../../../api/management'
import type { LedgerItem, Statistics, Wallet } from '../../../api/management'
import { chipNumber, chips } from '../../../utils/poker'
import { useAction, usePage, useResource, walletPending } from '../../../utils/workspace'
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
const initial = typeof route.query.player === 'string' ? route.query.player : ''
const playerInput = ref(initial)
const walletId = ref(initial)
const lookup = useResource<Target>(() => !stats.value && walletId.value ? '/admin/players/' + resourceId(walletId.value) + '/wallet' : undefined)
const form = ref({ player: initial, type: '', from: '', to: '' })
const query = ref(initial ? '?' + new URLSearchParams({ player_id: initial }) : '')
const rangeError = ref('')
const ledger = usePage<LedgerItem>(() => stats.value ? undefined : '/admin/ledger-transactions' + query.value)
const statistics = usePage<AdminStats>(() => stats.value ? '/admin/player-stats' + query.value : undefined)
const action = useAction()
const pending = inject(walletPending)!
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
  if (!operation || pending.value) return
  pending.value = write('POST', '/admin/wallet-adjustments', {
    player_id: operation.target.player_id, amount: operation.delta, reason: operation.reason,
  })
  void submit()
}
async function submit() {
  const request = pending.value
  if (!request || action.busy.value) return
  result.value = undefined
  const receipt = await action.run<{ balance: number; transaction_id: string }>(request, '钱包调整已入账。', error => {
    if (pending.value !== request) return
    if (error instanceof ApiError && (error.unknownResult || ['REAUTHENTICATION_REQUIRED', 'CSRF_INVALID', 'RATE_LIMITED'].includes(error.code))) {
      action.notice.value += ' 保留原请求编号 ' + request.id
    } else pending.value = null
  })
  if (!receipt || pending.value !== request) return
  pending.value = null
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
        <label>目标 Player ID<input v-model.trim="playerInput" required maxlength="128" :disabled="!!pending"></label>
        <button class="btn btn-outline" :disabled="!!pending || lookup.loading.value">查找钱包</button>
      </form>
      <ReadStatus :loading="lookup.loading.value" :problem="lookup.problem.value" @retry="lookup.refresh" />
      <template v-if="lookup.value.value">
        <p class="id-text"><strong>{{ lookup.value.value.display_name }}</strong> · {{ lookup.value.value.kind === 'human' ? '真人' : '机器人' }} · {{ lookup.value.value.player_id }}</p>
        <p>当前钱包余额 <strong>{{ chips(lookup.value.value.wallet.balance) }}</strong> · 正式托管 {{ chips(lookup.value.value.wallet.escrow_balance) }}</p>
        <form class="workspace-inline" @submit.prevent="prepare">
          <label>调整方向<select v-model="direction" :disabled="!!pending"><option value="credit">增加</option><option value="debit">扣除</option></select></label>
          <label>调整金额<input v-model.trim="amount" inputmode="numeric" required maxlength="13" :disabled="!!pending"></label>
          <label>调整原因<input v-model.trim="reason" required maxlength="250" :disabled="!!pending"></label>
          <button class="btn btn-primary" :disabled="!!pending">检查调整</button>
        </form>
        <p v-if="invalid" class="notice error" role="alert">{{ invalid }}</p>
      </template>
      <ActionNotice :text="action.notice.value" :failed="action.failed.value" />
      <div v-if="pending" class="notice" role="status">
        <p class="id-text">原请求 {{ pending.id }} · {{ pending.body?.player_id }} · {{ pending.body?.amount }} · {{ pending.body?.reason }}</p>
        <button class="btn btn-outline compact" :disabled="action.busy.value" @click="submit">使用原请求确认结果</button>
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
