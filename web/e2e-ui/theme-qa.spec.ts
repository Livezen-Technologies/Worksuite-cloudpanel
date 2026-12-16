import { expect, test, type Page } from '@playwright/test'

/**
 * Theme & animation QA sheet (owner 2026-12-16, TH-001…TH-008): the launcher stays on screen on a phone (TH-004),
 * staff list pages do not jump while data arrives (TH-006, CLS < 0.1), and form-field edges are visible (TH-007).
 * Set QA_SHOTS=<dir> to also save light/dark screenshots at the current viewport.
 */
const STAFF = {
  user: { id: 'u1', name: 'Ada Perera', email: 'ada@example.com' },
  organization: { id: 'org-1', name: 'Flxware' },
  organizations: [{ id: 'org-1', name: 'Flxware', role: 'admin' }], role: 'admin', permissions: ['*'],
}
/** Fifteen launcher tiles, as the QA sheet saw them. */
const FEED = { apps: ['CloudPanel', 'Cloud Admin', 'SMTP', 'Desk', 'IoT', 'Developer', 'AI Studio', 'Download Center', 'Licenses', 'Finance', 'Mail', 'SMS', 'Domain', 'API Manager', 'OneAuth']
  .map((name) => ({ id: name.toLowerCase().replace(/\s+/g, '-'), name, url: `https://${name.toLowerCase().replace(/\s+/g, '')}.worksuitecloud.com/`, group: 'Apps' })) }

const now = '2026-12-16T08:00:00Z'
const rows = (n: number, f: (i: number) => object) => Array.from({ length: n }, (_, i) => f(i))
const DATA: Record<string, unknown> = {
  '/applications': rows(12, (i) => ({ id: `a${i}`, name: `app-${i}`, status: i % 3 ? 'running' : 'stopped', image: 'nginx:1.27', server_name: 'panel-01', updated_at: now, created_at: now })),
  '/volumes': rows(12, (i) => ({ id: `v${i}`, name: `vol-${i}`, driver: 'local', size_bytes: 1e9 * i, server_name: 'panel-01', created_at: now })),
  '/images': rows(12, (i) => ({ id: `i${i}`, repository: `repo/img-${i}`, tag: 'latest', size_bytes: 2e8, server_name: 'panel-01', created_at: now })),
  '/containers': rows(12, (i) => ({ id: `c${i}`, name: `ctr-${i}`, image: 'nginx:1.27', status: i % 4 ? 'running' : 'exited', state: 'running', server_name: 'panel-01', created_at: now })),
  '/builds/usage': { builds: 14, minutes_used: 32, average_seconds: 140, cache_hit_rate: 0.6, stacks: { node: 9, php: 5 }, limits: { build_minutes: 500, timeout_minutes: 30 } },
  '/dashboard': { kpis: { servers_total: 6, servers_online: 5, containers_running: 40, containers_total: 44, cpu_pct: 31, ram_pct: 58, disk_pct: 47, deployments_24h: 9, jobs_pending: 2, alerts_open: 3 },
    series: { cpu: [20, 30, 25, 40, 31], ram: [50, 55, 52, 60, 58] }, alerts: [], deployments: [], top: [] },
  '/alerts': rows(3, (i) => ({ id: `al${i}`, title: `Disk ${80 + i}% on panel-01`, severity: 'warning', status: 'open', created_at: now })),
}

async function mockApi(page: Page, delay = 600) {
  await page.route('https://account.worksuitecloud.com/**', (route) => route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(FEED), headers: { 'Access-Control-Allow-Origin': '*' } }))
  await page.addInitScript(() => { try { localStorage.setItem('dmp.token', 'e2e-token') } catch { /* none */ } })
  await page.route('**/api/v1/**', async (route) => {
    const p = new URL(route.request().url()).pathname.replace(/^.*\/api\/v1/, '')
    if (p === '/me') return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: STAFF }) })
    await new Promise((r) => setTimeout(r, delay))
    const data = DATA[p] ?? []
    const total = Array.isArray(data) ? data.length : 0
    return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data, meta: { total, page: 1, per_page: 25 } }) })
  })
}

async function setTheme(page: Page, theme: 'light' | 'dark') {
  await page.evaluate((t) => {
    const h = document.documentElement
    h.dataset.theme = t
    h.classList.toggle('dark', t === 'dark')
  }, theme)
}

const shots = process.env.QA_SHOTS

test.describe('theme QA', () => {
  test.beforeEach(async ({ page }) => { await mockApi(page) })

  test('TH-004: the app launcher stays inside the viewport and shows every tile', async ({ page }) => {
    await page.goto('/admin/applications')
    await page.getByRole('button', { name: 'WorkSuite apps' }).click()
    const tile = page.getByText('OneAuth', { exact: true }).filter({ visible: true }).first()
    await expect(tile).toBeVisible()
    const vw = page.viewportSize()!.width
    const off = await page.evaluate((w) => {
      const names = ['CloudPanel', 'Cloud Admin', 'SMTP', 'Desk', 'IoT', 'Developer', 'AI Studio', 'Download Center', 'Licenses', 'Finance', 'Mail', 'SMS', 'Domain', 'API Manager', 'OneAuth']
      const out: string[] = []
      for (const n of names) {
        const el = [...document.querySelectorAll('body *')].find((e) => e.children.length === 0 && e.textContent?.trim() === n && (e as HTMLElement).offsetParent !== null)
        if (!el) { out.push(`${n}: missing`); continue }
        const r = el.getBoundingClientRect()
        if (r.left < 0 || r.right > w + 0.5) out.push(`${n}: ${Math.round(r.left)}..${Math.round(r.right)}`)
      }
      return out
    }, vw)
    expect(off).toEqual([])
    if (shots) for (const t of ['light', 'dark'] as const) { await setTheme(page, t); await page.screenshot({ path: `${shots}/launcher-${t}-${vw}.png` }) }
  })

  for (const path of ['/admin/applications', '/admin/volumes', '/admin', '/admin/images', '/admin/containers']) {
    test(`TH-006: ${path} settles with CLS < 0.1`, async ({ page }) => {
      await page.addInitScript(() => {
        ;(window as unknown as { __cls: number }).__cls = 0
        new PerformanceObserver((l) => { for (const e of l.getEntries() as unknown as { hadRecentInput: boolean; value: number }[]) if (!e.hadRecentInput) { (window as unknown as { __cls: number }).__cls += e.value; if (e.value > 0.005) console.log('shift', e.value.toFixed(3), ((e as unknown as { sources: { node?: Element }[] }).sources ?? []).map((s) => s.node ? `${s.node.nodeName}.${String((s.node as HTMLElement).className).slice(0, 60)}` : '?').join(' | ')) } })
          .observe({ type: 'layout-shift', buffered: true })
      })
      page.on('pageerror', (e) => console.log(path, 'PAGEERROR', e.message))
      page.on('console', (m) => { if (m.text().startsWith('shift')) console.log(path, m.text()) })
      // A returning visit (the QA sheet moved between pages): the tables remember how many rows they drew.
      await page.goto(path)
      await page.waitForLoadState('networkidle')
      await page.evaluate(() => { (window as unknown as { __cls: number }).__cls = 0 })
      await page.reload()
      await page.waitForLoadState('networkidle')
      await page.waitForTimeout(800)
      await expect(page.getByText('This page could not be shown')).toHaveCount(0)
      const cls = await page.evaluate(() => (window as unknown as { __cls: number }).__cls)
      console.log(`CLS ${path} ${page.viewportSize()!.width}px: ${cls.toFixed(4)}`)
      expect(cls).toBeLessThan(0.1)
      if (shots && path === '/admin/applications') {
        const vw = page.viewportSize()!.width
        for (const t of ['light', 'dark'] as const) { await setTheme(page, t); await page.waitForTimeout(150); await page.screenshot({ path: `${shots}/applications-${t}-${vw}.png` }) }
      }
    })
  }

  test('TH-007: form-field borders reach 3:1 against the card in light and dark', async ({ page }) => {
    await page.goto('/admin/applications')
    await page.waitForLoadState('networkidle')
    for (const t of ['light', 'dark'] as const) {
      await setTheme(page, t)
      const ratio = await page.evaluate(() => {
        const probe = (cls: string) => { const d = document.createElement('div'); d.className = cls; document.body.appendChild(d); return d }
        const card = probe('card'); const input = document.createElement('input'); input.className = 'input'; card.appendChild(input)
        const parse = (c: string) => { const cv = document.createElement('canvas').getContext('2d')!; cv.fillStyle = c; cv.fillRect(0, 0, 1, 1); return [...cv.getImageData(0, 0, 1, 1).data].slice(0, 3) }
        const lum = (rgb: number[]) => { const [r, g, b] = rgb.map((v) => { v /= 255; return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4 }); return 0.2126 * r + 0.7152 * g + 0.0722 * b }
        const a = lum(parse(getComputedStyle(input).borderTopColor)); const b = lum(parse(getComputedStyle(card).backgroundColor))
        card.remove()
        return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05)
      })
      expect(ratio, `${t} input border vs card`).toBeGreaterThanOrEqual(3)
    }
  })
})
