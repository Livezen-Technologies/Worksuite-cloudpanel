import { useState } from 'react'
import { Link, useNavigate, useSearchParams } from 'react-router'
import { downloadFile } from '../../../api/client'
import { useAction, useList, useOne } from '../../../api/hooks'
import { PageHeader, StatTile } from '../../../components/Card'
import { Badge, StatusBadge } from '../../../components/Badge'
import { DataTable } from '../../../components/DataTable'
import { FormModal } from '../../../components/FormModal'
import { Icon } from '../../../components/Icon'
import { ConfirmDialog, Modal } from '../../../components/Overlay'
import Select from '../../../components/Select'
import { Tabs } from '../../../components/Tabs'
import { useToast } from '../../../components/Toasts'
import { useAuth } from '../../../lib/auth'
import { ago } from '../../../lib/format'
import type { R } from '../../../lib/util'
import { Avatar, memberStatus, signIn, toRole } from './shared'

type Tab = 'all' | 'active' | 'invited' | 'suspended'

/** Settings › Users & Teams (docs/iam/PLAN.md §2): counts, tabs, search, role filter, CSV export and the member table. */
export function UsersTeams() {
  const [params, setParams] = useSearchParams()
  const tab = (['active', 'invited', 'suspended'].includes(params.get('tab') ?? '') ? params.get('tab') : 'all') as Tab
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
  const all = roles.rows.map(toRole)
  const assignable = all.filter((r) => !r.archived)
  const roleLabel = (n: string) => all.find((x) => x.name === n)?.label ?? n.replace(/_/g, ' ')
  const s = stats.item ?? {}
  const setParam = (k: string, v: string) => setParams((p) => { const n = new URLSearchParams(p); if (v && v !== 'all') n.set(k, v); else n.delete(k); return n }, { replace: true })
  const act = (r: R, path: string, label: string, success: string, body?: R) => run({ path: `/users/${r.id}/${path}`, body: body ?? {}, label, success }).then(() => setManage(null)).catch(() => {})
  const exportCsv = () => downloadFile('/users/export', query, 'users.csv').catch((e) => toast.error(e, 'Export failed'))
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
        <StatTile label="Invited" value={s.invited ?? '—'} iconTone="y" icon={<Icon name="clock" size={16} />} />
        <StatTile label="Suspended" value={s.suspended ?? '—'} iconTone="r" icon={<Icon name="pause" size={16} />} />
      </div>
      <Tabs label="Member status" value={tab} onChange={(v) => setParam('tab', v)} tabs={[
        { id: 'all', label: 'All users' }, { id: 'active', label: 'Active users' }, { id: 'invited', label: `Invitations${s.invited ? ` (${s.invited})` : ''}` }, { id: 'suspended', label: 'Suspended' },
      ]} />
      <DataTable label="Members" tableId="iam-members" rows={users.rows} loading={users.isLoading} rowKey={(r) => String(r.id)} minWidth={760} exportable={false}
        searchPlaceholder="Search name or e-mail" searchKeys={(r) => `${r.name ?? ''} ${r.email ?? ''}`}
        toolbar={<>
          <Select className="input !w-auto !min-h-8 text-sm" aria-label="Filter by role" value={role} onChange={(e) => setParam('role', e.target.value)}>
            <option value="">All roles</option>
            {all.map((r) => <option key={r.name} value={r.name}>{r.label}</option>)}
          </Select>
          <button type="button" className="btn btn-sm" onClick={exportCsv}><Icon name="download" size={15} /> Export CSV</button>
        </>}
        onRowClick={(r) => nav(`/admin/users/${r.id}`)}
        empty={search || role ? 'No member matches these filters.' : tab === 'invited' ? 'No open invitations.' : tab === 'suspended' ? 'Nobody is suspended.' : 'No members yet.'}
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
      <FormModal open={invite} onClose={() => setInvite(false)} title="Invite user" submitLabel="Send invite" initial={{ role: assignable.some((r) => r.name === 'developer') ? 'developer' : assignable[0]?.name }}
        fields={[{ name: 'email', label: 'Email', type: 'email', required: true }, { name: 'name', label: 'Name' }, { name: 'role', label: 'Role', type: 'select', required: true, options: assignable.map((r) => ({ value: r.name, label: r.label })) }]}
        onSubmit={(v) => run({ path: '/users/invite', body: v, label: 'Invite', success: `Invite sent to ${v.email}` })} />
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
            <dt className="text-muted">Last active</dt><dd className="m-0">{m.last_activity_at ?? m.last_login_at ? ago(m.last_activity_at ?? m.last_login_at) : 'never'}</dd>
          </dl>
          <ul className="m-0 p-0 list-none flex flex-col">
            {m.invited && <MemberAction title="Resend the invitation" text="Sends a new link; the old one stops working." button="Resend" busy={busy} onClick={() => act(m, 'resend-invite', 'Resend invite', `Invitation sent to ${m.email}`)} />}
            <MemberAction title="Send a password reset link" text="They get an email with a link that works for one hour." button="Send link" busy={busy} onClick={() => act(m, 'password-reset', 'Send reset link', `Reset link sent to ${m.email}`)} />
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

function MemberAction({ title, text, button, onClick, busy, danger }: { title: string; text: string; button: string; onClick: () => void; busy: boolean; danger?: boolean }) {
  return (
    <li className="flex flex-wrap items-center gap-3 py-3 border-t border-line">
      <div className="flex-1 min-w-[200px]"><div className="font-semibold">{title}</div><div className="text-xs text-muted">{text}</div></div>
      <button type="button" className={`btn btn-sm ${danger ? 'btn-danger' : ''}`} disabled={busy} onClick={onClick}>{button}</button>
    </li>
  )
}
