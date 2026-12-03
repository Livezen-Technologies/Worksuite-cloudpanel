import { describe, expect, it, vi } from 'vitest'
import { createLocalSessionClient, DEFAULT_LAUNCHER_FEED } from '../lib/worksuite'

describe('launcher feed', () => {
  it('is fetched without credentials, because the public feed answers CORS *', async () => {
    const fetchMock = vi.fn(async (_input: RequestInfo | URL, _init?: RequestInit) => new Response(JSON.stringify({ apps: [] }), { status: 200, headers: { 'Content-Type': 'application/json' } }))
    vi.stubGlobal('fetch', fetchMock)
    const client = createLocalSessionClient({ appId: 'panel', signOut: async () => {} })
    await client.registry.list({ force: true }).catch(() => undefined)
    const call = fetchMock.mock.calls.find((c) => String(c[0]).startsWith(DEFAULT_LAUNCHER_FEED))
    expect(call).toBeTruthy()
    expect((call![1] as RequestInit | undefined)?.credentials).toBe('omit')
    vi.unstubAllGlobals()
  })
})
