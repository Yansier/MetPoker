<script setup lang="ts">
import { ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { errorLabel } from './api/client'
import { playable, useIdentity } from './stores/identity'
import { announceSessionChange } from './stores/sessionEvents'
import { chips } from './utils/poker'

const identity = useIdentity()
const route = useRoute()
const router = useRouter()
const message = ref('')
const busy = ref(false)
watch(() => identity.current.kind, (kind, previous) => {
  if ((kind === 'anonymous' || kind === 'restricted') && route.meta.play) {
    const expired = kind === 'anonymous' && previous !== 'anonymous' && !busy.value
    void router.replace({ name: 'login', query: { next: route.fullPath, ...(expired ? { expired: '1' } : {}) } })
  }
})
async function logout() {
  busy.value = true
  message.value = ''
  try {
    await identity.logout()
    announceSessionChange()
    await router.replace('/login')
  } catch (error) {
    message.value = errorLabel(error)
  } finally { busy.value = false }
}
</script>

<template>
  <a class="skip" href="#main">跳至内容</a>
  <header class="site-header">
    <div class="header-inner">
      <RouterLink class="wordmark" to="/" aria-label="MetPoker 大厅">
        <span class="brand-mark" aria-hidden="true">♠</span>
        <span>Met<span class="brand-accent">Poker</span></span>
      </RouterLink>
      <nav v-if="playable(identity.current)" class="primary-nav" aria-label="主导航">
        <RouterLink to="/">大厅</RouterLink>
        <RouterLink v-if="identity.current.kind === 'player'" to="/profile">我的档案</RouterLink>
        <RouterLink v-if="identity.current.kind === 'player' && identity.current.role === 'admin'" to="/admin">管理后台</RouterLink>
      </nav>
      <div v-if="identity.current.kind !== 'anonymous'" class="account-bar">
        <span v-if="identity.current.kind === 'player'" class="wallet"><i class="chip-icon" aria-hidden="true"></i><strong>{{ chips(identity.current.wallet) }}</strong><small>Chips</small></span>
        <span v-if="'name' in identity.current" class="account-name">{{ identity.current.name }}</span>
        <button class="btn btn-quiet compact" :disabled="busy" @click="logout">退出</button>
      </div>
      <div v-else class="header-note">私人牌桌</div>
    </div>
  </header>
  <main id="main" tabindex="-1">
    <p v-if="message" class="notice error header-error" role="alert">{{ message }}</p>
    <RouterView />
  </main>
  <footer class="site-footer"><span>MetPoker</span><span>Chips 为不可兑换的虚拟筹码</span></footer>
</template>
