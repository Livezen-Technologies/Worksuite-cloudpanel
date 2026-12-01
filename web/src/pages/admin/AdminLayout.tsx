import { Link, useLocation } from 'react-router'
import type { ShellSection } from '@worksuite/admin-shell'
import type { NavItem } from '../../components/Shell'
import { AdminShell } from '../../components/AdminShell'
import { Icon } from '../../components/Icon'
import { useList } from '../../api/hooks'
import type { R } from '../../lib/util'

/**
 * Eight primary categories. The rail switches between them; the sidebar shows
 * only the items of the one in view, so a category's contents stay together
 * instead of competing with every other area for attention.
 */
export interface AdminSection { id: string; label: string; icon: string; desc: string; items: NavItem[] }

export const ADMIN_SECTIONS: AdminSection[] = [
  { id: 'dashboard', label: 'Dashboard', icon: 'grid', desc: 'Fleet health, alerts and quick actions', items: [
    { label: 'Overview', to: '/admin', end: true, icon: 'grid' },
    { label: 'Monitoring', to: '/admin/monitoring', icon: 'pulse' },
    { label: 'Uptime', to: '/admin/uptime', icon: 'clock' },
    { label: 'AI DevOps', to: '/admin/devops', icon: 'pulse' },
  ] },
  { id: 'deploy', label: 'Deploy', icon: 'rocket', desc: 'Applications, stacks, containers and images', items: [
    { label: 'Applications', to: '/admin/applications', icon: 'rocket' },
    { label: 'Projects', to: '/admin/projects', icon: 'layers' },
    { label: 'Git sources', to: '/admin/git', icon: 'share' },
    { label: 'AI & MCP', to: '/admin/ai', icon: 'pulse' },
    { label: 'App Catalogue', to: '/admin/catalog', icon: 'store' },
    { label: 'Compose Stacks', to: '/admin/compose', icon: 'layers' },
    { label: 'Containers', to: '/admin/containers', icon: 'box' },
    { label: 'Images & Registry', to: '/admin/images', icon: 'image' },
  ] },
  { id: 'resources', label: 'Resources', icon: 'server', desc: 'Servers, files, databases, storage and networks', items: [
    { label: 'Servers', to: '/admin/servers', icon: 'server' },
    { label: 'Cluster', to: '/admin/cluster', icon: 'layers' },
    { label: 'Kubernetes', to: '/admin/kubernetes', icon: 'grid' },
    { label: 'System services', to: '/admin/system-services', icon: 'gear' },
    { label: 'Databases', to: '/admin/databases', icon: 'db' },
    { label: 'File manager', to: '/admin/files', icon: 'file' },
    { label: 'Volumes & Storage', to: '/admin/volumes', icon: 'disk' },
    { label: 'Networks', to: '/admin/networks', icon: 'share' },
    { label: 'Private network', to: '/admin/private-network', icon: 'shield' },
  ] },
  { id: 'hosting', label: 'Hosting', icon: 'globe', desc: 'Domains, DNS, mail, packages and hosting customers', items: [
    { label: 'Domains & SSL', to: '/admin/domains', icon: 'globe' },
    { label: 'DNS zones', to: '/admin/dns', icon: 'globe' },
    { label: 'Project domains', to: '/admin/project-domains', icon: 'globe' },
    { label: 'WordPress', to: '/admin/wordpress', icon: 'rocket' },
    { label: 'Migrations', to: '/admin/migrations', icon: 'archive' },
    { label: 'Mail', to: '/admin/mail', icon: 'bell' },
    { label: 'Public pages', to: '/admin/public-pages', icon: 'file' },
    { label: 'Sales leads', to: '/admin/leads', icon: 'file' },
    { label: 'Partner provisioning', to: '/admin/partners', icon: 'share' },
  ] },
  { id: 'security', label: 'Security', icon: 'shield', desc: 'Firewall and antivirus', items: [
    { label: 'Firewall', to: '/admin/firewall', icon: 'shield' },
    { label: 'Antivirus', to: '/admin/antivirus', icon: 'shield' },
  ] },
  { id: 'operations', label: 'Operations', icon: 'pulse', desc: 'Backups, logs and scheduled work', items: [
    { label: 'Backups', to: '/admin/backups', icon: 'archive' },
    { label: 'Logs & Terminal', to: '/admin/logs', icon: 'file' },
    { label: 'Automation', to: '/admin/automation', icon: 'clock' },
    { label: 'Cron & scheduler', to: '/admin/cron', icon: 'clock' },
  ] },
  { id: 'finance', label: 'Finance', icon: 'wallet', desc: 'Invoices, payments, refunds, subscriptions and revenue', items: [
    { label: 'Overview', to: '/admin/finance', end: true, icon: 'wallet' },
    { label: 'Invoices', to: '/admin/finance/invoices', icon: 'file' },
    { label: 'Payments', to: '/admin/finance/payments', icon: 'wallet' },
    { label: 'Refunds', to: '/admin/finance/refunds', icon: 'share' },
    { label: 'Subscriptions', to: '/admin/finance/subscriptions', icon: 'clock' },
    { label: 'Packages & Plans', to: '/admin/packages', icon: 'tag' },
    { label: 'Billing Profiles', to: '/admin/finance/billing-profiles', icon: 'users' },
    { label: 'Transactions', to: '/admin/finance/transactions', icon: 'layers' },
    { label: 'Payment Gateways', to: '/admin/finance/gateways', icon: 'share' },
    { label: 'Reports', to: '/admin/finance/reports', icon: 'chart' },
    { label: 'Finance Settings', to: '/admin/finance/settings', icon: 'gear' },
  ] },
  { id: 'customers', label: 'Customers', icon: 'users', desc: 'Accounts, companies, contacts and groups', items: [
    { label: 'Overview', to: '/admin/customers/overview', icon: 'chart' },
    { label: 'All Customers', to: '/admin/customers', end: true, icon: 'users' },
    { label: 'Companies', to: '/admin/customers/companies', icon: 'store' },
    { label: 'Contacts', to: '/admin/customers/contacts', icon: 'user' },
    { label: 'Customer Groups', to: '/admin/customers/groups', icon: 'tag' },
  ] },
  { id: 'settings', label: 'Settings', icon: 'gear', desc: 'Users, permissions and configuration', items: [
    { label: 'Users & Teams', to: '/admin/users', icon: 'users' },
    { label: 'Settings', to: '/admin/settings', icon: 'gear' },
    { label: 'Third-party services', to: '/admin/services', icon: 'share' },
    { label: 'Account', to: '/admin/account', icon: 'user' },
  ] },
]

/** Rail icons from the shared layout's set, per section id. */
const SHELL_ICON: Record<string, string> = {
  dashboard: 'dashboard', deploy: 'rocket', resources: 'server', hosting: 'globe', security: 'shield',
  operations: 'activity', finance: 'card', customers: 'users', settings: 'settings',
}

/** ADMIN_SECTIONS as the shared layout's rail (label + icon) and section menus (title + pages). */
export const SHELL_SECTIONS: ShellSection[] = ADMIN_SECTIONS.map((s) => ({
  label: s.label, title: s.label, icon: SHELL_ICON[s.id] ?? 'dashboard', rows: s.items.map((i) => ({ href: i.to, label: i.label })),
}))

/** The menu link of the page in view: the longest matching item (an `end` item only matches exactly). */
export function currentItem(pathname: string): { section: number; to?: string } {
  let best = { section: 0, to: undefined as string | undefined, len: 0 }
  ADMIN_SECTIONS.forEach((sec, si) => sec.items.forEach((i) => {
    const hit = pathname === i.to || (!i.end && pathname.startsWith(i.to + '/'))
    if (hit && i.to.length > best.len) best = { section: si, to: i.to, len: i.to.length }
  }))
  // A page under an `end` item (e.g. /admin/finance/x not in the menu) still lights its section.
  if (!best.to) ADMIN_SECTIONS.forEach((sec, si) => sec.items.forEach((i) => {
    if (pathname.startsWith(i.to + '/') && i.to.length > best.len) best = { section: si, to: undefined, len: i.to.length }
  }))
  return { section: best.section, to: best.to }
}

/** Flat list (all admin pages, each section's first item carrying its heading). */
export const ADMIN_NAV: NavItem[] = ADMIN_SECTIONS.flatMap((s) =>
  s.items.map((it, i) => (i === 0 ? { ...it, group: s.label } : it)))

function AlertsBell() {
  const { rows } = useList<R>('/alerts', { status: 'active' }, { refetchInterval: 30000 })
  const n = rows.filter((a) => !a.acknowledged_at && a.status !== 'resolved').length
  return (
    <Link to="/admin/monitoring" aria-label={n ? `Alerts, ${n} active` : 'Alerts'} title="Alerts" className="relative grid size-9 place-content-center rounded-full text-slate-300 no-underline hover:bg-white/10 hover:text-white">
      <Icon name="bell" size={20} />
      {n > 0 && (
        <span aria-hidden="true" className="absolute right-0.5 top-0.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-rose-600 px-1 text-[10px] font-bold leading-none text-white ring-2 ring-[#111827]">
          {n > 99 ? '99+' : n}
        </span>
      )}
    </Link>
  )
}

export function AdminLayout() {
  const { pathname } = useLocation()
  // A status light that cannot show a problem is worse than none, so derive it
  // from the newest heartbeat rather than hard-coding green.
  const { rows: servers } = useList<R>('/servers', undefined, { refetchInterval: 30000 })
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
  const cur = currentItem(pathname)
  return <AdminShell sections={SHELL_SECTIONS} active={cur.section} current={cur.to} status={status} actions={<AlertsBell />} />
}
