<script setup lang="ts">
import { computed, ref } from 'vue'
import { ApiError, write } from '../../../api/client'
import type { Json, RequestSpec } from '../../../api/client'
import { resourceId } from '../../../api/management'
import type { Bot } from '../../../api/management'
import { difficultyLabels } from '../../../utils/poker'
import { useAction, usePage } from '../../../utils/workspace'
import ActionConfirm from '../ActionConfirm.vue'
import ActionNotice from '../ActionNotice.vue'
import PageNav from '../PageNav.vue'
import ReadStatus from '../ReadStatus.vue'

const personalities: Record<string, string> = {
  tight_passive: '紧弱', tight_aggressive: '紧凶', loose_passive: '松弱', loose_aggressive: '松凶', bluffer: '诈唬', balanced: '均衡',
}
const params = {
  entry_threshold: '入池门槛', call_threshold: '跟注门槛', aggression: '进攻性', raise_tendency: '加注倾向',
  fold_pressure: '面对压力的弃牌敏感度', value_bet: '价值下注倾向', bluff: '诈唬倾向', semi_bluff: '半诈唬倾向', pot_fraction: '下注底池比例',
}
const page = usePage<Bot>(() => '/admin/bots')
const action = useAction(true)
const editing = ref<Bot | null>()
const form = ref({ display_name: '', avatar: 'Bot', personality: 'balanced', difficulty: 'normal', enabled: true })
const advanced = ref(false)
const values = ref<Record<string, string | number>>({})
const problem = ref('')
const review = ref<Json>()
const blocked = computed(() => action.busy.value || !!action.uncertain.value)

function edit(bot: Bot | null) {
  const config = bot?.pending ?? bot
  editing.value = bot
  form.value = { display_name: bot?.display_name ?? '', avatar: bot?.avatar ?? 'Bot',
    personality: config?.profile.personality ?? 'balanced', difficulty: config?.profile.difficulty ?? 'normal',
    enabled: config?.enabled ?? true }
  values.value = Object.fromEntries(Object.entries(config?.profile.parameters ?? {}).map(([key, value]) => [key, String(value)]))
  advanced.value = false
  problem.value = ''
}
function prepare() {
  problem.value = ''
  const body: Json = { ...form.value }
  if (advanced.value) {
    const fields: Record<string, number> = {}
    for (const key of Object.keys(params)) {
      const text = String(values.value[key] ?? '').trim()
      const minimum = key === 'pot_fraction' ? 0.25 : 0
      const value = Number(text)
      if (!text || !Number.isFinite(value) || value < minimum || value > 1) {
        problem.value = params[key as keyof typeof params] + '必须介于 ' + minimum + ' 与 1 之间。'
        return
      }
      fields[key] = value
    }
    body.parameters = fields
  }
  if (editing.value) body.expected_version = editing.value.pending?.version ?? editing.value.version
  review.value = body
}
function confirm() {
  const body = review.value
  review.value = undefined
  if (body) void save(write(editing.value ? 'PATCH' : 'POST', '/admin/bots' + (editing.value ? '/' + resourceId(editing.value.player_id) : ''), body))
}
async function save(spec: RequestSpec) {
  const id = editing.value?.player_id
  let conflict = false
  const result = await action.run<Bot>(spec, '机器人配置已保存。', error => {
    conflict = error instanceof ApiError && error.code === 'VERSION_CONFLICT'
  })
  if (result) {
    editing.value = undefined
    if (result.pending) action.notice.value = '已提交版本 ' + result.pending.version + '，等待手牌边界生效。'
    await page.refresh()
  } else if (conflict) {
    await page.refresh()
    const latest = page.rows.value.find(bot => bot.player_id === id)
    if (latest) edit(latest)
    else editing.value = undefined
    action.notice.value = '配置版本已改变。已读取当前配置，请检查后重新提交。'
  }
}
</script>

<template>
  <div class="workspace-sections">
    <section class="panel form-stack">
      <div class="control-row"><button class="btn btn-primary" :disabled="blocked" @click="edit(null)">创建机器人</button>
        <button class="btn btn-outline" @click="page.refresh">刷新配置</button></div>
      <ActionNotice :text="action.notice.value" :failed="action.failed.value" />
      <button v-if="action.uncertain.value" :disabled="action.busy.value" class="btn btn-outline" @click="save(action.uncertain.value)">核对原请求</button>
      <form v-if="editing !== undefined" class="form-stack" @submit.prevent="prepare">
        <h3>{{ editing ? '编辑 ' + editing.display_name : '新机器人' }}</h3>
        <fieldset class="workspace-inline" :disabled="blocked">
          <label>机器人名称<input v-model.trim="form.display_name" required maxlength="32"></label>
          <label>文字头像<input v-model.trim="form.avatar" required maxlength="16"></label>
          <label>性格<select v-model="form.personality"><option v-for="(label, key) in personalities" :key="key" :value="key">{{ label }}</option></select></label>
          <label>难度<select v-model="form.difficulty"><option v-for="(label, key) in difficultyLabels" :key="key" :value="key">{{ label }}</option></select></label>
          <label class="check-field"><input v-model="form.enabled" type="checkbox">启用机器人</label>
        </fieldset>
        <details class="workspace-details">
          <summary>高级策略参数</summary>
          <p class="muted">创建或更换性格时可使用服务端性格默认值。保留性格时沿用现有参数。各倾向和门槛取值 0–1，底池比例 0.25–1。</p>
          <label class="check-field"><input v-model="advanced" type="checkbox" :disabled="blocked">提交自定义参数</label>
          <fieldset class="workspace-inline" :disabled="blocked || !advanced">
            <label v-for="(label, key) in params" :key="key">{{ label }}<input v-model="values[key]" type="number" :min="key === 'pot_fraction' ? .25 : 0" max="1" step="any" placeholder="服务端默认"></label>
          </fieldset>
        </details>
        <p v-if="problem" class="notice error" role="alert">{{ problem }}</p>
        <div class="control-row"><button class="btn btn-primary" :disabled="blocked">检查机器人配置</button>
          <button type="button" class="btn btn-outline" :disabled="blocked" @click="editing = undefined">取消编辑</button></div>
      </form>
    </section>
    <section class="panel form-stack">
      <ReadStatus :loading="page.loading.value" :problem="page.problem.value" :empty="!page.rows.value.length" @retry="page.refresh" />
      <div v-if="page.rows.value.length" class="record-table" tabindex="0" role="region" aria-label="机器人列表">
        <table>
          <thead><tr><th>机器人</th><th>生效性格与难度</th><th>生效配置</th><th>待生效配置</th><th>操作</th></tr></thead>
          <tbody><tr v-for="bot in page.rows.value" :key="bot.player_id">
            <td><strong>{{ bot.avatar }} · {{ bot.display_name }}</strong><small>{{ bot.player_id }}</small></td>
            <td>{{ personalities[bot.profile.personality] }} · {{ difficultyLabels[bot.profile.difficulty] }}</td>
            <td>版本 {{ bot.version }} · {{ bot.enabled ? '启用' : '禁用' }}</td>
            <td v-if="bot.pending">版本 {{ bot.pending.version }} · {{ bot.pending.enabled ? '启用' : '禁用' }}
              <small>{{ personalities[bot.pending.profile.personality] }} · {{ difficultyLabels[bot.pending.profile.difficulty] }}</small></td>
            <td v-else>—</td>
            <td><button class="btn btn-outline compact" :disabled="blocked" @click="edit(bot)">编辑机器人</button></td>
          </tr></tbody>
        </table>
      </div>
      <PageNav :position="page.position.value" :next="page.next.value" :loading="page.loading.value" @back="page.back" @forward="page.forward" />
    </section>
    <ActionConfirm v-if="review" :title="editing ? '保存机器人配置' : '创建机器人'" @cancel="review = undefined" @accept="confirm">
      <p>{{ form.display_name }} · {{ personalities[form.personality] }} · {{ difficultyLabels[form.difficulty] }} · {{ form.enabled ? '启用' : '禁用' }}</p>
      <p v-if="editing" class="muted">进行中的手牌继续使用已有策略配置。</p>
    </ActionConfirm>
  </div>
</template>
