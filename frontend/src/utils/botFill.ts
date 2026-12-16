import type { DirectoryBot } from '../types'

export const botStrategies = { random: '随机填充', hard: '优先困难', normal: '优先普通', easy: '优先简单' } as const
export type BotStrategy = keyof typeof botStrategies
export function isBotStrategy(value: unknown): value is BotStrategy {
  return typeof value === 'string' && Object.hasOwn(botStrategies, value)
}

export function loadBotPreference(): BotStrategy {
  const value = localStorage.getItem('metpoker.bot-strategy')
  return isBotStrategy(value) ? value : 'random'
}

export function orderedBots(directory: DirectoryBot[], strategy: BotStrategy, random = Math.random) {
  const choices = [...new Map(directory.filter(bot => bot.available).map(bot => [bot.player_id, bot])).values()]
  for (let i = choices.length - 1; i > 0; --i) {
    const j = Math.floor(random() * (i + 1))
    ;[choices[i], choices[j]] = [choices[j], choices[i]]
  }
  if (strategy === 'random') return choices
  return [...choices.filter(bot => bot.difficulty === strategy), ...choices.filter(bot => bot.difficulty !== strategy)]
}

export const autoFillKey = (player: string, room: string) => 'metpoker.auto-fill:' + player + ':' + room
