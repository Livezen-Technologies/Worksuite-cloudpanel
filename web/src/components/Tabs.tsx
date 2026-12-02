import { useEffect, useId, useLayoutEffect, useRef, useState, type ReactNode } from 'react'

const GAP = 24 // gap-6
const MORE_WIDTH = 88 // room kept for the "More" button

/**
 * A tab row that never scrolls sideways (owner, 2026-12-02): the tabs that fit are shown and the
 * rest go into a "More" menu at the end. The selected tab always stays visible; when it would be
 * hidden, it takes the last visible slot.
 */
export function Tabs<T extends string>({ tabs, value, onChange, label = 'Sections' }: { tabs: { id: T; label: ReactNode }[]; value: T; onChange: (v: T) => void; label?: string }) {
  const id = useId()
  const wrap = useRef<HTMLDivElement | null>(null)
  const widths = useRef<Record<string, number>>({})
  const btns = useRef<Record<string, HTMLButtonElement | null>>({})
  const menu = useRef<HTMLDivElement | null>(null)
  // Every tab renders on the first pass, so each one is measured before any is moved to the menu.
  // null = every tab fits. A number is only set once measuring shows an overflow, so a tab added later
  // (for example after data loads) shows straight away instead of bouncing through the menu.
  const [fit, setFit] = useState<number | null>(null)
  const [avail, setAvail] = useState(0)
  const [open, setOpen] = useState(false)

  // Track the row's width.
  useLayoutEffect(() => {
    const el = wrap.current
    if (!el) return
    setAvail(el.clientWidth)
    if (typeof ResizeObserver === 'undefined') return
    const ro = new ResizeObserver(() => setAvail(el.clientWidth))
    ro.observe(el)
    return () => ro.disconnect()
  }, [])

  // After each render: remember the width of every visible tab (a tab in the menu keeps its last
  // measured width) and work out how many fit. setFit bails out when the count is unchanged.
  useLayoutEffect(() => {
    for (const t of tabs) { const b = btns.current[t.id]; if (b && b.offsetWidth) widths.current[t.id] = b.offsetWidth }
    const ws = tabs.map((t) => widths.current[t.id] ?? 0)
    const total = ws.reduce((a, w, i) => a + w + (i ? GAP : 0), 0)
    if (!avail || total <= avail) { setFit(null); return }
    let used = 0
    let n = 0
    for (const w of ws) {
      const next = used + (n ? GAP : 0) + w
      if (next + GAP + MORE_WIDTH > avail) break
      used = next
      n++
    }
    setFit(Math.max(1, n))
  })

  useEffect(() => {
    if (!open) return
    const away = (e: MouseEvent) => { if (!menu.current?.contains(e.target as Node)) setOpen(false) }
    const esc = (e: KeyboardEvent) => { if (e.key === 'Escape') setOpen(false) }
    document.addEventListener('mousedown', away)
    document.addEventListener('keydown', esc)
    return () => { document.removeEventListener('mousedown', away); document.removeEventListener('keydown', esc) }
  }, [open])

  const activeIdx = tabs.findIndex((t) => t.id === value)
  const n = fit === null ? tabs.length : Math.min(fit, tabs.length)
  let shown = tabs.slice(0, n)
  if (n < tabs.length && activeIdx >= n) shown = [...tabs.slice(0, n - 1), tabs[activeIdx]]
  const hidden = tabs.filter((t) => !shown.includes(t))

  const onKey = (e: React.KeyboardEvent, i: number) => {
    let n = -1
    if (e.key === 'ArrowRight') n = (i + 1) % tabs.length
    if (e.key === 'ArrowLeft') n = (i - 1 + tabs.length) % tabs.length
    if (e.key === 'Home') n = 0
    if (e.key === 'End') n = tabs.length - 1
    if (n >= 0) {
      e.preventDefault()
      onChange(tabs[n].id)
      const target = `${id}-${tabs[n].id}`
      requestAnimationFrame(() => document.getElementById(target)?.focus())
    }
  }
  const tabClass = 'min-h-[44px] px-0.5 -mb-px bg-transparent border-0 border-b-2 cursor-pointer text-sm font-semibold whitespace-nowrap'

  return (
    <div ref={wrap} className="relative border-b border-line">
      <div className="flex items-end gap-6">
        <div role="tablist" aria-label={label} className="flex gap-6 min-w-0">
          {shown.map((t) => {
            const on = t.id === value
            const i = tabs.indexOf(t)
            return (
              <button key={t.id} ref={(b) => { btns.current[t.id] = b }} type="button" role="tab" id={`${id}-${t.id}`}
                aria-selected={on} tabIndex={on ? 0 : -1} onClick={() => onChange(t.id)} onKeyDown={(e) => onKey(e, i)}
                className={tabClass}
                style={{ borderBottomColor: on ? 'var(--accent)' : 'transparent', color: on ? 'var(--accent-fg)' : 'var(--muted)' }}>
                {t.label}
              </button>
            )
          })}
        </div>
        {hidden.length > 0 && (
          <div ref={menu} className="relative ml-auto">
            <button type="button" aria-haspopup="menu" aria-expanded={open} onClick={() => setOpen((o) => !o)}
              className={`${tabClass} inline-flex items-center gap-1`} style={{ borderBottomColor: 'transparent', color: 'var(--muted)' }}>
              More
              <svg aria-hidden width="14" height="14" viewBox="0 0 20 20" fill="currentColor"><path fillRule="evenodd" d="M5.23 7.21a.75.75 0 0 1 1.06.02L10 11.06l3.71-3.83a.75.75 0 1 1 1.08 1.04l-4.25 4.39a.75.75 0 0 1-1.08 0L5.21 8.27a.75.75 0 0 1 .02-1.06Z" clipRule="evenodd" /></svg>
            </button>
            {open && (
              <div role="menu" aria-label={`More ${label.toLowerCase()}`}
                className="absolute right-0 top-full mt-1 z-30 min-w-[180px] max-h-[60vh] overflow-y-auto py-1 rounded-lg border border-line shadow-lg"
                style={{ background: 'var(--card)' }}>
                {hidden.map((t) => (
                  <button key={t.id} type="button" role="menuitem" onClick={() => { onChange(t.id); setOpen(false) }}
                    className="block w-full text-left px-3 py-2 min-h-[40px] text-sm bg-transparent border-0 cursor-pointer hover:bg-[color-mix(in_srgb,var(--muted)_12%,transparent)]"
                    style={{ color: 'var(--text)' }}>
                    {t.label}
                  </button>
                ))}
              </div>
            )}
          </div>
        )}
      </div>
    </div>
  )
}
