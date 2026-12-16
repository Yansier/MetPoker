import { createApp, h, nextTick, ref } from 'vue'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { useAction, usePage, useResource, workspaceFailure } from '../src/utils/workspace'

function response(data: unknown) {
  return new Response(JSON.stringify({ data }), { headers: { 'Content-Type': 'application/json' } })
}

function mounted<T>(setup: () => T, denied = vi.fn()) {
  let model!: T
  const element = document.createElement('div')
  const app = createApp({ setup() { model = setup(); return () => h('div') } })
  app.provide(workspaceFailure, denied)
  app.mount(element)
  return { model, close: () => app.unmount(), denied }
}

afterEach(() => { vi.unstubAllGlobals(); document.cookie = 'metpoker_csrf=; Max-Age=0; Path=/' })

describe('management workspace requests', () => {
  it('ignores stale query results and errors after scope disposal', async () => {
    const requests: ((reply: Response) => void)[] = []
    vi.stubGlobal('fetch', vi.fn(() => new Promise<Response>(resolve => requests.push(resolve))))
    const endpoint = ref('/older')
    const { model, close, denied } = mounted(() => useResource<{ value: string }>(() => endpoint.value))
    endpoint.value = '/newer'
    await nextTick()
    requests[1](response({ value: 'newer' }))
    await vi.waitFor(() => expect(model.value.value?.value).toBe('newer'))
    requests[0](response({ value: 'older' }))
    await new Promise(resolve => setTimeout(resolve, 0))
    expect(model.value.value?.value).toBe('newer')
    const checking = model.refresh()
    close()
    requests[2](new Response(JSON.stringify({ error: { code: 'AUTH_REQUIRED' } }), { status: 401 }))
    await checking
    expect(model.value.value).toBeUndefined()
    expect(denied).not.toHaveBeenCalled()
  })

  it('uses the server cursor and resets pagination when the data source changes', async () => {
    const fetch = vi.fn(async (_url: string) => response({ items: ['row'], next_cursor: 'second/part' }))
    vi.stubGlobal('fetch', fetch)
    const endpoint = ref('/hands')
    const { model, close } = mounted(() => usePage<string>(() => endpoint.value, true))
    try {
      await vi.waitFor(() => expect(model.next.value).toBe(true))
      model.forward()
      await vi.waitFor(() => expect(fetch).toHaveBeenCalledTimes(2))
      expect(fetch.mock.calls[1]?.[0]).toBe('/api/v1/hands?limit=20&cursor=second%2Fpart')
      endpoint.value = '/filtered'
      await vi.waitFor(() => expect(fetch).toHaveBeenCalledTimes(3))
      expect(model.position.value).toBe(0)
      expect(fetch.mock.calls[2]?.[0]).toBe('/api/v1/filtered?limit=20')
    } finally { close() }
  })

  it('replays an uncertain operation with the original body and request ID', async () => {
    document.cookie = 'metpoker_csrf=issued; Path=/'
    const fetch = vi.fn<(url: string, init?: RequestInit) => Promise<Response>>()
      .mockRejectedValueOnce(new TypeError('response lost'))
      .mockResolvedValueOnce(response({ operation_status: 'completed' }))
    vi.stubGlobal('fetch', fetch)
    const { model, close } = mounted(() => useAction(true))
    try {
      const request = { path: '/admin/invitations', method: 'POST', body: {}, id: 'same-id' }
      expect(await model.run(request, 'Issued')).toBeUndefined()
      expect(model.uncertain.value).toBe(request)
      expect(model.notice.value).toContain(request.id)
      expect(await model.run(model.uncertain.value!, 'Confirmed')).toEqual({ operation_status: 'completed' })
      expect(fetch.mock.calls[0][1]?.headers).toEqual(fetch.mock.calls[1][1]?.headers)
      expect(fetch.mock.calls[0][1]?.body).toEqual(fetch.mock.calls[1][1]?.body)
      expect(model.uncertain.value).toBeNull()
    } finally { close() }
  })
})
