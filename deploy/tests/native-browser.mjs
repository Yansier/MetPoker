import assert from 'node:assert/strict'
import { createRequire } from 'node:module'

const require = createRequire(new URL('../../frontend/package.json', import.meta.url))
const { chromium, expect } = require('@playwright/test')
const browser = await chromium.launch({ args: ['--host-resolver-rules=MAP metpoker.test 127.0.0.1'] })
const context = await browser.newContext()
const page = await context.newPage()
const origin = 'https://metpoker.test'
const loginTraffic = []
const loginPath = new Set(['/api/v1/auth/csrf', '/api/v1/auth/login', '/api/v1/auth/me'])
page.on('response', response => {
  const path = new URL(response.url()).pathname
  if (loginPath.has(path)) loginTraffic.push(`${response.request().method()} ${path} ${response.status()}`)
})
page.on('requestfailed', request => {
  const path = new URL(request.url()).pathname
  if (loginPath.has(path)) loginTraffic.push(`${request.method()} ${path} ${request.failure()?.errorText}`)
})

async function call(path, method = 'GET', data, actor = page) {
  const headers = {}
  if (method !== 'GET') {
    const csrf = (await actor.context().cookies()).find(cookie => cookie.name === 'metpoker_csrf')
    headers['X-Request-ID'] = crypto.randomUUID()
    headers['X-CSRF-Token'] = csrf.value
  }
  const result = await actor.evaluate(async ({ path, method, data, headers }) => {
    const body = method === 'GET' ? undefined : JSON.stringify(data ?? {})
    if (body !== undefined) headers['Content-Type'] = 'application/json'
    const response = await fetch('/api/v1' + path, { method, body, headers })
    return { ok: response.ok, status: response.status, payload: await response.json() }
  }, { path, method, data, headers })
  assert.equal(result.ok, true, method + ' ' + path + ' ' + result.status)
  return result.payload.data
}

async function playRoom(actor, type) {
  const { room_id } = await call('/rooms', 'POST', { type, auto_next_hand: false }, actor)
  const room = '/rooms/' + room_id
  await actor.goto(origin + room)
  await expect(actor.getByText('实时已连接')).toBeVisible()
  await call(room + '/seats/1/requests', 'POST', { amount: 5000 }, actor)
  const bots = await call(room + '/bots', 'GET', undefined, actor)
  const bot = bots.items.find(item => item.available)
  await call(room + '/bots', 'POST', { seat_no: 2, player_id: bot.player_id, amount: 5000 }, actor)
  await call(room + '/ready', 'POST', { ready: true }, actor)
  await expect.poll(async () => {
    const current = await call(room, 'GET', undefined, actor)
    if (current.hand?.phase === 'SETTLED') return true
    const action = actor.getByRole('button', { name: /^(过牌|弃牌|跟注 .*)$/ }).first()
    if (await action.count() && await action.isEnabled()) await action.click()
    return false
  }, { timeout: 45_000, intervals: [500] }).toBe(true)
  await call(room + '/close', 'POST', undefined, actor)
  await expect.poll(async () => (await call(room, 'GET', undefined, actor)).status).toBe('closed')
}

try {
  await page.goto(origin + '/login')
  await page.getByLabel('用户名').fill('ci_admin')
  await page.getByLabel('密码', { exact: true }).fill(process.env.METPOKER_QA_PASSWORD)
  const login = page.waitForResponse(response => new URL(response.url()).pathname === '/api/v1/auth/login'
    && response.request().method() === 'POST', { timeout: 12_000 })
  const [receipt] = await Promise.all([login, page.locator('form').getByRole('button', { name: '登录', exact: true }).click()])
  assert.equal(await receipt.request().headerValue('origin'), origin, 'Same-origin login must send its actual Origin')
  assert.equal(receipt.status(), 200, 'HTTPS login HTTP status')
  await expect(page.getByRole('heading', { name: '游戏大厅' })).toBeVisible()
  await call('/admin/overview')
  await page.goto(origin + '/profile/account')
  await expect(page.getByRole('heading', { name: '账号资料' })).toBeVisible()
  await page.getByLabel('当前密码').fill(process.env.METPOKER_QA_PASSWORD)
  await page.getByLabel('新密码').fill(crypto.randomUUID())
  await page.getByRole('button', { name: '保存新密码' }).click()
  await expect(page.getByText('密码已修改，其他会话已撤销。')).toBeVisible()
  for (const type of ['normal', 'practice']) {
    const before = (await call('/players/me')).wallet
    await playRoom(page, type)
    const after = (await call('/players/me')).wallet
    assert.equal(after.escrow_balance, 0)
    if (type === 'practice') assert.deepEqual(after, before)
  }
  const guest = await browser.newPage()
  try {
    await guest.goto(origin + '/login')
    await guest.getByRole('button', { name: '游客', exact: true }).click()
    await guest.getByLabel('昵称').fill('Gateway guest')
    await guest.getByRole('button', { name: '以游客进入' }).click()
    await expect(guest.getByRole('heading', { name: '游戏大厅' })).toBeVisible()
    await playRoom(guest, 'practice')
  } finally {
    await guest.context().close()
  }
  const { room_id } = await call('/rooms', 'POST', { type: 'normal', pause_next_hand: true })
  await call('/rooms/' + room_id + '/seats/1/requests', 'POST', { amount: 5000 })
  assert.equal((await call('/players/me')).wallet.escrow_balance, 5000)
  console.log(`TLS Chromium ${browser.version()} verified admin login and change, WSS, mixed play and guest practice.`)
} catch (error) {
  console.error('Login API', loginTraffic)
  console.error('Browser notification', await page.getByRole('alert').allTextContents())
  console.error('Browser secure context', await page.evaluate(() => isSecureContext))
  throw error
} finally {
  await browser.close()
}
