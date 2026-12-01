import { useMemo, useState, type ReactNode } from 'react'
import { Link, useLocation, useNavigate } from 'react-router'
import { NotificationBell, ShellFrame, ShellRouterProvider, UserProfileMenu, type ShellLinkProps, type ShellNotification, type ShellSection, type ThemeAdapter } from '@worksuite/admin-shell'
import { Icon } from './Icon'
import { Modal } from './Overlay'
import { CommandPalette, type PageLink } from './CommandPalette'
import { PageBody } from './Shell'
import { useTheme } from '../lib/theme'
import { useAuth } from '../lib/auth'
import { useList } from '../api/hooks'
import { errorMessage } from '../api/client'
import { ago } from '../lib/format'
import type { R } from '../lib/util'

/**
 * The customer portal's frame (/app): the same shared WorkSuite layout (@worksuite/admin-shell ShellFrame) as the
 * admin's AdminShell, with the portal's own sections, search over its pages, its open incidents in the bell and the
 * customer profile menu (theme choice, organisations, billing). No app launcher: that is for platform staff.
 */

const RouterLink = ({ href, ...p }: ShellLinkProps) => <Link to={href} {...p} />

const BAR_BTN = 'grid size-9 place-content-center rounded-full text-slate-300 no-underline hover:bg-white/10 hover:text-white'

/** Open incidents (GET /app/incidents, tenant-scoped) as bell items; the Home page lists the same rows. */
export function incidentNotifications(rows: R[]): ShellNotification[] {
  return rows.slice(0, 20).map((r, i) => ({
    id: String(r.id ?? i),
    title: String(r.resource ? `${r.title ?? 'Incident'} · ${r.resource}` : r.title ?? 'Incident'),
    body: (r.message ?? null) as string | null,
    time: ago((r.started_at ?? r.created_at) as string | undefined),
    read: !!r.resolved_at || r.status === 'resolved',
  }))
}

function IncidentsBell() {
  const navigate = useNavigate()
  const { rows } = useList<R>('/app/incidents', undefined, { refetchInterval: 60000 })
  const items = incidentNotifications(rows)
  return <NotificationBell onDark unread={items.filter((n) => !n.read).length} items={items} onOpen={() => navigate('/app')} />
}

/** Names a new organisation and moves the session into it. */
function CreateOrgModal({ open, onClose }: { open: boolean; onClose: () => void }) {
  const { createOrg } = useAuth()
  const [name, setName] = useState('')
  const [busy, setBusy] = useState(false)
  const [err, setErr] = useState<string | null>(null)
  const nav = useNavigate()
  const submit = async () => {
    setBusy(true); setErr(null)
    try {
      await createOrg(name.trim())
      onClose()
      // The whole query cache was just dropped, so land somewhere that refetches.
      nav('/app')
    } catch (e) { setErr(errorMessage(e)) } finally { setBusy(false) }
  }
  return (
    <Modal open={open} onClose={onClose} title="Create an organisation"
      subtitle="A separate workspace with its own apps, domains and billing. You will be its owner, and this session switches to it."
      footer={<>
        <button type="button" className="btn" onClick={onClose} disabled={busy}>Cancel</button>
        <button type="button" className="btn btn-primary" disabled={busy || name.trim().length < 2} onClick={submit}>{busy ? 'Creating…' : 'Create organisation'}</button>
      </>}>
      <label className="block text-sm font-medium" htmlFor="new-org-name">Organisation name</label>
      <input id="new-org-name" className="input mt-1.5 w-full" value={name} autoFocus maxLength={120}
        onChange={(e) => setName(e.target.value)} onKeyDown={(e) => { if (e.key === 'Enter' && name.trim().length >= 2 && !busy) submit() }} />
      {err && <p className="mt-2 mb-0 text-sm text-danger">{err}</p>}
    </Modal>
  )
}

export function PortalShell({ sections, active, current, menuHeader, bell = true }: {
  sections: ShellSection[]
  active: number
  /** The menu link of the page in view (longest match), or undefined. */
  current?: string
  /** Above the section menu and in the phone drawer (the plan box). */
  menuHeader?: ReactNode
  /** The open-incidents bell (tests of the menu alone turn it off). */
  bell?: boolean
}) {
  const { me, logout, switchOrg } = useAuth()
  const { theme, pref, setPref } = useTheme()
  const navigate = useNavigate()
  const { pathname } = useLocation()
  const [palette, setPalette] = useState(false)
  const [newOrg, setNewOrg] = useState(false)
  const router = useMemo(() => ({ Link: RouterLink, navigate: (href: string) => navigate(href) }), [navigate])
  // In the portal the theme is a choice of three in the profile menu, so there is no two-state bar button beside it.
  const themeAdapter = useMemo<ThemeAdapter>(() => ({ read: () => theme, write: (t) => setPref(t), pref: () => pref, setPref }), [theme, pref, setPref])
  const pages: PageLink[] = sections.flatMap((s) => s.rows.flatMap((r) => ('href' in r ? [{ label: r.label, to: r.href }] : [])))
  const role = me?.role ? String(me.role).replace(/_/g, ' ').replace(/\b\w/g, (c) => c.toUpperCase()) : undefined
  return (
    <ShellRouterProvider router={router}>
      <ShellFrame
        home={{ href: '/app', label: 'WorkSuite CloudPanel home', badge: 'Console', tag: 'PANEL', tagClass: 'bg-sky-500/15 text-sky-300 ring-sky-400/30', logo: '/worksuite-logo-dark.png' }}
        sections={sections}
        active={active}
        isCurrent={(href) => href === current}
        railLabel="My Cloud areas"
        collapseKey="dmp.portalMenuCollapsed"
        menuHeader={menuHeader}
        search={
          <button type="button" onClick={() => setPalette(true)} aria-label="Search (Ctrl K)"
            className="hidden h-10 w-full max-w-xl items-center gap-2.5 rounded-full border-0 bg-white/5 px-3.5 text-left text-slate-400 ring-1 ring-inset ring-white/10 hover:bg-white/10 md:flex">
            <Icon name="search" size={16} /><span className="min-w-0 flex-1 truncate text-sm">Go to a page…</span>
            <kbd className="rounded border border-white/15 px-1.5 py-0.5 font-sans text-[11px] text-slate-400">⌘K</kbd>
          </button>
        }
        actions={<>
          <button type="button" onClick={() => setPalette(true)} aria-label="Search (Ctrl K)" className={`${BAR_BTN} border-0 bg-transparent md:hidden`}><Icon name="search" size={18} /></button>
          {bell && <IncidentsBell />}
          <UserProfileMenu
            name={me?.user?.name ?? ''}
            email={me?.user?.email ? String(me.user.email) : undefined}
            role={role}
            org={me?.organization?.name}
            presence="online"
            closeKey={pathname}
            items={{
              organization: { onSelect: () => setNewOrg(true), label: 'Create an organization' },
              billing: { href: '/app/billing' },
              help: { href: 'https://developer.worksuitecloud.com/' },
            }}
            links={[{ href: '/app/account', label: 'My Account', icon: 'key' }]}
            orgs={(me?.organizations ?? []).map((o) => ({ id: o.id, name: o.name ?? o.id }))}
            currentOrgId={me?.organization?.id}
            onSwitchOrg={(id) => { if (id !== me?.organization?.id) void switchOrg(id) }}
            theme={themeAdapter}
            onSignOut={() => logout()}
          />
        </>}
      >
        {/* Customers are often on phones and tablets: 44 px buttons and inputs (.panel-touch). */}
        <div className="panel-touch flex min-w-0 flex-col gap-6">
          <PageBody />
        </div>
        <CommandPalette pages={pages} open={palette} setOpen={setPalette} remote={false} />
        <CreateOrgModal open={newOrg} onClose={() => setNewOrg(false)} />
      </ShellFrame>
    </ShellRouterProvider>
  )
}
