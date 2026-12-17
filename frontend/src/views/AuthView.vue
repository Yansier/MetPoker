<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api, ApiError, errorLabel, write } from '../api/client'
import { playable, useIdentity } from '../stores/identity'
import { announceSessionChange } from '../stores/sessionEvents'
import PokerCard from '../components/poker/PokerCard.vue'
import { isValidNewPassword } from '../utils/password'

const identity = useIdentity()
const route = useRoute()
const router = useRouter()
const tab = ref<'login'|'register'|'guest'|'reset'>('login')
const form = ref({ username: '', password: '', nickname: '', invite: '', credential: '' })
const busy = ref(false)
const notice = ref('')
const error = ref(false)
const restricted = computed(() => identity.current.kind === 'restricted')
const settingPassword = computed(() => restricted.value || tab.value === 'register')
watch(tab, () => { notice.value = ''; form.value.password = ''; form.value.credential = '' }, { flush: 'sync' })
const headings = { login: '登录', register: '注册账号', guest: '以游客进入', reset: '兑换重置凭证' }

async function enter() {
  busy.value = true
  notice.value = ''
  error.value = false
  try {
    const { username, password, nickname, invite, credential } = form.value
    if (settingPassword.value && !isValidNewPassword(password)) throw new ApiError('INVALID_PASSWORD', 400)
    if (restricted.value) {
      await api(write('POST', '/auth/change-password', { new_password: password }))
    } else if (tab.value === 'register') {
      const code = invite.trim()
      await api(write('POST', '/registrations', {
        username, password, display_name: nickname, ...(code ? { invitation_code: code } : {}),
      }, true))
      tab.value = 'login'
      notice.value = '账号已创建，请登录。'
      return
    } else if (tab.value === 'guest') {
      await api(write('POST', '/guest-sessions', { display_name: nickname }, true))
    } else if (tab.value === 'reset') {
      await api(write('POST', '/auth/reset-session', { reset_credential: credential }, true))
    } else {
      await api(write('POST', '/auth/login', { username, password }, true))
    }
    announceSessionChange()
    await identity.refresh()
    if (playable(identity.current)) {
      const next = route.query.next
      await router.replace(typeof next === 'string' && /^\/(?:rooms\/|profile(?:\/|$)|admin(?:\/|$))/.test(next) ? next : '/')
    } else if (!restricted.value) {
      notice.value = '请重新发起登录或兑换。'
    }
  } catch (failure) {
    error.value = true
    notice.value = errorLabel(failure)
  } finally {
    form.value.password = ''
    form.value.credential = ''
    busy.value = false
  }
}
</script>

<template>
  <section class="auth-layout page-width">
    <div class="auth-display">
      <div class="auth-felt" aria-hidden="true">
        <span class="felt-star">✦</span>
        <div class="auth-cards"><PokerCard code="AS" /><PokerCard code="KH" /></div>
        <span class="felt-logo">MetPoker</span>
      </div>
      <div class="auth-display-copy">
        <p class="eyebrow">无限注德州扑克</p>
        <h1>把朋友带到<br>同一张桌上。</h1>
      </div>
    </div>
    <div class="auth-panel panel">
      <h2>{{ restricted ? '设置新密码' : headings[tab] }}</h2>
      <p v-if="route.query.expired === '1' && !restricted" class="notice" role="status">会话已失效。重新进入后可恢复房间。</p>
      <p v-if="restricted" class="muted">完成改密后即可进入大厅。</p>
      <div v-else class="tab-row" aria-label="进入方式">
        <button class="tab" :aria-pressed="tab === 'login'" @click="tab = 'login'">登录</button>
        <button class="tab" :aria-pressed="tab === 'register'" @click="tab = 'register'">注册</button>
        <button class="tab" :aria-pressed="tab === 'guest'" @click="tab = 'guest'">游客</button>
      </div>
      <form class="form-stack" @submit.prevent="enter">
        <label v-if="!restricted && ['login', 'register'].includes(tab)">用户名<input v-model.trim="form.username" name="username" required maxlength="64" autocomplete="username"></label>
        <label v-if="!restricted && ['guest','register'].includes(tab)">昵称<input v-model.trim="form.nickname" name="nickname" required maxlength="32" autocomplete="nickname"></label>
        <label v-if="!restricted && tab === 'register'">邀请码（公开注册时可留空）<input v-model.trim="form.invite" name="invite" autocomplete="off"></label>
        <label v-if="!restricted && tab === 'reset'">一次性重置凭证<input v-model.trim="form.credential" name="reset-credential" type="password" required autocomplete="off"></label>
        <label v-if="settingPassword || tab === 'login'">{{ restricted ? '新密码' : '密码' }}<input v-model="form.password" name="password" type="password" :required="!settingPassword" :autocomplete="settingPassword ? 'new-password' : 'current-password'"></label>
        <p v-if="notice" class="notice" :class="{ error }" :role="error ? 'alert' : 'status'">{{ notice }}</p>
        <button class="btn btn-primary" :disabled="busy">{{ busy ? '处理中…' : restricted ? '保存新密码' : headings[tab] }}</button>
      </form>
      <button v-if="!restricted && (tab === 'login' || tab === 'reset')" class="btn btn-quiet recovery-link" @click="tab = tab === 'reset' ? 'login' : 'reset'">{{ tab === 'reset' ? '返回登录' : '使用重置凭证' }}</button>
    </div>
  </section>
</template>
