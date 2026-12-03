import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, within, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter } from 'react-router'
import type { ReactNode } from 'react'
import { ToastProvider } from '../components/Toasts'
import { ServerSshPanel } from '../components/ssh/ServerSshPanel'
import { accessConfig, durationLabel, remaining, type SshGrant } from '../components/ssh/sshShared'
import SshAccess from '../pages/admin/SshAccess'

function json(status: number, body: unknown) { return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } }) }

const person = (id: string, email: string) => ({ id, name: email.split('@')[0], email })
const grant = (over: Partial<SshGrant> = {}): SshGrant => ({
  id: 'g1', server: { id: 's1', name: 'node-01', environment: 'production', status: 'online' }, user: person('u2', 'staff@x.test'), requested_by: person('u2', 'staff@x.test'),
  access_level: 'standard', access_level_label: 'Standard Linux user', connection_methods: ['web'], purpose: 'Rotate the nginx logs', ticket_ref: 'TCK-7',
  duration_minutes: 60, status: 'active', expiring_soon: false, starts_at: null, activated_at: '2026-12-02T10:00:00Z', expires_at: '2026-12-02T11:00:00Z',
  expires_in_seconds: 2698, extensions: 0, decided_by: person('u1', 'admin@x.test'), decided_at: null, decision_notes: null, revoked_by: null, revoked_at: null,
  revoke_reason: null, key: null, policy: { id: 'p1', name: 'Default policy' }, requires_approval: true, created_at: '2026-12-02T09:59:00Z',
  can: { approve: false, reject: false, extend: true, revoke: true }, ...over,
})

const OPTIONS = {
  levels: [
    { id: 'monitoring', label: 'Restricted monitoring access', description: 'Read only', privileged: false },
    { id: 'standard', label: 'Standard Linux user', description: 'No sudo', privileged: false },
    { id: 'admin', label: 'Administrator / sudo', description: 'sudo', privileged: true },
    { id: 'custom', label: 'Custom permission policy', description: 'listed sudo', privileged: true },
  ],
  durations: [15, 30, 60, 120, 240, 480, 1440],
  methods: [{ id: 'web', label: 'Web terminal', allowed: true }, { id: 'ssh', label: 'External SSH', allowed: true }, { id: 'sftp', label: 'SFTP file transfer', allowed: true }],
  people: [], keys: [], me: person('u2', 'staff@x.test'),
  can: { request: true, assign: false, approve: false, extend: false, revoke: false, policies: false, emergency: false, view_all: false },
}
const POLICY = { id: 'p1', name: 'Default policy', access_levels: ['monitoring', 'standard', 'admin', 'custom'], connection_methods: ['web', 'ssh', 'sftp'], max_duration_minutes: 1440, max_extensions: 2, approval: 'production_or_privileged', require_mfa: true, allow_sudo: true, allowed_cidrs: [], max_concurrent_sessions: 2 }

const SCOPE = { role: 'server_manager', kind: 'server_manager', manager: true, max_profile: 'standard', may_revoke: true, policies: false, emergency: false }
const COVERAGE = {
  access_events: { state: 'on', text: 'Requests, approvals and revocations.' },
  server_log: { state: 'off', text: 'Needs SSH enforcement on this server.' },
  terminal_recording: { state: 'unsupported', text: 'Not available yet.' },
}

describe('SSH access', () => {
  const calls: { url: string; method: string; body?: string }[] = []
  let options: typeof OPTIONS
  beforeEach(() => {
    calls.length = 0
    options = JSON.parse(JSON.stringify(OPTIONS))
    vi.stubGlobal('fetch', vi.fn(async (url: string, init?: RequestInit) => {
      const method = init?.method ?? 'GET'
      calls.push({ url, method, body: init?.body as string })
      const path = new URL(url, 'http://x').pathname
      if (method === 'POST') return json(path.endsWith('/ssh/access') ? 201 : 200, { data: grant({ status: 'pending' }) })
      if (path.endsWith('/ssh/options')) return json(200, { data: options })
      if (path.endsWith('/servers/s1/ssh/access')) {
        return json(200, { data: [grant({ display_status: 'approved' }), grant({ id: 'g2', status: 'pending', display_status: 'requested', expires_in_seconds: null, activated_at: null, expires_at: null, user: person('u3', 'other@x.test'), can: { approve: true, reject: true, extend: false, revoke: true } })],
          meta: { page: 1, per_page: 200, total: 2 }, stats: { active: 1, live_sessions: null, pending: 1, expired: 4, scheduled: 0, provisioned: 0, provisioning: 0, failed: 0 }, policy: POLICY, scope: SCOPE, coverage: COVERAGE, limits: { max_profile: 'standard', may_revoke: true, allow_emergency: true }, server: { id: 's1', name: 'node-01', environment: 'production', status: 'online' } })
      }
      if (path.endsWith('/servers/s1')) return json(200, { data: { id: 's1', name: 'node-01', environment: 'production', status: 'online' } })
      if (path.endsWith('/ssh/overview')) return json(200, { data: { stats: { active: 3, live_sessions: 0, pending: 2, expired: 9, scheduled: 1 }, pending: [], servers: [], enforcement: { enabled: false } } })
      return json(200, { data: [], meta: { page: 1, per_page: 100, total: 0 } })
    }))
  })
  const wrap = (ui: ReactNode) => render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><ToastProvider><MemoryRouter>{ui}</MemoryRouter></ToastProvider></QueryClientProvider>)
  const posted = (suffix: string) => calls.find((c) => c.method === 'POST' && new URL(c.url, 'http://x').pathname.endsWith(suffix))

  it('formats durations and countdowns', () => {
    expect(durationLabel(15)).toBe('15 min')
    expect(durationLabel(1440)).toBe('24 h')
    expect(remaining(2698)).toBe('44:58')
    expect(remaining(3 * 3600 + 720)).toBe('3 h 12 min')
    expect(remaining(null)).toBe('—')
  })

  it('copies a configuration that names the access and carries no secret', () => {
    const text = accessConfig(grant({ key: { id: 'k', name: 'laptop', fingerprint: 'SHA256:abc' } }))
    expect(text).toContain('Purpose:  Rotate the nginx logs')
    expect(text).toContain('Ticket:   TCK-7')
    expect(text).toContain('Not yet enforced')
    expect(text).not.toMatch(/PRIVATE KEY|token|password/i)
  })

  it('server tab: counts, Access / Requests / Activity tabs, truthful statuses, approve within the limit', async () => {
    wrap(<ServerSshPanel serverId="s1" />)
    expect(screen.getByRole('heading', { name: 'SSH access' })).toBeInTheDocument()
    expect(screen.getByRole('note')).toHaveTextContent('nothing is provisioned on any server')
    expect(await screen.findByText('staff@x.test')).toBeInTheDocument()
    for (const l of ['Active users', 'Pending requests', 'Active sessions', 'Approved, not provisioned']) expect(screen.getByText(l)).toBeInTheDocument()
    expect(screen.getByText('Not tracked')).toBeInTheDocument()
    expect(screen.getByText('Approved')).toBeInTheDocument() // enforcement off: never shown as Active
    expect(screen.queryByText('Active')).toBeNull()
    expect(screen.queryByText('other@x.test')).toBeNull() // the pending one is under Requests
    for (const t of ['Access', 'Requests', 'Activity']) expect(screen.getByRole('tab', { name: new RegExp(`^${t}`) })).toBeInTheDocument()
    expect(screen.queryByRole('tab', { name: 'Policy' })).toBeNull() // not a Super Admin here
    expect(screen.queryByRole('button', { name: 'Connect' })).toBeNull()

    await userEvent.click(screen.getByRole('tab', { name: /Requests/ }))
    expect(await screen.findByText('other@x.test')).toBeInTheDocument()
    expect(screen.getByText(/As Server Manager you may decide requests up to/)).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: 'Approve' }))
    const dlg = screen.getByRole('dialog')
    expect(within(dlg).getByText(/You may approve up to/)).toBeInTheDocument()
    await userEvent.type(within(dlg).getByRole('textbox', { name: 'Notes' }), 'go ahead')
    await userEvent.click(within(dlg).getByRole('button', { name: 'Approve' }))
    await waitFor(() => expect(posted('/ssh/access/g2/approve')).toBeTruthy())
    expect(JSON.parse(posted('/ssh/access/g2/approve')!.body!)).toEqual({ notes: 'go ahead', access_level: 'standard' })

    await userEvent.click(screen.getByRole('tab', { name: 'Activity' }))
    expect(await screen.findByText('What is recorded')).toBeInTheDocument()
    expect(screen.getByText('Terminal session recording')).toBeInTheDocument()
    expect(screen.getAllByText('Not available').length).toBeGreaterThan(0)
  })

  it('revoke needs a reason', async () => {
    wrap(<ServerSshPanel serverId="s1" />)
    await screen.findByText('staff@x.test')
    await userEvent.click(screen.getAllByRole('button', { name: /more|actions/i })[0])
    await userEvent.click(await screen.findByRole('menuitem', { name: 'Revoke' }))
    const dlg = screen.getByRole('dialog')
    const go = within(dlg).getByRole('button', { name: 'Revoke' })
    expect(go).toBeDisabled()
    await userEvent.type(within(dlg).getByRole('textbox', { name: 'Reason' }), 'task finished')
    await userEvent.click(go)
    await waitFor(() => expect(posted('/ssh/access/g1/revoke')).toBeTruthy())
    expect(JSON.parse(posted('/ssh/access/g1/revoke')!.body!)).toEqual({ reason: 'task finished' })
  })

  it('create wizard requires a purpose and sends the request', async () => {
    wrap(<ServerSshPanel serverId="s1" />)
    await userEvent.click(await screen.findByRole('button', { name: /Request access/ }))
    const dlg = await screen.findByRole('dialog')
    expect((await within(dlg).findAllByText('node-01')).length).toBeGreaterThan(0)
    await waitFor(() => expect(within(dlg).getByText(/Policy: Default policy/)).toBeInTheDocument())
    await userEvent.click(within(dlg).getByRole('button', { name: 'Continue' }))
    await userEvent.click(within(dlg).getByRole('button', { name: /Administrator \/ sudo/ }))
    await userEvent.click(within(dlg).getByRole('button', { name: 'Continue' }))
    await userEvent.click(within(dlg).getByRole('radio', { name: '2 h' }))
    await userEvent.click(within(dlg).getByRole('button', { name: 'Continue' }))
    await userEvent.click(within(dlg).getByRole('button', { name: 'Send for approval' }))
    expect(within(dlg).getByRole('alert')).toHaveTextContent('Describe the task')
    expect(posted('/servers/s1/ssh/access')).toBeUndefined()
    await userEvent.type(within(dlg).getByRole('textbox', { name: 'Purpose' }), 'Upgrade the kernel, ticket in TCK-9')
    await userEvent.type(within(dlg).getByRole('textbox', { name: 'Ticket reference' }), 'TCK-9')
    await userEvent.click(within(dlg).getByRole('button', { name: 'Send for approval' }))
    await waitFor(() => expect(posted('/servers/s1/ssh/access')).toBeTruthy())
    expect(JSON.parse(posted('/servers/s1/ssh/access')!.body!)).toEqual({
      access_level: 'admin', connection_methods: ['web'], duration_minutes: 120, purpose: 'Upgrade the kernel, ticket in TCK-9', ticket_ref: 'TCK-9',
    })
  })

  it('external SSH needs a registered key before the wizard moves on', async () => {
    wrap(<ServerSshPanel serverId="s1" />)
    await userEvent.click(await screen.findByRole('button', { name: /Request access/ }))
    const dlg = await screen.findByRole('dialog')
    await waitFor(() => expect(within(dlg).getByText(/Policy: Default policy/)).toBeInTheDocument())
    await userEvent.click(within(dlg).getByRole('button', { name: 'Continue' }))
    await userEvent.click(within(dlg).getByRole('checkbox', { name: 'External SSH' }))
    expect(within(dlg).getByText(/You have no registered SSH key/)).toBeInTheDocument()
    await userEvent.click(within(dlg).getByRole('button', { name: 'Continue' }))
    expect(within(dlg).getByRole('alert')).toHaveTextContent('need a registered public key')
  })

  it('central page: overview, every section, and emergency revoke only for super admins', async () => {
    wrap(<SshAccess />)
    expect(await screen.findByText('3')).toBeInTheDocument()
    for (const t of ['Overview', 'Servers', 'All SSH Access', 'Active Sessions', 'Access Requests', 'SSH Public Keys', 'Access Policies', 'User Permissions', 'Session Recordings', 'Activity Logs', 'Settings']) {
      expect(screen.getByRole('tab', { name: t })).toBeInTheDocument()
    }
    await userEvent.click(screen.getByRole('tab', { name: 'Settings' }))
    expect(screen.getByRole('button', { name: 'Revoke all SSH access' })).toBeDisabled()
    await userEvent.click(screen.getByRole('tab', { name: 'User Permissions' }))
    expect(screen.getByText('Emergency revoke of every access')).toBeInTheDocument()
  })
})
