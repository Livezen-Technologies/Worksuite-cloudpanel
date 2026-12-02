import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { ToastProvider } from '../components/Toasts'
import { EffectivePermissions, type EffectiveData, type EffectiveRow } from '../pages/admin/iam/EffectivePermissions'

function json(status: number, body: unknown) { return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } }) }

const row = (r: Partial<EffectiveRow> & { name: string }): EffectiveRow => ({
  label: r.name, module: 'm', module_label: 'Users & roles', action: 'manage', cell: 'Manage', role_grant: null, effective: null, source: 'not_granted',
  reason: 'Neither the role nor an override grants it.', role_only: false, outside_entitlement: false, override: null, ...r,
})
let data: EffectiveData
const calls: { url: string; method: string; body?: Record<string, unknown> }[] = []

beforeEach(() => {
  calls.length = 0
  data = {
    user_id: 'u1', role: 'support', role_scope: 'platform', service_account: false, managed_by_wsc: false, can_override: true,
    order: ['platform restriction', 'organisation / app entitlement', 'explicit deny', 'personal allow', 'role'],
    summary: { effective: 2, from_role: 1, allowed: 1, denied: 1, total: 4 },
    permissions: [
      row({ name: 'users.manage', label: 'Manage users', effective: { constraint: 'all', requires_approval: false }, source: 'allow', reason: 'Allowed for this person: OPS-1',
        override: { effect: 'allow', constraint: 'all', requires_approval: false, reason: 'OPS-1', expires_at: null, set_by: 'Sam', updated_at: null } }),
      row({ name: 'audit.view', label: 'Read the audit log', module_label: 'Audit log', role_grant: { constraint: 'all', requires_approval: false }, source: 'deny', reason: 'Explicitly denied for this person: leaver',
        override: { effect: 'deny', constraint: null, requires_approval: false, reason: 'leaver', expires_at: null, set_by: null, updated_at: null } }),
      row({ name: 'logs.view', label: 'View logs', module_label: 'Logs', role_grant: { constraint: 'all', requires_approval: false }, effective: { constraint: 'all', requires_approval: false }, source: 'role', reason: 'Granted by the role.' }),
      row({ name: 'ssh.super_access', label: 'SSH super access', module_label: 'SSH access', role_only: true }),
    ],
  }
  vi.stubGlobal('fetch', vi.fn(async (url: string, init?: RequestInit) => {
    const method = init?.method ?? 'GET'
    calls.push({ url, method, body: init?.body ? JSON.parse(String(init.body)) : undefined })
    if (url.includes('/effective-permissions') || url.includes('/overrides/')) return json(200, { data })
    return json(200, { data: [] })
  }))
})

function mount() {
  return render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><ToastProvider>
    <EffectivePermissions userId="u1" name="Dana" />
  </ToastProvider></QueryClientProvider>)
}

describe('IAM: effective permissions and overrides', () => {
  it('explains each result and the evaluation order', async () => {
    mount()
    expect(await screen.findByText('Manage users')).toBeInTheDocument()
    expect(screen.getByRole('list', { name: 'Evaluation order' })).toHaveTextContent('1. platform restriction')
    expect(screen.getByText(/Allowed for this person: OPS-1/)).toBeInTheDocument()
    expect(screen.getByText(/Explicitly denied for this person: leaver/)).toBeInTheDocument()
    expect(within(screen.getByRole('group', { name: 'Override for Read the audit log' })).getByRole('button', { name: 'Deny' })).toHaveAttribute('aria-pressed', 'true')
    // A role-only permission can't be allowed personally.
    expect(within(screen.getByRole('group', { name: 'Override for SSH super access' })).getByRole('button', { name: 'Allow' })).toBeDisabled()
    await userEvent.click(screen.getByRole('button', { name: /Show|All permissions/ }))
    await userEvent.click(await screen.findByRole('option', { name: 'With an override' }))
    expect(screen.queryByText('View logs')).toBeNull()
  })

  it('allows with a reason, and resets to inherit', async () => {
    mount()
    await screen.findByText('View logs')
    await userEvent.click(within(screen.getByRole('group', { name: 'Override for View logs' })).getByRole('button', { name: 'Deny' }))
    const drawer = await screen.findByRole('dialog')
    const deny = within(drawer).getByRole('button', { name: 'Deny' })
    expect(deny).toBeDisabled()
    await userEvent.type(within(drawer).getByRole('textbox'), 'OPS-7 leaver')
    await userEvent.click(deny)
    await waitFor(() => expect(calls.find((c) => c.method === 'PATCH' && c.url.includes('/users/u1/overrides/logs.view'))?.body).toMatchObject({ effect: 'deny', reason: 'OPS-7 leaver' }))

    await userEvent.click(within(screen.getByRole('group', { name: 'Override for Manage users' })).getByRole('button', { name: 'Inherit' }))
    await waitFor(() => expect(calls.find((c) => c.method === 'PATCH' && c.url.includes('/overrides/users.manage'))?.body).toEqual({ effect: 'inherit' }))
  })

  it('is read-only when the signed-in person cannot change this member', async () => {
    data.can_override = false
    mount()
    await screen.findByText('View logs')
    expect(screen.getByText(/You can’t change this person’s permissions/)).toBeInTheDocument()
    for (const b of within(screen.getByRole('group', { name: 'Override for View logs' })).getAllByRole('button')) expect(b).toBeDisabled()
  })
})
