import { afterEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter, Route, Routes } from 'react-router'
import AppManage from '../pages/admin/AppManage'
import { alertNotifications } from '../lib/panelClient'

/** Theme & animation QA sheet (owner 2026-12-16): TH-001, TH-002, TH-003, TH-005, TH-007, TH-008. */

const json = (body: unknown) => new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } })

function renderApp() {
  return render(
    <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
      <MemoryRouter initialEntries={['/admin/applications/app-1']}>
        <Routes><Route path="/admin/applications/:id" element={<AppManage />} /></Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  )
}

describe('AppManage logs tab', () => {
  afterEach(() => vi.unstubAllGlobals())

  it('TH-002: renders the `lines` array GET /containers/{id}/logs returns, in a themed code block (TH-001)', async () => {
    vi.stubGlobal('fetch', vi.fn(async (input: RequestInfo | URL) => {
      const u = String(input)
      if (u.includes('/containers/c1/logs')) return json({ data: { container_id: 'c1', lines: ['booting', 'listening on :8080'], fetched_at: null, job_id: 'j1' } })
      if (u.includes('/containers')) return json({ data: [{ id: 'c1', name: 'web-1', application_id: 'app-1' }], meta: { total: 1 } })
      if (u.includes('/applications/app-1')) return json({ data: { id: 'app-1', name: 'web', source_type: 'image', image: 'nginx' } })
      return json({ data: [], meta: { total: 0 } })
    }))
    renderApp()
    await waitFor(() => expect(screen.getByRole('tab', { name: 'Logs' })).toBeTruthy())
    fireEvent.click(screen.getByRole('tab', { name: 'Logs' }))
    const pre = await waitFor(() => {
      const el = document.querySelector('pre')
      expect(el?.textContent).toBe('booting\nlistening on :8080')
      return el!
    })
    expect(pre.className).toContain('bg-code')
    expect(pre.className).not.toContain('bg-code-bg')
    // TH-005: the selected tab uses the link token (readable on dark), not the raw accent.
    const sel = screen.getByRole('tab', { name: 'Logs' })
    expect(sel.className).toContain('text-accent-fg')
  })
})

describe('header alerts (TH-003)', () => {
  it('maps open and acknowledged alerts, drops resolved ones', () => {
    const n = alertNotifications([
      { id: 1, title: 'Disk 91%', severity: 'critical', status: 'open', created_at: '2026-12-16T08:00:00Z' },
      { id: 2, title: 'Load high', severity: 'warning', status: 'acknowledged', acknowledged_at: '2026-12-16T08:05:00Z', created_at: '2026-12-16T08:00:00Z' },
      { id: 3, title: 'Old', severity: 'info', status: 'resolved', created_at: '2026-12-15T08:00:00Z' },
    ])
    expect(n.map((x) => [x.id, x.level, x.read])).toEqual([['1', 'critical', false], ['2', 'warning', true]])
    expect(n.every((x) => x.url === '/admin/monitoring')).toBe(true)
  })
})

/* --------------------------------------------------------------- contrast */

// Read the CSS as text through node:fs (vitest's CSS pipeline empties `?raw` CSS imports); the web tsconfig has no node types.
const fsMod = 'node:fs'
const { readFileSync } = (await import(/* @vite-ignore */ fsMod)) as { readFileSync: (p: string, e: 'utf8') => string }
// vitest runs from web/ (package.json), so paths are relative to it.
const css = readFileSync('src/index.css', 'utf8')
const tokens = readFileSync('node_modules/@worksuite/design-tokens/dist/tokens.css', 'utf8')


function lum(hex: string) {
  const h = hex.replace('#', '')
  const [r, g, b] = [0, 2, 4].map((i) => parseInt(h.slice(i, i + 2), 16) / 255).map((v) => (v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4))
  return 0.2126 * r + 0.7152 * g + 0.0722 * b
}
const ratio = (a: string, b: string) => { const [x, y] = [lum(a), lum(b)].sort((p, q) => q - p); return (x + 0.05) / (y + 0.05) }
/** Blend a foreground over a background at an alpha (for opacity-dimmed text). */
const over = (fg: string, bg: string, a: number) => '#' + [0, 2, 4].map((i) => Math.round(parseInt(fg.slice(1 + i, 3 + i), 16) * a + parseInt(bg.slice(1 + i, 3 + i), 16) * (1 - a)).toString(16).padStart(2, '0')).join('')
/** A design-token value in the light (`[data-theme="light"]`) or dark (`[data-theme="dark"]`) block. */
function token(name: string, theme: 'light' | 'dark') {
  const block = tokens.split(theme === 'light' ? '[data-theme="light"] {' : '[data-theme="dark"] {')[1].split('}')[0]
  return block.match(new RegExp(`--ws-color-${name}:\\s*(#[0-9a-fA-F]{6})`))![1]
}
const inputRing = (theme: 'light' | 'dark') => {
  const block = theme === 'light' ? css.split(':root {')[1] : css.split('.dark {')[1]
  return block.split('}')[0].match(/--input-ring:\s*(#[0-9a-fA-F]{6})/)![1]
}

describe('theme tokens contrast', () => {
  it('TH-001: the code block utility exists (bg-code maps to --code-bg)', () => {
    expect(css).toMatch(/--color-code:\s*var\(--code-bg\)/)
    expect(ratio('#E5E7EB', '#111827')).toBeGreaterThanOrEqual(4.5)
  })

  it('TH-005: the selected-tab text token reaches 4.5:1 on the card in light and dark', () => {
    for (const t of ['light', 'dark'] as const) expect(ratio(token('link', t), token('surface', t)), t).toBeGreaterThanOrEqual(4.5)
  })

  it('TH-007: form-field edges reach 3:1 on card, page and sunken backgrounds in both themes', () => {
    for (const t of ['light', 'dark'] as const) {
      for (const bg of ['surface', 'background', 'surface-sunken']) expect(ratio(inputRing(t), token(bg, t)), `${t} ${bg}`).toBeGreaterThanOrEqual(3)
    }
    // General dividers stay light: --line is still the design-token border, not the input edge.
    expect(css).toMatch(/--line:\s*var\(--ws-color-border\)/)
  })

  it('TH-008: the selected filter chip count is full white on the accent (≥4.5:1)', () => {
    expect(css).toMatch(/\.chip\[aria-pressed="true"\] \.chip-count \{ opacity:1; \}/)
    for (const t of ['light', 'dark'] as const) {
      const accent = token('primary', t)
      expect(ratio('#ffffff', accent), t).toBeGreaterThanOrEqual(4.5)
      // The old 75% white failed on the QA build's indigo accent (4.26:1).
      expect(ratio(over('#ffffff', '#4f46e5', 0.75), '#4f46e5')).toBeLessThan(4.5)
    }
  })
})
