// Every signed-in screen sits in the standard WorkSuite frame from @worksuite/admin-shell: the dark top bar with the
// CloudPanel badge, search, the 9-dot launcher, one notification bell, the theme switch and the profile menu; the
// labelled rail and section menu; the phone drawer. The staff admin (/admin) and the customer panel (/app) differ only
// in their sections, badge, bell source and the extras around them.
import {
  AppLauncher, classThemeAdapter, CommandPalette as ShellPalette, fetchLauncherApps, Icon, JumpSearch, jumpPages,
  NotificationBell, parseLauncherFeed, RECOMMENDED_GROUP_ORDER, RECOMMENDED_GROUPS, ShellFrame, ShellRouterProvider,
  ThemeButton, UserMenu, type ShellApp, type ShellLinkProps, type ShellNotification,
} from '@worksuite/admin-shell'
import logo from '@worksuite/admin-shell/assets/logo-light.png'
import { useEffect, useMemo, useState, type ReactNode } from 'react'
import { Link, useLocation, useNavigate } from 'react-router'
import { CommandPalette } from '../components/CommandPalette'
import { useAuth } from '../lib/auth'
import { ago } from '../lib/format'
import { ADMIN_SECTIONS, PANEL_SECTIONS, activeSectionIndex, allLinks, currentHref } from './nav'

/** `.dark` on <html> under the key the inline script in index.html already reads. */
export const THEME = classThemeAdapter('dmp.theme')
export const LAUNCHER_OPTIONS = { selfId: 'panel', groups: RECOMMENDED_GROUPS }
let feed: Promise<ShellApp[]> | null = null

const ShellRRLink = ({ href, ...p }: ShellLinkProps) => <Link to={href} {...p} />

const roleLabel = (r?: string) => (r ? r.replace(/_/g, ' ').replace(/\b\w/g, (c) => c.toUpperCase()) : '')

export interface BellFeed {
  unread: number
  items: ShellNotification[]
  onOpen: (n: ShellNotification) => void
  viewAllHref?: string
}

export interface AppShellProps {
  area: 'admin' | 'panel'
  /** The app's notifications for the bell (admin: active alerts; panel: open incidents). */
  bell: BellFeed
  /** Extra controls on the bar, before the launcher (status light, "Install an application"). */
  extraActions?: ReactNode
  /** Above the section menu and in the phone drawer (organisation, plan usage). */
  menuHeader?: ReactNode
  banner?: ReactNode
  children: ReactNode
}

/** The admin's richer search: pages plus servers, containers and apps from GET /search, on Ctrl/⌘K. */
function ResourceSearch({ pages }: { pages: { label: string; to: string }[] }) {
  const [open, setOpen] = useState(false)
  return (
    <>
      <button type="button" onClick={() => setOpen(true)} aria-label="Search (Ctrl K)"
        className="flex h-10 w-full max-w-xl items-center gap-2.5 rounded-full bg-white/5 px-3.5 text-left text-slate-400 ring-1 ring-inset ring-white/10 hover:ring-white/20">
        <Icon name="search" className="size-4 shrink-0" />
        <span className="min-w-0 flex-1 truncate text-sm">Search servers, containers, apps…</span>
        <kbd className="hidden rounded px-1.5 py-0.5 font-sans text-[11px] ring-1 ring-inset ring-white/15 sm:inline">⌘K</kbd>
      </button>
      <CommandPalette pages={pages} open={open} setOpen={setOpen} />
    </>
  )
}

export function AppShell({ area, bell, extraActions, menuHeader, banner, children }: AppShellProps) {
  const { me, logout } = useAuth()
  const { pathname } = useLocation()
  const navigate = useNavigate()
  const [apps, setApps] = useState<ShellApp[]>(() => parseLauncherFeed(null, LAUNCHER_OPTIONS))
  useEffect(() => {
    let live = true
    feed ??= fetchLauncherApps(LAUNCHER_OPTIONS)
    void feed.then((a) => live && setApps(a))
    return () => { live = false }
  }, [])

  const sections = area === 'admin' ? ADMIN_SECTIONS : PANEL_SECTIONS
  const current = currentHref(sections, pathname)
  const pages = useMemo(() => jumpPages(sections), [sections])
  const links = area === 'admin'
    ? [{ href: '/admin/account', label: 'Account', icon: 'user' as const }, { href: '/admin/settings', label: 'Settings', icon: 'settings' as const }]
    : [{ href: '/app/account', label: 'Account', icon: 'user' as const }, { href: '/app/billing', label: 'Billing', icon: 'card' as const }]

  return (
    <ShellRouterProvider router={{ Link: ShellRRLink, navigate: (h) => navigate(h) }}>
      <ShellFrame
        home={area === 'admin'
          ? { href: '/admin', label: 'CloudPanel Admin home', badge: 'Admin', tag: 'PANEL', logo }
          : { href: '/app', label: 'CloudPanel Console home', badge: 'Console', tag: 'PANEL', logo }}
        sections={sections}
        active={activeSectionIndex(sections, current)}
        isCurrent={(href) => href === current}
        railLabel={area === 'admin' ? 'CloudPanel Admin sections' : 'My Cloud sections'}
        collapseKey={area === 'admin' ? 'panel-admin-menu-collapsed' : 'panel-menu-collapsed'}
        search={area === 'admin'
          ? <ResourceSearch pages={allLinks(sections).map((l) => ({ label: l.label, to: l.href }))} />
          : <><JumpSearch pages={pages} id="jump-panel" /><ShellPalette pages={pages} /></>}
        menuHeader={menuHeader}
        banner={banner}
        actions={
          <>
            {extraActions}
            <AppLauncher apps={apps} selfId="panel" closeKey={pathname} groups={RECOMMENDED_GROUP_ORDER} />
            <NotificationBell onDark unread={bell.unread} items={bell.items} onOpen={bell.onOpen} viewAllHref={bell.viewAllHref} />
            <ThemeButton adapter={THEME} />
            <UserMenu name={me?.user?.name ?? ''} email={me?.user?.email}
              role={[roleLabel(me?.role), me?.organization?.name].filter(Boolean).join(' · ')}
              links={links} onSignOut={() => void logout()} closeKey={pathname} />
          </>
        }
      >
        {/* Pages are a column of cards spaced by the gap; the page head's own bottom margin is dropped for it. */}
        <div className={`flex flex-col gap-6 [&>:first-child]:mb-0 ${area === 'panel' ? 'panel-touch' : ''}`}>{children}</div>
      </ShellFrame>
    </ShellRouterProvider>
  )
}

/** Alert/incident rows as bell items: unread while not acknowledged / still open. */
export function toNotifications(rows: Record<string, unknown>[], isRead: (r: Record<string, unknown>) => boolean): ShellNotification[] {
  return rows.slice(0, 20).map((r, i) => ({
    id: String(r.id ?? i),
    title: String(r.title ?? r.name ?? r.rule ?? 'Alert'),
    body: (r.message ?? r.detail ?? null) as string | null,
    time: ago((r.created_at ?? r.started_at ?? r.triggered_at) as string | undefined),
    read: isRead(r),
  }))
}
