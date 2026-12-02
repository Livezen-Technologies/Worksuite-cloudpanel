import { describe, it, expect } from 'vitest'
import { ADMIN_NAV, ADMIN_SECTIONS, SHELL_SECTIONS, currentItem } from '../pages/admin/AdminLayout'

describe('admin on the shared layout', () => {
  it('keeps every admin page, in order, one rail entry per section', () => {
    const rail = SHELL_SECTIONS.flatMap((s) => s.items)
    expect(rail.map((r) => r.label)).toEqual(ADMIN_SECTIONS.map((s) => s.label))
    for (const r of rail) expect(r.icon, r.label).toBeTruthy()
    expect(rail.flatMap((r) => r.children ?? []).map((c) => c.href)).toEqual(ADMIN_NAV.map((n) => n.to))
    const ids = [...rail, ...rail.flatMap((r) => r.children ?? [])].map((r) => r.id)
    expect(new Set(ids).size).toBe(ids.length)
  })
  it('lights the longest matching item; `end` items only match exactly', () => {
    expect(currentItem('/admin')).toEqual({ section: 0, to: '/admin' })
    expect(currentItem('/admin/applications/42')).toEqual({ section: 1, to: '/admin/applications' })
    expect(currentItem('/admin/finance/invoices')).toEqual({ section: 8, to: '/admin/finance/invoices' })
    expect(currentItem('/admin/customers/companies')).toEqual({ section: 9, to: '/admin/customers/companies' })
    expect(currentItem('/admin/customers/123')).toEqual({ section: 9, to: undefined })
  })
})
