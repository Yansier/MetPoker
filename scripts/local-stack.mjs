import { spawn, spawnSync } from 'node:child_process'
import { randomBytes, randomInt, randomUUID } from 'node:crypto'
import { closeSync, existsSync, mkdirSync, mkdtempSync, openSync, readFileSync, rmSync, unlinkSync, writeFileSync } from 'node:fs'
import { createServer } from 'node:net'
import { tmpdir } from 'node:os'
import { dirname, join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import { setTimeout as delay } from 'node:timers/promises'

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..')
const frontend = join(root, 'frontend')
const backend = join(root, 'backend')
const preview = join(root, 'var', 'frontend-preview')
const mode = process.argv[2]
const test = mode === 'test'
const marker = join(preview, 'running.json')
const requestStop = join(preview, 'stop-request')
const frontendPort = Number(process.env.METPOKER_FRONTEND_PORT ?? (test ? 15173 : 5173))

if (mode === 'stop') {
  if (existsSync(marker)) {
    const { instance } = JSON.parse(readFileSync(marker, 'utf8'))
    writeFileSync(requestStop, instance)
    for (let wait = 0; wait < 160 && existsSync(marker); ++wait) await delay(250)
    if (existsSync(marker)) throw new Error('Preview did not acknowledge the stop request.')
    console.log('MetPoker preview stopped.')
  }
} else if (mode === 'preview' || mode === 'test') {
  await run()
} else {
  throw new Error('Expected preview, stop, or test.')
}

async function run() {
  const origin = 'http://127.0.0.1:' + frontendPort
  if (!Number.isInteger(frontendPort) || frontendPort < 1024 || frontendPort > 65535) throw new Error('Invalid preview port.')
  const php = process.env.METPOKER_PHP || 'php'
  const vite = join(frontend, 'node_modules', 'vite', 'bin', 'vite.js')
  if (!existsSync(vite) || !existsSync(join(backend, 'vendor', 'autoload.php'))) throw new Error('Run npm ci and composer install first.')
  const directory = test ? mkdtempSync(join(tmpdir(), 'metpoker-e2e-')) : preview
  mkdirSync(directory, { recursive: true, mode: 0o700 })
  const testState = join(frontend, '.cache', 'e2e-' + frontendPort + '.json')
  const testStop = join(directory, 'stop-request')
  const instance = randomUUID()
  const children = []
  let stopWatcher
  let active = false
  let finishing
  let env
  const requested = [frontendPort,
    Number(process.env.METPOKER_HTTP_PORT ?? (test ? 0 : 8080)),
    Number(process.env.METPOKER_WS_PORT ?? (test ? 0 : 8790)),
    Number(process.env.METPOKER_IPC_PORT ?? (test ? 0 : 8791))]
  try {
    if (!test && existsSync(marker)) throw new Error('Preview already has an ownership marker. Use dev-stop before starting another preview.')
    const [, http, ws, ipc] = await reserve(requested)
    env = {
      ...process.env, METPOKER_DB: join(directory, 'metpoker.sqlite'), METPOKER_KEY_FILE: join(directory, 'app.key'),
      METPOKER_ENV: test ? 'testing' : 'development', METPOKER_TEST_LOOPBACK: '1', METPOKER_ORIGIN: origin,
      METPOKER_WS_PORT: String(ws), METPOKER_IPC_PORT: String(ipc),
      METPOKER_HTTP_TARGET: 'http://127.0.0.1:' + http, METPOKER_WS_TARGET: 'ws://127.0.0.1:' + ws,
      METPOKER_VITE_CACHE: join(directory, 'vite-cache'),
      METPOKER_WS_CERT: '', METPOKER_WS_PRIVATE_KEY: '', METPOKER_WS_TLS_TERMINATED: '',
    }
    delete env.METPOKER_DEV_SECRET
    const username = 'metpoker_admin'
    const password = test ? randomBytes(20).toString('hex') : process.env.METPOKER_DEV_SECRET
    delete process.env.METPOKER_DEV_SECRET
    if (!existsSync(env.METPOKER_KEY_FILE)) cli(['bin/metpoker.php', 'key:create'])
    cli(['bin/metpoker.php', 'db:migrate'])
    const adminMarker = join(directory, 'admin-initialized')
    if (!existsSync(adminMarker)) {
      if (!password) throw new Error('An administrator password is required on first initialization.')
      cli(['bin/metpoker.php', 'admin:create', username, 'MetPoker 房主'], password)
      writeFileSync(adminMarker, 'initialized\n', { flag: 'wx', mode: 0o600 })
    }
    const mapping = join(directory, 'bots.json')
    if (!existsSync(mapping)) {
      const styles = ['tight_passive', 'tight_aggressive', 'loose_passive', 'loose_aggressive', 'bluffer', 'balanced']
      const roles = [...styles, ...styles]
      for (let i = roles.length - 1; i > 0; --i) {
        const other = randomInt(i + 1)
        const value = roles[i]
        roles[i] = roles[other]
        roles[other] = value
      }
      writeFileSync(mapping, JSON.stringify(Object.fromEntries(roles.map((role, index) => [
        'slot-' + String(index + 1).padStart(2, '0'), role,
      ]))), { mode: 0o600, flag: 'wx' })
    }
    cli(['bin/metpoker.php', 'bots:init'], readFileSync(mapping, 'utf8'))
    const authority = launch(php, ['bin/realtime.php', 'start'], backend, 'authority')
    await until('authority', () => {
      const status = spawnSync(php, ['bin/realtime.php', 'status'], { cwd: backend, env, encoding: 'utf8', timeout: 1500 })
      return status.status === 0 && JSON.parse(status.stdout).ready
    })
    active = true
    launch(php, ['-S', '127.0.0.1:' + http, '-t', 'public', 'public/index.php'], backend, 'http')
    launch(process.execPath, [vite, '--host', '127.0.0.1', '--port', String(frontendPort)], frontend, 'vite')
    await until('Vite HTTP bridge', async () => {
      const response = await fetch(origin + '/api/v1/auth/csrf', { signal: AbortSignal.timeout(1200) })
      if (!response.ok) throw new Error('HTTP ' + response.status)
      return true
    })
    if (test) {
      mkdirSync(dirname(testState), { recursive: true })
      writeFileSync(testState, JSON.stringify({ origin, username, password, instance, stop: testStop }), { mode: 0o600 })
      stopWatcher = setInterval(() => {
        if (existsSync(testStop) && readFileSync(testStop, 'utf8') === instance) void stop()
      }, 150)
    } else {
      writeFileSync(marker, JSON.stringify({ instance, origin, launcher: process.pid, authority: authority.pid }), { flag: 'wx' })
      stopWatcher = setInterval(() => {
        if (existsSync(requestStop) && readFileSync(requestStop, 'utf8') === instance) void stop()
      }, 150)
    }
    process.on('SIGINT', stop)
    process.on('SIGTERM', stop)
    console.log('MetPoker ready at ' + origin)
  } catch (error) {
    if (test) {
      for (const name of ['authority', 'http', 'vite']) {
        const log = join(directory, name + '.log')
        if (existsSync(log)) console.error(name + ': ' + readFileSync(log, 'utf8').split('\n').slice(-8).join('\n'))
      }
    }
    await stop()
    throw error
  }

  function cli(args, input) {
    const result = spawnSync(php, args, { cwd: backend, env, input, encoding: 'utf8', timeout: 20_000, windowsHide: true })
    if (result.status !== 0) throw new Error(args.at(-1) + ' failed: ' + (result.stderr || result.error?.message || '').trim())
    return result.stdout
  }
  function launch(executable, args, cwd, name) {
    const log = openSync(join(directory, name + '.log'), 'a', 0o600)
    const child = spawn(executable, args, { cwd, env, stdio: ['ignore', log, log], windowsHide: true })
    closeSync(log)
    children.push(child)
    child.on('error', () => { if (active) void stop() })
    return child
  }
  function stop() {
    finishing ??= (async () => {
      clearInterval(stopWatcher)
      const authority = children[0]
      if (active && authority?.exitCode === null) {
        try { cli(['bin/realtime.php', 'drain']) } catch { /* The owned process may have already exited. */ }
        for (let time = 0; time < 150 && authority.exitCode === null; ++time) await delay(100)
      }
      for (const child of [...children].reverse()) if (child.exitCode === null) child.kill()
      await Promise.all(children.map(child => child.exitCode !== null || child.signalCode ? null
        : new Promise(done => { child.once('close', done); setTimeout(done, 1000).unref() })))
      if (test) {
        if (existsSync(testState)) unlinkSync(testState)
        if (dirname(resolve(directory)) === resolve(tmpdir()) && directory.startsWith(join(tmpdir(), 'metpoker-e2e-'))) {
          rmSync(directory, { recursive: true, force: true, maxRetries: 4, retryDelay: 50 })
        }
      } else if (existsSync(marker) && JSON.parse(readFileSync(marker, 'utf8')).instance === instance) {
        unlinkSync(marker)
        if (existsSync(requestStop)) unlinkSync(requestStop)
      }
    })()
    return finishing
  }
}

async function reserve(requested) {
  const listeners = []
  try {
    for (const port of requested) {
      const listener = createServer()
      await new Promise((ready, reject) => {
        listener.once('error', reject)
        listener.listen(port, '127.0.0.1', ready)
      })
      listeners.push(listener)
    }
    return listeners.map(listener => listener.address().port)
  } finally {
    for (const listener of listeners) await new Promise(ready => listener.close(ready))
  }
}
async function until(name, probe) {
  let last
  for (let attempt = 0; attempt < 60; ++attempt) {
    try { if (await probe()) return } catch (error) { last = error }
    await delay(200)
  }
  throw new Error(name + ' health check failed' + (last ? ': ' + last.message : '. Review the local service logs.'))
}
