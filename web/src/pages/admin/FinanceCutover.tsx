import { useState } from 'react'
import { useAction, useList, useOne } from '../../api/hooks'
import { Card, PageHeader, StatTile, Empty } from '../../components/Card'
import { Badge } from '../../components/Badge'
import { DataTable } from '../../components/DataTable'
import { money, when } from './Finance'

/**
 * Finance → Cut-over (centralization C9, docs/finance-cutover.md): moving this panel's billing to WorkSuite Finance.
 * The switch itself (FINANCE_BILLING=off|shadow|on) is server configuration; this page shows it, sets the freeze,
 * lists each customer's Finance profile link, the Finance events received (dead letters can be retried), the usage
 * feed and the shadow comparison.
 */

type Status = {
  mode: 'off' | 'shadow' | 'on'
  freeze: { at: string; by: string | null; note: string | null } | null
  payment_driver: string
  finance: { api_base: string; web_url: string; credentials_set: boolean; events_secret_set: boolean; client_id: string | null }
  links: Record<string, number>
  events: Record<string, number>
  usage: Record<string, Record<string, number>>
  shadow_halt: { reason: string; at: string } | null
  cloudpanel_open_invoices: { currency: string; count: number; total_minor: number }[]
}

type Link = {
  organization_id: string; name: string; plan: string | null; subscription_status: string | null
  profile_id: string | null; verification: string; checked_at: string | null; last_error: string | null; link_url: string
}

type FinanceEventRow = {
  id: number; event_id: string; type: string; source: string; livemode: boolean; organization_id: string | null
  status: string; attempts: number; result: string | null; last_error: string | null; received_at: string | null
}

type ShadowRow = {
  organization_id: string; name: string; status: 'match' | 'mismatch' | 'incomplete'; note: string
  cloudpanel: { invoice: string | null; currency: string | null; subtotal_minor: number; tax_minor: number }
  finance: { subtotal_minor: number | null; currency: string | null; plan_source: string | null }
  difference_minor: number | null; hours: { same: boolean }
}

const MODE_TONE = { off: 'n', shadow: 'y', on: 'g' } as const
const LINK_TONE: Record<string, 'g' | 'y' | 'r' | 'n'> = { verified: 'g', unverified: 'y', ambiguous: 'r', none: 'n', unknown: 'n' }
const EVENT_TONE: Record<string, 'g' | 'y' | 'r' | 'b' | 'n'> = { applied: 'g', shadowed: 'b', recorded: 'n', ignored: 'n', received: 'y', failed: 'y', dead: 'r' }
const SHADOW_TONE = { match: 'g', mismatch: 'r', incomplete: 'y' } as const

const sum = (o?: Record<string, number>) => Object.values(o ?? {}).reduce((a, b) => a + b, 0)

export function FinanceCutover() {
  const { item: s } = useOne<Status>('/finance/cutover')
  const links = useList<Link>('/finance/cutover/links')
  const [eventFilter, setEventFilter] = useState<string>('')
  const events = useList<FinanceEventRow>('/finance/cutover/events', eventFilter ? { status: eventFilter } : undefined)
  const lastMonth = new Date(new Date().getFullYear(), new Date().getMonth() - 1, 1)
  const [month, setMonth] = useState(`${lastMonth.getFullYear()}-${String(lastMonth.getMonth() + 1).padStart(2, '0')}`)
  const [showShadow, setShowShadow] = useState(false)
  const shadow = useOne<{ rows: ShadowRow[]; totals: Record<string, number> }>(showShadow ? '/finance/cutover/shadow-report' : null, { month })
  const { run, busy } = useAction()

  const freeze = (frozen: boolean) => {
    const note = frozen ? window.prompt('Freeze CloudPanel billing for the cut-over window? Billing writes answer "billing frozen" until you lift it.\n\nNote (optional)') : ''
    if (note === null) return
    run({ path: '/finance/cutover/freeze', body: { frozen, note: note || null }, label: frozen ? 'Freeze billing' : 'Lift the freeze', success: frozen ? 'Billing frozen' : 'Freeze lifted' }).catch(() => {})
  }

  const liveUsage = s?.usage?.[s.mode === 'on' ? 'live' : 'shadow']

  return (
    <>
      <PageHeader title="Finance cut-over" subtitle="Moving this panel's billing to WorkSuite Finance" />
      <div className="grid gap-4 [grid-template-columns:repeat(auto-fit,minmax(200px,1fr))] mb-4">
        <StatTile label="Switch (FINANCE_BILLING)" value={<Badge tone={MODE_TONE[s?.mode ?? 'off']}>{s?.mode ?? '…'}</Badge>} />
        <StatTile label="Freeze" value={s?.freeze ? <Badge tone="r">frozen</Badge> : <Badge tone="n">not frozen</Badge>} />
        <StatTile label="Linked + verified" value={`${s?.links?.verified ?? 0} / ${links.rows.length}`} />
        <StatTile label="Dead letters" value={s?.events?.dead ?? 0} valueTone={(s?.events?.dead ?? 0) > 0 ? 'r' : 'n'} />
        <StatTile label="Usage rows sent" value={(liveUsage?.sent ?? 0) + (liveUsage?.replayed ?? 0)} />
      </div>

      <Card title="Switch and freeze" subtitle={`Payment driver: ${s?.payment_driver ?? '…'} · Finance ${s?.finance?.api_base ?? ''}`}>
        {s?.shadow_halt && <p role="alert" className="text-sm text-danger">Shadow usage feed halted: {s.shadow_halt.reason}</p>}
        {!s?.finance?.credentials_set && s?.mode !== 'off' && <p role="alert" className="text-sm text-danger">The panel has no Finance credentials (FINANCE_CLIENT_SECRET or FINANCE_API_KEY).</p>}
        {(s?.cloudpanel_open_invoices?.length ?? 0) > 0 && (
          <p className="text-sm">Open CloudPanel invoices: {s!.cloudpanel_open_invoices.map((o) => `${o.count} × ${money(o.total_minor, o.currency)}`).join(', ')} — archive them and decide re-issue or write-off before switching on.</p>
        )}
        <p className="text-sm text-muted">The switch is server configuration (api/.env, then config:cache). The freeze needs no restart: it blocks every CloudPanel billing write and pauses the invoice and dunning runs.</p>
        <div className="flex gap-2 flex-wrap">
          {s?.freeze
            ? <button type="button" className="btn" disabled={busy} onClick={() => freeze(false)}>Lift the freeze</button>
            : <button type="button" className="btn btn-danger" disabled={busy} onClick={() => freeze(true)}>Freeze billing</button>}
          <a className="btn no-underline" href={s?.finance?.web_url ?? '#'} target="_blank" rel="noreferrer">Open WorkSuite Finance</a>
        </div>
      </Card>

      <Card title="Customers and their Finance profile" subtitle="The customer bills CloudPanel to a profile in Finance; WorkSuite billing verifies the link there" pad={false}
        actions={<button type="button" className="btn btn-sm" disabled={busy} onClick={() => run({ path: '/finance/cutover/links/sync', label: 'Check links', success: 'Links checked' }).catch(() => {})}>Check links now</button>}>
        <DataTable label="Profile links" rows={links.rows} loading={links.isLoading} rowKey={(r) => r.organization_id}
          columns={[
            { key: 'name', header: 'Customer', render: (r) => <span className="font-medium">{r.name}</span> },
            { key: 'plan', header: 'Plan', render: (r) => r.plan ?? <span className="text-muted">—</span> },
            { key: 'subscription_status', header: 'Status', render: (r) => r.subscription_status ?? '—' },
            { key: 'verification', header: 'Link', render: (r) => <Badge tone={LINK_TONE[r.verification] ?? 'n'}>{r.verification}</Badge> },
            { key: 'profile_id', header: 'Finance profile', render: (r) => <span className="font-mono text-xs">{r.profile_id ?? '—'}</span> },
            { key: 'checked_at', header: 'Checked', render: (r) => (r.last_error ? <span className="text-xs text-danger" title={r.last_error}>error</span> : when(r.checked_at)) },
          ]} />
      </Card>

      <Card title="Finance events" subtitle={`${sum(s?.events)} received · dead letters need a person`} pad={false}
        actions={
          <select className="input input-sm" aria-label="Filter events" value={eventFilter} onChange={(e) => setEventFilter(e.target.value)}>
            <option value="">All</option>
            {['dead', 'failed', 'applied', 'shadowed', 'recorded', 'ignored'].map((x) => <option key={x} value={x}>{x}</option>)}
          </select>
        }>
        {events.rows.length === 0 ? <Empty icon="pulse">No events yet.</Empty> : (
          <DataTable label="Finance events" rows={events.rows} rowKey={(r) => String(r.id)}
            actions={(r) => (r.status === 'dead' || r.status === 'failed') ? [{ label: 'Retry', icon: 'pulse', disabled: busy, onClick: () => run({ path: `/finance/cutover/events/${r.id}/retry`, label: 'Retry event', success: 'Event retried' }).catch(() => {}) }] : []}
            columns={[
              { key: 'type', header: 'Event', render: (r) => <span className="font-mono text-xs">{r.type}</span> },
              { key: 'status', header: 'Status', render: (r) => <Badge tone={EVENT_TONE[r.status] ?? 'n'}>{r.status}</Badge> },
              { key: 'livemode', header: 'Mode', render: (r) => (r.livemode ? 'live' : 'test') },
              { key: 'result', header: 'What happened', render: (r) => <span className="text-xs">{r.last_error ?? r.result ?? '—'}</span> },
              { key: 'received_at', header: 'Received', render: (r) => when(r.received_at) },
            ]} />
        )}
      </Card>

      <Card title="Shadow comparison" subtitle="CloudPanel's own invoice against Finance's rated usage and plan fee, before tax">
        <div className="flex gap-2 items-center flex-wrap">
          <input className="input" type="month" aria-label="Month" value={month} onChange={(e) => setMonth(e.target.value)} />
          <button type="button" className="btn" onClick={() => setShowShadow(true)}>Compare</button>
        </div>
        {showShadow && (shadow.item?.rows?.length ? (
          <DataTable label="Shadow comparison" rows={shadow.item.rows} rowKey={(r) => r.organization_id}
            columns={[
              { key: 'name', header: 'Customer', render: (r) => <span className="font-medium">{r.name}</span> },
              { key: 'status', header: 'Result', render: (r) => <Badge tone={SHADOW_TONE[r.status]}>{r.status}</Badge> },
              { key: 'cp', header: 'CloudPanel', render: (r) => money(r.cloudpanel.subtotal_minor, r.cloudpanel.currency ?? 'LKR') },
              { key: 'fin', header: 'Finance', render: (r) => (r.finance.subtotal_minor == null ? '—' : money(r.finance.subtotal_minor, r.finance.currency ?? r.cloudpanel.currency ?? 'LKR')) },
              { key: 'diff', header: 'Difference', render: (r) => (r.difference_minor == null ? '—' : <span className="tabular-nums">{r.difference_minor}</span>) },
              { key: 'note', header: 'Note', render: (r) => <span className="text-xs">{r.note || (r.hours.same ? '' : 'hours differ')}</span> },
            ]} />
        ) : <Empty>{shadow.isLoading ? 'Comparing…' : 'Nothing to compare for that month.'}</Empty>)}
      </Card>
    </>
  )
}
