import { useNavigate } from 'react-router'
import { AlertBell, Shell, type NavSection } from '../../components/Shell'
import { useList } from '../../api/hooks'
import { ago } from '../../lib/format'
import type { R } from '../../lib/util'

/**
 * Six primary categories: the rail entries of the WorkSuite admin shell, each opening its section menu.
 * `icon` is an @worksuite/admin-shell icon name.
 */
export interface AdminSection extends NavSection { desc: string }

export const ADMIN_SECTIONS: AdminSection[] = [
  { id: 'dashboard', label: 'Home', title: 'Dashboard', icon: 'dashboard', desc: 'Fleet health, alerts and quick actions', items: [
    { label: 'Overview', to: '/admin', end: true },
    { label: 'Monitoring', to: '/admin/monitoring' },
  ] },
  { id: 'deploy', label: 'Deploy', icon: 'rocket', desc: 'Applications, stacks, containers and images', items: [
    { label: 'Applications', to: '/admin/applications' },
    { label: 'App Catalogue', to: '/admin/catalog' },
    { label: 'Compose Stacks', to: '/admin/compose' },
    { label: 'Containers', to: '/admin/containers' },
    { label: 'Images & Registry', to: '/admin/images' },
  ] },
  { id: 'resources', label: 'Resources', icon: 'server', desc: 'Servers, databases, storage and networks', items: [
    { label: 'Servers', to: '/admin/servers' },
    { label: 'Databases', to: '/admin/databases' },
    { label: 'Volumes & Storage', to: '/admin/volumes' },
    { label: 'Networks', to: '/admin/networks' },
  ] },
  { id: 'hosting', label: 'Hosting', icon: 'globe', desc: 'Domains, packages and hosting customers', items: [
    { label: 'Domains & SSL', to: '/admin/domains' },
    { label: 'Firewall', to: '/admin/firewall' },
    { label: 'Packages', to: '/admin/packages' },
    { label: 'Hosting Customers', to: '/admin/customers' },
  ] },
  { id: 'operations', label: 'Operations', icon: 'activity', desc: 'Backups, logs and scheduled work', items: [
    { label: 'Backups', to: '/admin/backups' },
    { label: 'Logs & Terminal', to: '/admin/logs' },
    { label: 'Automation', to: '/admin/automation' },
  ] },
  { id: 'settings', label: 'Settings', icon: 'settings', desc: 'Users, permissions and configuration', items: [
    { label: 'Users & Teams', to: '/admin/users' },
    { label: 'Settings', to: '/admin/settings' },
    { label: 'Account', to: '/admin/account' },
  ] },
]

/** Active, unacknowledged alerts: the Monitoring badge and the shell's bell. */
function useActiveAlerts() {
  const { rows } = useList<R>('/alerts', { status: 'active' }, { refetchInterval: 30000 })
  return rows.filter((a) => !a.acknowledged_at && a.status !== 'resolved')
}

export function AdminLayout() {
  const navigate = useNavigate()
  // A status light that cannot show a problem is worse than none, so derive it
  // from the newest heartbeat rather than hard-coding green.
  const { rows: servers } = useList<R>('/servers', undefined, { refetchInterval: 30000 })
  const alerts = useActiveAlerts()
  const newest = servers.reduce<number>((max, s) => {
    const t = s.last_heartbeat_at ? Date.parse(String(s.last_heartbeat_at)) : 0
    return t > max ? t : max
  }, 0)
  const ageSec = newest ? (Date.now() - newest) / 1000 : Infinity
  const status = servers.length === 0
    ? { label: 'No agents', tone: 'y' as const }
    : ageSec < 90 ? { label: 'Live', tone: 'g' as const }
    : ageSec < 600 ? { label: 'Delayed', tone: 'y' as const }
    : { label: 'Stale', tone: 'r' as const }
  const sections = ADMIN_SECTIONS.map((sec) => ({
    ...sec,
    items: sec.items.map((it) => (it.to === '/admin/monitoring' && alerts.length ? { ...it, badge: alerts.length } : it)),
  }))

  return (
    <Shell sections={sections} badge="Admin" homeLabel="WorkSuite CloudPanel Admin home" home="/admin"
      railLabel="CloudPanel sections" collapseKey="cloudpanel-admin-menu-collapsed" settings="/admin/settings"
      bell={<AlertBell
        alerts={alerts.map((a) => ({
          id: String(a.id), read: false,
          title: String(a.title ?? a.rule_name ?? a.name ?? 'Alert'),
          body: a.detail ?? a.message ?? null,
          time: a.triggered_at ?? a.created_at ? ago(a.triggered_at ?? a.created_at) : undefined,
        }))}
        onOpen={() => navigate('/admin/monitoring')} />}
      profile={{ settings: { href: '/admin/settings' }, organization: { href: '/admin/users' } }}
      menuHeader={
        <div className="p-3 rounded-[10px] bg-head border border-line">
          <div className="text-xs text-muted">Control plane</div>
          <div className="flex items-center gap-2 mt-1 text-[13px] font-semibold">
            <span aria-hidden="true" className={`w-2 h-2 rounded-full ${status.tone === 'g' ? 'bg-g-fg' : status.tone === 'y' ? 'bg-y-fg' : 'bg-r-fg'}`} />
            Agents: {status.label}
          </div>
        </div>
      } />
  )
}
