import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter, Route, Routes } from 'react-router'
import { ToastProvider } from '../components/Toasts'
import { RoleManager, RolePage } from '../pages/admin/iam/RoleManager'
import { UsersTeams } from '../pages/admin/iam/UsersTeams'
import type { Catalog } from '../pages/admin/iam/shared'

vi.mock('../lib/auth', () => ({ useAuth: () => ({ me: { user: { id: 'me' }, role: 'super_admin', permissions: ['servers.view', 'deploy', 'users.manage'] }, refresh: vi.fn() }) }))

function json(status: number, body: unknown) { return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } }) }

const CATALOG: Catalog = {
  actions: [{ key: 'view', label: 'View' }, { key: 'execute', label: 'Execute' }],
  total: 2,
  modules: [
    { key: 'servers', label: 'Servers', permissions: [{ name: 'servers.view', label: 'View servers', group: 'Servers', action: 'view', cell: 'View', standard: true }] },
    { key: 'deployments', label: 'Deployments', permissions: [{ name: 'deploy', label: 'Deploy apps', group: 'Applications', action: 'execute', cell: 'Deploy', standard: true }] },
  ],
}
const ROLES = [
  { name: 'developer', label: 'Developer', scope: 'both', kind: 'template', custom: false, archived: false, service: false, members: 1, permission_count: 2 },
  { name: 'viewer', label: 'Viewer', scope: 'both', kind: 'template', custom: false, archived: false, service: false, members: 1, permission_count: 1 },
  { name: 'custom_release', label: 'Release', scope: 'both', kind: 'custom', custom: true, archived: false, service: false, members: 0, permission_count: 1 },
]
const perm = (name: string, granted: boolean) => ({ name, label: name, group: 'x', granted, constraint: granted ? 'all' : null, requires_approval: false })
const USERS = [
  { id: 'u1', name: 'Dana Dev', email: 'dana@example.test', role: 'developer', status: 'active', invited: false },
  { id: 'u2', name: 'Ivy Invited', email: 'ivy@example.test', role: 'viewer', status: 'active', invited: true, invite_status: 'expired', invite_expires_at: '2026-11-01T00:00:00Z' },
]

const calls: { url: string; method: string; body?: R }[] = []
type R = Record<string, unknown>
beforeEach(() => {
  calls.length = 0
  vi.stubGlobal('fetch', vi.fn(async (url: string, init?: RequestInit) => {
    const method = init?.method ?? 'GET'
    const body = init?.body ? JSON.parse(String(init.body)) as R : undefined
    calls.push({ url, method, body })
    if (url.includes('/users/invite')) return body?.email === 'dana@example.test'
      ? json(409, { error: { code: 'conflict', message: 'dana@example.test is already a member of this organisation.' } })
      : json(201, { data: { id: 'u9', email: body?.email, invite_status: 'pending', invite_url: 'https://panel.test/invite/abc' } })
    if (url.includes('/users/bulk')) return json(200, { data: { action: body?.action, ok: 1, failed: 1, results: [{ id: 'u1', ok: true }, { id: 'u2', ok: false, code: 'forbidden', message: 'This member’s role has more access than yours.' }] } })
    if (url.includes('/users/stats')) return json(200, { data: { total: 2, active: 1, invited: 0, expired_invitations: 1, suspended: 0, service_accounts: 0 } })
    if (url.includes('/users')) return json(200, { data: USERS, meta: { total: 2, page: 1, per_page: 100 } })
    if (url.includes('/permissions')) return json(200, { data: CATALOG })
    if (url.includes('/roles/custom_release/revisions')) return json(200, { data: [
      { revision: 2, action: 'update', label: 'Release', actor: 'ops@example.test', created_at: '2026-12-01T10:00:00Z', permission_count: 2, added: ['deploy'], removed: [], changed: [] },
      { revision: 1, action: 'create', label: 'Release', actor: 'ops@example.test', created_at: '2026-11-30T10:00:00Z', permission_count: 1, added: ['servers.view'], removed: [], changed: [] },
    ] })
    if (url.includes('/roles/custom_release')) return json(200, { data: { ...ROLES[2], description: null, permissions: [perm('servers.view', true), perm('deploy', false)] } })
    if (url.includes('/roles/developer')) return json(200, { data: { ...ROLES[0], description: null, permissions: [perm('servers.view', true), perm('deploy', true)] } })
    if (url.includes('/roles/import')) return json(201, { data: { name: 'custom_imported' } })
    if (url.includes('/roles')) return json(200, { data: ROLES })
    return json(200, { data: [] })
  }))
})

function mount(path: string) {
  return render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><ToastProvider><MemoryRouter initialEntries={[path]}>
    <Routes>
      <Route path="/admin/users" element={<UsersTeams />} />
      <Route path="/admin/roles" element={<RoleManager />} />
      <Route path="/admin/roles/:name" element={<RolePage />} />
    </Routes>
  </MemoryRouter></ToastProvider></QueryClientProvider>)
}

describe('IAM phase 2: invitations', () => {
  it('the invite wizard goes Identity → Access → Review and shows the link once sent', async () => {
    mount('/admin/users')
    await screen.findByText('Dana Dev')
    await userEvent.click(screen.getByRole('button', { name: 'Invite user' }))
    const next = () => screen.getByRole('button', { name: 'Continue' })
    expect(next()).toBeDisabled()
    await userEvent.type(screen.getByPlaceholderText('name@company.com'), 'new@example.test')
    await userEvent.click(next())
    await userEvent.click(screen.getByRole('button', { name: /^Viewer/ }))
    await userEvent.click(next())
    expect(screen.getByText(/7 days, then it expires/)).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: 'Send invitation' }))
    expect(await screen.findByText('Invitation sent to new@example.test.')).toBeInTheDocument()
    expect(screen.getByRole('textbox', { name: 'Invitation link' })).toHaveValue('https://panel.test/invite/abc')
    expect(calls.find((c) => c.url.includes('/users/invite'))!.body).toMatchObject({ email: 'new@example.test', role: 'viewer' })
  })

  it('a duplicate invitation shows the API’s reason on the review step', async () => {
    mount('/admin/users')
    await screen.findByText('Dana Dev')
    await userEvent.click(screen.getByRole('button', { name: 'Invite user' }))
    await userEvent.type(screen.getByPlaceholderText('name@company.com'), 'dana@example.test')
    await userEvent.click(screen.getByRole('button', { name: 'Continue' }))
    await userEvent.click(screen.getByRole('button', { name: 'Continue' }))
    await userEvent.click(screen.getByRole('button', { name: 'Send invitation' }))
    expect(await screen.findByRole('alert')).toHaveTextContent('already a member')
  })

  it('shows expired invitations with their own tab and status', async () => {
    mount('/admin/users')
    await screen.findByText('Ivy Invited')
    expect(screen.getByRole('tab', { name: 'Expired (1)' })).toBeInTheDocument()
    await userEvent.click(screen.getByRole('tab', { name: 'Expired (1)' }))
    await waitFor(() => expect(calls.some((c) => c.url.includes('status=expired'))).toBe(true))
  })
})

describe('IAM phase 2: bulk actions', () => {
  it('suspends the selected people after a confirm and lists the per-row results', async () => {
    mount('/admin/users')
    await screen.findByText('Dana Dev')
    await userEvent.click(screen.getByRole('checkbox', { name: 'Select Dana Dev' }))
    await userEvent.click(screen.getByRole('checkbox', { name: 'Select Ivy Invited' }))
    await userEvent.click(screen.getByRole('button', { name: /^Suspend$/ }))
    await userEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Suspend' }))
    await waitFor(() => expect(calls.some((c) => c.url.includes('/users/bulk'))).toBe(true))
    expect(calls.find((c) => c.url.includes('/users/bulk'))!.body).toEqual({ action: 'suspend', ids: ['u1', 'u2'] })
    const list = await screen.findByRole('list', { name: 'Results per person' })
    expect(within(list).getByText('This member’s role has more access than yours.')).toBeInTheDocument()
    expect(screen.getByText('1 done, 1 not done.')).toBeInTheDocument()
  })
})

describe('IAM phase 2: roles', () => {
  it('a custom role shows its revision history and compares with another role', async () => {
    mount('/admin/roles/custom_release')
    const revs = await screen.findByRole('list', { name: 'Revisions' })
    expect(within(revs).getByText('+ Deployments: Deploy')).toBeInTheDocument()
    expect(within(revs).getByText('Created')).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: 'Compare' }))
    await userEvent.click(screen.getByRole('button', { name: /Compare with/ }))
    await userEvent.click(await screen.findByRole('option', { name: 'Developer' }))
    const table = await screen.findByRole('table', { name: 'Differences' })
    expect(within(table).getByText('Deployments: Deploy')).toBeInTheDocument()
    expect(within(table).queryByText('Servers: View')).toBeNull()
  })

  it('imports an exported role file as a new custom role', async () => {
    mount('/admin/roles')
    await screen.findByText('Developer')
    await userEvent.click(screen.getByRole('button', { name: 'Import' }))
    const file = new File([JSON.stringify({ format: 'worksuite-cloudpanel-role', version: 1, role: { label: 'Ops', scope: 'both', permissions: [{ name: 'deploy', constraint: 'all', requires_approval: false }] } })], 'role.json', { type: 'application/json' })
    await userEvent.upload(screen.getByLabelText('Role file'), file)
    expect(await screen.findByDisplayValue('Ops')).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: 'Import as new role' }))
    await waitFor(() => expect(calls.some((c) => c.url.includes('/roles/import'))).toBe(true))
    expect(calls.find((c) => c.url.includes('/roles/import'))!.body).toMatchObject({ format: 'worksuite-cloudpanel-role', role: { label: 'Ops' } })
  })

  it('refuses a file that is not a role export', async () => {
    mount('/admin/roles')
    await screen.findByText('Developer')
    await userEvent.click(screen.getByRole('button', { name: 'Import' }))
    await userEvent.upload(screen.getByLabelText('Role file'), new File(['{"hello":1}'], 'x.json', { type: 'application/json' }))
    expect(await screen.findByRole('alert')).toHaveTextContent('not a role exported')
    expect(screen.getByRole('button', { name: 'Import as new role' })).toBeDisabled()
  })
})
