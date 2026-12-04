/** Customer Account → "Turn on" two-factor: the WorkSuite 2-step verification wizard on POST /me/mfa/enable and /confirm. */
import { describe, it, expect, vi, beforeAll, beforeEach } from 'vitest'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter } from 'react-router'
import { installJsdomPolyfills } from '@worksuite/ui-components/testing'
import { ToastProvider } from '../components/Toasts'
import { JobsProvider } from '../api/jobs'
import { AuthProvider } from '../lib/auth'
import { Account } from '../pages/app/Panel'
import { issuerOf } from '../components/TwoFactorSetupDialog'

const SECRET = 'JBSWY3DPEHPK3PXP'
const OTPAUTH = `otpauth://totp/CloudPanel:ann%40example.com?secret=${SECRET}&issuer=CloudPanel&digits=6&period=30`

function json(status: number, body: unknown) { return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } }) }

let calls: { path: string; method: string; body?: unknown }[] = []
let mfaOn = false
function api() {
  vi.stubGlobal('fetch', vi.fn(async (url: string, init?: RequestInit) => {
    const path = new URL(url, 'http://x').pathname.replace(/^\/api\/v1/, '')
    const method = init?.method ?? 'GET'
    const body = init?.body ? JSON.parse(String(init.body)) : undefined
    calls.push({ path, method, body })
    if (path === '/me') return json(200, { data: { user: { id: 'u1', name: 'Ann', email: 'ann@example.com', mfa_enabled: mfaOn }, organization: { id: 'o1', name: 'Acme' }, role: 'owner', permissions: [] } })
    if (path === '/app/account') return json(200, { data: { name: 'Ann', email: 'ann@example.com', mfa_enabled: mfaOn, team: [] } })
    if (path === '/me/mfa/enable') return json(200, { data: { secret: SECRET, otpauth_url: OTPAUTH } })
    if (path === '/me/mfa/confirm') {
      if (body?.otp === '123456') { mfaOn = true; return json(200, { data: { mfa_enabled: true } }) }
      return json(422, { error: { code: 'validation_failed', message: 'The given data was invalid.', fields: { otp: ['The code is incorrect. Check the time on your device and try again.'] } } })
    }
    return json(200, { data: [], meta: { page: 1, per_page: 100, total: 0 } })
  }))
}

function renderAccount() {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(<QueryClientProvider client={qc}><MemoryRouter><ToastProvider><JobsProvider><AuthProvider><Account /></AuthProvider></JobsProvider></ToastProvider></MemoryRouter></QueryClientProvider>)
}

beforeAll(() => installJsdomPolyfills())
beforeEach(() => { calls = []; mfaOn = false; localStorage.setItem('dmp.token', 't'); api() })

describe('two-factor setup', () => {
  it('walks Get an app → Scan → Verify → Done on the panel API, then shows two-factor as on', async () => {
    const user = userEvent.setup()
    renderAccount()
    await user.click(await screen.findByRole('button', { name: 'Turn on' }))
    expect(calls.some((c) => c.path === '/me/mfa/enable' && c.method === 'POST')).toBe(true)

    expect(await screen.findByRole('heading', { name: 'Get an authenticator app' })).toBeInTheDocument()
    // No recovery codes from this API, so no "Save codes" step: Get an app, Scan, Verify.
    expect(within(screen.getByRole('list', { name: 'Setup progress' })).getAllByRole('listitem')).toHaveLength(3)
    expect(screen.queryByText('Save codes')).not.toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'Continue' }))

    expect(screen.getByRole('heading', { name: 'Scan the QR code' })).toBeInTheDocument()
    expect(screen.getByLabelText('Setup key')).toHaveTextContent('JBSW Y3DP EHPK 3PXP')
    expect(screen.getAllByText('ann@example.com').length).toBeGreaterThan(0)
    expect(await screen.findByRole('img', { name: /QR code that adds CloudPanel/ })).toHaveAttribute('src', expect.stringMatching(/^data:image\/png/))
    await user.click(screen.getByRole('button', { name: "I've added it" }))

    expect(screen.getByRole('heading', { name: /Enter the 6-digit code/ })).toBeInTheDocument()
    await user.keyboard('123456')

    expect(await screen.findByRole('heading', { name: '2-step verification is on' })).toBeInTheDocument()
    expect(calls.find((c) => c.path === '/me/mfa/confirm')?.body).toEqual({ otp: '123456' })
    await user.click(screen.getByRole('button', { name: 'Done' }))

    expect(await screen.findByText('Two-factor authentication is on')).toBeInTheDocument()
    await waitFor(() => expect(screen.queryByRole('button', { name: 'Turn on' })).not.toBeInTheDocument())
    expect(screen.getByText('On · authenticator app')).toBeInTheDocument()
  })

  it('shows the API reason for a wrong code and lets the person try again', async () => {
    const user = userEvent.setup()
    renderAccount()
    await user.click(await screen.findByRole('button', { name: 'Turn on' }))
    await user.click(await screen.findByRole('button', { name: 'Continue' }))
    await user.click(screen.getByRole('button', { name: "I've added it" }))
    await user.keyboard('000000')

    expect(await screen.findByText('The code is incorrect. Check the time on your device and try again.')).toBeInTheDocument()
    expect(screen.getByRole('heading', { name: /Enter the 6-digit code/ })).toBeInTheDocument()
    expect(mfaOn).toBe(false)
  })

  it('names the account in the authenticator after the issuer the API put in the link', () => {
    expect(issuerOf(OTPAUTH)).toBe('CloudPanel')
    expect(issuerOf('otpauth://totp/x?secret=A&issuer=Docker%20Manager%20Portal')).toBe('Docker Manager Portal')
    expect(issuerOf(undefined)).toBe('CloudPanel')
  })
})
