import { useState } from 'react'
import { Link, useNavigate, useSearchParams } from 'react-router'
import { downloadFile } from '../../../api/client'
import { useAction, useList, useOne } from '../../../api/hooks'
import { PageHeader, StatTile } from '../../../components/Card'
import { Badge, StatusBadge } from '../../../components/Badge'
import { DataTable } from '../../../components/DataTable'
import { Icon } from '../../../components/Icon'
import { ConfirmDialog, Modal } from '../../../components/Overlay'
import Select from '../../../components/Select'
import { Tabs } from '../../../components/Tabs'
import { useToast } from '../../../components/Toasts'
import { useAuth } from '../../../lib/auth'
import { ago, daysUntil } from '../../../lib/format'
import type { R } from '../../../lib/util'
import { InviteWizard } from './InviteWizard'
import { Avatar, memberStatus, signIn, toRole } from './shared'

type Tab = 'all' | 'active' | 'invited' | 'expired' | 'suspended'
type BulkKind = 'suspend' | 'reactivate' | 'role' | 'resend_invite' | 'revoke_invite'
interface BulkResult { id: string; ok: boolean; code?: string; message?: string }
const BULK_LABEL: Record<BulkKind, string> = { suspend: 'Suspend', reactivate: 'Reactivate', role: 'Change role', resend_invite: 'Resend invitation', revoke_invite: 'Revoke invitation' }

/** Settings › Users & Teams (docs/iam/PLAN.md §2): counts, tabs, search, role filter, CSV export and the member table. */
export function UsersTeams() {
  const [params, setParams] = useSearchParams()
  const tab = (['active', 'invited', 'expired', 'suspended'].includes(params.get('tab') ?? '') ? params.get('tab') : 'all') as Tab
  const role = params.get('role') ?? ''
  const search = params.get('search') ?? ''
  const query = { status: tab === 'all' ? undefined : tab, role: role || undefined, search: search || undefined }
  const users = useList<R>('/users', query)
  const stats = useOne<R>('/users/stats')
  const roles = useList<R>('/roles')
  const nav = useNavigate()
  const toast = useToast()
  const { me } = useAuth()
  const { run, busy } = useAction()
  const [invite, setInvite] = useState(false)
  const [manage, setManage] = useState<R | null>(null)
  const [remove, setRemove] = useState<R | null>(null)
  const [bulkRole, setBulkRole] = useState<{ ids: string[]; role: string } | null>(null)
  const [bulkConfirm, setBulkConfirm] = useState<{ kind: BulkKind; ids: string[] } | null>(null)
  const [results, setResults] = useState<{ kind: BulkKind; rows: BulkResult[] } | null>(null)
  const all = roles.rows.map(toRole)
  const assignable = all.filter((r) => !r.archived)
  const roleLabel = (n: string) => all.find((x) => x.name === n)?.label ?? n.replace(/_/g, ' ')
  const s = stats.item ?? {}
  const setParam = (k: string, v: string) => setParams((p) => { const n = new URLSearchParams(p); if (v && v !== 'all') n.set(k, v); else n.delete(k); return n }, { replace: true })
  const act = (r: R, path: string, label: string, success: string, body?: R) => run({ path: `/users/${r.id}/${path}`, body: body ?? {}, label, success }).then(() => setManage(null)).catch(() => {})
  const exportCsv = () => downloadFile('/users/export', query, 'users.csv').catch((e) => toast.error(e, 'Export failed'))
  const nameOf = (id: string) => { const u = users.rows.find((x) => String(x.id) === id); return u ? String(u.name ?? u.email) : id }
  /** One action on many members; every row goes through the same checks as doing it one by one (docs/iam/PLAN.md §10). */
  const bulk = (kind: BulkKind, ids: string[], extra: R = {}) =>
    run<{ data: { ok: number; failed: number; results: BulkResult[] } }>({ path: '/users/bulk', body: { action: kind, ids, ...extra }, label: BULK_LABEL[kind], silent: true })
      .then((r) => {
        const d = r?.data
        if (!d) return
        if (d.failed === 0) toast.success(`${BULK_LABEL[kind]}: done for ${d.ok} ${d.ok === 1 ? 'person' : 'people'}`)
        else setResults({ kind, rows: d.results })
      })
      .catch((e) => toast.error(e, `${BULK_LABEL[kind]} failed`))
  const mine = (ids: string[]) => ids.filter((id) => id !== me?.user?.id)
  return (
    <>
      <PageHeader title="Users & Teams" subtitle="Manage users, roles and application access"
        actions={<>
          <Link className="btn" to="/admin/roles">Role Manager</Link>
          <button type="button" className="btn btn-primary" onClick={() => setInvite(true)}>Invite user</button>
        </>} />
      <div className="grid gap-4 grid-cols-2 lg:grid-cols-4">
        <StatTile label="Total users" value={s.total ?? '—'} delta={s.service_accounts ? `incl. ${s.service_accounts} service account${s.service_accounts === 1 ? '' : 's'}` : undefined} />
        <StatTile label="Active" value={s.active ?? '—'} iconTone="g" icon={<Icon name="check" size={16} />} />
        <StatTile label="Invited" value={s.invited ?? '—'} iconTone="y" icon={<Icon name="clock" size={16} />} delta={s.expired_invitations ? `${s.expired_invitations} expired` : undefined} />
        <StatTile label="Suspended" value={s.suspended ?? '—'} iconTone="r" icon={<Icon name="pause" size={16} />} />
      </div>
      <Tabs label="Member status" value={tab} onChange={(v) => setParam('tab', v)} tabs={[
        { id: 'all', label: 'All users' }, { id: 'active', label: 'Active users' }, { id: 'invited', label: `Invitations${s.invited ? ` (${s.invited})` : ''}` },
        { id: 'expired', label: `Expired${s.expired_invitations ? ` (${s.expired_invitations})` : ''}` }, { id: 'suspended', label: 'Suspended' },
      ]} />
      <DataTable label="Members" tableId="iam-members" rows={users.rows} loading={users.isLoading} rowKey={(r) => String(r.id)} minWidth={760} exportable={false}
        selectable rowLabel={(r) => String(r.name ?? r.email)}
        bulkActions={[
          { label: 'Change role', icon: 'adjust', onClick: (ids) => setBulkRole({ ids: mine(ids), role: '' }) },
          { label: 'Resend invitations', icon: 'inbox', onClick: (ids) => { void bulk('resend_invite', mine(ids)) } },
          { label: 'Revoke invitations', icon: 'close', onClick: (ids) => setBulkConfirm({ kind: 'revoke_invite', ids: mine(ids) }) },
          { label: 'Reactivate', icon: 'play', onClick: (ids) => { void bulk('reactivate', mine(ids)) } },
          { label: 'Suspend', icon: 'pause', onClick: (ids) => setBulkConfirm({ kind: 'suspend', ids: mine(ids) }) },
          { label: 'Export CSV (all fields)', icon: 'download', onClick: (ids) => { downloadFile('/users/export', { ids: ids.join(',') }, 'users.csv').catch((e) => toast.error(e, 'Export failed')) } },
        ]}
        searchPlaceholder="Search name or e-mail" searchKeys={(r) => `${r.name ?? ''} ${r.email ?? ''}`}
        toolbar={<>
          <Select className="input !w-auto !min-h-8 text-sm" aria-label="Filter by role" value={role} onChange={(e) => setParam('role', e.target.value)}>
            <option value="">All roles</option>
            {all.map((r) => <option key={r.name} value={r.name}>{r.label}</option>)}
          </Select>
          <button type="button" className="btn btn-sm" onClick={exportCsv}><Icon name="download" size={15} /> Export CSV</button>
        </>}
        onRowClick={(r) => nav(`/admin/users/${r.id}`)}
        empty={search || role ? 'No member matches these filters.' : tab === 'invited' ? 'No open invitations.' : tab === 'expired' ? 'No expired invitations.' : tab === 'suspended' ? 'Nobody is suspended.' : 'No members yet.'}
        actions={(r) => r.id === me?.user?.id
          ? [{ label: 'Manage your own account', icon: 'user', onClick: () => nav('/admin/account') }]
          : [{ label: `Open ${r.name}`, icon: 'eye', onClick: () => nav(`/admin/users/${r.id}`) }, { label: `Manage ${r.name}`, icon: 'adjust', onClick: () => setManage(r) }]}
        columns={[
          { key: 'name', header: 'Member', value: (r) => `${r.name ?? ''} ${r.email ?? ''}`, render: (r) => (
            <div className="flex items-center gap-2.5"><Avatar name={r.name} />
              <div className="min-w-0"><div className="font-semibold flex items-center gap-1.5">{r.name}{r.service_account && <Badge tone="n">Service</Badge>}</div><div className="text-xs text-muted">{r.email}</div></div></div>) },
          { key: 'role', header: 'Role', value: (r) => roleLabel(String(r.role)), render: (r) => r.id === me?.user?.id || r.service_account ? <Badge tone="n">{roleLabel(String(r.role))}</Badge> : r.managed_by_wsc ? (
            <span className="flex flex-col gap-0.5"><Badge tone="n">{roleLabel(String(r.role))}</Badge><span className="text-[11px] text-muted">Managed in WorkSuite Cloud</span></span>) : (
            <Select className="input !w-auto !min-h-8 text-xs" aria-label={`Role for ${r.name}`} value={String(r.role)} onClick={(e) => e.stopPropagation()}
              onChange={(e) => run({ method: 'PATCH', path: `/users/${r.id}`, body: { role: e.target.value }, label: 'Change role', success: `${r.name} is now ${roleLabel(e.target.value)}` }).catch(() => {})}>
              {[...new Set([String(r.role), ...assignable.map((x) => x.name)])].map((x) => <option key={x} value={x}>{roleLabel(x)}</option>)}
            </Select>) },
          { key: 'auth', header: 'Sign-in', value: (r) => signIn(r) },
          { key: 'last', header: 'Last active', value: (r) => r.last_activity_at ?? r.last_login_at ?? '', render: (r) => (r.last_activity_at ?? r.last_login_at ? ago(r.last_activity_at ?? r.last_login_at) : 'never') },
          { key: 'status', header: 'Status', value: (r) => memberStatus(r), render: (r) => <StatusBadge status={memberStatus(r)} /> },
        ]} />
      <InviteWizard open={invite} onClose={() => setInvite(false)} roles={all} />
      <Modal open={!!bulkRole} onClose={() => setBulkRole(null)} width={480} title={`Change role for ${bulkRole?.ids.length ?? 0} ${bulkRole?.ids.length === 1 ? 'person' : 'people'}`}
        footer={<><button type="button" className="btn" onClick={() => setBulkRole(null)}>Cancel</button>
          <button type="button" className="btn btn-primary" disabled={busy || !bulkRole?.role || !bulkRole.ids.length}
            onClick={() => { const b = bulkRole!; setBulkRole(null); void bulk('role', b.ids, { role: b.role }) }}>Change role</button></>}>
        <div className="flex flex-col gap-3 text-sm">
          <Select className="input" aria-label="New role" value={bulkRole?.role ?? ''} onChange={(e) => setBulkRole((b) => b && { ...b, role: e.target.value })}>
            <option value="">Choose a role…</option>
            {assignable.map((r) => <option key={r.name} value={r.name}>{r.label}</option>)}
          </Select>
          <p className="m-0 text-xs text-muted">Each person is checked on their own: anyone whose role you may not change is skipped and listed with the reason. Your own role is never changed here.</p>
        </div>
      </Modal>
      <ConfirmDialog open={!!bulkConfirm} onClose={() => setBulkConfirm(null)} danger busy={busy}
        title={`${bulkConfirm ? BULK_LABEL[bulkConfirm.kind] : ''} for ${bulkConfirm?.ids.length ?? 0} ${bulkConfirm?.ids.length === 1 ? 'person' : 'people'}?`}
        confirmLabel={bulkConfirm ? BULK_LABEL[bulkConfirm.kind] : 'Confirm'}
        onConfirm={() => { const b = bulkConfirm!; setBulkConfirm(null); void bulk(b.kind, b.ids) }}>
        <p className="m-0">{bulkConfirm?.kind === 'suspend' ? 'They are signed out and can’t sign in here until reactivated. Nothing is deleted.' : 'Their invitation links stop working. People who already joined are skipped.'}</p>
      </ConfirmDialog>
      <Modal open={!!results} onClose={() => setResults(null)} width={620} title={`${results ? BULK_LABEL[results.kind] : ''}: results`}
        footer={<button type="button" className="btn btn-primary" onClick={() => setResults(null)}>Done</button>}>
        {results && (
          <div className="flex flex-col gap-3 text-sm">
            <p className="m-0">{results.rows.filter((r) => r.ok).length} done, {results.rows.filter((r) => !r.ok).length} not done.</p>
            <ul className="m-0 p-0 list-none flex flex-col" aria-label="Results per person">
              {results.rows.map((r) => (
                <li key={r.id} className="flex items-start gap-2 py-2 border-t border-line">
                  <span className={`mt-0.5 ${r.ok ? 'text-success' : 'text-danger'}`} aria-hidden="true"><Icon name={r.ok ? 'check' : 'close'} size={14} /></span>
                  <span className="min-w-0"><span className="font-semibold">{nameOf(r.id)}</span><span className="sr-only">{r.ok ? ' done' : ' not done'}</span>
                    {!r.ok && <span className="block text-xs text-muted">{r.message ?? 'Refused.'}</span>}</span>
                </li>
              ))}
            </ul>
          </div>
        )}
      </Modal>
      <ManageMember member={manage} busy={busy} roleLabel={roleLabel} onClose={() => setManage(null)} act={act} onRemove={(r) => { setRemove(r); setManage(null) }} />
      <ConfirmDialog open={!!remove} onClose={() => setRemove(null)} danger confirmText={remove?.email} title={`Remove ${remove?.name}?`} confirmLabel="Remove member" busy={busy}
        onConfirm={() => run({ method: 'DELETE', path: `/users/${remove!.id}`, label: 'Remove member', success: 'Member removed' }).then(() => setRemove(null)).catch(() => {})}>
        <p className="m-0">They lose access to this organisation immediately. Their audit history is kept.</p>
      </ConfirmDialog>
    </>
  )
}

/** The per-member actions (resend invite, password reset, two-factor reset, suspend, remove). */
export function ManageMember({ member, busy, roleLabel, onClose, act, onRemove }: {
  member: R | null; busy: boolean; roleLabel: (n: string) => string; onClose: () => void
  act: (r: R, path: string, label: string, success: string, body?: R) => void; onRemove: (r: R) => void
}) {
  const m = member
  return (
    <Modal open={!!m} onClose={onClose} title={`Manage ${m?.name ?? ''}`}>
      {m && (
        <div className="flex flex-col gap-4 text-sm">
          <dl className="m-0 grid grid-cols-[max-content_1fr] gap-x-4 gap-y-1.5">
            <dt className="text-muted">Email</dt><dd className="m-0">{m.email}</dd>
            <dt className="text-muted">Role</dt><dd className="m-0">{roleLabel(String(m.role))}</dd>
            <dt className="text-muted">Sign-in</dt><dd className="m-0">{signIn(m)}</dd>
            {m.invited && <><dt className="text-muted">Invitation</dt><dd className="m-0">{m.invite_status === 'expired' ? 'Expired' : m.invite_status === 'failed' ? 'E-mail not delivered' : 'Waiting'}{m.invite_status !== 'expired' && m.invite_expires_at ? ` · link valid ${expiresIn(String(m.invite_expires_at))}` : ''}</dd></>}
            <dt className="text-muted">Last active</dt><dd className="m-0">{m.last_activity_at ?? m.last_login_at ? ago(m.last_activity_at ?? m.last_login_at) : 'never'}</dd>
          </dl>
          <ul className="m-0 p-0 list-none flex flex-col">
            {m.invited && <MemberAction title="Resend the invitation" text="Sends a new link valid for 7 days; the old one stops working." button="Resend" busy={busy} onClick={() => act(m, 'resend-invite', 'Resend invite', `Invitation sent to ${m.email}`)} />}
            {m.invited && <MemberAction title="Revoke the invitation" text="The link stops working and they are taken off the list. You can invite them again." button="Revoke" danger busy={busy} onClick={() => act(m, 'revoke-invite', 'Revoke invite', `Invitation to ${m.email} revoked`)} />}
            {!m.invited && <MemberAction title="Send a password reset link" text="They get an email with a link that works for one hour." button="Send link" busy={busy} onClick={() => act(m, 'password-reset', 'Send reset link', `Reset link sent to ${m.email}`)} />}
            {m.mfa_enabled && <MemberAction title="Reset two-factor" text="Turns it off and signs them out, so they can set it up again (a lost phone)." button="Reset" busy={busy} onClick={() => act(m, 'mfa-reset', 'Reset two-factor', 'Two-factor reset')} />}
            {m.status === 'suspended'
              ? <MemberAction title="Reactivate" text="They can sign in to this organisation again." button="Reactivate" busy={busy} onClick={() => act(m, 'status', 'Reactivate', `${m.name} is active again`, { status: 'active' })} />
              : <MemberAction title="Suspend" text="Signs them out and blocks sign-in here; nothing is deleted." button="Suspend" danger busy={busy} onClick={() => act(m, 'status', 'Suspend', `${m.name} is suspended`, { status: 'suspended' })} />}
            <MemberAction title="Remove from the organisation" text="Takes away access for good. Their audit history is kept." button="Remove…" danger busy={busy} onClick={() => onRemove(m)} />
          </ul>
        </div>
      )}
    </Modal>
  )
}

const expiresIn = (iso: string) => { const d = daysUntil(iso) ?? 0; return d <= 0 ? 'until today' : d === 1 ? 'one more day' : `${d} more days` }

function MemberAction({ title, text, button, onClick, busy, danger }: { title: string; text: string; button: string; onClick: () => void; busy: boolean; danger?: boolean }) {
  return (
    <li className="flex flex-wrap items-center gap-3 py-3 border-t border-line">
      <div className="flex-1 min-w-[200px]"><div className="font-semibold">{title}</div><div className="text-xs text-muted">{text}</div></div>
      <button type="button" className={`btn btn-sm ${danger ? 'btn-danger' : ''}`} disabled={busy} onClick={onClick}>{button}</button>
    </li>
  )
}
