<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { write } from '../../../api/client'
import type { AuditItem, Settings } from '../../../api/management'
import { localTime } from '../../../api/management'
import { chipNumber } from '../../../utils/poker'
import { useAction, usePage, useResource } from '../../../utils/workspace'
import ActionConfirm from '../ActionConfirm.vue'
import ActionNotice from '../ActionNotice.vue'
import PageNav from '../PageNav.vue'
import ReadStatus from '../ReadStatus.vue'

const props = defineProps<{ section: string }>()
const settings = useResource<Settings>(() => props.section === 'settings' ? '/admin/settings' : undefined)
const audit = usePage<AuditItem>(() => props.section === 'audit' ? '/admin/audit-logs' : undefined)
const action = useAction(true)
const draft = ref({ registration_open: false, guests_enabled: false, initial_chips: '' })
const problem = ref('')
const changes = ref<Partial<Record<keyof Settings, boolean | number>>>()
const blocked = computed(() => action.busy.value || !!action.uncertain.value)
const labels: Record<string, string> = { registration_open: '允许无邀请码公开注册', guests_enabled: '开放游客进入', initial_chips: '初始永久筹码' }
watch(settings.value, value => {
  if (value) draft.value = { registration_open: value.registration_open.value === true, guests_enabled: value.guests_enabled.value === true,
    initial_chips: String(value.initial_chips.value) }
})
function prepare() {
  const initial = chipNumber(draft.value.initial_chips.trim())
  problem.value = ''
  if (initial === null) {
    problem.value = '请输入合法的非负整数筹码。'
    return
  }
  const values = { ...draft.value, initial_chips: initial }
  const current = settings.value.value
  if (!current) return
  const edits = Object.fromEntries(Object.entries(values).filter(([key, value]) => current[key as keyof Settings].value !== value))
  if (Object.keys(edits).length) changes.value = edits
  else problem.value = '当前设置没有变化。'
}
async function save(request: ReturnType<typeof write>) {
  if (await action.run<Settings>(request, '系统设置已保存。')) await settings.refresh()
}
function confirm() {
  const edits = changes.value
  changes.value = undefined
  if (edits) void save(write('PATCH', '/admin/settings', edits))
}
</script>

<template>
  <section class="panel form-stack">
    <template v-if="section === 'settings'">
      <ReadStatus :loading="settings.loading.value" :problem="settings.problem.value" @retry="settings.refresh" />
      <form v-if="settings.value.value" class="form-stack workspace-form" @submit.prevent="prepare">
        <label class="check-field"><input v-model="draft.registration_open" type="checkbox" :disabled="blocked">{{ labels.registration_open }}</label>
        <p class="muted">关闭公开注册不影响持有效邀请码注册。</p>
        <label class="check-field"><input v-model="draft.guests_enabled" type="checkbox" :disabled="blocked">开放游客进入</label>
        <p class="muted">允许签发临时游客身份用于练习房。</p>
        <label>初始永久筹码<input v-model.trim="draft.initial_chips" required inputmode="numeric" maxlength="13" :disabled="blocked"></label>
        <p class="muted">适用于之后按初始发放流程创建的永久玩家。</p>
        <p v-if="problem" class="notice error" role="alert">{{ problem }}</p>
        <button class="btn btn-primary" :disabled="blocked">检查设置修改</button>
      </form>
      <ActionNotice :text="action.notice.value" :failed="action.failed.value" />
      <button v-if="action.uncertain.value" class="btn btn-outline" :disabled="action.busy.value" @click="save(action.uncertain.value)">核对原请求</button>
    </template>
    <template v-else>
      <ReadStatus :loading="audit.loading.value" :problem="audit.problem.value" :empty="!audit.rows.value.length" @retry="audit.refresh" />
      <div v-if="audit.rows.value.length" class="record-table" tabindex="0" role="region" aria-label="审计记录">
        <table>
          <thead><tr><th>操作时间</th><th>操作者</th><th>操作类型</th><th>目标与请求标识</th><th>变更摘要</th></tr></thead>
          <tbody><tr v-for="item in audit.rows.value" :key="item.id">
            <td>{{ localTime(item.created_at) }}</td><td>{{ item.actor_kind }}<small>{{ item.actor_account_id }}</small></td>
            <td>{{ item.action }}</td><td>{{ item.target_type }}<small>{{ item.target_id }}</small><small v-if="item.request_id">请求 {{ item.request_id }}</small></td>
            <td><template v-if="typeof item.summary.reason === 'string'">{{ item.summary.reason }}</template>
              <details v-if="Object.keys(item.summary).length"><summary>查看摘要</summary><pre>{{ JSON.stringify(item.summary, null, 2) }}</pre></details></td>
          </tr></tbody>
        </table>
      </div>
      <PageNav :position="audit.position.value" :next="audit.next.value" :loading="audit.loading.value" @back="audit.back" @forward="audit.forward" />
    </template>
    <ActionConfirm v-if="changes" title="确认更新系统设置" @cancel="changes = undefined" @accept="confirm">
      <dl class="workspace-metrics"><div v-for="(value, key) in changes" :key="key"><dt>{{ labels[key] }}</dt>
        <dd>{{ typeof value === 'boolean' ? (value ? '开启' : '关闭') : value }}</dd></div></dl>
    </ActionConfirm>
  </section>
</template>
