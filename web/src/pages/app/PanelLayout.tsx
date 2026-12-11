import { useState } from 'react'
import { useLocation, useNavigate } from 'react-router'
import { AppShell, Icons, type NavItem, type NavSection } from '@worksuite/react'
import { useOne } from '../../api/hooks'
import { apiBase, authHeaders, errorMessage } from '../../api/client'
import { parseLauncherAnswer } from '@worksuite/shell'
import { ICONS } from '../../components/Icon'
import { Modal } from '../../components/Overlay'
import { PageBody } from '../../components/PageBody'
import { useAuth } from '../../lib/auth'
import { RouterLink, panelClient } from '../../lib/panelClient'
import { WorkSuiteTopBar } from '../../components/WorkSuiteTopBar'
import { sessionFromMe } from '../../lib/worksuite'
import { num, type R } from '../../lib/util'

/**
 * The customer portal ("My Cloud") inside the shared WorkSuite shell, the same header, launcher and sidebar as the
 * admin area and every other WorkSuite app.
 */
export interface PanelPage { label: string; to: string; end?: boolean; icon?: string }
export interface PanelSection { id: string; label: string; icon: string; desc: string; items: PanelPage[] }

/** The customer portal's sections: the shell's rail entries, each with its pages. */
export const PANEL_SECTIONS: PanelSection[] = [
  { id: 'dashboard', label: 'Dashboard', icon: 'grid', desc: 'Your account at a glance', items: [
    { label: 'Overview', icon: 'grid', to: '/app', end: true },
  ] },
  { id: 'manage', label: 'Manage', icon: 'rocket', desc: 'Apps, domains, email and files', items: [
    { label: 'Apps', icon: 'rocket', to: '/app/apps' },
    { label: 'Projects', icon: 'layers', to: '/app/projects' },
    { label: 'Servers (VPS)', icon: 'server', to: '/app/servers' },
    { label: 'Git & deploy keys', icon: 'share', to: '/app/git' },
    { label: 'Host an app', icon: 'plus', to: '/app/host' },
    { label: 'Domains & DNS', icon: 'globe', to: '/app/domains' },
    { label: 'Email', icon: 'bell', to: '/app/email' },
    { label: 'Files', icon: 'file', to: '/app/files' },
  ] },
  { id: 'operate', label: 'Operate', icon: 'pulse', desc: 'Backups, jobs, security and moves', items: [
    { label: 'Backups', icon: 'archive', to: '/app/backups' },
    { label: 'Scheduled jobs', icon: 'clock', to: '/app/cron' },
    { label: 'Security', icon: 'shield', to: '/app/security' },
    { label: 'Firewall', icon: 'shield', to: '/app/firewall' },
    { label: 'Move a site here', icon: 'share', to: '/app/move' },
  ] },
  { id: 'account', label: 'Account', icon: 'gear', desc: 'Billing, team and settings', items: [
    { label: 'AI assistant & MCP', icon: 'share', to: '/app/ai' },
    { label: 'Billing', icon: 'tag', to: '/app/billing' },
    { label: 'Settings & team', icon: 'user', to: '/app/account' },
  ] },
]

/** The portal sections as the shell's navigation: one rail entry each, its pages in the section menu beside it. */
export const PANEL_NAV: NavSection[] = [{
  id: 'portal',
  items: PANEL_SECTIONS.map((s) => ({
    id: s.id, label: s.label, icon: ICONS[s.icon] ?? Icons.LayoutGrid,
    children: s.items.map((i) => ({ id: i.to, label: i.label, href: i.to, icon: ICONS[i.icon ?? 'grid'] ?? Icons.LayoutGrid })),
  } as NavItem)).concat([
    // WorkSuite UI 0.3.0: the item with id "settings" is pinned to the foot of the rail, above Help.
    { id: 'settings', label: 'Settings', icon: Icons.Settings, href: '/app/account' },
  ]),
}]

/** Longest matching page wins, so /app/apps/42 lights Apps; /app/new-site belongs to Host an app. */
export function activePanelPage(pathname: string): string {
  if (pathname.startsWith('/app/new-site')) return '/app/host'
  let best = ''
  PANEL_SECTIONS.forEach((s) => s.items.forEach((i) => {
    if ((pathname === i.to || (!i.end && pathname.startsWith(i.to + '/'))) && i.to.length > best.length) best = i.to
  }))
  return best
}

export function usageOf(b: R | undefined, key: 'apps' | 'ram_mb' | 'storage_gb' | 'bandwidth_gb') {
  const used = num(b?.usage?.[key])
  const limit = num(b?.limits?.[key] ?? b?.limits?.[key.replace(/_(mb|gb)$/, '')])
  return { used, limit, pct: limit ? (used / limit) * 100 : 0 }
}

/**
 * The billing card (WorkSuite UI 0.3.0 AppShell `billing`) from the existing GET /app/billing summary: the plan, its
 * subscription status, the renewal or end date, and app-slot usage against the plan limit. No data, no card.
 */
export function billingCard(b: R | undefined) {
  const plan = typeof b?.plan === 'string' ? b.plan : b?.plan?.name
  if (!plan) return undefined
  const status = String(b?.subscription_status ?? '')
  const badge = ({ active: 'Monthly', trialing: 'Trial', past_due: 'Payment due', canceled: 'Canceled', unpaid: 'Payment due' } as Record<string, string>)[status]
  const day = (iso?: string) => (iso ? new Date(iso).toLocaleDateString(undefined, { day: 'numeric', month: 'short' }) : undefined)
  const apps = usageOf(b, 'apps'), ram = usageOf(b, 'ram_mb')
  const detail = [
    ram.limit ? `${(ram.used / 1024).toFixed(1)} / ${(ram.limit / 1024).toFixed(0)} GB RAM` : undefined,
    b?.renews_at ? `renews ${day(b.renews_at)}` : b?.ends_at ? `ends ${day(b.ends_at)}` : undefined,
  ].filter(Boolean).join(' · ')
  return {
    plan, badge, detail: detail || undefined, href: '/app/billing', ctaLabel: 'Manage plan',
    usage: apps.limit ? { used: apps.used, total: apps.limit, text: `${apps.used} of ${apps.limit} apps` } : undefined,
  }
}

/**
 * WorkSuite UI 0.7.1+: the plan belongs to the organization, so the console shows the organization plan card (AppShell
 * `orgPlan`, OrgPlanCard) instead of the removed personal billing card: the plan, its status, RAM and renewal, and this
 * month's apps in use, with "Manage plan" for owners, admins and billing.
 */
export function orgPlanCard(b: R | undefined, organization: string | undefined, role: string | undefined) {
  const card = billingCard(b)
  if (!card) return undefined
  return {
    organization: organization ?? 'Your organization',
    plan: card.plan,
    badge: card.badge,
    detail: card.usage ? (<><span className="block">{card.detail}</span><span className="block">{card.usage.text}</span></>) : card.detail,
    role: role ? role.toUpperCase() : null,
    href: card.href,
    ctaLabel: card.ctaLabel,
  }
}

/**
 * The customer's own apps for the launcher: WorkSuite Account me/apps through the panel API (the OneAuth token stays
 * server-side). A refused or failing answer gives no tiles (`fallback: []`): never the staff feed, never a guess.
 */
export const CUSTOMER_LAUNCHER = {
  feed: async () => {
    const res = await fetch(`${apiBase()}/app/worksuite/apps`, { headers: { ...authHeaders(), Accept: 'application/json' } })
    if (!res.ok) throw new Error(`launcher ${res.status}`)
    return parseLauncherAnswer(await res.json())
  },
  fallback: [],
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

export function PanelLayout() {
  const { pathname } = useLocation()
  const navigate = useNavigate()
  const [newOrg, setNewOrg] = useState(false)
  const { item: bill } = useOne<R>('/app/billing')
  const { me } = useAuth()
  const quickActions = [
    { id: 'host', label: 'Host an app', icon: Icons.Rocket, onSelect: () => navigate('/app/host') },
    { id: 'domain', label: 'Add a domain', icon: Icons.Globe, onSelect: () => navigate('/app/domains') },
  ]
  return (
    <AppShell
      appName="CloudPanel"
      homeHref="/app"
      // WorkSuite UI 0.7.7: pages are full width by default (16/24/32 px padding, no max width); `fluid` is deprecated.
      navigation={PANEL_NAV}
      activeNavId={activePanelPage(pathname)}
      linkComponent={RouterLink}
      search={{ onNavigate: (r) => navigate(r.url) }}
      quickActions={quickActions}
      helpLinks={[{ id: 'docs', label: 'Developer documentation', href: 'https://developer.worksuitecloud.com/' }]}
      userMenuItems={[
        { id: 'account', label: 'My Account', href: '/app/account', icon: Icons.KeyRound },
        { id: 'billing', label: 'Billing', href: '/app/billing', icon: Icons.CreditCard },
        { id: 'new-org', label: 'Create an organization', icon: Icons.Building2, onSelect: () => setNewOrg(true) },
      ]}
      orgPlan={orgPlanCard(bill, me?.organization?.name, me?.role)}
      /* WorkSuite UI 0.6: the unified WorkSuite bar, the user menu always last (My Account, Billing; the organization
         switch from the session). "Create an organization" stays on the Account page's organisation list. */
      topBar={(drawer) => (
        <WorkSuiteTopBar drawer={drawer} client={panelClient} session={me ? sessionFromMe(me) : null} app={{ id: 'panel', name: 'CloudPanel', label: 'WorkSuite CloudPanel' }} badge="console" homeHref="/app"
          currentPath={pathname} linkComponent={RouterLink} search={{ onNavigate: (r) => navigate(r.url) }} launcher={CUSTOMER_LAUNCHER} quickActions={[
            ...quickActions,
            { id: 'new-org', label: 'Create an organization', icon: Icons.Building2, onSelect: () => setNewOrg(true) },
          ]}
          menu={{ links: { profile: '/app/account', billing: '/app/billing' } }} />
      )}
    >
      {/* Touch-sized controls in the customer portal, as before. */}
      <div className="panel-touch flex min-w-0 flex-col gap-6">
        <PageBody />
      </div>
      <CreateOrgModal open={newOrg} onClose={() => setNewOrg(false)} />
    </AppShell>
  )
}
