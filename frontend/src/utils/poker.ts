import type { Hand, Legal } from '../types'

export const CHIP_LIMIT = 1_000_000_000_000
export const chips = (value: number) => new Intl.NumberFormat('zh-CN').format(value)
export const phaseLabels: Record<string, string> = {
  preflop: '翻牌前', flop: '翻牌', turn: '转牌', river: '河牌', settled: '本手结束',
}
export const difficultyLabels: Record<string, string> = { easy: '简单', normal: '普通', hard: '困难' }
const suits = {
  S: { symbol: '♠', name: '黑桃', red: false },
  H: { symbol: '♥', name: '红桃', red: true },
  D: { symbol: '♦', name: '方块', red: true },
  C: { symbol: '♣', name: '梅花', red: false },
}
export function cardFace(code: string) {
  if (!/^[2-9TJQKA][SHDC]$/.test(code)) return null
  const rank = code[0] === 'T' ? '10' : code[0]
  const suit = suits[code[1] as keyof typeof suits]
  return { rank, ...suit, label: suit.name + rank }
}
export function seatLayout(capacity: number, self?: number) {
  return Array.from({ length: capacity }, (_, offset) => {
    const angle = offset * 2 * Math.PI / capacity
    return {
      seat: ((self ?? 1) + offset - 1) % capacity + 1,
      x: 50 - 46 * Math.sin(angle),
      y: 50 + 42 * Math.cos(angle),
    }
  })
}
export function chipNumber(input: string | number): number | null {
  if (typeof input === 'string' && !/^\d+$/.test(input)) return null
  const number = Number(input)
  return Number.isSafeInteger(number) && number >= 0 && number <= CHIP_LIMIT ? number : null
}
export function targetRange(legal: Legal) {
  const action = legal.types.includes('raise') ? 'raise' : legal.types.includes('bet') ? 'bet' : null
  const min = action === 'raise' ? legal.minimum_raise_target : legal.minimum_bet_target
  const max = legal.maximum_target === null ? null : legal.maximum_target - 1
  return action && min !== null && max !== null && chipNumber(min) !== null && chipNumber(max) !== null && min <= max
    ? { action, min, max } as const : null
}
export function contribution(target: number, committed: number): number {
  return Math.max(0, target - committed)
}

export function queuedLabel(outcome: string, explanation = '') {
  if (outcome === 'rejected') return '申请已拒绝' + (explanation ? ' · ' + explanation : '')
  return outcome === 'applied' ? '申请已生效' : '等待当前手结束'
}
export function countdown(hand: Hand, serverTime: string, receivedAt: number, now: number, bot = false): number {
  if (hand.paused) return Math.max(0, hand.remaining_ms ?? 0)
  if (!hand.acting_player_id) return 0
  const deadline = hand.deadline ? Date.parse(hand.deadline) - Date.parse(serverTime) : NaN
  const baseline = hand.remaining_ms ?? (Number.isFinite(deadline) ? deadline : 0)
  const elapsed = Math.max(0, now - receivedAt - (bot ? 0 : hand.action_available_in_ms ?? 0))
  return Math.max(0, Math.min(hand.duration_ms, baseline - elapsed))
}

export function windowRemaining(milliseconds: number, paused: boolean, receivedAt: number, now: number) {
  return Math.max(0, milliseconds - (paused ? 0 : Math.max(0, now - receivedAt)))
}
