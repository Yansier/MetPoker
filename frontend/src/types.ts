export type Mode = 'normal' | 'practice'
export type Action = 'fold' | 'check' | 'call' | 'bet' | 'raise' | 'all_in'
export type Options = {
  max_seats: number
  small_blind: number
  big_blind: number
  min_buy_in: number
  default_buy_in: number
  max_buy_in: number
  action_seconds: number
  allow_spectators: boolean
  auto_next_hand: boolean
  pause_next_hand: boolean
}
export type Seat = {
  seat_no: number
  player_id: string
  kind: 'human' | 'guest' | 'bot'
  display_name: string
  difficulty: string | null
  ready: boolean
  status: 'occupied' | 'pending_leave'
  stack: number | null
}
export type HandPlayer = {
  seat_no: number
  player_id: string
  stack: number
  round_committed: number
  net_committed: number
  folded: boolean
  all_in: boolean
  pot_awarded: number
}
export type Legal = {
  types: Action[]
  actual_call_amount: number
  call_amount: number
  minimum_bet_target: number | null
  minimum_raise_target: number | null
  maximum_target: number | null
  all_in_category: string | null
}
export type Award = { amount: number; eligible_player_ids: string[]; awards: Record<string, number> }
export type Hand = {
  hand_id: string
  turn_id: string | null
  acting_player_id: string | null
  timer_generation: number
  duration_ms: number
  remaining_ms: number | null
  deadline: string | null
  paused: boolean
  pause_reasons: string[]
  phase: string
  button_seat: number
  small_blind_player_id?: string
  big_blind_player_id?: string
  players: HandPlayer[]
  board: string[]
  pot: number
  end_reason: string | null
  pot_awards: Award[]
  public_revealed_cards: Record<string, string[]>
  hole_cards?: string[]
  legal_actions?: Legal
}
export type QueuedResult = {
  request_id: string
  state_version: number
  status: 'applied' | 'rejected'
  code?: string
}
export type Room = {
  room_id: string
  code: string
  type: Mode
  state_version: number
  status: string
  config: Options
  seats: Seat[]
  has_password: boolean
  closing: boolean
  owner_player_id: string | null
  viewer_role: 'seated' | 'spectator'
  viewer_is_owner: boolean
  hand: Hand | null
  queued_results: QueuedResult[]
}
export type DirectoryBot = { player_id: string; display_name: string; difficulty: string; available: boolean }
export type Receipt = { room_id: string; state_version: number; outcome: string; code?: string }
