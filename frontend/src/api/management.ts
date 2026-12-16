export type Wallet = { balance: number; escrow_balance: number; total_assets: number; version: number }
export type Statistics = {
  player_id: string; hands_played: number; hands_won: number; split_pot_hands: number; win_rate: number
  net_game_profit: number; max_win: number; max_loss: number; peak_assets: number
  admin_grants: number; admin_deductions: number; hand_types: Record<string, number>
}
export type Profile = { player_id: string; display_name: string; username: string; wallet: Wallet; statistics: Statistics }
export type Account = {
  account_id: string; player_id: string; username: string; display_name: string; role: 'player' | 'admin'
  status: 'active' | 'disabled'; must_change_password: boolean; wallet_balance: number
}
export type Invitation = { id: string; created_by: string; expires_at: string; created_at: string; used_at: string | null; revoked_at: string | null }
export type Issued = { invitation_code?: string; reset_credential?: string; expires_at?: string; operation_status?: 'completed' }
export type LedgerEntry = { account_kind: 'wallet' | 'escrow' | 'system'; player_id: string | null; room_id: string | null; delta: number; balance_after: number | null }
export type LedgerItem = { id: string; type: string; reason: string | null; created_at: string; entries: LedgerEntry[] }
export type Session = { id: string; current: boolean; issued_at: string; last_seen_at: string; expires_at: string }
export type BotConfig = { personality: string; difficulty: string; parameters: Record<string, number> }
export type Bot = { player_id: string; display_name: string; avatar: string; enabled: boolean; version: number; profile: BotConfig;
  pending: { version: number; enabled: boolean; profile: BotConfig } | null }
export type AdminRoom = { room_id: string; code: string; type: 'normal' | 'practice'; status: string; state_version: number;
  closing: boolean; connected_members: number }
export type RoomStatus = Omit<AdminRoom, 'connected_members'> & { owner_player_id: string | null; owner_name: string | null;
  occupied_seats: number; max_seats: number; has_password: boolean; escrow_balance: number | null }
export type Overview = { accounts: number; active_accounts: number; disabled_accounts: number; bots: number; enabled_bots: number;
  normal_rooms: number; practice_rooms: number; wallet_balance: number; escrow_balance: number; total_assets: number }
export type AuditItem = { id: string; created_at: string; actor_kind: string; actor_account_id: string | null;
  action: string; target_type: string; target_id: string | null; request_id: string | null; summary: Record<string, unknown> }
export type Setting = { value: boolean | number; revision: number; updated_at: string }
export type Settings = Record<'registration_open' | 'guests_enabled' | 'initial_chips', Setting>
export type HandRow = { hand_id: string; room_id: string; settled_at: string; end_reason: string;
  net_committed: number; pot_awarded: number; net_game_profit: number }
export type HandDetail = HandRow & { board: string[]; my_private_hole_cards: string[];
  public_revealed_cards: Record<string, string[]>;
  participants: { player_id: string; seat_no: number; gross_committed: number; uncalled_returned: number;
    net_committed: number; pot_awarded: number; net_game_profit: number; folded: boolean }[];
  pots: { pot_no: number; amount: number; awards: { player_id: string; amount: number }[] }[] }

export const resourceId = (value: string) => encodeURIComponent(value)
export const localTime = (value: string | null | undefined) => value
  ? new Intl.DateTimeFormat('zh-CN', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(value)) : '—'
export const ledgerTypes: Record<string, string> = {
  INITIAL_GRANT: '初始发放', ADMIN_ADJUSTMENT: '管理员调整', BUY_IN: '买入', TOP_UP: '追加',
  LEAVE_RETURN: '离桌返还', HAND_SETTLEMENT: '手牌结算', RECOVERY: '中断恢复',
}
export const roomStatuses: Record<string, string> = {
  lobby: '等待入座', waiting: '等待准备', active: '牌局进行中', between_hands: '手牌之间', closed: '已关闭', quarantined: '隔离处理中',
}
export const handReasons: Record<string, string> = { showdown: '摊牌', uncontested: '其他玩家弃牌' }
export const rankNames: Record<string, string> = {
  HighCard: '高牌', OnePair: '一对', TwoPair: '两对', ThreeOfAKind: '三条', Straight: '顺子',
  Flush: '同花', FullHouse: '葫芦', FourOfAKind: '四条', StraightFlush: '同花顺', RoyalFlush: '皇家同花顺',
}
