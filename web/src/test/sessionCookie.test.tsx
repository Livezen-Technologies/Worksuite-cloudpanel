import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, fireEvent, waitFor } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { api, tokenStore } from '../api/client'
import { AuthProvider, useAuth } from '../lib/auth'
import { endImpersonation, startImpersonation } from '../lib/impersonation'

/** SSO-ONEAUTH (BFF): with the API's PANEL_SESSION_COOKIE=on no token ever lands in browser storage. */
const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })
const allStorage = () => JSON.stringify({ ...localStorage }) + JSON.stringify({ ...sessionStorage })
const me = { user: { id: 'u1', name: 'Ann', email: 'ann@example.test' }, organization: { id: 'o1', name: 'Org' }, role: 'owner', permissions: [] }

function LoginProbe() {
  const { login, me: m } = useAuth()
  return <div><button type="button" onClick={() => void login('ann@example.test', 'pw')}>go</button>{m ? <span>in:{m.user.name}</span> : null}</div>
}

describe('cookie session (BFF)', () => {
  const calls: { url: string; init?: RequestInit }[] = []
  beforeEach(() => {
    calls.length = 0
    localStorage.clear(); sessionStorage.clear(); tokenStore.clear()
    document.cookie = 'panel_signed_in=; Max-Age=0; path=/'
    vi.stubGlobal('fetch', vi.fn(async (url: string, init?: RequestInit) => {
      calls.push({ url: String(url), init })
      if (String(url).endsWith('/auth/login')) { document.cookie = 'panel_signed_in=1; path=/'; return json({ data: { session: 'cookie', user: me.user } }) }
      if (String(url).endsWith('/me')) return document.cookie.includes('panel_signed_in=1') ? json({ data: me }) : json({ error: { code: 'unauthenticated' } }, 401)
      if (String(url).includes('/impersonate')) return json({ data: { session: 'cookie', user: { name: 'C' } } })
      if (String(url).endsWith('/auth/logout')) return json({ data: { restored: true } })
      return json({}, 404)
    }))
  })

  it('signs in without keeping any token in localStorage or sessionStorage', async () => {
    render(<QueryClientProvider client={new QueryClient()}><AuthProvider><LoginProbe /></AuthProvider></QueryClientProvider>)
    fireEvent.click(screen.getByText('go'))
    await waitFor(() => expect(screen.getByText('in:Ann')).toBeTruthy())
    expect(tokenStore.get()).toBeNull()
    expect(allStorage()).not.toMatch(/token|\|/i)
    // Every call carries the CSRF marker and no Authorization header.
    const login = calls.find((c) => c.url.endsWith('/auth/login'))!
    const h = login.init?.headers as Record<string, string>
    expect(h['X-Requested-With']).toBe('XMLHttpRequest')
    expect(h.Authorization).toBeUndefined()
    expect(login.init?.credentials).toBe('same-origin')
  })

  it('support sessions keep the admin session on the server, not in sessionStorage', async () => {
    const assign = vi.fn()
    vi.stubGlobal('location', { ...window.location, assign })
    await startImpersonation('c1', 'Ticket 4411')
    expect(allStorage()).not.toMatch(/staff-token|\|/)
    expect(tokenStore.get()).toBeNull()
    await endImpersonation()
    expect(assign).toHaveBeenLastCalledWith('/admin/customers/c1')
    expect(allStorage()).toBe('{}{}')
  })

  it('still sends a bearer header when the API hands out a token (switch off, today)', async () => {
    tokenStore.set('legacy')
    await api.get('/x').catch(() => {})
    expect((calls.at(-1)!.init?.headers as Record<string, string>).Authorization).toBe('Bearer legacy')
    tokenStore.clear()
  })
})
