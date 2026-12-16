import { createApp, h, nextTick } from 'vue'
import type { Component } from 'vue'
import { describe, it, expect, vi, afterEach } from 'vitest'
import { api, csrfCookie, cookie, write } from '../src/api/client'
import { allowedMode, playable } from '../src/stores/identity'
import { cardFace, chipNumber, contribution, countdown, queuedLabel, seatLayout, targetRange } from '../src/utils/poker'
import type { Hand, Legal } from '../src/types'
import PokerCard from '../src/components/poker/PokerCard.vue'
import ActionBar from '../src/components/poker/ActionBar.vue'

const unmount: (() => void)[] = []
function mount(component: Component, props: Record<string, unknown>) {
  const host = document.createElement('div')
  document.body.append(host)
  const app = createApp({ render: () => h(component, props) })
  app.mount(host)
  unmount.push(() => { app.unmount(); host.remove() })
  return host
}
afterEach(() => {
  for (const remove of unmount.splice(0)) remove()
  vi.unstubAllGlobals()
})

describe('HTTP and identity', () => {
  it('uses the relevant cookie and preserves the same request id on retry', async () => {
    document.cookie = 'metpoker_preauth_csrf=before'
    document.cookie = 'metpoker_csrf=active'
    const send = vi.fn().mockRejectedValueOnce(new Error('offline')).mockImplementation(() =>
      Promise.resolve(new Response(JSON.stringify({ data: { ok: true } }))))
    vi.stubGlobal('fetch', send)
    const exact = write('POST', '/auth/login', { username: 'player', password: 'fixture only' }, true)
    await expect(api(exact)).rejects.toMatchObject({ unknownResult: true })
    await api(exact)
    const authenticated = write('POST', '/rooms/r/ready', { ready: true })
    await api(authenticated)
    expect(send.mock.calls[0][1].headers).toEqual(send.mock.calls[1][1].headers)
    expect(send.mock.calls[0][1].headers['X-CSRF-Token']).toBe('before')
    expect(send.mock.calls[2][1].headers['X-CSRF-Token']).toBe('active')
    expect(send.mock.calls[2][1].credentials).toBe('same-origin')
    expect(cookie(csrfCookie(true), 'other=1; metpoker_preauth_csrf=one%3Atwo')).toBe('one:two')
  })

  it('distinguishes anonymous, limited, player and guest modes', () => {
    expect(playable({ kind: 'anonymous' })).toBe(false)
    expect(playable({ kind: 'restricted', username: 'a' })).toBe(false)
    expect(allowedMode({ kind: 'guest', id: 'g', name: 'Visitor' }, 'normal')).toBe(false)
    expect(allowedMode({ kind: 'guest', id: 'g', name: 'Visitor' }, 'practice')).toBe(true)
    expect(allowedMode({ kind: 'player', id: 'p', name: 'Player', wallet: 1,
      account: 'a', username: 'example', role: 'player', session: 's', recentUntil: 0 }, 'normal')).toBe(true)
  })
})

describe('poker presentation', () => {
  it.each([...('23456789TJQKA')].flatMap(rank => [...'SHDC'].map(suit => rank + suit)))('renders %s with a rank and suit label', code => {
    const face = cardFace(code)!
    const card = mount(PokerCard, { code }).firstElementChild!
    expect(card.getAttribute('aria-label')).toBe(face.label)
    expect(card.textContent).toContain(face.rank)
    expect(card.classList.contains('red-suit')).toBe('HD'.includes(code[1]))
  })

  it.each([2, 3, 4, 5, 6, 7, 8, 9])('places each of %i seat numbers once, rotating for self', capacity => {
    const result = seatLayout(capacity, capacity)
    expect(result[0]).toMatchObject({ seat: capacity, x: 50, y: 92 })
    expect(result.map(seat => seat.seat)).toEqual([capacity, ...Array.from({ length: capacity - 1 }, (_, i) => i + 1)])
    expect(seatLayout(capacity)[0].seat).toBe(1)
  })

  it('shows short-stack actual call, checks cumulative target bounds and keeps all-in explicit', async () => {
    const legal: Legal = { types: ['fold', 'call', 'all_in'], actual_call_amount: 37, call_amount: 110,
      minimum_raise_target: null, minimum_bet_target: null, maximum_target: null, all_in_category: 'call' }
    const hand = { hand_id: 'h', turn_id: 't', acting_player_id: 'p', players: [], paused: false, legal_actions: legal } as unknown as Hand
    const onAction = vi.fn()
    const bar = mount(ActionBar, { hand, player: 'p', waiting: false, onAction })
    expect(bar.textContent).toContain('跟注 37')
    expect(bar.textContent).not.toContain('110')
    expect(bar.querySelector('input[type=range]')).toBeNull()
    bar.querySelectorAll('button')[2].click()
    await nextTick()
    expect(onAction.mock.calls).toEqual([['all_in']])
    expect(targetRange({ ...legal, types: ['raise'], minimum_raise_target: 200, maximum_target: 199 })).toBeNull()
    expect(targetRange({ ...legal, types: ['raise'], minimum_raise_target: 200, maximum_target: 400 })).toEqual({ action: 'raise', min: 200, max: 399 })
    expect(targetRange({ ...legal, types: ['raise'], minimum_raise_target: 200, maximum_target: 200 })).toBeNull()
    expect(contribution(400, 150)).toBe(250)
    expect(['1.1', '1e6', '1000000000001', -1].map(chipNumber)).toEqual([null, null, null, null])
  })

  it('freezes the countdown until the next timer generation and shows queue terminal states', () => {
    const hand = { paused: true, remaining_ms: 3200, duration_ms: 5000, timer_generation: 1,
      acting_player_id: 'p', deadline: '2026-12-16T04:00:05.000Z' } as Hand
    expect(countdown(hand, '2026-12-16T04:00:00.000Z', 0, 6000)).toBe(3200)
    expect(countdown({ ...hand, paused: false, timer_generation: 2 }, '2026-12-16T04:00:00.000Z', 5000, 6100)).toBe(2100)
    expect(queuedLabel('queued')).toBe('等待当前手结束')
    expect(queuedLabel('applied')).toBe('申请已生效')
    expect(queuedLabel('rejected', '原座位已失效')).toBe('申请已拒绝 · 原座位已失效')
  })
})
