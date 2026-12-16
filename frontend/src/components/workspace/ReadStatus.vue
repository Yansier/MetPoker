<script setup lang="ts">
defineProps<{ loading: boolean; problem: string; empty?: boolean; emptyText?: string }>()
defineEmits<{ retry: [] }>()
</script>

<template>
  <p v-if="loading" class="muted" role="status">正在读取…</p>
  <div v-else-if="problem" class="notice error" role="alert">
    {{ problem }}
    <button class="btn btn-outline compact" @click="$emit('retry')">重新读取</button>
  </div>
  <p v-else-if="empty" class="muted">{{ emptyText ?? '暂无记录。' }}</p>
</template>
