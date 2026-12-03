import { useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router'
import { useAction, useList, useOne } from '../../api/hooks'
import type { ContainerExitFacts } from '../../api/types'
import { Card, Empty, Field, PageHeader, StatTile, Toggle } from '../../components/Card'
import { Badge, type Tone } from '../../components/Badge'
import { DataTable, type Column, type RowAction } from '../../components/DataTable'
import { Tabs } from '../../components/Tabs'
import { Icon } from '../../components/Icon'
import { Modal } from '../../components/Overlay'
import Select from '../../components/Select'
import { useDocumentTitle } from '../../lib/useDocumentTitle'
import { ago, exitText } from '../../lib/format'

/** Attention Center (docs/attention-approvals/PLAN.md): cases fed by alerts, deployments and approvals. */

export interface Case {
  id: string; number: number; reference: string; rule_key: string; rule: string | null; category: string; category_label: string
  priority: 'low' | 'medium' | 'high' | 'critical'; status: 'open' | 'acknowledged' | 'resolved'; title: string; summary: string | null; source: string
  subject_type: string | null; subject_id: string | null; subject_name: string | null; link: string | null
  assigned_to: { id: string; name?: string; email?: string } | null; due_at: string | null; overdue: boolean; suppressed: boolean
  first_seen_at: string; last_seen_at: string; occurrences: number; resolved_at: string | null; resolution: string | null; created_at: string
}
interface Counters { open: number; critical: number; overdue: number; assigned_to_me: number; auto_resolved: number; pending_approval: number; suppressed: number; by_category: Record<string, number> }

export const PRIORITY_TONE: Record<string, Tone> = { critical: 'r', high: 'y', medium: 'b', low: 'n' }
const SOURCE_LABEL: Record<string, string> = { alert: 'Monitoring', deployment: 'Deployments', approval: 'Approval Center', ssh: 'SSH access' }

export function PriorityBadge({ priority }: { priority: string }) {
  return <Badge tone={PRIORITY_TONE[priority] ?? 'n'}>{priority.charAt(0).toUpperCase() + priority.slice(1)}</Badge>
}

function dueLabel(c: Case): string {
  if (!c.due_at || c.status === 'resolved') return '—'
  const ms = Date.parse(c.due_at) - Date.now()
  const m = Math.round(Math.abs(ms) / 60000)
  const span = m < 60 ? `${m} min` : m < 2880 ? `${Math.round(m / 60)} h` : `${Math.round(m / 1440)} d`
  return ms < 0 ? `${span} overdue` : `in ${span}`
}

function caseColumns(): Column<Case>[] {
  return [
    { key: 'title', header: 'Case', render: (c) => (
      <div className="min-w-0">
        <Link className="link-action font-semibold" to={`/admin/attention/cases/${c.id}`}>{c.title}</Link>
        <div className="text-xs text-muted">{c.reference} · {SOURCE_LABEL[c.source] ?? c.source} · {c.category_label}{c.subject_name ? ` · ${c.subject_name}` : ''}</div>
      </div>), value: (c) => c.title },
    { key: 'priority', header: 'Priority', render: (c) => <PriorityBadge priority={c.priority} />, value: (c) => ['critical', 'high', 'medium', 'low'].indexOf(c.priority) },
    { key: 'status', header: 'Status', render: (c) => <span className="flex flex-wrap gap-1"><Badge>{c.status}</Badge>{c.suppressed && <Badge tone="b">maintenance</Badge>}</span>, value: (c) => c.status },
    { key: 'assigned_to', header: 'Assigned to', render: (c) => c.assigned_to?.name ?? <span className="text-muted">Unassigned</span>, value: (c) => c.assigned_to?.name ?? '' },
    { key: 'due_at', header: 'Due', render: (c) => <span className={c.overdue ? 'font-semibold text-danger' : ''}>{dueLabel(c)}</span>, value: (c) => c.due_at ?? '' },
    { key: 'last_seen_at', header: 'Last seen', render: (c) => ago(c.last_seen_at), value: (c) => c.last_seen_at, kind: 'date' },
  ]
}

function useCaseActions() {
  const { run } = useAction()
  return (c: Case): RowAction[] => c.status === 'resolved' ? [] : [
    ...(c.status === 'open' ? [{ label: 'Acknowledge', icon: 'check', onClick: () => void run({ path: `/attention/cases/${c.id}/acknowledge`, label: 'Acknowledge', success: 'Acknowledged' }) }] : []),
  ]
}

export function CaseTable({ view, category, label }: { view: string; category?: string; label: string }) {
  const list = useList<Case>('/attention/cases', { view, category, per_page: 200 }, { refetchInterval: 30000 })
  const actions = useCaseActions()
  const navigate = useNavigate()
  return (
    <DataTable label={label} tableId={`attention-${view}-${category ?? 'all'}`} rows={list.rows} columns={caseColumns()} rowKey={(c) => c.id}
      loading={list.isLoading} error={list.error ? 'The cases could not be loaded.' : null} onRetry={() => void list.refetch()}
      actions={actions} onRowClick={(c) => navigate(`/admin/attention/cases/${c.id}`)}
      searchKeys={(c) => `${c.reference} ${c.title} ${c.subject_name ?? ''} ${c.rule_key}`}
      filters={[
        { id: 'critical', label: 'Critical', test: (c: Case) => c.priority === 'critical' },
        { id: 'overdue', label: 'Overdue', test: (c: Case) => c.overdue },
        { id: 'unassigned', label: 'Unassigned', test: (c: Case) => !c.assigned_to },
      ]}
      empty={<Empty icon="check">{view === 'resolved' ? 'No resolved cases yet.' : 'Nothing needs attention here.'}</Empty>} />
  )
}

const TABS = [['open', 'All'], ['critical', 'Critical'], ['assigned', 'Assigned'], ['unassigned', 'Unassigned'], ['resolved', 'Resolved']] as const
type TabId = (typeof TABS)[number][0]

/** Attention › Overview: the six counters and the case tabs. */
export default function Attention() {
  useDocumentTitle('Attention Center')
  const [tab, setTab] = useState<TabId>('open')
  const o = useOne<{ counters: Counters }>('/attention/overview', undefined, { refetchInterval: 30000 })
  const c = o.item?.counters
  const v = (n?: number) => (n === undefined ? '—' : n)
  return (
    <>
      <PageHeader title="Attention Center" subtitle="Everything that needs a person: incidents, failed work and waiting requests, one case each"
        actions={<Link className="btn" to="/admin/attention/rules"><Icon name="gear" size={16} /> Automation rules</Link>} />
      <div className="grid gap-3" style={{ gridTemplateColumns: 'repeat(auto-fit, minmax(140px, 1fr))' }}>
        <StatTile label="Open cases" value={v(c?.open)} delta={c?.suppressed ? `${c.suppressed} in maintenance` : 'Not counting maintenance'} icon={<Icon name="inbox" size={16} />} iconTone="b" />
        <StatTile label="Critical" value={v(c?.critical)} valueTone={c?.critical ? 'r' : undefined} delta="Highest priority" icon={<Icon name="warn" size={16} />} iconTone="r" />
        <StatTile label="Overdue" value={v(c?.overdue)} valueTone={c?.overdue ? 'r' : undefined} delta="Past their SLA" icon={<Icon name="clock" size={16} />} iconTone="y" />
        <StatTile label="Assigned to me" value={v(c?.assigned_to_me)} delta="Open, yours" icon={<Icon name="user" size={16} />} iconTone="g" />
        <StatTile label="Auto-resolved" value={v(c?.auto_resolved)} delta="Recovered, last 24 h" icon={<Icon name="check" size={16} />} iconTone="g" />
        <StatTile label="Pending approval" value={v(c?.pending_approval)} delta="In the Approval Center" icon={<Icon name="shield" size={16} />} iconTone="y" />
      </div>
      <Tabs tabs={TABS.map(([id, label]) => ({ id, label }))} value={tab} onChange={setTab} label="Case views" />
      <CaseTable view={tab} label={`${TABS.find((t) => t[0] === tab)?.[1]} cases`} />
    </>
  )
}

const PRESETS: Record<string, { title: string; view: string; category?: string; subtitle: string }> = {
  cases: { title: 'All cases', view: 'open', subtitle: 'Every open case, highest priority first' },
  mine: { title: 'My assigned cases', view: 'mine', subtitle: 'Open cases assigned to you' },
  critical: { title: 'Critical incidents', view: 'critical', subtitle: 'Open critical cases' },
  infrastructure: { title: 'Infrastructure', view: 'open', category: 'infrastructure', subtitle: 'Servers, agents, containers and backups' },
  deployments: { title: 'Deployments', view: 'open', category: 'deployments', subtitle: 'Failed and stuck deployments' },
  security: { title: 'Security & SSH', view: 'open', category: 'security', subtitle: 'SSH access requests, firewall and security findings' },
  hosting: { title: 'Hosting & domains', view: 'open', category: 'hosting', subtitle: 'Websites, certificates and domains' },
  finance: { title: 'Finance & billing', view: 'open', category: 'finance', subtitle: 'Billing cases (rules arrive with their data; see the plan)' },
}

/** Attention › one of the preset lists in the sub-navigation. */
export function AttentionList({ preset }: { preset: keyof typeof PRESETS }) {
  const p = PRESETS[preset]
  useDocumentTitle(p.title)
  const [resolved, setResolved] = useState(false)
  return (
    <>
      <PageHeader title={p.title} subtitle={p.subtitle}
        actions={<button type="button" className="btn" aria-pressed={resolved} onClick={() => setResolved(!resolved)}>{resolved ? 'Show open' : 'Show resolved'}</button>} />
      <CaseTable view={resolved ? 'resolved' : p.view} category={p.category} label={p.title} />
    </>
  )
}

interface CaseDetailData extends Case {
  alerts: { id: string; title: string; message: string | null; severity: string; status: string; source: string; opened_at: string; resolved_at: string | null }[]
  activity: { id: number; event: string; actor: string; notes: string | null; created_at: string }[]
  container_facts?: (ContainerExitFacts & { verdict?: string }) | null
}

const EVENT_LABEL: Record<string, string> = {
  opened: 'Opened', reopened: 'Reopened', alert_linked: 'Alert linked', priority_raised: 'Priority raised', priority_changed: 'Priority changed',
  suppressed: 'Maintenance window', unsuppressed: 'Maintenance ended', auto_resolved: 'Resolved automatically', resolved: 'Resolved',
  acknowledged: 'Acknowledged', assigned: 'Assigned', unassigned: 'Unassigned', comment: 'Comment',
}

/** Attention › case detail: what, where, who, by when, and the full history. */
export function AttentionCase() {
  const { id = '' } = useParams()
  const one = useOne<CaseDetailData>(`/attention/cases/${id}`, undefined, { refetchInterval: 30000 })
  const o = useOne<{ can: { manage: boolean } }>('/attention/overview')
  const people = useOne<{ id: string; name: string; email: string }[]>('/attention/people')
  const { run, busy } = useAction()
  const [comment, setComment] = useState('')
  const [resolving, setResolving] = useState(false)
  const [notes, setNotes] = useState('')
  const c = one.item
  useDocumentTitle(c ? `${c.reference} ${c.title}` : 'Case')
  if (one.isLoading) return <Card><p className="m-0 text-sm text-muted">Loading the case…</p></Card>
  if (!c) return <Card><Empty icon="inbox">This case does not exist, or it belongs to another organisation.</Empty></Card>
  const manage = !!o.item?.can.manage && c.status !== 'resolved'
  const rows: [string, React.ReactNode][] = [
    ['Priority', <PriorityBadge key="p" priority={c.priority} />],
    ['Status', <span key="s" className="flex flex-wrap gap-1"><Badge>{c.status}</Badge>{c.suppressed && <Badge tone="b">inside a maintenance window</Badge>}</span>],
    ['Category', c.category_label],
    ['Source', `${SOURCE_LABEL[c.source] ?? c.source}${c.rule ? ` · rule "${c.rule}"` : ''}`],
    ['Subject', c.link ? <Link key="l" className="link-action" to={c.link}>{c.subject_name ?? c.subject_type}</Link> : (c.subject_name ?? '—')],
    ['Due', <span key="d" className={c.overdue ? 'font-semibold text-danger' : ''}>{c.due_at ? `${new Date(c.due_at).toLocaleString()} (${dueLabel(c)})` : '—'}</span>],
    ['First seen', `${new Date(c.first_seen_at).toLocaleString()} · seen ${c.occurrences}×`],
    ['Resolved', c.resolved_at ? `${new Date(c.resolved_at).toLocaleString()} (${c.resolution === 'auto' ? 'automatically, on recovery' : 'by a person'})` : '—'],
  ]
  const f = c.container_facts
  if (f) {
    rows.push(
      ['Container state', f.state ?? '—'],
      ['Last exit', f.reported
        ? `${exitText(f) ?? 'exit code not reported'}${f.finished_at ? ` · ${new Date(f.finished_at).toLocaleString()}` : ''}`
        : <span key="x" className="text-muted">Not reported (the server's agent is older than 1.59.0)</span>],
      ['Restart policy', f.restart_policy ?? <span key="r" className="text-muted">Not reported</span>],
    )
    if (f.restart_count) rows.push(['Restarts by Docker', String(f.restart_count)])
    if (f.verdict) rows.push(['Assessment', f.verdict])
  }
  return (
    <>
      <PageHeader title={c.title} subtitle={`${c.reference} · opened ${ago(c.created_at)}`} back={<Link className="link-action text-sm" to="/admin/attention">← Attention Center</Link>}
        actions={manage ? <>
          {c.status === 'open' && <button type="button" className="btn" disabled={busy} onClick={() => void run({ path: `/attention/cases/${c.id}/acknowledge`, label: 'Acknowledge', success: 'Acknowledged' })}>Acknowledge</button>}
          <button type="button" className="btn btn-primary" onClick={() => setResolving(true)}>Resolve</button>
        </> : undefined} />
      <div className="grid gap-4 lg:grid-cols-[minmax(0,2fr)_minmax(280px,1fr)]">
        <div className="flex min-w-0 flex-col gap-4">
          <Card title="Details">
            {c.summary && <p className="mt-0 text-sm">{c.summary}</p>}
            <dl className="m-0 grid gap-x-4 gap-y-2 text-sm sm:grid-cols-[140px_1fr]">
              {rows.map(([k, v]) => <div key={k} className="contents"><dt className="text-muted">{k}</dt><dd className="m-0 min-w-0">{v}</dd></div>)}
            </dl>
          </Card>
          {c.alerts.length > 0 && (
            <Card title="Alerts behind this case" subtitle="The case resolves itself when every one of them has resolved.">
              <ul className="m-0 list-none p-0">
                {c.alerts.map((a) => (
                  <li key={a.id} className="flex flex-wrap items-center gap-2 border-t border-line py-2 text-sm first:border-t-0">
                    <Badge>{a.severity}</Badge><Badge>{a.status}</Badge>
                    <span className="min-w-0 flex-1 font-medium">{a.title}</span>
                    <span className="text-muted">{a.source} · {ago(a.opened_at)}</span>
                  </li>
                ))}
              </ul>
            </Card>
          )}
          <Card title="History">
            <ol className="m-0 list-none p-0">
              {c.activity.map((x) => (
                <li key={x.id} className="border-t border-line py-2 text-sm first:border-t-0">
                  <div className="flex flex-wrap gap-2"><span className="font-semibold">{EVENT_LABEL[x.event] ?? x.event}</span><span className="text-muted">{x.actor} · {new Date(x.created_at).toLocaleString()}</span></div>
                  {x.notes && <p className="m-0 mt-1 whitespace-pre-wrap">{x.notes}</p>}
                </li>
              ))}
            </ol>
            {o.item?.can.manage && (
              <form className="mt-3 flex flex-col gap-2" onSubmit={(e) => { e.preventDefault(); if (comment.trim()) void run({ path: `/attention/cases/${c.id}/comment`, body: { notes: comment }, label: 'Comment', success: 'Comment added' }).then(() => setComment('')) }}>
                <label className="sr-only" htmlFor="case-comment">Add a comment</label>
                <textarea id="case-comment" className="input" rows={2} placeholder="Add a comment" value={comment} onChange={(e) => setComment(e.target.value)} />
                <div><button type="submit" className="btn btn-sm" disabled={busy || !comment.trim()}>Add comment</button></div>
              </form>
            )}
          </Card>
        </div>
        <div className="flex min-w-0 flex-col gap-4">
          <Card title="Assignment">
            {manage ? (
              <div className="flex flex-col gap-3">
                <Field label="Assigned to">
                  <Select aria-label="Assigned to" value={c.assigned_to?.id ?? ''} onChange={(e) => { const v = e.target.value; void run({ path: `/attention/cases/${c.id}/assign`, body: { user_id: v || null }, label: 'Assign', success: v ? 'Assigned' : 'Unassigned' }) }}>
                    <option value="">Unassigned</option>
                    {(people.item ?? []).map((p) => <option key={p.id} value={p.id}>{p.name} ({p.email})</option>)}
                  </Select>
                </Field>
                <Field label="Priority">
                  <Select aria-label="Priority" value={c.priority} onChange={(e) => void run({ path: `/attention/cases/${c.id}/priority`, body: { priority: e.target.value }, label: 'Priority', success: 'Priority changed' })}>
                    {['critical', 'high', 'medium', 'low'].map((p) => <option key={p} value={p}>{p.charAt(0).toUpperCase() + p.slice(1)}</option>)}
                  </Select>
                </Field>
              </div>
            ) : <p className="m-0 text-sm">{c.assigned_to?.name ?? 'Unassigned'}</p>}
          </Card>
        </div>
      </div>
      <Modal open={resolving} onClose={() => setResolving(false)} title="Resolve the case" subtitle="Its alerts are resolved too. If the problem is found again, the case reopens."
        footer={<><button type="button" className="btn" onClick={() => setResolving(false)}>Cancel</button>
          <button type="button" className="btn btn-primary" disabled={busy || notes.trim().length < 3} onClick={() => void run({ path: `/attention/cases/${c.id}/resolve`, body: { notes }, label: 'Resolve', success: 'Case resolved' }).then(() => { setResolving(false); setNotes('') })}>Resolve</button></>}>
        <Field label="What was done" required><textarea className="input" rows={3} value={notes} onChange={(e) => setNotes(e.target.value)} /></Field>
      </Modal>
    </>
  )
}

interface RuleRow { id: string; key: string; name: string; category: string; category_label: string; description: string | null; priority: string; operator: string | null; threshold: number | null; critical_threshold: number | null; unit: string | null; duration_minutes: number; cooldown_minutes: number; auto_resolve: boolean; enabled: boolean; open_cases: number; last_run_at: string | null }

/** Attention › Automation rules: priority, thresholds, cooldown, on/off. */
export function AttentionRules() {
  useDocumentTitle('Automation rules')
  const rules = useOne<RuleRow[]>('/attention/rules')
  const o = useOne<{ can: { rules: boolean } }>('/attention/overview')
  const [edit, setEdit] = useState<RuleRow | null>(null)
  const { run } = useAction()
  const canEdit = !!o.item?.can.rules
  const cols: Column<RuleRow>[] = [
    { key: 'name', header: 'Rule', render: (r) => <div className="min-w-0 max-w-[28rem] whitespace-normal"><div className="font-semibold">{r.name}</div><div className="text-xs text-muted">{r.description}</div></div>, value: (r) => r.name },
    { key: 'category', header: 'Category', render: (r) => r.category_label, value: (r) => r.category_label },
    { key: 'priority', header: 'Priority', render: (r) => <PriorityBadge priority={r.priority} />, value: (r) => r.priority },
    { key: 'threshold', header: 'Threshold', render: (r) => r.operator ? `${r.operator} ${r.threshold}${r.unit === '%' ? '%' : ` ${r.unit}`}${r.duration_minutes ? ` for ${r.duration_minutes} min` : ''}${r.critical_threshold !== null ? ` · critical ${r.operator} ${r.critical_threshold}${r.unit === '%' ? '%' : ''}` : ''}` : '—', value: (r) => r.threshold ?? '' },
    { key: 'cooldown', header: 'Cooldown', render: (r) => `${r.cooldown_minutes} min`, value: (r) => r.cooldown_minutes },
    { key: 'open', header: 'Open cases', render: (r) => r.open_cases, value: (r) => r.open_cases, align: 'right' },
    { key: 'enabled', header: 'Enabled', render: (r) => <Toggle label={`${r.name} enabled`} checked={r.enabled} disabled={!canEdit} onChange={(v) => void run({ method: 'PATCH', path: `/attention/rules/${r.id}`, body: { enabled: v }, label: 'Rule', success: v ? 'Rule enabled' : 'Rule disabled' })} />, value: (r) => (r.enabled ? 1 : 0) },
  ]
  return (
    <>
      <PageHeader title="Automation rules" subtitle="Which signals open a case, how urgent it is, and how long a recovered case waits before a recurrence opens a new one" />
      <Card>
        <p className="m-0 text-sm text-muted">Containers that stop on purpose never open a case: a stop from the panel, a finished one-shot (migrate, init, setup, seed, a job), exit code 0 with restart policy "no", or the label <code>worksuite.panel.expected-exit=true</code>. A threshold saved here is also the threshold of the matching monitoring rule.</p>
      </Card>
      <DataTable label="Automation rules" tableId="attention-rules" rows={rules.item ?? []} columns={cols} rowKey={(r) => r.id} loading={rules.isLoading}
        actions={canEdit ? (r) => [{ label: 'Edit', icon: 'pencil', onClick: () => setEdit(r) }] : undefined} searchKeys={(r) => `${r.name} ${r.key}`} />
      {edit && <RuleEditor rule={edit} onClose={() => setEdit(null)} />}
    </>
  )
}

function RuleEditor({ rule, onClose }: { rule: RuleRow; onClose: () => void }) {
  const [f, setF] = useState({ priority: rule.priority, threshold: rule.threshold ?? '', critical_threshold: rule.critical_threshold ?? '', duration_minutes: rule.duration_minutes, cooldown_minutes: rule.cooldown_minutes, auto_resolve: rule.auto_resolve })
  const { run, busy } = useAction()
  const save = () => void run({ method: 'PATCH', path: `/attention/rules/${rule.id}`, label: 'Rule', success: 'Rule saved', body: {
    priority: f.priority, duration_minutes: Number(f.duration_minutes), cooldown_minutes: Number(f.cooldown_minutes), auto_resolve: f.auto_resolve,
    ...(rule.operator ? { threshold: f.threshold === '' ? null : Number(f.threshold), critical_threshold: f.critical_threshold === '' ? null : Number(f.critical_threshold) } : {}),
  } }).then(onClose)
  return (
    <Modal open onClose={onClose} title={rule.name} subtitle={rule.description ?? undefined}
      footer={<><button type="button" className="btn" onClick={onClose}>Cancel</button><button type="button" className="btn btn-primary" disabled={busy} onClick={save}>Save</button></>}>
      <div className="grid gap-3 sm:grid-cols-2">
        <Field label="Priority"><Select aria-label="Priority" value={f.priority} onChange={(e) => setF({ ...f, priority: e.target.value })}>{['critical', 'high', 'medium', 'low'].map((p) => <option key={p} value={p}>{p}</option>)}</Select></Field>
        <Field label="Cooldown (minutes)" hint="A recurrence within this time reopens the same case."><input className="input" type="number" min={0} value={f.cooldown_minutes} onChange={(e) => setF({ ...f, cooldown_minutes: Number(e.target.value) })} /></Field>
        {rule.operator && <>
          <Field label={`Threshold (${rule.unit})`}><input className="input" type="number" min={0} value={f.threshold} onChange={(e) => setF({ ...f, threshold: e.target.value })} /></Field>
          <Field label={`Critical at (${rule.unit})`} hint="Optional: a case past this is critical."><input className="input" type="number" min={0} value={f.critical_threshold} onChange={(e) => setF({ ...f, critical_threshold: e.target.value })} /></Field>
          <Field label="For at least (minutes)"><input className="input" type="number" min={0} value={f.duration_minutes} onChange={(e) => setF({ ...f, duration_minutes: Number(e.target.value) })} /></Field>
        </>}
        <div className="sm:col-span-2"><Toggle label="Resolve the case automatically on recovery" checked={f.auto_resolve} onChange={(v) => setF({ ...f, auto_resolve: v })} /></div>
      </div>
    </Modal>
  )
}

/** Attention › Activity logs: every case event across the organisation. */
export function AttentionActivity() {
  useDocumentTitle('Attention activity')
  const list = useList<{ id: number; event: string; actor: string; notes: string | null; case: { id: string; reference: string; title: string; priority: string } | null; created_at: string }>('/attention/activity', { per_page: 200 }, { refetchInterval: 30000 })
  return (
    <>
      <PageHeader title="Activity logs" subtitle="Every case event: opened, linked, assigned, commented, resolved" />
      <DataTable label="Attention activity" tableId="attention-activity" rows={list.rows} rowKey={(r) => String(r.id)} loading={list.isLoading}
        searchKeys={(r) => `${r.event} ${r.actor} ${r.notes ?? ''} ${r.case?.title ?? ''}`}
        columns={[
          { key: 'created_at', header: 'When', render: (r) => new Date(r.created_at).toLocaleString(), value: (r) => r.created_at, kind: 'date' },
          { key: 'event', header: 'Event', render: (r) => EVENT_LABEL[r.event] ?? r.event, value: (r) => r.event },
          { key: 'case', header: 'Case', render: (r) => r.case ? <Link className="link-action" to={`/admin/attention/cases/${r.case.id}`}>{r.case.reference} {r.case.title}</Link> : '—', value: (r) => r.case?.title ?? '' },
          { key: 'actor', header: 'By', value: (r) => r.actor },
          { key: 'notes', header: 'Notes', render: (r) => r.notes ?? '', value: (r) => r.notes ?? '' },
        ]} empty={<Empty icon="file">No activity yet.</Empty>} />
    </>
  )
}

/** Attention › Settings: SLA per priority, and where maintenance windows live. */
export function AttentionSettings() {
  useDocumentTitle('Attention settings')
  const s = useOne<{ sla: Record<string, number>; defaults: Record<string, number> }>('/attention/settings')
  const o = useOne<{ can: { rules: boolean } }>('/attention/overview')
  const [draft, setDraft] = useState<Record<string, number> | null>(null)
  const { run, busy } = useAction()
  const sla = draft ?? s.item?.sla
  return (
    <>
      <PageHeader title="Attention settings" subtitle="Service levels and suppression" />
      <Card title="SLA: time to resolve" subtitle="A case past this time counts as overdue. Minutes from when it was first seen.">
        {sla && (
          <div className="grid gap-3" style={{ gridTemplateColumns: 'repeat(auto-fit, minmax(160px, 1fr))' }}>
            {(['critical', 'high', 'medium', 'low'] as const).map((p) => (
              <Field key={p} label={p.charAt(0).toUpperCase() + p.slice(1)} hint={`Default ${s.item?.defaults[p]} min`}>
                <input className="input" type="number" min={5} disabled={!o.item?.can.rules} value={sla[p]} onChange={(e) => setDraft({ ...sla, [p]: Number(e.target.value) })} />
              </Field>
            ))}
          </div>
        )}
        {o.item?.can.rules && <div className="mt-3"><button type="button" className="btn btn-primary" disabled={busy || !draft} onClick={() => void run({ method: 'PATCH', path: '/attention/settings', body: { sla }, label: 'Settings', success: 'SLA saved' }).then(() => setDraft(null))}>Save</button></div>}
      </Card>
      <Card title="Maintenance windows" subtitle="A case whose server is inside a window that suppresses alerts is kept, marked, and left out of the counters.">
        <Link className="btn" to="/admin/automation">Manage maintenance windows</Link>
      </Card>
    </>
  )
}
