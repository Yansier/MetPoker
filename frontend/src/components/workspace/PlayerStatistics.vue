<script setup lang="ts">
import { rankNames } from '../../api/management'
import type { Statistics } from '../../api/management'
import { chips } from '../../utils/poker'
import { signedChips } from '../../utils/handRecords'
defineProps<{ statistics: Statistics }>()
const percent = new Intl.NumberFormat('zh-CN', { style: 'percent', maximumFractionDigits: 1 })
</script>

<template>
  <dl class="workspace-metrics">
    <div><dt>正式手牌</dt><dd>{{ chips(statistics.hands_played) }}</dd></div>
    <div><dt>获胜手数</dt><dd>{{ chips(statistics.hands_won) }}</dd></div>
    <div><dt>手牌胜率</dt><dd>{{ statistics.hands_played ? percent.format(statistics.win_rate) : '—' }}</dd></div>
    <div><dt>平分底池手数</dt><dd>{{ chips(statistics.split_pot_hands) }}</dd></div>
    <div><dt>累计游戏净盈亏</dt><dd>{{ signedChips(statistics.net_game_profit) }}</dd></div>
    <div><dt>单手最大盈利</dt><dd>{{ signedChips(statistics.max_win) }}</dd></div>
    <div><dt>单手最大亏损</dt><dd>{{ signedChips(statistics.max_loss) }}</dd></div>
    <div><dt>历史资产峰值</dt><dd>{{ chips(statistics.peak_assets) }}</dd></div>
  </dl>
  <ul v-if="Object.keys(statistics.hand_types).length" class="pills-list" aria-label="正式公开牌型次数">
    <li v-for="(amount, name) in statistics.hand_types" :key="name" class="pill">{{ rankNames[name] ?? name }} · {{ chips(amount) }}</li>
  </ul>
</template>
