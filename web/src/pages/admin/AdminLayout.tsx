import { useLocation, useNavigate } from 'react-router'
import { AppShell, Icons, type NavSection } from '@worksuite/react'
import { ICONS } from '../../components/Icon'
import { PageBody } from '../../components/PageBody'
import { useList, useOne } from '../../api/hooks'
import type { R } from '../../lib/util'
import { RouterLink, panelClient } from '../../lib/panelClient'
import { WorkSuiteTopBar } from '../../components/WorkSuiteTopBar'
import { sessionFromMe } from '../../lib/worksuite'
import { useAuth } from '../../lib/auth'

/**
 * CloudPanel's administration area inside the shared WorkSuite shell (@worksuite/react AppShell): the header with
 * search, quick actions, notifications (active alerts), help, language, theme, organisation switcher and user menu,
 * the universal app launcher and the sidebar all come from WorkSuite UI. The panel supplies only its navigation:
 * ten sections in four rail groups (plus Settings at the bottom), each with its pages under small headings.
 */
/**
 * A menu page: `end` pages only match exactly (an overview whose children are siblings). `group` is the small
 * uppercase heading the page sits under in its section menu; a section's pages either all have one or none do, and
 * pages of one group are listed together.
 */
export interface AdminPage { label: string; to: string; end?: boolean; icon?: string; group?: string }
/** `rail` is the rail group the section belongs to (a divider on the rail, a caption in the phone menu). */
export interface AdminSection { id: string; label: string; icon: string; desc: string; rail: string; items: AdminPage[] }

/** The rail's groups, in order (owner 2026-12-02). Settings is pinned to the bottom of the rail by the shell. */
export const RAIL_GROUPS = ['Overview', 'Infrastructure', 'Operations & security', 'Business', 'Administration'] as const

export const ADMIN_SECTIONS: AdminSection[] = [
  // Owner 2026-12-02: the Attention Center lives in the Dashboard menu (its own rail entry is gone; URLs unchanged).
  { id: 'dashboard', label: 'Dashboard', icon: 'grid', rail: 'Overview', desc: 'Fleet health, attention cases, monitoring and uptime', items: [
    { label: 'Overview', to: '/admin', end: true, icon: 'grid', group: 'Overview' },
    { label: 'Attention Center', to: '/admin/attention', end: true, icon: 'warn', group: 'Overview' },
    { label: 'Monitoring', to: '/admin/monitoring', icon: 'pulse', group: 'Monitoring' },
    { label: 'Uptime', to: '/admin/uptime', icon: 'clock', group: 'Monitoring' },
    { label: 'AI DevOps', to: '/admin/devops', icon: 'pulse', group: 'Monitoring' },
    { label: 'All cases', to: '/admin/attention/cases', icon: 'inbox', group: 'Attention cases' },
    { label: 'My assigned cases', to: '/admin/attention/mine', icon: 'user', group: 'Attention cases' },
    { label: 'Critical incidents', to: '/admin/attention/critical', icon: 'warn', group: 'Attention cases' },
    { label: 'Infrastructure', to: '/admin/attention/infrastructure', icon: 'server', group: 'Attention cases' },
    { label: 'Deployments', to: '/admin/attention/deployments', icon: 'rocket', group: 'Attention cases' },
    { label: 'Security & SSH', to: '/admin/attention/security', icon: 'shield', group: 'Attention cases' },
    { label: 'Hosting & domains', to: '/admin/attention/hosting', icon: 'globe', group: 'Attention cases' },
    { label: 'Finance & billing', to: '/admin/attention/finance', icon: 'wallet', group: 'Attention cases' },
    { label: 'Automation rules', to: '/admin/attention/rules', icon: 'clock', group: 'Attention setup' },
    { label: 'Activity logs', to: '/admin/attention/activity', icon: 'file', group: 'Attention setup' },
    { label: 'Settings', to: '/admin/attention/settings', icon: 'gear', group: 'Attention setup' },
  ] },
  { id: 'deploy', label: 'Deploy', icon: 'rocket', rail: 'Infrastructure', desc: 'Applications, stacks, containers and images', items: [
    { label: 'Applications', to: '/admin/applications', icon: 'rocket', group: 'Applications' },
    { label: 'Projects', to: '/admin/projects', icon: 'layers', group: 'Applications' },
    { label: 'Git sources', to: '/admin/git', icon: 'share', group: 'Applications' },
    { label: 'App Catalogue', to: '/admin/catalog', icon: 'store', group: 'Applications' },
    { label: 'AI & MCP', to: '/admin/ai', icon: 'pulse', group: 'Applications' },
    { label: 'Compose Stacks', to: '/admin/compose', icon: 'layers', group: 'Containers' },
    { label: 'Containers', to: '/admin/containers', icon: 'box', group: 'Containers' },
    { label: 'Images & Registry', to: '/admin/images', icon: 'image', group: 'Containers' },
  ] },
  { id: 'resources', label: 'Resources', icon: 'server', rail: 'Infrastructure', desc: 'Servers, files, databases, storage and networks', items: [
    { label: 'Servers', to: '/admin/servers', icon: 'server', group: 'Compute' },
    { label: 'Cluster', to: '/admin/cluster', icon: 'layers', group: 'Compute' },
    { label: 'Kubernetes', to: '/admin/kubernetes', icon: 'grid', group: 'Compute' },
    { label: 'System services', to: '/admin/system-services', icon: 'gear', group: 'Compute' },
    { label: 'Databases', to: '/admin/databases', icon: 'db', group: 'Data & storage' },
    { label: 'File manager', to: '/admin/files', icon: 'file', group: 'Data & storage' },
    { label: 'Volumes & Storage', to: '/admin/volumes', icon: 'disk', group: 'Data & storage' },
    { label: 'Networks', to: '/admin/networks', icon: 'share', group: 'Networking' },
    { label: 'Private network', to: '/admin/private-network', icon: 'shield', group: 'Networking' },
  ] },
  { id: 'hosting', label: 'Hosting', icon: 'globe', rail: 'Infrastructure', desc: 'Domains, DNS, mail, packages and hosting customers', items: [
    { label: 'Domains & SSL', to: '/admin/domains', icon: 'globe', group: 'Domains' },
    { label: 'DNS zones', to: '/admin/dns', icon: 'globe', group: 'Domains' },
    { label: 'Project domains', to: '/admin/project-domains', icon: 'globe', group: 'Domains' },
    { label: 'WordPress', to: '/admin/wordpress', icon: 'rocket', group: 'Sites & mail' },
    { label: 'Migrations', to: '/admin/migrations', icon: 'archive', group: 'Sites & mail' },
    { label: 'Mail', to: '/admin/mail', icon: 'bell', group: 'Sites & mail' },
    { label: 'Public pages', to: '/admin/public-pages', icon: 'file', group: 'Sites & mail' },
    { label: 'Sales leads', to: '/admin/leads', icon: 'file', group: 'Sales & partners' },
    { label: 'Partner provisioning', to: '/admin/partners', icon: 'share', group: 'Sales & partners' },
  ] },
  { id: 'security', label: 'Security', icon: 'shield', rail: 'Operations & security', desc: 'Firewall, antivirus and SSH access', items: [
    { label: 'Firewall', to: '/admin/firewall', icon: 'shield' },
    { label: 'Antivirus', to: '/admin/antivirus', icon: 'shield' },
    { label: 'SSH Access Management', to: '/admin/ssh-access', icon: 'user' },
  ] },
  { id: 'operations', label: 'Operations', icon: 'pulse', rail: 'Operations & security', desc: 'Backups, logs and scheduled work', items: [
    { label: 'Backups', to: '/admin/backups', icon: 'archive' },
    { label: 'Logs & Terminal', to: '/admin/logs', icon: 'file' },
    { label: 'Automation', to: '/admin/automation', icon: 'clock' },
    { label: 'Cron & scheduler', to: '/admin/cron', icon: 'clock' },
  ] },
  { id: 'approvals', label: 'Approvals', icon: 'check', rail: 'Operations & security', desc: 'Requests that need a second person', items: [
    { label: 'Overview', to: '/admin/approvals', end: true, icon: 'grid' },
    { label: 'Pending', to: '/admin/approvals/pending', icon: 'clock' },
    { label: 'History', to: '/admin/approvals/history', icon: 'archive' },
    { label: 'Approval types', to: '/admin/approvals/settings', icon: 'gear' },
  ] },
  { id: 'finance', label: 'Finance', icon: 'wallet', rail: 'Business', desc: 'Invoices, payments, refunds, subscriptions and revenue', items: [
    { label: 'Overview', to: '/admin/finance', end: true, icon: 'wallet', group: 'Overview' },
    { label: 'Reports', to: '/admin/finance/reports', icon: 'chart', group: 'Overview' },
    { label: 'Invoices', to: '/admin/finance/invoices', icon: 'file', group: 'Billing' },
    { label: 'Payments', to: '/admin/finance/payments', icon: 'wallet', group: 'Billing' },
    { label: 'Refunds', to: '/admin/finance/refunds', icon: 'share', group: 'Billing' },
    { label: 'Subscriptions', to: '/admin/finance/subscriptions', icon: 'clock', group: 'Billing' },
    { label: 'Transactions', to: '/admin/finance/transactions', icon: 'layers', group: 'Billing' },
    { label: 'Packages & Plans', to: '/admin/packages', icon: 'tag', group: 'Setup' },
    { label: 'Billing Profiles', to: '/admin/finance/billing-profiles', icon: 'users', group: 'Setup' },
    { label: 'Payment Gateways', to: '/admin/finance/gateways', icon: 'share', group: 'Setup' },
    { label: 'Finance Settings', to: '/admin/finance/settings', icon: 'gear', group: 'Setup' },
    { label: 'Finance cut-over', to: '/admin/finance/cutover', icon: 'share', group: 'Setup' },
  ] },
  { id: 'customers', label: 'Customers', icon: 'users', rail: 'Business', desc: 'Accounts, companies, contacts and groups', items: [
    { label: 'Overview', to: '/admin/customers/overview', icon: 'chart', group: 'Customers' },
    { label: 'All Customers', to: '/admin/customers', end: true, icon: 'users', group: 'Customers' },
    { label: 'Companies', to: '/admin/customers/companies', icon: 'store', group: 'Directory' },
    { label: 'Contacts', to: '/admin/customers/contacts', icon: 'user', group: 'Directory' },
    { label: 'Customer Groups', to: '/admin/customers/groups', icon: 'tag', group: 'Directory' },
  ] },
  { id: 'store', label: 'Store', icon: 'store', rail: 'Business', desc: 'Product catalogue, categories, brands and POS', items: [
    { label: 'Products', to: '/admin/store', end: true, icon: 'box' },
    { label: 'Categories', to: '/admin/store/categories', icon: 'layers' },
    { label: 'Brands', to: '/admin/store/brands', icon: 'tag' },
    { label: 'POS', to: '/admin/store/pos', icon: 'store' },
  ] },
  { id: 'settings', label: 'Settings', icon: 'gear', rail: 'Administration', desc: 'Users, permissions and configuration', items: [
    { label: 'Users & Teams', to: '/admin/users', icon: 'users', group: 'People & access' },
    { label: 'Role Manager', to: '/admin/roles', icon: 'shield', group: 'People & access' },
    { label: 'Settings', to: '/admin/settings', icon: 'gear', group: 'Panel' },
    { label: 'Third-party services', to: '/admin/services', icon: 'share', group: 'Panel' },
    { label: 'Account', to: '/admin/account', icon: 'user', group: 'Panel' },
  ] },
]

/** Live counts shown beside menu pages (the Attention Center and Approvals), keyed by page path. */
export type NavBadges = Record<string, number | undefined>

/**
 * ADMIN_SECTIONS as the shell's navigation: one labelled NavSection per rail group (captions in the phone menu,
 * dividers on the desktop rail — see railDividerCss), each section one rail entry and its pages the section menu
 * beside it, with a `heading` row wherever the page group changes ("settings" sits at the bottom of the rail).
 */
export function shellSections(badges: NavBadges = {}): NavSection[] {
  const badge = (n?: number) => (n ? n : undefined)
  const entry = (s: AdminSection) => ({
    id: s.id, label: s.label, icon: ICONS[s.icon] ?? Icons.LayoutGrid, badge: badge(badges[`section:${s.id}`]),
    children: s.items.flatMap((i, n) => [
      ...(i.group && i.group !== s.items[n - 1]?.group ? [{ id: `heading:${s.id}:${i.group}`, label: i.group, heading: true }] : []),
      { id: i.to, label: i.label, href: i.to, icon: ICONS[i.icon ?? 'grid'] ?? Icons.LayoutGrid, badge: badge(badges[i.to]) },
    ]),
  })
  return RAIL_GROUPS.map((g) => ({ id: `rail:${g}`, label: g, items: ADMIN_SECTIONS.filter((s) => s.rail === g).map(entry) }))
    .filter((g) => g.items.length > 0)
}
export const SHELL_SECTIONS: NavSection[] = shellSections()

/** A rail entry's link: its first page (what the shell's rail links to). */
const entryHref = (s: AdminSection) => s.items[0]?.to

/**
 * The desktop rail (WorkSuite UI's shared Rail) draws its entries as one list, so the group dividers are drawn here: a
 * hairline above the first entry of every rail group after the first. The 80 px rail has no room for captions
 * ("Operations & security"), so the captions are the phone menu's section labels and the divider's title.
 */
export function railDividerCss(): string {
  const firsts = RAIL_GROUPS.slice(1).filter((g) => g !== 'Administration')
    .map((g) => ADMIN_SECTIONS.find((s) => s.rail === g)).filter((s): s is AdminSection => !!s)
  const sel = (s: AdminSection) => `aside[data-shell="nav"] > nav a[href="${entryHref(s)}"]`
  if (!firsts.length) return ''
  return `${firsts.map(sel).join(',\n')} { margin-top: 9px; }\n`
    + `${firsts.map((s) => `${sel(s)}::after`).join(',\n')} { content: ""; position: absolute; top: -6px; left: 12px; right: 12px; height: 1px; background: var(--ws-color-border); pointer-events: none; }\n`
}

export interface HeaderCounters {
  attention?: { open: number; critical: number; overdue: number; assigned_to_me: number; by_category: Record<string, number> }
  approvals?: { pending: number; urgent: number; approved_today: number; rejected_today: number; awaiting_me: number }
}

/** Counts for the Attention Center (Dashboard menu) and Approvals, from GET /attention/counters. */
export function navBadges(c?: HeaderCounters): NavBadges {
  const a = c?.attention
  const p = c?.approvals
  const cat = a?.by_category ?? {}
  return {
    // The Attention Center is in the Dashboard menu, so Dashboard carries its open-case badge (a dot on the rail).
    'section:dashboard': a?.open, 'section:approvals': p?.pending,
    '/admin/attention': a?.open, '/admin/attention/cases': a?.open, '/admin/attention/mine': a?.assigned_to_me, '/admin/attention/critical': a?.critical,
    '/admin/attention/infrastructure': cat.infrastructure, '/admin/attention/deployments': cat.deployments, '/admin/attention/security': cat.security,
    '/admin/attention/hosting': cat.hosting, '/admin/attention/finance': cat.finance, '/admin/approvals/pending': p?.pending,
  }
}

/** Header counters: open cases (critical highlighted) and pending approvals, each a link; hidden without permission. */
export function HeaderCounts({ counters }: { counters?: HeaderCounters }) {
  const a = counters?.attention
  const p = counters?.approvals
  if (!a && !p) return null
  const pill = 'inline-flex items-center gap-1.5 whitespace-nowrap rounded-full border border-white/20 px-2.5 py-1 text-xs font-semibold text-white no-underline hover:bg-white/10'
  // Phones keep the header for search and the menu; the same counts show as badges in the Dashboard and Approvals menus.
  return (
    <span className="hidden items-center gap-1.5 md:flex">
      {a && (
        <RouterLink href="/admin/attention" className={pill} aria-label={`Attention: ${a.open} open cases, ${a.critical} critical`}>
          <span aria-hidden="true" className={`h-2 w-2 rounded-full ${a.critical ? 'bg-danger' : a.open ? 'bg-warning' : 'bg-success'}`} />
          <span>Attention</span> {a.open}{a.critical ? <span className="text-danger">· {a.critical}</span> : null}
        </RouterLink>
      )}
      {p && (
        <RouterLink href="/admin/approvals" className={pill} aria-label={`Approvals: ${p.pending} pending`}>
          <span aria-hidden="true" className={`h-2 w-2 rounded-full ${p.urgent ? 'bg-danger' : p.pending ? 'bg-warning' : 'bg-success'}`} />
          <span>Approvals</span> {p.pending}
        </RouterLink>
      )}
    </span>
  )
}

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

/** Flat list (all admin pages, each section's first item carrying the section's name). */
export const ADMIN_NAV: (AdminPage & { section?: string })[] = ADMIN_SECTIONS.flatMap((s) =>
  s.items.map((it, i) => (i === 0 ? { ...it, section: s.label } : it)))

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

const RAIL_DIVIDER_CSS = railDividerCss()

export function AdminLayout() {
  const { pathname } = useLocation()
  const navigate = useNavigate()
  const cur = currentItem(pathname)
  const { me } = useAuth()
  const counters = useOne<HeaderCounters>('/attention/counters', undefined, { refetchInterval: 30000 }).item
  const quickActions = [
    { id: 'install', label: 'Install an application', icon: Icons.Store, onSelect: () => navigate('/admin/catalog') },
    { id: 'server', label: 'Add a server', icon: Icons.Server, onSelect: () => navigate('/admin/servers?add=1') },
    { id: 'project', label: 'New project', icon: Icons.Layers, onSelect: () => navigate('/admin/projects') },
  ]
  return (
    <>
    <style>{RAIL_DIVIDER_CSS}</style>
    <AppShell
      appName="CloudPanel"
      badge="admin"
      // Owner 2026-12-02 and WorkSuite UI 0.7.7: pages are full width by default; `fluid` is deprecated.
      homeHref="/admin"
      navigation={shellSections(navBadges(counters))}
      headerActions={<HeaderCounts counters={counters} />}
      // A page outside the menu (e.g. one customer) still lights its section's rail entry.
      isNavActive={(item) => (cur.to ? item.id === cur.to : item.id === ADMIN_SECTIONS[cur.section]?.id)}
      linkComponent={RouterLink}
      search={{ onNavigate: (r) => navigate(r.url) }}
      quickActions={quickActions}
      helpLinks={[{ id: 'docs', label: 'Developer documentation', href: 'https://developer.worksuitecloud.com/' }]}
      userMenuItems={[
        { id: 'account', label: 'Panel account & API tokens', href: '/admin/account', icon: Icons.KeyRound },
        { id: 'users', label: 'Users & Teams', href: '/admin/users', icon: Icons.Users },
        { id: 'settings', label: 'Panel settings', href: '/admin/settings', icon: Icons.Settings },
      ]}
      notificationSettingsUrl="/admin/settings"
      sidebarFooter={<ControlPlane />}
      /* WorkSuite UI 0.6: the unified WorkSuite bar: the attention and approval counters, quick actions, the bell, the
         launcher (staff feed), theme and the user menu, always last (panel account, users and teams, settings). */
      topBar={(drawer) => (
        <WorkSuiteTopBar drawer={drawer} client={panelClient} session={me ? sessionFromMe(me) : null} app={{ id: 'panel', name: 'CloudPanel', label: 'WorkSuite CloudPanel' }} badge="admin" homeHref="/admin"
          currentPath={pathname} linkComponent={RouterLink} search={{ onNavigate: (r) => navigate(r.url) }}
          actions={<HeaderCounts counters={counters} />} quickActions={quickActions} notifications={{ settingsUrl: '/admin/settings' }}
          menu={{ links: { profile: '/admin/account', team: '/admin/users', workspaces: '/admin/settings' }, can: { team: true } }} />
      )}
    >
      <div className="flex min-w-0 flex-col gap-6">
        <PageBody />
      </div>
    </AppShell>
    </>
  )
}
