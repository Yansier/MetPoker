import { createApp, h, nextTick, shallowRef } from 'vue'
import PokerTable from '../../src/components/poker/PokerTable.vue'
import type { Room, TableAction } from '../../src/types'
import '../../src/styles/main.css'

export type LayoutAction = 'raise' | 'all_in'
const stack = 98_765_432_100
const blind = 1_000_000_000
const view = shallowRef<{ room: Room; action: TableAction & { seq: number } }>()

export async function showAction(capacity: number, actor: number, kind: LayoutAction) {
  const participant = (no: number) => 'player-' + no
  const seats: Room['seats'] = Array.from({ length: capacity }, (_, i) => ({
    seat_no: i + 1, player_id: participant(i + 1), display_name: '很长的牌桌昵称用于检查座位提示 ' + (i + 1),
    kind: 'human', difficulty: null, ready: true, status: 'occupied', stack,
  }))
  const amount = kind === 'raise' ? 87_654_321_000 : stack
  const action: TableAction & { seq: number } = {
    type: 'action', seq: 10 + actor, player_id: participant(actor), phase: 'RIVER', action: kind, source: 'player',
    committed: amount, round_total: amount, ...(kind === 'all_in' ? { all_in_category: 'full_raise' } : {}),
  }
  const players = seats.map(seat => {
    const round = seat.seat_no === actor ? amount : blind
    return { seat_no: seat.seat_no, player_id: seat.player_id, stack: stack - round, round_committed: round,
      net_committed: round + 3 * blind, folded: false, all_in: seat.seat_no === actor && kind === 'all_in', pot_awarded: 0 }
  })
  view.value = {
    action,
    room: {
      room_id: 'layout', code: '布局测试', type: 'normal', state_version: actor, status: 'active', seats,
      has_password: false, closing: false, owner_player_id: participant(1), viewer_role: 'seated', viewer_is_owner: true,
      config: { max_seats: capacity, big_blind: blind, small_blind: blind / 2, min_buy_in: 20 * blind,
        default_buy_in: stack, max_buy_in: 100 * blind, action_seconds: 30, action_observation_ms: 1000,
        settlement_display_ms: 4000, allow_spectators: true, auto_next_hand: true, pause_next_hand: false },
      hand: { hand_id: 'river', turn_id: 'next', acting_player_id: participant(actor % capacity + 1), timer_generation: actor,
        duration_ms: 30000, remaining_ms: 30000, deadline: null, action_available_in_ms: 1000, settlement_remaining_ms: 0,
        paused: false, pause_reasons: [], phase: 'RIVER', button_seat: 1, players, board: ['2H', '5D', '8S', 'JC', 'KH'],
        pot: players.reduce((sum, player) => sum + player.net_committed, 0), end_reason: null, pot_awards: [],
        public_revealed_cards: {}, hole_cards: ['QS', 'AC'] },
      queued_results: [], hand_events: [action], recent_hands: [], hand_names: {},
    },
  }
  await nextTick()
}

createApp({
  setup: () => () => h('main', { class: 'page-width room-page' }, h('div', { class: 'room-grid' }, [
    h('div', { class: 'table-column' }, view.value ? h(PokerTable, {
      room: view.value.room, player: 'player-1', recentAction: view.value.action, animate: false,
      live: true, ready: false, observing: true, settling: false, remaining: 30000,
    }) : []),
    h('aside'),
  ])),
}).mount('#app')
Object.assign(window, { showAction })
