<script setup lang="ts">
import { computed, provide, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import ProfileContent from '../components/workspace/ProfileContent.vue'
import { useWorkspaceSession } from '../utils/workspaceSession'
import { workspaceFailure } from '../utils/workspace'
import { announceSessionChange } from '../stores/sessionEvents'

const tabs = [
  { id: 'overview', label: '个人概览', path: '/profile' },
  { id: 'hands', label: '正式对局历史', path: '/profile/hands' },
  { id: 'ledger', label: '筹码流水', path: '/profile/ledger' },
  { id: 'account', label: '账号与会话', path: '/profile/account' },
]
const route = useRoute()
const section = computed(() => route.name === 'profile-hand' ? 'hands' : tabs.find(item => item.id === route.params.section)?.id ?? 'overview')
const handId = computed(() => route.name === 'profile-hand' ? String(route.params.handId) : '')
const { player, checking, problem, verify, accessFailure } = useWorkspaceSession()
const message = ref('')
watch(() => player.value?.account, () => { message.value = '' })
provide(workspaceFailure, accessFailure)
async function passwordChanged() {
  announceSessionChange()
  message.value = '密码已修改，其他会话已撤销。'
  await verify()
}
</script>

<template>
  <section class="workspace page-width">
    <header class="workspace-heading"><div><h1>我的档案</h1><p v-if="player" class="muted">{{ player.name }} · {{ player.username }}</p></div>
      <RouterLink class="btn btn-outline" to="/">返回游戏</RouterLink>
    </header>
    <p v-if="checking" class="panel muted" role="status">正在确认会话…</p>
    <section v-else-if="problem" class="panel form-stack">
      <p class="notice error" role="alert">{{ problem }}</p>
      <button class="btn btn-outline" @click="verify()">重新验证会话</button>
    </section>
    <p v-else-if="!player" class="panel" role="alert">个人档案面向注册账号。游客身份使用练习房临时筹码。</p>
    <template v-else>
      <nav class="workspace-tabs" aria-label="档案栏目">
        <RouterLink v-for="tab in tabs" :key="tab.id" :to="tab.path" :aria-current="tab.id === section ? 'page' : undefined">{{ tab.label }}</RouterLink>
      </nav>
      <p v-if="message" class="notice" role="status">{{ message }}</p>
      <ProfileContent :key="player.session + ':' + section + ':' + handId" :section="section" :hand-id="handId"
        :player-id="player.id" @password-changed="passwordChanged" />
    </template>
  </section>
</template>
