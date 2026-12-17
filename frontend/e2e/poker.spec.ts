import { expect, test } from '@playwright/test'
import type { Browser, Page, WebSocketRoute } from '@playwright/test'
import { randomBytes, randomUUID } from 'node:crypto'
import { readFileSync } from 'node:fs'
import { execFileSync } from 'node:child_process'
import { basename, dirname, join as pathJoin } from 'node:path'
import type { Room, SettlementDetail } from '../src/types'
import { statePath } from './teardown'

const state = () => JSON.parse(readFileSync(statePath(), 'utf8')) as { origin: string; username: string; password: string; stop: string }
const endpoint = (id: string) => '/rooms/' + id
type User = { username: string; password: string; name?: string; account?: string; player?: string }
type Command = Record<string, unknown>
const faults = new WeakMap<Page, string[]>()

async function pageFor(browser: Browser, user?: User, defaultSettlement = false) {
  const context = await browser.newContext({ baseURL: state().origin, viewport: { width: 1440, height: 900 } })
  const page = await context.newPage()
  const errors: string[] = []
  page.on('pageerror', error => errors.push(error.message))
  faults.set(page, errors)
  if (!defaultSettlement) await page.addInitScript(() => localStorage.setItem('metpoker.settlement-mode', 'simple'))
  await page.addInitScript(() => {
    const connections: WebSocket[] = []
    Object.defineProperty(window, '__testSockets', { value: connections })
    const Original = window.WebSocket
    window.WebSocket = class extends Original {
      constructor(url: string | URL, protocols?: string | string[]) {
        super(url, protocols)
        connections.push(this)
      }
    }
  })
  await page.goto('/login')
  if (user) await login(page, user)
  return page
}
async function login(page: Page, user: User) {
  async function submit() {
    await page.getByLabel('用户名').fill(user.username)
    await page.getByLabel('密码', { exact: true }).fill(user.password)
    const receipt = page.waitForResponse(response => response.url().endsWith('/api/v1/auth/login') && response.request().method() === 'POST')
    await page.getByRole('button', { name: '登录', exact: true }).last().click()
    return receipt
  }
  let response = await submit()
  if (response.status() === 429) {
    const seconds = Number(response.headers()['retry-after'])
    expect(seconds).toBeGreaterThan(0)
    expect(seconds).toBeLessThanOrEqual(60)
    await new Promise(resolve => setTimeout(resolve, seconds * 1000 + 100))
    response = await submit()
  }
  expect(response.status()).toBe(200)
  await expect(page.getByRole('heading', { name: '游戏大厅' })).toBeVisible()
}
async function call<T = Record<string, unknown>>(page: Page, path: string, method = 'GET', body?: Record<string, unknown>,
  options: { id?: string; preauth?: boolean; status?: number } = {}) {
  const context = page.context()
  const url = state().origin + '/api/v1' + path
  const headers: Record<string, string> = { Origin: state().origin }
  if (method !== 'GET') {
    const csrf = options.preauth ? 'metpoker_preauth_csrf' : 'metpoker_csrf'
    let cookie = (await context.cookies()).find(item => item.name === csrf)
    if (!cookie) {
      await page.request.get(state().origin + '/api/v1/auth/csrf')
      cookie = (await context.cookies()).find(item => item.name === csrf)
    }
    headers['X-CSRF-Token'] = cookie?.value ?? ''
    headers['X-Request-ID'] = options.id ?? randomUUID()
  }
  const response = await page.request.fetch(url, { method, headers, data: method === 'GET' ? undefined : body ?? {} })
  const result = await response.json()
  if (options.status) expect(response.status(), method + ' ' + path).toBe(options.status)
  else expect(response.ok(), method + ' ' + path + ' ' + (result.error?.code ?? '')).toBeTruthy()
  return result.data as T
}
async function userFrom(admin: Page, issued?: string) {
  const invitation_code = issued ?? (await call<{ invitation_code: string }>(admin, '/admin/invitations', 'POST')).invitation_code
  const name = 'Friend ' + randomBytes(2).toString('hex')
  const username = 'player_' + randomBytes(5).toString('hex')
  const password = randomBytes(18).toString('hex')
  const { account_id, player_id } = await call<{ account_id: string; player_id: string }>(admin,
    '/registrations', 'POST', { username, password, display_name: name, invitation_code }, { preauth: true })
  return { username, password, name, account: account_id, player: player_id }
}
async function openRoom(page: Page, id: string) {
  await page.goto(endpoint(id))
  await expect(page.getByText('实时已连接')).toBeVisible()
}
async function create(page: Page, type = 'normal', configure: Record<string, unknown> = {}) {
  const { room_id } = await call<{ room_id: string }>(page, '/rooms', 'POST', { type, auto_next_hand: false, action_seconds: 50, ...configure })
  await openRoom(page, room_id)
  return room_id
}
const room = (page: Page, id: string) => call<Room>(page, endpoint(id))
type SnapshotFrame = { type: 'room.snapshot'; room_id: string; server_time: string; payload: Room }
async function holdRoomSnapshots(page: Page) {
  let socket: WebSocketRoute
  const gate = {
    hold: false,
    latest: undefined as SnapshotFrame | undefined,
    send: (frame: SnapshotFrame | { type: string }) => socket.send(JSON.stringify(frame)),
  }
  await page.routeWebSocket('**/ws', client => {
    socket = client
    const server = client.connectToServer()
    server.onMessage(message => {
      const data = JSON.parse(String(message))
      if (data.type === 'room.snapshot') {
        gate.latest = data as SnapshotFrame
        if (gate.hold) return
      }
      client.send(message)
    })
  })
  return gate
}
const authWallet = (page: Page) => call<{ wallet: { balance: number; escrow_balance: number; total_assets: number } }>(page, '/players/me')
async function join(page: Page, roomId: string, spectator = true) {
  await call(page, endpoint(roomId) + '/join', 'POST', { spectator })
  await openRoom(page, roomId)
}
async function buy(page: Page, id: string, seat: number, amount = 5000) {
  await call(page, endpoint(id) + '/seats/' + seat + '/requests', 'POST', { amount })
  await expect.poll(async () => (await room(page, id)).viewer_role).toBe('seated')
}
async function ready(page: Page, id: string) {
  await call(page, endpoint(id) + '/ready', 'POST', { ready: true })
}
async function addBot(page: Page, id: string, seat: number, amount = 5000) {
  const directory = await call<{ items: { player_id: string; available: boolean }[] }>(page, endpoint(id) + '/bots')
  const selection = directory.items.find(bot => bot.available)
  expect(selection).toBeTruthy()
  await call(page, endpoint(id) + '/bots', 'POST', { seat_no: seat, player_id: selection!.player_id, amount })
}
async function openPlay(page: Page, id: string) {
  await call(page, endpoint(id), 'PATCH', { pause_next_hand: false })
  await expect.poll(async () => (await room(page, id)).status, { timeout: 9_000 }).toBe('active')
}
async function cleanup(page: Page, id: string) {
  await call(page, endpoint(id) + '/close', 'POST')
  await expect.poll(async () => (await room(page, id)).status, { timeout: 25_000 }).toBe('closed')
}
async function clickAction(page: Page, names: RegExp[]) {
  for (const name of names) {
    const button = page.getByRole('button', { name }).first()
    if (await button.count() && await button.isEnabled()) {
      await button.click()
      return true
    }
  }
  return false
}
async function resolveHand(owner: Page, id: string, actors: Page[], names = [/^过牌$/, /^跟注 /, /^弃牌$/]) {
  const deadline = Date.now() + 45_000
  while (Date.now() < deadline) {
    const state = await room(owner, id)
    if (state.hand?.phase === 'SETTLED') return state.hand
    for (const actor of actors) {
      if (await clickAction(actor, names)) break
    }
    await new Promise(done => setTimeout(done, 260))
  }
  throw new Error('The authoritative hand did not settle.')
}
async function guest(browser: Browser, name: string, defaultSettlement = false) {
  const page = await pageFor(browser, undefined, defaultSettlement)
  await page.getByRole('button', { name: '游客', exact: true }).click()
  await page.getByLabel('昵称').fill(name)
  const enter = page.getByRole('button', { name: '以游客进入' })
  const issued = page.waitForResponse(response => response.url().endsWith('/api/v1/guest-sessions') && response.request().method() === 'POST')
  await enter.click()
  const response = await issued
  if (response.status() === 429) {
    const seconds = Number(response.headers()['retry-after'])
    expect(seconds).toBeGreaterThan(0)
    expect(seconds).toBeLessThanOrEqual(60)
    await new Promise(resolve => setTimeout(resolve, seconds * 1000 + 100))
    await enter.click()
  }
  await expect(page.getByRole('heading', { name: '游戏大厅' })).toBeVisible()
  return page
}
async function browserCreate(page: Page, type: '普通房' | '练习房') {
  await page.getByRole('button', { name: '创建' + type, exact: true }).click()
  await page.getByLabel('自动下一手').uncheck()
  await page.getByRole('button', { name: '创建并进入房间' }).click()
  await expect(page.getByText('实时已连接')).toBeVisible()
  return page.url().split('/').at(-1)!
}

test('普通房真人与机器人完成一手并返还，原买入和原动作可重放', async ({ browser }) => {
  const owner = await pageFor(browser, state())
  const initial = (await authWallet(owner)).wallet
  const ownerId = (await call<{ player_id: string }>(owner, '/players/me')).player_id
  const id = await browserCreate(owner, '普通房')
  const replayId = randomUUID()
  const body = { amount: 5000 }
  const first = await call(owner, endpoint(id) + '/seats/1/requests', 'POST', body, { id: replayId })
  expect(await call(owner, endpoint(id) + '/seats/1/requests', 'POST', body, { id: replayId })).toEqual(first)
  expect((await authWallet(owner)).wallet.balance).toBe(initial.balance - 5000)
  await owner.getByRole('button', { name: '房主管理' }).click()
  await expect(owner.locator('select[name=bot] option')).not.toHaveCount(1)
  await owner.locator('select[name=bot]').selectOption({ index: 1 })
  await owner.getByLabel('目标座位').selectOption('2')
  await owner.getByRole('button', { name: '添加机器人', exact: true }).click()
  await expect.poll(async () => (await room(owner, id)).seats.length).toBe(2)
  let command: Command | undefined
  owner.on('websocket', socket => socket.on('framesent', event => {
    const frame = JSON.parse(String(event.payload))
    if (frame.type === 'game.action') command ??= frame
  }))
  await owner.reload()
  await expect(owner.getByText('实时已连接')).toBeVisible()
  await owner.getByRole('button', { name: '准备', exact: true }).click()
  let finished = await resolveHand(owner, id, [owner])
  if (!command) {
    // A bot can fold as the first actor. The next heads-up button rotates to the human.
    const prior = finished.hand_id
    await expect.poll(async () => (await room(owner, id)).seats.find(seat => seat.player_id === ownerId)?.ready).toBe(false)
    await owner.getByRole('button', { name: '准备', exact: true }).click()
    await expect.poll(async () => (await room(owner, id)).hand?.hand_id).not.toBe(prior)
    finished = await resolveHand(owner, id, [owner])
  }
  expect(finished.pot_awards.length).toBeGreaterThan(0)
  await expect(owner.getByRole('heading', { name: '本手结算' })).toBeVisible()
  expect(command).toBeTruthy()
  const ticket = (await call<{ ticket: string }>(owner, endpoint(id) + '/ws-tickets', 'POST')).ticket
  const old = await owner.evaluate(({ id, ticket, command }) => new Promise<Record<string, unknown>>((done, fail) => {
    const socket = new WebSocket(location.origin.replace(/^http/, 'ws') + '/ws')
    const limit = setTimeout(() => { socket.close(); fail(new Error('No replay acknowledgement')) }, 4000)
    socket.onopen = () => socket.send(JSON.stringify({ type: 'session.authenticate', room_id: id, payload: { ticket } }))
    socket.onmessage = event => {
      const frame = JSON.parse(event.data)
      if (frame.type === 'room.snapshot') socket.send(JSON.stringify(command))
      if (frame.request_id === command?.request_id) { clearTimeout(limit); socket.close(); done(frame) }
    }
  }), { id, ticket, command })
  expect(old.type).toBe('game.action.accepted')
  expect((await room(owner, id)).hand?.pot_awards).toEqual(finished.pot_awards)
  await owner.getByRole('button', { name: '离桌', exact: true }).click()
  await expect.poll(async () => (await authWallet(owner)).wallet.escrow_balance).toBe(0)
  const player = finished.players.find(item => item.player_id === ownerId)!
  const after = (await authWallet(owner)).wallet
  expect(after.total_assets).toBe(after.balance)
  expect(after.balance).toBe(initial.balance - 5000 + player.stack)
  expect(faults.get(owner)).toEqual([])
  await owner.context().close()
})

test('游客刷新后保留练习身份，单真人暂停恢复并补充临时筹码', async ({ browser }) => {
  const owner = await guest(browser, 'Club Visitor')
  await expect(owner.getByRole('button', { name: '创建普通房' })).toBeDisabled()
  const id = await browserCreate(owner, '练习房')
  await owner.getByRole('button', { name: '入座 1 号位' }).click()
  await owner.locator('input[name=buy-amount]').fill('2000')
  await owner.getByRole('button', { name: '确认入座' }).click()
  await expect.poll(async () => (await room(owner, id)).viewer_role).toBe('seated')
  await addBot(owner, id, 2)
  await ready(owner, id)
  await expect(owner.getByRole('button', { name: '暂停当前手' })).toBeVisible()
  await owner.getByRole('button', { name: '暂停当前手' }).click()
  await expect.poll(async () => (await room(owner, id)).hand?.paused).toBe(true)
  const handId = (await room(owner, id)).hand?.hand_id
  await owner.reload()
  await expect(owner.getByText('实时已连接')).toBeVisible()
  expect((await room(owner, id)).hand?.hand_id).toBe(handId)
  await owner.getByRole('button', { name: '恢复当前手' }).click()
  await expect.poll(async () => (await room(owner, id)).hand?.paused).toBe(false)
  const finished = await resolveHand(owner, id, [owner])
  const guestId = (await call<{ player_id: string }>(owner, '/guest-sessions/me')).player_id
  const stack = finished.players.find(item => item.player_id === guestId)!.stack
  await owner.getByRole('button', { name: '补充临时筹码' }).click()
  await owner.locator('input[name=buy-amount]').fill('1000')
  await owner.getByRole('button', { name: '确认追加' }).click()
  await expect.poll(async () => (await room(owner, id)).seats.find(item => item.player_id === guestId)?.stack).toBe(stack + 1000)
  await call(owner, '/players/me', 'GET', undefined, { status: 403 })
  await owner.getByRole('button', { name: '离桌', exact: true }).click()
  await expect.poll(async () => (await room(owner, id)).status).toBe('closed')
  await expect(owner.getByText('房间已关闭')).toBeVisible()
  expect(faults.get(owner)).toEqual([])
  await owner.context().close()
})

test('真人与机器人混合，旁观隔离、重连和排队追加离座终态', async ({ browser }) => {
  const fixtureAdmin = await pageFor(browser, state())
  const admin = await pageFor(browser, await userFrom(fixtureAdmin))
  const peer = await pageFor(browser, await userFrom(fixtureAdmin))
  const watchUser = await userFrom(fixtureAdmin)
  const spectator = await pageFor(browser, watchUser)
  const id = await create(admin, 'normal', { pause_next_hand: true })
  await join(peer, id)
  const frames: Record<string, unknown>[] = []
  spectator.on('websocket', socket => socket.on('framereceived', frame => { frames.push(JSON.parse(String(frame.payload))) }))
  await join(spectator, id)
  await buy(admin, id, 1)
  await buy(peer, id, 2)
  await addBot(admin, id, 3)
  await ready(admin, id)
  await ready(peer, id)
  await openPlay(admin, id)
  await expect.poll(async () => (await room(admin, id)).hand?.players.length).toBe(3)
  await expect(admin.locator('.seat-holding .card-face')).toHaveCount(2)
  await expect(peer.locator('.seat-holding .card-face')).toHaveCount(2)
  await expect(spectator.locator('.seat-holding .card-face')).toHaveCount(0)
  expect(frames.every(frame => !JSON.stringify(frame).includes('hole_cards'))).toBe(true)
  await expect(admin.getByRole('button', { name: '暂停当前手' })).toHaveCount(0)
  await call(admin, endpoint(id) + '/pause', 'POST', { reason: 'Fixture' }, { status: 403 })
  const handId = (await room(admin, id)).hand?.hand_id
  await peer.evaluate(() => (window as unknown as { __testSockets: WebSocket[] }).__testSockets.at(-1)?.close())
  await expect(peer.getByText('实时已连接')).toBeVisible()
  expect((await room(admin, id)).hand?.hand_id).toBe(handId)
  const buyId = randomUUID()
  const amount = { amount: 2000 }
  expect((await call(peer, endpoint(id) + '/buy-ins', 'POST', amount, { id: buyId })).outcome).toBe('queued')
  await peer.getByRole('button', { name: '离桌', exact: true }).click()
  await resolveHand(admin, id, [admin, peer])
  await expect.poll(async () => (await room(peer, id)).viewer_role).toBe('spectator')
  const result = await call(peer, endpoint(id) + '/buy-ins', 'POST', amount, { id: buyId })
  expect(result).toMatchObject({ outcome: 'rejected', code: 'SEAT_ADMISSION_CHANGED' })
  await expect(peer.getByText(/申请已拒绝.*原入座已失效/)).toBeVisible()
  expect((await authWallet(peer)).wallet.escrow_balance).toBe(0)
  await spectator.getByRole('button', { name: '入座 4 号位' }).click()
  await spectator.getByRole('button', { name: '确认入座' }).click()
  await expect.poll(async () => (await room(spectator, id)).viewer_role).toBe('seated')
  await expect(spectator.locator('[data-seat-number="4"] .seat-holding .card-face')).toHaveCount(0)
  await call(admin, endpoint(id), 'PATCH', { pause_next_hand: true, action_seconds: 3 })
  await ready(admin, id)
  await ready(spectator, id)
  await openPlay(admin, id)
  await expect(spectator.locator('[data-seat-number="4"] .seat-holding .card-face')).toHaveCount(2)
  await call(spectator, '/auth/logout', 'POST')
  await expect(spectator.getByRole('heading', { name: '登录' })).toBeVisible({ timeout: 9000 })
  await expect(spectator.locator('.seat-holding')).toHaveCount(0)
  expect(faults.get(admin)).toEqual([])
  expect(faults.get(peer)).toEqual([])
  expect(faults.get(spectator)).toEqual([])
  await resolveHand(admin, id, [admin], [/^弃牌$/, /^过牌$/])
  await cleanup(admin, id)
  await Promise.all([fixtureAdmin, admin, peer, spectator].map(page => page.context().close()))
})

test('真实三人全押在浏览器显示主池、边池和最终栈', async ({ browser }) => {
  const admin = await pageFor(browser, state())
  const owner = await pageFor(browser, await userFrom(admin))
  const second = await pageFor(browser, await userFrom(admin))
  const third = await pageFor(browser, await userFrom(admin))
  const id = await create(owner, 'normal', { pause_next_hand: true })
  await join(second, id)
  await join(third, id)
  const pages = [owner, second, third]
  for (const [index, page] of pages.entries()) {
    await buy(page, id, index + 1, [2000, 4000, 6000][index])
    await ready(page, id)
  }
  await openPlay(owner, id)
  const result = await resolveHand(owner, id, pages, [/^全押$/, /^跟注 /, /^过牌$/])
  expect(result.pot_awards.map(pot => pot.amount)).toEqual([6000, 4000])
  expect(result.players.reduce((sum, player) => sum + player.stack, 0)).toBe(12000)
  await expect(owner.getByText('主池 · 6,000')).toBeVisible()
  await expect(owner.getByText('边池 1 · 4,000')).toBeVisible()
  await owner.getByText('游戏记录', { exact: true }).click()
  await owner.getByRole('button', { name: /查看手牌 .* 详情/ }).click()
  const detail = owner.getByRole('dialog', { name: '详细结算' })
  await expect(detail.getByLabel('底池与个人筹码')).toContainText('边池 1 · 4,000')
  await expect(detail.getByLabel('本手公共牌').locator('.card-face')).toHaveCount(5)
  await expect(detail.getByLabel('赢家公开底牌').first().locator('.card-face')).toHaveCount(2)
  await expect(detail.getByLabel('最佳五张牌').first().locator('.card-face')).toHaveCount(5)
  for (const [width, height] of [[1440,900],[1280,720],[1024,768],[390,844],[360,800]]) {
    await owner.setViewportSize({ width, height })
    const bounds = await detail.boundingBox()
    expect(bounds).not.toBeNull()
    expect(bounds!.x + bounds!.width).toBeLessThanOrEqual(width)
    expect(bounds!.y + bounds!.height).toBeLessThanOrEqual(height)
    for (const name of ['关闭结算', '返回牌桌']) {
      const button = await detail.getByRole('button', { name }).boundingBox()
      expect(button!.y).toBeGreaterThanOrEqual(0)
      expect(button!.y + button!.height).toBeLessThanOrEqual(height)
    }
  }
  await owner.keyboard.press('Escape')
  await expect(detail).toHaveCount(0)
  await cleanup(owner, id)
  await Promise.all([admin, ...pages].map(page => page.context().close()))
})

test('旁观者同步设置和房主转移，U 完成强制改密后进入大厅', async ({ browser }) => {
  const admin = await pageFor(browser, state())
  await admin.goto('/admin/invitations')
  const signed = admin.waitForResponse(response => response.url().endsWith('/api/v1/admin/invitations') && response.request().method() === 'POST')
  await admin.getByRole('button', { name: '生成邀请码' }).click()
  const issuedId = (await (await signed).json()).data.id
  const issued = await admin.locator('.secret-issue code').innerText()
  const owner = await pageFor(browser, await userFrom(admin, issued))
  await admin.getByRole('button', { name: '关闭凭证' }).click()
  const invites = await call<{ items: { id: string; used_at: string | null; invitation_code?: string }[] }>(admin, '/admin/invitations?limit=100')
  expect(invites.items.find(item => item.id === issuedId)?.used_at).toEqual(expect.any(String))
  expect(invites.items.every(item => !item.invitation_code)).toBe(true)
  const user = await userFrom(admin)
  const next = await pageFor(browser, user)
  const view = await pageFor(browser, await userFrom(admin))
  const id = await create(owner)
  await join(next, id)
  await join(view, id)
  await buy(owner, id, 1)
  await buy(next, id, 2)
  await call(owner, endpoint(id), 'PATCH', { small_blind: 100, big_blind: 200 })
  await expect(view.locator('.table-blinds')).toContainText('100 / 200')
  await owner.getByRole('button', { name: '离开房间' }).click()
  await expect.poll(async () => (await room(next, id)).owner_player_id).toBe(user.player)
  await expect(next.getByRole('button', { name: '房主管理' })).toBeVisible()
  await cleanup(next, id)
  await expect(view.getByText('房间已关闭')).toBeVisible()
  const { reset_credential } = await call<{ reset_credential: string }>(admin, '/admin/accounts/' + user.account + '/password-reset', 'POST', { reason: 'Browser reset fixture' })
  const limited = await pageFor(browser)
  await limited.getByRole('button', { name: '使用重置凭证' }).click()
  await limited.getByLabel('一次性重置凭证').fill(reset_credential)
  await limited.getByRole('button', { name: '兑换重置凭证' }).click()
  await expect(limited.getByRole('heading', { name: '设置新密码' })).toBeVisible()
  await limited.goto('/')
  await expect(limited.getByRole('heading', { name: '设置新密码' })).toBeVisible()
  await limited.getByLabel('新密码').fill(randomBytes(20).toString('hex'))
  await limited.getByRole('button', { name: '保存新密码' }).click()
  await expect(limited.getByRole('heading', { name: '游戏大厅' })).toBeVisible()
  await Promise.all([admin, owner, next, view, limited].map(page => page.context().close()))
})

test('2–9 人桌按真实座位显示，6 与 9 人满桌适配五种视口', async ({ browser }, testInfo) => {
  const owner = await guest(browser, '宽窄屏长昵称玩家与百万筹码桌布局验收')
  const id = await create(owner, 'practice', { max_seats: 2, action_observation_ms: 2000, big_blind: 10_000_000 })
  let exited = false
  try {
    for (let count = 2; count <= 9; ++count) {
      if (count !== 2) await call(owner, endpoint(id), 'PATCH', { max_seats: count })
      await expect(owner.locator('[data-seat-number]')).toHaveCount(count)
      if (count !== 6 && count !== 9) continue
      if (count === 6) await buy(owner, id, 1, 500_000_000)
      for (let seat = count === 6 ? 2 : 7; seat <= count; ++seat) await addBot(owner, id, seat, 500_000_000)
      await expect(owner.locator('.seat-card')).toHaveCount(count)
      await expect(owner.locator('.seat-stack').first()).toHaveText('500,000,000')
      for (const [width, height] of [[1440,900],[1280,720],[1024,768],[390,844],[360,800]]) {
        await owner.setViewportSize({ width, height })
        await owner.evaluate(async () => {
          await document.fonts.ready
          await new Promise(requestAnimationFrame)
          await new Promise(requestAnimationFrame)
        })
        const layout = await owner.locator('.seat-card').evaluateAll(cards => ({
          overflow: document.documentElement.scrollWidth > window.innerWidth,
          overlaps: cards.flatMap((card, index) => cards.slice(index + 1).flatMap(other => {
            const a = card.getBoundingClientRect(), b = other.getBoundingClientRect()
            const x = Math.min(a.right, b.right) - Math.max(a.left, b.left)
            const y = Math.min(a.bottom, b.bottom) - Math.max(a.top, b.top)
            if (x <= 2 || y <= 2) return []
            return [{ first: card.closest('[data-seat-number]')?.getAttribute('data-seat-number'),
              second: other.closest('[data-seat-number]')?.getAttribute('data-seat-number'), x, y,
              a: a.toJSON(), b: b.toJSON() }]
          })),
        }))
        expect(layout, count + ' seats at ' + width).toEqual({ overflow: false, overlaps: [] })
        await expect(owner.getByRole('button', { name: '准备', exact: true })).toBeVisible()
        if (count === 9 && (width === 1440 || width === 390)) {
          await owner.screenshot({ path: testInfo.outputPath('table-' + width + '.png'), animations: 'disabled' })
        }
      }
    }
    await ready(owner, id)
    await expect.poll(async () => (await room(owner, id)).hand?.players?.length).toBe(9)
    const own = (await call<{ player_id: string }>(owner, '/guest-sessions/me')).player_id
    if ((await room(owner, id)).hand?.acting_player_id === own) {
      await owner.getByRole('button', { name: /^跟注 / }).click()
    }
    await expect(owner.locator('.table-action-pop:visible')).toHaveCount(1)
    await call(owner, endpoint(id) + '/pause', 'POST')
    for (const [width, height] of [[1440,900],[1280,720],[1024,768],[390,844],[360,800]]) {
      await owner.setViewportSize({ width, height })
      await expect(owner.locator('.seat-holding .card-face')).toHaveCount(2)
      const clipped = await owner.locator('.table-shell').evaluate(table => {
        const bounds = table.getBoundingClientRect()
        return [...table.querySelectorAll('.seat-holding .poker-card')].some(card => {
          const box = card.getBoundingClientRect()
          return box.left < bounds.left || box.top < bounds.top || box.right > bounds.right || box.bottom > bounds.bottom
        })
      })
      expect(clipped, 'active cards at ' + width).toBe(false)
      const badge = owner.locator('.table-action-center:visible')
      await expect(badge).toHaveCount(1)
      const placement = await badge.evaluate(node => {
        const box = node.getBoundingClientRect()
        const table = node.closest('.table-shell')!.getBoundingClientRect()
        const overlap = [...document.querySelectorAll('.poker-card,.seat-card,.action-buttons button')].some(card => {
          const bounds = card.getBoundingClientRect()
          return Math.min(box.right, bounds.right) - Math.max(box.left, bounds.left) > 2
            && Math.min(box.bottom, bounds.bottom) - Math.max(box.top, bounds.top) > 2
        })
        return { inside: box.left >= table.left && box.right <= table.right && box.bottom <= table.bottom, overlap }
      })
      expect(placement, 'active action feedback at ' + width).toEqual({ inside: true, overlap: false })
    }
    await call(owner, endpoint(id) + '/resume', 'POST')
    await owner.getByRole('button', { name: '离开房间' }).click()
    await expect(owner.getByRole('heading', { name: '游戏大厅' })).toBeVisible()
    exited = true
    expect(faults.get(owner)).toEqual([])
  } finally {
    if (!exited) await cleanup(owner, id).catch(() => {})
    await owner.context().close()
  }
})

test('关闭旁观后，受邀玩家可先申请入座再获得牌桌视图', async ({ browser }) => {
  const owner = await guest(browser, 'Private Host')
  const visitor = await guest(browser, 'Invited Player')
  const id = await create(owner, 'practice', { allow_spectators: false })
  await visitor.goto(endpoint(id))
  await visitor.getByRole('button', { name: '加入房间' }).click()
  await expect(visitor.getByRole('alert')).toContainText('无权')
  await visitor.getByLabel('先旁观').uncheck()
  await visitor.getByRole('button', { name: '加入房间' }).click()
  await visitor.getByLabel('选择座位').selectOption('2')
  await visitor.getByRole('button', { name: '申请入座' }).click()
  await expect(visitor.getByText('实时已连接')).toBeVisible()
  await expect.poll(async () => (await room(owner, id)).seats.some(seat => seat.seat_no === 2)).toBe(true)
  await cleanup(owner, id)
  await Promise.all([owner, visitor].map(page => page.context().close()))
})

test('3A.1 P2-01 普通加注范围不包括全押目标', async ({ browser }) => {
  const owner = await guest(browser, 'Range host')
  const peer = await guest(browser, 'Range peer')
  const id = await create(owner, 'practice')
  await join(peer, id)
  await buy(owner, id, 1, 2000)
  await buy(peer, id, 2, 2000)
  await ready(owner, id)
  await ready(peer, id)
  await expect.poll(async () => (await room(owner, id)).hand?.acting_player_id).toBeTruthy()
  const hand = (await room(owner, id)).hand!
  const own = (await call<{ player_id: string }>(owner, '/guest-sessions/me')).player_id
  const actor = hand.acting_player_id === own ? owner : peer
  const slider = actor.getByRole('slider', { name: '本轮累计目标额' })
  await expect(slider).toHaveAttribute('max', '1999', { timeout: 3000 })
  await slider.focus()
  await slider.press('End')
  const target = actor.locator('input[name=target-amount]')
  await expect(target).toHaveValue('1999')
  await target.fill('2000')
  await expect(actor.getByRole('button', { name: '加注', exact: true })).toBeDisabled()
  await actor.getByRole('button', { name: '最小', exact: true }).click()
  await expect(target).toHaveValue('200')
  await actor.getByRole('button', { name: '全押', exact: true }).click()
  const other = actor === owner ? peer : owner
  await expect(other.getByRole('slider', { name: '本轮累计目标额' })).toHaveCount(0)
  await expect(other.getByRole('button', { name: '全押', exact: true })).toBeVisible()
  await other.getByRole('button', { name: '全押', exact: true }).click()
  await expect.poll(async () => (await room(owner, id)).hand?.phase).toBe('SETTLED')
  await cleanup(owner, id)
  await Promise.all([owner, peer].map(page => page.context().close()))
})

test('3A.1 P2-02 当前桌栈在追加后与历史终局栈分离', async ({ browser }) => {
  const owner = await guest(browser, 'Stack host')
  const peer = await guest(browser, 'Stack peer')
  const id = await create(owner, 'practice')
  await join(peer, id)
  await buy(owner, id, 1)
  await buy(peer, id, 2)
  await ready(owner, id)
  await ready(peer, id)
  const finished = await resolveHand(owner, id, [owner, peer], [/^弃牌$/])
  const own = (await call<{ player_id: string }>(owner, '/guest-sessions/me')).player_id
  const stack = finished.players.find(item => item.player_id === own)!.stack
  await call(owner, endpoint(id) + '/buy-ins', 'POST', { amount: 1000 })
  const format = (amount: number) => new Intl.NumberFormat('zh-CN').format(amount)
  await expect(owner.locator('[data-seat-number="1"] .seat-stack')).toHaveText(format(stack + 1000), { timeout: 3000 })
  await expect(owner.getByRole('region', { name: '本手结算' })).toContainText('终局 ' + format(stack))
  await expect(owner.locator('.seat-markers .dealer')).toHaveCount(0)
  await ready(owner, id)
  await ready(peer, id)
  await expect.poll(async () => (await room(owner, id)).hand?.hand_id).not.toBe(finished.hand_id)
  const next = (await room(owner, id)).hand!.players.find(item => item.player_id === own)!
  expect(next.stack + next.round_committed).toBe(stack + 1000)
  await resolveHand(owner, id, [owner, peer], [/^弃牌$/])
  await cleanup(owner, id)
  await Promise.all([owner, peer].map(page => page.context().close()))
})

test('3A.1 P2-03 关闭旁观的排队入座刷新后可查询拒绝原因', async ({ browser }) => {
  const owner = await guest(browser, 'Receipt host')
  const peer = await guest(browser, 'Receipt peer')
  const visitor = await guest(browser, 'Receipt visitor')
  const id = await create(owner, 'practice', { max_seats: 3, allow_spectators: false })
  await call(peer, endpoint(id) + '/join', 'POST', { spectator: false })
  await buy(owner, id, 1)
  await call(peer, endpoint(id) + '/seats/2/requests', 'POST', { amount: 5000 })
  await openRoom(peer, id)
  await ready(owner, id)
  await ready(peer, id)
  await expect.poll(async () => (await room(owner, id)).status).toBe('active')
  await visitor.goto(endpoint(id))
  await visitor.getByLabel('先旁观').uncheck()
  await visitor.getByRole('button', { name: '加入房间' }).click()
  await visitor.getByLabel('选择座位').selectOption('3')
  await visitor.getByRole('button', { name: '申请入座' }).click()
  await expect(visitor.getByRole('button', { name: '检查入座结果' })).toBeVisible()
  await visitor.reload()
  await expect(visitor.getByRole('button', { name: '检查入座结果' })).toBeVisible({ timeout: 3000 })
  await expect(visitor.getByRole('region', { name: '牌桌' })).toHaveCount(0)
  const request = await visitor.evaluate(() => Object.keys(sessionStorage).find(key => key.startsWith('metpoker.admission:')))
  const requestId = await visitor.evaluate(key => JSON.parse(sessionStorage.getItem(key!)!).spec.id, request)
  const receiptPath = endpoint(id) + '/seat-requests/' + requestId
  expect((await call(visitor, receiptPath)).outcome).toBe('queued')
  await call(owner, receiptPath, 'GET', undefined, { status: 404 })
  await call(owner, endpoint(id) + '/close', 'POST')
  await expect.poll(async () => await clickAction(owner, [/^弃牌$/]) || await clickAction(peer, [/^弃牌$/])).toBe(true)
  await expect.poll(async () => (await room(owner, id)).status).toBe('closed')
  await visitor.getByRole('button', { name: '检查入座结果' }).click()
  await expect(visitor.getByRole('alert')).toContainText('申请已拒绝')
  await Promise.all([owner, peer, visitor].map(page => page.context().close()))
})

test('3A.1 P2-04 观察者状态使旧追加表单失效', async ({ browser }) => {
  const owner = await guest(browser, 'Admission host')
  const peer = await guest(browser, 'Admission peer')
  const id = await create(owner, 'practice')
  await join(peer, id)
  await buy(owner, id, 1)
  await buy(peer, id, 2)
  const generation = (await room(peer, id)).seat_generation!
  await peer.getByRole('button', { name: '补充临时筹码' }).click()
  await peer.locator('input[name=buy-amount]').fill('2000')
  await peer.getByRole('button', { name: '离桌', exact: true }).click()
  await expect.poll(async () => (await room(peer, id)).viewer_role).toBe('spectator')
  await expect(peer.getByRole('button', { name: '确认追加' })).toHaveCount(0, { timeout: 3000 })
  await buy(peer, id, 2)
  await expect(peer.getByRole('button', { name: '确认追加' })).toHaveCount(0)
  expect((await room(peer, id)).seat_generation).not.toBe(generation)
  await call(peer, endpoint(id) + '/buy-ins', 'POST', { amount: 2000, expected_seat_generation: generation }, { status: 409 })
  expect((await room(peer, id)).seats.find(seat => seat.seat_no === 2)?.stack).toBe(5000)
  await cleanup(owner, id)
  await Promise.all([owner, peer].map(page => page.context().close()))
})

test('3A.1 关闭旁观时两人竞争排队座位，终态只对各自申请人有效', async ({ browser }) => {
  const owner = await pageFor(browser, state())
  const peer = await pageFor(browser, await userFrom(owner))
  const first = await pageFor(browser, await userFrom(owner))
  const second = await pageFor(browser, await userFrom(owner))
  const openingFirst = (await authWallet(first)).wallet.balance
  const openingSecond = (await authWallet(second)).wallet.balance
  const id = await create(owner, 'normal', { max_seats: 3, allow_spectators: false })
  await call(peer, endpoint(id) + '/join', 'POST', { spectator: false })
  await buy(owner, id, 1)
  await call(peer, endpoint(id) + '/seats/2/requests', 'POST', { amount: 5000 })
  await openRoom(peer, id)
  await ready(owner, id)
  await ready(peer, id)
  await expect.poll(async () => (await room(owner, id)).status).toBe('active')
  const path = endpoint(id) + '/seats/3/requests'
  const firstId = randomUUID(), secondId = randomUUID()
  for (const [page, requestId] of [[first, firstId], [second, secondId]] as const) {
    await call(page, endpoint(id) + '/join', 'POST', { spectator: false })
    expect((await call(page, path, 'POST', { amount: 3000 }, { id: requestId })).outcome).toBe('queued')
    await call(page, endpoint(id), 'GET', undefined, { status: 403 })
  }
  await resolveHand(owner, id, [owner, peer], [/^弃牌$/])
  const firstReceipt = endpoint(id) + '/seat-requests/' + firstId
  const secondReceipt = endpoint(id) + '/seat-requests/' + secondId
  await expect.poll(async () => (await call(first, firstReceipt)).outcome).toBe('applied')
  await expect.poll(async () => (await call(second, secondReceipt)).code).toBe('ROOM_STATE_CONFLICT')
  expect(await call(first, path, 'POST', { amount: 3000 }, { id: firstId })).toEqual(await call(first, firstReceipt))
  expect(await call(second, secondReceipt)).toMatchObject({ outcome: 'rejected' })
  expect((await room(owner, id)).seats.find(seat => seat.seat_no === 3)?.stack).toBe(3000)
  expect((await authWallet(first)).wallet.balance).toBe(openingFirst - 3000)
  expect((await authWallet(second)).wallet.balance).toBe(openingSecond)
  await call(second, firstReceipt, 'GET', undefined, { status: 404 })
  await call(second, endpoint(id) + '/ws-tickets', 'POST', {}, { status: 403 })
  await cleanup(owner, id)
  await Promise.all([owner, peer, first, second].map(page => page.context().close()))
})

test('3A.1 普通房自动填充等真人确认入座，优先指定难度', async ({ browser }) => {
  const owner = await pageFor(browser, state())
  const wallet = (await authWallet(owner)).wallet
  await owner.getByRole('button', { name: '创建普通房', exact: true }).click()
  await owner.getByLabel('座位数').selectOption('3')
  await owner.getByLabel('使用机器人自动填充剩余座位').check()
  await owner.getByLabel('难度策略').selectOption('hard')
  await owner.getByRole('button', { name: '创建并进入房间' }).click()
  await expect(owner.getByText('实时已连接')).toBeVisible()
  const id = owner.url().split('/').at(-1)!
  expect((await room(owner, id)).seats).toEqual([])
  expect((await authWallet(owner)).wallet).toEqual(wallet)
  await owner.getByRole('button', { name: '入座 2 号位' }).click()
  await owner.locator('input[name=buy-amount]').fill('5000')
  await owner.getByRole('button', { name: '确认入座' }).click()
  await expect(owner.getByText('机器人填充：入座 2 · 排队 0 · 未填充 0。请准备开始。')).toBeVisible()
  const seated = (await room(owner, id)).seats
  expect(seated.map(seat => [seat.seat_no, seat.kind, seat.difficulty])).toEqual([[1, 'bot', 'hard'], [2, 'human', null], [3, 'bot', 'hard']])
  expect((await authWallet(owner)).wallet.balance).toBe(wallet.balance - 5000)
  await call(owner, endpoint(id) + '/bots/' + seated[0].player_id, 'DELETE')
  await expect.poll(async () => (await room(owner, id)).seats.length).toBe(2)
  await owner.reload()
  await expect(owner.getByText('实时已连接')).toBeVisible()
  expect((await room(owner, id)).seats.length).toBe(2)
  await cleanup(owner, id)
  await owner.context().close()
})

test('3A.1 快捷填充在机器人不足时返回部分结果，并保留真人座位', async ({ browser }) => {
  const reserving = await guest(browser, 'Bot reservation')
  const owner = await guest(browser, 'Quick host')
  const id = await create(owner, 'practice', { max_seats: 6 })
  const directory = await call<{ items: { available: boolean }[] }>(owner, endpoint(id) + '/bots')
  let reserveCount = directory.items.filter(bot => bot.available).length - 2
  expect(reserveCount).toBeGreaterThan(0)
  const reservations: string[] = []
  while (reserveCount > 0) {
    const reserved = await create(reserving, 'practice', { max_seats: 9 })
    reservations.push(reserved)
    const count = Math.min(8, reserveCount)
    for (let seat = 1; seat <= count; ++seat) await addBot(reserving, reserved, seat)
    reserveCount -= count
  }
  await owner.getByRole('button', { name: '填满机器人' }).click()
  await owner.getByLabel('难度策略').selectOption('easy')
  await owner.getByRole('button', { name: '填充 5 个空座' }).click()
  await expect(owner.getByText(/机器人填充：入座 2 · 排队 0 · 未填充 3/)).toBeVisible()
  expect(new Set((await room(owner, id)).seats.map(seat => seat.player_id)).size).toBe(2)
  await owner.getByRole('button', { name: '入座 6 号位' }).click()
  await owner.getByRole('button', { name: '确认入座' }).click()
  await expect.poll(async () => (await room(owner, id)).viewer_role).toBe('seated')
  await cleanup(owner, id)
  for (const reserved of reservations) await cleanup(reserving, reserved)
  await Promise.all([owner, reserving].map(page => page.context().close()))
})

test('3A.1 观察窗口、公开行动、净额与音效失败后的重连', async ({ browser }) => {
  const owner = await guest(browser, 'Pace host')
  const peer = await guest(browser, 'Pace peer')
  await owner.route('**/*.ogg*', route => route.abort())
  await owner.addInitScript(() => {
    const audio = AudioContext.prototype.createOscillator
    const counter = { tones: 0 }
    Object.defineProperty(window, '__testAudio', { value: counter })
    AudioContext.prototype.createOscillator = function () { ++counter.tones; return audio.call(this) }
  })
  const id = await create(owner, 'practice', { action_observation_ms: 2000, settlement_display_ms: 4000 })
  await owner.bringToFront()
  const audio = owner.getByRole('checkbox', { name: '游戏音效' })
  await expect(owner.getByRole('slider', { name: '游戏音量' })).toHaveValue('35')
  await audio.uncheck()
  await expect(owner.getByRole('slider', { name: '游戏音量' })).toBeDisabled()
  await audio.check()
  await owner.getByRole('slider', { name: '游戏音量' }).focus()
  await owner.getByRole('slider', { name: '游戏音量' }).press('ArrowRight')
  await join(peer, id)
  await buy(owner, id, 1)
  await buy(peer, id, 2)
  await ready(owner, id)
  await ready(peer, id)
  await expect.poll(async () => (await room(owner, id)).hand?.acting_player_id).toBeTruthy()
  const first = (await room(owner, id)).hand!
  const own = (await call<{ player_id: string }>(owner, '/guest-sessions/me')).player_id
  const [current, next] = first.acting_player_id === own ? [owner, peer] : [peer, owner]
  await current.getByRole('button', { name: '加注', exact: true }).click()
  await expect(next.getByRole('heading', { name: '观察上一行动' })).toBeVisible()
  await expect(next.getByRole('button', { name: '弃牌', exact: true })).toBeDisabled()
  await expect(next.locator('.seat-action')).toHaveText('加注至 200')
  await expect(next.getByLabel('剩余行动时间')).toHaveText('50 s')
  const observing = (await room(next, id)).hand!
  const result = await next.evaluate(({ id, handId, turnId, generation }) => new Promise<string>((done, fail) => {
    const socket = (window as unknown as { __testSockets: WebSocket[] }).__testSockets.at(-1)!
    const request = crypto.randomUUID()
    const timeout = setTimeout(() => fail(new Error('No action receipt')), 3000)
    const listen = (message: MessageEvent) => {
      const frame = JSON.parse(message.data)
      if (frame.request_id !== request) return
      clearTimeout(timeout)
      socket.removeEventListener('message', listen)
      done(frame.payload.code ?? frame.type)
    }
    socket.addEventListener('message', listen)
    socket.send(JSON.stringify({ type: 'game.action', request_id: request, room_id: id, hand_id: handId,
      turn_id: turnId, payload: { action: 'fold', timer_generation: generation } }))
  }), { id, handId: observing.hand_id, turnId: observing.turn_id, generation: observing.timer_generation })
  expect(result).toBe('TURN_NOT_OPEN')
  await next.getByRole('button', { name: '弃牌', exact: true }).click()
  await expect(owner.getByRole('status', { name: '本手个人结果' })).toContainText('底池奖励')
  await owner.getByText('游戏记录', { exact: true }).click()
  const log = owner.getByRole('group', { name: '房间游戏记录' })
  await expect(log).toContainText('加注至 200（投入 150）')
  await expect(log).toContainText('未跟注退还 100')
  const hand = (await room(owner, id)).hand!
  const net = hand.players.find(player => player.player_id === own)!.stack - 5000
  await expect(log).toContainText('净盈亏 ' + (net > 0 ? '+' : '−') + Math.abs(net))
  const count = () => owner.evaluate(() => (window as unknown as { __testAudio: { tones: number } }).__testAudio.tones)
  const before = await count()
  const sockets = () => owner.evaluate(() => (window as unknown as { __testSockets: WebSocket[] }).__testSockets.length)
  const prior = await sockets()
  await owner.evaluate(() => (window as unknown as { __testSockets: WebSocket[] }).__testSockets.at(-1)?.close())
  await expect.poll(sockets).toBeGreaterThan(prior)
  await expect(owner.getByText('实时已连接')).toBeVisible()
  expect(await count()).toBe(before)
  await expect(owner.getByRole('status', { name: '本手个人结果' })).toHaveCount(0)
  await owner.setViewportSize({ width: 360, height: 800 })
  await expect(owner.getByRole('region', { name: '行动区' })).toBeVisible()
  expect(await owner.evaluate(() => document.documentElement.scrollWidth)).toBe(360)
  await owner.reload()
  await expect(owner.getByText('实时已连接')).toBeVisible()
  await expect(owner.getByRole('slider', { name: '游戏音量' })).toHaveValue('36')
  expect(await count()).toBe(0)
  expect(faults.get(owner)).toEqual([])
  await cleanup(owner, id)
  await Promise.all([owner, peer].map(page => page.context().close()))
})

test('3A.2 默认结算独立于下一手行动、观察期和真实超时', async ({ browser }) => {
  const owner = await pageFor(browser, state(), true)
  const peer = await guest(browser, 'Settlement peer', true)
  const sent = new Map<Page, Command[]>()
  for (const page of [owner, peer]) {
    const commands: Command[] = []
    sent.set(page, commands)
    page.on('websocket', socket => socket.on('framesent', data => {
      const frame = JSON.parse(String(data.payload))
      if (/^game\.action$|^room\.(pause|resume)\.request$/.test(frame.type)) commands.push(frame)
    }))
  }
  const id = await create(owner, 'practice', { max_seats: 2, auto_next_hand: true, settlement_display_ms: 1800, action_seconds: 9 })
  await join(peer, id)
  const ownerId = (await call<{ player_id: string }>(owner, '/players/me')).player_id
  await buy(owner, id, 1)
  await buy(peer, id, 2)
  await ready(owner, id)
  await ready(peer, id)
  await expect.poll(async () => (await room(owner, id)).status).toBe('active')
  const first = (await room(owner, id)).hand!
  const [reader, other] = first.acting_player_id === ownerId ? [owner, peer] : [peer, owner]
  const firstId = first.hand_id
  await expect(reader.getByLabel('手牌结算展示方式')).toHaveValue('detailed')
  await expect(reader.locator('.acting-seat')).toHaveCount(1)
  await expect(reader.getByRole('progressbar', { name: '当前玩家剩余行动时间' })).toBeVisible()
  await reader.getByRole('button', { name: '弃牌', exact: true }).click()
  const dialog = reader.getByRole('dialog', { name: '详细结算' })
  await expect(dialog.getByText('未公开底牌')).toBeVisible()
  await expect(dialog.getByLabel('我的底牌').locator('.card-face')).toHaveCount(2)
  await expect(dialog.getByText('已知牌暂无法形成完整牌型。')).toBeVisible()
  const firstPath = endpoint(id) + '/hands/' + firstId + '/presentation'
  const original = await call<SettlementDetail>(reader, firstPath)
  await other.getByRole('button', { name: '返回牌桌' }).click()
  await expect.poll(async () => (await room(owner, id)).hand?.hand_id).not.toBe(firstId)
  const second = (await room(owner, id)).hand!
  await other.getByRole('button', { name: /^跟注 / }).click()
  await expect(dialog.getByLabel('当前牌桌状态')).toContainText('观察上一行动')
  await expect(dialog.getByLabel('当前牌桌状态')).not.toContainText('秒')
  await expect(reader.locator('.acting-seat')).toHaveCount(0)
  const pop = reader.locator('.table-action-pop:visible')
  await expect(pop).toHaveCount(1)
  await expect(pop).toContainText('跟注 50')
  expect(await pop.evaluate(node => getComputedStyle(node).pointerEvents)).toBe('none')
  await expect(dialog.getByLabel('当前牌桌状态')).toContainText(/轮到你行动，剩余 [1-9] 秒/)
  const turn = (await room(owner, id)).hand!
  const commandCount = sent.get(reader)!.length
  await reader.keyboard.press('Escape')
  await expect(dialog).toHaveCount(0)
  expect(sent.get(reader)!.length).toBe(commandCount)
  const unchanged = (await room(owner, id)).hand!
  expect([unchanged.turn_id, unchanged.deadline]).toEqual([turn.turn_id, turn.deadline])
  expect(await call(reader, firstPath)).toEqual(original)

  await reader.getByRole('button', { name: '加注', exact: true }).click()
  await other.getByRole('button', { name: '弃牌', exact: true }).click()
  await expect(dialog.getByText('手牌 ' + second.hand_id.slice(-8), { exact: true })).toBeVisible()
  await other.getByRole('button', { name: '返回牌桌' }).click()
  await expect.poll(async () => (await room(owner, id)).hand?.hand_id).not.toBe(second.hand_id)
  const third = (await room(owner, id)).hand!
  await call(owner, endpoint(id), 'PATCH', { pause_next_hand: true })
  await expect(dialog.getByLabel('当前牌桌状态')).toContainText('轮到你行动')
  const sentAtTimeout = sent.get(reader)!.length
  await expect.poll(async () => (await room(owner, id)).hand_events.some(event => event.type === 'action'
    && event.source === 'timeout' && event.action === 'fold'), { timeout: 14_000 }).toBe(true)
  expect(sent.get(reader)!.length).toBe(sentAtTimeout)
  await expect(dialog.getByText('手牌 ' + second.hand_id.slice(-8), { exact: true })).toBeVisible()
  await dialog.getByRole('button', { name: '查看新结算' }).click()
  await expect(dialog.getByText('手牌 ' + third.hand_id.slice(-8), { exact: true })).toBeVisible()
  await reader.keyboard.press('Escape')
  await reader.getByLabel('手牌结算展示方式').selectOption('simple')
  await reader.reload()
  await expect(reader.getByText('实时已连接')).toBeVisible()
  await expect(dialog).toHaveCount(0)
  await expect(reader.getByLabel('手牌结算展示方式')).toHaveValue('simple')
  await reader.getByText('游戏记录', { exact: true }).click()
  await reader.getByRole('button', { name: `查看手牌 ${firstId.slice(-8)} 详情` }).click()
  await expect(dialog.getByLabel('我的底牌').locator('.card-face')).toHaveCount(2)
  await dialog.getByRole('button', { name: '关闭结算' }).click()
  await expect(reader.getByRole('button', { name: `查看手牌 ${firstId.slice(-8)} 详情` })).toBeFocused()
  await cleanup(owner, id)
  await Promise.all([owner, peer].map(page => page.context().close()))
})

test('3A.2 机器人轮次、结算暂停及连接授权恢复', async ({ browser }) => {
  const owner = await guest(browser, '长昵称玩家用于检查窄屏溢出和行动时间呈现', true)
  await owner.setViewportSize({ width: 360, height: 800 })
  await owner.emulateMedia({ reducedMotion: 'reduce' })
  const id = await create(owner, 'practice', { max_seats: 9, settlement_display_ms: 8000, action_observation_ms: 0 })
  await buy(owner, id, 1)
  await addBot(owner, id, 2)
  const ownerId = (await call<{ player_id: string }>(owner, '/guest-sessions/me')).player_id
  const bot = (await room(owner, id)).seats.find(seat => seat.kind === 'bot')!
  await ready(owner, id)
  await expect.poll(async () => (await room(owner, id)).status).toBe('active')
  const active = (await room(owner, id)).hand!
  if (active.acting_player_id === ownerId) await owner.getByRole('button', { name: /^跟注 / }).click()
  await expect(owner.locator(`.seat-card[data-player="${bot.player_id}"]`)).toHaveClass(/acting-seat/)
  await expect(owner.locator('.acting-seat')).toHaveCount(1)
  const badge = owner.locator('.table-action-pop:visible')
  await expect(badge).toHaveCount(1)
  expect(await badge.evaluate(node => getComputedStyle(node).animationName)).toBe('none')
  const hand = await resolveHand(owner, id, [owner], [/^弃牌$/, /^过牌$/])
  const dialog = owner.getByRole('dialog', { name: '详细结算' })
  await expect(dialog.getByText('手牌 ' + hand.hand_id.slice(-8), { exact: true })).toBeVisible()
  await call(owner, endpoint(id) + '/pause', 'POST')
  await expect(dialog.getByLabel('当前牌桌状态')).toHaveText('牌桌已暂停')
  const countSockets = () => owner.evaluate(() => (window as unknown as { __testSockets: WebSocket[] }).__testSockets.length)
  const before = await countSockets()
  await owner.evaluate(() => (window as unknown as { __testSockets: WebSocket[] }).__testSockets.at(-1)?.close())
  await expect.poll(countSockets).toBeGreaterThan(before)
  await expect(dialog.getByLabel('我的底牌').locator('.card-face')).toHaveCount(2)
  await call(owner, endpoint(id) + '/resume', 'POST')
  await expect(dialog.getByLabel('当前牌桌状态')).toHaveText('正在结算展示')
  await owner.keyboard.press('Escape')
  await expect(dialog).toHaveCount(0)
  await cleanup(owner, id)
  await owner.context().close()
})

for (const recover of [true, false]) {
  test('3A.2.1 行动提示在' + (recover ? '同连接重新同步' : '非相邻快照') + '后恢复', async ({ browser }) => {
    const owner = await guest(browser, 'Action recovery owner')
    const peer = await guest(browser, 'Action recovery peer')
    const gates = new Map(await Promise.all([owner, peer].map(async page => [page, await holdRoomSnapshots(page)] as const)))
    const id = await create(owner, 'practice', { max_seats: 2, action_observation_ms: 2000 })
    await buy(owner, id, 1)
    await join(peer, id)
    await buy(peer, id, 2)
    await ready(owner, id)
    await ready(peer, id)
    await expect.poll(async () => (await room(owner, id)).status).toBe('active')
    const ownerId = (await call<{ player_id: string }>(owner, '/guest-sessions/me')).player_id
    const [reader, actor] = (await room(owner, id)).hand!.acting_player_id === ownerId ? [owner, peer] : [peer, owner]
    const gate = gates.get(reader)!
    const badge = reader.locator('.table-action-pop:visible')
    await reader.getByRole('button', { name: /^跟注 / }).click()
    await expect(badge).toHaveText('跟注 50')
    const before = gate.latest!.payload.state_version
    await call(owner, endpoint(id), 'PATCH', { pause_next_hand: true })
    await expect(reader.getByLabel('牌桌', { exact: true })).toHaveAttribute('data-version', String(before + 1))
    await expect(badge).toHaveText('跟注 50')

    gate.hold = true
    await call(owner, endpoint(id), 'PATCH', { pause_next_hand: false })
    if (recover) {
      gate.send({ type: 'test.invalid' })
      await expect(reader.getByText('正在同步', { exact: true })).toBeVisible()
      await expect(badge).toHaveCount(0)
    }
    const raise = actor.getByRole('button', { name: '加注', exact: true })
    await expect(raise).toBeEnabled()
    await raise.click()
    await expect.poll(() => gate.latest?.payload.hand_events.at(-1)).toMatchObject({ type: 'action', action: 'raise' })
    const recovered = gate.latest!
    expect(recovered.payload.state_version).toBeGreaterThan(before + 2)
    expect(recovered.payload.hand?.action_available_in_ms).toBeGreaterThan(0)
    gate.hold = false
    gate.send(recovered)
    await expect(reader.getByText('实时已连接')).toBeVisible()
    await expect(reader.getByLabel('牌桌', { exact: true })).toHaveAttribute('data-version', String(recovered.payload.state_version))
    await expect(reader.locator('.seat-action').filter({ hasText: /^加注至 / })).toHaveCount(1)
    expect(await badge.count()).toBe(0)
    const nextCall = reader.getByRole('button', { name: /^跟注 / })
    const nextLabel = await nextCall.innerText()
    expect(nextLabel).not.toBe('跟注 50')
    await nextCall.click()
    await expect(badge).toHaveCount(1)
    await expect(badge).toHaveText(nextLabel)
    await resolveHand(owner, id, [owner, peer], [/^弃牌$/, /^下注$/])
    await cleanup(owner, id)
    await Promise.all([owner, peer].map(page => page.context().close()))
  })
}

test('3A.2.1 断线跨手恢复后按近期记录切换结算并处理到期', async ({ browser }) => {
  const owner = await guest(browser, 'Settlement recovery owner', true)
  const peer = await guest(browser, 'Settlement recovery peer', true)
  const gates = new Map(await Promise.all([owner, peer].map(async page => [page, await holdRoomSnapshots(page)] as const)))
  const id = await create(owner, 'practice', { max_seats: 2, auto_next_hand: true, settlement_display_ms: 1700 })
  await buy(owner, id, 1)
  await join(peer, id)
  await buy(peer, id, 2)
  await ready(owner, id)
  await ready(peer, id)
  await expect.poll(async () => (await room(owner, id)).status).toBe('active')
  const ownerId = (await call<{ player_id: string }>(owner, '/guest-sessions/me')).player_id
  const first = (await room(owner, id)).hand!
  const [reader, other] = first.acting_player_id === ownerId ? [owner, peer] : [peer, owner]
  const gate = gates.get(reader)!
  const dialog = reader.getByRole('dialog', { name: '详细结算' })
  const result = (hand: string) => dialog.getByText('手牌 ' + hand.slice(-8), { exact: true })
  const newer = dialog.getByRole('button', { name: '查看新结算', exact: true })
  await reader.getByRole('button', { name: '弃牌', exact: true }).click()
  await expect(result(first.hand_id)).toBeVisible()
  await expect(dialog.getByLabel('我的底牌')).toBeVisible()
  await other.getByRole('button', { name: '返回牌桌' }).click()

  gate.hold = true
  await other.getByRole('button', { name: '弃牌', exact: true }).click()
  await call(owner, endpoint(id), 'PATCH', { pause_next_hand: true })
  const latest = (await room(owner, id)).recent_hands.at(-1)!
  expect(latest.hand_id).not.toBe(first.hand_id)
  gate.hold = false
  const sockets = () => reader.evaluate(() => (window as unknown as { __testSockets: WebSocket[] }).__testSockets.length)
  const before = await sockets()
  await reader.evaluate(() => (window as unknown as { __testSockets: WebSocket[] }).__testSockets.at(-1)?.close())
  await expect.poll(sockets).toBeGreaterThan(before)
  await expect(reader.getByText('实时已连接')).toBeVisible()
  await expect(result(first.hand_id)).toBeVisible()
  await expect(dialog.getByLabel('我的底牌')).toBeVisible()
  await newer.click()
  await expect(result(latest.hand_id)).toBeVisible()
  await reader.keyboard.press('Escape')
  await expect(dialog).toHaveCount(0)
  await reader.getByText('游戏记录', { exact: true }).click()
  const history = (hand: string) => reader.getByRole('button', { name: '查看手牌 ' + hand.slice(-8) + ' 详情' })
  await history(latest.hand_id).click()
  await expect(result(latest.hand_id)).toBeVisible()
  await expect(dialog.getByLabel('我的底牌')).toBeVisible()
  await expect(newer).toHaveCount(0)

  const current = gate.latest!
  const newerRecords = Array.from({ length: 20 }, (_, index) => ({ ...latest, hand_id: 'cached-' + String(index).padStart(8, '0') }))
  // Deliver the authorized window after twenty newer results evict the selected hand.
  gate.hold = true
  gate.send({ ...current, payload: { ...current.payload, state_version: current.payload.state_version + 1, recent_hands: newerRecords } })
  await expect(result(latest.hand_id)).toBeVisible()
  await expect(dialog.getByRole('alert')).toHaveText('此手已不在房间的近期结算记录中。')
  await expect(dialog.getByLabel('我的底牌')).toHaveCount(0)
  await expect(dialog.getByRole('button', { name: '查看最近结算' })).toBeVisible()
  await expect(newer).toHaveCount(0)
  await reader.keyboard.press('Escape')
  await expect(dialog).toHaveCount(0)
  // A recovery snapshot that repeats a settled event must not open a closed dialog.
  gate.send({ type: 'test.invalid' })
  await expect(reader.getByText('正在同步', { exact: true })).toBeVisible()
  gate.send({ ...current, payload: { ...current.payload, state_version: current.payload.state_version + 2 } })
  await expect(reader.getByText('实时已连接')).toBeVisible()
  await expect(dialog).toHaveCount(0)
  await cleanup(owner, id)
  await Promise.all([owner, peer].map(page => page.context().close()))
})

type CreatedAccount = { account: { account_id: string; player_id: string; username: string }; reset_credential: string }
async function provision(admin: Page, name: string, role = 'player') {
  return call<CreatedAccount>(admin, '/admin/accounts', 'POST', {
    username: 'test_' + randomBytes(5).toString('hex'), display_name: name, role,
  })
}
async function activate(browser: Browser, created: CreatedAccount) {
  const page = await pageFor(browser)
  const password = randomBytes(18).toString('hex')
  await call(page, '/auth/reset-session', 'POST', { reset_credential: created.reset_credential }, { preauth: true })
  await call(page, '/auth/change-password', 'POST', { new_password: password })
  await page.goto('/')
  await expect(page.getByRole('heading', { name: '游戏大厅' })).toBeVisible()
  return { page, user: { username: created.account.username, password, player: created.account.player_id, account: created.account.account_id } }
}
async function adminPage(browser: Browser) {
  const admin = await pageFor(browser, state())
  await admin.getByRole('link', { name: '管理后台', exact: true }).click()
  await expect(admin.getByRole('heading', { name: '管理后台', exact: true })).toBeVisible()
  await expect(admin.getByText('正式虚拟筹码资产', { exact: true })).toBeVisible()
  return admin
}
async function applyConfirmation(page: Page, reason?: string) {
  const dialog = page.getByRole('dialog')
  if (reason) await dialog.getByLabel('操作原因').fill(reason)
  await dialog.getByRole('button', { name: '确认执行' }).click({ timeout: 6000 })
}

function updateTestDatabase(sql: string, ...parameters: string[]) {
  const directory = dirname(state().stop)
  expect(basename(directory)).toMatch(/^metpoker-e2e-/)
  execFileSync(process.env.METPOKER_PHP ?? 'php', ['-r',
    '$db = new PDO("sqlite:" . $argv[1]); $db->exec("PRAGMA busy_timeout=1000"); $db->prepare($argv[2])->execute(array_slice($argv, 3));',
    pathJoin(directory, 'metpoker.sqlite'), sql, ...parameters])
}

async function verifyAdministrator(page: Page, password: string) {
  await page.getByLabel('管理员密码').fill(password)
  await page.getByRole('button', { name: '验证密码' }).click()
  await expect(page.getByRole('navigation', { name: '管理模块' })).toBeVisible()
}

async function findAccountRow(page: Page, username: string) {
  const region = page.getByRole('region', { name: '玩家账户列表' })
  const row = region.getByRole('row').filter({ hasText: username })
  await expect(region).toBeVisible()
  for (let number = 2; !await row.count(); number++) {
    await page.getByRole('button', { name: '下一页' }).click({ timeout: 5000 })
    await expect(page.getByText('第 ' + number + ' 页', { exact: true })).toBeVisible()
    await expect(region).toBeVisible()
  }
  return row
}

test('3B 后台按真实角色和近期认证授权，丢弃登出后迟到的读取', async ({ browser }) => {
  const admin = await adminPage(browser)
  const created = await provision(admin, 'Scope Player')
  const regular = await activate(browser, created)
  const visitor = await guest(browser, 'Scope Guest')
  const anonymous = await pageFor(browser)
  const restricted = await pageFor(browser)
  const separate = await provision(admin, 'Restricted Scope')
  await call(restricted, '/auth/reset-session', 'POST', { reset_credential: separate.reset_credential }, { preauth: true })
  for (const page of [regular.page, visitor]) {
    await expect(page.getByRole('link', { name: '管理后台', exact: true })).toHaveCount(0)
    await page.goto('/admin/accounts')
    await expect(page.getByRole('alert')).toHaveText('此页面需要管理员权限。')
    await call(page, '/admin/overview', 'GET', undefined, { status: 403 })
  }
  await anonymous.goto('/admin')
  await expect(anonymous).toHaveURL(/\/login\?next=/)
  await call(anonymous, '/admin/overview', 'GET', undefined, { status: 401 })
  await restricted.goto('/admin')
  await expect(restricted.getByRole('heading', { name: '设置新密码' })).toBeVisible()
  await call(restricted, '/admin/overview', 'GET', undefined, { status: 403 })

  const table = await admin.context().newPage()
  let sockets = 0
  table.on('websocket', socket => { if (new URL(socket.url()).pathname === '/ws') sockets++ })
  const playingRoom = await create(table, 'practice')
  const connections = sockets
  const me = await call<{ session_id: string; recent_auth_seconds: number }>(admin, '/auth/me')
  const directory = dirname(state().stop)
  expect(basename(directory)).toMatch(/^metpoker-e2e-/)
  execFileSync(process.env.METPOKER_PHP ?? 'php', ['-r',
    '$db = new PDO("sqlite:" . $argv[1]); $db->prepare("UPDATE sessions SET reauthenticated_at=1 WHERE id=?")->execute([$argv[2]]);',
    pathJoin(directory, 'metpoker.sqlite'), me.session_id])
  await admin.reload()
  await expect(admin.getByRole('heading', { name: '验证管理员密码' })).toBeVisible()
  await expect(admin.getByText('正式虚拟筹码资产')).toHaveCount(0)
  await call(admin, '/admin/accounts', 'GET', undefined, { status: 403 })
  await admin.getByLabel('管理员密码').fill(randomBytes(16).toString('hex'))
  await admin.getByRole('button', { name: '验证密码' }).click()
  await expect(admin.getByRole('alert')).toContainText('用户名或密码有误')
  await expect(admin.getByRole('heading', { name: '验证管理员密码' })).toBeVisible()
  await admin.getByLabel('管理员密码').fill(state().password)
  await admin.getByRole('button', { name: '验证密码' }).click()
  await expect(admin.getByText('正式虚拟筹码资产')).toBeVisible()
  const renewed = await call<{ session_id: string }>(admin, '/auth/me')
  expect(renewed.session_id).not.toBe(me.session_id)
  await expect.poll(() => sockets, { timeout: 12_000 }).toBeGreaterThan(connections)
  await expect(table.getByText('实时已连接')).toBeVisible()
  await cleanup(table, playingRoom)
  await table.close()

  let release!: () => void
  const delayed = new Promise<void>(resolve => { release = resolve })
  let ready!: () => void
  const intercepted = new Promise<void>(resolve => { ready = resolve })
  await admin.route('**/api/v1/admin/accounts?*', async route => {
    const response = await route.fetch()
    expect(response.ok()).toBeTruthy()
    ready()
    await delayed
    await route.fulfill({ response }).catch(() => {})
  }, { times: 1 })
  await admin.getByRole('link', { name: '玩家管理' }).click()
  await intercepted
  await admin.getByRole('button', { name: '退出', exact: true }).click()
  await expect(admin.getByRole('heading', { name: '登录', exact: true })).toBeVisible()
  release()
  await expect(admin.getByText('Scope Player')).toHaveCount(0)
  await call(admin, '/admin/accounts', 'GET', undefined, { status: 401 })
  await Promise.all([admin, regular.page, visitor, anonymous, restricted].map(page => page.context().close()))
})

test('3B 创建及管理账号，单次复制和按原请求核对邀请码', async ({ browser }) => {
  const admin = await adminPage(browser)
  await admin.getByRole('link', { name: '玩家管理' }).click()
  await admin.getByRole('button', { name: '创建账号' }).click()
  const username = 'managed_' + randomBytes(4).toString('hex')
  await admin.getByLabel('新账号用户名').fill(username)
  await admin.getByLabel('新账号昵称').fill('Managed Player')
  await admin.getByRole('button', { name: '创建并签发重置凭证' }).click()
  await applyConfirmation(admin)
  const first = await admin.locator('.secret-issue code').innerText()
  await admin.getByRole('button', { name: '关闭凭证' }).click()
  const listing = await call<{ items: Array<CreatedAccount['account'] & { reset_credential?: string }> }>(admin, '/admin/accounts?limit=100')
  const account = listing.items.find(item => item.username === username)!
  expect(account.reset_credential).toBeUndefined()
  const { page: player, user } = await activate(browser, { account, reset_credential: first })
  const row = admin.getByRole('row').filter({ hasText: username })
  await row.getByRole('button', { name: '禁用账号' }).click()
  await applyConfirmation(admin, '禁用回归验证')
  await expect(row.getByText('禁用', { exact: true })).toBeVisible()
  await call(player, '/auth/me', 'GET', undefined, { status: 401 })
  await row.getByRole('button', { name: '启用账号' }).click()
  await applyConfirmation(admin, '解禁回归验证')
  const older = await pageFor(browser, user)
  await row.getByRole('button', { name: '重置密码' }).click()
  await applyConfirmation(admin, '重置回归验证')
  await expect(admin.locator('.secret-issue code')).not.toHaveText(first)
  await expect(admin.locator('.secret-issue code')).toBeVisible()
  await call(older, '/auth/me', 'GET', undefined, { status: 401 })
  await admin.getByRole('button', { name: '关闭凭证' }).click()
  const owner = admin.getByRole('row').filter({ hasText: state().username })
  await owner.getByRole('button', { name: '禁用账号' }).click()
  await applyConfirmation(admin, '最后管理员保护')
  await expect(admin.getByRole('alert')).toContainText('必须保留至少一个启用的管理员')

  await admin.getByRole('link', { name: '邀请码管理' }).click()
  await admin.context().grantPermissions(['clipboard-read', 'clipboard-write'])
  await admin.getByRole('button', { name: '生成邀请码' }).click()
  const secret = await admin.locator('.secret-issue code').innerText()
  await admin.getByRole('button', { name: '复制并关闭' }).click()
  await expect(admin.locator('.secret-issue')).toHaveCount(0)
  expect(await admin.evaluate(() => navigator.clipboard.readText())).toBe(secret)
  await admin.getByRole('button', { name: '撤销邀请' }).first().click()
  await applyConfirmation(admin)
  await expect(admin.getByText('已撤销', { exact: true }).first()).toBeVisible()
  let sent = ''
  await admin.route('**/api/v1/admin/invitations', async route => {
    if (route.request().method() !== 'POST') return route.continue()
    sent = route.request().headers()['x-request-id']
    expect((await route.fetch()).status()).toBe(201)
    await route.abort()
  }, { times: 1 })
  await admin.getByRole('button', { name: '生成邀请码' }).click()
  await expect(admin.getByRole('alert')).toContainText(sent || '结果待确认')
  const replay = admin.waitForRequest(request => request.method() === 'POST' && request.url().endsWith('/admin/invitations'))
  await admin.getByRole('button', { name: '核对原请求' }).click()
  expect((await replay).headers()['x-request-id']).toBe(sent)
  await expect(admin.getByText(/凭证原文无法再次读取/)).toBeVisible()
  await expect(admin.locator('.secret-issue')).toHaveCount(0)
  await Promise.all([admin, player, older].map(page => page.context().close()))
})

test('3B 机器人版本冲突与待生效配置，设置和审计支持窄屏管理', async ({ browser }) => {
  const admin = await adminPage(browser)
  await admin.getByRole('link', { name: '机器人管理', exact: true }).click()
  await admin.getByRole('button', { name: '创建机器人' }).click()
  const name = 'Workspace Bot ' + randomBytes(2).toString('hex')
  await admin.getByLabel('机器人名称').fill(name)
  await admin.getByLabel('文字头像').fill('WB')
  await expect(admin.getByLabel('性格').locator('option')).toHaveCount(6)
  await expect(admin.getByLabel('难度').locator('option')).toHaveCount(3)
  await admin.getByLabel('性格').selectOption('loose_aggressive')
  await admin.getByLabel('难度').selectOption('hard')
  await admin.getByRole('button', { name: '检查机器人配置' }).click()
  await applyConfirmation(admin)
  const row = admin.getByRole('row').filter({ hasText: name })
  await expect(row).toContainText('松凶 · 困难')
  const bots = await call<{ player_id: string; display_name: string; version: number; profile: { parameters: Record<string, number> } }[]>(admin, '/admin/bots?limit=100')
  const bot = bots.find(item => item.display_name === name)!
  const botPath = '/admin/bots/' + bot.player_id
  await call(admin, botPath, 'PATCH', { expected_version: bot.version, parameters: { ...bot.profile.parameters, bluff: 2 } }, { status: 400 })
  await row.getByRole('button', { name: '编辑机器人' }).click()
  await call(admin, botPath, 'PATCH', { expected_version: bot.version, difficulty: 'easy' })
  await admin.getByLabel('难度').selectOption('normal')
  await admin.getByRole('button', { name: '检查机器人配置' }).click()
  await applyConfirmation(admin)
  await expect(admin.getByRole('alert')).toContainText('配置版本已改变')
  await expect(admin.getByLabel('难度')).toHaveValue('easy')

  const player = await activate(browser, await provision(admin, 'Bot Boundary Player'))
  const id = await create(player.page, 'practice', { max_seats: 2, settlement_display_ms: 400 })
  await buy(player.page, id, 1)
  await call(player.page, endpoint(id) + '/bots', 'POST', { seat_no: 2, player_id: bot.player_id, amount: 5000 })
  await ready(player.page, id)
  await expect.poll(async () => (await room(player.page, id)).status).toBe('active')
  await admin.getByLabel('性格').selectOption('tight_passive')
  await admin.getByLabel('难度').selectOption('normal')
  await admin.locator('summary').filter({ hasText: '高级策略参数' }).click()
  await admin.getByLabel('提交自定义参数').check()
  await admin.getByLabel('诈唬倾向', { exact: true }).fill('0.2')
  await admin.getByRole('button', { name: '检查机器人配置' }).click()
  await applyConfirmation(admin)
  await expect(admin.getByText(/等待手牌边界生效/)).toBeVisible()
  await expect(row).toContainText('松凶 · 简单')
  await expect(row).toContainText('紧弱 · 普通')
  const publicBot = await call<Record<string, unknown>>(player.page, '/players/' + bot.player_id + '/public-profile')
  expect(publicBot).not.toHaveProperty('profile')
  expect(JSON.stringify(publicBot)).not.toMatch(/personality|parameters|bluff|pending/)
  await resolveHand(player.page, id, [player.page], [/^全押$/, /^跟注 /, /^过牌$/, /^弃牌$/])
  await cleanup(player.page, id)

  await admin.setViewportSize({ width: 390, height: 800 })
  await admin.getByRole('button', { name: /管理模块/ }).click()
  await admin.getByRole('link', { name: '系统设置', exact: true }).click()
  const initial = admin.getByLabel('初始永久筹码')
  const prior = await initial.inputValue()
  await initial.fill(String(Number(prior) + 1))
  await admin.getByRole('button', { name: '检查设置修改' }).click()
  await applyConfirmation(admin)
  await expect(admin.getByText('系统设置已保存。')).toBeVisible()
  await initial.fill(prior)
  await admin.getByRole('button', { name: '检查设置修改' }).click()
  await applyConfirmation(admin)
  await expect(admin.getByText('系统设置已保存。')).toBeVisible()
  await admin.getByRole('button', { name: /管理模块/ }).click()
  await admin.getByRole('link', { name: '审计日志', exact: true }).click()
  await expect(admin.getByRole('row').filter({ hasText: 'settings.updated' }).first()).toBeVisible()
  expect(await admin.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(391)
  await Promise.all([admin, player.page].map(page => page.context().close()))
})

test('3B 钱包确认、扣款边界及响应丢失后的幂等回执', async ({ browser }) => {
  const admin = await adminPage(browser)
  const created = await provision(admin, 'Wallet Target')
  const id = created.account.player_id
  const before = await call<{ wallet: { balance: number } }>(admin, '/admin/players/' + id + '/wallet')
  await admin.getByRole('link', { name: '筹码管理及流水' }).click()
  await admin.getByLabel('目标 Player ID').fill(id)
  await admin.getByRole('button', { name: '查找钱包' }).click()
  await expect(admin.getByText(/当前钱包余额/)).toBeVisible()
  await admin.getByLabel('调整金额').fill('1.5')
  await admin.getByLabel('调整原因').fill('钱包幂等回归')
  await admin.getByRole('button', { name: '检查调整' }).click()
  await expect(admin.getByRole('alert')).toContainText('整数金额')
  await admin.getByLabel('调整金额').fill('1234')
  await admin.getByRole('button', { name: '检查调整' }).click()
  await expect(admin.getByRole('dialog')).toContainText(id)
  await expect(admin.getByRole('dialog')).toContainText('增加 1,234 筹码')

  let original = ''
  await admin.route('**/api/v1/admin/wallet-adjustments', async route => {
    original = route.request().headers()['x-request-id']
    expect((await route.fetch()).status()).toBe(201)
    await route.abort()
  }, { times: 1 })
  await applyConfirmation(admin)
  await expect(admin.getByRole('alert')).toContainText('原请求编号')
  const replay = admin.waitForRequest(request => request.method() === 'POST' && request.url().endsWith('/admin/wallet-adjustments'))
  await admin.getByRole('button', { name: '使用原请求确认结果' }).click()
  expect((await replay).headers()['x-request-id']).toBe(original)
  await expect(admin.getByText(/回执钱包余额/)).toBeVisible()
  const credited = await call<{ wallet: { balance: number } }>(admin, '/admin/players/' + id + '/wallet')
  expect(credited.wallet.balance).toBe(before.wallet.balance + 1234)
  await admin.getByLabel('调整方向').selectOption('debit')
  await admin.getByLabel('调整金额').fill(String(credited.wallet.balance + 1))
  await admin.getByLabel('调整原因').fill('钱包扣款回归')
  await admin.getByRole('button', { name: '检查调整' }).click()
  await expect(admin.getByRole('alert')).toContainText('超过当前可用钱包余额')
  await call(admin, '/admin/wallet-adjustments', 'POST', { player_id: id, amount: -credited.wallet.balance - 1, reason: '余额不足' }, { status: 409 })
  await admin.getByLabel('调整金额').fill('234')
  await admin.getByRole('button', { name: '检查调整' }).click()
  await applyConfirmation(admin)
  await expect(admin.getByText('钱包调整已入账。')).toBeVisible()
  await admin.getByLabel('筛选 Player ID').fill(id)
  await admin.getByLabel('流水类型').selectOption('ADMIN_ADJUSTMENT')
  await admin.getByRole('button', { name: '应用筛选' }).click()
  await expect(admin.getByRole('row').filter({ hasText: '管理员调整' })).toHaveCount(2)
  const stats = await call<{ net_game_profit: number; admin_grants: number; admin_deductions: number }[]>(admin, '/admin/player-stats?player_id=' + id)
  expect([stats[0].net_game_profit, stats[0].admin_grants, stats[0].admin_deductions]).toEqual([0, 1234, 234])
  await admin.getByRole('link', { name: '玩家战绩', exact: true }).click()
  await admin.getByLabel('筛选 Player ID').fill(id)
  await admin.getByRole('button', { name: '应用筛选' }).click()
  await admin.locator('summary').filter({ hasText: 'Wallet Target' }).click()
  await expect(admin.getByText('累计游戏净盈亏', { exact: true })).toBeVisible()
  await admin.context().close()
})

test('3B 安全关闭真实牌局，跨房间与会话读取正式历史及本人权限', async ({ browser }) => {
  const admin = await adminPage(browser)
  const owner = await activate(browser, await provision(admin, 'History Owner'))
  const peer = await activate(browser, await provision(admin, 'History Peer'))
  const id = await create(owner.page, 'normal', { max_seats: 2, settlement_display_ms: 500 })
  await buy(owner.page, id, 1)
  await join(peer.page, id)
  await buy(peer.page, id, 2)
  await ready(owner.page, id)
  await ready(peer.page, id)
  await expect.poll(async () => (await room(owner.page, id)).status).toBe('active')
  const active = (await room(owner.page, id)).hand!
  await call(admin, endpoint(id) + '/close', 'POST', {}, { status: 400 })
  expect((await room(owner.page, id)).closing).toBe(false)

  await admin.getByRole('navigation', { name: '管理模块' }).getByRole('link', { name: '房间管理', exact: true }).click()
  await admin.getByRole('row').filter({ hasText: id }).getByRole('button', { name: '查看管理状态' }).click()
  await expect(admin.getByText('History Owner', { exact: true })).toBeVisible()
  await admin.getByRole('button', { name: '安全关闭房间' }).click()
  await applyConfirmation(admin, '隔离牌局安全关闭')
  await expect(admin.getByText(/等待安全关闭，进行中的手牌/)).toBeVisible()
  const actor = active.acting_player_id === owner.user.player ? owner.page : peer.page
  const concurrent = Promise.all(Array.from({ length: 6 }, () => call(admin, '/admin/ledger-transactions?limit=20')))
  await actor.getByRole('button', { name: '弃牌', exact: true }).click()
  await concurrent
  await expect(admin.getByText(/服务端确认正式托管已结清/)).toBeVisible({ timeout: 10_000 })
  const formal = await call<{ items: { hand_id: string; net_game_profit: number; net_committed: number; pot_awarded: number }[] }>(owner.page, '/hands')
  expect(formal.items).toHaveLength(1)
  const hand = formal.items[0]
  expect(hand.hand_id).toBe(active.hand_id)
  expect(hand.net_game_profit).toBe(hand.pot_awarded - hand.net_committed)
  expect((await authWallet(owner.page)).wallet.escrow_balance).toBe(0)
  await call(admin, '/hands/' + hand.hand_id, 'GET', undefined, { status: 404 })

  const practice = await create(owner.page, 'practice', { max_seats: 2, settlement_display_ms: 500 })
  await buy(owner.page, practice, 1)
  await join(peer.page, practice)
  await buy(peer.page, practice, 2)
  await ready(owner.page, practice)
  await ready(peer.page, practice)
  await expect.poll(async () => (await room(owner.page, practice)).status).toBe('active')
  await resolveHand(owner.page, practice, [owner.page, peer.page], [/^弃牌$/])
  await cleanup(owner.page, practice)
  expect(await call(owner.page, '/hands')).toEqual(formal)

  await owner.page.getByRole('link', { name: '大厅', exact: true }).click()
  await owner.page.getByRole('link', { name: '我的档案', exact: true }).click()
  await expect(owner.page.getByText('正式手牌', { exact: true }).locator('..')).toContainText('1')
  await owner.page.getByRole('link', { name: '正式对局历史' }).click()
  await owner.page.getByRole('link', { name: /查看手牌/ }).click()
  await expect(owner.page.getByLabel('本人历史底牌').locator('.card-face')).toHaveCount(2)
  await expect(owner.page.getByText('未公开底牌', { exact: true })).toBeVisible()
  await owner.page.goBack()
  await expect(owner.page.getByRole('link', { name: /查看手牌/ })).toBeVisible()

  const another = await pageFor(browser, owner.user)
  await owner.page.getByRole('link', { name: '账号与会话' }).click()
  await expect(owner.page.getByLabel('用户名')).toHaveAttribute('readonly', '')
  await owner.page.getByLabel('昵称').fill('Updated history name')
  await owner.page.getByRole('button', { name: '保存昵称' }).click()
  await expect(owner.page.getByText('昵称已保存。')).toBeVisible()
  await owner.page.getByText('其他会话', { exact: true }).locator('../..').getByRole('button', { name: '撤销会话' }).click()
  await applyConfirmation(owner.page)
  await call(another, '/auth/me', 'GET', undefined, { status: 401 })
  const nextPassword = randomBytes(18).toString('hex')
  await owner.page.getByLabel('当前密码').fill(owner.user.password)
  await owner.page.getByLabel('新密码').fill(nextPassword)
  await owner.page.getByRole('button', { name: '保存新密码' }).click()
  await expect(owner.page.getByText('密码已修改，其他会话已撤销。')).toBeVisible()
  await owner.page.getByRole('button', { name: '退出', exact: true }).click()
  await login(owner.page, { ...owner.user, password: nextPassword })
  await owner.page.setViewportSize({ width: 390, height: 800 })
  await owner.page.goto('/profile/hands/' + hand.hand_id)
  await expect(owner.page.getByLabel('本人历史底牌').locator('.card-face')).toHaveCount(2)
  expect(await owner.page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(391)
  await Promise.all([admin, owner.page, peer.page, another].map(page => page.context().close()))
})

test('3B.1 本人通过档案改密，后台为其他账号签发重置凭证', async ({ browser }) => {
  const bootstrap = await adminPage(browser)
  const { page, user } = await activate(browser, await provision(bootstrap, 'Own Password Administrator', 'admin'))
  const target = await activate(browser, await provision(bootstrap, 'Password Reset Target'))
  await page.goto('/admin/accounts')
  await verifyAdministrator(page, user.password)
  const ownRow = await findAccountRow(page, user.username)
  await expect(ownRow).toBeVisible()
  await expect(ownRow.getByRole('button', { name: '重置密码' })).toHaveCount(0, { timeout: 1500 })
  await expect(ownRow.getByText('当前账号', { exact: true })).toBeVisible()
  await ownRow.getByRole('link', { name: '修改本人密码' }).click()
  await expect(page).toHaveURL(/\/profile\/account$/)
  const replacement = randomBytes(18).toString('hex')
  await page.getByLabel('当前密码').fill(user.password)
  await page.getByLabel('新密码').fill(replacement)
  await page.getByRole('button', { name: '保存新密码' }).click()
  await expect(page.getByText('密码已修改，其他会话已撤销。')).toBeVisible()
  await page.goto('/admin/accounts')
  await expect(page.getByRole('navigation', { name: '管理模块' })).toBeVisible()
  await (await findAccountRow(page, target.user.username)).getByRole('button', { name: '重置密码' }).click()
  await applyConfirmation(page, '隔离测试重置其他玩家')
  const credential = await page.locator('.secret-issue code').innerText()
  await page.context().grantPermissions(['clipboard-read', 'clipboard-write'])
  await page.getByRole('button', { name: '复制并关闭' }).click()
  await expect(page.locator('.secret-issue')).toHaveCount(0)
  expect(await page.evaluate(() => navigator.clipboard.readText())).toBe(credential)
  await call(target.page, '/auth/me', 'GET', undefined, { status: 401 })
  await Promise.all([bootstrap, page, target.page].map(tab => tab.context().close()))
})

test('3B.1 钱包丢回执后在刷新、认证失效及切换管理员时核对同一编号', async ({ browser }) => {
  const bootstrap = await adminPage(browser)
  const primary = await activate(browser, await provision(bootstrap, 'Wallet Origin Administrator', 'admin'))
  const alternate = await activate(browser, await provision(bootstrap, 'Wallet Other Administrator', 'admin'))
  const { page, user } = primary
  const target = (await provision(bootstrap, 'Wallet Receipt Target')).account.player_id
  const walletPath = '/admin/players/' + target + '/wallet'
  const initial = (await call<{ wallet: { balance: number } }>(bootstrap, walletPath)).wallet.balance
  await page.goto('/admin/chips')
  await verifyAdministrator(page, user.password)
  await page.getByLabel('目标 Player ID').fill(target)
  await page.getByRole('button', { name: '查找钱包' }).click()
  await page.getByLabel('调整金额').fill('345')
  await page.getByLabel('调整原因').fill('核对唯一入账')
  await page.getByRole('button', { name: '检查调整' }).click()
  const requests: { id: string; body: string | null }[] = []
  page.on('request', request => {
    if (request.url().endsWith('/admin/wallet-adjustments') && request.method() === 'POST') {
      requests.push({ id: request.headers()['x-request-id'], body: request.postData() })
    }
  })
  const adjust = '**/api/v1/admin/wallet-adjustments'
  await page.route(adjust, async route => {
    expect((await route.fetch()).status()).toBe(201)
    await route.abort()
  }, { times: 1 })
  const retry = page.getByRole('button', { name: '使用原请求确认结果' })
  await applyConfirmation(page)
  await expect(retry).toBeVisible()
  await page.getByRole('link', { name: '玩家管理', exact: true }).click()
  await page.getByRole('link', { name: '筹码管理及流水', exact: true }).click()
  await expect(retry).toBeVisible()
  await page.getByRole('link', { name: '返回游戏' }).click()
  await page.getByRole('link', { name: '管理后台', exact: true }).click()
  await page.getByRole('link', { name: '筹码管理及流水', exact: true }).click()
  await expect(retry).toBeVisible({ timeout: 2000 })
  await page.reload()
  await expect(retry).toBeVisible()
  expect(requests).toHaveLength(1)

  await page.route(adjust, async route => {
    const reply = await route.fetch({ headers: { ...route.request().headers(), 'x-csrf-token': 'invalid' } })
    expect(reply.status()).toBe(403)
    expect((await reply.json()).error.code).toBe('CSRF_INVALID')
    await route.fulfill({ response: reply })
  }, { times: 1 })
  await retry.click()
  await expect(page.getByRole('alert')).toContainText('保留原请求编号')
  await expect(retry).toBeVisible()

  const session = (await call<{ session_id: string }>(page, '/auth/me')).session_id
  updateTestDatabase('UPDATE sessions SET reauthenticated_at=1 WHERE id=?', session)
  await retry.click()
  await verifyAdministrator(page, user.password)
  await expect(retry).toBeVisible()
  const renewed = (await call<{ session_id: string }>(page, '/auth/me')).session_id
  updateTestDatabase("UPDATE sessions SET revoked_at=strftime('%s','now') WHERE id=?", renewed)
  await retry.click()
  await expect(page.getByRole('heading', { name: '登录', exact: true })).toBeVisible()
  await page.goto('/login')
  await login(page, alternate.user)
  await page.goto('/admin/chips')
  await expect(page.getByRole('heading', { name: '永久钱包调整' })).toBeVisible()
  await expect(retry).toHaveCount(0)
  await expect(page.getByText(/^原请求 /)).toHaveCount(0)
  expect(requests).toHaveLength(4)
  await page.getByRole('button', { name: '退出', exact: true }).click()
  await login(page, user)
  await page.goto('/admin/chips')
  await expect(retry).toBeVisible()
  await retry.click()
  await expect(page.getByText(/回执钱包余额/)).toBeVisible()
  expect(requests).toHaveLength(5)
  expect(requests.every(item => item.id === requests[0].id && item.body === requests[0].body)).toBe(true)
  expect((await call<{ wallet: { balance: number } }>(bootstrap, walletPath)).wallet.balance).toBe(initial + 345)
  const ledger = await call<{ id: string }[]>(bootstrap, '/admin/ledger-transactions?player_id=' + target + '&type=ADMIN_ADJUSTMENT')
  const audit = await call<{ request_id: string; action: string; summary: { transaction_id?: string } }[]>(bootstrap, '/admin/audit-logs?limit=100')
  expect(ledger).toHaveLength(1)
  expect(audit.filter(item => item.action === 'wallet.adjust' && item.request_id === requests[0].id).map(item => item.summary.transaction_id)).toEqual([ledger[0].id])
  await page.reload()
  await expect(page.getByRole('heading', { name: '永久钱包调整' })).toBeVisible()
  await expect(retry).toHaveCount(0)
  await Promise.all([bootstrap, page, alternate.page].map(tab => tab.context().close()))
})

test('3B.1 真实注册表单遵守公开开关及邀请码有效期', async ({ browser }) => {
  const admin = await adminPage(browser)
  const { registration_open } = await call<{ registration_open: { value: boolean } }>(admin, '/admin/settings')
  const visitor = await pageFor(browser)
  // This dedicated matrix starts in a fresh rate-limit window of the isolated E2E database.
  updateTestDatabase('UPDATE rate_limits SET reset_at=0 WHERE scope=?', 'registration_ip')
  async function issue() {
    return call<{ id: string; invitation_code: string }>(admin, '/admin/invitations', 'POST')
  }
  async function register(invite: string, status: number, feedback: string) {
    await visitor.goto('/login')
    await visitor.getByRole('button', { name: '注册', exact: true }).click()
    await visitor.getByLabel('用户名').fill('matrix_' + randomBytes(5).toString('hex'))
    await visitor.getByLabel('昵称').fill('Registration Matrix')
    await visitor.getByLabel('密码', { exact: true }).fill(randomBytes(18).toString('hex'))
    if (invite) await visitor.getByLabel(/邀请码/).fill(invite)
    const sent = visitor.waitForResponse(response => response.request().method() === 'POST' && response.url().endsWith('/api/v1/registrations'), { timeout: 8000 })
    await visitor.locator('form button[type=submit], form button:not([type])').last().click()
    const reply = await sent
    expect(reply.status()).toBe(status)
    const data = reply.request().postDataJSON()
    if (invite) expect(data.invitation_code).toBe(invite)
    else expect(data).not.toHaveProperty('invitation_code')
    if (status === 201) await expect(visitor.getByText('账号已创建，请登录。')).toBeVisible()
    else await expect(visitor.getByRole('alert')).toContainText(feedback)
  }
  try {
    expect(registration_open.value).toBe(false)
    await register('', 403, '请输入有效邀请码')
    const closed = await issue()
    await register(closed.invitation_code, 201, '')
    await admin.getByRole('link', { name: '系统设置' }).click()
    await admin.getByLabel('允许无邀请码公开注册').check()
    await expect(admin.getByText('关闭公开注册不影响持有效邀请码注册。')).toBeVisible()
    await admin.getByRole('button', { name: '检查设置修改' }).click()
    await applyConfirmation(admin)
    await expect(admin.getByText('系统设置已保存。')).toBeVisible()
    await register('', 201, '')
    await register((await issue()).invitation_code, 201, '')
    const expired = await issue()
    updateTestDatabase('UPDATE invitations SET created_at=1,expires_at=2 WHERE id=?', expired.id)
    const revoked = await issue()
    await call(admin, '/admin/invitations/' + revoked.id, 'DELETE')
    for (const invite of [randomBytes(32).toString('hex'), expired.invitation_code, closed.invitation_code, revoked.invitation_code]) {
      await register(invite, 422, '邀请码无效、已过期、已使用或已撤销')
    }
  } finally {
    await call(admin, '/admin/settings', 'PATCH', { registration_open: registration_open.value })
    await Promise.all([admin, visitor].map(tab => tab.context().close()))
  }
})

test('3B.1 未知的创建结果可在当前模块核对，切换模块不会自动重发', async ({ browser }) => {
  const admin = await adminPage(browser)
  const posts: { path: string; id: string }[] = []
  admin.on('request', request => {
    const path = new URL(request.url()).pathname
    if (request.method() === 'POST' && ['/api/v1/admin/accounts', '/api/v1/admin/bots'].includes(path)) {
      posts.push({ path, id: request.headers()['x-request-id'] })
    }
  })
  for (const section of ['accounts', 'bots']) {
    await admin.route('**/api/v1/admin/' + section, async route => {
      expect((await route.fetch()).status()).toBe(201)
      await route.abort()
    }, { times: 1 })
  }
  await admin.getByRole('link', { name: '玩家管理', exact: true }).click()
  await admin.getByRole('button', { name: '创建账号' }).click()
  const username = 'receipt_' + randomBytes(4).toString('hex')
  await admin.getByLabel('新账号用户名').fill(username)
  await admin.getByLabel('新账号昵称').fill('Lost Account Receipt')
  await admin.getByRole('button', { name: '创建并签发重置凭证' }).click()
  await applyConfirmation(admin)
  await expect(admin.getByRole('alert')).toContainText('结果待确认')
  await admin.getByRole('button', { name: '核对原请求' }).click()
  await expect(admin.getByText(/凭证原文无法再次读取/)).toBeVisible()
  await expect(admin.locator('.secret-issue')).toHaveCount(0)
  expect(posts.filter(item => item.path.endsWith('/accounts')).map(item => item.id)).toEqual([posts[0].id, posts[0].id])
  const accounts = await call<{ items: { username: string }[] }>(admin, '/admin/accounts?limit=100')
  expect(accounts.items.filter(item => item.username === username)).toHaveLength(1)

  await admin.getByRole('link', { name: '机器人管理', exact: true }).click()
  await admin.getByRole('button', { name: '创建机器人' }).click()
  const bot = 'Lost Bot ' + randomBytes(2).toString('hex')
  await admin.getByLabel('机器人名称').fill(bot)
  await admin.getByRole('button', { name: '检查机器人配置' }).click()
  await applyConfirmation(admin)
  await expect(admin.getByRole('alert')).toContainText('结果待确认')
  await admin.getByRole('link', { name: '邀请码管理', exact: true }).click()
  await admin.getByRole('link', { name: '机器人管理', exact: true }).click()
  await expect(admin.getByRole('row').filter({ hasText: bot })).toHaveCount(1)
  expect(posts.filter(item => item.path.endsWith('/bots'))).toHaveLength(1)
  await admin.context().close()
})

test('3B.2 注册、档案改密及管理员凭证兑换统一使用新密码规则', async ({ browser }) => {
  const admin = await adminPage(browser)
  const player = await pageFor(browser)
  // Start a new registration window in the disposable database after the earlier registration matrix.
  updateTestDatabase("UPDATE rate_limits SET reset_at=0 WHERE scope='registration_ip'")
  const invitation = await call<{ invitation_code: string }>(admin, '/admin/invitations', 'POST')
  const user = { username: 'length_' + randomBytes(5).toString('hex'), password: randomBytes(3).toString('hex') }
  const message = '新密码须至少包含 6 个字符，最多 72 个 UTF-8 字节，且不能包含空字符（NUL）。'
  const short = '🂡'.repeat(5)
  await player.getByRole('button', { name: '注册', exact: true }).click()
  await player.getByLabel('用户名').fill(user.username)
  await player.getByLabel('昵称').fill('Password fixture')
  await player.getByLabel(/邀请码/).fill(invitation.invitation_code)
  for (const invalid of [short, '界'.repeat(24) + 'a']) {
    await player.getByLabel('密码', { exact: true }).fill(invalid)
    await player.getByRole('button', { name: '注册账号' }).click()
    await expect(player.getByRole('alert')).toHaveText(message)
  }
  await player.getByLabel('密码', { exact: true }).fill(user.password)
  await player.getByRole('button', { name: '注册账号' }).click()
  await expect(player.getByText('账号已创建，请登录。')).toBeVisible()
  await login(player, user)
  const stale = await pageFor(browser, user)
  await player.goto('/profile/account')
  const next = '🂡'.repeat(6)
  await player.getByLabel('当前密码').fill(user.password)
  await player.getByLabel('新密码').fill(short)
  await player.getByRole('button', { name: '保存新密码' }).click()
  await expect(player.getByRole('alert')).toHaveText(message)
  await player.getByLabel('新密码').fill(next)
  await player.getByRole('button', { name: '保存新密码' }).click()
  await expect(player.getByText('密码已修改，其他会话已撤销。')).toBeVisible()
  await call(stale, '/players/me', 'GET', undefined, { status: 401 })
  await call(player, '/auth/logout', 'POST')
  await player.goto('/login')
  await login(player, { ...user, password: next })

  const created = await provision(admin, 'Password Admin', 'admin')
  const operator = await pageFor(browser)
  await operator.getByRole('button', { name: '使用重置凭证' }).click()
  await operator.getByLabel('一次性重置凭证').fill(created.reset_credential)
  await operator.getByRole('button', { name: '兑换重置凭证' }).click()
  await expect(operator.getByRole('heading', { name: '设置新密码' })).toBeVisible()
  const operatorPassword = '密'.repeat(6)
  await operator.getByLabel('新密码').fill(short)
  await operator.getByRole('button', { name: '保存新密码' }).click()
  await expect(operator.getByRole('alert')).toHaveText(message)
  await operator.getByLabel('新密码').fill(operatorPassword)
  await operator.getByRole('button', { name: '保存新密码' }).click()
  await expect(operator.getByRole('heading', { name: '游戏大厅' })).toBeVisible()
  await operator.goto('/admin')
  await verifyAdministrator(operator, operatorPassword)
  await call(operator, '/auth/logout', 'POST')
  await operator.goto('/login')
  await login(operator, { username: created.account.username, password: operatorPassword })
  await operator.goto('/admin')
  await expect(operator.getByRole('navigation', { name: '管理模块' })).toBeVisible()
  await Promise.all([admin, player, stale, operator].map(page => page.context().close()))
})
