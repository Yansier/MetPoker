<script setup lang="ts">
import type { AdminRoom, AuditItem, Overview } from '../../../api/management'
import { localTime, roomStatuses } from '../../../api/management'
import { chips } from '../../../utils/poker'
import { useResource } from '../../../utils/workspace'
import ReadStatus from '../ReadStatus.vue'

const summary = useResource<Overview>(() => '/admin/overview')
const rooms = useResource<{ items: AdminRoom[] }>(() => '/admin/rooms')
const audit = useResource<AuditItem[]>(() => '/admin/audit-logs?limit=5')
const { value: totals, loading, problem, refresh } = summary
</script>

<template>
  <div class="workspace-sections">
    <section class="panel form-stack">
      <ReadStatus :loading="loading" :problem="problem" @retry="refresh" />
      <dl v-if="totals" class="workspace-metrics">
        <div><dt>注册账号</dt><dd>{{ totals.accounts }}</dd><small>启用 {{ totals.active_accounts }} · 禁用 {{ totals.disabled_accounts }}</small></div>
        <div><dt>永久机器人</dt><dd>{{ totals.bots }}</dd><small>生效启用 {{ totals.enabled_bots }} · 禁用 {{ totals.bots - totals.enabled_bots }}</small></div>
        <div><dt>开放普通房</dt><dd>{{ totals.normal_rooms }}</dd></div>
        <div><dt>开放练习房</dt><dd>{{ totals.practice_rooms }}</dd></div>
        <div><dt>永久钱包余额</dt><dd>{{ chips(totals.wallet_balance) }}</dd></div>
        <div><dt>正式托管余额</dt><dd>{{ chips(totals.escrow_balance) }}</dd></div>
        <div><dt>正式虚拟筹码资产</dt><dd>{{ chips(totals.total_assets) }}</dd><small>永久钱包加正式托管</small></div>
      </dl>
    </section>
    <section class="panel form-stack">
      <div class="section-heading"><h3>当前房间简况</h3><RouterLink to="/admin/rooms">房间管理</RouterLink></div>
      <ReadStatus :loading="rooms.loading.value" :problem="rooms.problem.value" :empty="rooms.value.value?.items.length === 0" @retry="rooms.refresh" />
      <div v-for="room in rooms.value.value?.items.slice(0, 5)" :key="room.room_id" class="workspace-row">
        <strong class="id-text">{{ room.code }}</strong><span>{{ roomStatuses[room.status] ?? room.status }} · 在线 {{ room.connected_members }} 人</span>
      </div>
    </section>
    <section class="panel form-stack">
      <div class="section-heading"><h3>最近操作</h3><RouterLink to="/admin/audit">全部审计日志</RouterLink></div>
      <ReadStatus :loading="audit.loading.value" :problem="audit.problem.value" :empty="audit.value.value?.length === 0" @retry="audit.refresh" />
      <div v-for="event in audit.value.value" :key="event.id" class="workspace-row"><strong>{{ event.action }}</strong><span>{{ localTime(event.created_at) }}</span></div>
    </section>
  </div>
</template>
