<script setup lang="ts">
defineProps<{ position: number; next: boolean; loading: boolean }>()
defineEmits<{ back: []; forward: [] }>()
</script>

<template>
  <nav v-if="position || next" class="page-nav" aria-label="分页">
    <button class="btn btn-outline compact" :disabled="loading || position === 0" @click="$emit('back')">上一页</button>
    <span>第 {{ position + 1 }} 页</span>
    <button class="btn btn-outline compact" :disabled="loading || !next" @click="$emit('forward')">下一页</button>
  </nav>
</template>
