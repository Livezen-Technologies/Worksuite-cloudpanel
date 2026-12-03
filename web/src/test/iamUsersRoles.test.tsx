import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter, Route, Routes } from 'react-router'
import { ToastProvider } from '../components/Toasts'
import { PermissionMatrix } from '../pages/admin/iam/PermissionMatrix'
import { RoleManager, RolePage } from '../pages/admin/iam/RoleManager'
import { UsersTeams } from '../pages/admin/iam/UsersTeams'
import { UserDetails } from '../pages/admin/iam/UserDetails'
import type { Catalog } from '../pages/admin/iam/shared'

vi.mock('../lib/auth', () => ({ useAuth: () => ({ me: { user: { id: 'me' }, role: 'custom_people', permissions: ['servers.view', 'deploy'] }, refresh: vi.fn() }) }))

function json(status: number, body: unknown) { return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } }) }

const CATALOG: Catalog = {
  actions: [{ key: 'view', label: 'View' }, { key: 'execute', label: 'Execute' }, { key: 'manage', label: 'Manage' }],
  total: 4,
  modules: [
    { key: 'servers', label: 'Servers', permissions: [
      { name: 'servers.view', label: 'View servers', group: 'Servers', action: 'view', cell: 'View', standard: true },
      { name: 'servers.manage', label: 'Manage servers', group: 'Servers', action: 'manage', cell: 'Manage', standard: true },
    ] },
    { key: 'deployments', label: 'Deployments', permissions: [{ name: 'deploy', label: 'Deploy apps', group: 'Applications', action: 'execute', cell: 'Deploy', standard: true }] },
    { key: 'ssh', label: 'SSH access', permissions: [{ name: 'ssh.connect.web', label: 'Web terminal', group: 'SSH', action: 'connect_web', cell: 'Web terminal', standard: false }] },
  ],
}
const ROLES = [
  { name: 'super_admin', label: 'Super Admin', scope: 'platform', kind: 'system', custom: false, archived: false, service: false, members: 2, permission_count: 4 },
  { name: 'devops', label: 'DevOps Engineer', scope: 'platform', kind: 'template', custom: false, archived: false, service: false, members: 1, permission_count: 3 },
  { name: 'custom_release', label: 'Release', scope: 'both', kind: 'custom', custom: true, archived: false, service: false, members: 0, permission_count: 1 },
  { name: 'custom_old', label: 'Old role', scope: 'both', kind: 'custom', custom: true, archived: true, service: false, members: 0, permission_count: 0 },
]
const perm = (name: string, granted: boolean) => ({ name, label: name, group: 'x', granted, constraint: granted ? 'all' : null, requires_approval: false })

const calls: { url: string; method: string; body?: unknown }[] = []
beforeEach(() => {
  calls.length = 0
  vi.stubGlobal('fetch', vi.fn(async (url: string, init?: RequestInit) => {
    const method = init?.method ?? 'GET'
    calls.push({ url, method, body: init?.body ? JSON.parse(String(init.body)) : undefined })
    if (url.includes('/permissions')) return json(200, { data: CATALOG })
    if (url.includes('/roles/custom_release')) return json(200, { data: { ...ROLES[2], description: null, permissions: [perm('servers.view', true), perm('servers.manage', false), perm('deploy', false), perm('ssh.connect.web', false)] } })
    if (url.includes('/roles/super_admin')) return json(200, { data: { ...ROLES[0], description: null, permissions: CATALOG.modules.flatMap((m) => m.permissions).map((p) => perm(p.name, true)) } })
    if (url.includes('/roles')) return json(200, { data: ROLES })
    if (url.includes('/users/stats')) return json(200, { data: { total: 3, active: 1, invited: 1, suspended: 1, service_accounts: 0 } })
    if (url.includes('/users/u1')) return json(200, { data: { id: 'u1', name: 'Dana Dev', email: 'dana@example.test', role: 'devops', role_label: 'DevOps Engineer', role_kind: 'template', status: 'active', invited: false,
      permissions: [{ name: 'deploy', label: 'Deploy apps', module_label: 'Deployments', constraint: 'all', requires_approval: false }], projects: [], applications: [],
      security: { mfa_enabled: false, passkeys: 0, sessions: [], ssh_access: {} }, activity: [], can_manage: true } })
    if (url.includes('/users')) return json(200, { data: [
      { id: 'u1', name: 'Dana Dev', email: 'dana@example.test', role: 'devops', status: 'active', invited: false },
      { id: 'u2', name: 'Ivy Invited', email: 'ivy@example.test', role: 'devops', status: 'active', invited: true },
    ], meta: { total: 2, page: 1, per_page: 100 } })
    return json(200, { data: [] })
  }))
})

function mount(path: string) {
  return render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><ToastProvider><MemoryRouter initialEntries={[path]}>
    <Routes>
      <Route path="/admin/users" element={<UsersTeams />} />
      <Route path="/admin/users/:id" element={<UserDetails />} />
      <Route path="/admin/roles" element={<RoleManager />} />
      <Route path="/admin/roles/:name" element={<RolePage />} />
    </Routes>
  </MemoryRouter></ToastProvider></QueryClientProvider>)
}

describe('IAM: permission matrix', () => {
  it('shows only the actions a module supports, counts, and selects a module or everything', async () => {
    const onChange = vi.fn()
    render(<PermissionMatrix catalog={CATALOG} value={{ 'servers.view': { constraint: 'all', requires_approval: false } }} onChange={onChange} />)
    expect(screen.getByText('1 of 4 permissions enabled')).toBeInTheDocument()
    expect(screen.getByRole('checkbox', { name: 'Servers: View' })).toBeChecked()
    expect(screen.queryByRole('checkbox', { name: 'Servers: Deploy' })).toBeNull()
    expect(screen.getByRole('checkbox', { name: 'SSH access: Web terminal' })).toBeInTheDocument()
    await userEvent.click(screen.getByRole('checkbox', { name: 'All of Servers' }))
    expect(Object.keys(onChange.mock.lastCall![0]).sort()).toEqual(['servers.manage', 'servers.view'])
    await userEvent.click(screen.getByRole('button', { name: 'Clear' }))
    expect(onChange.mock.lastCall![0]).toEqual({})
  })

  it('greys out what the signed-in person cannot grant, and is read-only for built-in roles', async () => {
    const onChange = vi.fn()
    const { rerender } = render(<PermissionMatrix catalog={CATALOG} value={{}} onChange={onChange} grantable={(n) => n === 'deploy'} />)
    expect(screen.getByRole('checkbox', { name: 'Servers: Manage' })).toBeDisabled()
    await userEvent.click(screen.getByRole('button', { name: 'Select all' }))
    expect(Object.keys(onChange.mock.lastCall![0])).toEqual(['deploy'])
    rerender(<PermissionMatrix catalog={CATALOG} value={{}} readOnly />)
    expect(screen.queryByRole('button', { name: 'Select all' })).toBeNull()
    expect(screen.getByRole('checkbox', { name: 'Deployments: Deploy' })).toBeDisabled()
  })
})

describe('IAM: pages', () => {
  it('Users & Teams shows the counts, filters by tab and exports', async () => {
    mount('/admin/users')
    expect(await screen.findByText('Dana Dev')).toBeInTheDocument()
    expect(screen.getByText('Suspended', { selector: 'span' })).toBeInTheDocument()
    await userEvent.click(screen.getByRole('tab', { name: /Invitations/ }))
    await waitFor(() => expect(calls.some((c) => c.url.includes('/users?') && c.url.includes('status=invited'))).toBe(true))
    await userEvent.click(screen.getByRole('button', { name: /Filter by role/ }))
    await userEvent.click(await screen.findByRole('option', { name: 'DevOps Engineer' }))
    await waitFor(() => expect(calls.some((c) => c.url.includes('role=devops') && c.url.includes('status=invited'))).toBe(true))
  })

  it('Role Manager lists roles with their type and hides archived ones from All', async () => {
    mount('/admin/roles')
    expect(await screen.findByText('Super Admin')).toBeInTheDocument()
    expect(screen.getAllByText('System').length).toBeGreaterThan(0)
    expect(screen.queryByText('Old role')).toBeNull()
    await userEvent.click(screen.getByRole('tab', { name: /Archived/ }))
    expect(await screen.findByText('Old role')).toBeInTheDocument()
  })

  it('a custom role saves its matrix; a system role is read-only', async () => {
    mount('/admin/roles/custom_release')
    const deploy = await screen.findByRole('checkbox', { name: 'Deployments: Deploy' })
    await userEvent.click(deploy)
    await userEvent.click(screen.getByRole('button', { name: 'Save permissions' }))
    await waitFor(() => expect(calls.some((c) => c.method === 'PATCH' && c.url.endsWith('/roles/custom_release'))).toBe(true))
    const body = calls.find((c) => c.method === 'PATCH')!.body as { permissions: { name: string }[] }
    expect(body.permissions.map((p) => p.name).sort()).toEqual(['deploy', 'servers.view'])
  })

  it('a system role cannot be edited', async () => {
    mount('/admin/roles/super_admin')
    expect(await screen.findByText(/A system role: it can’t be changed/)).toBeInTheDocument()
    expect(screen.getByRole('checkbox', { name: 'Servers: Manage' })).toBeDisabled()
    expect(screen.queryByRole('button', { name: 'Delete' })).toBeNull()
  })

  it('user details shows tabs with honest empty states', async () => {
    mount('/admin/users/u1')
    expect(await screen.findByRole('heading', { name: 'Dana Dev' })).toBeInTheDocument()
    for (const t of ['Overview', 'Roles', 'Permissions (1)', 'Apps', 'Security', 'Activity']) expect(screen.getByRole('tab', { name: t })).toBeInTheDocument()
    await userEvent.click(screen.getByRole('tab', { name: 'Activity' }))
    expect(screen.getByText('No recorded activity yet.')).toBeInTheDocument()
    await userEvent.click(screen.getByRole('tab', { name: 'Apps' }))
    expect(screen.getByText('Not assigned to any project or app.')).toBeInTheDocument()
  })
})
