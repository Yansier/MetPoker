<script setup lang="ts">
import { computed, provide, ref, shallowRef, watch } from 'vue'
import { useRoute } from 'vue-router'
import { api, ApiError, errorLabel, write } from '../api/client'
import type { RequestSpec } from '../api/client'
import { walletPending, workspaceFailure } from '../utils/workspace'
import { useWorkspaceSession } from '../utils/workspaceSession'
import { announceSessionChange } from '../stores/sessionEvents'
import AdminOverview from '../components/workspace/admin/AdminOverview.vue'
import AdminPeople from '../components/workspace/admin/AdminPeople.vue'
import AdminBots from '../components/workspace/admin/AdminBots.vue'
import AdminChips from '../components/workspace/admin/AdminChips.vue'
import AdminRooms from '../components/workspace/admin/AdminRooms.vue'
import AdminSettings from '../components/workspace/admin/AdminSettings.vue'

const modules = {
  overview: { title: '系统概览', view: AdminOverview, path: '/admin' },
  accounts: { title: '玩家管理', view: AdminPeople, path: '/admin/accounts' },
  invitations: { title: '邀请码管理', view: AdminPeople, path: '/admin/invitations' },
  bots: { title: '机器人管理', view: AdminBots, path: '/admin/bots' },
  chips: { title: '筹码管理及流水', view: AdminChips, path: '/admin/chips' },
  rooms: { title: '房间管理', view: AdminRooms, path: '/admin/rooms' },
  stats: { title: '玩家战绩', view: AdminChips, path: '/admin/stats' },
  settings: { title: '系统设置', view: AdminSettings, path: '/admin/settings' },
  audit: { title: '审计日志', view: AdminSettings, path: '/admin/audit' },
} as const
const route = useRoute()
const section = computed(() => {
  const key = String(route.params.section ?? 'overview')
  return Object.hasOwn(modules, key) ? key as keyof typeof modules : 'overview'
})
const { player, freshAdmin, checking, problem, verify, accessFailure } = useWorkspaceSession()
const pendingAdjustment = shallowRef<RequestSpec | null>(null)
const password = ref('')
const reauthBusy = ref(false)
const reauthProblem = ref('')
const reauthRequired = ref(false)
const navOpen = ref(false)
provide(walletPending, pendingAdjustment)
provide(workspaceFailure, error => {
  if (error instanceof ApiError && error.code === 'REAUTHENTICATION_REQUIRED') {
    reauthRequired.value = true
    password.value = ''
  } else accessFailure(error)
})
watch(() => player.value?.account, () => { pendingAdjustment.value = null; password.value = ''; reauthProblem.value = '' }, { flush: 'sync' })
watch(() => player.value?.session, () => { reauthRequired.value = false; password.value = ''; reauthProblem.value = '' }, { flush: 'sync' })
watch(section, () => { navOpen.value = false; password.value = ''; reauthProblem.value = '' })

async function reauthenticate() {
  if (reauthBusy.value || player.value?.role !== 'admin') return
  const input = password.value
  password.value = ''
  reauthBusy.value = true
  reauthProblem.value = ''
  try {
    await api(write('POST', '/auth/reauthenticate', { password: input }))
    announceSessionChange()
    await verify()
  } catch (error) {
    reauthProblem.value = errorLabel(error)
    accessFailure(error)
  } finally {
    reauthBusy.value = false
  }
}
</script>

<template>
  <section class="page-width workspace">
    <header class="workspace-heading">
      <div><h1>管理后台</h1><p v-if="player?.role === 'admin'" class="muted">管理员 · {{ player.username }}</p></div>
      <RouterLink class="btn btn-outline" to="/">返回游戏</RouterLink>
    </header>
    <p v-if="checking" class="panel muted" role="status">正在确认管理权限…</p>
    <section v-else-if="problem" class="panel form-stack">
      <p class="notice error" role="alert">{{ problem }}</p>
      <button class="btn btn-outline" @click="verify()">重新验证会话</button>
    </section>
    <p v-else-if="player?.role !== 'admin'" class="panel" role="alert">此页面需要管理员权限。</p>
    <section v-else-if="!freshAdmin || reauthRequired" class="panel workspace-auth">
      <h2>验证管理员密码</h2>
      <p class="muted">本次验证在 15 分钟内可用于后台读取和操作。</p>
      <form class="form-stack" @submit.prevent="reauthenticate">
        <label>管理员密码<input v-model="password" type="password" required autocomplete="current-password" :disabled="reauthBusy"></label>
        <p v-if="reauthProblem" class="notice error" role="alert">{{ reauthProblem }}</p>
        <button class="btn btn-primary" :disabled="reauthBusy">验证密码</button>
      </form>
    </section>
    <div v-else class="workspace-grid">
      <aside class="workspace-sidebar panel">
        <button class="btn btn-outline workspace-nav-toggle" :aria-expanded="navOpen" aria-controls="admin-nav" @click="navOpen = !navOpen">管理模块 · {{ modules[section].title }}</button>
        <nav id="admin-nav" :class="{ expanded: navOpen }" aria-label="管理模块">
          <RouterLink v-for="entry in modules" :key="entry.path" :to="entry.path" exact-active-class="module-current">{{ entry.title }}</RouterLink>
        </nav>
      </aside>
      <section class="workspace-content" aria-label="管理内容">
        <h2>{{ modules[section].title }}</h2>
        <component :is="modules[section].view" :key="player.session + ':' + section" :section="section" />
      </section>
    </div>
  </section>
</template>
