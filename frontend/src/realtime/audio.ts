import type { TableEvent } from '../types'

const assets = {
  deal: new URL('../assets/audio/deal.ogg', import.meta.url).href,
  board: new URL('../assets/audio/board.ogg', import.meta.url).href,
  check: new URL('../assets/audio/check.ogg', import.meta.url).href,
  fold: new URL('../assets/audio/fold.ogg', import.meta.url).href,
  call: new URL('../assets/audio/call.ogg', import.meta.url).href,
  chips: new URL('../assets/audio/chips.ogg', import.meta.url).href,
}
type Sound = keyof typeof assets | 'turn' | 'result'
export type AudioPreference = { enabled: boolean; volume: number }
const preferenceKey = 'metpoker.game-audio'
const defaults = { enabled: true, volume: 35 }
const volume = (value: number) => Number.isFinite(value) ? Math.round(Math.min(100, Math.max(0, value))) : defaults.volume

export function audioPreference(storage: Pick<Storage, 'getItem'> = localStorage): AudioPreference {
  try {
    const saved = JSON.parse(storage.getItem(preferenceKey) ?? '{}')
    return { enabled: saved?.enabled !== false, volume: volume(saved?.volume) }
  } catch { return { ...defaults } }
}

export class EventCursor {
  private hand = ''
  private seen = 0

  advance(hand: string, events: TableEvent[], live: boolean): TableEvent[] {
    if (hand !== this.hand) {
      this.hand = hand
      this.seen = 0
    }
    const next = events.filter(event => event.seq > this.seen)
    this.seen = next.at(-1)?.seq ?? this.seen
    return live ? next : []
  }
}

function gameSound(event: TableEvent): Sound | undefined {
  switch (event.type) {
    case 'hand_started': return 'deal'
    case 'board': return 'board'
    case 'action': return ['check', 'fold', 'call'].includes(event.action) ? event.action as Sound : 'chips'
    case 'settled': return 'result'
    default: return undefined
  }
}

export class AudioService {
  private context?: AudioContext
  private gain?: GainNode
  private preloaded = false
  private buffers = new Map<keyof typeof assets, AudioBuffer>()
  private preference: AudioPreference

  constructor(preference: AudioPreference, private readonly createContext = () => new AudioContext(),
    private readonly isVisible = () => document.visibilityState === 'visible') {
    this.preference = { ...preference }
  }

  set(preference: AudioPreference, storage: Pick<Storage, 'setItem'> = localStorage) {
    this.preference = { enabled: preference.enabled, volume: volume(preference.volume) }
    if (this.gain) this.gain.gain.value = this.preference.enabled ? this.preference.volume / 100 : 0
    try { storage.setItem(preferenceKey, JSON.stringify(this.preference)) } catch { /* Keep the current session preference. */ }
  }

  async unlock() {
    try {
      if (!this.context) {
        this.context = this.createContext()
        this.gain = this.context.createGain()
        this.gain.gain.value = this.preference.enabled ? this.preference.volume / 100 : 0
        this.gain.connect(this.context.destination)
      }
      const context = this.context
      if (context.state === 'suspended') await context.resume()
      if (context.state !== 'running' || this.preloaded || !this.preference.enabled) return
      this.preloaded = true
      await Promise.allSettled(Object.entries(assets).map(async ([key, path]) => {
        const response = await fetch(path)
        if (!response.ok) return
        const buffer = await context.decodeAudioData(await response.arrayBuffer())
        if (this.context === context) this.buffers.set(key as keyof typeof assets, buffer)
      }))
    } catch { /* Audio is optional even when browser policy blocks it. */ }
  }

  events(events: TableEvent[]) {
    const sounds = new Set(events.map(gameSound))
    if (sounds.has('result') && sounds.has('chips')) sounds.delete('chips')
    let offset = 0
    for (const sound of sounds) {
      if (sound) {
        this.play(sound, offset)
        offset += .075
      }
    }
  }

  play(sound: Sound, offset = 0) {
    const context = this.context
    if (!this.preference.enabled || !this.preference.volume || !this.isVisible() || context?.state !== 'running' || !this.gain) return
    try {
      const when = context.currentTime + offset
      if (sound === 'turn' || sound === 'result') {
        const tone = context.createOscillator()
        const envelope = context.createGain()
        tone.type = 'sine'
        tone.frequency.value = sound === 'turn' ? 660 : 480
        envelope.gain.setValueAtTime(.11, when)
        envelope.gain.exponentialRampToValueAtTime(.001, when + .12)
        tone.connect(envelope).connect(this.gain)
        tone.start(when)
        tone.stop(when + .12)
      } else {
        const buffer = this.buffers.get(sound)
        if (!buffer) return
        const source = context.createBufferSource()
        source.buffer = buffer
        source.connect(this.gain)
        source.start(when)
      }
    } catch { /* No sound failure can interrupt the room update. */ }
  }

  close() {
    const context = this.context
    this.context = undefined
    this.buffers.clear()
    void context?.close().catch(() => {})
  }
}
