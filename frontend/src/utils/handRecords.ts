import type { TableAction, TableEvent } from '../types'
import { chips, phaseLabels } from './poker'

export function actionLabel(event: TableAction): string {
  switch (event.action) {
    case 'check': return event.source === 'timeout' || event.source === 'safety' ? '自动过牌' : '过牌'
    case 'fold': return event.source === 'timeout' ? '超时弃牌' : event.source === 'safety' ? '自动弃牌' : '弃牌'
    case 'call': return '跟注 ' + chips(event.committed)
    case 'bet': return '下注 ' + chips(event.round_total)
    case 'raise': return '加注至 ' + chips(event.round_total)
    case 'all_in': return '全押 ' + chips(event.committed)
  }
}

export function seatActions(events: TableEvent[], phase: string, observing: boolean) {
  const labels: Record<string, string> = Object.create(null)
  let latest: TableAction | undefined
  for (const event of events) {
    if (event.type !== 'action') continue
    latest = event
    if (event.phase === phase) labels[event.player_id] = actionLabel(event)
  }
  if (observing && latest && latest.phase !== phase) labels[latest.player_id] = actionLabel(latest)
  return labels
}

export function eventText(event: TableEvent, name: (id: string) => string): string {
  switch (event.type) {
    case 'hand_started': return '手牌开始'
    case 'blind': return `${name(event.player_id)} ${event.blind === 'small_blind' ? '小盲' : '大盲'} ${chips(event.amount)}`
    case 'action': return `${name(event.player_id)} ${actionLabel(event)}`
      + (event.action === 'raise' || event.action === 'bet' ? `（投入 ${chips(event.committed)}）` : '')
      + (event.action === 'all_in' ? `（${allInLabel(event)}累计至 ${chips(event.round_total)}）` : '')
    case 'board': return phaseLabels[event.phase.toLowerCase()] ?? event.phase
    case 'return': return `${name(event.player_id)} 未跟注退还 ${chips(event.amount)}`
    case 'reveal': return '公开摊牌'
    case 'award': return `${event.pot_no === 0 ? '主池' : '边池 ' + event.pot_no} ${chips(event.amount)} · `
      + Object.entries(event.awards).map(([id, amount]) => `${name(id)} 获奖 ${chips(amount)}`).join('、')
    case 'settled': return '本手结算'
  }
}

function allInLabel(event: TableAction) {
  if (event.all_in_category?.endsWith('_call')) return '跟注 · '
  if (event.all_in_category?.endsWith('_raise')) return '加注 · '
  return event.all_in_category?.endsWith('_opening_bet') ? '下注 · ' : ''
}

export function tableActionLabel(event: TableAction) {
  if (event.action !== 'all_in') return actionLabel(event)
  const category = event.all_in_category
  if (category?.endsWith('_call')) return '全押跟注 ' + chips(event.committed)
  if (category?.endsWith('_raise')) return '全押加注至 ' + chips(event.round_total)
  if (category?.endsWith('_opening_bet')) return '全押下注 ' + chips(event.round_total)
  return actionLabel(event)
}

export const signedChips = (amount: number) => (amount > 0 ? '+' : amount < 0 ? '−' : '') + chips(Math.abs(amount))
