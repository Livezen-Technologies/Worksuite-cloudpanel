import { describe, expect, it, vi } from 'vitest'
import { render, screen, within } from '@testing-library/react'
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
const BILLING = { plan: { code: 'small', name: 'Small' }, subscription_status: 'active', renews_at: '2026-12-31T00:00:00Z', limits: { apps: 4, ram_mb: 4096 }, usage: { apps: 3, ram_mb: 2048 } }
vi.stubGlobal('fetch', vi.fn(async (url: RequestInfo | URL) => new Response(JSON.stringify({ data: String(url).includes('/app/billing') ? BILLING : [] }), { status: 200, headers: { 'Content-Type': 'application/json' } })))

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
    // WorkSuite UI 0.6: the unified WorkSuite bar (the user menu, from the panel session, is its last control).
    const account = await screen.findByRole('button', { name: /Ada Perera/ })
    const header = account.closest('header[data-site-header]') as HTMLElement
    expect(header).not.toBeNull()
    expect(within(header).getAllByText(/^console$/i).length).toBeGreaterThan(0) // customer portal badge
    const controls = [...header.querySelectorAll('button, a[href]')]
    expect(controls[controls.length - 1]).toBe(account)
    // 0.7.7: a section's pages can also be tabs above the page, so the menu is matched inside the rail's <aside>.
    const aside = document.querySelector('aside[data-shell="nav"]') as HTMLElement
    expect(within(aside).getByRole('link', { name: /Domains & DNS/ })).toHaveAttribute('aria-current', 'page')
    // The other sections are rail entries; Settings is pinned to the foot of the rail and opens the account page.
    for (const r of ['Dashboard', 'Manage', 'Operate', 'Account']) expect(within(aside).getByRole('link', { name: r })).toBeInTheDocument()
    expect(within(aside).getAllByRole('link', { name: 'Settings' })[0]).toHaveAttribute('href', '/app/account')
    // WorkSuite UI 0.7.1 organization plan card from GET /app/billing (shown to the owner).
    expect((await screen.findAllByText('Small')).length).toBeGreaterThan(0)
    expect(screen.getAllByText('Flxware').length).toBeGreaterThan(0)
    expect(screen.getAllByText('Monthly').length).toBeGreaterThan(0)
    expect(screen.getAllByText('3 of 4 apps').length).toBeGreaterThan(0)
    expect(screen.getAllByRole('link', { name: /Manage plan/ })[0]).toHaveAttribute('href', '/app/billing')
    // No admin pages in the portal.
    expect(document.querySelector('a[href^="/admin"]')).toBeNull()
  })

  it('the admin area: every section on the rail and the longest match lit', async () => {
    at('/admin/applications/42', <AdminLayout />)
    expect(await screen.findByText('page body')).toBeInTheDocument()
    const header = document.querySelector('header[data-site-header]') as HTMLElement
    expect(within(header).getAllByText(/^admin$/i).length).toBeGreaterThan(0) // staff console badge
    expect(screen.queryByRole('link', { name: /Manage plan/ })).toBeNull() // staff console: no plan card
    for (const h of ['Dashboard', 'Deploy', 'Resources', 'Hosting', 'Security', 'Operations', 'Finance', 'Customers', 'Settings']) expect(screen.getAllByText(h).length).toBeGreaterThan(0)
    const aside = document.querySelector('aside[data-shell="nav"]') as HTMLElement
    expect(within(aside).getByRole('link', { name: 'Applications' })).toHaveAttribute('aria-current', 'page')
  })

  it('the admin area: the Attention Center under Dashboard, menus in labelled sections, rail dividers', async () => {
    at('/admin/attention/cases/c1', <AdminLayout />)
    expect(await screen.findByText('page body')).toBeInTheDocument()
    const railNav = document.querySelector('aside[data-shell="nav"] > nav')!
    // No Attention rail entry; Dashboard is lit on an Attention page, and so is the case list in its menu.
    expect([...railNav.querySelectorAll('a')].map((a) => a.textContent)).not.toContain('Attention')
    expect(within(railNav as HTMLElement).getByRole('link', { name: 'Dashboard' })).toHaveAttribute('aria-current', 'page')
    // 0.7.7: below lg the section's pages are also tabs sharing the section's label, so the menu is the one in <aside>.
    const menu = document.querySelector('aside nav[aria-label="Dashboard"]') as HTMLElement
    expect(within(menu).getByRole('link', { name: 'All cases' })).toHaveAttribute('aria-current', 'page')
    expect(within(menu).getByRole('link', { name: 'Attention Center' })).toHaveAttribute('href', '/admin/attention')
    const headings = [...menu.querySelectorAll('li')].filter((li) => !li.querySelector('a')).map((li) => li.textContent)
    expect(headings).toEqual(['Overview', 'Monitoring', 'Attention cases', 'Attention setup'])
    // Dividers between the rail groups are drawn against the rail's own links.
    const css = [...document.querySelectorAll('style')].map((st) => st.textContent).join('\n')
    for (const href of ['/admin/applications', '/admin/firewall', '/admin/finance']) {
      expect(railNav.querySelector(`a[href="${href}"]`), href).not.toBeNull()
      expect(css).toContain(`a[href="${href}"]`)
    }
  })

  it('the admin area: the Attention Center overview lights its own menu item', async () => {
    at('/admin/attention', <AdminLayout />)
    expect(await screen.findByText('page body')).toBeInTheDocument()
    const aside = document.querySelector('aside[data-shell="nav"]') as HTMLElement
    expect(within(aside).getAllByRole('link', { name: 'Dashboard' })[0]).toHaveAttribute('aria-current', 'page')
    expect(within(document.querySelector('aside nav[aria-label="Dashboard"]') as HTMLElement).getByRole('link', { name: 'Attention Center' })).toHaveAttribute('aria-current', 'page')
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
