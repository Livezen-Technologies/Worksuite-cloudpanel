/** Both layouts sit in the shared WorkSuite frame (@worksuite/admin-shell) with the app's own navigation. */
import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter } from 'react-router'
import indexHtml from '../../index.html?raw'
import favicon from '../../public/favicon.svg?raw'
import panelIcon from '@worksuite/admin-shell/assets/app-icons/panel.svg?raw'
import { ToastProvider } from '../components/Toasts'
import { JobsProvider } from '../api/jobs'
import { tokenStore } from '../api/client'
import { AuthProvider } from '../lib/auth'
import { AppRoutes } from '../App'
import { ADMIN_SECTIONS, PANEL_SECTIONS, activeSectionIndex, allLinks, currentHref } from '../shell/nav'
import { LAUNCHER_OPTIONS } from '../shell/AppShell'

function json(body: unknown) { return new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } }) }
const page = (rows: unknown[]) => ({ data: rows, meta: { page: 1, per_page: 100, total: rows.length } })

let role = 'admin'
beforeEach(() => {
  vi.stubGlobal('fetch', vi.fn(async (url: string) => {
    if (url.includes('account.worksuitecloud.com')) throw new Error('offline')
    if (/\/me(\?|$)/.test(url)) return json({ data: { user: { id: 'u1', name: 'Alex Admin', email: 'alex@example.com' }, organization: { id: 'o1', name: 'Acme' }, role, permissions: [] } })
    if (url.includes('/alerts')) return json(page([{ id: 'al1', title: 'Disk almost full', message: 'web-1 / at 93%', status: 'active', acknowledged_at: null, created_at: new Date().toISOString() }]))
    if (url.includes('/app/incidents')) return json(page([{ id: 'in1', title: 'shop.example.com is down', message: 'HTTP 502', status: 'open', started_at: new Date().toISOString() }]))
    if (/\/(dashboard|app\/billing)(\?|$)/.test(url)) return json({ data: {} })
    return json(page([]))
  }))
  tokenStore.set('test-token')
})

const renderAt = (path: string) => render(
  <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
    <ToastProvider><JobsProvider><MemoryRouter initialEntries={[path]}><AuthProvider><AppRoutes /></AuthProvider></MemoryRouter></JobsProvider></ToastProvider>
  </QueryClientProvider>)

const hrefs = (sections: typeof ADMIN_SECTIONS) => allLinks(sections).map((l) => l.href)

describe('navigation', () => {
  it('keeps every page of the old admin sidebar, in the same order', () => {
    expect(ADMIN_SECTIONS.map((s) => s.label)).toEqual(['Dashboard', 'Deploy', 'Resources', 'Hosting', 'Operations', 'Settings'])
    expect(hrefs(ADMIN_SECTIONS)).toEqual([
      '/admin', '/admin/monitoring',
      '/admin/applications', '/admin/catalog', '/admin/compose', '/admin/containers', '/admin/images',
      '/admin/servers', '/admin/databases', '/admin/volumes', '/admin/networks',
      '/admin/domains', '/admin/firewall', '/admin/packages', '/admin/customers',
      '/admin/backups', '/admin/logs', '/admin/automation',
      '/admin/users', '/admin/settings', '/admin/account',
    ])
  })

  it('keeps every page of the old customer panel sidebar, in the same order', () => {
    expect(allLinks(PANEL_SECTIONS).map((l) => [l.label, l.href])).toEqual([
      ['My apps', '/app'], ['Host an app', '/app/host'], ['Domains', '/app/domains'],
      ['Backups', '/app/backups'], ['Billing', '/app/billing'], ['Account', '/app/account'],
    ])
  })

  it('lights the most specific link, and the area roots only exactly', () => {
    expect(currentHref(ADMIN_SECTIONS, '/admin')).toBe('/admin')
    expect(currentHref(ADMIN_SECTIONS, '/admin/servers/abc')).toBe('/admin/servers')
    expect(currentHref(ADMIN_SECTIONS, '/admin/applications/a1')).toBe('/admin/applications')
    expect(activeSectionIndex(ADMIN_SECTIONS, currentHref(ADMIN_SECTIONS, '/admin/firewall'))).toBe(3)
    expect(currentHref(PANEL_SECTIONS, '/app/')).toBe('/app')
    expect(currentHref(PANEL_SECTIONS, '/app/billing')).toBe('/app/billing')
  })

  it('identifies itself to the launcher as "panel"', () => {
    expect(LAUNCHER_OPTIONS.selfId).toBe('panel')
  })
})

describe('WorkSuite frame', () => {
  it('renders the staff admin with the Admin badge, rail, launcher, alerts bell and profile menu', async () => {
    role = 'admin'
    renderAt('/admin/servers')
    expect(await screen.findByRole('link', { name: 'CloudPanel Admin home' })).toBeInTheDocument()
    expect(screen.getByText('Admin')).toBeInTheDocument()
    expect(screen.getAllByText('PANEL')[0]).toBeInTheDocument()
    const rail = screen.getAllByRole('navigation', { name: 'CloudPanel Admin sections' })[0]
    for (const s of ADMIN_SECTIONS) expect(within(rail).getByText(s.label)).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Apps' })).toBeInTheDocument()
    expect(await screen.findByRole('button', { name: 'Notifications, 1 unread' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Search (Ctrl K)' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: /Switch to (dark|light) mode/ })).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Install an application' })).toHaveAttribute('href', '/admin/catalog')

    await userEvent.click(screen.getByRole('button', { name: /Alex Admin/ }))
    const menu = screen.getByRole('menu', { name: 'Account' })
    expect(within(menu).getByRole('menuitem', { name: 'Account' })).toHaveAttribute('href', '/admin/account')
    expect(within(menu).getByRole('menuitem', { name: 'Settings' })).toHaveAttribute('href', '/admin/settings')
    expect(within(menu).getByRole('menuitem', { name: 'Sign out' })).toBeInTheDocument()
  })

  it('renders the customer panel with the Console badge and its incidents in the bell', async () => {
    role = 'owner'
    renderAt('/app')
    expect(await screen.findByRole('link', { name: 'CloudPanel Console home' })).toBeInTheDocument()
    expect(screen.getByText('Console')).toBeInTheDocument()
    const rail = screen.getAllByRole('navigation', { name: 'My Cloud sections' })[0]
    for (const s of PANEL_SECTIONS) expect(within(rail).getByText(s.label)).toBeInTheDocument()
    expect(await screen.findByRole('button', { name: 'Notifications, 1 unread' })).toBeInTheDocument()
    expect(screen.getByRole('search')).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: /Alex Admin/ }))
    expect(within(screen.getByRole('menu', { name: 'Account' })).getByRole('menuitem', { name: 'Account' })).toHaveAttribute('href', '/app/account')
  })

  it('still sends a signed-out visitor to the sign-in page', async () => {
    tokenStore.clear()
    renderAt('/admin')
    expect(await screen.findByRole('heading', { level: 1 })).toBeInTheDocument()
    expect(screen.queryByRole('link', { name: 'CloudPanel Admin home' })).not.toBeInTheDocument()
  })
})

describe('app icon and title', () => {
  it('uses the WorkSuite "panel" launcher icon as the favicon and "CloudPanel" as the title', () => {
    expect(indexHtml).toContain('<title>CloudPanel</title>')
    expect(indexHtml).toMatch(/<link rel="icon" type="image\/svg\+xml" href="\/favicon\.svg"/)
    expect(panelIcon).toContain('<svg')
    expect(favicon).toBe(panelIcon)
  })
})
