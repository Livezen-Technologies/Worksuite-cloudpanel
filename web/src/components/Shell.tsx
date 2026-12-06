import { useEffect, useMemo, useState, type ReactNode } from 'react'
import { Link, Outlet, useLocation, useNavigate } from 'react-router'
import {
  AppLauncher, FALLBACK_APPS, JumpSearch, NotificationBell, ShellFrame, ShellRouterProvider, ThemeButton, UserProfileMenu,
  classThemeAdapter, fetchLauncherApps, jumpPages, type IconName, type ShellApp, type ShellLinkProps, type ShellNotification,
  type ShellSection, type ShellPlan, type ProfileItem, type ProfileItemKey,
} from '@worksuite/admin-shell'
import logo from '@worksuite/admin-shell/assets/logo-light.png'
import { CommandPalette, type PageLink } from './CommandPalette'
import { useAuth } from '../lib/auth'

/** CloudPanel's tile id in the WorkSuite launcher feed (@worksuite/admin-shell FALLBACK_APPS). */
export const LAUNCHER_ID = 'panel'

/** The theme: the `.dark` class on <html> and the panel's own key, as index.html applies it before first paint. */
export const panelTheme = classThemeAdapter('dmp.theme')

export interface NavItem { label: string; to: string; end?: boolean; badge?: number }

/** One rail entry of the WorkSuite admin shell: its label and icon, the section menu's title and its pages. */
export interface NavSection { id: string; label: string; icon: IconName; title?: string; items: NavItem[] }

/** The item a path belongs to: the longest matching `to` (so /admin/applications beats /admin). */
export function activeItem(items: NavItem[], pathname: string): NavItem | undefined {
  let best: NavItem | undefined
  for (const it of items) {
    const hit = it.end ? pathname === it.to : pathname === it.to || pathname.startsWith(it.to + '/')
    if (hit && (!best || it.to.length > best.to.length)) best = it
  }
  return best
}

/** The admin shell's sections (rail label + icon, menu title, rows) from the panel's navigation. */
export function toShellSections(sections: NavSection[]): ShellSection[] {
  return sections.map((s) => ({
    label: s.label,
    icon: s.icon,
    title: s.title ?? s.label,
    rows: s.items.map((it) => ({ href: it.to, label: it.label, ...(it.badge ? { badge: it.badge } : {}) })),
  }))
}

/** The index of the section holding the current page (0 when none does). */
export function activeSection(sections: NavSection[], pathname: string): number {
  const hit = activeItem(sections.flatMap((s) => s.items), pathname)
  const i = hit ? sections.findIndex((s) => s.items.includes(hit)) : -1
  return i < 0 ? 0 : i
}

/** react-router for the shell's links and navigation (the package itself imports no router). */
function RouterLink({ href, ...rest }: ShellLinkProps) {
  if (!href.startsWith('/')) return <a href={href} {...rest} />
  return <Link to={href} {...rest} />
}

/** The WorkSuite launcher tiles from OneAuth's shared feed, with the package's fallback until it answers. */
export function useLauncherApps(): ShellApp[] {
  const [apps, setApps] = useState<ShellApp[]>([...FALLBACK_APPS])
  useEffect(() => {
    let live = true
    void fetchLauncherApps({ selfId: LAUNCHER_ID }).then((a) => { if (live) setApps(a) })
    return () => { live = false }
  }, [])
  return apps
}

/**
 * The WorkSuite admin layout (@worksuite/admin-shell ShellFrame), the same in every WorkSuite app: dark top bar with
 * the wordmark, badge and product tag, "Go to a screen…", the app launcher, theme button and user menu; the labelled
 * icon rail, section menu and phone drawer. Pages render in <main> through the router's <Outlet />. The panel keeps
 * its own Ctrl/⌘K command palette, which also searches servers, containers and apps through the API.
 */
export function Shell({ sections, badge, homeLabel, home, railLabel, collapseKey, menuHeader, bell, profile, settings, plan, touch = false }: {
  sections: NavSection[]
  /** "Admin" for the staff portal, "Console" for the customer panel. */
  badge: 'Admin' | 'Console'
  homeLabel: string
  home: string
  railLabel: string
  collapseKey: string
  menuHeader?: ReactNode
  bell?: ReactNode
  profile?: Partial<Record<ProfileItemKey, ProfileItem>>
  /** The gear at the foot of the rail: the frame's real settings page. */
  settings: string
  /** The plan card at the foot of the section menu (customer console only). */
  plan?: ShellPlan
  touch?: boolean
}) {
  const [palette, setPalette] = useState(false)
  const { me, logout } = useAuth()
  const loc = useLocation()
  const navigate = useNavigate()
  const apps = useLauncherApps()
  const shellSections = useMemo(() => toShellSections(sections), [sections])
  const flat = sections.flatMap((s) => s.items)
  const current = activeItem(flat, loc.pathname)?.to
  const pages: PageLink[] = flat.map((n) => ({ label: n.label, to: n.to }))
  const router = useMemo(() => ({ Link: RouterLink, navigate: (href: string) => navigate(href) }), [navigate])

  return (
    <ShellRouterProvider router={router}>
      <div className={touch ? 'panel-touch' : undefined}>
        <ShellFrame
          home={{ href: home, label: homeLabel, badge, tag: 'CLOUDPANEL', logo }}
          sections={shellSections}
          active={activeSection(sections, loc.pathname)}
          isCurrent={(href) => href === current}
          railLabel={railLabel}
          collapseKey={collapseKey}
          menuHeader={menuHeader}
          settings={{ href: settings, current: loc.pathname === settings }}
          plan={plan}
          search={<JumpSearch pages={jumpPages(shellSections)} id="ws-jump" />}
          pageClass="px-4 py-6 sm:px-6 lg:px-8 flex flex-col gap-6 box-border"
          actions={<>
            <AppLauncher apps={apps} selfId={LAUNCHER_ID} closeKey={loc.pathname} />
            {bell}
            <ThemeButton adapter={panelTheme} />
            {me && (
              <UserProfileMenu
                name={me.user?.name ?? me.user?.email ?? 'Signed in'}
                email={me.user?.email}
                avatarUrl={typeof me.user?.avatar_url === 'string' ? me.user.avatar_url : null}
                role={me.role ? me.role.charAt(0).toUpperCase() + me.role.slice(1) : undefined}
                org={me.organization?.name}
                items={profile}
                theme={panelTheme}
                onSignOut={() => { void logout() }}
                closeKey={loc.pathname}
              />
            )}
          </>}
        >
          <Outlet />
        </ShellFrame>
        <CommandPalette pages={pages} open={palette} setOpen={setPalette} remote={!touch} />
      </div>
    </ShellRouterProvider>
  )
}

/** Active alerts in the shell's bell (one bell per app). */
export function AlertBell({ alerts, onOpen }: { alerts: ShellNotification[]; onOpen: (n: ShellNotification) => void }) {
  return <NotificationBell unread={alerts.length} items={alerts.slice(0, 8)} onOpen={onOpen} viewAllHref="/admin/monitoring" onDark />
}
