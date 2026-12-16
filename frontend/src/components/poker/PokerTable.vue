<script setup lang="ts">
import { computed } from 'vue'
import PokerCard from './PokerCard.vue'
import type { Room, TableAction } from '../../types'
import { chips, difficultyLabels, phaseLabels, seatLayout } from '../../utils/poker'
import { seatActions, tableActionLabel } from '../../utils/handRecords'

const props = defineProps<{ room: Room; player: string; animate: boolean; ready: boolean; observing: boolean;
  live: boolean; settling: boolean; remaining: number; recentAction?: TableAction & { seq: number } }>()
const emit = defineEmits<{ seat: [number, boolean] }>()
const activeHand = computed(() => props.room.hand?.end_reason ? null : props.room.hand)
const labels = computed(() => seatActions(props.room.hand_events, props.room.hand?.phase ?? '', props.observing === true))
const turn = computed(() => {
  if (!activeHand.value?.acting_player_id || !props.live) return 'waiting'
  if (activeHand.value.paused) return 'paused'
  if (props.observing) return 'observing'
  return 'acting'
})
const turnLabel = { waiting: '等待行动', paused: '已暂停', observing: '观察后行动', acting: '行动中' }
const badgeText = computed(() => props.recentAction ? tableActionLabel(props.recentAction) : '')
const badgeKey = computed(() => `${props.room.hand?.hand_id}:${props.recentAction?.seq}`)
const localBadge = computed(() => props.room.seats.some(seat => seat.player_id === props.recentAction?.player_id))
const layout = computed(() => seatLayout(props.room.config.max_seats,
  props.room.seats.find(seat => seat.player_id === props.player)?.seat_no))
const seats = computed(() => layout.value.map(position => {
  const seat = props.room.seats.find(item => item.seat_no === position.seat)
  const hand = activeHand.value
  const live = hand?.players.find(item => item.player_id === seat?.player_id)
  const self = seat?.player_id === props.player
  const cards = self ? hand?.hole_cards ?? hand?.public_revealed_cards[props.player]
    : seat && hand?.public_revealed_cards[seat.player_id]
  return { ...position, occupant: seat, live, self, cards }
}))
function nameOf(id: string) {
  const seat = props.room.seats.find(candidate => candidate.player_id === id)
  return props.room.hand_names[id] ?? seat?.display_name ?? (id === props.player ? '你' : '已离座玩家')
}
</script>

<template>
  <section class="table-shell" aria-label="牌桌" :class="{ 'with-motion': animate }" :data-hand-id="room.hand?.hand_id" :data-turn-id="room.hand?.turn_id" :data-version="room.state_version">
    <div class="poker-table" :class="{ 'dense-table': room.config.max_seats >= 7 }">
      <div class="table-rail" aria-hidden="true"></div>
      <div class="felt-center">
        <div class="table-round">{{ !live && !room.hand?.end_reason ? '等待同步' : room.hand?.paused ? '牌桌已暂停'
          : room.hand?.end_reason ? (settling ? '本手结算' : '等待下一手')
          : room.hand ? phaseLabels[room.hand.phase.toLowerCase()] ?? room.hand.phase : '等待开局' }}</div>
        <div v-if="recentAction" :key="badgeKey" class="table-action-pop table-action-center" :class="['pop-' + recentAction.action, { 'no-local': !localBadge }]"
          :title="nameOf(recentAction.player_id) + ' ' + badgeText">
          <span class="table-action-name">{{ nameOf(recentAction.player_id) }}</span><span class="table-action-amount">{{ badgeText }}</span>
        </div>
        <div class="community-cards" aria-label="公共牌">
          <PokerCard v-for="index in 5" :key="(room.hand?.hand_id ?? '-') + ':' + index + ':' + (room.hand?.board[index - 1] ?? '-')" :code="room.hand?.board[index - 1]" slot />
        </div>
        <div class="table-pot" :key="room.hand?.pot ?? 0"><i class="chip-icon" aria-hidden="true"></i><span>底池</span><strong>{{ chips(room.hand?.pot ?? 0) }}</strong></div>
        <div class="table-blinds">{{ chips(room.config.small_blind) }} / {{ chips(room.config.big_blind) }} <span>盲注</span></div>
      </div>
      <div v-for="entry in seats" :key="entry.seat" class="seat-position"
        :style="{ '--seat-x': entry.x + '%', '--seat-y': entry.y + '%' }" :data-seat-number="entry.seat">
        <template v-if="entry.occupant">
          <div class="seat-holding" :class="{ folded: entry.live?.folded }" v-if="entry.live && (!entry.live.folded || entry.cards?.length)">
            <PokerCard v-for="index in 2" :key="(room.hand?.hand_id ?? '-') + ':' + (entry.cards?.[index - 1] ?? index)" :code="entry.cards?.[index - 1]" />
          </div>
          <div class="seat-card" :class="{ 'acting-seat': entry.occupant.player_id === activeHand?.acting_player_id && turn === 'acting',
            'next-seat': entry.occupant.player_id === activeHand?.acting_player_id && (turn === 'observing' || turn === 'paused'),
            'own-seat': entry.self, 'folded-seat': entry.live?.folded }"
            :data-player="entry.occupant.player_id">
            <span class="seat-avatar" aria-hidden="true">{{ entry.occupant.display_name.slice(0, 1) }}</span>
            <span class="seat-label"><strong :title="entry.occupant.display_name">{{ entry.occupant.display_name }}</strong>
              <span v-if="entry.occupant.kind === 'bot'">BOT · {{ difficultyLabels[entry.occupant.difficulty ?? ''] ?? '普通' }}</span>
              <span v-else-if="entry.self">你 · {{ entry.seat }} 号位</span><span v-else>{{ entry.seat }} 号位</span>
            </span>
            <span class="seat-stack">{{ entry.live || entry.occupant.stack !== null ? chips(entry.live?.stack ?? entry.occupant.stack ?? 0) : '—' }}</span>
            <span class="seat-status">
              <span v-if="entry.occupant.player_id === activeHand?.acting_player_id && turn !== 'waiting'" class="seat-turn">{{ turnLabel[turn] }}</span>
              <span v-else-if="entry.live?.folded">已弃牌</span>
              <span v-else-if="entry.live?.all_in">已全押</span>
              <span v-else-if="entry.occupant.status === 'pending_leave'">待离桌</span>
              <span v-else-if="entry.live && !labels[entry.occupant.player_id]">等待行动</span>
              <span v-else-if="!entry.live">{{ entry.occupant.ready ? '已准备' : '未准备' }}</span>
              <span v-if="entry.live && labels[entry.occupant.player_id]" class="seat-action" :title="labels[entry.occupant.player_id]">{{ labels[entry.occupant.player_id] }}</span>
            </span>
            <progress v-if="entry.occupant.player_id === activeHand?.acting_player_id && turn === 'acting' && activeHand.duration_ms > 0"
              class="seat-timer" :value="remaining" :max="activeHand.duration_ms" aria-label="当前玩家剩余行动时间" />
          </div>
          <div v-if="recentAction?.player_id === entry.occupant.player_id" :key="badgeKey" class="table-action-pop table-action-local"
            :class="['pop-' + recentAction.action, { 'pop-from-right': entry.x > 51, 'pop-at-side': Math.abs(entry.y - 50) < 15 }]"
            :title="badgeText">{{ badgeText }}</div>
          <div class="seat-markers">
            <span v-if="entry.live && activeHand?.button_seat === entry.seat" class="dealer" title="庄家">D</span>
            <span v-if="activeHand?.small_blind_player_id === entry.occupant.player_id" class="blind" title="小盲">SB</span>
            <span v-if="activeHand?.big_blind_player_id === entry.occupant.player_id" class="blind" title="大盲">BB</span>
            <span v-if="entry.live?.round_committed" class="committed" :key="entry.live.round_committed"><i class="chip-icon" aria-hidden="true"></i>{{ chips(entry.live.round_committed) }}</span>
          </div>
        </template>
        <button v-else class="seat-empty" :disabled="!ready || room.viewer_role === 'seated'"
          :aria-label="'入座 ' + entry.seat + ' 号位'" @click="emit('seat', entry.seat, false)">
          <span aria-hidden="true">＋</span> {{ entry.seat }} 号位
        </button>
      </div>
    </div>
  </section>
  <section v-if="room.hand?.end_reason" class="settlement panel" aria-label="本手结算" :class="{ 'with-motion': animate }" :key="room.hand.hand_id">
    <div class="section-heading"><h2>本手结算</h2><span class="muted">{{ room.config.auto_next_hand && !room.config.pause_next_hand ? '等待下一手' : '等待玩家准备' }}</span></div>
    <p class="fine muted">{{ room.hand.end_reason === 'uncontested' ? '其他玩家弃牌' : '牌局已结束' }}</p>
    <div v-for="(pot, index) in room.hand.pot_awards" :key="index" class="award-row">
      <strong>{{ index === 0 ? '主池' : '边池 ' + index }} · {{ chips(pot.amount) }}</strong>
      <span v-if="Object.keys(pot.awards).length > 1" class="pill">平分</span>
      <span v-for="(amount, id) in pot.awards" :key="id">{{ nameOf(String(id)) }} 获奖 {{ chips(amount) }}</span>
    </div>
    <div class="final-stacks fine muted"><span v-for="player in room.hand.players" :key="player.player_id">
      {{ nameOf(player.player_id) }} · 终局 {{ chips(player.stack) }}
      <span v-if="room.hand.public_revealed_cards[player.player_id]" class="showdown-cards">
        <PokerCard v-for="card in room.hand.public_revealed_cards[player.player_id]" :key="card" :code="card" />
      </span>
    </span></div>
  </section>
</template>
