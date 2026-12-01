import { Link } from 'react-router'
import { Shell, type NavSection } from '../../components/Shell'
import { useOne } from '../../api/hooks'
import { Meter } from '../../components/Card'
import { num, type R } from '../../lib/util'

/** The customer panel's rail: one entry per area; "Apps" opens a menu with its two pages. */
export const PANEL_SECTIONS: NavSection[] = [
  { id: 'apps', label: 'Apps', icon: 'package', title: 'My apps', items: [
    { label: 'My apps', to: '/app', end: true },
    { label: 'Host an app', to: '/app/host' },
  ] },
  { id: 'domains', label: 'Domains', icon: 'globe', items: [{ label: 'Domains', to: '/app/domains' }] },
  { id: 'backups', label: 'Backups', icon: 'download', items: [{ label: 'Backups', to: '/app/backups' }] },
  { id: 'billing', label: 'Billing', icon: 'card', items: [{ label: 'Billing', to: '/app/billing' }] },
  { id: 'account', label: 'Account', icon: 'user', items: [{ label: 'Account', to: '/app/account' }] },
]

export function usageOf(b: R | undefined, key: 'apps' | 'ram_mb' | 'storage_gb' | 'bandwidth_gb') {
  const used = num(b?.usage?.[key])
  const limit = num(b?.limits?.[key] ?? b?.limits?.[key.replace(/_(mb|gb)$/, '')])
  return { used, limit, pct: limit ? (used / limit) * 100 : 0 }
}

function PlanBox() {
  const { item: b } = useOne<R>('/app/billing')
  const apps = usageOf(b, 'apps'), ram = usageOf(b, 'ram_mb')
  const plan = typeof b?.plan === 'string' ? b.plan : b?.plan?.name
  return (
    <div className="p-3.5 rounded-[10px] bg-head border border-line">
      <div className="text-xs text-muted">Plan · {plan ?? '—'}</div>
      <div className="text-[13px] font-semibold mt-1">{apps.used} of {apps.limit || '—'} apps · {(ram.used / 1024).toFixed(1)} / {(ram.limit / 1024).toFixed(0)} GB RAM</div>
      <div className="mt-2.5"><Meter value={Math.max(apps.pct, ram.pct)} label="Plan usage" /></div>
      <Link to="/app/billing" className="inline-flex items-center min-h-[44px] text-[13px] font-semibold">Upgrade plan</Link>
    </div>
  )
}

export function PanelLayout() {
  return <Shell sections={PANEL_SECTIONS} badge="Console" homeLabel="WorkSuite CloudPanel Console home" home="/app"
    railLabel="My Cloud" collapseKey="cloudpanel-console-menu-collapsed" touch menuHeader={<PlanBox />}
    profile={{ settings: { href: '/app/account' }, billing: { href: '/app/billing' } }} />
}
