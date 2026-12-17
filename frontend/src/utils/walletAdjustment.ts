import { chipNumber } from './poker'

export type PendingWalletAdjustment = {
  id: string
  player_id: string
  amount: number
  reason: string
}

const key = (account: string) => 'metpoker.wallet-adjustment:' + account

export function readPendingWallet(account: string, storage = sessionStorage): PendingWalletAdjustment | null {
  const stored = storage.getItem(key(account))
  if (stored === null) return null
  const value: Partial<PendingWalletAdjustment> | null = JSON.parse(stored)
  if (!value || typeof value.id !== 'string' || !/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i.test(value.id)
    || typeof value.player_id !== 'string' || !value.player_id.trim() || new TextEncoder().encode(value.player_id).length > 128
    || typeof value.amount !== 'number' || !value.amount || chipNumber(Math.abs(value.amount)) === null
    || typeof value.reason !== 'string' || !value.reason.trim() || new TextEncoder().encode(value.reason).length > 800) {
    throw new Error('Invalid pending wallet adjustment.')
  }
  return { id: value.id, player_id: value.player_id, amount: value.amount, reason: value.reason }
}

export function reservePendingWallet(account: string, request: PendingWalletAdjustment, storage = sessionStorage) {
  const pending = readPendingWallet(account, storage)
  if (pending) return pending
  const { id, player_id, amount, reason } = request
  storage.setItem(key(account), JSON.stringify({ id, player_id, amount, reason }))
  return request
}

export function clearPendingWallet(account: string, id: string, storage = sessionStorage) {
  if (readPendingWallet(account, storage)?.id === id) storage.removeItem(key(account))
}
