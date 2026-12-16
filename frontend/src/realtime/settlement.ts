import { computed, ref, watch } from 'vue'
import { api, ApiError, errorLabel, roomPath } from '../api/client'
import type { HandSummary, SettlementDetail } from '../types'

export type SettlementMode = 'detailed' | 'simple'
const storageKey = 'metpoker.settlement-mode'

export function settlementPreference(storage: Pick<Storage, 'getItem'> = localStorage): SettlementMode {
  try { return storage.getItem(storageKey) === 'simple' ? 'simple' : 'detailed' }
  catch { return 'detailed' }
}

export function saveSettlementPreference(mode: SettlementMode, storage: Pick<Storage, 'setItem'> = localStorage) {
  try { storage.setItem(storageKey, mode) } catch { /* The current page can still use this preference. */ }
}

export type SettlementAccess = { room: string; player: string; seat: number | null; recentHands: readonly Pick<HandSummary, 'hand_id'>[] }
const expiredMessage = '此手已不在房间的近期结算记录中。'

export function useSettlementDetails(access: () => SettlementAccess | null,
  fetchDetail = (room: string, hand: string) => api<SettlementDetail>(roomPath(room) + '/hands/' + encodeURIComponent(hand) + '/presentation')) {
  const selected = ref('')
  const detail = ref<SettlementDetail | null>(null)
  const problem = ref('')
  const recent = computed(() => access()?.recentHands)
  const index = computed(() => recent.value?.findIndex(hand => hand.hand_id === selected.value))
  const expired = computed(() => selected.value !== '' && index.value === -1)
  const latest = computed(() => {
    const hands = recent.value
    if (!selected.value || !hands || index.value === hands.length - 1) return ''
    // The window is ordered by commit. When the selection expired, offer the latest as a reference.
    return hands.at(-1)?.hand_id ?? ''
  })

  watch([selected, () => access()?.room, () => access()?.player, () => access()?.seat, expired],
    async ([hand, room, player, seat, outsideWindow], _before, invalidate) => {
      let current = true
      invalidate(() => { current = false })
      detail.value = null
      problem.value = outsideWindow ? expiredMessage : ''
      if (!hand || !room || !player || outsideWindow) return
      try {
        const reply = await fetchDetail(room, hand)
        if (!current) return
        if (reply.room_id !== room || reply.hand_id !== hand) throw new ApiError('VALIDATION_ERROR')
        if (reply.personal && (seat == null || reply.personal.player_id !== player)) {
          const { personal, ...publicDetail } = reply
          detail.value = publicDetail
        } else detail.value = reply
      } catch (error) {
        if (!current) return
        problem.value = error instanceof ApiError && error.status === 404
          ? expiredMessage : errorLabel(error)
      }
    }, { flush: 'sync' })

  return { selected, detail, problem, latest, expired,
    open: (hand: string) => { selected.value = hand },
    close: () => { selected.value = '' },
  }
}
