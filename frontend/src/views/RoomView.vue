<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api, ApiError, errorLabel, roomPath, write } from '../api/client'
import type { Json, RequestSpec } from '../api/client'
import { RoomChannel } from '../realtime/channel'
import type { Connection, Update } from '../realtime/channel'
import { snapshot } from '../realtime/projection'
import { useIdentity } from '../stores/identity'
import { chipNumber, chips, countdown, difficultyLabels, queuedLabel } from '../utils/poker'
import type { Action, DirectoryBot, Receipt, Room } from '../types'
import PokerTable from '../components/poker/PokerTable.vue'
import ActionBar from '../components/poker/ActionBar.vue'
import RoomForm from '../components/room/RoomForm.vue'

const route = useRoute()
const router = useRouter()
const identity = useIdentity()
const player = computed(() => 'id' in identity.current ? identity.current.id : '')
const lookup = computed(() => String(route.params.id ?? ''))
const room = ref<Room | null>(null)
const meta = ref<Update | null>(null)
const connection = ref<Connection>('idle')
const busy = ref(false)
const awaiting = ref(false)
const joinNeeded = ref(false)
const password = ref('')
const joinSpectator = ref(true)
const admissionOnly = computed(() => route.query.admission === 'seat')
const admissionSeat = ref(1)
const admissionAmount = ref('')
const admissionRetry = ref<RequestSpec | null>(null)
const admissionWaiting = ref(false)
const message = ref('')
const bad = ref(false)
const uncertain = ref<RequestSpec | null>(null)
const queued = ref<Record<string, string>>({})
const retained = ref<Record<string, RequestSpec>>({})
const manage = ref(false)
const directory = ref<DirectoryBot[]>([])
const difficulty = ref('')
const selectedBot = ref('')
const botSeat = ref<number | ''>('')
const fillTotal = ref(1)
const amount = ref('')
const seatRequest = ref<{ number: number; replace: boolean } | 'topup' | null>(null)
const leaveRequested = ref(false)
const now = ref(performance.now())
let channel: RoomChannel | null = null
let epoch = 0
let lastWalletKey = ''
const timer = setInterval(() => { now.value = performance.now() }, 100)

const closed = computed(() => room.value?.status === 'closed' || room.value?.status === 'quarantined')
const live = computed(() => connection.value === 'live' && !closed.value)
const locked = computed(() => !live.value || busy.value || awaiting.value || !!uncertain.value)
const ownSeat = computed(() => room.value?.seats.find(item => item.player_id === player.value))
const solo = computed(() => ownSeat.value?.status === 'occupied' && room.value?.seats.filter(item => item.kind !== 'bot').length === 1)
const empty = computed(() => Array.from({ length: room.value?.config.max_seats ?? 0 }, (_, i) => i + 1)
  .filter(index => !room.value?.seats.some(item => item.seat_no === index)))
const availableBots = computed(() => directory.value.filter(bot => !difficulty.value || bot.difficulty === difficulty.value))
const remaining = computed(() => {
  const hand = room.value?.hand
  return hand && meta.value ? countdown(hand, meta.value.serverTime, meta.value.receivedAt, now.value) : 0
})
const labels: Record<Connection, string> = {
  idle: '正在读取', ticket: '正在获取票据', opening: '正在连接',
  authenticating: '正在验证', syncing: '正在同步', live: '实时已连接', retrying: '连接恢复中', closed: '连接已关闭',
}

function tell(text: string, failure = false) { message.value = text; bad.value = failure }
function discardPrivate() {
  if (!room.value?.hand) return
  const { hole_cards, legal_actions, ...publicHand } = room.value.hand
  room.value = { ...room.value, hand: publicHand }
  meta.value = null
}
function storageKey(id: string) { return 'metpoker.pending:' + player.value + ':' + id }
function retain(id: string) {
  sessionStorage.setItem(storageKey(id), JSON.stringify(retained.value))
}
function restoreRequests(id: string) {
  try {
    const saved = JSON.parse(sessionStorage.getItem(storageKey(id)) ?? '{}') as Record<string, RequestSpec>
    retained.value = Object.fromEntries(Object.entries(saved).filter(([key, spec]) =>
      key === spec?.id && spec.method === 'POST' && spec.path === roomPath(id) + '/buy-ins'
        && chipNumber(Number(spec.body?.amount)) !== null))
  } catch { retained.value = {} }
  queued.value = Object.fromEntries(Object.keys(retained.value).map(key => [key, '等待当前手结束']))
}
async function wallet() {
  const current = identity.current
  if (current.kind !== 'player') return
  try {
    const result = await api<{ wallet: { balance: number } }>('/players/me')
    if (identity.current.kind === 'player' && identity.current.id === current.id) identity.current.wallet = result.wallet.balance
  } catch { /* The next authorized update will refresh the wallet. */ }
}
function roomUpdate(update: Update) {
  meta.value = update
  room.value = update.room
  for (const item of update.room.queued_results) {
    queued.value[item.request_id] = queuedLabel(item.status, errorLabel(item.code ?? 'VALIDATION_ERROR'))
    if (retained.value[item.request_id]) {
      delete retained.value[item.request_id]
      retain(update.room.room_id)
      void wallet()
    }
  }
  const seat = update.room.seats.find(item => item.player_id === player.value)
  const key = seat ? seat.seat_no + ':' + seat.status : 'none'
  if (key !== lastWalletKey) { lastWalletKey = key; void wallet() }
}
async function socketError(code: string, token: number) {
  if (code === 'AUTH_REQUIRED') {
    try { await identity.refresh() } catch { /* Clear the private view while authorization is uncertain. */ }
    if (token !== epoch) return
    if (!player.value) { identity.expire(); return }
    if (leaveRequested.value) { await router.push('/'); return }
    tell('房间权限已失效，请返回大厅或重新加入。', true)
    return
  }
  tell(errorLabel(code), true)
}
async function open() {
  const token = ++epoch
  channel?.stop()
  channel = null
  connection.value = 'idle'
  room.value = null
  meta.value = null
  awaiting.value = false
  leaveRequested.value = false
  joinNeeded.value = false
  manage.value = false
  directory.value = []
  uncertain.value = null
  queued.value = {}
  retained.value = {}
  lastWalletKey = ''
  tell('')
  if (!player.value || !lookup.value) return
  try {
    const reply = await api<Room>(roomPath(lookup.value))
    if (token !== epoch) return
    const initial = snapshot(reply, reply.room_id, player.value)
    if (!initial) throw new ApiError('VALIDATION_ERROR')
    room.value = initial
    if (closed.value) { connection.value = 'closed'; return }
    restoreRequests(initial.room_id)
    localStorage.setItem('metpoker.recent-room', initial.room_id)
    channel = new RoomChannel(initial.room_id, player.value, {
      status: state => { if (token === epoch) connection.value = state },
      update: value => { if (token === epoch) roomUpdate(value) },
      invalidate: () => { if (token === epoch) discardPrivate() },
      error: code => { if (token === epoch) void socketError(code, token) },
      resolved: (command, result, failure) => {
        if (token !== epoch) return
        awaiting.value = false
        if (failure) {
          tell(errorLabel(failure), true)
          if (['VERSION_CONFLICT', 'HAND_MISMATCH', 'STALE_TURN', 'NOT_YOUR_TURN'].includes(failure)) channel?.sync(true)
        }
        else if (command.type === 'room.leave.request') void router.push('/')
        else if (result?.outcome === 'queued') tell('操作已受理，等待当前手结算。')
      },
    })
    awaiting.value = channel.hasPending
    channel.start()
  } catch (error) {
    if (token !== epoch) return
    if (error instanceof ApiError && error.status === 401) identity.expire()
    else if (error instanceof ApiError && error.status === 403) joinNeeded.value = true
    else tell(errorLabel(error), true)
  }
}
watch([lookup, player], () => { void open() }, { immediate: true })
onBeforeUnmount(() => { ++epoch; clearInterval(timer); channel?.stop() })

async function join() {
  if (busy.value) return
  busy.value = true
  try {
    const accepted = await api<Receipt>(write('POST', roomPath(lookup.value) + '/join', { spectator: joinSpectator.value, ...(password.value ? { password: password.value } : {}) }))
    const sameRoom = accepted.room_id === lookup.value
    await router.replace({
      path: roomPath(accepted.room_id),
      query: joinSpectator.value ? undefined : { admission: 'seat' },
    })
    if (sameRoom) await open()
  } catch (error) { tell(errorLabel(error), true) }
  finally { busy.value = false; password.value = '' }
}
async function requestAdmission(retry?: RequestSpec) {
  if (busy.value || admissionWaiting.value) return
  const amountValue = admissionAmount.value ? chipNumber(admissionAmount.value) : undefined
  if (amountValue === null || amountValue === 0) { tell('请输入有效的整数筹码。', true); return }
  const spec = retry ?? write('POST', roomPath(lookup.value) + '/seats/' + admissionSeat.value + '/requests',
    amountValue === undefined ? {} : { amount: amountValue })
  busy.value = true
  admissionRetry.value = null
  try {
    const result = await api<Receipt>(spec)
    if (result.outcome === 'queued') {
      admissionWaiting.value = true
      tell('申请已排队。当前手结束后可检查入座结果。')
    } else if (result.outcome === 'rejected') {
      tell(errorLabel(result.code ?? 'VALIDATION_ERROR'), true)
    } else {
      await open()
    }
  } catch (error) {
    if (error instanceof ApiError && error.unknownResult) admissionRetry.value = spec
    if (error instanceof ApiError && error.status === 401) identity.expire()
    tell(errorLabel(error), true)
  } finally { busy.value = false }
}
async function checkAdmission() {
  try {
    await api(roomPath(lookup.value))
    admissionWaiting.value = false
    await open()
  } catch (error) {
    tell(error instanceof ApiError && error.status === 403 ? '入座仍待确认。' : errorLabel(error))
  }
}
async function request(spec: RequestSpec, label = '操作已应用') {
  if (!room.value || busy.value) return null
  const token = epoch
  const id = room.value.room_id
  busy.value = true
  uncertain.value = null
  try {
    const result = await api<Receipt>(spec)
    if (token !== epoch) return null
    if (result.outcome === 'queued') {
      tell('已受理，等待当前手结束。')
      if (spec.id && spec.path.endsWith('/buy-ins')) {
        retained.value[spec.id] = spec
        queued.value[spec.id] = '等待当前手结束'
        retain(id)
      }
    } else if (result.outcome === 'rejected') {
      tell(errorLabel(result.code ?? 'VALIDATION_ERROR'), true)
    } else {
      tell(label)
    }
    if (spec.id && result.outcome !== 'queued' && retained.value[spec.id]) {
      delete retained.value[spec.id]
      retain(id)
      queued.value[spec.id] = queuedLabel(result.outcome, errorLabel(result.code ?? 'VALIDATION_ERROR'))
    }
    void wallet()
    return result
  } catch (error) {
    if (token !== epoch) return null
    if (error instanceof ApiError && error.status === 401) identity.expire()
    if (error instanceof ApiError && error.unknownResult) uncertain.value = spec
    tell(errorLabel(error), true)
    channel?.sync(true)
    return null
  } finally { if (token === epoch) busy.value = false }
}
function mutate(method: string, resource: string, body: Json = {}, label?: string, version = true) {
  if (!room.value) return Promise.resolve(null)
  return request(write(method, roomPath(room.value.room_id) + resource,
    version ? { ...body, expected_version: room.value.state_version } : body), label)
}
function chooseSeat(number: number, replace: boolean) {
  seatRequest.value = { number, replace }
  amount.value = String(room.value?.config.default_buy_in ?? '')
}
function topUp() {
  seatRequest.value = 'topup'
  amount.value = ''
}
async function submitAmount() {
  const value = chipNumber(amount.value)
  const target = seatRequest.value
  if (!value || !target) { tell('请输入有效的整数筹码。', true); return }
  const result = target === 'topup' ? await mutate('POST', '/buy-ins', { amount: value })
    : await mutate('POST', '/seats/' + target.number + '/requests', { amount: value, replace_bot: target.replace })
  if (result) seatRequest.value = null
}
function socketCommand(type: string, payload: Json = {}, extra: Json = {}) {
  if (locked.value || !room.value) return
  if (channel?.submit(type, payload, { expected_version: room.value.state_version, ...extra })) awaiting.value = true
}
function action(type: Action, target?: number) {
  const hand = room.value?.hand
  if (!hand || hand.acting_player_id !== player.value || !hand.legal_actions?.types.includes(type) || !hand.turn_id) return
  socketCommand('game.action', target === undefined ? { action: type } : { action: type, target_round_total: target },
    { hand_id: hand.hand_id, turn_id: hand.turn_id })
}
function leaveRoom() {
  if (closed.value || !live.value) { void router.push('/'); return }
  leaveRequested.value = true
  socketCommand('room.leave.request')
}
async function loadBots() {
  const current = room.value
  if (!current?.viewer_is_owner || closed.value) return
  try {
    const result = await api<{ items: DirectoryBot[] }>(roomPath(current.room_id) + '/bots')
    if (room.value?.room_id === current.room_id) directory.value = result.items
  } catch (error) { tell(errorLabel(error), true) }
}
async function toggleManage() {
  manage.value = !manage.value
  if (manage.value) await loadBots()
}
async function addBot() {
  if (!selectedBot.value || botSeat.value === '') return
  await mutate('POST', '/bots', { player_id: selectedBot.value, seat_no: botSeat.value })
  selectedBot.value = ''
  botSeat.value = ''
  await loadBots()
}
async function fillBots() {
  const available = availableBots.value.filter(bot => bot.available)
  const seats = empty.value.slice(0, fillTotal.value)
  const done: string[] = []
  for (const [index, seat] of seats.entries()) {
    const bot = available[index]
    if (!bot) { done.push(seat + ' 号位：无可用机器人'); continue }
    const result = await mutate('POST', '/bots', { player_id: bot.player_id, seat_no: seat }, undefined, false)
    done.push(seat + ' 号位：' + (result?.outcome === 'queued' ? '已排队' : result ? '已添加' : message.value))
    if (uncertain.value) break
  }
  tell(done.join(' · '))
  await loadBots()
}
async function copy(kind: 'code' | 'link') {
  if (!room.value) return
  const value = kind === 'code' ? room.value.code : new URL(roomPath(room.value.code), location.origin).href
  try { await navigator.clipboard.writeText(value); tell(kind === 'code' ? '房间码已复制。' : '邀请链接已复制。') }
  catch { tell(value) }
}
</script>

<template>
  <div class="page-width room-page">
    <template v-if="room">
      <div class="room-heading">
        <div><RouterLink to="/" class="back-link">← 返回大厅</RouterLink>
          <h1>{{ room.type === 'normal' ? '普通房' : '练习房' }} <span class="room-code" :title="room.code">{{ room.code }}</span></h1>
        </div>
        <div class="room-share">
          <span class="connection pill" :class="{ online: live }" role="status"><i></i>{{ closed ? '房间已关闭' : labels[connection] }}</span>
          <button class="btn btn-quiet compact" @click="copy('code')">复制房间码</button>
          <button class="btn btn-outline compact" @click="copy('link')">邀请链接</button>
        </div>
      </div>
      <p v-if="room.closing && !closed" class="notice" role="status">房间将在当前手安全结束后关闭。</p>
      <div class="room-grid">
        <div class="table-column">
          <PokerTable :room="room" :player="player" :animate="meta?.animate ?? false" :ready="!locked && !room.closing" @seat="chooseSeat" />
          <section class="turn-panel panel" aria-label="行动区">
            <div class="section-heading">
              <div>
                <h2>{{ !live ? '等待连接' : room.hand?.paused ? '当前手牌已暂停' : room.hand?.acting_player_id === player ? '轮到你行动' : room.hand?.acting_player_id ? '等待其他玩家' : '牌桌操作' }}</h2>
                <p class="fine muted">{{ room.viewer_role === 'spectator' ? '旁观视角' : ownSeat?.ready ? '你已准备' : '入座后准备即可参与下一手' }}</p>
              </div>
              <span v-if="live && room.hand?.acting_player_id" class="turn-clock" aria-label="剩余行动时间">{{ Math.ceil(remaining / 1000) }} s</span>
              <button v-if="!live && !closed" class="btn btn-outline compact" @click="channel?.reconnect()">重新连接</button>
              <button v-else-if="awaiting && message && bad" class="btn btn-outline compact" @click="channel?.reconnect()">重试原行动</button>
            </div>
            <ActionBar v-if="room.hand && live" :hand="room.hand" :player="player" :waiting="locked" @action="action" />
            <div class="control-row">
              <button v-if="ownSeat?.status === 'occupied' && !room.closing" class="btn btn-outline compact" :disabled="locked" @click="mutate('POST', '/ready', { ready: !ownSeat.ready })">{{ ownSeat.ready ? '取消准备' : '准备' }}</button>
              <button v-if="ownSeat?.status === 'occupied' && !room.closing" class="btn btn-quiet compact" :disabled="locked" @click="topUp">{{ room.type === 'normal' ? '追加筹码' : '补充临时筹码' }}</button>
              <button v-if="solo && room.hand?.acting_player_id" class="btn btn-quiet compact" :disabled="locked || !!(room.hand.paused && !room.hand.pause_reasons.includes('manual'))"
                @click="socketCommand(room.hand.pause_reasons.includes('manual') ? 'room.resume.request' : 'room.pause.request')">{{ room.hand.pause_reasons.includes('manual') ? '恢复当前手' : '暂停当前手' }}</button>
              <button v-if="ownSeat?.status === 'occupied'" class="btn btn-quiet compact" :disabled="locked" @click="mutate('DELETE', '/seats/' + ownSeat.seat_no)">离桌</button>
              <button class="btn btn-quiet compact" :disabled="busy || awaiting" @click="leaveRoom">{{ !live ? '返回大厅' : '离开房间' }}</button>
            </div>
            <form v-if="seatRequest" class="inline-form" @submit.prevent="submitAmount">
              <label>{{ seatRequest === 'topup' ? '追加金额' : '入座 ' + seatRequest.number + ' 号位' }}<input v-model="amount" name="buy-amount" inputmode="numeric" pattern="[0-9]+" required></label>
              <span class="fine muted">{{ room.type === 'normal' ? '使用永久钱包' : '使用房间临时筹码' }}</span>
              <button class="btn btn-primary compact" :disabled="locked">确认{{ seatRequest === 'topup' ? '追加' : '入座' }}</button>
              <button class="btn btn-quiet compact" type="button" @click="seatRequest = null">取消</button>
            </form>
          </section>
          <div v-if="message" class="notice" :class="{ error: bad }" :role="bad ? 'alert' : 'status'">
            {{ message }} <button v-if="uncertain" class="btn btn-quiet compact" :disabled="busy" @click="request(uncertain)">重试原请求</button>
          </div>
          <ul v-if="Object.keys(queued).length" class="pending-list" aria-label="申请结果">
            <li v-for="(label, key) in queued" :key="key"><span>{{ label }}</span>
              <button v-if="retained[key] && live" class="btn btn-quiet compact" :disabled="busy" @click="request(retained[key])">查询原请求</button></li>
          </ul>
        </div>
        <aside class="panel room-side" aria-label="房间信息">
          <div class="section-heading"><h2>房间信息</h2><span class="pill">{{ room.seats.length }}/{{ room.config.max_seats }} 座</span></div>
          <dl class="room-details">
            <div><dt>盲注</dt><dd>{{ chips(room.config.small_blind) }} / {{ chips(room.config.big_blind) }}</dd></div>
            <div><dt>买入范围</dt><dd>{{ chips(room.config.min_buy_in) }}–{{ chips(room.config.max_buy_in) }}</dd></div>
            <div><dt>行动时间</dt><dd>{{ room.config.action_seconds }} 秒</dd></div>
            <div><dt>旁观</dt><dd>{{ room.config.allow_spectators ? '允许' : '关闭' }}</dd></div>
          </dl>
          <div v-if="!ownSeat && !closed" class="form-stack">
            <p v-if="empty.length" class="fine muted">选择牌桌上的空座即可申请入座。</p>
            <button v-for="bot in room.seats.filter(item => item.kind === 'bot')" :key="bot.player_id" class="btn btn-quiet compact" :disabled="locked" @click="chooseSeat(bot.seat_no, true)">申请替换 {{ bot.display_name }}</button>
          </div>
          <button v-if="room.viewer_is_owner && !closed" class="btn btn-outline manage-toggle" :aria-expanded="manage" @click="toggleManage">{{ manage ? '收起房主管理' : '房主管理' }}</button>
          <div v-if="manage && room.viewer_is_owner && !closed" class="owner-tools">
            <button class="btn btn-quiet" :disabled="locked" @click="mutate('PATCH', '', { pause_next_hand: !room.config.pause_next_hand }, '下一手设置已提交。')">{{ room.config.pause_next_hand ? '允许下一手' : '暂停下一手' }}</button>
            <RoomForm :key="JSON.stringify(room.config)" :mode="room.type" :config="room.config" :busy="locked" @submit="mutate('PATCH', '', $event, '房间设置已提交。')" />
            <section class="bot-tools" aria-label="机器人管理">
              <div class="section-heading"><h3>机器人</h3><button class="btn btn-quiet compact" :disabled="locked" @click="loadBots">刷新</button></div>
              <form class="form-stack" @submit.prevent="addBot">
                <label>按难度筛选<select v-model="difficulty" @change="selectedBot = ''"><option value="">全部</option><option value="easy">简单</option><option value="normal">普通</option><option value="hard">困难</option></select></label>
                <label>选择机器人<select v-model="selectedBot" name="bot" required><option value="" disabled>请选择</option><option v-for="bot in availableBots" :key="bot.player_id" :disabled="!bot.available" :value="bot.player_id">{{ bot.display_name }} · {{ difficultyLabels[bot.difficulty] ?? bot.difficulty }}{{ bot.available ? '' : ' · 不可用' }}</option></select></label>
                <label>目标座位<select v-model.number="botSeat" name="bot-seat" required><option value="" disabled>请选择</option><option v-for="seat in empty" :key="seat" :value="seat">{{ seat }} 号位</option></select></label>
                <button class="btn btn-outline compact" :disabled="locked || !selectedBot || !botSeat">添加机器人</button>
              </form>
              <form v-if="empty.length" class="inline-form" @submit.prevent="fillBots">
                <label>填充空座数<select v-model.number="fillTotal"><option v-for="count in empty.length" :key="count" :value="count">{{ count }}</option></select></label>
                <button class="btn btn-quiet compact" :disabled="locked">填充机器人</button>
              </form>
              <button v-for="bot in room.seats.filter(seat => seat.kind === 'bot')" :key="bot.player_id" class="btn btn-quiet compact"
                :disabled="locked || bot.status === 'pending_leave'" @click="mutate('DELETE', '/bots/' + encodeURIComponent(bot.player_id)).then(loadBots)">移除 {{ bot.display_name }}</button>
            </section>
            <button v-for="guest in room.seats.filter(seat => seat.player_id !== player && seat.kind !== 'bot')" :key="guest.player_id"
              class="btn btn-quiet compact" :disabled="locked || guest.status === 'pending_leave'"
              @click="mutate('DELETE', '/seats/' + guest.seat_no)">请离 {{ guest.display_name }}</button>
            <button class="btn btn-danger" :disabled="locked || room.closing" @click="mutate('POST', '/close')">安全关闭房间</button>
          </div>
        </aside>
      </div>
    </template>
    <section v-else class="panel room-entry">
      <RouterLink to="/" class="back-link">← 返回大厅</RouterLink>
      <h1>{{ joinNeeded ? '加入房间' : message ? '无法打开房间' : '正在读取房间' }}</h1>
      <form v-if="joinNeeded && admissionOnly" class="form-stack" @submit.prevent="requestAdmission()">
        <p class="muted">房主关闭了旁观。可通过房间授权先申请入座。</p>
        <label>选择座位<select v-model.number="admissionSeat"><option v-for="seat in 9" :key="seat" :value="seat">{{ seat }} 号位</option></select></label>
        <label>买入金额（可选）<input v-model="admissionAmount" inputmode="numeric" pattern="[0-9]+" placeholder="使用房间默认买入"></label>
        <button class="btn btn-primary" :disabled="busy || admissionWaiting || !!admissionRetry">申请入座</button>
        <button v-if="admissionRetry" class="btn btn-outline" type="button" :disabled="busy" @click="requestAdmission(admissionRetry)">重试原申请</button>
        <button v-if="admissionWaiting" class="btn btn-outline" type="button" @click="checkAdmission">检查入座结果</button>
      </form>
      <form v-else-if="joinNeeded" class="form-stack" @submit.prevent="join">
        <label>房间密码（如有）<input v-model="password" type="password" autocomplete="off"></label>
        <label class="checkbox"><input v-model="joinSpectator" type="checkbox">先旁观</label>
        <button class="btn btn-primary" :disabled="busy">加入房间</button>
      </form>
      <p v-if="message" class="notice error" role="alert">{{ message }}</p>
      <button v-if="message && !joinNeeded" class="btn btn-outline" @click="open">重新读取</button>
    </section>
  </div>
</template>
