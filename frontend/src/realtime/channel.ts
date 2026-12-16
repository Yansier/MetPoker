import { api, ApiError, requestId, roomPath, write } from '../api/client'
import type { Json } from '../api/client'
import type { Room } from '../types'
import { applyBatches, record, snapshot } from './projection'

export type Connection = 'idle' | 'ticket' | 'opening' | 'authenticating' | 'syncing' | 'live' | 'retrying' | 'closed'
export type Update = { room: Room; serverTime: string; receivedAt: number; animate: boolean }
export type Command = Json & { request_id: string; type: string; room_id: string; payload: Json }
type Events = {
  status: (state: Connection) => void
  update: (update: Update) => void
  error: (code: string) => void
  resolved: (request: Command, outcome: Json | null, error?: string) => void
  invalidate: () => void
}

export class RoomChannel {
  private socket: WebSocket | null = null
  private timer?: ReturnType<typeof setTimeout>
  private watchdog?: ReturnType<typeof setTimeout>
  private commandTimer?: ReturnType<typeof setTimeout>
  private lifetime = 0
  private attempts = 0
  private room: Room | null = null
  private synced = false
  private syncId: string | null = null
  private command: { message: Command; attempts: number } | null = null
  private stopped = false

  constructor(private id: string, private player: string, private events: Events,
    private createSocket = (url: string) => new WebSocket(url),
    private ticket = (id: string) => api<{ ticket?: string }>(write('POST', roomPath(id) + '/ws-tickets'))) {
    try {
      const saved = record(JSON.parse(sessionStorage.getItem(this.pendingKey()) ?? 'null'))
      if (saved?.type === 'game.action' && saved.room_id === id && typeof saved.request_id === 'string'
          && typeof saved.hand_id === 'string' && typeof saved.turn_id === 'string' && record(saved.payload)) {
        this.command = { message: saved as Command, attempts: 0 }
      }
    } catch { /* A cleared or unavailable session store leaves the in-memory command path intact. */ }
  }

  get hasPending() { return this.command !== null }

  private pendingKey() { return 'metpoker.action:' + this.player + ':' + this.id }

  start() {
    if (this.stopped) return
    this.closeSocket()
    const lifetime = this.lifetime
    this.events.status('ticket')
    void this.open(lifetime)
  }

  private async open(lifetime: number) {
    try {
      let issued = await this.ticket(this.id)
      if (lifetime !== this.lifetime) return
      // A completed secret issuance cannot be replayed with the same ticket.
      if (!issued.ticket) issued = await this.ticket(this.id)
      if (lifetime !== this.lifetime) return
      if (!issued.ticket) throw new ApiError('SERVICE_RECOVERING', 503)
      const url = new URL('/ws', location.origin)
      url.protocol = url.protocol === 'https:' ? 'wss:' : 'ws:'
      const socket = this.createSocket(url.href)
      this.socket = socket
      this.events.status('opening')
      this.timeout(lifetime, 8_000)
      socket.onopen = () => {
        if (lifetime !== this.lifetime) return
        this.events.status('authenticating')
        this.send({ type: 'session.authenticate', room_id: this.id, payload: { ticket: issued.ticket } })
      }
      socket.onmessage = ({ data }) => {
        if (lifetime !== this.lifetime) return
        try { this.receive(JSON.parse(data), lifetime) } catch { this.sync(true) }
      }
      socket.onclose = ({ code }) => {
        if (lifetime !== this.lifetime) return
        if (code === 4003 || code === 4001) this.fail('AUTH_REQUIRED')
        else if (code === 4010) {
          this.finish()
          this.events.invalidate()
        }
        else this.retry()
      }
      socket.onerror = () => { if (lifetime === this.lifetime) this.retry() }
    } catch (error) {
      if (lifetime !== this.lifetime) return
      if (error instanceof ApiError && error.status >= 400 && error.status < 500 && error.status !== 429) this.fail(error.code)
      else this.retry()
    }
  }

  private receive(data: unknown, lifetime: number) {
    const frame = record(data)
    const payload = record(frame?.payload)
    if (!frame || !payload) { this.sync(true); return }
    if (frame.type === 'connection.ping') {
      this.send({ type: 'connection.pong', payload: { ping_id: payload.ping_id } })
      return
    }
    if (frame.room_id !== this.id) { this.sync(true); return }
    if (frame.type === 'room.snapshot' || frame.type === 'room.events') {
      const recovering = !this.synced
      if (recovering && frame.type === 'room.events') {
        this.syncId = null
        this.sync(true)
        return
      }
      const next = frame.type === 'room.snapshot'
        ? snapshot(payload, this.id, this.player) : this.room && applyBatches(this.room, payload, this.player)
      if (!next) { this.sync(true); return }
      if (this.room && next.state_version < this.room.state_version) { this.sync(true); return }
      this.room = next
      this.synced = true
      this.syncId = null
      this.attempts = 0
      clearTimeout(this.watchdog)
      this.events.update({
        room: next, serverTime: typeof frame.server_time === 'string' ? frame.server_time : new Date().toISOString(),
        receivedAt: performance.now(), animate: !recovering,
      })
      if (next.status === 'closed' || next.status === 'quarantined') { this.finish(); return }
      this.events.status('live')
      if (this.command && recovering) this.dispatch(lifetime)
      return
    }
    if (frame.type === 'command.accepted' || frame.type === 'game.action.accepted' || frame.type === 'command.rejected') {
      const code = typeof payload.code === 'string' ? payload.code : 'VALIDATION_ERROR'
      if (frame.type === 'command.rejected' && code === 'AUTH_REQUIRED') { this.fail(code); return }
      if (this.command && this.command.message.request_id === frame.request_id) {
        if (frame.type === 'command.rejected' && ['DATABASE_BUSY', 'SERVICE_RECOVERING'].includes(code)) {
          this.retry()
        } else {
          const command = this.command.message
          this.command = null
          clearTimeout(this.commandTimer)
          if (command.type === 'game.action') {
            try { sessionStorage.removeItem(this.pendingKey()) } catch { /* Storage can be unavailable. */ }
          }
          this.events.resolved(command, frame.type === 'command.rejected' ? null : payload,
            frame.type === 'command.rejected' ? code : undefined)
        }
      } else if (frame.request_id === this.syncId || (!this.synced && frame.type === 'command.rejected')) {
        this.retry()
      }
      return
    }
    this.sync(true)
  }

  sync(force = false) {
    if (!this.socket || this.socket.readyState !== 1 || this.syncId) return
    this.synced = false
    this.events.status('syncing')
    this.syncId = requestId()
    this.send({ type: 'room.sync.request', room_id: this.id, request_id: this.syncId,
      payload: { last_seen_version: force ? 0 : this.room?.state_version ?? 0 } })
    this.timeout(this.lifetime, 6_000)
  }

  submit(type: string, payload: Json, envelope: Json = {}) {
    if (!this.synced || this.command || !this.socket || this.socket.readyState !== 1) return false
    this.command = { message: { ...envelope, type, room_id: this.id, request_id: requestId(), payload }, attempts: 0 }
    if (type === 'game.action') {
      try { sessionStorage.setItem(this.pendingKey(), JSON.stringify(this.command.message)) } catch { /* The live connection retains the same command. */ }
    }
    this.dispatch(this.lifetime)
    return true
  }

  private dispatch(lifetime: number) {
    const pending = this.command
    if (!pending) return
    if (++pending.attempts > 3) {
      this.events.error('NETWORK')
      return
    }
    this.send(pending.message)
    clearTimeout(this.commandTimer)
    this.commandTimer = setTimeout(() => {
      if (lifetime === this.lifetime && this.command === pending && this.synced) {
        this.retry()
      }
    }, 5_000)
  }

  private send(data: Json) {
    if (this.socket?.readyState === 1) this.socket.send(JSON.stringify(data))
  }

  private timeout(lifetime: number, milliseconds: number) {
    clearTimeout(this.watchdog)
    this.watchdog = setTimeout(() => { if (lifetime === this.lifetime) this.retry() }, milliseconds)
  }

  private retry() {
    if (this.stopped) return
    this.closeSocket()
    this.events.invalidate()
    this.events.status('retrying')
    if (++this.attempts > 6) { this.events.error('SERVICE_RECOVERING'); return }
    this.timer = setTimeout(() => this.start(), Math.min(5_000, 250 * 2 ** (this.attempts - 1)))
  }

  private fail(code: string) {
    this.finish()
    this.events.invalidate()
    this.events.error(code)
  }

  reconnect() {
    this.attempts = 0
    if (this.command) this.command.attempts = 0
    this.start()
  }

  private closeSocket() {
    ++this.lifetime
    clearTimeout(this.timer)
    clearTimeout(this.watchdog)
    this.synced = false
    clearTimeout(this.commandTimer)
    this.syncId = null
    this.room = null
    const socket = this.socket
    this.socket = null
    if (socket) {
      socket.onopen = socket.onmessage = socket.onerror = socket.onclose = null
      socket.close()
    }
  }

  private finish() {
    this.closeSocket()
    this.events.status('closed')
  }

  stop() {
    this.stopped = true
    this.finish()
    this.command = null
  }
}
