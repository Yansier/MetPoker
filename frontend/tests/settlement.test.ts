import { effectScope, ref } from 'vue'
import { describe, expect, it, vi } from 'vitest'
import { ApiError } from '../src/api/client'
import { saveSettlementPreference, settlementPreference, useSettlementDetails, type SettlementAccess } from '../src/realtime/settlement'
import type { SettlementDetail, TableAction } from '../src/types'
import { rankDescription } from '../src/utils/handRank'
import { tableActionLabel } from '../src/utils/handRecords'

const publicView = (hand_id: string, room_id = 'r'): SettlementDetail => ({
  room_id, hand_id, status: 'settled', reason: 'uncontested', board: [], total_pot: 100, winners: [], pots: [],
})
const own = {
  player_id: 'p', hole_cards: ['AS', 'AD'], folded: true, hand_rank: null, rank_basis: 'folded_reference',
  gross_committed: 50, uncalled_returned: 0, net_committed: 50, pot_awarded: 0, net_game_profit: -50,
} as const

describe('settlement display', () => {
  it('starts in detailed mode and stores only the mode', () => {
    const data = new Map<string, string>()
    const storage = { getItem: (key: string) => data.get(key) ?? null, setItem: (key: string, value: string) => data.set(key, value) }
    expect(settlementPreference(storage)).toBe('detailed')
    saveSettlementPreference('simple', storage)
    expect(settlementPreference(storage)).toBe('simple')
    expect([...data.values()]).toEqual(['simple'])
  })

  it('keeps only the selected response and clears private content across seat or session changes', async () => {
    const recentHands = ['a', 'b', 'old'].map(hand_id => ({ hand_id }))
    const access = ref<SettlementAccess | null>({ room: 'r', player: 'p', seat: 7, recentHands })
    const replies: ((value: SettlementDetail) => void)[] = []
    const fetch = vi.fn(() => new Promise<SettlementDetail>(resolve => replies.push(resolve)))
    const scope = effectScope()
    try {
      const view = scope.run(() => useSettlementDetails(() => access.value, fetch))!
      view.open('a')
      view.open('b')
      replies[0](publicView('a'))
      replies[1]({ ...publicView('b'), personal: { ...own, hole_cards: [...own.hole_cards] } })
      await Promise.resolve()
      expect(view.detail.value?.personal?.hole_cards).toEqual(['AS', 'AD'])
      access.value = { room: 'r', player: 'p', seat: 7, recentHands }
      expect(fetch).toHaveBeenCalledTimes(2)
      access.value = null
      expect(view.detail.value).toBeNull()
      expect(view.selected.value).toBe('b')
      access.value = { room: 'r', player: 'p', seat: null, recentHands }
      replies[2]({ ...publicView('b'), personal: { ...own, hole_cards: [...own.hole_cards] } })
      await Promise.resolve()
      expect(view.detail.value).toEqual(publicView('b'))
      view.open('old')
      access.value = { room: 'another', player: 'q', seat: 1, recentHands: [{ hand_id: 'old' }] }
      replies[3]({ ...publicView('old'), personal: { ...own, hole_cards: [...own.hole_cards] } })
      replies[4](publicView('old', 'another'))
      await Promise.resolve()
      expect(view.detail.value).toEqual(publicView('old', 'another'))
      view.close()
      expect(view.detail.value).toBeNull()
    } finally { scope.stop() }
  })

  it('follows the authorized commit order and drops an in-flight detail after eviction', async () => {
    const recentHands = (ids: string[]) => ids.map(hand_id => ({ hand_id }))
    const access = ref<SettlementAccess | null>({ room: 'r', player: 'p', seat: 7, recentHands: recentHands(['z-first', 'a-second']) })
    const replies: ((value: SettlementDetail) => void)[] = []
    const fetch = vi.fn(() => new Promise<SettlementDetail>(resolve => replies.push(resolve)))
    const scope = effectScope()
    try {
      const view = scope.run(() => useSettlementDetails(() => access.value, fetch))!
      view.open('z-first')
      expect(view.latest.value).toBe('a-second')
      access.value = { ...access.value!, recentHands: recentHands(['z-first', 'a-second', 'z-third']) }
      expect(view.latest.value).toBe('z-third')
      expect(view.selected.value).toBe('z-first')
      expect(fetch).toHaveBeenCalledTimes(1)
      view.open('z-third')
      expect(view.latest.value).toBe('')
      access.value = null
      expect(view.latest.value).toBe('')
      expect(view.expired.value).toBe(false)
      access.value = { room: 'r', player: 'p', seat: 7, recentHands: recentHands(['z-third', 'x-fourth']) }
      expect(view.latest.value).toBe('x-fourth')
      expect(view.selected.value).toBe('z-third')
      expect(fetch).toHaveBeenCalledTimes(3)
      access.value = { ...access.value, recentHands: recentHands(['x-fourth']) }
      expect(view.expired.value).toBe(true)
      expect(view.problem.value).toMatch(/不在房间的近期/)
      expect(view.latest.value).toBe('x-fourth')
      replies[2]({ ...publicView('z-third'), personal: { ...own, hole_cards: [...own.hole_cards] } })
      await Promise.resolve()
      expect(view.detail.value).toBeNull()
      access.value = { ...access.value, recentHands: [] }
      expect(view.latest.value).toBe('')
    } finally { scope.stop() }
  })

  it('explains expiry and translates the evaluator tiebreak fields', async () => {
    const scope = effectScope()
    try {
      const model = scope.run(() => useSettlementDetails(() => ({ room: 'r', player: 'p', seat: 1, recentHands: [{ hand_id: 'expired' }] }),
        async () => { throw new ApiError('RESOURCE_NOT_FOUND', 404) }))!
      model.open('expired')
      await Promise.resolve()
      expect(model.problem.value).toMatch(/不在房间的近期/)
      expect(model.detail.value).toBeNull()
    } finally { scope.stop() }
    expect(rankDescription({ category: 'ThreeOfAKind', royal_flush: false, tiebreak: [14, 13, 9], best_five: [] }))
      .toEqual({ title: '三条 A', comparison: '', kickers: ['K', '9'] })
  })
})

describe('committed table action', () => {
  const action: TableAction = { type: 'action', phase: 'PREFLOP', player_id: 'p', action: 'raise', committed: 500, round_total: 600, source: 'player' }
  it.each([
    ['check', '过牌'], ['call', '跟注 500'], ['bet', '下注 600'], ['raise', '加注至 600'], ['all_in', '全押 500'], ['fold', '弃牌'],
  ] as const)('labels %s from the accepted event', (kind, text) => {
    expect(tableActionLabel({ ...action, action: kind })).toBe(text)
  })
  it('uses the delta for an all-in call and the target for an all-in raise', () => {
    expect(tableActionLabel({ ...action, action: 'all_in', all_in_category: 'short_call' })).toBe('全押跟注 500')
    expect(tableActionLabel({ ...action, action: 'all_in', all_in_category: 'full_raise' })).toBe('全押加注至 600')
    expect(tableActionLabel({ ...action, action: 'all_in', all_in_category: 'short_opening_bet' })).toBe('全押下注 600')
  })
})
