import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { ToastProvider } from '../components/Toasts'
import { InviteWizard, NO_ACCOUNT, type DirectoryLookup } from '../pages/admin/iam/InviteWizard'
import type { RoleSummary } from '../pages/admin/iam/shared'

function json(status: number, body: unknown, headers: Record<string, string> = {}) {
  return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json', ...headers } })
}

const ROLES = [
  { name: 'developer', label: 'Developer', scope: 'both', kind: 'template', custom: false, archived: false, service: false, members: 1, permission_count: 2 },
] as unknown as RoleSummary[]

type R = Record<string, unknown>
let status: DirectoryLookup
let answer: (body: R) => Response
const calls: { url: string; method: string; body?: R }[] = []

beforeEach(() => {
  calls.length = 0
  status = { available: true }
  answer = () => json(200, { data: { available: true, match: false, user: null, existing: null } })
  vi.stubGlobal('fetch', vi.fn(async (url: string, init?: RequestInit) => {
    const method = init?.method ?? 'GET'
    const body = init?.body ? JSON.parse(String(init.body)) as R : undefined
    calls.push({ url, method, body })
    if (url.includes('/users/directory-lookup')) return method === 'GET' ? json(200, { data: status }) : answer(body ?? {})
    if (url.includes('/users/invite')) return json(201, { data: { id: 'u9', email: body?.email, invite_status: 'pending', invite_url: 'https://panel.test/invite/abc' } })
    return json(200, { data: [] })
  }))
})

function mount() {
  return render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><ToastProvider>
    <InviteWizard open onClose={() => {}} roles={ROLES} />
  </ToastProvider></QueryClientProvider>)
}
const lookups = () => calls.filter((c) => c.url.includes('/users/directory-lookup') && c.method === 'POST')

describe('Invite wizard: OneAuth directory look-up (D17/D25)', () => {
  it('shows the matched name and fills the empty name field', async () => {
    answer = (b) => json(200, { data: { available: true, match: true, user: { name: 'Nadia Perera' }, existing: null, echo: b.email } })
    mount()
    const button = await screen.findByRole('button', { name: /Look up in WorkSuite/ })
    expect(button).toBeDisabled()
    await userEvent.type(screen.getByPlaceholderText('name@company.com'), 'nadia@example.test')
    await userEvent.click(button)
    expect(await screen.findByText('Nadia Perera', { selector: 'strong' })).toBeInTheDocument()
    expect(screen.getByTestId('lookup-result')).toHaveTextContent('WorkSuite account found: Nadia Perera')
    expect(lookups()[0].body).toEqual({ email: 'nadia@example.test' })
    expect(screen.getAllByRole('textbox').find((i) => (i as HTMLInputElement).value === 'Nadia Perera')).toBeTruthy()
    expect(screen.getByRole('button', { name: 'Continue' })).toBeEnabled()
  })

  it('says they will register through the invitation when there is no match, and the answer goes when the address changes', async () => {
    mount()
    const email = screen.getByPlaceholderText('name@company.com')
    await userEvent.type(email, 'new@example.test')
    await userEvent.click(await screen.findByRole('button', { name: /Look up in WorkSuite/ }))
    expect(await screen.findByText(NO_ACCOUNT)).toBeInTheDocument()
    await userEvent.type(email, 'x')
    expect(screen.queryByText(NO_ACCOUNT)).not.toBeInTheDocument()
  })

  it('blocks Continue for a member or an open invitation', async () => {
    answer = () => json(200, { data: { available: true, match: false, user: null, existing: 'invited' } })
    mount()
    await userEvent.type(screen.getByPlaceholderText('name@company.com'), 'ivy@example.test')
    await userEvent.click(await screen.findByRole('button', { name: /Look up in WorkSuite/ }))
    expect(await screen.findByText(/already has an open invitation/)).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Continue' })).toBeDisabled()
  })

  it('when unavailable, says why and keeps the plain invite-by-e-mail path', async () => {
    status = { available: false, reason: 'signin_required', message: 'Sign in with your WorkSuite account to look people up. You can still invite by e-mail.' }
    mount()
    expect(await screen.findByTestId('lookup-unavailable')).toHaveTextContent('WorkSuite look-up unavailable: Sign in with your WorkSuite account')
    expect(screen.queryByRole('button', { name: /Look up in WorkSuite/ })).not.toBeInTheDocument()
    await userEvent.type(screen.getByPlaceholderText('name@company.com'), 'plain@example.test')
    await userEvent.click(screen.getByRole('button', { name: 'Continue' }))
    await userEvent.click(screen.getByRole('button', { name: /^Developer/ }))
    await userEvent.click(screen.getByRole('button', { name: 'Continue' }))
    await userEvent.click(screen.getByRole('button', { name: 'Send invitation' }))
    expect(await screen.findByText('Invitation sent to plain@example.test.')).toBeInTheDocument()
    expect(lookups()).toHaveLength(0)
  })

  it('a look-up that turns out unavailable, or is rate limited, says so without blocking the invite', async () => {
    answer = () => json(200, { data: { available: false, reason: 'not_admin', message: 'Your WorkSuite account is not an owner or admin of the WorkSuite organisation linked to this one.' } })
    mount()
    await userEvent.type(screen.getByPlaceholderText('name@company.com'), 'a@example.test')
    await userEvent.click(await screen.findByRole('button', { name: /Look up in WorkSuite/ }))
    expect(await screen.findByTestId('lookup-result')).toHaveTextContent('not an owner or admin')
    expect(screen.getByRole('button', { name: 'Continue' })).toBeEnabled()

    answer = () => json(429, { error: { code: 'rate_limited', message: 'Too many look-ups. Try again in 2 minutes, or invite by e-mail.', retry_after: 120 } }, { 'Retry-After': '120' })
    await userEvent.type(screen.getByPlaceholderText('name@company.com'), 'b')
    await userEvent.click(screen.getByRole('button', { name: /Look up in WorkSuite/ }))
    expect(await screen.findByRole('alert')).toHaveTextContent('Try again in 2 minutes')
    expect(screen.getByRole('button', { name: 'Continue' })).toBeEnabled()
  })
})
