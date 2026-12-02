import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, within, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter, Route, Routes } from 'react-router'
import type { ReactNode } from 'react'
import { ToastProvider } from '../components/Toasts'
import Attention, { AttentionCase, AttentionRules } from '../pages/admin/Attention'
import Approvals from '../pages/admin/Approvals'
import { SuperAdminAccess } from '../components/ssh/SuperAdminAccess'
import { HeaderCounts, navBadges, shellSections } from '../pages/admin/AdminLayout'

function json(status: number, body: unknown) { return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } }) }

const CASE = {
  id: 'c1', number: 7, reference: 'ATT-0007', rule_key: 'container.unexpected_exit', rule: 'Container exited unexpectedly', category: 'infrastructure', category_label: 'Infrastructure',
  priority: 'critical', status: 'open', title: 'api exited unexpectedly', summary: 'Exit code 1', source: 'alert', subject_type: 'container', subject_id: 'k1', subject_name: 'api',
  link: '/admin/containers', assigned_to: null, due_at: new Date(Date.now() - 10 * 60000).toISOString(), overdue: true, suppressed: false,
  first_seen_at: '2026-12-02T08:00:00Z', last_seen_at: '2026-12-02T09:00:00Z', occurrences: 3, resolved_at: null, resolution: null, created_at: '2026-12-02T08:00:00Z',
}
const COUNTERS = { open: 4, critical: 1, overdue: 1, assigned_to_me: 2, auto_resolved: 9, pending_approval: 3, suppressed: 1, by_category: { infrastructure: 3, security: 1 } }
const REQ = {
  id: 'a1', type: 'ssh.temporary_access', type_label: 'Temporary SSH access', category: 'ssh', category_label: 'SSH & server access', action: 'ssh.access',
  title: 'SSH access to node-01 (Administrator / sudo, 2 h)', summary: 'Upgrade the kernel', priority: 'urgent', status: 'pending', subject_name: 'node-01', link: '/admin/servers/s1',
  requested_by: { id: 'u2', name: 'staff' }, requested_by_name: 'staff', decided_by: null, decided_at: null, decision_notes: null, expires_at: null, created_at: '2026-12-02T09:00:00Z',
  can: { approve: true, reject: true, cancel: false },
}

describe('Attention and Approval Centers', () => {
  const calls: { path: string; method: string; body?: string }[] = []
  beforeEach(() => {
    calls.length = 0
    vi.stubGlobal('fetch', vi.fn(async (url: string, init?: RequestInit) => {
      const method = init?.method ?? 'GET'
      const path = new URL(url, 'http://x').pathname
      calls.push({ path, method, body: init?.body as string })
      if (method !== 'GET') return json(200, { data: {} })
      if (path.endsWith('/attention/overview')) return json(200, { data: { counters: COUNTERS, can: { manage: true, rules: true } } })
      if (path.endsWith('/attention/cases')) return json(200, { data: [CASE], meta: { page: 1, per_page: 200, total: 1 } })
      if (path.endsWith('/attention/cases/c1')) return json(200, { data: { ...CASE, alerts: [{ id: 'al1', title: 'api exited unexpectedly', message: null, severity: 'critical', status: 'open', source: 'uptime', opened_at: '2026-12-02T08:00:00Z', resolved_at: null }], activity: [{ id: 1, event: 'opened', actor: 'System', notes: null, created_at: '2026-12-02T08:00:00Z' }] } })
      if (path.endsWith('/attention/people')) return json(200, { data: [{ id: 'u5', name: 'Nimal', email: 'nimal@x.test' }] })
      if (path.endsWith('/attention/rules')) return json(200, { data: [{ id: 'r1', key: 'server.disk', name: 'Disk usage high', category: 'infrastructure', category_label: 'Infrastructure', description: 'Disk above the threshold', priority: 'high', operator: '>', threshold: 80, critical_threshold: 95, unit: '%', duration_minutes: 0, cooldown_minutes: 30, auto_resolve: true, enabled: true, open_cases: 0, last_run_at: null }] })
      if (path.endsWith('/approvals/overview')) return json(200, { data: { counters: { pending: 3, urgent: 1, approved_today: 2, rejected_today: 0, awaiting_me: 3 }, can: { configure: true } } })
      if (path.endsWith('/approvals')) return json(200, { data: [REQ], meta: { page: 1, per_page: 200, total: 1 } })
      if (path.endsWith('/ssh/super-access')) return json(200, { data: {
        available: true, grant: null, linux_users: ['root', 'admin', 'ubuntu'], linux_user: 'root', keys: [{ id: 'k1', name: 'laptop', fingerprint: 'SHA256:abcdefghijklmnopqrstuvwxyz' }], key: { id: 'k1', name: 'laptop', fingerprint: 'SHA256:abcdefghijklmnopqrstuvwxyz' },
        commands: [{ id: 'unix', label: 'macOS / Linux', command: 'ssh root@203.0.113.5' }, { id: 'gateway', label: 'Through the gateway', command: 'ssh -J gw.example.test:2222 root@10.0.0.5', note: 'Arrives with the SSH gateway' }],
        recording: true, connect: { enabled: false, message: 'Connect arrives with the SSH gateway.' },
      } })
      return json(200, { data: [], meta: { page: 1, per_page: 100, total: 0 } })
    }))
  })
  const wrap = (ui: ReactNode, path = '/') => render(
    <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><ToastProvider>
      <MemoryRouter initialEntries={[path]}>{ui}</MemoryRouter>
    </ToastProvider></QueryClientProvider>)
  const sent = (method: string, suffix: string) => calls.find((c) => c.method === method && c.path.endsWith(suffix))

  it('Attention dashboard shows the six counters and the open cases', async () => {
    wrap(<Attention />)
    expect(screen.getByRole('heading', { name: 'Attention Center' })).toBeInTheDocument()
    for (const l of ['Open cases', 'Critical', 'Overdue', 'Assigned to me', 'Auto-resolved', 'Pending approval']) expect(screen.getAllByText(l).length).toBeGreaterThan(0)
    expect(await screen.findByRole('link', { name: 'api exited unexpectedly' })).toHaveAttribute('href', '/admin/attention/cases/c1')
    expect(screen.getByText('1 in maintenance')).toBeInTheDocument()
    expect(screen.getAllByText(/overdue/).length).toBeGreaterThan(0)
    await userEvent.click(screen.getByRole('tab', { name: 'Resolved' }))
    await waitFor(() => expect(calls.some((c) => c.path.endsWith('/attention/cases') && c.method === 'GET')).toBe(true))
  })

  it('case detail assigns, comments and resolves with a required note', async () => {
    wrap(<Routes><Route path="/admin/attention/cases/:id" element={<AttentionCase />} /></Routes>, '/admin/attention/cases/c1')
    expect(await screen.findByRole('heading', { name: 'api exited unexpectedly' })).toBeInTheDocument()
    expect(screen.getByText('Alerts behind this case')).toBeInTheDocument()
    await waitFor(() => expect(calls.some((c) => c.path.endsWith('/attention/people'))).toBe(true))
    await userEvent.click(screen.getByRole('button', { name: /Assigned to/ }))
    await userEvent.click(await screen.findByRole('option', { name: /Nimal/ }))
    await waitFor(() => expect(JSON.parse(sent('POST', '/attention/cases/c1/assign')!.body!)).toEqual({ user_id: 'u5' }))

    await userEvent.type(screen.getByRole('textbox', { name: 'Add a comment' }), 'restarting')
    await userEvent.click(screen.getByRole('button', { name: 'Add comment' }))
    await waitFor(() => expect(sent('POST', '/attention/cases/c1/comment')).toBeTruthy())

    await userEvent.click(screen.getByRole('button', { name: 'Resolve' }))
    const dlg = screen.getByRole('dialog')
    const go = within(dlg).getByRole('button', { name: 'Resolve' })
    expect(go).toBeDisabled()
    await userEvent.type(within(dlg).getByRole('textbox'), 'Fixed the env')
    await userEvent.click(go)
    await waitFor(() => expect(JSON.parse(sent('POST', '/attention/cases/c1/resolve')!.body!)).toEqual({ notes: 'Fixed the env' }))
  })

  it('automation rules show thresholds and toggle with PATCH', async () => {
    wrap(<AttentionRules />)
    expect(await screen.findByText('Disk usage high')).toBeInTheDocument()
    expect(screen.getByText('> 80% · critical > 95%')).toBeInTheDocument()
    expect(screen.getByText(/worksuite.panel.expected-exit=true/)).toBeInTheDocument()
    await waitFor(() => expect(screen.getByRole('switch', { name: 'Disk usage high enabled' })).toBeEnabled())
    await userEvent.click(screen.getByRole('switch', { name: 'Disk usage high enabled' }))
    await waitFor(() => expect(JSON.parse(sent('PATCH', '/attention/rules/r1')!.body!)).toEqual({ enabled: false }))
  })

  it('Approval Center lists pending requests; reject needs a note', async () => {
    wrap(<Approvals />)
    expect(screen.getByRole('heading', { name: 'Approval Center' })).toBeInTheDocument()
    for (const l of ['Pending', 'Urgent', 'Approved today', 'Rejected today']) expect(screen.getAllByText(l).length).toBeGreaterThan(0)
    expect(await screen.findByRole('link', { name: /SSH access to node-01/ })).toBeInTheDocument()
    expect(screen.getAllByText('Urgent').length).toBeGreaterThan(1)

    await userEvent.click(screen.getAllByRole('button', { name: /more|actions/i })[0])
    await userEvent.click(await screen.findByRole('menuitem', { name: 'Reject' }))
    const dlg = screen.getByRole('dialog')
    const go = within(dlg).getByRole('button', { name: 'Reject' })
    expect(go).toBeDisabled()
    await userEvent.type(within(dlg).getByRole('textbox'), 'Use the staging box')
    await userEvent.click(go)
    await waitFor(() => expect(JSON.parse(sent('POST', '/approvals/a1/reject')!.body!)).toEqual({ notes: 'Use the staging box' }))

    await userEvent.click(screen.getAllByRole('button', { name: 'Approve' })[0])
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Approve' }))
    await waitFor(() => expect(sent('POST', '/approvals/a1/approve')).toBeTruthy())
  })

  it('super administrator access: no approval, commands to copy, Connect waits for the gateway', async () => {
    wrap(<SuperAdminAccess serverId="s1" />)
    expect(await screen.findByText('Super Administrator Access')).toBeInTheDocument()
    expect(screen.getByText('No approval, task description or access time limit required.')).toBeInTheDocument()
    expect(screen.getByText('Session recording enabled')).toBeInTheDocument()
    expect(screen.getByText('ssh root@203.0.113.5')).toBeInTheDocument()
    expect(screen.getByText('ssh -J gw.example.test:2222 root@10.0.0.5')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: /Connect/ })).toBeDisabled()
    expect(screen.getAllByText('Connect arrives with the SSH gateway.').length).toBeGreaterThan(0)
    expect(document.body.textContent).not.toMatch(/PRIVATE KEY|password/i)

    await userEvent.click(screen.getByRole('button', { name: /Linux user/ }))
    await userEvent.click(await screen.findByRole('option', { name: 'Admin' }))
    await userEvent.click(screen.getByRole('button', { name: 'Open access' }))
    await waitFor(() => expect(JSON.parse(sent('POST', '/servers/s1/ssh/super-access')!.body!)).toEqual({ linux_user: 'admin', user_ssh_key_id: 'k1' }))
  })

  it('header counters link to both centers and the menu shows badges', () => {
    const counters = { attention: COUNTERS, approvals: { pending: 3, urgent: 1, approved_today: 0, rejected_today: 0, awaiting_me: 3 } }
    wrap(<HeaderCounts counters={counters} />)
    expect(screen.getByRole('link', { name: 'Attention: 4 open cases, 1 critical' })).toHaveAttribute('href', '/admin/attention')
    expect(screen.getByRole('link', { name: 'Approvals: 3 pending' })).toHaveAttribute('href', '/admin/approvals')
    const rail = shellSections(navBadges(counters)).flatMap((g) => g.items)
    // The Attention Center is in the Dashboard menu; Dashboard carries the open-case badge (a dot on the rail).
    expect(rail.find((r) => r.id === 'attention')).toBeUndefined()
    const dash = rail.find((r) => r.id === 'dashboard')!
    expect(dash.badge).toBe(4)
    expect(dash.children!.find((c) => c.href === '/admin/attention')!.badge).toBe(4)
    expect(dash.children!.find((c) => c.href === '/admin/attention/security')!.badge).toBe(1)
    expect(dash.children!.find((c) => c.href === '/admin/attention/finance')!.badge).toBeUndefined()
    expect(rail.find((r) => r.id === 'approvals')!.badge).toBe(3)
    const labels = rail.map((r) => r.label)
    expect(labels.indexOf('Approvals')).toBe(labels.indexOf('Operations') + 1)
  })

  it('header counters stay hidden without permission', () => {
    const { container } = wrap(<HeaderCounts counters={{}} />)
    expect(container.textContent).toBe('')
  })
})
