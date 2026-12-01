import { useMemo, useState, type ReactNode } from 'react'
import { Link, useLocation, useNavigate } from 'react-router'
import { ShellFrame, ShellRouterProvider, ThemeButton, UserProfileMenu, type ShellLinkProps, type ShellSection, type ThemeAdapter } from '@worksuite/admin-shell'
import { Icon } from './Icon'
import { CommandPalette, type PageLink } from './CommandPalette'
import { AppLauncher, isStaff } from './AppLauncher'
import { PageBody } from './Shell'
import { useTheme } from '../lib/theme'
import { useAuth } from '../lib/auth'

/**
 * The /admin frame: the shared WorkSuite admin layout (@worksuite/admin-shell, the Cloud Admin's). The customer
 * portal (/app) sits in the same ShellFrame through components/PortalShell.tsx.
 */

const RouterLink = ({ href, ...p }: ShellLinkProps) => <Link to={href} {...p} />

const BAR_BTN = 'grid size-9 place-content-center rounded-full text-slate-300 no-underline hover:bg-white/10 hover:text-white'

export function AdminShell({ sections, active, current, status, actions }: {
  sections: ShellSection[]
  active: number
  /** The menu link of the page in view (longest match), or undefined. */
  current?: string
  status?: { label: string; tone: 'g' | 'y' | 'r' }
  /** Extra bar items before the theme button (the alerts bell). */
  actions?: ReactNode
}) {
  const { me, logout, switchOrg } = useAuth()
  const { theme, pref, setPref } = useTheme()
  const navigate = useNavigate()
  const { pathname } = useLocation()
  const [palette, setPalette] = useState(false)
  const router = useMemo(() => ({ Link: RouterLink, navigate: (href: string) => navigate(href) }), [navigate])
  // The bar's button flips between the two concrete themes (it leaves 'system' behind, as the old button did).
  // The profile menu's Appearance control also offers 'system' (the panel's useTheme keeps following the OS).
  const themeAdapter = useMemo<ThemeAdapter>(() => ({ read: () => theme, write: (t) => setPref(t), pref: () => pref, setPref }), [theme, pref, setPref])
  const orgs = (me?.organizations ?? []).map((o) => ({ id: o.id, name: o.name ?? 'Organisation' }))
  const pages: PageLink[] = sections.flatMap((s) => s.rows.flatMap((r) => ('href' in r ? [{ label: r.label, to: r.href }] : [])))
  const role = me?.role ? String(me.role).replace(/_/g, ' ').replace(/\b\w/g, (c) => c.toUpperCase()) : undefined
  return (
    <ShellRouterProvider router={router}>
      <ShellFrame
        home={{ href: '/admin', label: 'WorkSuite CloudPanel Admin home', badge: 'Admin', tag: 'PANEL', tagClass: 'bg-sky-500/15 text-sky-300 ring-sky-400/30', logo: '/worksuite-logo-dark.png' }}
        sections={sections}
        active={active}
        isCurrent={(href) => href === current}
        railLabel="CloudPanel areas"
        collapseKey="dmp.adminMenuCollapsed"
        search={
          /* The panel's own palette: pages plus servers, containers and apps from GET /search. */
          <button type="button" onClick={() => setPalette(true)} aria-label="Search (Ctrl K)"
            className="hidden h-10 w-full max-w-xl items-center gap-2.5 rounded-full border-0 bg-white/5 px-3.5 text-left text-slate-400 ring-1 ring-inset ring-white/10 hover:bg-white/10 md:flex">
            <Icon name="search" size={16} /><span className="min-w-0 flex-1 truncate text-sm">Search servers, containers, apps…</span>
            <kbd className="rounded border border-white/15 px-1.5 py-0.5 font-sans text-[11px] text-slate-400">⌘K</kbd>
          </button>
        }
        actions={<>
          <button type="button" onClick={() => setPalette(true)} aria-label="Search (Ctrl K)" className={`${BAR_BTN} border-0 bg-transparent md:hidden`}><Icon name="search" size={18} /></button>
          {status && (
            <span className="hidden items-center gap-1.5 pr-2 text-xs font-semibold text-slate-300 xl:flex">
              <span className={`h-2 w-2 rounded-full ${status.tone === 'g' ? 'bg-emerald-400' : status.tone === 'y' ? 'bg-amber-400' : 'bg-rose-400'}`} aria-hidden="true" />
              {status.label}
            </span>
          )}
          {me?.organization?.name && (
            <Link to="/admin/settings" title="Organisation settings"
              className="mr-1 hidden flex-none items-center gap-2 rounded-lg bg-white/10 px-2 py-1.5 text-sm font-semibold text-white no-underline hover:bg-white/15 2xl:flex">
              <span className="grid h-[22px] w-[22px] place-content-center rounded-md bg-blue-600 text-xs text-white" aria-hidden="true">{me.organization.name.slice(0, 1).toUpperCase()}</span>
              <span className="max-w-[12rem] truncate">{me.organization.name}</span>
            </Link>
          )}
          <Link to="/admin/catalog" title="Install an application" aria-label="Install an application" className={`${BAR_BTN} hidden sm:grid`}>
            <Icon name="plus" size={20} />
          </Link>
          {isStaff(me) && <AppLauncher closeKey={pathname} />}
          {actions}
          <ThemeButton adapter={themeAdapter} />
          {/* The shared profile menu (admin-shell 0.1.9): My Profile and Account & Security on the WorkSuite account
              (OneAuth); the panel's own account page (2FA, API tokens), settings, users and finance; sign-out ends
              the panel session and then OneAuth's (lib/auth logout). */}
          <UserProfileMenu
            name={me?.user?.name ?? ''}
            email={me?.user?.email ? String(me.user.email) : undefined}
            role={role}
            org={me?.organization?.name}
            presence="online"
            closeKey={pathname}
            items={{
              organization: { href: '/admin/users', label: 'Users & Teams' },
              billing: { href: '/admin/finance', allowed: me?.role === 'super_admin' },
              settings: { href: '/admin/settings' },
              help: { href: 'https://developer.worksuitecloud.com/' },
            }}
            links={[{ href: '/admin/account', label: 'Panel account & API tokens', icon: 'key' }]}
            orgs={orgs}
            currentOrgId={me?.organization?.id}
            onSwitchOrg={(id) => void switchOrg(id)}
            theme={themeAdapter}
            onSignOut={() => logout()}
          />
        </>}
      >
        <div className="flex min-w-0 flex-col gap-6">
          <PageBody />
        </div>
        <CommandPalette pages={pages} open={palette} setOpen={setPalette} remote />
      </ShellFrame>
    </ShellRouterProvider>
  )
}
