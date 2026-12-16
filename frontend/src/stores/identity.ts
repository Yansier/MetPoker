import { defineStore } from 'pinia'
import { api, ApiError, write } from '../api/client'

export type Identity =
  | { kind: 'anonymous' }
  | { kind: 'restricted'; username: string }
  | { kind: 'guest'; id: string; name: string }
  | { kind: 'player'; id: string; name: string; wallet: number }

export const playable = (identity: Identity) => identity.kind === 'guest' || identity.kind === 'player'
export const allowedMode = (identity: Identity, mode: string) => identity.kind === 'player' || identity.kind === 'guest' && mode === 'practice'

export const useIdentity = defineStore('identity', {
  state: () => ({ current: { kind: 'anonymous' } as Identity, checked: false, revision: 0 }),
  actions: {
    async refresh() {
      const revision = ++this.revision
      let identity: Identity
      try {
        const account = await api<{ username: string; must_change_password: boolean }>('/auth/me')
        if (account.must_change_password) {
          identity = { kind: 'restricted', username: account.username }
        } else {
          const player = await api<{ player_id: string; display_name: string; wallet: { balance: number } }>('/players/me')
          identity = { kind: 'player', id: player.player_id, name: player.display_name, wallet: player.wallet.balance }
        }
      } catch (error) {
        if (!(error instanceof ApiError) || ![401, 403].includes(error.status)) throw error
        try {
          const guest = await api<{ player_id: string; display_name: string }>('/guest-sessions/me')
          identity = { kind: 'guest', id: guest.player_id, name: guest.display_name }
        } catch (guestError) {
          if (!(guestError instanceof ApiError) || ![401, 403].includes(guestError.status)) throw guestError
          identity = { kind: 'anonymous' }
        }
      }
      if (revision === this.revision) {
        this.current = identity
        this.checked = true
      }
    },
    expire() {
      ++this.revision
      this.current = { kind: 'anonymous' }
      this.checked = true
    },
    async logout() {
      const spec = this.current.kind === 'guest' ? write('DELETE', '/guest-sessions/me') : write('POST', '/auth/logout')
      await api(spec)
      this.expire()
      await this.refresh()
    },
  },
})
