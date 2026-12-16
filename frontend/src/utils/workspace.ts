import { computed, inject, onScopeDispose, ref, shallowRef, watch } from 'vue'
import type { InjectionKey, Ref } from 'vue'
import { api, ApiError, errorLabel } from '../api/client'
import type { RequestSpec } from '../api/client'

export const workspaceFailure: InjectionKey<(error: unknown) => void> = Symbol('workspaceFailure')
export const walletPending: InjectionKey<Ref<RequestSpec | null>> = Symbol('walletPending')

export function useResource<T>(path: () => string | undefined) {
  const reportFailure = inject(workspaceFailure, () => {})
  const value = shallowRef<T>()
  const problem = ref('')
  const loading = ref(false)
  let request = 0
  async function refresh() {
    const version = ++request
    const endpoint = path()
    value.value = undefined
    problem.value = ''
    loading.value = !!endpoint
    if (!endpoint) return
    try {
      const data = await api<T>(endpoint)
      if (version === request) value.value = data
    } catch (error) {
      if (version !== request) return
      problem.value = errorLabel(error)
      reportFailure(error)
    } finally {
      if (version === request) loading.value = false
    }
  }
  watch(path, refresh, { immediate: true })
  onScopeDispose(() => { request++ })
  return { value, problem, loading, refresh }
}

type CursorPage<T> = { items: T[]; next_cursor: string | null }
const pageSize = 20

export function usePage<T>(base: () => string | undefined, cursor = false) {
  const position = ref(0)
  const cursors = ref<string[]>([])
  watch(base, () => { position.value = 0; cursors.value = [] }, { flush: 'sync' })
  const source = useResource<T[] | CursorPage<T>>(() => {
    const path = base()
    if (!path) return undefined
    const params = new URLSearchParams({ limit: String(cursor ? pageSize : pageSize + 1) })
    if (position.value) {
      if (cursor) params.set('cursor', cursors.value[position.value - 1])
      else params.set('offset', String(position.value * pageSize))
    }
    return path + (path.includes('?') ? '&' : '?') + params
  })
  const rows = computed(() => Array.isArray(source.value.value) ? source.value.value.slice(0, pageSize) : source.value.value?.items ?? [])
  const next = computed(() => Array.isArray(source.value.value)
    ? position.value * pageSize < 100_000 && source.value.value.length > pageSize : !!source.value.value?.next_cursor)
  return { ...source, rows, next, position,
    forward() {
      if (!next.value) return
      if (cursor && !Array.isArray(source.value.value)) cursors.value[position.value] = source.value.value!.next_cursor!
      position.value++
    },
    back() { if (position.value) position.value-- },
  }
}

export function useAction(retainUnknown = false) {
  const reportFailure = inject(workspaceFailure, () => {})
  const busy = ref(false)
  const notice = ref('')
  const failed = ref(false)
  const uncertain = shallowRef<RequestSpec | null>(null)
  let live = true
  onScopeDispose(() => { live = false; uncertain.value = null })
  async function run<T>(request: RequestSpec, success: string, onError?: (error: unknown) => void): Promise<T | undefined> {
    if (busy.value) return
    busy.value = true
    failed.value = false
    notice.value = ''
    try {
      const result = await api<T>(request)
      if (!live) return
      uncertain.value = null
      notice.value = success
      return result
    } catch (error) {
      if (!live) return
      failed.value = true
      if (retainUnknown && error instanceof ApiError && error.unknownResult) {
        uncertain.value = request
        notice.value = '结果待确认。请用原请求核对，编号 ' + request.id
      } else {
        if (uncertain.value !== request || !(error instanceof ApiError)
          || !['AUTH_REQUIRED', 'REAUTHENTICATION_REQUIRED', 'CSRF_INVALID', 'RATE_LIMITED'].includes(error.code)) uncertain.value = null
        notice.value = errorLabel(error)
      }
      onError?.(error)
      reportFailure(error)
    } finally {
      busy.value = false
    }
  }
  return { busy, notice, failed, uncertain, run }
}
