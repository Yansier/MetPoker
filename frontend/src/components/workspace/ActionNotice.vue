<script setup lang="ts">
defineProps<{ text: string; failed: boolean }>()
</script>

<template>
  <p v-if="text" class="notice" :class="{ error: failed }" :role="failed ? 'alert' : 'status'">{{ text }}</p>
</template>
