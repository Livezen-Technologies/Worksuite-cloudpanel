import { useEffect, useRef, useState, type ReactNode } from 'react'
import { NavLink, Outlet, useLocation, useNavigate } from 'react-router'
import { Icon } from './Icon'
import { Drawer } from './Overlay'
import { CommandPalette, type PageLink } from './CommandPalette'
import { useAuth } from '../lib/auth'
import type { WsNavSection } from '../lib/worksuite'

export interface NavItem { label: string; to: string; end?: boolean; icon?: string; group?: string; badge?: string | number; wsIcon?: string }

/** Mobile drawer list (the shared sidebar is the desktop navigation). */
function NavList({ items, onPick, touch }: { items: NavItem[]; onPick?: () => void; touch?: boolean }) {
  return (
    <ul className="list-none m-0 p-0 flex flex-col gap-0.5">
      {items.map((n, i) => (
        <li key={n.to}>
          {n.group && (
            <div className={`px-2.5 pb-1 text-[11px] font-semibold uppercase tracking-wider text-muted ${i === 0 ? '' : 'pt-4'}`}>
              {n.group}
            </div>
          )}
          <NavLink to={n.to} end={n.end} onClick={onPick}
            className={({ isActive }) => `flex items-center gap-2.5 ${touch ? 'min-h-[44px]' : 'min-h-9'} px-2.5 rounded-lg text-sm no-underline transition-colors ${isActive ? 'font-semibold bg-sel text-accent-fg' : 'font-medium text-muted hover:text-fg hover:bg-head'}`}>
            {({ isActive }) => (<>
              <span aria-hidden="true" className="flex-none" style={{ color: isActive ? 'var(--accent)' : 'currentColor' }}>
                <Icon name={n.icon ?? 'grid'} size={18} />
              </span>
              <span className="flex-1 truncate">{n.label}</span>
              {n.badge !== undefined && n.badge !== '' && (
                <span className="flex-none rounded-full bg-n-bg px-2 py-0.5 text-[11px] font-semibold text-n-fg tabular-nums">{n.badge}</span>
              )}
            </>)}
          </NavLink>
        </li>
      ))}
    </ul>
  )
}

/** The item a path belongs to: the longest matching `to` (so /admin/applications beats /admin). */
export function activeItem(items: NavItem[], pathname: string): NavItem | undefined {
  let best: NavItem | undefined
  for (const it of items) {
    const hit = it.end ? pathname === it.to : pathname === it.to || pathname.startsWith(it.to + '/')
    if (hit && (!best || it.to.length > best.to.length)) best = it
  }
  return best
}

/** WorkSuite UI sidebar JSON (sections of {id, label, href, icon}) from the panel's navigation. */
export function toWsSections(sections: { id: string; label?: string; items: NavItem[] }[]): WsNavSection[] {
  return sections.map((s) => ({
    id: s.id,
    label: s.label,
    items: s.items.map((it) => ({
      id: it.to, label: it.label, href: it.to, icon: it.wsIcon,
      ...(it.badge !== undefined && it.badge !== '' && it.badge !== 0 ? { badge: it.badge } : {}),
    })),
  }))
}

/**
 * Layout chrome: WorkSuite UI's shared header (app launcher, global search, organisation switcher,
 * notifications, help, theme and user menu) and sidebar, the same in every WorkSuite app. The
 * panel keeps its own content, the Ctrl/⌘K command palette and the mobile drawer.
 */
export function Shell({ sections, appName = 'CloudPanel', home = '/', quickActions = [], sidebarFooter, touch = false, label }: {
  sections: { id: string; label?: string; items: NavItem[] }[]
  appName?: string
  home?: string
  quickActions?: { id: string; label: string }[]
  sidebarFooter?: ReactNode
  touch?: boolean
  label: string
}) {
  const [menu, setMenu] = useState(false)
  const [palette, setPalette] = useState(false)
  const { me, logout } = useAuth()
  const loc = useLocation()
  const navigate = useNavigate()
  const header = useRef<HTMLElement>(null)
  useEffect(() => setMenu(false), [loc.pathname])
  const flat = sections.flatMap((s) => s.items.map((it, i) => (i === 0 && s.label ? { ...it, group: s.label } : it)))
  const pages: PageLink[] = flat.map((n) => ({ label: n.label, to: n.to }))
  const active = activeItem(flat, loc.pathname)

  // Header events: the mobile menu button and the "Create" quick actions.
  useEffect(() => {
    const el = header.current
    if (!el) return
    const onNav = () => setMenu((v) => !v)
    const onAction = (e: Event) => {
      const id = (e as CustomEvent<string>).detail
      if (id === 'search') setPalette(true)
      else if (id.startsWith('/')) navigate(id)
    }
    el.addEventListener('ws:toggle-nav', onNav)
    el.addEventListener('ws:quick-action', onAction)
    return () => { el.removeEventListener('ws:toggle-nav', onNav); el.removeEventListener('ws:quick-action', onAction) }
  }, [navigate])

  // Sidebar links are plain anchors; keep same-origin clicks inside the router (no full reload).
  const onSidebarClick = (e: React.MouseEvent) => {
    if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return
    const a = (e.target as HTMLElement).closest('a')
    const href = a?.getAttribute('href')
    if (!a || !href || !href.startsWith('/') || a.target) return
    e.preventDefault()
    navigate(href)
  }

  return (
    <div className={`min-h-screen bg-bg text-fg flex flex-col ${touch ? 'panel-touch' : ''}`}>
      <a href="#main" className="sr-only focus:not-sr-only focus:absolute focus:z-[80] focus:p-3 focus:bg-card">Skip to content</a>
      <ws-app-header ref={header} app-name={appName} home={home} nav-toggle=""
        quick-actions={JSON.stringify(quickActions)} />
      <div className="flex flex-1 min-h-0">
        <aside aria-label={label} className="hidden lg:flex w-64 flex-none flex-col bg-side border-r border-line sticky top-14 h-[calc(100dvh-3.5rem)]">
          <div className="min-h-0 flex-1" onClick={onSidebarClick}>
            <ws-app-sidebar nav={JSON.stringify(toWsSections(sections))} active={active?.to ?? ''} />
          </div>
          <SidebarAccount footer={sidebarFooter} name={me?.user?.name} org={me?.organization?.name} onSignOut={logout} />
        </aside>
        <Drawer open={menu} onClose={() => setMenu(false)} title={label} side="left" width={288}>
          <div className="flex flex-col gap-6 h-full">
            <nav aria-label={label}><NavList items={flat} touch={touch} onPick={() => setMenu(false)} /></nav>
            <SidebarAccount footer={sidebarFooter} name={me?.user?.name} org={me?.organization?.name} onSignOut={logout} />
          </div>
        </Drawer>
        <div className="flex-1 min-w-0 flex flex-col">
          <main id="main" className="p-4 sm:p-8 flex flex-col gap-6 w-full box-border">
            <Outlet />
          </main>
        </div>
      </div>
      <CommandPalette pages={pages} open={palette} setOpen={setPalette} remote={!touch} />
    </div>
  )
}

/** Panel-specific footer (plan, control-plane status) and who is signed in to the panel API. */
function SidebarAccount({ footer, name, org, onSignOut }: { footer?: ReactNode; name?: string; org?: string; onSignOut: () => void }) {
  return (
    <div className="mt-auto flex flex-col gap-3 border-t border-line p-3">
      {footer}
      <div className="flex items-center gap-2 text-[13px]">
        <div className="min-w-0 flex-1">
          <div className="truncate font-semibold">{name}</div>
          {org && <div className="truncate text-xs text-muted">{org}</div>}
        </div>
        <button type="button" onClick={onSignOut} title="Sign out of CloudPanel" aria-label="Sign out of CloudPanel"
          className="!min-h-9 !min-w-9 grid place-content-center rounded-lg border-0 bg-transparent text-muted hover:text-fg hover:bg-head cursor-pointer">
          <Icon name="logout" size={18} />
        </button>
      </div>
    </div>
  )
}
