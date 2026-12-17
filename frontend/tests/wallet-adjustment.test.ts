import { beforeEach, describe, expect, it } from 'vitest'
import { clearPendingWallet, readPendingWallet, reservePendingWallet } from '../src/utils/walletAdjustment'

const original = {
  id: '01234567-89ab-4cde-8f01-23456789abcd', player_id: 'player_target', amount: -125, reason: '核对 原始金额',
}

describe('pending wallet adjustments in the browser tab', () => {
  beforeEach(() => sessionStorage.clear())

  it('restores only the minimal original parameters of the verified account', () => {
    const input = { ...original, ignored: 'other browser data' }
    reservePendingWallet('admin-a', input)
    expect(readPendingWallet('admin-a')).toEqual(original)
    expect(sessionStorage.getItem('metpoker.wallet-adjustment:admin-a')).toBe(JSON.stringify(original))
    expect(readPendingWallet('admin-b')).toBeNull()
    clearPendingWallet('admin-b', original.id)
    expect(readPendingWallet('admin-a')).toEqual(original)
  })

  it('keeps a pending identifier until that operation resolves', () => {
    const another = { ...original, id: '01234567-89ab-4cde-8f01-23456789abce', amount: 150 }
    reservePendingWallet('admin-a', original)
    expect(reservePendingWallet('admin-a', another)).toEqual(original)
    clearPendingWallet('admin-a', another.id)
    expect(readPendingWallet('admin-a')).toEqual(original)
    clearPendingWallet('admin-a', original.id)
    expect(readPendingWallet('admin-a')).toBeNull()
  })

  it('does not replace invalid records with a new identifier', () => {
    const key = 'metpoker.wallet-adjustment:admin-a'
    const invalid = JSON.stringify({ ...original, amount: 0.25 })
    sessionStorage.setItem(key, invalid)
    expect(() => reservePendingWallet('admin-a', original)).toThrow()
    expect(sessionStorage.getItem(key)).toBe(invalid)
  })
})
