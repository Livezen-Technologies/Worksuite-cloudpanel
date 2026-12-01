import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, fireEvent, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes } from 'react-router'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '../lib/auth'
import { Login, OneAuthCallback, leadsWithOneAuth } from '../pages/auth/Auth'
import { WorkSuiteLink } from '../components/WorkSuiteLink'
import { ToastProvider } from '../components/Toasts'

const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })
type Call = { url: string; method: string; body: unknown }

/** Sign in with WorkSuite (docs/oneauth.md): the sign-in page button, the callback page and the account link card. */
describe('Sign in with WorkSuite', () => {
  const assign = vi.fn()
  let calls: Call[] = []
  const serve = (routes: (c: Call) => Response | undefined) => {
    vi.stubGlobal('fetch', vi.fn(async (url: string, init?: RequestInit) => {
      const c = { url: String(url), method: init?.method ?? 'GET', body: init?.body ? JSON.parse(String(init.body)) : null }
      calls.push(c)
      return routes(c) ?? json({}, 404)
    }))
  }
  const config = (policy: string, enabled = true) => (c: Call) => c.url.includes('/auth/config') ? json({ data: { captcha: null, sso: [], oneauth: { enabled, policy, label: 'WorkSuite' } } }) : undefined
  const at = (path: string, routes = <><Route path="/login" element={<Login />} /><Route path="/auth/oneauth/callback" element={<OneAuthCallback />} /><Route path="/admin" element={<p>admin home</p>} /><Route path="/admin/account" element={<p>account page</p>} /></>) => render(
    <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><ToastProvider><AuthProvider>
      <MemoryRouter initialEntries={[path]}><Routes>{routes}</Routes></MemoryRouter>
    </AuthProvider></ToastProvider></QueryClientProvider>)

  beforeEach(() => {
    sessionStorage.clear(); localStorage.clear(); calls = []; assign.mockReset()
    localStorage.setItem('wsc_signed_out', '1')
    vi.stubGlobal('location', { ...window.location, assign })
  })

  it('leads only under preferred / required, and not with ?local=1', () => {
    const p = (q = '') => new URLSearchParams(q)
    expect(leadsWithOneAuth({ oneauth: { enabled: true, policy: 'oneauth_optional' } }, p())).toBe(false)
    expect(leadsWithOneAuth({ oneauth: { enabled: true, policy: 'oneauth_preferred' } }, p())).toBe(true)
    expect(leadsWithOneAuth({ oneauth: { enabled: true, policy: 'oneauth_required' } }, p())).toBe(true)
    expect(leadsWithOneAuth({ oneauth: { enabled: true, policy: 'oneauth_required' } }, p('local=1'))).toBe(false)
    expect(leadsWithOneAuth({ oneauth: { enabled: false, policy: 'oneauth_required' } }, p())).toBe(false)
    expect(leadsWithOneAuth({}, p())).toBe(false)
  })

  it('local: no button, the page is as before', async () => {
    serve(config('local', false))
    at('/login')
    await screen.findByLabelText('Password')
    await waitFor(() => expect(calls.some((c) => c.url.includes('/auth/config'))).toBe(true))
    expect(screen.queryByText('Sign in with WorkSuite')).toBeNull()
  })

  it('optional: the button sits under the password form and goes to OneAuth', async () => {
    serve((c) => config('oneauth_optional')(c) ?? (c.url.includes('/auth/oneauth/start') ? json({ data: { url: 'https://account.worksuitecloud.com/oauth/authorize?state=s' } }) : undefined))
    at('/login')
    fireEvent.click(await screen.findByText('Sign in with WorkSuite'))
    expect(screen.getByLabelText('Password')).toBeTruthy()
    await waitFor(() => expect(assign).toHaveBeenCalledWith('https://account.worksuitecloud.com/oauth/authorize?state=s'))
  })

  it('preferred: leads with WorkSuite, the password behind "Use a password instead"', async () => {
    serve(config('oneauth_preferred'))
    at('/login')
    await screen.findByText('Sign in with WorkSuite')
    expect(screen.queryByLabelText('Password')).toBeNull()
    expect(screen.getByText('Create an account')).toBeTruthy()
    fireEvent.click(screen.getByText('Use a password instead'))
    expect(screen.getByLabelText('Password')).toBeTruthy()
  })

  it('required: no Create an account; the break-glass form behind "Administrator sign-in"', async () => {
    serve(config('oneauth_required'))
    at('/login')
    await screen.findByText('Sign in with WorkSuite')
    expect(screen.queryByText('Create an account')).toBeNull()
    fireEvent.click(screen.getByText('Administrator sign-in'))
    expect(screen.getByLabelText('Password')).toBeTruthy()
    expect(screen.queryByText('Forgot password?')).toBeNull()
  })

  it('shows the "no access" notice', async () => {
    serve(config('oneauth_optional'))
    at('/login?oneauth=no_access')
    expect(await screen.findByText(/don't have access to CloudPanel with this WorkSuite account/)).toBeTruthy()
  })

  describe('callback page', () => {
    it('first sign-in: asks for the current password once, then links and signs in', async () => {
      serve((c) => {
        if (c.url.includes('/auth/oneauth/callback')) return json({ error: { code: 'oneauth_link_required', message: 'Confirm', link_required: true, pending: 'p1', email: 'alice@example.test', mfa_required: false, passkey_available: false } }, 409)
        if (c.url.includes('/auth/oneauth/confirm-link')) return json({ data: { token: 't1', user: {} } })
        if (c.url.endsWith('/me')) return json({ data: { user: { id: 'u' }, role: 'super_admin', permissions: [] } })
        return undefined
      })
      at('/auth/oneauth/callback?code=c&state=s&iss=https%3A%2F%2Fauth.worksuitecloud.com')
      expect(await screen.findByText('Link your WorkSuite account')).toBeTruthy()
      expect(calls.find((c) => c.url.includes('/auth/oneauth/callback'))?.body).toEqual({ code: 'c', state: 's', iss: 'https://auth.worksuitecloud.com' })
      await userEvent.type(screen.getByLabelText('Current CloudPanel password'), 'pw')
      fireEvent.click(screen.getByText('Link and sign in'))
      expect(await screen.findByText('admin home')).toBeTruthy()
      expect(calls.find((c) => c.url.includes('/confirm-link'))?.body).toEqual({ pending: 'p1', password: 'pw' })
    })

    it('second step: the code goes with the ticket', async () => {
      serve((c) => {
        if (c.url.includes('/auth/oneauth/callback')) return json({ error: { code: 'unauthenticated', message: 'Enter the code', mfa_required: true, ticket: 'tk', passkey_available: true } }, 401)
        if (c.url.includes('/auth/oneauth/second-factor')) return json({ data: { token: 't1', user: {} } })
        if (c.url.endsWith('/me')) return json({ data: { user: { id: 'u' }, role: 'super_admin', permissions: [] } })
        return undefined
      })
      at('/auth/oneauth/callback?code=c&state=s')
      expect(await screen.findByText('Two-step verification')).toBeTruthy()
      expect(screen.getByText('Use a passkey instead')).toBeTruthy()
      await userEvent.click(screen.getAllByRole('textbox')[0])
      await userEvent.paste('123456')
      fireEvent.click(screen.getByText('Verify and sign in'))
      expect(await screen.findByText('admin home')).toBeTruthy()
      expect(calls.find((c) => c.url.includes('/second-factor'))?.body).toEqual({ ticket: 'tk', otp: '123456' })
    })

    it('no access goes back to the sign-in page with its notice; a link returns to the account page', async () => {
      serve((c) => {
        if (c.url.includes('/auth/oneauth/callback')) return json({ error: { code: 'oneauth_no_access', message: 'No access' } }, 403)
        return config('oneauth_optional')(c)
      })
      at('/auth/oneauth/callback?code=c&state=s')
      expect(await screen.findByText(/don't have access to CloudPanel with this WorkSuite account/)).toBeTruthy()
    })

    it('a link started on the account page returns there', async () => {
      serve((c) => c.url.includes('/auth/oneauth/callback') ? json({ data: { linked: { email: 'a@x.lk' }, return_to: '/admin/account' } }) : undefined)
      at('/auth/oneauth/callback?code=c&state=s')
      expect(await screen.findByText('account page')).toBeTruthy()
    })
  })

  describe('account security card', () => {
    const card = () => render(<ToastProvider><MemoryRouter initialEntries={['/app/account']}><Routes><Route path="/app/account" element={<WorkSuiteLink />} /></Routes></MemoryRouter></ToastProvider>)

    it('is hidden while Sign in with WorkSuite is off and nothing is linked', async () => {
      serve((c) => c.url.includes('/me/oneauth') ? json({ data: { offered: false, policy: 'local', label: 'WorkSuite', link: null, can_unlink: false } }) : undefined)
      card()
      await waitFor(() => expect(calls.length).toBe(1))
      expect(screen.queryByText('WorkSuite account')).toBeNull()
    })

    it('links: asks for a one-time address with the way back, and goes to OneAuth', async () => {
      serve((c) => {
        if (c.url.includes('/me/oneauth/link')) return json({ data: { url: 'https://account.worksuitecloud.com/oauth/authorize?prompt=login', expires_in: 600 } })
        if (c.url.includes('/me/oneauth')) return json({ data: { offered: true, policy: 'oneauth_optional', label: 'WorkSuite', link: null, can_unlink: false } })
        return undefined
      })
      card()
      fireEvent.click(await screen.findByText('Link WorkSuite account'))
      await waitFor(() => expect(assign).toHaveBeenCalledWith('https://account.worksuitecloud.com/oauth/authorize?prompt=login'))
      expect(calls.find((c) => c.url.includes('/me/oneauth/link'))?.body).toEqual({ return_to: '/app/account' })
    })

    it('shows the link and unlinks after confirming', async () => {
      const linked = { offered: true, policy: 'oneauth_optional', label: 'WorkSuite', link: { issuer: 'https://account.worksuitecloud.com/oauth', email: 'alice@example.test', linked_at: '2026-11-30T10:00:00Z', last_login_at: null, linked_via: 'own' }, can_unlink: true }
      serve((c) => {
        if (c.method === 'DELETE') return json({ data: { ...linked, link: null, can_unlink: false } })
        if (c.url.includes('/me/oneauth')) return json({ data: linked })
        return undefined
      })
      card()
      expect(await screen.findByText('alice@example.test')).toBeTruthy()
      fireEvent.click(screen.getByText('Unlink'))
      fireEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Unlink' }))
      expect(await screen.findByText('Link WorkSuite account')).toBeTruthy()
      expect(calls.some((c) => c.method === 'DELETE' && c.url.includes('/me/oneauth'))).toBe(true)
    })

    it('under required, the link stays', async () => {
      serve((c) => c.url.includes('/me/oneauth') ? json({ data: { offered: true, policy: 'oneauth_required', label: 'WorkSuite', link: { issuer: 'x', email: 'a@x.lk', linked_at: null, last_login_at: null, linked_via: 'first_sign_in' }, can_unlink: false } }) : undefined)
      card()
      expect(await screen.findByText(/required here, so the link stays/)).toBeTruthy()
      expect(screen.queryByText('Unlink')).toBeNull()
    })
  })
})
