/** C9: Finance → Cut-over (switch, freeze, links, dead letters) and the customer's "billed in WorkSuite Finance" notice. */
import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, fireEvent, waitFor } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter } from 'react-router'
import type { ReactNode } from 'react'
import { ToastProvider } from '../components/Toasts'
import { JobsProvider } from '../api/jobs'
import { FinanceCutover } from '../pages/admin/FinanceCutover'
import { FinanceManagedNotice } from '../pages/app/Panel'

function json(status: number, body: unknown) { return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } }) }

function wrap(ui: ReactNode) {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(<QueryClientProvider client={qc}><MemoryRouter><ToastProvider><JobsProvider>{ui}</JobsProvider></ToastProvider></MemoryRouter></QueryClientProvider>)
}

let calls: { url: string; method: string; body?: string }[] = []
function routes(table: [RegExp, () => [number, unknown]][]) {
  vi.stubGlobal('fetch', vi.fn(async (url: string, init?: RequestInit) => {
    calls.push({ url, method: init?.method ?? 'GET', body: init?.body as string | undefined })
    for (const [re, fn] of table) if (re.test(url)) { const [s, b] = fn(); return json(s, b) }
    return json(404, { error: { code: 'not_found', message: 'nope' } })
  }))
}

const status = {
  mode: 'shadow', freeze: null, payment_driver: 'fake',
  finance: { api_base: 'https://api.worksuitecloud.com/v1/finance', web_url: 'https://finance.worksuitecloud.com', credentials_set: true, events_secret_set: true, client_id: 'worksuite-cloudpanel' },
  links: { verified: 1, none: 1 }, events: { applied: 2, dead: 1 }, usage: { shadow: { sent: 40, waiting: 2 } }, shadow_halt: null,
  cloudpanel_open_invoices: [{ currency: 'LKR', count: 10, total_minor: 2237795 }],
}

beforeEach(() => { calls = [] })

describe('Finance cut-over page', () => {
  it('shows the switch, links and dead letters, and retries a dead letter', async () => {
    routes([
      [/\/finance\/cutover\/links/, () => [200, { data: [
        { organization_id: 'o1', name: 'Acme', plan: 'pro', subscription_status: 'active', profile_id: 'bp_1', verification: 'verified', checked_at: '2026-12-05T10:00:00Z', last_error: null, link_url: 'https://f/x' },
        { organization_id: 'o2', name: 'Beta', plan: 'small', subscription_status: 'active', profile_id: null, verification: 'none', checked_at: null, last_error: null, link_url: 'https://f/y' },
      ] }]],
      [/\/finance\/cutover\/events\/7\/retry/, () => [200, { data: { id: 7, status: 'applied' } }]],
      [/\/finance\/cutover\/events/, () => [200, { data: [{ id: 7, event_id: 'evt_1', type: 'subscription.suspended', source: 'push', livemode: true, organization_id: null, status: 'dead', attempts: 8, result: null, last_error: 'No single CloudPanel organisation matches', received_at: '2026-12-05T10:00:00Z' }] }]],
      [/\/finance\/cutover(\?|$)/, () => [200, { data: status }]],
    ])
    wrap(<FinanceCutover />)
    expect(await screen.findByText('shadow')).toBeTruthy()
    expect(await screen.findByText('Acme')).toBeTruthy()
    expect(screen.getByText('none')).toBeTruthy()
    expect(await screen.findByText(/No single CloudPanel organisation/)).toBeTruthy()
    expect(screen.getByText(/Open CloudPanel invoices: 10/)).toBeTruthy()
    fireEvent.click(screen.getByRole('button', { name: /Retry/ }))
    await waitFor(() => expect(calls.some((c) => c.method === 'POST' && c.url.includes('/finance/cutover/events/7/retry'))).toBe(true))
  })

  it('freezes with a note', async () => {
    routes([
      [/\/finance\/cutover\/freeze/, () => [200, { data: { mode: 'shadow', freeze: { at: 'x', by: 'a', note: 'C9' } } }]],
      [/\/finance\/cutover\/(links|events)/, () => [200, { data: [] }]],
      [/\/finance\/cutover(\?|$)/, () => [200, { data: status }]],
    ])
    vi.spyOn(window, 'prompt').mockReturnValue('C9 window')
    wrap(<FinanceCutover />)
    fireEvent.click(await screen.findByRole('button', { name: 'Freeze billing' }))
    await waitFor(() => expect(calls.find((c) => c.url.includes('/finance/cutover/freeze'))?.body).toContain('"frozen":true'))
    expect(calls.find((c) => c.url.includes('/finance/cutover/freeze'))?.body).toContain('C9 window')
  })
})

describe('customer notice', () => {
  it('sends an unlinked customer to the link flow and to Finance', () => {
    wrap(<FinanceManagedNotice f={{ managed: true, linked: false, link_url: 'https://finance.worksuitecloud.com/finance/profiles?linkProduct=cloudpanel&targetRef=o1', portal_url: 'https://finance.worksuitecloud.com/finance', pending_plan: 'pro' }} />)
    expect(screen.getByRole('link', { name: 'Link a billing profile' }).getAttribute('href')).toContain('targetRef=o1')
    expect(screen.getByRole('link', { name: 'Open WorkSuite Finance' }).getAttribute('href')).toBe('https://finance.worksuitecloud.com/finance')
    expect(screen.getByText(/change to pro starts when its invoice is paid/)).toBeTruthy()
  })
})
