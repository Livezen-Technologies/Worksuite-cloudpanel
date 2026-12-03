import { describe, it, expect } from 'vitest'
import { ADMIN_NAV, ADMIN_SECTIONS, RAIL_GROUPS, SHELL_SECTIONS, currentItem, railDividerCss } from '../pages/admin/AdminLayout'

const rail = SHELL_SECTIONS.flatMap((s) => s.items)
const pages = (id: string) => rail.find((r) => r.id === id)!.children!

describe('admin on the shared layout', () => {
  it('keeps every admin page, in order, one rail entry per section', () => {
    expect(rail.map((r) => r.label)).toEqual(ADMIN_SECTIONS.map((s) => s.label))
    for (const r of rail) expect(r.icon, r.label).toBeTruthy()
    expect(rail.flatMap((r) => r.children ?? []).filter((c) => !c.heading).map((c) => c.href)).toEqual(ADMIN_NAV.map((n) => n.to))
    const ids = [...rail, ...rail.flatMap((r) => r.children ?? [])].map((r) => r.id)
    expect(new Set(ids).size).toBe(ids.length)
  })

  it('groups the rail into labelled sections (owner 2026-12-02)', () => {
    expect(SHELL_SECTIONS.map((s) => [s.label, s.items.map((i) => i.label)])).toEqual([
      ['Overview', ['Dashboard']],
      ['Infrastructure', ['Deploy', 'Resources', 'Hosting']],
      ['Operations & security', ['Security', 'Operations', 'Approvals']],
      ['Business', ['Finance', 'Customers', 'Store']],
      ['Administration', ['Settings']],
    ])
    expect(SHELL_SECTIONS.map((s) => s.label)).toEqual([...RAIL_GROUPS])
  })

  it('has the Attention Center under Dashboard, not on the rail', () => {
    expect(rail.map((r) => r.id)).not.toContain('attention')
    expect(rail.map((r) => r.label)).not.toContain('Attention')
    const dash = pages('dashboard')
    expect(dash.map((c) => c.label).slice(0, 7)).toEqual(['Overview', 'Overview', 'Attention Center', 'Monitoring', 'Monitoring', 'Uptime', 'AI DevOps'])
    expect(dash.find((c) => c.label === 'Attention Center')!.href).toBe('/admin/attention')
    // Every Attention page keeps its URL and is still in the menu.
    for (const p of ['/admin/attention', '/admin/attention/cases', '/admin/attention/mine', '/admin/attention/critical', '/admin/attention/infrastructure',
      '/admin/attention/deployments', '/admin/attention/security', '/admin/attention/hosting', '/admin/attention/finance', '/admin/attention/rules',
      '/admin/attention/activity', '/admin/attention/settings']) expect(dash.some((c) => c.href === p), p).toBe(true)
  })

  it('puts small headings in the section menus; pages of a group are listed together', () => {
    const headings = (id: string) => pages(id).filter((c) => c.heading).map((c) => c.label)
    expect(headings('dashboard')).toEqual(['Overview', 'Monitoring', 'Attention cases', 'Attention setup'])
    expect(headings('deploy')).toEqual(['Applications', 'Containers'])
    expect(headings('resources')).toEqual(['Compute', 'Data & storage', 'Networking'])
    expect(headings('hosting')).toEqual(['Domains', 'Sites & mail', 'Sales & partners'])
    expect(headings('finance')).toEqual(['Overview', 'Billing', 'Setup'])
    expect(headings('customers')).toEqual(['Customers', 'Directory'])
    expect(headings('settings')).toEqual(['People & access', 'Panel'])
    for (const id of ['security', 'operations', 'approvals']) expect(headings(id), id).toEqual([])
    for (const s of ADMIN_SECTIONS) {
      const groups = s.items.map((i) => i.group)
      expect(groups.every((g) => g) || groups.every((g) => !g), s.id).toBe(true)
      const runs = groups.filter((g, i) => g !== groups[i - 1])
      expect(new Set(runs).size, s.id).toBe(runs.length)
    }
    for (const h of rail.flatMap((r) => r.children ?? []).filter((c) => c.heading)) expect(h.href).toBeUndefined()
  })

  it('lights the longest matching item; `end` items only match exactly', () => {
    expect(currentItem('/admin')).toEqual({ section: 0, to: '/admin' })
    expect(currentItem('/admin/applications/42')).toEqual({ section: 1, to: '/admin/applications' })
    expect(currentItem('/admin/finance/invoices')).toEqual({ section: 7, to: '/admin/finance/invoices' })
    expect(currentItem('/admin/customers/companies')).toEqual({ section: 8, to: '/admin/customers/companies' })
    expect(currentItem('/admin/customers/123')).toEqual({ section: 8, to: undefined })
  })

  it('lights Dashboard and the Attention Center item on Attention pages', () => {
    expect(currentItem('/admin/attention')).toEqual({ section: 0, to: '/admin/attention' })
    expect(currentItem('/admin/attention/cases/c1')).toEqual({ section: 0, to: '/admin/attention/cases' })
    expect(currentItem('/admin/attention/rules')).toEqual({ section: 0, to: '/admin/attention/rules' })
    expect(currentItem('/admin/attention/unknown')).toEqual({ section: 0, to: undefined })
  })

  it('draws rail dividers above the first entry of each group', () => {
    const css = railDividerCss()
    for (const href of ['/admin/applications', '/admin/firewall', '/admin/finance']) expect(css).toContain(`a[href="${href}"]`)
    expect(css).not.toContain('a[href="/admin"]')
    expect(css).toContain('var(--ws-color-border)')
  })
})
