import { useMemo, useState } from 'react'
import { useAction, useOne } from '../../../api/hooks'
import { Card, Empty, Field, Loading } from '../../../components/Card'
import { Badge } from '../../../components/Badge'
import { Drawer } from '../../../components/Overlay'
import Select from '../../../components/Select'
import { ago } from '../../../lib/format'
import type { R } from '../../../lib/util'
import { REACH, type Grant } from './shared'

/** One row of GET /users/{id}/effective-permissions. */
export interface EffectiveRow {
  name: string; label: string; module: string; module_label: string; action: string; cell: string
  role_grant: Grant | null; effective: Grant | null
  source: 'no_membership' | 'restricted' | 'outside_entitlement' | 'deny' | 'allow' | 'role' | 'not_granted'
  reason: string; role_only: boolean; outside_entitlement: boolean
  override: { effect: 'allow' | 'deny'; constraint: string | null; requires_approval: boolean; reason: string; expires_at: string | null; set_by: string | null; updated_at: string | null } | null
}
export interface EffectiveData {
  user_id: string; role: string; role_scope: string | null; service_account: boolean; managed_by_wsc: boolean; can_override: boolean
  order: string[]; summary: { effective: number; from_role: number; allowed: number; denied: number; total: number }; permissions: EffectiveRow[]
}

type Effect = 'inherit' | 'allow' | 'deny'
type Filter = 'all' | 'effective' | 'overrides' | 'none'
const SOURCE: Record<EffectiveRow['source'], string> = {
  role: 'From the role', allow: 'Personal allow', deny: 'Denied', restricted: 'Platform restriction', outside_entitlement: 'Outside entitlement',
  not_granted: 'Not granted', no_membership: 'No membership',
}

function Result({ row }: { row: EffectiveRow }) {
  if (row.effective) {
    return <span className="inline-flex flex-wrap gap-1"><Badge tone="g">{REACH[row.effective.constraint] ?? row.effective.constraint}</Badge>{row.effective.requires_approval && <Badge tone="y">needs approval</Badge>}</span>
  }
  return <Badge tone={row.source === 'deny' || row.source === 'restricted' || row.source === 'outside_entitlement' ? 'r' : 'n'}>{row.source === 'not_granted' ? 'No' : SOURCE[row.source]}</Badge>
}

/**
 * Effective Permissions (docs/iam/PLAN.md §9): per permission, what the role gives, the person's Inherit / Allow / Deny
 * override and the result with the reason, in the order the API evaluates them. The server enforces every rule; the
 * buttons are only disabled where it would refuse.
 */
export function EffectivePermissions({ userId, name }: { userId: string; name: string }) {
  const q = useOne<EffectiveData>(`/users/${encodeURIComponent(userId)}/effective-permissions`)
  const { run, busy } = useAction()
  const [filter, setFilter] = useState<Filter>('all')
  const [search, setSearch] = useState('')
  const [edit, setEdit] = useState<{ row: EffectiveRow; effect: 'allow' | 'deny' } | null>(null)
  const d = q.item
  const rows = useMemo(() => {
    const term = search.trim().toLowerCase()
    return (d?.permissions ?? []).filter((r) => (filter === 'all' || (filter === 'effective' && r.effective) || (filter === 'overrides' && r.override) || (filter === 'none' && !r.effective))
      && (!term || r.name.includes(term) || r.label.toLowerCase().includes(term) || r.module_label.toLowerCase().includes(term)))
  }, [d, filter, search])
  if (q.isLoading) return <Loading label="Working out effective permissions…" />
  if (!d) return <Empty compact>Effective permissions could not be loaded.</Empty>
  const groups = rows.reduce<Record<string, EffectiveRow[]>>((a, r) => ((a[r.module_label] ??= []).push(r), a), {})
  const why = !d.can_override ? (d.service_account ? 'Service accounts take their role only.' : 'You can’t change this person’s permissions (yourself, or someone with more access than you).') : null
  const inherit = (row: EffectiveRow) => run({ method: 'PATCH', path: `/users/${encodeURIComponent(userId)}/overrides/${row.name}`, body: { effect: 'inherit' }, label: 'Reset to inherit', success: `${row.label}: back to the role` }).catch(() => {})

  return (
    <Card title="Effective permissions" subtitle={`What ${name} can do here, and why. Overrides apply to this person in this organisation only.`}>
      <div className="flex flex-col gap-3">
        <div className="flex flex-wrap items-center gap-2 text-sm">
          <Badge tone="g">{d.summary.effective} effective</Badge><Badge tone="n">{d.summary.from_role} from the role</Badge>
          <Badge tone="b">{d.summary.allowed} allowed</Badge><Badge tone="r">{d.summary.denied} denied</Badge>
        </div>
        <ol aria-label="Evaluation order" className="m-0 p-0 list-none flex flex-wrap items-center gap-x-1.5 gap-y-1 text-xs text-muted">
          <li className="font-semibold text-fg">Checked in this order:</li>
          {d.order.map((o, i) => <li key={o}>{i + 1}. {o}{i < d.order.length - 1 ? ' →' : ''}</li>)}
        </ol>
        {why && <p className="m-0 text-xs text-muted">{why}</p>}
        {d.managed_by_wsc && <p className="m-0 text-xs text-muted">Managed in WorkSuite Cloud: you can deny a permission here, but grants come from WorkSuite Cloud.</p>}
        <div className="flex flex-wrap gap-2">
          <input className="input flex-1 min-w-[180px]" type="search" placeholder="Search permissions" aria-label="Search permissions" value={search} onChange={(e) => setSearch(e.target.value)} />
          <Select className="input !w-auto" aria-label="Show" value={filter} onChange={(e) => setFilter(e.target.value as Filter)}>
            <option value="all">All permissions</option><option value="effective">Effective only</option>
            <option value="overrides">With an override</option><option value="none">Not granted</option>
          </Select>
        </div>
        {rows.length === 0 ? <Empty compact>No permissions match.</Empty> : Object.entries(groups).map(([m, list]) => (
          <section key={m} className="rounded-xl border border-line">
            <header className="px-4 py-2 bg-head rounded-t-xl text-sm font-semibold">{m} <span className="text-muted font-normal">· {list.filter((r) => r.effective).length} of {list.length}</span></header>
            <ul className="m-0 p-0 list-none">
              {list.map((r) => {
                const current: Effect = r.override?.effect ?? 'inherit'
                const allowBlocked = r.role_only ? 'Only a role can give this' : r.outside_entitlement ? 'Customer accounts can’t hold this' : d.managed_by_wsc ? 'Grants come from WorkSuite Cloud' : null
                return (
                  <li key={r.name} className="flex flex-wrap items-center gap-x-3 gap-y-2 px-4 py-2.5 border-t border-line text-sm">
                    <div className="flex-1 min-w-[220px]">
                      <div>{r.label} <span className="font-mono text-[11px] text-muted">{r.name}</span></div>
                      <div className="text-xs text-muted">
                        Role: {r.role_grant ? `${REACH[r.role_grant.constraint] ?? r.role_grant.constraint}${r.role_grant.requires_approval ? ', needs approval' : ''}` : 'not granted'}
                        {' · '}{r.reason}
                        {r.override?.expires_at ? ` · override expires ${ago(r.override.expires_at)}` : ''}
                        {r.override?.set_by ? ` · set by ${r.override.set_by}` : ''}
                      </div>
                    </div>
                    <div role="group" aria-label={`Override for ${r.label}`} className="inline-flex rounded-lg border border-line overflow-hidden">
                      {(['inherit', 'allow', 'deny'] as Effect[]).map((e) => {
                        const disabled = !d.can_override || busy || (e === 'allow' && !!allowBlocked)
                        return (
                          <button key={e} type="button" aria-pressed={current === e} disabled={disabled} title={e === 'allow' && allowBlocked ? allowBlocked : undefined}
                            className={`px-2.5 py-1 text-xs border-l border-line first:border-l-0 ${current === e ? (e === 'deny' ? 'bg-danger text-white' : e === 'allow' ? 'bg-accent text-accent-fg' : 'bg-sel font-semibold') : 'bg-card'} disabled:opacity-50`}
                            onClick={() => (e === 'inherit' ? current !== 'inherit' && inherit(r) : setEdit({ row: r, effect: e }))}>
                            {e === 'inherit' ? 'Inherit' : e === 'allow' ? 'Allow' : 'Deny'}
                          </button>
                        )
                      })}
                    </div>
                    <div className="w-full sm:w-auto sm:min-w-[150px] sm:text-right"><Result row={r} /></div>
                  </li>
                )
              })}
            </ul>
          </section>
        ))}
      </div>
      {edit && <OverrideDrawer key={`${edit.row.name}-${edit.effect}`} userId={userId} name={name} row={edit.row} effect={edit.effect} busy={busy} onClose={() => setEdit(null)}
        onSave={(body) => run({ method: 'PATCH', path: `/users/${encodeURIComponent(userId)}/overrides/${edit.row.name}`, body, label: edit.effect === 'allow' ? 'Allow permission' : 'Deny permission',
          success: `${edit.row.label}: ${edit.effect === 'allow' ? 'allowed' : 'denied'} for ${name}` }).then(() => setEdit(null)).catch(() => {})} />}
    </Card>
  )
}

function OverrideDrawer({ name, row, effect, busy, onClose, onSave }: {
  userId: string; name: string; row: EffectiveRow; effect: 'allow' | 'deny'; busy: boolean; onClose: () => void; onSave: (body: R) => void
}) {
  const same = row.override?.effect === effect ? row.override : null
  const [constraint, setConstraint] = useState(same?.constraint ?? row.role_grant?.constraint ?? 'all')
  const [approval, setApproval] = useState(same?.requires_approval ?? false)
  const [expires, setExpires] = useState(same?.expires_at ? same.expires_at.slice(0, 16) : '')
  const [reason, setReason] = useState(same?.reason ?? '')
  const ok = reason.trim().length >= 3
  const submit = () => onSave({ effect, reason: reason.trim(), expires_at: expires ? new Date(expires).toISOString() : null,
    ...(effect === 'allow' ? { constraint, requires_approval: approval } : {}) })
  return (
    <Drawer open onClose={onClose} title={`${effect === 'allow' ? 'Allow' : 'Deny'}: ${row.label}`}
      footer={<><button type="button" className="btn" onClick={onClose}>Cancel</button>
        <button type="button" className={`btn ${effect === 'deny' ? 'btn-danger' : 'btn-primary'}`} disabled={!ok || busy} onClick={submit}>{effect === 'allow' ? 'Allow' : 'Deny'}</button></>}>
      <form className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); if (ok) submit() }}>
        <p className="m-0 text-sm text-muted">
          {effect === 'allow'
            ? `${name} gets this permission even though the role doesn’t give it (or gives it differently). You can only allow what you hold yourself.`
            : `${name} loses this permission even if the role gives it. A deny wins over the role and over any allow.`}
          {' '}<span className="font-mono text-[11px]">{row.name}</span>
        </p>
        {effect === 'allow' && (
          <>
            <Field label="Reach">
              <Select className="input" value={constraint} onChange={(e) => setConstraint(e.target.value)}>
                {Object.entries(REACH).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
              </Select>
            </Field>
            <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={approval} onChange={(e) => setApproval(e.target.checked)} /> Needs a second person’s approval</label>
          </>
        )}
        <Field label="Expires" hint="Optional. After this time the override stops counting and the role applies again.">
          <input className="input" type="datetime-local" value={expires} onChange={(e) => setExpires(e.target.value)} />
        </Field>
        <Field label="Reason" required hint="Kept in the audit log, e.g. a ticket number.">
          <textarea className="input" rows={3} maxLength={300} value={reason} onChange={(e) => setReason(e.target.value)} />
        </Field>
      </form>
    </Drawer>
  )
}
