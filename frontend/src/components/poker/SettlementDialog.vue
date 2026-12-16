<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import type { SettlementDetail } from '../../types'
import { chips } from '../../utils/poker'
import { signedChips } from '../../utils/handRecords'
import PokerCard from './PokerCard.vue'
import RankDisplay from './RankDisplay.vue'

const props = defineProps<{ handId: string; detail: SettlementDetail | null; problem: string; live: boolean;
  liveState: { text: string; urgent: boolean }; latest: string; expired: boolean }>()
const emit = defineEmits<{ close: []; latest: [hand: string] }>()
const dialog = ref<HTMLDialogElement>()
const scroll = ref<HTMLElement>()
const previousFocus = document.activeElement instanceof HTMLElement ? document.activeElement : null
onMounted(() => { dialog.value?.showModal() })
onBeforeUnmount(() => {
  dialog.value?.close()
  if (previousFocus?.isConnected) previousFocus.focus({ preventScroll: true })
  else queueMicrotask(() => document.querySelector<HTMLElement>('.turn-panel')?.focus({ preventScroll: true }))
})
watch(() => props.handId, () => { if (scroll.value) scroll.value.scrollTop = 0 })
const own = computed(() => props.detail?.personal)
const result = computed(() => {
  if (!own.value || !props.detail) return '公开结算'
  const id = own.value.player_id
  const tied = props.detail.pots.some(pot => pot.payouts.length > 1 && pot.payouts.some(payout => payout.player_id === id))
  const outcome = tied ? '本手平分' : own.value.pot_awarded > 0 ? '本手获奖' : '本手未获奖'
  const net = own.value.net_game_profit
  return `${outcome} · ${net > 0 ? '净盈利' : net < 0 ? '净亏损' : '净额持平'} ${signedChips(net)}`
})
</script>

<template>
  <Teleport to="body">
    <dialog ref="dialog" class="settlement-dialog" aria-labelledby="settlement-title" @cancel.prevent="emit('close')">
      <header class="settlement-dialog-header">
        <div>
          <p class="fine muted" :title="handId">手牌 {{ handId.slice(-8) }}</p>
          <h2 id="settlement-title">详细结算</h2>
          <p v-if="detail" class="settlement-outcome">{{ result }}</p>
        </div>
        <button autofocus class="btn btn-outline compact" @click="emit('close')">关闭结算</button>
      </header>
      <div ref="scroll" class="settlement-dialog-body">
        <p v-if="problem" role="alert">{{ problem }}</p>
        <p v-else-if="!detail" class="muted" role="status">{{ live ? '正在读取本手结算。' : '等待重新验证本手结算权限。' }}</p>
        <template v-else>
          <section aria-label="本手公共牌">
            <div class="section-heading"><h3>本手公共牌</h3><span class="fine muted">{{ detail.reason === 'uncontested' ? '其他玩家弃牌' : '摊牌结算' }}</span></div>
            <div v-if="detail.board.length" class="settlement-cards"><PokerCard v-for="code in detail.board" :key="code" :code="code" /></div>
            <p v-else class="fine muted">本手尚未发出公共牌。</p>
          </section>
          <div class="settlement-comparison">
            <section aria-label="获奖牌手">
              <h3>获奖牌手</h3>
              <div v-for="winner in detail.winners" :key="winner.player_id" class="rank-card">
                <div class="section-heading"><strong>{{ winner.name }}</strong><span class="fine">获奖 {{ chips(winner.amount) }}</span></div>
                <template v-if="winner.revealed_cards.length">
                  <div class="settlement-cards" aria-label="赢家公开底牌"><PokerCard v-for="code in winner.revealed_cards" :key="code" :code="code" /></div>
                  <RankDisplay :rank="winner.hand_rank" />
                </template>
                <p v-else class="fine muted">未公开底牌</p>
              </div>
            </section>
            <section v-if="own" aria-label="我的牌型">
              <h3>我的牌型</h3>
              <div class="rank-card">
                <div class="settlement-cards" aria-label="我的底牌"><PokerCard v-for="code in own.hole_cards" :key="code" :code="code" /></div>
                <RankDisplay :rank="own.hand_rank" :basis="own.rank_basis" />
              </div>
            </section>
          </div>
          <section aria-label="底池与个人筹码">
            <div class="section-heading"><h3>总底池 {{ chips(detail.total_pot) }}</h3></div>
            <div v-for="pot in detail.pots" :key="pot.pot_no" class="settlement-payout">
              <strong>{{ pot.pot_no === 0 ? '主池' : '边池 ' + pot.pot_no }} · {{ chips(pot.amount) }}</strong>
              <span v-for="winner in pot.payouts" :key="winner.player_id">{{ winner.name }} {{ chips(winner.amount) }}</span>
            </div>
            <dl v-if="own" class="settlement-accounting">
              <div><dt>本手投入</dt><dd>{{ chips(own.gross_committed) }}</dd></div>
              <div><dt>未跟注退还</dt><dd>{{ chips(own.uncalled_returned) }}</dd></div>
              <div><dt>净投入</dt><dd>{{ chips(own.net_committed) }}</dd></div>
              <div><dt>底池派奖</dt><dd>{{ chips(own.pot_awarded) }}</dd></div>
              <div><dt>净盈亏</dt><dd>{{ signedChips(own.net_game_profit) }}</dd></div>
            </dl>
          </section>
        </template>
      </div>
      <footer class="settlement-dialog-footer">
        <div class="settlement-live" :class="{ urgent: liveState.urgent }" aria-label="当前牌桌状态">{{ liveState.text }}</div>
        <span class="settlement-announcement" aria-live="polite">{{ liveState.urgent ? '轮到你行动' : '' }}</span>
        <button v-if="latest" class="btn btn-quiet compact" @click="emit('latest', latest)">{{ expired ? '查看最近结算' : '查看新结算' }}</button>
        <button class="btn btn-primary compact" @click="emit('close')">返回牌桌</button>
      </footer>
    </dialog>
  </Teleport>
</template>
