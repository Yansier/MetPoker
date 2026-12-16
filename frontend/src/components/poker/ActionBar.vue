<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import type { Action, Hand } from '../../types'
import { chipNumber, chips, contribution, targetRange } from '../../utils/poker'

const props = defineProps<{ hand: Hand; player: string; waiting: boolean }>()
const emit = defineEmits<{ action: [action: Action, target?: number] }>()
const legal = computed(() => props.hand.acting_player_id === props.player && !props.hand.paused ? props.hand.legal_actions : undefined)
const range = computed(() => legal.value ? targetRange(legal.value) : null)
const amount = ref('')
const parsed = computed(() => chipNumber(amount.value))
const committed = computed(() => props.hand.players.find(player => player.player_id === props.player)?.round_committed ?? 0)
watch(() => [props.hand.hand_id, props.hand.turn_id, range.value?.min, range.value?.max], () => {
  amount.value = range.value ? String(range.value.min) : ''
}, { immediate: true })
const valid = computed(() => range.value && parsed.value !== null && parsed.value >= range.value.min && parsed.value <= range.value.max)
function suggested(multiplier: number) {
  const bounds = range.value
  if (bounds) amount.value = String(Math.min(bounds.max, Math.max(bounds.min, committed.value + Math.floor(props.hand.pot * multiplier))))
}
function submitTarget() {
  if (!props.waiting && valid.value && range.value && parsed.value !== null) emit('action', range.value.action, parsed.value)
}
</script>

<template>
  <div v-if="legal" class="action-bar">
    <div class="action-buttons">
      <button v-if="legal.types.includes('fold')" class="btn btn-danger" :disabled="waiting" @click="emit('action', 'fold')">弃牌</button>
      <button v-if="legal.types.includes('check')" class="btn btn-outline" :disabled="waiting" @click="emit('action', 'check')">过牌</button>
      <button v-if="legal.types.includes('call')" class="btn btn-primary" :disabled="waiting" @click="emit('action', 'call')">跟注 {{ chips(legal.actual_call_amount) }}</button>
      <button v-if="legal.types.includes('all_in')" class="btn btn-gold" :disabled="waiting" @click="emit('action', 'all_in')">全押</button>
    </div>
    <form v-if="range" class="bet-form" @submit.prevent="submitTarget">
      <label>本轮累计至<input v-model="amount" name="target-amount" inputmode="numeric" pattern="[0-9]+" required :disabled="waiting"></label>
      <input type="range" aria-label="本轮累计目标额" :min="range.min" :max="range.max" :value="valid ? parsed ?? range.min : range.min"
        :disabled="waiting" @input="amount = ($event.target as HTMLInputElement).value">
      <div class="bet-shortcuts">
        <button class="btn btn-quiet compact" type="button" :disabled="waiting" @click="amount = String(range.min)">最小</button>
        <button class="btn btn-quiet compact" type="button" :disabled="waiting" @click="suggested(.5)">半池</button>
        <button class="btn btn-quiet compact" type="button" :disabled="waiting" @click="suggested(1)">满池</button>
      </div>
      <button class="btn btn-primary" :disabled="waiting || !valid">{{ range.action === 'raise' ? '加注' : '下注' }}</button>
      <p class="fine muted">已投入 {{ chips(committed) }} · 本次需投入 {{ valid && parsed !== null ? chips(contribution(parsed, committed)) : '—' }}</p>
    </form>
  </div>
</template>
