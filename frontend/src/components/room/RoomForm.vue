<script setup lang="ts">
import { reactive, ref } from 'vue'
import type { Mode, Options } from '../../types'
import type { Json } from '../../api/client'
import { chipNumber } from '../../utils/poker'
import { botStrategies, loadBotPreference, type BotStrategy } from '../../utils/botFill'

const props = defineProps<{ mode: Mode; config?: Options; busy?: boolean }>()
const emit = defineEmits<{ submit: [body: Json, fill?: BotStrategy] }>()
const initial = props.config
const draft = reactive({
  max_seats: initial?.max_seats ?? 6, small_blind: initial?.small_blind ?? 50, big_blind: initial?.big_blind ?? 100,
  minimum: initial ? initial.min_buy_in / initial.big_blind : 20,
  defaultBuy: initial ? initial.default_buy_in / initial.big_blind : 100,
  maximum: initial ? initial.max_buy_in / initial.big_blind : 100,
  action_seconds: initial?.action_seconds ?? 30, allow_spectators: initial?.allow_spectators ?? true,
  action_observation_ms: initial?.action_observation_ms ?? 1000, settlement_display_ms: initial?.settlement_display_ms ?? 4000,
  auto_next_hand: initial?.auto_next_hand ?? true, password: '', clear: false,
})
const error = ref('')
const fill = ref(false)
const strategy = ref(loadBotPreference())
function submit() {
  const min_buy_in = chipNumber(draft.minimum * draft.big_blind)
  const default_buy_in = chipNumber(draft.defaultBuy * draft.big_blind)
  const max_buy_in = chipNumber(draft.maximum * draft.big_blind)
  if (!min_buy_in || !default_buy_in || !max_buy_in || min_buy_in > default_buy_in || default_buy_in > max_buy_in
      || !chipNumber(draft.small_blind) || !chipNumber(draft.big_blind) || draft.small_blind >= draft.big_blind) {
    error.value = '请检查盲注及最低、默认与最高买入。'
    return
  }
  error.value = ''
  const { max_seats, small_blind, big_blind, action_seconds, allow_spectators, auto_next_hand, password, clear } = draft
  const body: Json = { max_seats, small_blind, big_blind, action_seconds, allow_spectators, auto_next_hand, min_buy_in, default_buy_in, max_buy_in,
    action_observation_ms: draft.action_observation_ms, settlement_display_ms: draft.settlement_display_ms }
  if (!initial) body.type = props.mode
  else for (const key of Object.keys(body)) {
    if (body[key] === initial[key as keyof Options]) delete body[key]
  }
  if (clear) body.password = null
  else if (password) body.password = password
  emit('submit', body, !initial && fill.value ? strategy.value : undefined)
  draft.password = ''
}
</script>

<template>
  <form class="form-stack" @submit.prevent="submit">
    <div class="form-grid">
      <label>座位数<select v-model.number="draft.max_seats" name="max-seats"><option v-for="number in [2,3,4,5,6,7,8,9]" :key="number" :value="number">{{ number }} 人</option></select></label>
      <label>行动时间（秒）<input v-model.number="draft.action_seconds" type="number" min="1" max="300" required></label>
      <label>行动观察（毫秒）<input v-model.number="draft.action_observation_ms" type="number" min="0" max="2000" required></label>
      <label>结算展示（毫秒）<input v-model.number="draft.settlement_display_ms" type="number" min="0" max="8000" required></label>
      <label>小盲<input v-model.number="draft.small_blind" name="small-blind" type="number" min="1" required></label>
      <label>大盲<input v-model.number="draft.big_blind" name="big-blind" type="number" min="2" max="10000000000" required></label>
      <label>最低买入（BB）<input v-model.number="draft.minimum" type="number" min="20" max="100" step="any" required></label>
      <label>默认买入（BB）<input v-model.number="draft.defaultBuy" type="number" min="20" max="100" step="any" required></label>
      <label>最高买入（BB）<input v-model.number="draft.maximum" type="number" min="20" max="100" step="any" required></label>
      <label>{{ config ? '更换房间密码' : '房间密码（可选）' }}<input v-model="draft.password" type="password" maxlength="72" autocomplete="off" :disabled="draft.clear"></label>
    </div>
    <div v-if="!config" class="control-row">
      <label class="checkbox"><input v-model="fill" type="checkbox">使用机器人自动填充剩余座位</label>
      <label v-if="fill">难度策略<select v-model="strategy"><option v-for="(label, value) in botStrategies" :key="value" :value="value">{{ label }}</option></select></label>
    </div>
    <div class="check-row">
      <label><input v-model="draft.allow_spectators" type="checkbox">允许旁观</label>
      <label><input v-model="draft.auto_next_hand" name="auto-next" type="checkbox">自动下一手</label>
      <label v-if="config"><input v-model="draft.clear" type="checkbox">清除密码</label>
    </div>
    <p v-if="config" class="muted fine">密码和旁观设置立即生效。其余设置按服务端牌局边界生效。</p>
    <p v-if="error" class="notice error" role="alert">{{ error }}</p>
    <button class="btn btn-primary" :disabled="busy">{{ config ? '保存房间设置' : '创建并进入房间' }}</button>
  </form>
</template>
