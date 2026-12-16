import { describe, expect, it, vi } from 'vitest'
import { AudioService, EventCursor, audioPreference } from '../src/realtime/audio'
import { snapshot } from '../src/realtime/projection'
import type { DirectoryBot, Hand, TableEvent } from '../src/types'
import { orderedBots } from '../src/utils/botFill'
import { actionLabel, seatActions, signedChips } from '../src/utils/handRecords'
import { countdown, windowRemaining } from '../src/utils/poker'

const directory: DirectoryBot[] = [
  { player_id: 'A', display_name: 'A', available: true, difficulty: 'hard' },
  { player_id: 'B', display_name: 'B', available: true, difficulty: 'easy' },
  { player_id: 'C', display_name: 'C', available: true, difficulty: 'normal' },
  { player_id: 'D', display_name: 'D', available: false, difficulty: 'hard' },
  { player_id: 'E', display_name: 'E', available: true, difficulty: 'hard' },
]
const raise = { seq: 2, type: 'action', player_id: 'p', phase: 'PREFLOP', action: 'raise', committed: 150, round_total: 200, source: 'player' } as const

describe('room presentation', () => {
  it.each(['easy', 'normal', 'hard'] as const)('prioritizes randomized %s candidates and backfills without repeats', priority => {
    const choices = orderedBots([...directory, directory[0]], priority, () => 0)
    const count = directory.filter(bot => bot.available && bot.difficulty === priority).length
    expect(choices.map(bot => bot.difficulty === priority)).toEqual([...Array(count).fill(true), ...Array(4 - count).fill(false)])
    expect(new Set(choices.map(bot => bot.player_id))).toEqual(new Set(['A', 'B', 'C', 'E']))
  })

  it('uses a fresh random permutation without a difficulty filter', () => {
    expect(orderedBots(directory, 'random', () => 0).map(bot => bot.player_id)).toEqual(['B', 'C', 'E', 'A'])
    expect(orderedBots(directory, 'random', () => .999).map(bot => bot.player_id)).toEqual(['A', 'B', 'C', 'E'])
    expect(orderedBots([directory[3]], 'random')).toEqual([])
  })

  it('keeps the last committed action for a street transition until observation ends', () => {
    const turn = { seq: 3, type: 'board', phase: 'FLOP', cards: ['AS', 'KS', 'QS'] } as const
    expect(actionLabel(raise)).toBe('加注至 200')
    expect(actionLabel({ ...raise, action: 'call' })).toBe('跟注 150')
    expect(actionLabel({ ...raise, action: 'fold', source: 'timeout' })).toBe('超时弃牌')
    expect(actionLabel({ ...raise, action: 'check', source: 'timeout' })).toBe('自动过牌')
    expect(seatActions([raise, { ...turn, cards: [...turn.cards] }], 'FLOP', true)).toEqual({ p: '加注至 200' })
    expect(seatActions([raise], 'FLOP', false)).toEqual({})
    expect(signedChips(-250)).toBe('−250')
    expect(signedChips(125)).toBe('+125')
  })

  it('keeps bounded ordered records and hides personal results in a spectator projection', () => {
    const base = {
      room_id: 'r', code: 'join', state_version: 2, type: 'practice', config: {}, status: 'active',
      viewer_role: 'spectator', seats: [], hand_events: [{ ...raise, seq: 3 }, raise, raise],
      recent_hands: Array.from({ length: 22 }, (_, i) => ({ hand_id: 'h' + i, status: 'settled', awards: [], personal: { net_game_profit: -50, pot_awarded: 100 } })),
    }
    const spectator = snapshot(base, 'r', 'p')!
    expect(spectator.hand_events.map(event => event.seq)).toEqual([2, 3])
    expect(spectator.recent_hands).toHaveLength(20)
    expect(spectator.recent_hands[0].hand_id).toBe('h2')
    expect(spectator.recent_hands[0]).not.toHaveProperty('personal')
    const participant = snapshot({ ...base, viewer_role: 'seated', seats: [{ player_id: 'p' }] }, 'r', 'p')!
    expect(participant.recent_hands[0].personal).toEqual({ net_game_profit: -50, pot_awarded: 100 })
  })

  it('does not use human action time for observing but does let bot thinking elapse', () => {
    const turn = { acting_player_id: 'p', paused: false, remaining_ms: 30_000, duration_ms: 30_000,
      action_available_in_ms: 1000, deadline: '2026-12-16T10:00:29.000Z' } as Hand
    expect(countdown(turn, '', 0, 999)).toBe(30_000)
    expect(countdown(turn, '2026-12-16T10:00:00.000Z', 0, 1000)).toBe(30_000)
    expect(countdown(turn, '', 0, 1500)).toBe(29_500)
    expect(countdown(turn, '', 0, 1500, true)).toBe(28_500)
    expect(windowRemaining(500, true, 0, 1500)).toBe(500)
  })
})

describe('audio', () => {
  it('consumes recovery events silently and only returns a new committed event once', () => {
    const cursor = new EventCursor()
    const events: TableEvent[] = [{ seq: 1, type: 'hand_started' }, raise]
    expect(cursor.advance('h1', events, false)).toEqual([])
    expect(cursor.advance('h1', events, true)).toEqual([])
    const result = { seq: 3, type: 'settled', reason: 'uncontested' } as const
    expect(cursor.advance('h1', [...events, result], true)).toEqual([result])
    expect(cursor.advance('h1', [...events, result], false)).toEqual([])
    expect(cursor.advance('h2', [events[0]], true)).toEqual([events[0]])
  })

  it('persists volume and mute, omits background and muted playback, and handles unavailable audio', async () => {
    const storage = { getItem: vi.fn(() => null), setItem: vi.fn() }
    expect(audioPreference(storage)).toEqual({ enabled: true, volume: 35 })
    const gain = { gain: { value: 0, setValueAtTime: vi.fn(), exponentialRampToValueAtTime: vi.fn() }, connect: vi.fn() }
    const tone = { frequency: { value: 0 }, connect: vi.fn(() => gain), start: vi.fn(), stop: vi.fn() }
    const context = { state: 'running', currentTime: 0, createGain: () => gain, createOscillator: () => tone } as unknown as AudioContext
    let visible = true
    const service = new AudioService({ enabled: false, volume: 35 }, () => context, () => visible)
    await service.unlock()
    service.play('turn')
    expect(tone.start).not.toHaveBeenCalled()
    service.set({ enabled: true, volume: 150 }, storage)
    expect(gain.gain.value).toBe(1)
    expect(JSON.parse(storage.setItem.mock.calls[0][1])).toEqual({ enabled: true, volume: 100 })
    service.play('result')
    visible = false
    service.play('turn')
    expect(tone.start).toHaveBeenCalledTimes(1)
    const failed = new AudioService({ enabled: true, volume: 35 }, () => { throw new Error('Unavailable') })
    await expect(failed.unlock()).resolves.toBeUndefined()
    expect(() => failed.events([raise])).not.toThrow()
  })
})
