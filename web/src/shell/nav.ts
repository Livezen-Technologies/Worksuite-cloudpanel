// The rail sections of the staff admin (/admin) and of the customer panel "My Cloud" (/app), for the shared
// WorkSuite frame (@worksuite/admin-shell). Same pages, same order as the app's own sidebar had; icons come from
// the package's shared set.
import type { ShellSection } from '@worksuite/admin-shell'

/** Six primary categories: the rail switches between them, the section menu lists the pages of the one in view. */
export const ADMIN_SECTIONS: ShellSection[] = [
  { label: 'Dashboard', icon: 'dashboard', title: 'Dashboard', rows: [
    { href: '/admin', label: 'Overview' },
    { href: '/admin/monitoring', label: 'Monitoring' },
  ] },
  { label: 'Deploy', icon: 'rocket', title: 'Deploy', rows: [
    { href: '/admin/applications', label: 'Applications' },
    { href: '/admin/catalog', label: 'App Catalogue' },
    { href: '/admin/compose', label: 'Compose Stacks' },
    { href: '/admin/containers', label: 'Containers' },
    { href: '/admin/images', label: 'Images & Registry' },
  ] },
  { label: 'Resources', icon: 'server', title: 'Resources', rows: [
    { href: '/admin/servers', label: 'Servers' },
    { href: '/admin/databases', label: 'Databases' },
    { href: '/admin/volumes', label: 'Volumes & Storage' },
    { href: '/admin/networks', label: 'Networks' },
  ] },
  { label: 'Hosting', icon: 'globe', title: 'Hosting', rows: [
    { href: '/admin/domains', label: 'Domains & SSL' },
    { href: '/admin/firewall', label: 'Firewall' },
    { href: '/admin/packages', label: 'Packages' },
    { href: '/admin/customers', label: 'Hosting Customers' },
  ] },
  { label: 'Operations', icon: 'activity', title: 'Operations', rows: [
    { href: '/admin/backups', label: 'Backups' },
    { href: '/admin/logs', label: 'Logs & Terminal' },
    { href: '/admin/automation', label: 'Automation' },
  ] },
  { label: 'Settings', icon: 'settings', title: 'Settings', rows: [
    { href: '/admin/users', label: 'Users & Teams' },
    { href: '/admin/settings', label: 'Settings' },
    { href: '/admin/account', label: 'Account' },
  ] },
]

/** The customer panel: My apps, Host an app, Domains, Backups, Billing, Account. */
export const PANEL_SECTIONS: ShellSection[] = [
  { label: 'Apps', icon: 'package', title: 'My apps', rows: [
    { href: '/app', label: 'My apps' },
    { href: '/app/host', label: 'Host an app' },
  ] },
  { label: 'Domains', icon: 'globe', title: 'Domains', rows: [{ href: '/app/domains', label: 'Domains' }] },
  { label: 'Backups', icon: 'database', title: 'Backups', rows: [{ href: '/app/backups', label: 'Backups' }] },
  { label: 'Billing', icon: 'card', title: 'Billing', rows: [{ href: '/app/billing', label: 'Billing' }] },
  { label: 'Account', icon: 'user', title: 'Account', rows: [{ href: '/app/account', label: 'Account' }] },
]

/** Every link of `sections`, in order. */
export const allLinks = (sections: ShellSection[]) =>
  sections.flatMap((s) => s.rows.flatMap((r) => ('href' in r ? [r] : [])))

/** The link of `sections` that best matches `pathname`: longest prefix, the area roots (/admin, /app) only exactly. */
export function currentHref(sections: ShellSection[], pathname: string): string | null {
  const path = pathname.replace(/\/+$/, '') || '/'
  let best: string | null = null
  for (const { href } of allLinks(sections)) {
    const exactOnly = href === '/admin' || href === '/app'
    const hit = path === href || (!exactOnly && path.startsWith(`${href}/`))
    if (hit && (!best || href.length > best.length)) best = href
  }
  return best
}

export function activeSectionIndex(sections: ShellSection[], href: string | null): number {
  if (!href) return 0
  const i = sections.findIndex((s) => s.rows.some((r) => 'href' in r && r.href === href))
  return i < 0 ? 0 : i
}
