import { computed, onMounted, onScopeDispose, ref } from 'vue'
import { ApiError, errorLabel } from '../api/client'
import { useIdentity } from '../stores/identity'

export function useWorkspaceSession() {
  const identity = useIdentity()
  const checking = ref(true)
  const problem = ref('')
  const now = ref(performance.now())
  let active = true
  let epoch = 0
  const player = computed(() => identity.current.kind === 'player' ? identity.current : null)
  const freshAdmin = computed(() => player.value?.role === 'admin' && player.value.recentUntil > now.value)

  async function verify(hide = true) {
    const revision = ++epoch
    if (hide) checking.value = true
    try {
      await identity.refresh(!hide)
      if (active && revision === epoch) problem.value = ''
    } catch (error) {
      if (active && revision === epoch) problem.value = errorLabel(error)
    } finally {
      if (active && revision === epoch) {
        now.value = performance.now()
        checking.value = false
      }
    }
  }
  const timer = setInterval(() => { now.value = performance.now() }, 250)
  const recheck = setInterval(() => { if (!document.hidden && !checking.value) void verify(false) }, 20_000)
  function foreground() {
    if (!document.hidden) void verify()
  }
  onMounted(() => {
    void verify()
    document.addEventListener('visibilitychange', foreground)
    window.addEventListener('pageshow', foreground)
  })
  onScopeDispose(() => {
    active = false
    clearInterval(timer)
    clearInterval(recheck)
    document.removeEventListener('visibilitychange', foreground)
    window.removeEventListener('pageshow', foreground)
  })
  function accessFailure(error: unknown) {
    if (!(error instanceof ApiError)) return
    if (error.code === 'AUTH_REQUIRED' || error.code === 'PASSWORD_CHANGE_REQUIRED') identity.expire()
    else if (error.code === 'FORBIDDEN') void verify()
  }
  return { player, freshAdmin, checking, problem, verify, accessFailure }
}
