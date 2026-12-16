<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api, ApiError, errorLabel, roomPath, write } from '../api/client'
import type { Json, RequestSpec } from '../api/client'
import { RoomChannel } from '../realtime/channel'
import type { Connection, Update } from '../realtime/channel'
import { snapshot } from '../realtime/projection'
import { useIdentity } from '../stores/identity'
import { chipNumber, chips, countdown, difficultyLabels, queuedLabel, windowRemaining } from '../utils/poker'
import { autoFillKey, botStrategies, isBotStrategy, loadBotPreference, orderedBots } from '../utils/botFill'
import type { BotStrategy } from '../utils/botFill'
import type { Action, DirectoryBot, Receipt, Room, TableAction } from '../types'
import { AudioService, EventCursor, audioPreference } from '../realtime/audio'
import { saveSettlementPreference, settlementPreference, useSettlementDetails } from '../realtime/settlement'
import { signedChips } from '../utils/handRecords'
import PokerTable from '../components/poker/PokerTable.vue'
import ActionBar from '../components/poker/ActionBar.vue'
import HandRecords from '../components/poker/HandRecords.vue'
import SettlementDialog from '../components/poker/SettlementDialog.vue'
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
const admission = ref<{ spec: RequestSpec; queued: boolean } | null>(null)
const admissionWaiting = computed(() => admission.value?.queued === true)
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
const fillMenu = ref(false)
const fillStrategy = ref(loadBotPreference())
const filling = ref(false)
const autoFill = ref<BotStrategy>()
const amount = ref('')
const seatRequest = ref<{ number: number; replace: boolean } | { generation: number; roomId: string; playerId: string } | null>(null)
const adding = computed(() => seatRequest.value !== null && 'generation' in seatRequest.value)
const leaveRequested = ref(false)
const now = ref(performance.now())
const sound = ref(audioPreference())
const audio = new AudioService(sound.value)
const unlockAudio = () => { void audio.unlock() }
watch(sound, value => { audio.set(value); unlockAudio() }, { deep: true })
let audioCursor = new EventCursor()
let soundedTurn = ''
const notifyHand = ref('')
const settlementMode = ref(settlementPreference())
watch(settlementMode, mode => saveSettlementPreference(mode))
const actionEffect = ref<{ hand: string; event: TableAction & { seq: number }; briefUntil: number }>()
let channel: RoomChannel | null = null
let epoch = 0
let lastWalletKey = ''
const timer = setInterval(() => { now.value = performance.now() }, 100)
watch(() => identity.current, (current, previous) => {
  if (current.kind === 'player' && previous.kind === 'player' && current.id === previous.id && current.session !== previous.session) {
    discardPrivate()
    channel?.reconnect()
  }
}, { flush: 'sync' })

const closed = computed(() => room.value?.status === 'closed' || room.value?.status === 'quarantined')
const live = computed(() => connection.value === 'live' && !closed.value)
const gameLocked = computed(() => !live.value || busy.value || awaiting.value
  || !!(uncertain.value && !uncertain.value.path.endsWith('/bots')))
const locked = computed(() => gameLocked.value || filling.value || !!uncertain.value)
const ownSeat = computed(() => room.value?.seats.find(item => item.player_id === player.value))
const { selected: checkingHand, detail: settlementDetail, problem: settlementProblem, latest: latestSettlement,
  expired: settlementExpired, open: showSettlement, close: closeSettlement } = useSettlementDetails(() => {
  if (!live.value || !room.value || !player.value) return null
  const seat = ownSeat.value
  return { room: room.value.room_id, player: player.value, seat: seat?.status === 'occupied' ? room.value.seat_generation ?? seat.seat_no : null,
    recentHands: room.value.recent_hands }
})
function sameSeat(target: { generation: number; roomId: string; playerId: string }) {
  return room.value?.room_id === target.roomId && player.value === target.playerId
    && ownSeat.value?.status === 'occupied' && room.value?.seat_generation === target.generation
}
watch([() => room.value?.seat_generation, () => ownSeat.value?.status], () => {
  const target = seatRequest.value
  if (target && 'generation' in target && !sameSeat(target)) seatRequest.value = null
})
const solo = computed(() => ownSeat.value?.status === 'occupied' && room.value?.seats.filter(item => item.kind !== 'bot').length === 1)
const empty = computed(() => Array.from({ length: room.value?.config.max_seats ?? 0 }, (_, i) => i + 1)
  .filter(index => !room.value?.seats.some(item => item.seat_no === index)))
const fillCapacity = computed(() => Math.max(0, empty.value.length - (ownSeat.value ? 0 : 1)))
watch([live, () => ownSeat.value?.status, () => room.value?.viewer_is_owner, () => room.value?.closing, autoFill, locked], () => {
  if (!room.value?.viewer_is_owner || room.value.closing || ownSeat.value?.status !== 'occupied' || locked.value || !autoFill.value) return
  const strategy = autoFill.value
  autoFill.value = undefined
  sessionStorage.removeItem(autoFillKey(player.value, room.value.room_id))
  if (fillCapacity.value > 0) void fillBots(fillCapacity.value, strategy, true)
})
const availableBots = computed(() => directory.value.filter(bot => !difficulty.value || bot.difficulty === difficulty.value))
const remaining = computed(() => {
  const hand = room.value?.hand
  const bot = room.value?.seats.some(seat => seat.player_id === hand?.acting_player_id && seat.kind === 'bot')
  return hand && meta.value ? countdown(hand, meta.value.serverTime, meta.value.receivedAt, now.value, bot) : 0
})
const observationRemaining = computed(() => {
  const hand = room.value?.hand
  return hand && meta.value ? windowRemaining(hand.action_available_in_ms, hand.paused, meta.value.receivedAt, now.value) : 0
})
const observing = computed(() => observationRemaining.value > 0)
const displayRemaining = computed(() => {
  const hand = room.value?.hand
  return hand && meta.value ? windowRemaining(hand.settlement_remaining_ms, hand.paused, meta.value.receivedAt, now.value) : 0
})
const recentAction = computed(() => {
  const effect = actionEffect.value
  return live.value && effect && effect.hand === room.value?.hand?.hand_id
    && (observing.value || now.value < effect.briefUntil) ? effect.event : undefined
})
const liveSettlementState = computed(() => {
  const hand = room.value?.hand
  let text: string
  let urgent = false
  const prefix = hand && hand.hand_id !== checkingHand.value ? '下一手已开始 · ' : ''
  if (!live.value) text = closed.value ? '房间已关闭' : '连接未确认，正在重新同步牌桌'
  else if (hand?.paused) text = prefix + (hand.pause_reasons.includes('disconnect') ? '断线保留中，牌桌暂停' : '牌桌已暂停')
  else if (hand?.end_reason) text = displayRemaining.value > 0 || observing.value ? '正在结算展示' : '等待下一手'
  else if (observing.value) text = prefix + '观察上一行动'
  else if (hand?.acting_player_id && hand.acting_player_id === player.value) {
    urgent = remaining.value > 0
    text = prefix + (urgent ? `轮到你行动，剩余 ${Math.ceil(remaining.value / 1000)} 秒` : '等待服务端确认行动期限')
  } else text = hand?.acting_player_id ? prefix + '等待其他玩家行动' : '等待玩家准备'
  return { text, urgent }
})
const personalResult = computed(() => {
  const current = room.value
  if (!live.value || !current?.hand?.end_reason || notifyHand.value !== current.hand.hand_id || displayRemaining.value <= 0) return undefined
  return current.recent_hands.find(item => item.hand_id === notifyHand.value)?.personal
})
const preparingNext = computed(() => room.value?.config.auto_next_hand && !room.value.config.pause_next_hand
  && !room.value?.closing && room.value.seats.filter(seat => seat.ready && seat.status === 'occupied' && (seat.stack ?? 0) > 0).length >= 2)
watch([live, observing, () => room.value?.hand?.turn_id, () => room.value?.hand?.paused], () => {
  const hand = room.value?.hand
  if (!live.value || observing.value || !hand?.turn_id || hand.paused || hand.acting_player_id !== player.value) return
  const key = hand.hand_id + ':' + hand.turn_id
  if (key !== soundedTurn) {
    soundedTurn = key
    audio.play('turn')
  }
})
const labels: Record<Connection, string> = {
  idle: '正在读取', ticket: '正在获取票据', opening: '正在连接',
  authenticating: '正在验证', syncing: '正在同步', live: '实时已连接', retrying: '连接恢复中', closed: '连接已关闭',
}

function tell(text: string, failure = false) { message.value = text; bad.value = failure }
function discardPrivate() {
  actionEffect.value = undefined
  if (!room.value?.hand) return
  const { hole_cards, legal_actions, ...publicHand } = room.value.hand
  room.value = { ...room.value, hand: publicHand, recent_hands: room.value.recent_hands.map(({ personal, ...item }) => item) }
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
function admissionKey() { return 'metpoker.admission:' + player.value + ':' + lookup.value }
function saveAdmission(value: typeof admission.value, key = admissionKey()) {
  admission.value = value
  if (value) sessionStorage.setItem(key, JSON.stringify(value))
  else sessionStorage.removeItem(key)
}
function restoreAdmission() {
  try {
    const saved = JSON.parse(sessionStorage.getItem(admissionKey()) ?? 'null') as typeof admission.value
    const path = roomPath(lookup.value) + '/seats/'
    return saved?.spec?.method === 'POST' && /^[a-f0-9-]{36}$/i.test(saved.spec.id ?? '')
      && saved.spec.path.startsWith(path) && /^[1-9]\/requests$/.test(saved.spec.path.slice(path.length)) ? saved : null
  } catch { return null }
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
  const hand = update.room.hand
  const previous = meta.value
  const fresh = update.animate && previous !== null && update.room.room_id === previous.room.room_id
    && update.room.state_version === previous.room.state_version + 1
  if (!fresh || actionEffect.value?.hand !== hand?.hand_id) actionEffect.value = undefined
  let settledNow = false
  if (hand) {
    const events = audioCursor.advance(hand.hand_id, update.room.hand_events, fresh)
    audio.events(events)
    if (!update.animate) soundedTurn = hand.hand_id + ':' + hand.turn_id
    const action = events.slice().reverse().find(event => event.type === 'action')
    if (action) {
      actionEffect.value = { hand: hand.hand_id, event: action,
        briefUntil: hand.action_available_in_ms > 0 ? 0 : update.receivedAt + 700 }
    }
    if (events.some(event => event.type === 'settled')) {
      settledNow = true
      notifyHand.value = hand.hand_id
    }
  }
  if (!update.animate || !hand?.end_reason) notifyHand.value = ''
  now.value = update.receivedAt
  meta.value = update
  room.value = update.room
  if (hand && settledNow
      && !checkingHand.value && settlementMode.value === 'detailed' && ownSeat.value?.status === 'occupied'
      && update.room.recent_hands.some(item => item.hand_id === hand.hand_id && item.personal)) {
    showSettlement(hand.hand_id)
  }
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
    const previous = identity.current
    try { await identity.refresh() } catch { /* Clear the private view while authorization is uncertain. */ }
    if (token !== epoch) return
    if (!player.value) { identity.expire(); return }
    if (leaveRequested.value) { await router.push('/'); return }
    const current = identity.current
    if (previous.kind === 'player' && current.kind === 'player' && previous.id === current.id && previous.session !== current.session) {
      return
    }
    tell('房间权限已失效，请返回大厅或重新加入。', true)
    return
  }
  tell(errorLabel(code), true)
}
async function open() {
  const token = ++epoch
  closeSettlement()
  actionEffect.value = undefined
  channel?.stop()
  channel = null
  connection.value = 'idle'
  room.value = null
  meta.value = null
  awaiting.value = false
  leaveRequested.value = false
  joinNeeded.value = false
  manage.value = false
  fillMenu.value = false
  filling.value = false
  autoFill.value = undefined
  seatRequest.value = null
  admission.value = null
  admissionRetry.value = null
  directory.value = []
  audioCursor = new EventCursor()
  soundedTurn = ''
  notifyHand.value = ''
  uncertain.value = null
  queued.value = {}
  retained.value = {}
  lastWalletKey = ''
  tell('')
  if (!player.value || !lookup.value) return
  if (admissionOnly.value && (admission.value = restoreAdmission())) {
    joinNeeded.value = true
    if (!await checkAdmission(false) || token !== epoch) return
  }
  try {
    const reply = await api<Room>(roomPath(lookup.value))
    if (token !== epoch) return
    const initial = snapshot(reply, reply.room_id, player.value)
    if (!initial) throw new ApiError('VALIDATION_ERROR')
    room.value = initial
    const preference = sessionStorage.getItem(autoFillKey(player.value, initial.room_id))
    if (isBotStrategy(preference)) autoFill.value = preference
    if (closed.value) { connection.value = 'closed'; return }
    restoreRequests(initial.room_id)
    localStorage.setItem('metpoker.recent-room', initial.room_id)
    channel = new RoomChannel(initial.room_id, player.value, {
      status: state => {
        if (token !== epoch) return
        if (state !== 'live') actionEffect.value = undefined
        connection.value = state
      },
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
onBeforeUnmount(() => { ++epoch; clearInterval(timer); channel?.stop(); audio.close() })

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
  const key = admissionKey()
  const token = epoch
  busy.value = true
  admissionRetry.value = null
  saveAdmission({ spec, queued: false }, key)
  try {
    const result = await api<Receipt>(spec)
    if (token !== epoch) return
    if (result.outcome === 'queued') {
      saveAdmission({ spec, queued: true }, key)
      tell('申请已排队。当前手结束后可检查入座结果。')
    } else {
      saveAdmission(null, key)
      if (result.outcome === 'rejected') tell(queuedLabel('rejected', errorLabel(result.code ?? 'VALIDATION_ERROR')), true)
      else await open()
    }
  } catch (error) {
    if (token !== epoch) return
    if (error instanceof ApiError && error.unknownResult) admissionRetry.value = spec
    else saveAdmission(null, key)
    if (error instanceof ApiError && error.status === 401) identity.expire()
    tell(errorLabel(error), true)
  } finally { busy.value = false }
}
async function checkAdmission(reopen = true) {
  const pending = admission.value
  if (!pending?.spec.id) return false
  const token = epoch
  const key = admissionKey()
  try {
    const receipt = await api<Receipt>(roomPath(lookup.value) + '/seat-requests/' + encodeURIComponent(pending.spec.id))
    if (token !== epoch) return false
    if (receipt.outcome === 'queued') {
      saveAdmission({ ...pending, queued: true }, key)
      tell('申请已排队，等待当前手结束。')
      return false
    }
    saveAdmission(null, key)
    if (receipt.outcome === 'rejected') {
      tell(queuedLabel('rejected', errorLabel(receipt.code ?? 'VALIDATION_ERROR')), true)
      return false
    }
    if (reopen) await open()
    return true
  } catch (error) {
    if (token !== epoch) return false
    if (error instanceof ApiError && error.status === 401) identity.expire()
    if (error instanceof ApiError && error.status === 404) {
      if (pending.queued) saveAdmission(null, key)
      else admissionRetry.value = pending.spec
    }
    tell(errorLabel(error), true)
    return false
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
  const generation = room.value?.seat_generation
  if (!room.value || !generation || ownSeat.value?.status !== 'occupied') return
  seatRequest.value = { generation, roomId: room.value.room_id, playerId: player.value }
  amount.value = ''
}
async function submitAmount() {
  const value = chipNumber(amount.value)
  const target = seatRequest.value
  if (!value || !target) { tell('请输入有效的整数筹码。', true); return }
  if (locked.value) return
  if ('generation' in target && !sameSeat(target)) { seatRequest.value = null; return }
  const result = 'generation' in target ? await mutate('POST', '/buy-ins', { amount: value, expected_seat_generation: target.generation })
    : await mutate('POST', '/seats/' + target.number + '/requests', { amount: value, replace_bot: target.replace })
  if (result && seatRequest.value === target) seatRequest.value = null
}
function socketCommand(type: string, payload: Json = {}, extra: Json = {}) {
  if ((type === 'game.action' ? gameLocked.value : locked.value) || !room.value) return
  if (channel?.submit(type, payload, { expected_version: room.value.state_version, ...extra })) awaiting.value = true
}
function action(type: Action, target?: number) {
  const hand = room.value?.hand
  if (!hand || observing.value || hand.paused || hand.acting_player_id !== player.value || !hand.legal_actions?.types.includes(type) || !hand.turn_id) return
  socketCommand('game.action', { action: type, timer_generation: hand.timer_generation, ...(target === undefined ? {} : { target_round_total: target }) },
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
async function fillBots(count: number, strategy = fillStrategy.value, automatic = false) {
  const current = room.value
  if (!current?.viewer_is_owner || current.closing || locked.value) return
  const token = epoch
  const seats = empty.value.slice(0, Math.min(count, fillCapacity.value))
  if (!seats.length) return
  filling.value = true
  fillMenu.value = false
  localStorage.setItem('metpoker.bot-strategy', strategy)
  let applied = 0
  let queuedCount = 0
  let unknown = 0
  let failure = ''
  try {
    const url = roomPath(current.room_id) + '/bots'
    const list = await api<{ items: DirectoryBot[] }>(url)
    const candidates = orderedBots(list.items, strategy)
    for (const seat of seats) {
      if (token !== epoch) return
      if (!room.value?.viewer_is_owner || room.value.closing || connection.value !== 'live') {
        failure = '房间状态已变化，填充提前结束。'
        break
      }
      if (room.value.seats.some(item => item.seat_no === seat)) continue
      for (let bot = candidates.shift(); bot; bot = candidates.shift()) {
        const spec = write('POST', url, { player_id: bot.player_id, seat_no: seat })
        try {
          const result = await api<Receipt>(spec)
          if (result.outcome === 'queued') ++queuedCount
          else if (result.outcome === 'applied') ++applied
          break
        } catch (error) {
          if (token !== epoch) return
          if (error instanceof ApiError && error.unknownResult) {
            uncertain.value = spec
            ++unknown
            break
          }
          if (error instanceof ApiError && error.code === 'INSUFFICIENT_WALLET_BALANCE') continue
          if (error instanceof ApiError && ['FORBIDDEN', 'ROOM_STATE_CONFLICT'].includes(error.code)) {
            const refreshed = await api<Room>(roomPath(current.room_id))
            if (!refreshed.viewer_is_owner || refreshed.closing || refreshed.seats.some(item => item.seat_no === seat)) break
            continue
          }
          throw error
        }
      }
      if (unknown) break
    }
    if (token !== epoch) return
    if (manage.value) await loadBots()
  } catch (error) {
    if (token !== epoch) return
    if (error instanceof ApiError && error.status === 401) identity.expire()
    failure = errorLabel(error)
  } finally {
    if (token === epoch) {
      filling.value = false
      const failed = seats.length - applied - queuedCount - unknown
      tell(`机器人填充：入座 ${applied} · 排队 ${queuedCount} · 未填充 ${failed}`
        + (unknown ? ` · 待确认 ${unknown}` : '') + '。' + (failure || (automatic ? '请准备开始。' : '')),
      failed > 0 || unknown > 0 || !!failure)
    }
  }
}
async function copy(kind: 'code' | 'link') {
  if (!room.value) return
  const value = kind === 'code' ? room.value.code : new URL(roomPath(room.value.code), location.origin).href
  try { await navigator.clipboard.writeText(value); tell(kind === 'code' ? '房间码已复制。' : '邀请链接已复制。') }
  catch { tell(value) }
}
</script>

<template>
  <div class="page-width room-page" @pointerdown.capture="unlockAudio" @keydown.capture="unlockAudio">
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
          <div v-if="personalResult" class="table-result" role="status" aria-label="本手个人结果">
            <strong>{{ personalResult.net_game_profit > 0 ? '本手净盈利' : personalResult.net_game_profit < 0 ? '本手净亏损' : '本手持平' }} {{ signedChips(personalResult.net_game_profit) }}</strong>
            <span>底池奖励 {{ chips(personalResult.pot_awarded) }}</span>
            <span class="fine muted">{{ room.hand?.paused ? '已暂停' : preparingNext ? '下一手最早 ' + Math.ceil(Math.max(displayRemaining, observationRemaining) / 1000) + ' 秒后' : '等待准备' }}</span>
          </div>
          <PokerTable :room="room" :player="player" :animate="meta?.animate ?? false" :observing="observing" :live="live" :settling="observing || displayRemaining > 0"
            :remaining="remaining" :recent-action="recentAction" :ready="!locked && !room.closing" @seat="chooseSeat" />
          <section class="turn-panel panel" aria-label="行动区" tabindex="-1">
            <div class="section-heading">
              <div>
                <h2>{{ !live ? '等待连接' : room.hand?.paused ? '牌桌已暂停' : observing ? '观察上一行动' : room.hand?.acting_player_id === player ? '轮到你行动' : room.hand?.acting_player_id ? '等待其他玩家' : '牌桌操作' }}</h2>
                <p class="fine muted">{{ room.viewer_role === 'spectator' ? '旁观视角' : ownSeat?.ready ? '你已准备' : '入座后准备即可参与下一手' }}</p>
              </div>
              <span v-if="live && room.hand?.acting_player_id && !room.hand.paused" class="turn-clock"
                aria-label="剩余行动时间" :title="observing ? '行动时间尚未开始' : undefined">{{ Math.ceil(remaining / 1000) }} s</span>
              <button v-if="!live && !closed" class="btn btn-outline compact" @click="channel?.reconnect()">重新连接</button>
              <button v-else-if="awaiting && message && bad" class="btn btn-outline compact" @click="channel?.reconnect()">重试原行动</button>
            </div>
            <ActionBar v-if="room.hand && live" :hand="room.hand" :player="player" :waiting="gameLocked || observing" @action="action" />
            <div class="control-row">
              <button v-if="ownSeat?.status === 'occupied' && !room.closing" class="btn btn-outline compact" :disabled="locked" @click="mutate('POST', '/ready', { ready: !ownSeat.ready })">{{ ownSeat.ready ? '取消准备' : '准备' }}</button>
              <button v-if="ownSeat?.status === 'occupied' && !room.closing" class="btn btn-quiet compact" :disabled="locked" @click="topUp">{{ room.type === 'normal' ? '追加筹码' : '补充临时筹码' }}</button>
              <button v-if="solo && room.hand && (room.hand.acting_player_id || observing || displayRemaining > 0)" class="btn btn-quiet compact" :disabled="locked || room.closing || !!(room.hand.paused && !room.hand.pause_reasons.includes('manual'))"
                @click="socketCommand(room.hand.pause_reasons.includes('manual') ? 'room.resume.request' : 'room.pause.request')">{{ room.hand.pause_reasons.includes('manual') ? '恢复当前手' : '暂停当前手' }}</button>
              <button v-if="ownSeat?.status === 'occupied'" class="btn btn-quiet compact" :disabled="locked" @click="mutate('DELETE', '/seats/' + ownSeat.seat_no)">离桌</button>
              <button v-if="room.viewer_is_owner && fillCapacity && !room.closing" class="btn btn-outline compact" :disabled="locked" :aria-expanded="fillMenu" @click="fillMenu = !fillMenu">填满机器人</button>
              <button class="btn btn-quiet compact" :disabled="busy || awaiting" @click="leaveRoom">{{ !live ? '返回大厅' : '离开房间' }}</button>
            </div>
            <p v-if="autoFill && !ownSeat" class="fine muted">确认入座后，将{{ botStrategies[autoFill] }}其余空座。</p>
            <form v-if="fillMenu && room.viewer_is_owner && fillCapacity" class="inline-form" @submit.prevent="fillBots(fillCapacity)">
              <label>难度策略<select v-model="fillStrategy"><option v-for="(label, value) in botStrategies" :key="value" :value="value">{{ label }}</option></select></label>
              <button class="btn btn-primary compact" :disabled="locked">填充 {{ fillCapacity }} 个空座</button>
            </form>
            <form v-if="seatRequest" class="inline-form" @submit.prevent="submitAmount">
              <label>{{ 'number' in seatRequest ? '入座 ' + seatRequest.number + ' 号位' : '追加金额' }}<input v-model="amount" name="buy-amount" inputmode="numeric" pattern="[0-9]+" required></label>
              <span class="fine muted">{{ room.type === 'normal' ? '使用永久钱包' : '使用房间临时筹码' }}</span>
              <button class="btn btn-primary compact" :disabled="locked">确认{{ adding ? '追加' : '入座' }}</button>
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
          <HandRecords :room="room" @detail="showSettlement" />
          <label class="settlement-preference">手牌结算展示方式<select v-model="settlementMode">
            <option value="detailed">详细结算弹窗</option><option value="simple">简洁结算面板</option>
          </select></label>
          <div class="game-audio">
            <label class="checkbox"><input v-model="sound.enabled" type="checkbox">游戏音效</label>
            <label>音量 {{ sound.volume }}% <input v-model.number="sound.volume" type="range" min="0" max="100" aria-label="游戏音量" :disabled="!sound.enabled"></label>
          </div>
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
              <form v-if="fillCapacity" class="inline-form" @submit.prevent="fillBots(fillTotal)">
                <label>填充空座数<select v-model.number="fillTotal"><option v-for="count in fillCapacity" :key="count" :value="count">{{ count }}</option></select></label>
                <label>填充策略<select v-model="fillStrategy"><option v-for="(label, value) in botStrategies" :key="value" :value="value">{{ label }}</option></select></label>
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
        <button v-if="admission" class="btn btn-outline" type="button" @click="checkAdmission()">检查入座结果</button>
      </form>
      <form v-else-if="joinNeeded" class="form-stack" @submit.prevent="join">
        <label>房间密码（如有）<input v-model="password" type="password" autocomplete="off"></label>
        <label class="checkbox"><input v-model="joinSpectator" type="checkbox">先旁观</label>
        <button class="btn btn-primary" :disabled="busy">加入房间</button>
      </form>
      <p v-if="message" class="notice error" role="alert">{{ message }}</p>
      <button v-if="message && !joinNeeded" class="btn btn-outline" @click="open">重新读取</button>
    </section>
    <SettlementDialog v-if="checkingHand" :hand-id="checkingHand" :detail="settlementDetail" :problem="settlementProblem"
      :live="live" :live-state="liveSettlementState" :latest="latestSettlement" :expired="settlementExpired"
      @close="closeSettlement" @latest="showSettlement" />
  </div>
</template>
