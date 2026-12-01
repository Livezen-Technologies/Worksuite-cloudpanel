import { useState } from 'react'
import { useAction, useList, useOne } from '../../api/hooks'
import { Card, PageHeader, StatTile } from '../../components/Card'
import { Badge, type Tone } from '../../components/Badge'
import { DataTable } from '../../components/DataTable'
import Select from '../../components/Select'
import { ago } from '../../lib/format'
import { num, type R } from '../../lib/util'

const SEVERITY: Record<string, Tone> = { emergency: 'r', critical: 'r', warning: 'y', info: 'n' }
const RESULT: Record<string, Tone> = { fail: 'r', warn: 'y', unknown: 'n', ok: 'g' }

/**
 * DEVOPS phase 1a: read-only checks across the fleet, and the incidents they open. Nothing here changes a server:
 * "Run now" runs the same read-only check the scheduler runs every 2 or 15 minutes.
 */
export default function DevOps() {
  const [state, setState] = useState<'open' | 'resolved'>('open')
  const [open, setOpen] = useState<string | null>(null)
  const [status, setStatus] = useState<string>('')
  const action = useAction()
  const over = useOne<R>('/devops/overview', undefined, { refetchInterval: 30000 })
  const incidents = useList<R>('/devops/incidents', { state }, { refetchInterval: 30000 })
  const checks = useList<R>('/devops/checks', status ? { status } : undefined, { refetchInterval: 60000 })
  const detail = useOne<R>(open ? `/devops/incidents/${open}` : null)
  const o = over.item ?? {}
  const inc = (o.incidents ?? {}) as R
  const targets = (o.targets ?? {}) as R
  const ai = (o.ai ?? {}) as R
  const d = detail.item
  const an = (d?.analysis ?? null) as R | null

  return (
    <>
      <PageHeader title="AI DevOps" subtitle="Read-only checks across every server, container, deployment, domain and backup. Recommendation mode: nothing is changed automatically." />
      {o.enabled === false && <Card><p className="m-0 text-sm">Scheduled checks are off (<code>DEVOPS_CHECKS_ENABLED=false</code>). Results below are from the last run.</p></Card>}
      <div className="grid gap-4 [grid-template-columns:repeat(auto-fit,minmax(170px,1fr))]">
        <StatTile label="Open incidents" value={num(inc.open)} valueTone={num(inc.critical) ? 'r' : num(inc.open) ? 'y' : 'g'} delta={num(inc.critical) ? `${num(inc.critical)} critical` : undefined} deltaTone="r" />
        <StatTile label="Resolved (7 days)" value={num(inc.resolved_7d)} />
        <StatTile label="Targets healthy" value={num(targets.ok)} valueTone="g" delta={num(targets.unknown) ? `${num(targets.unknown)} not reporting yet` : undefined} />
        <StatTile label="Notifications" value={o.notify ? 'On' : 'Off'} delta={o.notify ? 'staff channels' : 'DEVOPS_NOTIFY=false'} />
        <StatTile label="AI budget this month" value={`$${Number(ai.spent ?? 0).toFixed(2)} / $${Number(ai.limit ?? 0).toFixed(0)}`} pct={Number(ai.pct ?? 0)}
          valueTone={Number(ai.pct ?? 0) >= 100 ? 'r' : Number(ai.pct ?? 0) >= 80 ? 'y' : 'n'} delta={ai.refusal ? 'analysis paused' : `${String(ai.model ?? '')} · effort ${String(ai.effort ?? '')}`} />
      </div>

      <Card pad={false} title="Incidents" actions={
        <div className="flex gap-1">{(['open', 'resolved'] as const).map((s) => (
          <button key={s} type="button" className={`btn btn-sm ${state === s ? 'btn-primary' : ''}`} onClick={() => setState(s)}>{s === 'open' ? 'Open' : 'Resolved'}</button>))}</div>}>
        <DataTable label="DevOps incidents" rows={incidents.rows} loading={incidents.isLoading} rowKey={(r) => String(r.id)}
          searchKeys={(r) => `${r.title} ${r.check_key}`} searchPlaceholder="Search incidents"
          onRowClick={(r) => setOpen(open === r.id ? null : String(r.id))} selectedRowId={open}
          empty={state === 'open' ? 'No open incidents.' : 'No resolved incidents yet.'}
          columns={[
            { key: 'severity', header: 'Severity', render: (r) => <Badge tone={SEVERITY[String(r.severity)] ?? 'n'}>{String(r.severity)}</Badge> },
            { key: 'title', header: 'What', render: (r) => <span className="font-semibold">{String(r.title)}</span> },
            { key: 'check_key', header: 'Check', render: (r) => <code className="text-xs">{String(r.check_key)}</code> },
            { key: 'occurrences', header: 'Seen', render: (r) => `${num(r.occurrences)}×` },
            { key: 'last_seen_at', header: 'Last seen', render: (r) => (r.last_seen_at ? ago(String(r.last_seen_at)) : '—') },
          ]} />
      </Card>

      {d && (
        <Card title={String(d.title)} subtitle={<span><Badge tone={SEVERITY[String(d.severity)] ?? 'n'}>{String(d.severity)}</Badge> <code className="text-xs">{String(d.check_key)}</code> · opened {ago(String(d.opened_at))}</span>}
          actions={d.status !== 'resolved' ? (
            <div className="flex gap-2">
              <button type="button" className="btn btn-sm" disabled={action.busy || !!ai.refusal} title={ai.refusal ? String(ai.refusal) : 'One model call, read only, from the DevOps AI budget'}
                onClick={() => action.run({ path: `/devops/incidents/${d.id}/analyze`, label: 'Analyse', success: 'Analysis ready' })}>Analyse with AI</button>
              {d.status === 'open' && <button type="button" className="btn btn-sm" disabled={action.busy} onClick={() => action.run({ path: `/alerts/${d.id}/ack`, label: 'Acknowledge' })}>Acknowledge</button>}
              <button type="button" className="btn btn-sm" disabled={action.busy} onClick={() => action.run({ path: `/alerts/${d.id}/resolve`, label: 'Resolve' })}>Resolve</button>
            </div>) : undefined}>
          {d.advice ? <p className="mt-0 text-sm"><strong>What to do: </strong>{String(d.advice)}</p> : null}
          {an && (
            <div className="mb-3 rounded border border-line p-3 text-sm" data-testid="devops-analysis">
              <div className="text-xs text-muted mb-1">AI analysis · {String(an.model ?? '')}{an.confidence ? ` · confidence ${String(an.confidence)}` : ''} · ${Number(an.cost_usd ?? 0).toFixed(4)} · read only, nothing was changed</div>
              <p className="m-0"><strong>Probable cause: </strong>{String(an.probable_cause ?? '—')}</p>
              {((an.next_checks as string[]) ?? []).length > 0 && <ul className="mb-0 mt-2">{((an.next_checks as string[]) ?? []).map((c) => <li key={c}>{c}</li>)}</ul>}
            </div>)}
          <div className="text-xs text-muted mb-1">Evidence (what the check saw)</div>
          <pre className="text-xs overflow-x-auto bg-surface-2 rounded p-3 m-0" data-testid="devops-evidence">{JSON.stringify(d.evidence ?? {}, null, 2)}</pre>
        </Card>
      )}

      {ai.mcp_url ? (
        <Card title="DevOps MCP server">
          <code className="break-all text-sm">{String(ai.mcp_url)}</code>
          <p className="m-0 mt-2 text-xs text-muted">Read-only tools for platform administrators' AI clients (Claude Desktop, Claude Code). Sign in with your panel account; secrets are redacted and log text is marked untrusted.</p>
        </Card>) : null}

      <Card title="Checks">
        <div className="overflow-x-auto"><table className="w-full text-sm"><thead><tr className="text-left text-xs text-muted"><th className="py-1 pr-3">Check</th><th className="pr-3">Runs</th><th className="pr-3">Results</th><th className="pr-3">Last run</th><th /></tr></thead>
          <tbody>{((o.checks as R[]) ?? []).map((c) => {
            const counts = (c.counts ?? {}) as R
            return (
              <tr key={String(c.key)} className="border-t border-line">
                <td className="py-1.5 pr-3"><div className="font-semibold">{String(c.label)}</div><code className="text-xs text-muted">{String(c.key)}</code></td>
                <td className="pr-3 text-muted">{c.group === 'fast' ? 'every 2 min' : 'every 15 min'}</td>
                <td className="pr-3">{(['fail', 'warn', 'unknown', 'ok'] as const).filter((k) => num(counts[k])).map((k) => <Badge key={k} tone={RESULT[k]} className="mr-1">{num(counts[k])} {k}</Badge>)}{!Object.keys(counts).length && <span className="text-muted">not run yet</span>}</td>
                <td className="pr-3 text-muted whitespace-nowrap">{c.checked_at ? ago(String(c.checked_at)) : '—'}</td>
                <td className="text-right"><button type="button" className="btn btn-sm" disabled={action.busy} onClick={() => action.run({ path: '/devops/checks/run', body: { check: c.key }, label: `Run ${String(c.label)}` })}>Run now</button></td>
              </tr>)
          })}</tbody></table></div>
      </Card>

      <Card pad={false} title="Results by target" actions={
        <Select className="input !w-auto" aria-label="Result" value={status} onChange={(e) => setStatus(e.target.value)}>
          <option value="">All results</option><option value="fail">Failing</option><option value="warn">Warnings</option><option value="unknown">Unknown</option><option value="ok">Healthy</option>
        </Select>}>
        <DataTable label="Check results" rows={checks.rows} loading={checks.isLoading} rowKey={(r) => String(r.id)}
          searchKeys={(r) => `${r.target_name} ${r.summary} ${r.check_key}`} searchPlaceholder="Search targets"
          columns={[
            { key: 'status', header: 'Result', render: (r) => <Badge tone={RESULT[String(r.status)] ?? 'n'}>{String(r.status)}</Badge> },
            { key: 'target_name', header: 'Target', render: (r) => <span className="font-semibold">{String(r.target_name ?? r.target_id)}</span> },
            { key: 'summary', header: 'Summary', render: (r) => String(r.summary) },
            { key: 'check_key', header: 'Check', render: (r) => <code className="text-xs">{String(r.check_key)}</code> },
            { key: 'checked_at', header: 'Checked', render: (r) => (r.checked_at ? ago(String(r.checked_at)) : '—') },
          ]} />
      </Card>
    </>
  )
}
