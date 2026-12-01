import { Shell, type NavItem } from '../../components/Shell'
import { useList } from '../../api/hooks'
import type { R } from '../../lib/util'

/**
 * Six primary categories, shown as the sections of WorkSuite UI's shared
 * sidebar. `icon` is the panel's own name (mobile drawer, command palette);
 * `wsIcon` is the navIcons name the shared sidebar draws.
 */
export interface AdminSection { id: string; label: string; icon: string; desc: string; items: NavItem[] }

export const ADMIN_SECTIONS: AdminSection[] = [
  { id: 'dashboard', label: 'Dashboard', icon: 'grid', desc: 'Fleet health, alerts and quick actions', items: [
    { label: 'Overview', to: '/admin', end: true, icon: 'grid', wsIcon: 'LayoutDashboard' },
    { label: 'Monitoring', to: '/admin/monitoring', icon: 'pulse', wsIcon: 'Activity' },
  ] },
  { id: 'deploy', label: 'Deploy', icon: 'rocket', desc: 'Applications, stacks, containers and images', items: [
    { label: 'Applications', to: '/admin/applications', icon: 'rocket', wsIcon: 'Boxes' },
    { label: 'App Catalogue', to: '/admin/catalog', icon: 'store', wsIcon: 'Store' },
    { label: 'Compose Stacks', to: '/admin/compose', icon: 'layers', wsIcon: 'ListTree' },
    { label: 'Containers', to: '/admin/containers', icon: 'box', wsIcon: 'Package' },
    { label: 'Images & Registry', to: '/admin/images', icon: 'image', wsIcon: 'Files' },
  ] },
  { id: 'resources', label: 'Resources', icon: 'server', desc: 'Servers, databases, storage and networks', items: [
    { label: 'Servers', to: '/admin/servers', icon: 'server', wsIcon: 'Server' },
    { label: 'Databases', to: '/admin/databases', icon: 'db', wsIcon: 'Database' },
    { label: 'Volumes & Storage', to: '/admin/volumes', icon: 'disk', wsIcon: 'HardDrive' },
    { label: 'Networks', to: '/admin/networks', icon: 'share', wsIcon: 'Plug' },
  ] },
  { id: 'hosting', label: 'Hosting', icon: 'globe', desc: 'Domains, packages and hosting customers', items: [
    { label: 'Domains & SSL', to: '/admin/domains', icon: 'globe', wsIcon: 'Globe' },
    { label: 'Firewall', to: '/admin/firewall', icon: 'shield', wsIcon: 'ShieldCheck' },
    { label: 'Packages', to: '/admin/packages', icon: 'tag', wsIcon: 'Tag' },
    { label: 'Hosting Customers', to: '/admin/customers', icon: 'users', wsIcon: 'Handshake' },
  ] },
  { id: 'operations', label: 'Operations', icon: 'pulse', desc: 'Backups, logs and scheduled work', items: [
    { label: 'Backups', to: '/admin/backups', icon: 'archive', wsIcon: 'Archive' },
    { label: 'Logs & Terminal', to: '/admin/logs', icon: 'file', wsIcon: 'FileText' },
    { label: 'Automation', to: '/admin/automation', icon: 'clock', wsIcon: 'Clock' },
  ] },
  { id: 'settings', label: 'Settings', icon: 'gear', desc: 'Users, permissions and configuration', items: [
    { label: 'Users & Teams', to: '/admin/users', icon: 'users', wsIcon: 'Users' },
    { label: 'Settings', to: '/admin/settings', icon: 'gear', wsIcon: 'Settings' },
    { label: 'Account', to: '/admin/account', icon: 'user', wsIcon: 'User' },
  ] },
]

/** Flat list, still used by the command palette and the mobile drawer. */
export const ADMIN_NAV: NavItem[] = ADMIN_SECTIONS.flatMap((s) =>
  s.items.map((it, i) => (i === 0 ? { ...it, group: s.label } : it)))

/** Active, unacknowledged alerts: shown as the Monitoring badge in the shared sidebar. */
function useActiveAlerts() {
  const { rows } = useList<R>('/alerts', { status: 'active' }, { refetchInterval: 30000 })
  return rows.filter((a) => !a.acknowledged_at && a.status !== 'resolved').length
}

export function AdminLayout() {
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
    id: sec.id, label: sec.label,
    items: sec.items.map((it) => (it.to === '/admin/monitoring' && alerts ? { ...it, badge: alerts > 9 ? '9+' : alerts } : it)),
  }))

  return (
    <Shell sections={sections} label="CloudPanel" home="/admin"
      quickActions={[{ id: '/admin/catalog', label: 'Install an application' }, { id: '/admin/servers', label: 'Add a server' }, { id: 'search', label: 'Search CloudPanel (Ctrl K)' }]}
      sidebarFooter={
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
