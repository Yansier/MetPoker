let channel: BroadcastChannel | undefined

export function listenForSessionChanges(refresh: () => void) {
  if (typeof BroadcastChannel === 'undefined') return
  channel = new BroadcastChannel('metpoker.session-change')
  channel.onmessage = refresh
}

export function announceSessionChange() {
  channel?.postMessage(null)
}
