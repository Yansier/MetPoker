<script setup lang="ts">
import { computed } from 'vue'
import type { HandRankView } from '../../types'
import { rankDescription } from '../../utils/handRank'
import PokerCard from './PokerCard.vue'

const props = defineProps<{ rank: HandRankView | null; basis?: string }>()
const display = computed(() => props.rank ? rankDescription(props.rank) : null)
</script>

<template>
  <div class="rank-display">
    <p v-if="basis === 'folded_reference'" class="fine muted">参考牌型（已弃牌，不参与胜负）</p>
    <p v-else-if="basis === 'uncontested_reference' && rank" class="fine muted">参考牌型（本手未摊牌）</p>
    <template v-if="rank && display">
      <strong>{{ display.title }}</strong>
      <div class="settlement-cards" aria-label="最佳五张牌"><PokerCard v-for="code in rank.best_five" :key="code" :code="code" /></div>
      <p v-if="display.kickers.length" class="fine muted">踢脚牌 {{ display.kickers.join(' · ') }}</p>
      <p v-else-if="display.comparison" class="fine muted">{{ display.comparison }}</p>
    </template>
    <p v-else class="fine muted">已知牌暂无法形成完整牌型。</p>
  </div>
</template>
