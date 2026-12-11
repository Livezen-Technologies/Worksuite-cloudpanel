import AxeBuilder from '@axe-core/playwright'
import { expect, test, type Page } from '@playwright/test'

/**
 * WorkSuite UI 0.7.7 (owner 2026-12-10): every dashboard full width and responsive. The customer portal and the staff
 * console fill the window beside the rail at every width (no content max width), the padding is 16 / 24 / 32 px, the
 * page never scrolls sideways, and axe passes. Screenshots go to the test's output folder for review.
 */
const widths = [375, 412, 768, 834, 1280, 1440, 1920, 2560]
const padFor = (w: number) => (w >= 1920 ? 32 : w >= 640 ? 24 : 16)

const ME = {
  user: { id: 'u1', name: 'Ada Perera', email: 'ada@example.com', email_verified_at: '2026-01-01T00:00:00Z' },
  organization: { id: 'org-1', name: 'Flxware' },
  organizations: [{ id: 'org-1', name: 'Flxware', role: 'owner' }],
  role: 'owner', permissions: [],
}
const STAFF = { ...ME, role: 'admin', organizations: [{ id: 'org-1', name: 'Flxware', role: 'admin' }], permissions: ['*'] }
const BILLING = { plan: { code: 'small', name: 'Small' }, subscription_status: 'active', renews_at: '2026-12-31T00:00:00Z', limits: { apps: 4, ram_mb: 4096 }, usage: { apps: 3, ram_mb: 2048 }, invoices: [] }

async function mockApi(page: Page, me: object) {
  await page.route('https://account.worksuitecloud.com/**', (route) => route.fulfill({ status: 200, contentType: 'application/json', body: '{"apps":[]}', headers: { 'Access-Control-Allow-Origin': '*' } }))
  await page.addInitScript(() => { try { localStorage.setItem('dmp.token', 'e2e-token') } catch { /* none */ } })
  await page.route('**/api/v1/**', (route) => {
    const p = new URL(route.request().url()).pathname.replace(/^.*\/api\/v1/, '')
    if (p === '/app/worksuite/apps') return route.fulfill({ status: 200, contentType: 'application/json', body: '{"status":"ok","apps":[]}' })
    const data = p === '/me' ? me : p === '/app/billing' ? BILLING : []
    return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data, meta: { total: 0 } }) })
  })
}

test.describe('full width', () => {
  test.beforeEach(({}, info) => test.skip(info.project.name !== 'desktop', 'one project sets every viewport itself'))
  for (const [who, me, path] of [['customer', ME, '/app/domains'], ['staff', STAFF, '/admin/applications']] as const) {
    for (const mode of ['light', 'dark'] as const) {
      test(`${who} ${path} fills the window at every width (${mode})`, async ({ page }) => {
        test.setTimeout(120_000)
        await mockApi(page, me)
        await page.emulateMedia({ colorScheme: mode })
        for (const w of widths) {
          await page.setViewportSize({ width: w, height: 900 })
          await page.goto(path)
          await expect(page.locator('#ws-main')).toBeVisible()
          const m = await page.evaluate(() => {
            const main = document.getElementById('ws-main')!
            const nav = document.querySelector<HTMLElement>('aside[data-shell=nav]')
            return {
              doc: document.documentElement.scrollWidth,
              view: document.documentElement.clientWidth,
              main: main.getBoundingClientRect().width,
              nav: nav && getComputedStyle(nav).display !== 'none' ? nav.getBoundingClientRect().width : 0,
              pad: parseFloat(getComputedStyle(main).paddingInlineStart),
              width: main.dataset.width,
            }
          })
          expect(m.doc, `no sideways scroll at ${w}px`).toBeLessThanOrEqual(m.view)
          expect(m.width).toBe('full')
          expect(Math.abs(m.main + m.nav - m.view), `fills the width at ${w}px`).toBeLessThanOrEqual(2)
          expect(m.pad).toBe(padFor(w))
          await page.screenshot({ path: test.info().outputPath(`full-width-${who}-${w}-${mode}.png`) })
        }
        await page.setViewportSize({ width: 1920, height: 900 })
        const r = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze()
        expect(r.violations.map((v) => `${v.id}: ${v.nodes[0]?.target.join(' ')}`)).toEqual([])
      })
    }
  }
})
