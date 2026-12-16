<script setup lang="ts">
import type { Room } from '../../types'
import { chips } from '../../utils/poker'
import { eventText, signedChips } from '../../utils/handRecords'
import PokerCard from './PokerCard.vue'

const props = defineProps<{ room: Room }>()
const emit = defineEmits<{ detail: [hand: string] }>()
const name = (id: string) => props.room.hand_names[id] ?? '已离座玩家'
</script>

<template>
  <details class="hand-records" aria-label="房间游戏记录">
    <summary>游戏记录</summary>
    <h3>当前手行动</h3>
    <p v-if="!room.hand_events.length" class="fine muted">等待手牌开始。</p>
    <p v-else-if="room.hand_events[0].seq > 1" class="fine muted">更早的行动已超出当前记录范围。</p>
    <ol v-if="room.hand_events.length" class="record-list" :key="room.hand?.hand_id">
      <li v-for="event in room.hand_events" :key="event.seq">
        {{ eventText(event, name) }}
        <span v-if="event.type === 'board'" class="showdown-cards"><PokerCard v-for="card in event.cards" :key="card" :code="card" /></span>
        <template v-if="event.type === 'reveal'">
          <span v-for="(cards, id) in event.cards_by_player" :key="id" class="showdown-cards">
            {{ name(String(id)) }} <PokerCard v-for="card in cards" :key="card" :code="card" />
          </span>
        </template>
      </li>
    </ol>
    <h3>最近 20 手</h3>
    <p v-if="!room.recent_hands.length" class="fine muted">暂无已结算手牌。</p>
    <ul v-else class="record-list">
      <li v-for="item in room.recent_hands.slice().reverse()" :key="item.hand_id" :title="item.hand_id">
        <strong>{{ item.hand_id.slice(-8) }}</strong> · {{ item.reason === 'uncontested' ? '其他玩家弃牌' : '摊牌结算' }}
        <span v-if="item.personal" class="record-result">净盈亏 {{ signedChips(item.personal.net_game_profit) }} · 获奖 {{ chips(item.personal.pot_awarded) }}</span>
        <span class="record-result">{{ item.awards.map(award => award.name + ' 获奖 ' + chips(award.amount)).join('、') }}</span>
        <button class="btn btn-quiet compact" :aria-label="'查看手牌 ' + item.hand_id.slice(-8) + ' 详情'" @click="emit('detail', item.hand_id)">查看详情</button>
      </li>
    </ul>
  </details>
</template>
