<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue'

const props = defineProps<{ title: string; requireReason?: boolean; maxBytes?: number }>()
const emit = defineEmits<{ cancel: []; accept: [reason: string] }>()
const dialog = ref<HTMLDialogElement>()
const reason = ref('')
const problem = ref('')
const opener = document.activeElement instanceof HTMLElement ? document.activeElement : null
onMounted(() => dialog.value?.showModal())
onBeforeUnmount(() => {
  dialog.value?.close()
  if (opener?.isConnected) opener.focus({ preventScroll: true })
})
function confirm() {
  const input = reason.value.trim()
  if (props.requireReason && (!input || new TextEncoder().encode(input).length > (props.maxBytes ?? 800))) {
    problem.value = '请填写有效的操作原因。'
    return
  }
  emit('accept', input)
}
</script>

<template>
  <Teleport to="body">
    <dialog ref="dialog" class="workspace-dialog panel" aria-labelledby="confirmation-title" @cancel.prevent="emit('cancel')">
      <form class="form-stack" @submit.prevent="confirm">
        <h2 id="confirmation-title">{{ title }}</h2>
        <slot />
        <label v-if="requireReason">操作原因<textarea v-model="reason" required rows="3" :maxlength="maxBytes ?? 250"></textarea></label>
        <p v-if="problem" class="notice error" role="alert">{{ problem }}</p>
        <div class="control-row">
          <button type="button" autofocus class="btn btn-outline" @click="emit('cancel')">取消</button>
          <button class="btn btn-primary">确认执行</button>
        </div>
      </form>
    </dialog>
  </Teleport>
</template>
