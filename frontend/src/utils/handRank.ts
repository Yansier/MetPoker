import type { HandRankView } from '../types'

const faces: Partial<Record<number, string>> = { 11: 'J', 12: 'Q', 13: 'K', 14: 'A' }
const face = (rank: number) => faces[rank] ?? String(rank)

/** Translate the server's ordered tiebreak fields. Cards and comparison order come from HandEvaluator. */
export function rankDescription(rank: HandRankView) {
  const [first, second] = rank.tiebreak.map(face)
  const titles: Record<string, string> = {
    StraightFlush: rank.royal_flush ? '皇家同花顺' : `${first} 高同花顺`, FourOfAKind: `四条 ${first}`,
    FullHouse: `葫芦 · 三条 ${first} 与一对 ${second}`, Flush: `${first} 高同花`, Straight: `${first} 高顺子`,
    ThreeOfAKind: `三条 ${first}`, TwoPair: `两对 ${first}、${second}`, OnePair: `一对 ${first}`, HighCard: `${first} 高牌`,
  }
  const title = titles[rank.category] ?? '牌型'
  const mainCounts: Partial<Record<string, number>> = { FourOfAKind: 1, ThreeOfAKind: 1, TwoPair: 2, OnePair: 1, HighCard: 1 }
  const mainCount = mainCounts[rank.category]
  return { title, comparison: mainCount === undefined && rank.category === 'Flush'
    ? '比较顺序 ' + rank.tiebreak.map(face).join(' · ') : '',
  kickers: mainCount === undefined ? [] : rank.tiebreak.slice(mainCount).map(face) }
}
