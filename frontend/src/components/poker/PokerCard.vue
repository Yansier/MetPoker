<script setup lang="ts">
import { computed } from 'vue'
import { cardFace } from '../../utils/poker'
const props = defineProps<{ code?: string; slot?: boolean }>()
const face = computed(() => props.code ? cardFace(props.code) : null)
</script>
<template>
  <span v-if="face" class="poker-card card-face" :class="{ 'red-suit': face.red }" role="img" :aria-label="face.label" :data-card="code">
    <span class="card-corner" aria-hidden="true">{{ face.rank }}<small>{{ face.symbol }}</small></span>
    <span class="card-suit" aria-hidden="true">{{ face.symbol }}</span>
  </span>
  <span v-else-if="slot" class="poker-card card-slot" aria-hidden="true"></span>
  <span v-else class="poker-card card-back" role="img" aria-label="未公开的牌"><span aria-hidden="true">♠</span></span>
</template>
