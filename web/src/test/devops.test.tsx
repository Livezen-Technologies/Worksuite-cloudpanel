import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter } from 'react-router'
import DevOps from '../pages/admin/DevOps'
import { ToastProvider } from '../components/Toasts'

function json(status: number, body: unknown) { return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } }) }

const incident = { id: 'a1', check_key: 'app.migrations', title: 'pmm: 29 migration(s) have not run, from 2026-11-28-120000 Modules\\Salon\\2026-11-28-120000_SalonRateCards.', advice: 'Take a dump, rehearse on a copy, then run spark migrate --all.', severity: 'critical', status: 'open', occurrences: 3, opened_at: '2026-12-01T02:00:00Z', last_seen_at: '2026-12-01T02:30:00Z' }

describe('AI DevOps', () => {
  const calls: { url: string; method: string; body?: string }[] = []
  beforeEach(() => {
    calls.length = 0
    vi.stubGlobal('fetch', vi.fn(async (url: string, init?: RequestInit) => {
      const method = init?.method ?? 'GET'
      calls.push({ url, method, body: init?.body as string })
      if (url.includes('/devops/overview')) return json(200, { data: { enabled: true, notify: false, mode: 'recommend', incidents: { open: 1, critical: 1, warning: 0, resolved_7d: 4 }, ai: { limit: 150, spent: 12.5, pct: 8.3, refusal: null, model: 'claude-opus-5-5', effort: 'low', mcp_url: 'https://panel.test/api/v1/admin/devops/mcp' }, targets: { ok: 40, fail: 1, unknown: 2 },
        checks: [{ key: 'app.migrations', label: 'WorkSuite migrations all applied', group: 'slow', counts: { fail: 1, ok: 2 }, checked_at: '2026-12-01T02:30:00Z' }] } })
      if (url.includes('/devops/incidents/a1/analyze')) return json(200, { data: { probable_cause: 'x', confidence: 'high' } })
      if (url.includes('/devops/incidents/a1')) return json(200, { data: { ...incident, evidence: { applied: 1073, pending: 29, latest: '2026-11-28-104500' }, analysis: { probable_cause: 'SalonRateCards failed on a 65-character index name', confidence: 'high', next_checks: ['Run spark migrate:pending'], model: 'claude-opus-5-5', cost_usd: 0.012 } } })
      if (url.includes('/devops/incidents')) return json(200, { data: [incident], meta: { total: 1 } })
      if (url.includes('/devops/checks/run')) return json(200, { data: { checks: 1, ok: 2, warn: 0, fail: 1, unknown: 0, opened: 0, resolved: 0, errors: [] } })
      if (url.includes('/devops/checks')) return json(200, { data: [{ id: 'r1', check_key: 'app.migrations', target_name: 'pmm', status: 'fail', summary: '29 pending', checked_at: '2026-12-01T02:30:00Z' }], meta: { total: 1 } })
      return json(200, { data: { ok: true } })
    }))
  })
  const renderIt = () => render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><ToastProvider><MemoryRouter><DevOps /></MemoryRouter></ToastProvider></QueryClientProvider>)

  it('lists incidents, shows the evidence and advice, and resolves through the alert endpoint', async () => {
    renderIt()
    expect(await screen.findByText(/29 migration\(s\) have not run/)).toBeInTheDocument()
    expect(screen.getByText('Off')).toBeInTheDocument()
    expect(screen.getByText('$12.50 / $150')).toBeInTheDocument()
    expect(screen.getByText('https://panel.test/api/v1/admin/devops/mcp')).toBeInTheDocument()
    await userEvent.click(screen.getByText(/29 migration\(s\) have not run/))
    expect(await screen.findByTestId('devops-evidence')).toHaveTextContent('1073')
    expect(screen.getByText(/rehearse on a copy/)).toBeInTheDocument()
    expect(screen.getByTestId('devops-analysis')).toHaveTextContent('65-character index name')
    await userEvent.click(screen.getByRole('button', { name: 'Analyse with AI' }))
    expect(calls.some((c) => c.url.endsWith('/devops/incidents/a1/analyze') && c.method === 'POST')).toBe(true)
    await userEvent.click(screen.getByRole('button', { name: 'Resolve' }))
    expect(calls.some((c) => c.url.endsWith('/alerts/a1/resolve') && c.method === 'POST')).toBe(true)
  })

  it('runs one read-only check on demand', async () => {
    renderIt()
    await userEvent.click(await screen.findByRole('button', { name: 'Run now' }))
    expect(JSON.parse(calls.find((c) => c.url.endsWith('/devops/checks/run'))!.body!)).toEqual({ check: 'app.migrations' })
  })
})
