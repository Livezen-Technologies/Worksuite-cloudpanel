import { Shell, type NavSection } from '../../components/Shell'
import { useOne } from '../../api/hooks'
import { panelPlan } from '../../lib/panel-plan'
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

export function PanelLayout() {
  const { item: b } = useOne<R>('/app/billing')
  return <Shell sections={PANEL_SECTIONS} badge="Console" homeLabel="WorkSuite CloudPanel Console home" home="/app"
    railLabel="My Cloud" collapseKey="cloudpanel-console-menu-collapsed" touch settings="/app/account" plan={panelPlan(b)}
    profile={{ settings: { href: '/app/account' }, billing: { href: '/app/billing' } }} />
}
