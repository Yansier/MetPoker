import type { Hand, Room } from '../types'

export function record(value: unknown): Record<string, unknown> | null {
  return value !== null && typeof value === 'object' && !Array.isArray(value)
    ? value as Record<string, unknown> : null
}

function records(row: Record<string, unknown>, seated: boolean) {
  const distinct = new Map<number, Room['hand_events'][number]>()
  if (Array.isArray(row.hand_events)) {
    for (const event of row.hand_events.slice(-96)) {
      if (Number.isSafeInteger(event?.seq) && event.seq > 0) distinct.set(event.seq, event)
    }
  }
  const history = new Map<string, Room['recent_hands'][number]>()
  if (Array.isArray(row.recent_hands)) {
    for (const item of row.recent_hands.slice(-20) as Room['recent_hands']) {
      if (typeof item?.hand_id !== 'string' || item.status !== 'settled' || !Array.isArray(item.awards)) continue
      history.set(item.hand_id, {
        hand_id: item.hand_id, status: item.status, reason: item.reason, awards: item.awards,
        ...(seated && item.personal ? { personal: item.personal } : {}),
      })
    }
  }
  return {
    hand_events: [...distinct.values()].sort((a, b) => a.seq - b.seq),
    hand_names: (record(row.hand_names) ?? {}) as Room['hand_names'],
    recent_hands: [...history.values()],
  }
}

export function snapshot(input: unknown, roomId: string, playerId: string): Room | null {
  const row = record(input)
  if (!row || row.room_id !== roomId || typeof row.code !== 'string'
      || !Number.isSafeInteger(row.state_version) || Number(row.state_version) < 1
      || !record(row.config) || !Array.isArray(row.seats)
      || !['normal', 'practice'].includes(String(row.type))
      || !['seated', 'spectator'].includes(String(row.viewer_role))) return null
  const seats = (row.seats as Room['seats']).map(seat => ({
    player_id: seat.player_id, seat_no: seat.seat_no, status: seat.status, kind: seat.kind,
    display_name: seat.display_name, difficulty: seat.difficulty, ready: seat.ready, stack: seat.stack,
  }))
  const handRow = record(row.hand)
  const isSeated = row.viewer_role === 'seated' && seats.some(seat => seat.player_id === playerId)
  let hand: Hand | null = null
  if (typeof handRow?.hand_id === 'string') {
    const source = handRow as unknown as Hand
    if (!Array.isArray(source.players) || !Array.isArray(source.board) || !Array.isArray(source.pot_awards)) return null
    hand = {
      hand_id: source.hand_id, turn_id: source.turn_id, acting_player_id: source.acting_player_id,
      timer_generation: source.timer_generation, duration_ms: source.duration_ms, remaining_ms: source.remaining_ms,
      deadline: source.deadline, paused: source.paused, pause_reasons: source.pause_reasons,
      action_available_in_ms: source.action_available_in_ms ?? 0, settlement_remaining_ms: source.settlement_remaining_ms ?? 0,
      phase: source.phase, button_seat: source.button_seat, small_blind_player_id: source.small_blind_player_id,
      big_blind_player_id: source.big_blind_player_id, players: source.players.map(player => ({
        seat_no: player.seat_no, player_id: player.player_id, stack: player.stack, round_committed: player.round_committed,
        net_committed: player.net_committed, folded: player.folded, all_in: player.all_in, pot_awarded: player.pot_awarded,
      })), board: source.board, pot: source.pot, end_reason: source.end_reason, pot_awards: source.pot_awards,
      public_revealed_cards: source.public_revealed_cards,
    }
    if (isSeated && source.players.some(player => player.player_id === playerId)) {
      if (Array.isArray(source.hole_cards)) hand.hole_cards = source.hole_cards
      if (source.acting_player_id === playerId && record(source.legal_actions)) hand.legal_actions = source.legal_actions
    }
  }
  return {
    room_id: roomId, code: row.code, type: row.type as Room['type'], state_version: Number(row.state_version),
    status: String(row.status), config: row.config as Room['config'], seats,
    has_password: row.has_password === true, closing: row.closing === true,
    owner_player_id: typeof row.owner_player_id === 'string' ? row.owner_player_id : null,
    viewer_role: isSeated ? 'seated' : 'spectator', viewer_is_owner: row.viewer_is_owner === true,
    seat_generation: isSeated && Number.isSafeInteger(row.seat_generation) ? Number(row.seat_generation) : undefined,
    hand, queued_results: Array.isArray(row.queued_results) ? row.queued_results : [],
    ...records(row, isSeated),
  }
}

export function applyBatches(current: Room, input: unknown, playerId: string): Room | null {
  const payload = record(input)
  if (current.viewer_role !== 'spectator' || payload?.room_id !== current.room_id
      || !Array.isArray(payload.batches) || payload.batches.length === 0) return null
  let next = current
  for (const raw of payload.batches) {
    const batch = record(raw)
    if (batch?.room_id !== current.room_id || batch.state_version !== next.state_version + 1) return null
    if (batch.type === 'projection.advanced') {
      next = { ...next, state_version: Number(batch.state_version) }
    } else {
      const projected = snapshot(batch, current.room_id, playerId)
      if (!projected || batch.viewer_role !== 'spectator'
          || projected.seats.some(seat => seat.player_id === playerId)) return null
      next = { ...projected, queued_results: next.queued_results }
    }
  }
  return next.state_version === payload.state_version
    ? { ...next, ...records(payload, false) } : null
}
