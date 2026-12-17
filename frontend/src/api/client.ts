import { newPasswordMessage } from '../utils/password'

export class ApiError extends Error {
  constructor(public code: string, public status = 0, public unknownResult = false) {
    super(code)
  }
}

const errors: Record<string, string> = {
  AUTH_REQUIRED: '会话已失效，请重新登录或进入。',
  AUTH_INVALID_CREDENTIALS: '用户名或密码有误。',
  INVALID_PASSWORD: newPasswordMessage,
  REAUTHENTICATION_REQUIRED: '管理员近期验证已过期，请重新验证密码。',
  PASSWORD_CHANGE_REQUIRED: '请先完成密码修改。',
  FORBIDDEN: '当前身份无权执行此操作。加入房间时请核对密码和旁观权限。',
  RESOURCE_NOT_FOUND: '找不到这个房间或请求的资源。',
  ROOM_STATE_CONFLICT: '房间已关闭、正在关闭，或当前状态不允许此操作。',
  VERSION_CONFLICT: '房间状态已变化，请同步后重试。',
  SEAT_ADMISSION_CHANGED: '原入座已失效，追加请求已拒绝。',
  CSRF_INVALID: '验证已失效，请刷新页面后重试。',
  VALIDATION_ERROR: '请检查输入、金额和房间配置。',
  ILLEGAL_ACTION: '当前轮次不接受这个行动。',
  NOT_YOUR_TURN: '当前尚未轮到你。',
  ROOM_PAUSED: '当前手牌已暂停。',
  TURN_NOT_OPEN: '行动观察时间尚未结束。',
  INSUFFICIENT_FUNDS: '可用筹码不足。',
  INSUFFICIENT_WALLET_BALANCE: '可用钱包余额不足。',
  LAST_ACTIVE_ADMIN: '必须保留至少一个启用的管理员账号。',
  IDEMPOTENCY_KEY_REUSED: '该请求标识已经用于不同的操作。',
  USERNAME_TAKEN: '用户名已被使用。',
  REGISTRATION_CLOSED: '当前未开放无邀请码注册，请输入有效邀请码。',
  INVALID_INVITATION: '邀请码无效、已过期、已使用或已撤销，请核对后重试。',
  PRIVATE_HISTORY_UNAVAILABLE: '此手的私有历史暂时无法读取，请稍后重试。',
  RATE_LIMITED: '操作过于频繁，请稍后再试。',
  DATABASE_BUSY: '服务正忙，可使用原请求重试。',
  SERVICE_RECOVERING: '权威服务正在恢复或暂时无法连接。',
  NETWORK: '连接中断，结果可能尚未确认。',
}
export function errorLabel(error: unknown): string {
  const code = error instanceof ApiError ? error.code : typeof error === 'string' ? error : 'NETWORK'
  return errors[code] ?? `请求未完成（${code}）。`
}

export type Json = Record<string, unknown>
export type RequestSpec = { method: string; path: string; body?: Json; preauth?: boolean; id?: string; expectedAccountId?: string }
export function requestId() { return crypto.randomUUID() }
export function write(method: string, path: string, body?: Json, preauth = false): RequestSpec {
  return { method, path, body, preauth, id: requestId() }
}
export function cookie(name: string, source = document.cookie): string | undefined {
  const item = source.split(';').map(value => value.trim()).find(value => value.startsWith(name + '='))
  return item === undefined ? undefined : decodeURIComponent(item.slice(name.length + 1))
}
export function csrfCookie(preauth = false) {
  return preauth ? 'metpoker_preauth_csrf' : 'metpoker_csrf'
}

export async function api<T>(request: RequestSpec | string): Promise<T> {
  const spec = typeof request === 'string' ? { method: 'GET', path: request } : request
  const modifying = spec.method !== 'GET'
  const headers: Record<string, string> = { Accept: 'application/json' }
  if (modifying) {
    const key = csrfCookie(spec.preauth)
    if (!cookie(key)) await api('/auth/csrf')
    const csrf = cookie(key)
    if (!csrf || !spec.id) throw new ApiError('CSRF_INVALID', 403)
    headers['X-CSRF-Token'] = csrf
    headers['X-Request-ID'] = spec.id
    if (spec.expectedAccountId) headers['X-Expected-Account-ID'] = spec.expectedAccountId
    headers['Content-Type'] = 'application/json'
  }
  const abort = new AbortController()
  const timer = setTimeout(() => abort.abort(), 8_000)
  try {
    const response = await fetch('/api/v1' + spec.path, {
      method: spec.method, headers, credentials: 'same-origin', cache: 'no-store',
      body: modifying ? JSON.stringify(spec.body ?? {}) : undefined, signal: abort.signal,
    })
    const message = await response.json()
    if (!response.ok) {
      const raw = message.error?.code
      const code = typeof raw === 'string' && /^[A-Z_0-9]{2,60}$/.test(raw) ? raw : `HTTP_${response.status}`
      throw new ApiError(code, response.status, modifying && (response.status === 503 || response.status >= 500))
    }
    return message.data as T
  } catch (error) {
    if (error instanceof ApiError) throw error
    throw new ApiError('NETWORK', 0, modifying)
  } finally {
    clearTimeout(timer)
  }
}
export const roomPath = (id: string) => '/rooms/' + encodeURIComponent(id)
