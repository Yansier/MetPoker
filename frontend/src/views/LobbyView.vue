<script setup lang="ts">
import { ref } from 'vue'
import { useRouter } from 'vue-router'
import { api, ApiError, errorLabel, roomPath, write } from '../api/client'
import type { Json, RequestSpec } from '../api/client'
import RoomForm from '../components/room/RoomForm.vue'
import { allowedMode, useIdentity } from '../stores/identity'
import type { Mode, Receipt } from '../types'
import { autoFillKey, type BotStrategy } from '../utils/botFill'

const identity = useIdentity()
const router = useRouter()
const choice = ref<Mode | null>(null)
const roomCode = ref('')
const password = ref('')
const spectator = ref(true)
const lastRoom = ref(localStorage.getItem('metpoker.recent-room'))
const busy = ref(false)
const message = ref('')
const uncertain = ref<RequestSpec | null>(null)
const createFill = ref<BotStrategy>()

async function enter(spec: RequestSpec) {
  if (busy.value) return
  busy.value = true
  message.value = ''
  uncertain.value = null
  try {
    const joined = await api<Receipt>(spec)
    localStorage.setItem('metpoker.recent-room', joined.room_id)
    if (spec.path === '/rooms' && createFill.value && 'id' in identity.current) {
      localStorage.setItem('metpoker.bot-strategy', createFill.value)
      sessionStorage.setItem(autoFillKey(identity.current.id, joined.room_id), createFill.value)
    }
    await router.push({
      path: roomPath(joined.room_id),
      query: spec.path.endsWith('/join') && spec.body?.spectator === false ? { admission: 'seat' } : undefined,
    })
  } catch (error) {
    if (error instanceof ApiError && error.status === 401) identity.expire()
    if (error instanceof ApiError && error.unknownResult) uncertain.value = spec
    message.value = errorLabel(error)
  } finally { busy.value = false }
}
function join() {
  const code = roomCode.value.trim()
  if (code) void enter(write('POST', roomPath(code) + '/join', { spectator: spectator.value, ...(password.value ? { password: password.value } : {}) }))
  password.value = ''
}
function create(body: Json, fill?: BotStrategy) {
  createFill.value = fill
  void enter(write('POST', '/rooms', body))
}
</script>

<template>
  <div class="page-width lobby">
    <div class="page-intro">
      <p class="eyebrow">MetPoker 私人俱乐部</p>
      <h1>游戏大厅</h1>
      <p class="muted">创建自己的牌桌，或用朋友分享的房间码加入。</p>
    </div>
    <div class="lobby-grid">
      <div class="mode-grid">
        <section class="mode-card normal">
          <span class="mode-icon" aria-hidden="true">♠</span>
          <h2>普通房</h2>
          <p>从永久钱包买入，离桌时返还剩余筹码。</p>
          <button class="btn btn-primary" :disabled="!allowedMode(identity.current, 'normal')" @click="choice = 'normal'">创建普通房</button>
          <span v-if="!allowedMode(identity.current, 'normal')" class="fine">需要注册玩家身份</span>
        </section>
        <section class="mode-card practice">
          <span class="mode-icon" aria-hidden="true">♣</span>
          <h2>练习房</h2>
          <p>使用房间临时筹码，与朋友或机器人对局。</p>
          <button class="btn btn-outline" @click="choice = 'practice'">创建练习房</button>
        </section>
      </div>
      <section class="panel join-panel">
        <h2>加入现有房间</h2>
        <form class="form-stack" @submit.prevent="join">
          <label>房间码<input v-model.trim="roomCode" name="room-code" required maxlength="128" autocomplete="off" placeholder="输入房间码"></label>
          <label>房间密码（如有）<input v-model="password" type="password" maxlength="72" autocomplete="off"></label>
          <label class="checkbox"><input v-model="spectator" type="checkbox">先旁观</label>
          <button class="btn btn-primary" :disabled="busy">加入房间</button>
        </form>
        <RouterLink v-if="lastRoom" class="recent-link" :to="roomPath(lastRoom)">返回最近使用的房间 <span aria-hidden="true">→</span></RouterLink>
      </section>
    </div>
    <section v-if="choice" class="panel create-panel" aria-label="创建房间">
      <div class="section-heading"><h2>创建{{ choice === 'normal' ? '普通房' : '练习房' }}</h2><button class="btn btn-quiet" @click="choice = null">取消</button></div>
      <RoomForm :key="choice" :mode="choice" :busy="busy" @submit="create" />
    </section>
    <div v-if="message" class="notice error" role="alert">{{ message }} <button v-if="uncertain" class="btn btn-quiet" @click="enter(uncertain)">重试原请求</button></div>
  </div>
</template>
