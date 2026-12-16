<script setup lang="ts">
import { onScopeDispose, ref } from 'vue'
import { write } from '../../../api/client'
import type { RequestSpec } from '../../../api/client'
import { resourceId, roomStatuses } from '../../../api/management'
import type { AdminRoom, RoomStatus } from '../../../api/management'
import type { Receipt } from '../../../types'
import { chips } from '../../../utils/poker'
import { useAction, useResource } from '../../../utils/workspace'
import ActionConfirm from '../ActionConfirm.vue'
import ActionNotice from '../ActionNotice.vue'
import ReadStatus from '../ReadStatus.vue'

const rooms = useResource<{ items: AdminRoom[] }>(() => '/admin/rooms')
const selected = ref('')
const room = useResource<RoomStatus>(() => selected.value ? '/admin/rooms/' + resourceId(selected.value) : undefined)
const confirmation = ref<RoomStatus>()
const closeRequest = useAction(true)
const receipt = ref<Receipt>()
let poll: ReturnType<typeof setTimeout> | undefined
let watching = 0

function select(id: string) {
  ++watching
  clearTimeout(poll)
  if (selected.value !== id) {
    selected.value = id
    receipt.value = undefined
  } else void room.refresh()
}
async function checkStatus(version: number, remaining: number) {
  await room.refresh()
  if (version !== watching || !room.value.value) return
  if (room.value.value.status === 'closed') {
    await rooms.refresh()
  } else if (room.value.value.closing && remaining > 0) {
    poll = setTimeout(() => { void checkStatus(version, remaining - 1) }, 2500)
  }
}
function refreshStatus() {
  clearTimeout(poll)
  void checkStatus(++watching, 12)
}
onScopeDispose(() => { ++watching; clearTimeout(poll) })

function confirm(reason: string) {
  const target = confirmation.value
  confirmation.value = undefined
  if (target) void submit(write('POST', '/admin/rooms/' + resourceId(target.room_id) + '/close', { reason }))
}
async function submit(request: RequestSpec) {
  const response = await closeRequest.run<Receipt>(request, '关闭请求已提交。')
  if (!response) return
  receipt.value = response
  selected.value = response.room_id
  refreshStatus()
}
</script>

<template>
  <div class="workspace-sections">
    <section class="panel form-stack">
      <div class="section-heading"><h3>可管理房间</h3><button class="btn btn-outline compact" @click="rooms.refresh">刷新房间</button></div>
      <ReadStatus :loading="rooms.loading.value" :problem="rooms.problem.value" :empty="rooms.value.value?.items.length === 0" @retry="rooms.refresh" />
      <div v-if="rooms.value.value?.items.length" class="record-table" tabindex="0" role="region" aria-label="当前房间列表">
        <table>
          <thead><tr><th>房间码与 ID</th><th>类型</th><th>运行状态</th><th>在线成员</th><th>操作</th></tr></thead>
          <tbody><tr v-for="item in rooms.value.value.items" :key="item.room_id">
            <td>{{ item.code }}<small>{{ item.room_id }}</small></td>
            <td>{{ item.type === 'normal' ? '普通房' : '练习房' }}</td>
            <td>{{ roomStatuses[item.status] ?? item.status }}<small v-if="item.closing">等待安全关闭</small></td>
            <td>{{ item.connected_members }}</td>
            <td><button class="btn btn-outline compact" :disabled="closeRequest.busy.value" @click="select(item.room_id)">查看管理状态</button></td>
          </tr></tbody>
        </table>
      </div>
    </section>
    <section v-if="selected" class="panel form-stack">
      <div class="section-heading"><h3>房间管理状态</h3><button class="btn btn-outline compact" @click="refreshStatus">刷新状态</button></div>
      <p class="id-text muted">{{ selected }}</p>
      <ReadStatus :loading="room.loading.value" :problem="room.problem.value" @retry="refreshStatus" />
      <template v-if="room.value.value">
        <dl class="workspace-metrics">
          <div><dt>房主</dt><dd>{{ room.value.value.owner_name ?? '—' }}</dd><small>{{ room.value.value.owner_player_id }}</small></div>
          <div><dt>有效座位</dt><dd>{{ room.value.value.occupied_seats }} / {{ room.value.value.max_seats }}</dd></div>
          <div><dt>运行状态</dt><dd>{{ roomStatuses[room.value.value.status] ?? room.value.value.status }}</dd><small>{{ room.value.value.has_password ? '有密码保护' : '无密码保护' }} · 版本 {{ room.value.value.state_version }}</small></div>
          <div v-if="room.value.value.escrow_balance !== null"><dt>房间正式托管</dt><dd>{{ chips(room.value.value.escrow_balance) }}</dd></div>
        </dl>
        <p v-if="room.value.value.status === 'closed'" class="notice" role="status">
          房间已实际关闭。{{ room.value.value.type === 'practice' ? '此房使用练习筹码。'
            : room.value.value.escrow_balance === 0 ? '服务端确认正式托管已结清。' : '服务端仍报告托管余额，请核对。' }}
        </p>
        <p v-else-if="room.value.value.closing" class="notice" role="status">等待安全关闭，进行中的手牌将按规则收尾。</p>
        <button v-else-if="room.value.value.status !== 'quarantined'" class="btn btn-danger"
          :disabled="closeRequest.busy.value || !!closeRequest.uncertain.value" @click="confirmation = room.value.value">安全关闭房间</button>
      </template>
      <ActionNotice :text="closeRequest.notice.value" :failed="closeRequest.failed.value" />
      <p v-if="receipt?.room_id === selected" class="muted">权威命令回执版本 {{ receipt.state_version }} · {{ receipt.outcome === 'queued' ? '已提交关闭意图' : '服务端报告已关闭' }}</p>
      <button v-if="closeRequest.uncertain.value" :disabled="closeRequest.busy.value" class="btn btn-outline" @click="submit(closeRequest.uncertain.value)">核对原关闭请求</button>
    </section>
    <ActionConfirm v-if="confirmation" title="确认安全关闭房间" require-reason :max-bytes="200" @cancel="confirmation = undefined" @accept="confirm">
      <p class="id-text">{{ confirmation.code }} · {{ confirmation.room_id }}</p>
      <p>进行中的手牌将继续结算，正式托管按既有返还流程处理。</p>
    </ActionConfirm>
  </div>
</template>
