import { expect, test } from '@playwright/test'
import type { Browser, Page } from '@playwright/test'
import { randomBytes, randomUUID } from 'node:crypto'
import { readFileSync } from 'node:fs'
import type { Room } from '../src/types'
import { statePath } from './teardown'

const state = () => JSON.parse(readFileSync(statePath(), 'utf8')) as { origin: string; username: string; password: string }
const endpoint = (id: string) => '/rooms/' + id
type User = { username: string; password: string; name?: string; account?: string; player?: string }
type Command = Record<string, unknown>
const faults = new WeakMap<Page, string[]>()

async function pageFor(browser: Browser, user?: User) {
  const context = await browser.newContext({ baseURL: state().origin, viewport: { width: 1440, height: 900 } })
  const page = await context.newPage()
  const errors: string[] = []
  page.on('pageerror', error => errors.push(error.message))
  faults.set(page, errors)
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
  await page.getByLabel('用户名').fill(user.username)
  await page.getByLabel('密码', { exact: true }).fill(user.password)
  await page.getByRole('button', { name: '登录', exact: true }).last().click()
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
async function userFrom(admin: Page) {
  const { invitation_code } = await call<{ invitation_code: string }>(admin, '/admin/invitations', 'POST')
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
async function addBot(page: Page, id: string, seat: number) {
  const directory = await call<{ items: { player_id: string; available: boolean }[] }>(page, endpoint(id) + '/bots')
  const selection = directory.items.find(bot => bot.available)
  expect(selection).toBeTruthy()
  await call(page, endpoint(id) + '/bots', 'POST', { seat_no: seat, player_id: selection!.player_id, amount: 5000 })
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
  for (let i = 0; i < 58; ++i) {
    const state = await room(owner, id)
    if (state.hand?.phase === 'SETTLED') return state.hand
    for (const actor of actors) {
      if (await clickAction(actor, names)) break
    }
    await new Promise(done => setTimeout(done, 260))
  }
  throw new Error('The authoritative hand did not settle.')
}
async function guest(browser: Browser, name: string) {
  const page = await pageFor(browser)
  await page.getByRole('button', { name: '游客', exact: true }).click()
  await page.getByLabel('昵称').fill(name)
  await page.getByRole('button', { name: '以游客进入' }).click()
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
  await cleanup(owner, id)
  await Promise.all([admin, ...pages].map(page => page.context().close()))
})

test('旁观者同步设置和房主转移，U 完成强制改密后进入大厅', async ({ browser }) => {
  const admin = await pageFor(browser, state())
  const owner = await pageFor(browser, await userFrom(admin))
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
  const owner = await guest(browser, 'Layout Visitor')
  const id = await create(owner, 'practice', { max_seats: 2 })
  for (let count = 2; count <= 9; ++count) {
    if (count !== 2) await call(owner, endpoint(id), 'PATCH', { max_seats: count })
    await expect(owner.locator('[data-seat-number]')).toHaveCount(count)
    if (count !== 6 && count !== 9) continue
    if (count === 6) await buy(owner, id, 1)
    for (let seat = count === 6 ? 2 : 7; seat <= count; ++seat) await addBot(owner, id, seat)
    await expect(owner.locator('.seat-card')).toHaveCount(count)
    for (const [width, height] of [[1440,900],[1280,720],[1024,768],[390,844],[360,800]]) {
      await owner.setViewportSize({ width, height })
      const layout = await owner.locator('.seat-card').evaluateAll(cards => ({
        overflow: document.documentElement.scrollWidth > window.innerWidth,
        overlap: cards.some((a, i) => cards.slice(i + 1).some(b => {
          const x = a.getBoundingClientRect(), y = b.getBoundingClientRect()
          return Math.min(x.right, y.right) - Math.max(x.left, y.left) > 2 && Math.min(x.bottom, y.bottom) - Math.max(x.top, y.top) > 2
        })),
      }))
      expect(layout, count + ' seats at ' + width).toEqual({ overflow: false, overlap: false })
      await expect(owner.getByRole('button', { name: '准备', exact: true })).toBeVisible()
      if (count === 9 && (width === 1440 || width === 390)) {
        await owner.screenshot({ path: testInfo.outputPath('table-' + width + '.png'), animations: 'disabled' })
      }
    }
  }
  await ready(owner, id)
  await expect.poll(async () => (await room(owner, id)).hand?.players?.length).toBe(9)
  for (const width of [1440, 390, 360]) {
    await owner.setViewportSize({ width, height: width > 500 ? 900 : 844 })
    await expect(owner.locator('.seat-holding .card-face')).toHaveCount(2)
    const clipped = await owner.locator('.table-shell').evaluate(table => {
      const bounds = table.getBoundingClientRect()
      return [...table.querySelectorAll('.seat-holding .poker-card')].some(card => {
        const box = card.getBoundingClientRect()
        return box.left < bounds.left || box.top < bounds.top || box.right > bounds.right || box.bottom > bounds.bottom
      })
    })
    expect(clipped, 'active cards at ' + width).toBe(false)
  }
  await owner.getByRole('button', { name: '离开房间' }).click()
  await expect(owner.getByRole('heading', { name: '游戏大厅' })).toBeVisible()
  expect(faults.get(owner)).toEqual([])
  await owner.context().close()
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
