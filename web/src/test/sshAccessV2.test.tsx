import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, within, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter } from 'react-router'
import type { ReactNode } from 'react'
import { ToastProvider } from '../components/Toasts'
import { ServerSshPanel } from '../components/ssh/ServerSshPanel'
import { ConnectDialog, SshStatusBadge, type SshGrant } from '../components/ssh/sshShared'

function json(status: number, body: unknown) { return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } }) }
const person = (id: string, email: string) => ({ id, name: email.split('@')[0], email })
const EXT_OFF = { available: false, reason: 'Not provisioned on the server.' }
const TERM = { available: false, reason: 'The in-app host terminal is not available yet.' }
const grant = (over: Partial<SshGrant> = {}): SshGrant => ({
  id: 'g1', server: { id: 's1', name: 'node-01', environment: 'development', status: 'online' }, user: person('u2', 'staff@x.test'), requested_by: person('u2', 'staff@x.test'),
  access_level: 'standard', access_level_label: 'Standard Linux user', connection_methods: ['ssh', 'sftp'], purpose: 'Rotate the nginx logs', ticket_ref: null,
  duration_minutes: 60, status: 'active', expiring_soon: false, starts_at: null, activated_at: '2026-12-02T10:00:00Z', expires_at: '2026-12-02T11:00:00Z',
  expires_in_seconds: 2698, extensions: 0, decided_by: person('u1', 'admin@x.test'), decided_at: null, decision_notes: null, revoked_by: null, revoked_at: null,
  revoke_reason: null, key: { id: 'k1', name: 'work laptop', fingerprint: 'SHA256:abc' }, policy: { id: 'p1', name: 'Default policy' }, requires_approval: true, created_at: '2026-12-02T09:59:00Z',
  can: { approve: false, reject: false, extend: false, revoke: true, certificate: true }, enforcement: 'enforced', unix_account: 'ws-0a1b2c3d', certificate: null,
  display_status: 'active', provisioned: true, profile: 'standard', profile_label: 'Standard shell', emergency: false,
  connect: { terminal: TERM, external: { available: true, reason: null, host: '203.0.113.5', account: 'ws-0a1b2c3d', methods: ['ssh', 'sftp'], key_file: 'work_laptop', key_fingerprint: 'SHA256:abc', certificate_file: 'ws-0a1b2c3d-cert.pub', expires_at: '2026-12-02T11:00:00Z' } },
  ...over,
})
const OPTIONS = { levels: [], durations: [15, 30, 60], methods: [], people: [], keys: [{ id: 'k9', name: 'mac', fingerprint: 'SHA256:mac' }], me: person('u1', 'admin@x.test'),
  can: { request: true, assign: true, approve: true, extend: true, revoke: true, policies: true, emergency: true, view_all: true }, enforcement: { enabled: true, ca_configured: true } }
const POLICY = { id: 'p1', name: 'Default policy', scope: 'organization', access_levels: ['monitoring', 'standard', 'admin'], connection_methods: ['web', 'ssh', 'sftp'], max_duration_minutes: 1440,
  approval: 'production_or_privileged', allow_sudo: true, allowed_cidrs: [], manager_max_profile: 'standard', manager_may_revoke: true, allow_emergency: true }
const SUPER_SCOPE = { role: 'super_admin', kind: 'super_admin', manager: false, max_profile: 'sudo', may_revoke: true, policies: true, emergency: true }

let rows: SshGrant[] = []
let scope: Record<string, unknown> = SUPER_SCOPE
const calls: { path: string; method: string; body?: unknown }[] = []
beforeEach(() => {
  calls.length = 0
  rows = [grant(), grant({ id: 'g2', display_status: 'provisioning', provisioned: false, user: person('u3', 'prov@x.test'), connect: { terminal: TERM, external: EXT_OFF } }),
    grant({ id: 'g3', display_status: 'approved', provisioned: false, user: person('u4', 'record@x.test'), enforcement: 'not_enforced', connect: { terminal: TERM, external: EXT_OFF } })]
  scope = SUPER_SCOPE
  vi.stubGlobal('fetch', vi.fn(async (url: string, init?: RequestInit) => {
    const method = init?.method ?? 'GET'
    const path = new URL(url, 'http://x').pathname
    calls.push({ path, method, body: init?.body ? JSON.parse(String(init.body)) : undefined })
    if (method !== 'GET') return json(201, { data: {} })
    if (path.endsWith('/ssh/options')) return json(200, { data: OPTIONS })
    if (path.endsWith('/servers/s1/ssh/access')) return json(200, { data: rows, meta: { page: 1, per_page: 200, total: rows.length },
      stats: { active: 3, live_sessions: null, pending: 0, expired: 0, scheduled: 0, provisioned: 1, provisioning: 1, failed: 0 }, policy: POLICY, scope,
      limits: { max_profile: 'standard', may_revoke: true, allow_emergency: true }, coverage: { terminal_recording: { state: 'unsupported', text: 'Not available yet.' } },
      enforcement: { enabled: true, ca_configured: true, ca_fingerprint: 'SHA256:ca', state: 'ready', at: null, message: null } })
    if (path.endsWith('/servers/s1/ssh/managers')) return json(200, { data: [{ id: 'm1', user: person('u7', 'mgr@x.test'), role: 'server_manager', assigned_by: 'admin@x.test', created_at: '2026-12-01T10:00:00Z' }] })
    if (path.endsWith('/users')) return json(200, { data: [{ id: 'u8', name: 'New Mgr', email: 'new@x.test', role: 'server_manager', status: 'active' }, { id: 'u7', name: 'mgr', email: 'mgr@x.test', role: 'server_manager', status: 'active' }], meta: { page: 1, per_page: 200, total: 2 } })
    return json(200, { data: [], meta: { page: 1, per_page: 100, total: 0 } })
  }))
})
const wrap = (ui: ReactNode) => render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><ToastProvider><MemoryRouter>{ui}</MemoryRouter></ToastProvider></QueryClientProvider>)
const sent = (suffix: string, method = 'POST') => calls.find((c) => c.method === method && c.path.endsWith(suffix))

describe('SSH access, spec v2', () => {
  it('status badges say what the server confirmed', () => {
    const { rerender } = render(<SshStatusBadge grant={{ status: 'active', expiring_soon: false, display_status: 'approved' }} />)
    expect(screen.getByText('Approved')).toBeInTheDocument()
    rerender(<SshStatusBadge grant={{ status: 'active', expiring_soon: false, display_status: 'provisioning' }} />)
    expect(screen.getByText('Provisioning')).toBeInTheDocument()
    rerender(<SshStatusBadge grant={{ status: 'active', expiring_soon: false, display_status: 'failed' }} />)
    expect(screen.getByText('Failed')).toBeInTheDocument()
  })

  it('Connect is offered only for a provisioned access', async () => {
    wrap(<ServerSshPanel serverId="s1" />)
    expect(await screen.findByText('staff@x.test')).toBeInTheDocument()
    expect(screen.getByText('prov@x.test')).toBeInTheDocument()
    expect(screen.getAllByRole('button', { name: 'Connect' })).toHaveLength(1)
    for (const l of ['Active users', 'Pending requests', 'Active sessions']) expect(screen.getByText(l)).toBeInTheDocument()
    expect(screen.getByText('Not tracked')).toBeInTheDocument()
  })

  it('connection instructions use the person’s own key and a certificate, never a private key, and the terminal is unavailable', () => {
    wrap(<ConnectDialog grant={grant()} onClose={() => {}} />)
    const dlg = screen.getByRole('dialog')
    expect(within(dlg).getByRole('button', { name: /Open terminal/ })).toBeDisabled()
    expect(within(dlg).getByText('The in-app host terminal is not available yet.')).toBeInTheDocument()
    expect(within(dlg).getByText('ssh -i ~/.ssh/work_laptop -o CertificateFile=~/.ssh/ws-0a1b2c3d-cert.pub -o IdentitiesOnly=yes ws-0a1b2c3d@203.0.113.5')).toBeInTheDocument()
    expect(within(dlg).getByText(/\$env:USERPROFILE\\\.ssh\\work_laptop/)).toBeInTheDocument()
    expect(within(dlg).getByText(/^sftp -i/)).toBeInTheDocument()
    expect(dlg.textContent).not.toMatch(/BEGIN|PRIVATE KEY-----|root@|password/i)
  })

  it('a Super Admin gets the Policy tab with Server Manager limits and assignments', async () => {
    wrap(<ServerSshPanel serverId="s1" />)
    await screen.findByText('staff@x.test')
    await userEvent.click(screen.getByRole('tab', { name: 'Policy' }))
    expect(await screen.findByText('mgr@x.test')).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: 'Save' }))
    await waitFor(() => expect(sent('/ssh/policies')).toBeTruthy())
    expect(sent('/ssh/policies')!.body).toMatchObject({ scope: 'server', scope_value: 's1', manager_max_profile: 'standard', manager_may_revoke: true, allow_emergency: true })
  })

  it('a Server Manager sees no Policy tab and no emergency root', async () => {
    scope = { role: 'server_manager', kind: 'server_manager', manager: true, max_profile: 'standard', may_revoke: true, policies: false, emergency: false }
    wrap(<ServerSshPanel serverId="s1" />)
    await screen.findByText('staff@x.test')
    expect(screen.queryByRole('tab', { name: 'Policy' })).toBeNull()
    expect(screen.queryByRole('button', { name: /Emergency root/ })).toBeNull()
    expect(screen.getByText(/Server Manager for this server/)).toBeInTheDocument()
  })

  it('emergency root needs a reason, the person’s key and a two-factor code', async () => {
    wrap(<ServerSshPanel serverId="s1" />)
    await screen.findByText('staff@x.test')
    await userEvent.click(screen.getByRole('button', { name: /Emergency root/ }))
    const dlg = await screen.findByRole('dialog', { name: 'Emergency root' })
    const go = within(dlg).getByRole('button', { name: 'Start emergency root' })
    expect(go).toBeDisabled()
    await userEvent.type(within(dlg).getByRole('textbox', { name: 'Reason' }), 'Disk full, node down (INC-9)')
    await userEvent.click(within(dlg).getByRole('button', { name: /Your SSH key/ }))
    await userEvent.click(await screen.findByRole('option', { name: /mac/ }))
    await userEvent.type(within(dlg).getByRole('textbox', { name: 'Two-factor code' }), '123 456')
    await userEvent.click(go)
    await waitFor(() => expect(sent('/servers/s1/ssh/emergency')).toBeTruthy())
    expect(sent('/servers/s1/ssh/emergency')!.body).toEqual({ duration_minutes: 30, purpose: 'Disk full, node down (INC-9)', user_ssh_key_id: 'k9', otp: '123456' })
  })
})
