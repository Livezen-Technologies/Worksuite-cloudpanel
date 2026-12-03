import { useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router'
import { useAction, useList, useOne } from '../../api/hooks'
import { Card, Empty, Field, PageHeader, StatTile, Toggle } from '../../components/Card'
import { Badge } from '../../components/Badge'
import { DataTable, type Column, type RowAction } from '../../components/DataTable'
import { Tabs } from '../../components/Tabs'
import { Icon } from '../../components/Icon'
import { Modal } from '../../components/Overlay'
import Select from '../../components/Select'
import { useDocumentTitle } from '../../lib/useDocumentTitle'
import { ago } from '../../lib/format'

/** Approval Center (docs/attention-approvals/PLAN.md): requests that need a second person, in one place. */

export interface ApprovalRow {
  id: string; type: string | null; type_label: string; category: string | null; category_label: string; action: string; title: string
  summary: string | null; priority: 'normal' | 'urgent'; status: string; subject_name: string | null; link: string | null
  requested_by: { id: string; name?: string; email?: string } | null; requested_by_name: string | null
  decided_by: { id: string; name?: string; email?: string } | null; decided_at: string | null; decision_notes: string | null
  expires_at: string | null; created_at: string; can: { approve: boolean; reject: boolean; cancel: boolean }
}
interface Counters { pending: number; urgent: number; approved_today: number; rejected_today: number; awaiting_me: number }

/** Approve / reject (with a note) / cancel, as dialogs: shared by the list and the detail page. */
function useDecisions() {
  const { run, busy } = useAction()
  const [open, setOpen] = useState<{ row: ApprovalRow; kind: 'approve' | 'reject' | 'cancel' } | null>(null)
  const [notes, setNotes] = useState('')
  const close = () => { setOpen(null); setNotes('') }
  const actions = (a: ApprovalRow): RowAction[] => [
    ...(a.can.approve ? [{ label: 'Approve', icon: 'check', onClick: () => setOpen({ row: a, kind: 'approve' }) }] : []),
    ...(a.can.reject ? [{ label: 'Reject', icon: 'close', danger: true, confirm: false, onClick: () => setOpen({ row: a, kind: 'reject' }) }] : []),
    ...(a.can.cancel ? [{ label: 'Cancel request', icon: 'close', confirm: false, onClick: () => setOpen({ row: a, kind: 'cancel' }) }] : []),
  ]
  const needsNote = open?.kind === 'reject'
  const label = open?.kind === 'approve' ? 'Approve' : open?.kind === 'reject' ? 'Reject' : 'Cancel request'
  const dialogs = open && (
    <Modal open onClose={close} title={`${label}: ${open.row.title}`} subtitle={open.row.summary ?? undefined}
      footer={<><button type="button" className="btn" onClick={close}>Back</button>
        <button type="button" className={`btn ${open.kind === 'approve' ? 'btn-primary' : 'btn-danger'}`} disabled={busy || (needsNote && notes.trim().length < 3)}
          onClick={() => void run({ path: `/approvals/${open.row.id}/${open.kind}`, body: notes.trim() ? { notes } : {}, label, success: open.kind === 'approve' ? 'Approved' : open.kind === 'reject' ? 'Rejected' : 'Request cancelled' }).then(close)}>{label}</button></>}>
      <Field label={needsNote ? 'Why it is rejected' : 'Note (optional)'} required={needsNote}>
        <textarea className="input" rows={3} value={notes} onChange={(e) => setNotes(e.target.value)} />
      </Field>
      <p className="mb-0 text-xs text-muted">Kept in the request's history and the audit log.</p>
    </Modal>
  )
  return { actions, dialogs }
}

function columns(): Column<ApprovalRow>[] {
  return [
    { key: 'title', header: 'Request', render: (a) => (
      <div className="min-w-0">
        <Link className="link-action font-semibold" to={`/admin/approvals/${a.id}`}>{a.title}</Link>
        <div className="text-xs text-muted">{a.type_label} · {a.category_label}{a.subject_name ? ` · ${a.subject_name}` : ''}</div>
      </div>), value: (a) => a.title },
    { key: 'priority', header: 'Priority', render: (a) => a.priority === 'urgent' ? <Badge tone="r">Urgent</Badge> : <Badge tone="n">Normal</Badge>, value: (a) => a.priority },
    { key: 'requested_by', header: 'Requested by', render: (a) => a.requested_by?.name ?? a.requested_by_name ?? '—', value: (a) => a.requested_by?.name ?? '' },
    { key: 'status', header: 'Status', render: (a) => <Badge>{a.status}</Badge>, value: (a) => a.status },
    { key: 'created_at', header: 'Requested', render: (a) => ago(a.created_at), value: (a) => a.created_at, kind: 'date' },
    { key: 'decided_by', header: 'Decided by', render: (a) => a.decided_by?.name ?? '—', value: (a) => a.decided_by?.name ?? '' },
  ]
}

export function ApprovalTable({ status, label }: { status: string; label: string }) {
  const list = useList<ApprovalRow>('/approvals', { status, per_page: 200 }, { refetchInterval: 30000 })
  const { actions, dialogs } = useDecisions()
  const navigate = useNavigate()
  return (
    <>
      <DataTable label={label} tableId={`approvals-${status}`} rows={list.rows} columns={columns()} rowKey={(a) => a.id} loading={list.isLoading}
        error={list.error ? 'The requests could not be loaded.' : null} onRetry={() => void list.refetch()}
        actions={(a) => [{ label: 'View details', icon: 'eye', onClick: () => navigate(`/admin/approvals/${a.id}`) }, ...actions(a)]}
        searchKeys={(a) => `${a.title} ${a.type_label} ${a.subject_name ?? ''} ${a.requested_by?.name ?? ''}`}
        filters={[{ id: 'urgent', label: 'Urgent', test: (a: ApprovalRow) => a.priority === 'urgent' }]}
        empty={<Empty icon="check">{status === 'pending' ? 'No request is waiting.' : 'Nothing here yet.'}</Empty>} />
      {dialogs}
    </>
  )
}

const TABS = [['pending', 'Pending'], ['approved', 'Approved'], ['rejected', 'Rejected'], ['history', 'History']] as const
type TabId = (typeof TABS)[number][0]

/** Approvals › Overview: four counters and the request tabs. */
export default function Approvals({ initial = 'pending' }: { initial?: TabId }) {
  useDocumentTitle('Approval Center')
  const [tab, setTab] = useState<TabId>(initial)
  const o = useOne<{ counters: Counters; can: { configure: boolean } }>('/approvals/overview', undefined, { refetchInterval: 30000 })
  const c = o.item?.counters
  const v = (n?: number) => (n === undefined ? '—' : n)
  return (
    <>
      <PageHeader title="Approval Center" subtitle="Requests that need a second person. The person who asks can never decide."
        actions={o.item?.can.configure ? <Link className="btn" to="/admin/approvals/settings"><Icon name="gear" size={16} /> Approval types</Link> : undefined} />
      <div className="grid gap-3" style={{ gridTemplateColumns: 'repeat(auto-fit, minmax(170px, 1fr))' }}>
        <StatTile label="Pending" value={v(c?.pending)} delta={c ? `${c.awaiting_me} for you to decide` : ''} icon={<Icon name="clock" size={16} />} iconTone="y" />
        <StatTile label="Urgent" value={v(c?.urgent)} valueTone={c?.urgent ? 'r' : undefined} delta="Production and privileged" icon={<Icon name="warn" size={16} />} iconTone="r" />
        <StatTile label="Approved today" value={v(c?.approved_today)} icon={<Icon name="check" size={16} />} iconTone="g" />
        <StatTile label="Rejected today" value={v(c?.rejected_today)} icon={<Icon name="close" size={16} />} iconTone="n" />
      </div>
      <Tabs tabs={TABS.map(([id, label]) => ({ id, label }))} value={tab} onChange={setTab} label="Request views" />
      <ApprovalTable status={tab} label={`${TABS.find((t) => t[0] === tab)?.[1]} requests`} />
    </>
  )
}

const ACTION_LABEL: Record<string, string> = { requested: 'Requested', approved: 'Approved', rejected: 'Rejected', cancelled: 'Cancelled', expired: 'Expired', comment: 'Comment' }

/** Approvals › one request, with its history. */
export function ApprovalDetail() {
  const { id = '' } = useParams()
  const one = useOne<ApprovalRow & { history: { id: number; action: string; actor: string; notes: string | null; created_at: string }[]; payload: Record<string, unknown> | null }>(`/approvals/${id}`, undefined, { refetchInterval: 30000 })
  const { actions, dialogs } = useDecisions()
  const a = one.item
  useDocumentTitle(a?.title ?? 'Request')
  if (one.isLoading) return <Card><p className="m-0 text-sm text-muted">Loading the request…</p></Card>
  if (!a) return <Card><Empty icon="inbox">This request does not exist, or you may not see it.</Empty></Card>
  const rows: [string, React.ReactNode][] = [
    ['Type', `${a.type_label} (${a.category_label})`],
    ['Status', <Badge key="s">{a.status}</Badge>],
    ['Priority', a.priority === 'urgent' ? 'Urgent' : 'Normal'],
    ['Subject', a.link ? <Link key="l" className="link-action" to={a.link}>{a.subject_name ?? 'Open'}</Link> : (a.subject_name ?? '—')],
    ['Requested by', `${a.requested_by?.name ?? '—'} · ${new Date(a.created_at).toLocaleString()}`],
    ['Expires', a.expires_at ? new Date(a.expires_at).toLocaleString() : '—'],
    ['Decided by', a.decided_by ? `${a.decided_by.name} · ${a.decided_at ? new Date(a.decided_at).toLocaleString() : ''}` : '—'],
    ['Decision note', a.decision_notes ?? '—'],
  ]
  const acts = actions(a)
  return (
    <>
      <PageHeader title={a.title} subtitle={a.summary ?? undefined} back={<Link className="link-action text-sm" to="/admin/approvals">← Approval Center</Link>}
        actions={acts.length ? <>{acts.map((x) => <button key={x.label} type="button" className={`btn ${x.label === 'Approve' ? 'btn-primary' : ''}`} onClick={x.onClick}>{x.label}</button>)}</> : undefined} />
      <div className="grid gap-4 lg:grid-cols-[minmax(0,2fr)_minmax(280px,1fr)]">
        <Card title="Details">
          <dl className="m-0 grid gap-x-4 gap-y-2 text-sm sm:grid-cols-[140px_1fr]">
            {rows.map(([k, v]) => <div key={k} className="contents"><dt className="text-muted">{k}</dt><dd className="m-0 min-w-0">{v}</dd></div>)}
          </dl>
        </Card>
        <Card title="History">
          <ol className="m-0 list-none p-0">
            {a.history.map((h) => (
              <li key={h.id} className="border-t border-line py-2 text-sm first:border-t-0">
                <div className="flex flex-wrap gap-2"><span className="font-semibold">{ACTION_LABEL[h.action] ?? h.action}</span><span className="text-muted">{h.actor} · {new Date(h.created_at).toLocaleString()}</span></div>
                {h.notes && <p className="m-0 mt-1 whitespace-pre-wrap">{h.notes}</p>}
              </li>
            ))}
          </ol>
        </Card>
      </div>
      {dialogs}
    </>
  )
}

interface TypeRow { id: string; key: string; category: string; category_label: string; name: string; description: string | null; mode: 'role' | 'always' | 'never'; exempt_roles: string[] | null; ttl_hours: number; enabled: boolean; wired: boolean }
const MODE_LABEL: Record<string, string> = { role: 'Per role (default)', always: 'Always', never: 'Never' }

/** Approvals › Settings: approval types, when they need a second person, and which roles are exempt. */
export function ApprovalSettings() {
  useDocumentTitle('Approval types')
  const t = useOne<{ types: TypeRow[]; roles: { id: string; label: string }[] }>('/approvals/types')
  const o = useOne<{ can: { configure: boolean } }>('/approvals/overview')
  const [edit, setEdit] = useState<TypeRow | null>(null)
  const canEdit = !!o.item?.can.configure
  const roles = new Map((t.item?.roles ?? []).map((r) => [r.id, r.label]))
  const cols: Column<TypeRow>[] = [
    { key: 'name', header: 'Approval type', render: (r) => <div className="min-w-0 max-w-[28rem] whitespace-normal"><div className="font-semibold">{r.name}</div><div className="text-xs text-muted">{r.description}</div></div>, value: (r) => r.name },
    { key: 'category', header: 'Category', render: (r) => r.category_label, value: (r) => r.category_label },
    { key: 'mode', header: 'Requires approval', render: (r) => MODE_LABEL[r.mode], value: (r) => r.mode },
    { key: 'exempt', header: 'Exempt roles', render: (r) => (r.exempt_roles ?? []).map((x) => roles.get(x) ?? x).join(', ') || '—', value: (r) => (r.exempt_roles ?? []).join(',') },
    { key: 'wired', header: 'In use', render: (r) => r.wired ? <Badge tone="g">Wired</Badge> : <Badge tone="n">Not wired yet</Badge>, value: (r) => (r.wired ? 1 : 0) },
  ]
  return (
    <>
      <PageHeader title="Approval types" subtitle="Which actions need a second person and which roles are exempt. Per role (default) keeps what each role's permissions say." />
      <DataTable label="Approval types" tableId="approval-types" rows={t.item?.types ?? []} columns={cols} rowKey={(r) => r.id} loading={t.isLoading}
        actions={canEdit ? (r) => [{ label: 'Edit', icon: 'pencil', onClick: () => setEdit(r) }] : undefined} searchKeys={(r) => `${r.name} ${r.key} ${r.category_label}`} />
      {edit && <TypeEditor type={edit} roles={t.item?.roles ?? []} onClose={() => setEdit(null)} />}
    </>
  )
}

function TypeEditor({ type, roles, onClose }: { type: TypeRow; roles: { id: string; label: string }[]; onClose: () => void }) {
  const [mode, setMode] = useState(type.mode)
  const [exempt, setExempt] = useState<string[]>(type.exempt_roles ?? [])
  const [ttl, setTtl] = useState(type.ttl_hours)
  const [enabled, setEnabled] = useState(type.enabled)
  const { run, busy } = useAction()
  return (
    <Modal open onClose={onClose} title={type.name} subtitle={type.wired ? type.description ?? undefined : 'Not wired to an action yet: the setting is kept for when it is.'}
      footer={<><button type="button" className="btn" onClick={onClose}>Cancel</button>
        <button type="button" className="btn btn-primary" disabled={busy} onClick={() => void run({ method: 'PATCH', path: `/approvals/types/${type.id}`, body: { mode, exempt_roles: exempt, ttl_hours: ttl, enabled }, label: 'Approval type', success: 'Saved' }).then(onClose)}>Save</button></>}>
      <div className="flex flex-col gap-3">
        <Field label="Requires approval">
          <Select aria-label="Requires approval" value={mode} onChange={(e) => setMode(e.target.value as TypeRow['mode'])}>
            {Object.entries(MODE_LABEL).map(([k, l]) => <option key={k} value={k}>{l}</option>)}
          </Select>
        </Field>
        <fieldset className="m-0 border-0 p-0">
          <legend className="mb-1 text-sm font-medium">Exempt roles</legend>
          <div className="grid gap-1 sm:grid-cols-2">
            {roles.map((r) => (
              <label key={r.id} className="flex items-center gap-2 text-sm">
                <input type="checkbox" checked={exempt.includes(r.id)} onChange={(e) => setExempt(e.target.checked ? [...exempt, r.id] : exempt.filter((x) => x !== r.id))} />{r.label}
              </label>
            ))}
          </div>
        </fieldset>
        <Field label="A request expires after (hours)"><input className="input" type="number" min={1} max={720} value={ttl} onChange={(e) => setTtl(Number(e.target.value))} /></Field>
        <Toggle label="Use this type's settings" checked={enabled} onChange={setEnabled} />
      </div>
    </Modal>
  )
}
