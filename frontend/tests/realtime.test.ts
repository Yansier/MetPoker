import { describe, expect, it, vi } from 'vitest'
import { RoomChannel } from '../src/realtime/channel'
import { applyBatches, snapshot } from '../src/realtime/projection'

const base = {
  room_id: 'r', code: 'join', state_version: 2, type: 'practice', config: { small_blind: 50 },
  status: 'active', viewer_is_owner: true, viewer_role: 'spectator', seats: [], queued_results: [],
  hand: { hand_id: 'h', board: [], players: [], pot_awards: [], hole_cards: ['AS', 'KS'], deck: ['AH'] },
}

describe('authority snapshots and public batches', () => {
  it('replaces old private fields and rejects an unsafe projection', () => {
    const own = snapshot({ ...base, viewer_role: 'seated', seats: [{ player_id: 'p' }],
      hand: { ...base.hand, players: [{ player_id: 'p', hole_cards: ['AH'] }] } }, 'r', 'p')!
    expect(own.hand?.hole_cards).toEqual(['AS', 'KS'])
    expect(own.hand?.players[0]).not.toHaveProperty('hole_cards')
    expect(own.hand).not.toHaveProperty('deck')
    const newView = snapshot(base, 'r', 'p')!
    expect(newView.hand).not.toHaveProperty('hole_cards')
    expect(applyBatches(own, { room_id: 'r', state_version: 3, batches: [{ ...base, state_version: 3 }] }, 'p')).toBeNull()
  })

  it('applies only continuous batches and advances private-only versions', () => {
    const view = snapshot(base, 'r', 'p')!
    const batches = [
      { room_id: 'r', state_version: 3, type: 'projection.advanced' },
      { ...base, state_version: 4, config: { small_blind: 100 }, viewer_is_owner: false },
    ]
    const result = applyBatches(view, { room_id: 'r', state_version: 4, batches }, 'p')!
    expect(result.config.small_blind).toBe(100)
    expect(result.viewer_is_owner).toBe(false)
    expect(result.hand).not.toHaveProperty('hole_cards')
    expect(applyBatches(view, { room_id: 'r', state_version: 4, batches: batches.slice(1) }, 'p')).toBeNull()
    expect(view.state_version).toBe(2)
  })

  it('isolates callbacks from the previous connection, obtains new tickets and replays the identical command', async () => {
    const sockets: { onopen: (() => void) | null; onmessage: ((msg: { data: string }) => void) | null; sent: unknown[] }[] = []
    const socketFactory = () => {
      const socket = { onopen: null, onmessage: null, sent: [] as unknown[], readyState: 1, close() {},
        send(data: string) { this.sent.push(JSON.parse(data)) } }
      sockets.push(socket)
      return socket as unknown as WebSocket
    }
    const updated = vi.fn()
    const ticket = vi.fn().mockResolvedValue({ ticket: 'ticket-value' })
    const channel = new RoomChannel('r', 'p', { status() {}, update: updated, error() {}, resolved() {}, invalidate() {} }, socketFactory, ticket)
    function deliver(socket: typeof sockets[number]) {
      socket.onmessage?.({ data: JSON.stringify({ type: 'room.snapshot', room_id: 'r', payload: base }) })
    }
    channel.start()
    await Promise.resolve()
    const first = sockets[0]
    first.onopen?.()
    deliver(first)
    expect(channel.submit('room.ready', { ready: true })).toBe(true)
    const dispatch = first.sent[1]
    const late = first.onmessage
    channel.reconnect()
    await Promise.resolve()
    late?.({ data: JSON.stringify({ type: 'room.snapshot', room_id: 'r', payload: { ...base, state_version: 200 } }) })
    sockets[1].onopen?.()
    deliver(sockets[1])
    expect(ticket).toHaveBeenCalledTimes(2)
    expect(updated).toHaveBeenCalledTimes(2)
    expect(sockets[1].sent[1]).toEqual(dispatch)
    channel.stop()
  })
})
