import { defineStore } from 'pinia'
import { api, ApiError, write } from '../api/client'

export type Identity =
  | { kind: 'anonymous' }
  | { kind: 'restricted'; username: string }
  | { kind: 'guest'; id: string; name: string }
  | { kind: 'player'; id: string; name: string; wallet: number; account: string; username: string;
      role: 'player' | 'admin'; session: string; recentUntil: number }

export const playable = (identity: Identity) => identity.kind === 'guest' || identity.kind === 'player'
export const allowedMode = (identity: Identity, mode: string) => identity.kind === 'player' || identity.kind === 'guest' && mode === 'practice'

export const useIdentity = defineStore('identity', {
  state: () => ({ current: { kind: 'anonymous' } as Identity, checked: false, revision: 0 }),
  actions: {
    async refresh(statusOnly = false) {
      const revision = ++this.revision
      const previous = this.current
      let identity: Identity
      try {
        const checkedAt = performance.now()
        const account = await api<{ username: string; must_change_password: boolean; account_id: string; player_id: string;
          role: 'player' | 'admin'; session_id: string; recent_auth_seconds: number }>('/auth/me')
        if (account.must_change_password) {
          identity = { kind: 'restricted', username: account.username }
        } else {
          const cached = statusOnly && previous.kind === 'player' && previous.id === account.player_id && previous.session === account.session_id
          const player = cached ? { player_id: previous.id, display_name: previous.name, wallet: { balance: previous.wallet } }
            : await api<{ player_id: string; display_name: string; wallet: { balance: number } }>('/players/me')
          if (account.player_id !== player.player_id) throw new ApiError('AUTH_REQUIRED', 401)
          identity = { kind: 'player', id: player.player_id, name: player.display_name, wallet: player.wallet.balance,
            account: account.account_id, username: account.username, role: account.role, session: account.session_id,
            recentUntil: checkedAt + account.recent_auth_seconds * 1000 }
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
