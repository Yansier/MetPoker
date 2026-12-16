<script setup lang="ts">
import { computed } from 'vue'
import { handReasons, localTime } from '../../api/management'
import type { HandDetail } from '../../api/management'
import { chips } from '../../utils/poker'
import { signedChips } from '../../utils/handRecords'
import PokerCard from '../poker/PokerCard.vue'

const props = defineProps<{ hand: HandDetail; playerId: string }>()
const own = computed(() => props.hand.participants.find(item => item.player_id === props.playerId))
const winners = computed(() => [...new Set(props.hand.pots.flatMap(pot => pot.awards.map(award => award.player_id)))])
function name(id: string) {
  const seat = props.hand.participants.find(item => item.player_id === id)?.seat_no
  return id === props.playerId ? '本人' : seat === undefined ? id : seat + ' 号位'
}
</script>

<template>
  <div class="form-stack">
    <div><h2>正式手牌 {{ hand.hand_id.slice(-8) }}</h2>
      <p class="muted">{{ localTime(hand.settled_at) }} · {{ handReasons[hand.end_reason] ?? hand.end_reason }}</p>
      <small class="id-text">{{ hand.room_id }} · {{ hand.hand_id }}</small>
    </div>
    <section aria-label="历史公共牌">
      <h3>公共牌</h3>
      <div v-if="hand.board.length" class="settlement-cards"><PokerCard v-for="card in hand.board" :key="card" :code="card" /></div>
      <p v-else class="muted">本手尚未发出公共牌。</p>
    </section>
    <section class="settlement-comparison">
      <div class="form-stack">
        <h3>赢家公开底牌</h3>
        <div v-for="id in winners" :key="id" class="rank-card">
          <strong>{{ name(id) }}</strong>
          <div v-if="hand.public_revealed_cards[id]?.length" class="settlement-cards"><PokerCard v-for="card in hand.public_revealed_cards[id]" :key="card" :code="card" /></div>
          <p v-else class="muted">未公开底牌</p>
        </div>
      </div>
      <div class="form-stack" aria-label="本人历史底牌">
        <h3>本人底牌<span v-if="own?.folded"> · 已弃牌</span></h3>
        <div class="settlement-cards"><PokerCard v-for="card in hand.my_private_hole_cards" :key="card" :code="card" /></div>
      </div>
    </section>
    <section aria-label="历史底池">
      <h3>底池及派奖</h3>
      <div v-for="pot in hand.pots" :key="pot.pot_no" class="settlement-payout">
        <strong>{{ pot.pot_no ? '边池 ' + pot.pot_no : '主池' }} · {{ chips(pot.amount) }}</strong>
        <span v-for="award in pot.awards" :key="award.player_id">{{ name(award.player_id) }} · {{ chips(award.amount) }}</span>
      </div>
    </section>
    <dl v-if="own" class="workspace-metrics">
      <div><dt>本手投入</dt><dd>{{ chips(own.gross_committed) }}</dd></div>
      <div><dt>未跟注退还</dt><dd>{{ chips(own.uncalled_returned) }}</dd></div>
      <div><dt>净投入</dt><dd>{{ chips(own.net_committed) }}</dd></div>
      <div><dt>底池派奖</dt><dd>{{ chips(own.pot_awarded) }}</dd></div>
      <div><dt>净盈亏</dt><dd>{{ signedChips(own.net_game_profit) }}</dd></div>
    </dl>
  </div>
</template>
