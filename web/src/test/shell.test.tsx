/** Both layouts sit in the shared WorkSuite frame (@worksuite/admin-shell ShellFrame): AdminShell and PortalShell. */
import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter } from 'react-router'
import favicon from '../../public/favicon.svg?raw'
import panelIcon from '@worksuite/admin-shell/assets/app-icons/panel.svg?raw'
import { launcherIconSvg } from '@worksuite/admin-shell'
import { ToastProvider } from '../components/Toasts'
import { JobsProvider } from '../api/jobs'
import { tokenStore } from '../api/client'
import { AuthProvider } from '../lib/auth'
import { AppRoutes } from '../App'
import { PANEL_NAV, PANEL_SECTIONS, SHELL_PANEL_SECTIONS, currentPanelItem } from '../pages/app/PanelLayout'
import { incidentNotifications } from '../components/PortalShell'

function json(body: unknown) { return new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } }) }
const page = (rows: unknown[]) => ({ data: rows, meta: { page: 1, per_page: 100, total: rows.length } })

let role = 'super_admin'
beforeEach(() => {
  vi.stubGlobal('fetch', vi.fn(async (url: string) => {
    if (url.includes('account.worksuitecloud.com')) throw new Error('offline')
    if (/\/me(\?|$)/.test(url)) return json({ data: { user: { id: 'u1', name: 'Alex Admin', email: 'alex@example.com', email_verified_at: '2026-01-01T00:00:00Z' }, organization: { id: 'o1', name: 'Acme' }, organizations: [{ id: 'o1', name: 'Acme', role }], role, permissions: [] } })
    if (url.includes('/app/incidents')) return json(page([
      { id: 'in1', title: 'Site down', resource: 'shop.example.com', message: 'HTTP 502', status: 'open', started_at: new Date().toISOString(), resolved_at: null },
      { id: 'in2', title: 'Slow responses', message: null, status: 'resolved', started_at: new Date().toISOString(), resolved_at: new Date().toISOString() },
    ]))
    if (/\/(dashboard|app\/billing|app\/mail)(\?|$)/.test(url)) return json({ data: {} })
    return json(page([]))
  }))
  tokenStore.set('test-token')
})

const renderAt = (path: string) => render(
  <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
    <ToastProvider><JobsProvider><MemoryRouter initialEntries={[path]}><AuthProvider><AppRoutes /></AuthProvider></MemoryRouter></JobsProvider></ToastProvider>
  </QueryClientProvider>)

describe('customer portal navigation on the shared layout', () => {
  it('keeps every portal page, in order, one rail entry per section', () => {
    expect(SHELL_PANEL_SECTIONS.map((s) => s.label)).toEqual(PANEL_SECTIONS.map((s) => s.label))
    expect(SHELL_PANEL_SECTIONS.flatMap((s) => s.rows.map((r) => ('href' in r ? r.href : '')))).toEqual(PANEL_NAV.map((n) => n.to))
  })

  it('lights the longest matching item; /app only exactly; the new-site wizard under Manage', () => {
    expect(currentPanelItem('/app')).toEqual({ section: 0, to: '/app' })
    expect(currentPanelItem('/app/apps/42')).toEqual({ section: 1, to: '/app/apps' })
    expect(currentPanelItem('/app/billing')).toEqual({ section: 3, to: '/app/billing' })
    expect(currentPanelItem('/app/new-site')).toEqual({ section: 1, to: undefined })
    expect(currentPanelItem('/app/somewhere')).toEqual({ section: 0, to: undefined })
  })

  it('turns open incidents into unread bell items and resolved ones into read items', () => {
    const items = incidentNotifications([
      { id: 1, title: 'Site down', resource: 'shop.example.com', status: 'open', resolved_at: null },
      { id: 2, title: 'Slow', status: 'resolved', resolved_at: '2026-12-01T10:00:00Z' },
    ])
    expect(items.map((n) => [n.title, n.read])).toEqual([['Site down · shop.example.com', false], ['Slow', true]])
  })
})

describe('WorkSuite frame', () => {
  it('renders the staff admin in AdminShell', async () => {
    role = 'super_admin'
    renderAt('/admin/servers')
    expect(await screen.findByRole('link', { name: 'WorkSuite CloudPanel Admin home' })).toBeInTheDocument()
    expect(screen.getAllByRole('navigation', { name: 'CloudPanel areas' }).length).toBeGreaterThan(0)
    expect(screen.getByRole('button', { name: 'Apps' })).toBeInTheDocument()
  })

  it('renders the customer portal in the same frame, with its incidents bell and its own profile menu', async () => {
    role = 'owner'
    renderAt('/app')
    expect(await screen.findByRole('link', { name: 'WorkSuite CloudPanel home' })).toHaveAttribute('href', '/app')
    expect(screen.getByText('Console')).toBeInTheDocument()
    const rail = screen.getAllByRole('navigation', { name: 'My Cloud areas' })[0]
    for (const s of PANEL_SECTIONS) expect(within(rail).getByText(s.label)).toBeInTheDocument()
    expect(await screen.findByRole('button', { name: 'Notifications, 1 unread' })).toBeInTheDocument()
    expect(screen.getAllByRole('button', { name: 'Search (Ctrl K)' }).length).toBeGreaterThan(0)
    // Staff-only and admin-only bar items stay out of the portal; the theme is a choice in the profile menu.
    expect(screen.queryByRole('button', { name: 'Apps' })).toBeNull()
    expect(screen.queryByRole('link', { name: 'Install an application' })).toBeNull()
    expect(screen.queryByRole('button', { name: /Switch to (dark|light)/ })).toBeNull()

    await userEvent.click(screen.getByRole('button', { expanded: false, name: /Alex Admin/ }))
    expect(screen.getByRole('menuitem', { name: /My Account/ })).toHaveAttribute('href', '/app/account')
    expect(screen.getByRole('menuitemradio', { name: 'Dark' })).toBeInTheDocument()
  })

  it('still sends a signed-out visitor to the sign-in page', async () => {
    tokenStore.clear()
    renderAt('/app')
    expect(await screen.findByRole('heading', { level: 1 })).toBeInTheDocument()
    expect(screen.queryByRole('link', { name: 'WorkSuite CloudPanel home' })).not.toBeInTheDocument()
  })
})

describe('app icon', () => {
  it('uses the WorkSuite "panel" launcher tile as the favicon', () => {
    expect(panelIcon).toContain('<svg')
    expect(favicon).toBe(panelIcon)
    expect(launcherIconSvg('panel')?.trim()).toBe(panelIcon.trim())
  })
})
