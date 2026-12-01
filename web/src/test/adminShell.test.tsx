/** The WorkSuite admin shell (@worksuite/admin-shell): sections, active section, the frame, and OneAuth return paths. */
import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { ICON_PATHS } from '@worksuite/admin-shell'
import { activeItem, activeSection, toShellSections, LAUNCHER_ID } from '../components/Shell'
import { ADMIN_SECTIONS, AdminLayout } from '../pages/admin/AdminLayout'
import { PANEL_SECTIONS, PanelLayout } from '../pages/app/PanelLayout'
import { codeChallenge, configureOneAuth, localPath, oneAuth } from '../lib/worksuite'
import { AuthProvider } from '../lib/auth'

describe('WorkSuite admin shell', () => {
  beforeEach(() => {
    // Launcher feed and API calls answer nothing useful in tests; the shell falls back.
    vi.stubGlobal('fetch', vi.fn(async () => new Response('{}', { status: 404 })))
  })

  it('maps every admin and console section to rail entries with shell icons', () => {
    for (const s of toShellSections([...ADMIN_SECTIONS, ...PANEL_SECTIONS])) {
      expect(ICON_PATHS[s.icon], `${s.label}: ${s.icon}`).toBeTruthy()
      expect(s.rows.length).toBeGreaterThan(0)
    }
    expect(toShellSections(ADMIN_SECTIONS)[0]).toMatchObject({ label: 'Home', title: 'Dashboard' })
  })

  it('keeps counts and drops empty badges', () => {
    const [s] = toShellSections([{ id: 'x', label: 'X', icon: 'dashboard', items: [{ label: 'A', to: '/a', badge: 0 }, { label: 'B', to: '/b', badge: 3 }] }])
    expect(s.rows[0]).not.toHaveProperty('badge')
    expect(s.rows[1]).toMatchObject({ badge: 3 })
  })

  it('picks the longest matching item and its section', () => {
    const items = ADMIN_SECTIONS.flatMap((s) => s.items)
    expect(activeItem(items, '/admin')?.to).toBe('/admin')
    expect(activeItem(items, '/admin/applications/123')?.to).toBe('/admin/applications')
    expect(activeSection(ADMIN_SECTIONS, '/admin/servers/1')).toBe(2)
    expect(activeSection(PANEL_SECTIONS, '/app/host')).toBe(0)
    expect(activeSection(PANEL_SECTIONS, '/app/billing')).toBe(3)
  })

  it.each([
    ['/admin', <AdminLayout />, 'Admin', 'WorkSuite CloudPanel Admin home'],
    ['/app', <PanelLayout />, 'Console', 'WorkSuite CloudPanel Console home'],
  ])('draws the frame at %s with its badge, product tag, launcher and theme button', async (path, layout, badge, home) => {
    const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
    render(
      <QueryClientProvider client={qc}>
        <AuthProvider>
          <MemoryRouter initialEntries={[path]}>
            <Routes><Route path={path} element={layout}><Route index element={<p>page body</p>} /></Route></Routes>
          </MemoryRouter>
        </AuthProvider>
      </QueryClientProvider>,
    )
    expect(screen.getByRole('link', { name: home })).toBeInTheDocument()
    expect(screen.getByText(badge)).toBeInTheDocument()
    expect(screen.getByText('CLOUDPANEL')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Apps' })).toBeInTheDocument()
    expect(screen.getByLabelText('Go to a screen')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: /Switch to (light|dark) mode/ })).toBeInTheDocument()
    expect(screen.getByText('page body')).toBeInTheDocument()
    expect(LAUNCHER_ID).toBe('panel')
  })
})

describe('OneAuth browser client', () => {
  it('only returns to same-origin paths after sign-in', () => {
    expect(localPath(window.location.origin + '/admin/servers?x=1', '/')).toBe('/admin/servers?x=1')
    expect(localPath('https://evil.example/admin', '/admin')).toBe('/admin')
    expect(localPath('/auth/callback?code=1', '/app')).toBe('/app')
    expect(localPath(undefined, '/app')).toBe('/app')
  })

  it('computes the RFC 7636 S256 challenge', async () => {
    expect(await codeChallenge('dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk')).toBe('E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM')
  })

  it('is available only once the API names its client', () => {
    configureOneAuth(null)
    expect(oneAuth()).toBeNull()
    configureOneAuth({ issuer: 'https://auth.worksuitecloud.com/t/worksuite/', client_id: 'cloudpanel-web', audience: 'cloudpanel' })
    expect(oneAuth()).not.toBeNull()
    configureOneAuth(null)
  })
})
