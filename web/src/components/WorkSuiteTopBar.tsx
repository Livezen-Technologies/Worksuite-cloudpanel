import { useEffect, useState, type ReactNode } from 'react'
import {
  GlobalSearch,
  NotificationBell,
  QuickActions,
  useWorkSuite,
  type GlobalSearchProps,
  type LinkComponent,
  type QuickAction,
  type Session,
  type WorkSuiteClient,
} from '@worksuite/react'
import { WorkSuiteHeader, type LauncherConfig, type LinkComponent as ShellLinkComponent, type UserMenuCan, type UserMenuLinks, type WorkSuiteShellConfig } from '@worksuite/shell'

/** What AppShell's `topBar` callback receives: the phone drawer's state and toggle. */
export interface DrawerState { open: boolean; toggle: () => void; hasNav: boolean }

export interface TopBarOptions {
  /** Launcher id and product name ("panel", "CloudPanel"). */
  app: { id: string; name: string; label: string; service?: string }
  /** "console" for customers, "admin" for staff. */
  badge: 'console' | 'admin'
  homeHref: string
  currentPath: string
  linkComponent: LinkComponent
  search?: GlobalSearchProps
  quickActions?: QuickAction[]
  /** Extra controls before the launcher (counters, pills). */
  actions?: ReactNode
  /** Show the kit's notification bell (the WorkSuite client's notifications). */
  notifications?: { settingsUrl?: string } | false
  /** The launcher's feed (default: the staff feed for admin, the WorkSuite product list for customers). */
  launcher?: LauncherConfig
  /** User menu rows this area backs. */
  menu?: { links?: UserMenuLinks; can?: UserMenuCan }
}

/**
 * The unified WorkSuite top bar (WorkSuite UI 0.6, owner 2026-12-09: consoles get the same header as the public sites),
 * through AppShell `topBar`: `@worksuite/shell` WorkSuiteHeader (variant "app") with the product lockup and badge,
 * "Go to a screen…" (the kit's GlobalSearch over the WorkSuite client), the quick actions and app controls, the bell,
 * the launcher, the theme switch and the WorkSuite user menu, always the right-most control. The person, the active
 * organization and the organizations come from the WorkSuite client's session; switching and sign-out go through it.
 */
export function topBarConfig(o: TopBarOptions, session: Session | null, client: ReturnType<typeof useWorkSuite> | null): WorkSuiteShellConfig {
  const org = session?.organization
  return {
    app: { id: o.app.id, name: o.app.name, homeHref: o.homeHref },
    variant: 'app',
    badge: o.badge,
    currentPath: o.currentPath,
    launcher: { audience: o.badge === 'admin' ? 'staff' : 'customer', ...o.launcher },
    primaryAction: false,
    search: (
      <div data-theme="dark" className="w-full max-w-md">
        <GlobalSearch {...o.search} />
      </div>
    ),
    actions: o.actions || o.quickActions?.length ? (
      <div data-theme="dark" className="flex items-center gap-1">
        {o.actions}
        {o.quickActions?.length ? <QuickActions actions={o.quickActions} /> : null}
      </div>
    ) : undefined,
    notifications: o.notifications === false ? undefined : (
      <div data-theme="dark" className="contents">
        <NotificationBell settingsUrl={o.notifications?.settingsUrl} />
      </div>
    ),
    auth: session
      ? {
          signedIn: true,
          dashboardHref: o.homeHref,
          user: { name: session.user.name, email: session.user.email, avatarUrl: session.user.avatarUrl ?? null },
          activeOrg: org ? { id: org.id, name: org.name } : null,
          orgs: (session.organizations ?? []).map((x) => ({ id: x.id, name: x.name })),
          app: { name: o.app.label, service: o.app.service ?? o.app.name },
          can: o.menu?.can,
          links: o.menu?.links,
          onSwitchOrg: (id) => void client?.auth.switchOrganization(id),
          onSignOut: () => void client?.auth.signOut(),
          closeKey: o.currentPath,
        }
      : { signedIn: false, signInHref: o.homeHref },
  }
}

/** The bar itself, rendered by AppShell's `topBar` inside the WorkSuite provider. */
/** `client`: the app's own WorkSuite client, whose session follows the app's sign-in (default: the provider's). */
export function WorkSuiteTopBar({ drawer, client: own, session: given, ...o }: TopBarOptions & { drawer: DrawerState; client?: WorkSuiteClient; /** The app's session, when it holds one itself. */ session?: Session | null }) {
  const ctx = useWorkSuite()
  const client = own ?? ctx
  // The person and organizations from the WorkSuite client's session (kept in step with the app's own sign-in).
  const [session, setSession] = useState<Session | null>(null)
  useEffect(() => {
    let live = true
    void client.auth.getSession().then((s) => { if (live) setSession(s) })
    const off = client.auth.onChange((s) => setSession(s))
    return () => { live = false; off() }
  }, [client])
  const config = topBarConfig(o, given !== undefined ? given : session, client)
  return (
    <WorkSuiteHeader
      config={{ ...config, navToggle: drawer.hasNav ? { open: drawer.open, onToggle: drawer.toggle } : undefined }}
      linkComponent={o.linkComponent as unknown as ShellLinkComponent}
    />
  )
}
