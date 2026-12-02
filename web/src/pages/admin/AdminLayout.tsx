import { useLocation, useNavigate } from 'react-router'
import { AppShell, Icons, type NavSection } from '@worksuite/react'
import { ICONS } from '../../components/Icon'
import { PageBody } from '../../components/PageBody'
import { useList } from '../../api/hooks'
import type { R } from '../../lib/util'
import { RouterLink } from '../../lib/panelClient'

/**
 * CloudPanel's administration area inside the shared WorkSuite shell (@worksuite/react AppShell): the header with
 * search, quick actions, notifications (active alerts), help, language, theme, organisation switcher and user menu,
 * the universal app launcher and the sidebar all come from WorkSuite UI. The panel supplies only its navigation:
 * nine sections, each with its pages.
 */
/** A menu page: `end` pages only match exactly (an overview whose children are siblings). */
export interface AdminPage { label: string; to: string; end?: boolean; icon?: string }
export interface AdminSection { id: string; label: string; icon: string; desc: string; items: AdminPage[] }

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
  { id: 'security', label: 'Security', icon: 'shield', desc: 'Firewall, antivirus and SSH access', items: [
    { label: 'Firewall', to: '/admin/firewall', icon: 'shield' },
    { label: 'Antivirus', to: '/admin/antivirus', icon: 'shield' },
    { label: 'SSH Access Management', to: '/admin/ssh-access', icon: 'user' },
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
    { label: 'Role Manager', to: '/admin/roles', icon: 'shield' },
    { label: 'Settings', to: '/admin/settings', icon: 'gear' },
    { label: 'Third-party services', to: '/admin/services', icon: 'share' },
    { label: 'Account', to: '/admin/account', icon: 'user' },
  ] },
]

/**
 * ADMIN_SECTIONS as the shell's navigation: each section is one entry of the labelled rail, its pages the section
 * menu beside it ("settings" sits at the bottom of the rail).
 */
export const SHELL_SECTIONS: NavSection[] = [{
  id: 'admin',
  items: ADMIN_SECTIONS.map((s) => ({
    id: s.id, label: s.label, icon: ICONS[s.icon] ?? Icons.LayoutGrid,
    children: s.items.map((i) => ({ id: i.to, label: i.label, href: i.to, icon: ICONS[i.icon ?? 'grid'] ?? Icons.LayoutGrid })),
  })),
}]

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
export const ADMIN_NAV: (AdminPage & { group?: string })[] = ADMIN_SECTIONS.flatMap((s) =>
  s.items.map((it, i) => (i === 0 ? { ...it, group: s.label } : it)))

/** A status light that cannot show a problem is worse than none, so it is derived from the newest heartbeat. */
function ControlPlane() {
  const { rows: servers } = useList<R>('/servers', undefined, { refetchInterval: 30000 })
  const newest = servers.reduce<number>((max, s) => {
    const t = s.last_heartbeat_at ? Date.parse(String(s.last_heartbeat_at)) : 0
    return t > max ? t : max
  }, 0)
  const ageSec = newest ? (Date.now() - newest) / 1000 : Infinity
  const status = servers.length === 0
    ? { label: 'No agents connected', tone: 'bg-warning' }
    : ageSec < 90 ? { label: 'Agents live', tone: 'bg-success' }
    : ageSec < 600 ? { label: 'Agent heartbeats delayed', tone: 'bg-warning' }
    : { label: 'Agent heartbeats stale', tone: 'bg-danger' }
  return (
    <div className="rounded-lg border border-border bg-surface-sunken p-3">
      <div className="text-xs text-fg-muted">Control plane</div>
      <div className="mt-1.5 flex items-center gap-2 text-sm font-semibold text-fg">
        <span aria-hidden="true" className={`h-2 w-2 rounded-full ${status.tone}`} />{status.label}
      </div>
    </div>
  )
}

export function AdminLayout() {
  const { pathname } = useLocation()
  const navigate = useNavigate()
  const cur = currentItem(pathname)
  return (
    <AppShell
      appName="CloudPanel"
      badge="admin"
      // Owner 2026-12-02: every page uses the full width (no centred max-width column).
      fluid
      homeHref="/admin"
      navigation={SHELL_SECTIONS}
      // A page outside the menu (e.g. one customer) still lights its section's rail entry.
      isNavActive={(item) => (cur.to ? item.id === cur.to : item.id === ADMIN_SECTIONS[cur.section]?.id)}
      linkComponent={RouterLink}
      search={{ onNavigate: (r) => navigate(r.url) }}
      quickActions={[
        { id: 'install', label: 'Install an application', icon: Icons.Store, onSelect: () => navigate('/admin/catalog') },
        { id: 'server', label: 'Add a server', icon: Icons.Server, onSelect: () => navigate('/admin/servers?add=1') },
        { id: 'project', label: 'New project', icon: Icons.Layers, onSelect: () => navigate('/admin/projects') },
      ]}
      helpLinks={[{ id: 'docs', label: 'Developer documentation', href: 'https://developer.worksuitecloud.com/' }]}
      userMenuItems={[
        { id: 'account', label: 'Panel account & API tokens', href: '/admin/account', icon: Icons.KeyRound },
        { id: 'users', label: 'Users & Teams', href: '/admin/users', icon: Icons.Users },
        { id: 'settings', label: 'Panel settings', href: '/admin/settings', icon: Icons.Settings },
      ]}
      notificationSettingsUrl="/admin/settings"
      sidebarFooter={<ControlPlane />}
    >
      <div className="flex min-w-0 flex-col gap-6">
        <PageBody />
      </div>
    </AppShell>
  )
}
