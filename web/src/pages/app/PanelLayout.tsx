import { Link, Outlet, useNavigate } from 'react-router'
import { useList, useOne } from '../../api/hooks'
import { Meter } from '../../components/Card'
import { num, type R } from '../../lib/util'
import { AppShell, toNotifications } from '../../shell/AppShell'

export { PANEL_SECTIONS } from '../../shell/nav'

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
  const navigate = useNavigate()
  // The customer's own incidents (GET /app/incidents, tenant-scoped): open ones are unread.
  const { rows: incidents } = useList<R>('/app/incidents', { status: 'open' }, { refetchInterval: 60000 })
  return (
    <AppShell area="panel"
      bell={{
        unread: incidents.filter((r) => r.status === 'open').length,
        items: toNotifications(incidents, (r) => r.status !== 'open'),
        onOpen: () => navigate('/app'),
      }}
      menuHeader={<PlanBox />}>
      <Outlet />
    </AppShell>
  )
}
