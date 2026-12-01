import { Link, Outlet, useNavigate } from 'react-router'
import { Icon } from '@worksuite/admin-shell'
import { useList } from '../../api/hooks'
import { useAuth } from '../../lib/auth'
import type { R } from '../../lib/util'
import { AppShell, toNotifications } from '../../shell/AppShell'

export { ADMIN_SECTIONS } from '../../shell/nav'

type Status = { label: string; tone: 'g' | 'y' | 'r' }

/** A status light that cannot show a problem is worse than none, so it is derived from the newest heartbeat. */
function useAgentStatus(): Status {
  const { rows: servers } = useList<R>('/servers', undefined, { refetchInterval: 30000 })
  const newest = servers.reduce<number>((max, s) => {
    const t = s.last_heartbeat_at ? Date.parse(String(s.last_heartbeat_at)) : 0
    return t > max ? t : max
  }, 0)
  const ageSec = newest ? (Date.now() - newest) / 1000 : Infinity
  return servers.length === 0 ? { label: 'No agents', tone: 'y' }
    : ageSec < 90 ? { label: 'Live', tone: 'g' }
    : ageSec < 600 ? { label: 'Delayed', tone: 'y' }
    : { label: 'Stale', tone: 'r' }
}

const DOT = { g: 'bg-emerald-400', y: 'bg-amber-400', r: 'bg-rose-500' }

/** Which tenant the session is acting as (the panel spans tenants for staff), and the control plane's state. */
function MenuHeader({ status }: { status: Status }) {
  const { me } = useAuth()
  return (
    <div className="flex flex-col gap-2">
      {me?.organization?.name && (
        <Link to="/admin/settings" title="Organisation settings"
          className="flex items-center gap-2 rounded-lg px-2 py-1.5 text-sm font-semibold text-slate-900 no-underline ring-1 ring-inset ring-slate-200 hover:bg-slate-50 dark:text-slate-100 dark:ring-slate-700 dark:hover:bg-slate-800">
          <span className="grid size-6 place-content-center rounded-md bg-blue-600 text-xs text-white" aria-hidden="true">{me.organization.name.slice(0, 1).toUpperCase()}</span>
          <span className="min-w-0 flex-1 truncate">{me.organization.name}</span>
        </Link>
      )}
      <div className="flex items-center gap-2 px-2 text-xs text-slate-500 dark:text-slate-400">
        <span aria-hidden="true" className={`size-2 rounded-full ${DOT[status.tone]}`} />Control plane · agents {status.label.toLowerCase()}
      </div>
    </div>
  )
}

export function AdminLayout() {
  const navigate = useNavigate()
  const status = useAgentStatus()
  const { rows: alerts } = useList<R>('/alerts', { status: 'active' }, { refetchInterval: 30000 })
  const active = alerts.filter((a) => !a.acknowledged_at && a.status !== 'resolved')

  return (
    <AppShell area="admin"
      bell={{
        unread: active.length,
        items: toNotifications(alerts, (a) => !!a.acknowledged_at || a.status === 'resolved'),
        onOpen: () => navigate('/admin/monitoring'),
        viewAllHref: '/admin/monitoring',
      }}
      menuHeader={<MenuHeader status={status} />}
      extraActions={<>
        <span className="hidden items-center gap-1.5 pr-2 text-xs font-semibold text-slate-400 xl:flex" title="Newest agent heartbeat">
          <span className={`size-2 rounded-full ${DOT[status.tone]}`} aria-hidden="true" />{status.label}
        </span>
        <Link to="/admin/catalog" title="Install an application" aria-label="Install an application"
          className="rounded-full p-2 text-slate-300 no-underline hover:bg-white/10 hover:text-white">
          <Icon name="plus" className="size-5" />
        </Link>
      </>}>
      <Outlet />
    </AppShell>
  )
}
