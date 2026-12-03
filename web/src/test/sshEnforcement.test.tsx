import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, within, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter } from 'react-router'
import type { ReactNode } from 'react'
import { ToastProvider } from '../components/Toasts'
import { ServerSshPanel } from '../components/ssh/ServerSshPanel'
import { GrantDrawer, accessConfig, type SshGrant } from '../components/ssh/sshShared'

function json(status: number, body: unknown) { return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } }) }
const person = (id: string, email: string) => ({ id, name: email.split('@')[0], email })
const grant = (over: Partial<SshGrant> = {}): SshGrant => ({
  id: 'g1', server: { id: 's1', name: 'node-01', environment: 'development', status: 'online' }, user: person('u2', 'staff@x.test'), requested_by: person('u1', 'admin@x.test'),
  access_level: 'standard', access_level_label: 'Standard Linux user', connection_methods: ['ssh'], purpose: 'Rotate the nginx logs', ticket_ref: null,
  duration_minutes: 60, status: 'active', expiring_soon: false, starts_at: null, activated_at: '2026-12-02T10:00:00Z', expires_at: '2026-12-02T11:00:00Z',
  expires_in_seconds: 2698, extensions: 0, decided_by: person('u1', 'admin@x.test'), decided_at: null, decision_notes: null, revoked_by: null, revoked_at: null,
  revoke_reason: null, key: { id: 'k1', name: 'laptop', fingerprint: 'SHA256:abc' }, policy: { id: 'p1', name: 'Default policy' }, requires_approval: false, created_at: '2026-12-02T09:59:00Z',
  can: { approve: false, reject: false, extend: false, revoke: true, certificate: true }, enforcement: 'enforced', unix_account: 'ws-0a1b2c3d', certificate: null, ...over,
})
const OPTIONS = { levels: [], durations: [60], methods: [], people: [], keys: [], me: person('u1', 'admin@x.test'),
  can: { request: true, assign: true, approve: true, extend: true, revoke: true, policies: true, emergency: true, view_all: true }, enforcement: { enabled: true, ca_configured: true } }
const CERT = { certificate: 'ssh-ed25519-cert-v01@openssh.com AAAAcert wsg', serial: 9, principal: 'ws-0a1b2c3d', key_fingerprint: 'SHA256:abc', valid_before: '2026-12-02T11:00:00Z',
  ca_fingerprint: 'SHA256:ca', file_name: 'ws-0a1b2c3d-cert.pub', ssh_config: 'Host ws-node-01\n  User ws-0a1b2c3d\n' }

const calls: { path: string; method: string; body?: unknown }[] = []
beforeEach(() => {
  calls.length = 0
  vi.stubGlobal('fetch', vi.fn(async (url: string, init?: RequestInit) => {
    const method = init?.method ?? 'GET'
    const path = new URL(url, 'http://x').pathname
    calls.push({ path, method, body: init?.body ? JSON.parse(String(init.body)) : undefined })
    if (method === 'POST' && path.endsWith('/certificate')) return json(201, { data: CERT })
    if (method === 'POST' && path.endsWith('/ssh/enforcement')) return json(202, { data: {} })
    if (path.endsWith('/ssh/options')) return json(200, { data: OPTIONS })
    if (path.endsWith('/ssh/access/g1')) return json(200, { data: { ...grant(), events: [] } })
    if (path.endsWith('/servers/s1/ssh/access')) return json(200, { data: [grant()], meta: { page: 1, per_page: 200, total: 1 }, stats: { active: 1, live_sessions: null, pending: 0, expired: 0, scheduled: 0 }, policy: null,
      scope: { role: 'super_admin', kind: 'super_admin', manager: false, max_profile: 'sudo', may_revoke: true, policies: true, emergency: true },
      enforcement: { enabled: true, ca_configured: true, ca_fingerprint: 'SHA256:ca', state: 'failed', at: '2026-12-02T09:00:00Z', message: 'The agent on node-01 is too old' } })
    return json(200, { data: [], meta: { page: 1, per_page: 100, total: 0 } })
  }))
})

function wrap(ui: ReactNode) {
  return render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><ToastProvider><MemoryRouter>{ui}</MemoryRouter></ToastProvider></QueryClientProvider>)
}

describe('SSH phase 2: enforcement and certificates', () => {
  it('shows the server’s enforcement state and lets an admin apply it again', async () => {
    wrap(<ServerSshPanel serverId="s1" />)
    expect(await screen.findByText('Not enforceable')).toBeInTheDocument()
    expect(screen.getByText('The agent on node-01 is too old')).toBeInTheDocument()
    await waitFor(() => expect(screen.getByRole('note')).toHaveTextContent('Provisioning on.'))
    await userEvent.click(screen.getByRole('button', { name: 'Apply again' }))
    await waitFor(() => expect(calls.some((c) => c.method === 'POST' && c.path.endsWith('/servers/s1/ssh/enforcement'))).toBe(true))
  })

  it('the holder gets a certificate with a two-factor code and copies the SSH config', async () => {
    wrap(<GrantDrawer id="g1" onClose={() => {}} onAct={() => {}} />)
    expect(await screen.findByText('Account on server')).toBeInTheDocument()
    expect(screen.getByText('ws-0a1b2c3d')).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: 'Get certificate' }))
    const dlg = await screen.findByRole('dialog', { name: 'SSH certificate' })
    await userEvent.type(within(dlg).getByRole('textbox', { name: 'Two-factor code' }), '123 456')
    await userEvent.click(within(dlg).getByRole('button', { name: 'Get certificate' }))
    await waitFor(() => expect(calls.find((c) => c.method === 'POST' && c.path.endsWith('/ssh/access/g1/certificate'))?.body).toEqual({ otp: '123456' }))
    expect(await within(dlg).findByText(/AAAAcert/)).toBeInTheDocument()
    expect(within(dlg).getByText(/~\/\.ssh\/ws-0a1b2c3d-cert\.pub/)).toBeInTheDocument()
  })

  it('the copied configuration names the account once enforced', () => {
    const text = accessConfig(grant())
    expect(text).toContain('Account:  ws-0a1b2c3d (Account on server)')
    expect(text).not.toContain('Not yet enforced')
  })
})
