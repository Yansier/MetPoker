import { ref, watch } from 'vue'
import { api, ApiError, errorLabel, roomPath } from '../api/client'
import type { SettlementDetail } from '../types'

export type SettlementMode = 'detailed' | 'simple'
const storageKey = 'metpoker.settlement-mode'

export function settlementPreference(storage: Pick<Storage, 'getItem'> = localStorage): SettlementMode {
  try { return storage.getItem(storageKey) === 'simple' ? 'simple' : 'detailed' }
  catch { return 'detailed' }
}

export function saveSettlementPreference(mode: SettlementMode, storage: Pick<Storage, 'setItem'> = localStorage) {
  try { storage.setItem(storageKey, mode) } catch { /* The current page can still use this preference. */ }
}

export type SettlementAccess = { room: string; player: string; seat: number | null }

export function useSettlementDetails(access: () => SettlementAccess | null,
  fetchDetail = (room: string, hand: string) => api<SettlementDetail>(roomPath(room) + '/hands/' + encodeURIComponent(hand) + '/presentation')) {
  const selected = ref('')
  const detail = ref<SettlementDetail | null>(null)
  const problem = ref('')

  watch([selected, () => access()?.room, () => access()?.player, () => access()?.seat], async ([hand, room, player, seat], _before, invalidate) => {
    let current = true
    invalidate(() => { current = false })
    detail.value = null
    problem.value = ''
    if (!hand || !room || !player) return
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
        ? '此手已不在房间的近期结算记录中。' : errorLabel(error)
    }
  }, { flush: 'sync' })

  return { selected, detail, problem,
    open: (hand: string) => { selected.value = hand },
    close: () => { selected.value = '' },
  }
}
