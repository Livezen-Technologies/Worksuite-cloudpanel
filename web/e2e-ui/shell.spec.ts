import { expect, test, type Page } from '@playwright/test'
import AxeBuilder from '@axe-core/playwright'

const ME = {
  user: { id: 'u1', name: 'Ada Perera', email: 'ada@example.com' },
  organization: { id: 'org-1', name: 'Flxware' },
  organizations: [{ id: 'org-1', name: 'Flxware', role: 'owner' }],
  role: 'owner', permissions: [],
}
const STAFF = { ...ME, role: 'admin', organizations: [{ id: 'org-1', name: 'Flxware', role: 'admin' }], permissions: ['*'] }
const BILLING = {
  plan: { code: 'small', name: 'Small', limits: { apps: 4, ram_mb: 4096 } }, subscription_status: 'active',
  renews_at: '2026-12-31T00:00:00Z', limits: { apps: 4, ram_mb: 4096, storage_gb: 40, bandwidth_gb: 500 },
  usage: { apps: 3, ram_mb: 2048, storage_gb: 10, bandwidth_gb: 20 }, usage_pct: {}, invoices: [],
}

/** Every API call is mocked: /me signs the session in, /app/billing feeds the billing card, the rest is empty. */
async function mockApi(page: Page, me: object) {
  await page.addInitScript(() => { try { localStorage.setItem('dmp.token', 'e2e-token') } catch { /* none */ } })
  await page.route('**/api/v1/**', (route) => {
    const url = new URL(route.request().url())
    const p = url.pathname.replace(/^.*\/api\/v1/, '')
    const data = p === '/me' ? me : p === '/app/billing' ? BILLING : []
    return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data, meta: { total: 0 } }) })
  })
}

async function axe(page: Page) {
  const r = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze()
  expect(r.violations.map((v) => `${v.id}: ${v.nodes.map((n) => n.target.join(' ')).join(', ')}`)).toEqual([])
}

// Below 1024 px the rail and section menu are a drawer behind the bar's menu button.
const isPhone = (page: Page) => (page.viewportSize()?.width ?? 0) < 1024

test.describe('customer portal (Console)', () => {
  test.beforeEach(async ({ page }) => { await mockApi(page, ME) })

  test('the shell renders with the billing card from GET /app/billing', async ({ page }) => {
    await page.goto('/app/domains')
    await expect(page.getByText('Console', { exact: true }).first()).toBeVisible()
    if (isPhone(page)) await page.getByRole('button', { name: 'Toggle sidebar' }).first().click()
    // The drawer and the desktop menu are both in the DOM; check the copy on screen.
    const card = page.getByRole('link', { name: 'Manage plan' }).filter({ visible: true })
    await expect(card).toBeVisible()
    await expect(card).toHaveAttribute('href', '/app/billing')
    await expect(page.getByText('3 of 4 apps').filter({ visible: true })).toBeVisible()
    const noScroll = await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1)
    expect(noScroll).toBe(true)
  })

  test('navigation journey: a section page, then Settings at the foot of the rail', async ({ page }) => {
    await page.goto('/app/domains')
    if (isPhone(page)) await page.getByRole('button', { name: 'Toggle sidebar' }).first().click()
    await page.getByRole('link', { name: 'Settings' }).filter({ visible: true }).first().click()
    await expect(page).toHaveURL(/\/app\/account$/)
  })

  for (const scheme of ['light', 'dark'] as const) {
    test(`WCAG 2.2 AA (${scheme})`, async ({ page }) => {
      await page.emulateMedia({ colorScheme: scheme })
      await page.goto('/app/domains')
      await expect(page.getByText('Console', { exact: true }).first()).toBeVisible()
      await axe(page)
    })
  }

  test('WCAG 2.2 AA (Arabic, RTL)', async ({ page }) => {
    await page.goto('/app/domains')
    await page.evaluate(() => { document.documentElement.dir = 'rtl'; document.documentElement.lang = 'ar' })
    await expect(page.getByText('Console', { exact: true }).first()).toBeVisible()
    await axe(page)
  })
})

test.describe('staff console (Admin)', () => {
  test('no billing card for staff', async ({ page }) => {
    await mockApi(page, STAFF)
    await page.goto('/admin/applications')
    await expect(page.getByText('Admin', { exact: true }).first()).toBeVisible()
    await expect(page.getByRole('link', { name: 'Manage plan' })).toHaveCount(0)
  })
})
