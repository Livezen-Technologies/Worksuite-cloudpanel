/** WorkSuite UI integration: the shared sidebar's JSON, active item, and OneAuth return paths. */
import { describe, it, expect } from 'vitest'
import { activeItem, toWsSections } from '../components/Shell'
import { ADMIN_SECTIONS } from '../pages/admin/AdminLayout'
import { PANEL_NAV } from '../pages/app/PanelLayout'
import { localPath } from '../lib/worksuite'

// navIcons names in Worksuite-UI packages/icons/src/index.tsx that this panel uses.
const NAV_ICONS = new Set(['Activity', 'Archive', 'Boxes', 'Clock', 'CreditCard', 'Database', 'FileText', 'Files', 'Globe', 'Handshake',
  'HardDrive', 'LayoutDashboard', 'ListTree', 'Package', 'Plug', 'Server', 'Settings', 'ShieldCheck', 'Store', 'Tag', 'Upload', 'User', 'Users'])

describe('WorkSuite shell', () => {
  it('maps every admin and panel item to a shared sidebar entry with a known icon', () => {
    const ws = toWsSections([...ADMIN_SECTIONS, { id: 'panel', items: PANEL_NAV }])
    for (const s of ws) for (const it of s.items) {
      expect(it.href).toBe(it.id)
      expect(NAV_ICONS.has(String(it.icon)), `${it.label}: ${it.icon}`).toBe(true)
    }
    expect(ws[0]).toMatchObject({ id: 'dashboard', label: 'Dashboard' })
  })

  it('omits empty badges and keeps counts', () => {
    const [s] = toWsSections([{ id: 'x', items: [{ label: 'A', to: '/a', badge: 0 }, { label: 'B', to: '/b', badge: 3 }] }])
    expect(s.items[0]).not.toHaveProperty('badge')
    expect(s.items[1].badge).toBe(3)
  })

  it('picks the longest matching item as active', () => {
    const items = ADMIN_SECTIONS.flatMap((s) => s.items)
    expect(activeItem(items, '/admin')?.to).toBe('/admin')
    expect(activeItem(items, '/admin/applications/123')?.to).toBe('/admin/applications')
    expect(activeItem(PANEL_NAV, '/app/domains')?.to).toBe('/app/domains')
  })

  it('only returns to same-origin paths after OneAuth sign-in', () => {
    expect(localPath(window.location.origin + '/admin/servers?x=1', '/')).toBe('/admin/servers?x=1')
    expect(localPath('https://evil.example/admin', '/admin')).toBe('/admin')
    expect(localPath('/auth/callback?code=1', '/app')).toBe('/app')
    expect(localPath(undefined, '/app')).toBe('/app')
  })
})
