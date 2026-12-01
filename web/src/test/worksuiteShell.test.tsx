import { describe, expect, it, vi } from 'vitest'
import { render, screen } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter, Route, Routes } from 'react-router'
import { WorkSuiteApp } from '@worksuite/react'
import type { Me } from '../api/types'

const me: Me = {
  user: { id: 'u1', name: 'Ada Perera', email: 'ada@example.com' },
  organization: { id: 'org-1', name: 'Flxware' },
  organizations: [{ id: 'org-1', name: 'Flxware', role: 'owner' }, { id: 'org-2', name: 'Side Project', role: 'owner' }],
  role: 'owner', permissions: [],
}
const switchOrg = vi.fn(async () => me)
vi.mock('../lib/auth', () => ({ useAuth: () => ({ me, logout: vi.fn(), switchOrg, createOrg: vi.fn() }), CUSTOMER_ROLES: ['owner'], homeFor: () => '/app' }))
vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify({ data: [] }), { status: 200, headers: { 'Content-Type': 'application/json' } })))

const { panelClient, SessionBridge } = await import('../lib/panelClient')
const { PanelLayout } = await import('../pages/app/PanelLayout')
const { AdminLayout } = await import('../pages/admin/AdminLayout')

const at = (path: string, el: React.ReactNode) => render(
  <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
    <MemoryRouter initialEntries={[path]}>
      <SessionBridge><WorkSuiteApp client={panelClient}>
        <Routes><Route path={path.split('/').slice(0, 2).join('/')} element={el}><Route index element={<p>page body</p>} /><Route path="*" element={<p>page body</p>} /></Route></Routes>
      </WorkSuiteApp></SessionBridge>
    </MemoryRouter>
  </QueryClientProvider>)

describe('CloudPanel on the shared WorkSuite shell', () => {
  it('the customer portal: shared header with the launcher, the portal sections and the page', async () => {
    at('/app/domains', <PanelLayout />)
    expect(await screen.findByText('page body')).toBeInTheDocument()
    expect(screen.getByText('CLOUDPANEL')).toBeInTheDocument() // product tag on the console bar
    expect(screen.getByText('Console')).toBeInTheDocument() // customer portal badge
    expect(screen.getByRole('link', { name: /Domains & DNS/ })).toHaveAttribute('aria-current', 'page')
    // The other sections are rail entries; Billing is in Account's menu and the plan box links to it.
    for (const r of ['Dashboard', 'Manage', 'Operate', 'Account']) expect(screen.getByRole('link', { name: r })).toBeInTheDocument()
    expect(screen.getByRole('link', { name: /Upgrade plan/ })).toHaveAttribute('href', '/app/billing')
    // No admin pages in the portal.
    expect(document.querySelector('a[href^="/admin"]')).toBeNull()
  })

  it('the admin area: every section on the rail and the longest match lit', async () => {
    at('/admin/applications/42', <AdminLayout />)
    expect(await screen.findByText('page body')).toBeInTheDocument()
    expect(screen.getByText('Admin')).toBeInTheDocument() // staff console badge
    for (const h of ['Dashboard', 'Deploy', 'Resources', 'Hosting', 'Security', 'Operations', 'Finance', 'Customers', 'Settings']) expect(screen.getAllByText(h).length).toBeGreaterThan(0)
    expect(screen.getByRole('link', { name: 'Applications' })).toHaveAttribute('aria-current', 'page')
  })

  it('the WorkSuite session follows the panel session, and switching organisation uses the panel API', async () => {
    at('/app', <PanelLayout />)
    await screen.findByText('page body')
    const s = await panelClient.auth.getSession()
    expect(s?.user.email).toBe('ada@example.com')
    expect(s?.organizations.map((o) => o.name)).toEqual(['Flxware', 'Side Project'])
    await panelClient.auth.switchOrganization('org-2')
    expect(switchOrg).toHaveBeenCalledWith('org-2')
  })
})
