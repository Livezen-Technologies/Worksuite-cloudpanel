import { useState } from 'react'
import { Link } from 'react-router'
import { useAction, useList, useOne } from '../../api/hooks'
import { downloadFile } from '../../api/client'
import { Card, Empty, Field, PageHeader, StatTile, Toggle } from '../../components/Card'
import { Badge } from '../../components/Badge'
import { DataTable, type Column } from '../../components/DataTable'
import { Tabs } from '../../components/Tabs'
import { Icon } from '../../components/Icon'
import { ConfirmDialog, Modal } from '../../components/Overlay'
import { SshKeyManager } from '../../components/SshKeys'
import Select from '../../components/Select'
import { useToast } from '../../components/Toasts'
import { useDocumentTitle } from '../../lib/useDocumentTitle'
import type { R } from '../../lib/util'
import {
  ActivityLog, CreateSshAccessWizard, EnforcementNotice, durationLabel, grantColumns, METHOD_LABEL, useGrantActions,
  type SshGrant, type SshOptions, type SshStats,
} from '../../components/ssh/sshShared'
import { ServerSshPanel } from '../../components/ssh/ServerSshPanel'

const TABS = ['Overview', 'Servers', 'All SSH Access', 'Active Sessions', 'Access Requests', 'SSH Public Keys', 'Access Policies', 'User Permissions', 'Session Recordings', 'Activity Logs', 'Settings'] as const
type Tab = (typeof TABS)[number]

/** Security › SSH Access Management: every server's temporary SSH access in one place (docs/ssh-access/PLAN.md). */
export default function SshAccess() {
  useDocumentTitle('SSH Access Management')
  const [tab, setTab] = useState<Tab>('Overview')
  const [wizard, setWizard] = useState(false)
  const opts = useOne<SshOptions>('/ssh/options')
  const can = opts.item?.can

  return (
    <>
      <PageHeader title="SSH Access Management" subtitle="Temporary, approved and logged access to servers"
        actions={(can?.request || can?.assign) ? <button type="button" className="btn btn-primary" onClick={() => setWizard(true)}><Icon name="plus" size={16} /> Create SSH access</button> : undefined} />
      <EnforcementNotice />
      <Tabs tabs={TABS.map((t) => ({ id: t, label: t }))} value={tab} onChange={setTab} label="SSH access sections" />
      {tab === 'Overview' && <Overview onTab={setTab} />}
      {tab === 'All SSH Access' && <GrantList label="All SSH access" />}
      {tab === 'Access Requests' && <GrantList label="SSH access requests" status="pending" />}
      {tab === 'Servers' && <ServerPicker />}
      {tab === 'Active Sessions' && <Card><Empty icon="pulse">Live sessions are not tracked. People connect straight to the server with their own key and a short-lived certificate; sign-ins and sign-outs reported by the server's agent appear under Activity Logs. The in-app host terminal is not available yet.</Empty></Card>}
      {tab === 'Session Recordings' && <Card><Empty icon="file">Terminal session recording is not available. What is recorded today: access requests, approvals, provisioning, revocation and SSH sign-ins (Activity Logs), kept in the panel's append-only log. Recording needs the host terminal or a recording proxy, which are not built yet.</Empty></Card>}
      {tab === 'SSH Public Keys' && <Card title="Your SSH public keys" subtitle="External SSH and SFTP access use one of these keys. Each person manages their own under Account › SSH keys."><SshKeyManager /></Card>}
      {tab === 'Access Policies' && <Policies canEdit={!!can?.policies} />}
      {tab === 'User Permissions' && <Permissions />}
      {tab === 'Activity Logs' && <Activity />}
      {tab === 'Settings' && <Settings canEmergency={!!can?.emergency} />}
      <CreateSshAccessWizard open={wizard} onClose={() => setWizard(false)} />
    </>
  )
}

function Overview({ onTab }: { onTab: (t: Tab) => void }) {
  const o = useOne<{ stats: SshStats; pending: SshGrant[]; servers: { id: string; name: string; environment: string; status: string; open: number }[] }>('/ssh/overview', undefined, { refetchInterval: 30000 })
  const { actions, dialogs } = useGrantActions()
  const s = o.item?.stats
  const serverCols: Column<R>[] = [
    { key: 'name', header: 'Server', render: (r) => <Link className="link-action" to={`/admin/servers/${r.id}`}>{String(r.name)}</Link>, value: (r) => String(r.name) },
    { key: 'environment', header: 'Environment' },
    { key: 'status', header: 'Status', render: (r) => <Badge>{String(r.status)}</Badge>, value: (r) => String(r.status) },
    { key: 'open', header: 'Open access', align: 'right' },
  ]
  return (
    <div className="flex flex-col gap-4">
      <div className="grid gap-3" style={{ gridTemplateColumns: 'repeat(auto-fit, minmax(170px, 1fr))' }}>
        <StatTile label="Active access" value={s?.active ?? '—'} delta={s?.scheduled ? `${s.scheduled} scheduled` : 'Across all servers'} icon={<Icon name="users" size={16} />} iconTone="g" />
        <StatTile label="Live sessions" value="Not tracked" delta={s?.provisioned != null ? `${s.provisioned} provisioned on servers` : 'Sessions connect directly'} icon={<Icon name="pulse" size={16} />} iconTone="b" />
        <StatTile label="Pending approval" value={s?.pending ?? '—'} delta="Waiting for a second person" icon={<Icon name="clock" size={16} />} iconTone="y" />
        <StatTile label="Expired access" value={s?.expired ?? '—'} delta="Ended by time" icon={<Icon name="archive" size={16} />} iconTone="n" />
      </div>
      <div className="grid gap-4 2xl:grid-cols-2">
        <Card title="Waiting for approval" actions={<button type="button" className="btn btn-sm" onClick={() => onTab('Access Requests')}>All requests</button>} pad={false}>
          <DataTable label="Latest requests" rows={o.item?.pending ?? []} columns={grantColumns({ server: true }).filter((c) => ['user', 'server', 'access_level', 'status'].includes(c.key))}
            rowKey={(g) => g.id} actions={actions} loading={o.isLoading} layouts={false} exportable={false} savedViews={false} empty={<Empty compact icon="inbox">No request is waiting.</Empty>} />
        </Card>
        <Card title="Servers with open access" pad={false}>
          <DataTable label="Servers with open SSH access" rows={o.item?.servers ?? []} columns={serverCols} rowKey={(r) => String(r.id)} loading={o.isLoading}
            layouts={false} exportable={false} savedViews={false} empty={<Empty compact icon="server">No server has open SSH access.</Empty>} />
        </Card>
      </div>
      {dialogs}
    </div>
  )
}

function GrantList({ label, status }: { label: string; status?: string }) {
  const [filter, setFilter] = useState(status ?? 'all')
  const q = useList<SshGrant>('/ssh/access', { per_page: 200, status: filter }, { refetchInterval: 30000 })
  const { actions, dialogs } = useGrantActions()
  return <>
    <DataTable label={label} tableId={status ? 'ssh-requests' : 'ssh-access'} rows={q.rows} columns={grantColumns({ server: true })} rowKey={(g) => g.id} loading={q.isLoading}
      actions={actions} searchKeys={(g) => `${g.user?.email} ${g.server?.name} ${g.purpose} ${g.ticket_ref ?? ''}`}
      toolbar={!status && <Select className="input !w-auto" value={filter} onChange={(e) => setFilter(e.target.value)} aria-label="Status">
        {['all', 'open', 'pending', 'approved', 'active', 'expired', 'revoked', 'rejected'].map((s) => <option key={s} value={s}>{s === 'all' ? 'All statuses' : s === 'approved' ? 'scheduled' : s}</option>)}
      </Select>}
      empty={<Empty icon="shield">{status ? 'No request is waiting.' : 'No SSH access yet.'}</Empty>} />
    {dialogs}
  </>
}

function Activity() {
  const toast = useToast()
  return (
    <div className="flex flex-col gap-3">
      <div className="flex justify-end"><button type="button" className="btn btn-sm" onClick={() => downloadFile('/ssh/activity', { format: 'csv' }, 'ssh-activity.csv').catch((e) => toast.error(e, 'Export failed'))}><Icon name="download" size={15} /> Export CSV</button></div>
      <ActivityLog path="/ssh/activity" />
    </div>
  )
}

const LEVELS: Record<string, string> = { monitoring: 'Restricted monitoring', standard: 'Standard user', admin: 'Administrator / sudo', custom: 'Custom policy' }
const APPROVAL: Record<string, string> = { always: 'Always', production_or_privileged: 'Production and sudo', never: 'Never (approvers only)' }

function Policies({ canEdit }: { canEdit: boolean }) {
  const q = useList<R>('/ssh/policies')
  const [edit, setEdit] = useState<R | null>(null)
  const cols: Column<R>[] = [
    { key: 'name', header: 'Policy', render: (r) => <span>{String(r.name)}{r.is_default ? <Badge tone="b" className="ml-1.5">default</Badge> : null}</span>, value: (r) => String(r.name) },
    { key: 'scope', header: 'Applies to', value: (r) => (r.is_default ? 'Every server without its own policy' : `${String(r.scope).replace('_', ' ')}: ${String(r.scope_value)}`) },
    { key: 'levels', header: 'Levels', value: (r) => (r.access_levels as string[]).map((l) => LEVELS[l] ?? l).join(', ') },
    { key: 'max', header: 'Longest', value: (r) => durationLabel(Number(r.max_duration_minutes)) },
    { key: 'approval', header: 'Approval', value: (r) => APPROVAL[String(r.approval)] ?? String(r.approval) },
    { key: 'enabled', header: 'Status', render: (r) => <Badge tone={r.enabled ? 'g' : 'r'}>{r.enabled ? 'enabled' : 'disabled: access refused'}</Badge>, value: (r) => (r.enabled ? 'enabled' : 'disabled') },
  ]
  return <>
    <DataTable label="SSH access policies" rows={q.rows} columns={cols} rowKey={(r) => String(r.id)} loading={q.isLoading}
      toolbar={canEdit && <button type="button" className="btn btn-sm btn-primary" onClick={() => setEdit({})}><Icon name="plus" size={15} /> New policy</button>}
      actions={(r) => (canEdit ? [{ label: 'Edit', icon: 'pencil', onClick: () => setEdit(r) }] : [])} />
    <p className="m-0 text-xs text-muted">The most specific policy decides: server, then server group, then environment, then the default. A disabled policy refuses new access on the servers it covers. Existing accesses keep the policy they were granted under.</p>
    {edit && <PolicyForm policy={edit} onClose={() => setEdit(null)} />}
  </>
}

function PolicyForm({ policy, onClose }: { policy: R; onClose: () => void }) {
  const creating = !policy.id
  const { run, busy } = useAction()
  const servers = useList<R>(creating ? '/servers' : null)
  const [f, setF] = useState<R>({
    name: policy.name ?? '', scope: policy.scope ?? 'environment', scope_value: policy.scope_value ?? 'production',
    access_levels: policy.access_levels ?? ['monitoring', 'standard'], connection_methods: policy.connection_methods ?? ['web'],
    max_duration_minutes: policy.max_duration_minutes ?? 240, max_extensions: policy.max_extensions ?? 2, approval: policy.approval ?? 'production_or_privileged',
    require_mfa: policy.require_mfa ?? true, allow_sudo: policy.allow_sudo ?? false, enabled: policy.enabled ?? true,
    allowed_cidrs: ((policy.allowed_cidrs ?? []) as string[]).join('\n'), max_concurrent_sessions: policy.max_concurrent_sessions ?? 2,
  })
  const toggle = (k: string, v: string) => setF({ ...f, [k]: (f[k] as string[]).includes(v) ? (f[k] as string[]).filter((x) => x !== v) : [...(f[k] as string[]), v] })
  const save = () => {
    const body: R = { ...f, allowed_cidrs: String(f.allowed_cidrs).split(/[\s,]+/).filter(Boolean) }
    if (!creating) { delete body.scope; delete body.scope_value }
    if (policy.is_default) delete body.enabled
    run({ path: creating ? '/ssh/policies' : `/ssh/policies/${policy.id}`, method: creating ? 'POST' : 'PATCH', body, label: 'Save SSH policy', success: 'Policy saved' }).then(onClose).catch(() => {})
  }
  return (
    <Modal open onClose={onClose} title={creating ? 'New SSH access policy' : `Edit ${String(policy.name)}`} width={640}
      footer={<><button type="button" className="btn" onClick={onClose}>Cancel</button><button type="button" className="btn btn-primary" disabled={busy || !f.name} onClick={save}>Save</button></>}>
      <div className="grid gap-4 sm:grid-cols-2 text-sm">
        <Field label="Name" required><input className="input" value={String(f.name)} onChange={(e) => setF({ ...f, name: e.target.value })} aria-label="Name" /></Field>
        {creating && <Field label="Applies to">
          <Select className="input" value={String(f.scope)} onChange={(e) => setF({ ...f, scope: e.target.value, scope_value: e.target.value === 'environment' ? 'production' : '' })} aria-label="Applies to">
            <option value="environment">An environment</option><option value="server">One server</option>
          </Select></Field>}
        {creating && f.scope === 'environment' && <Field label="Environment"><Select className="input" value={String(f.scope_value)} onChange={(e) => setF({ ...f, scope_value: e.target.value })} aria-label="Environment">
          {['production', 'staging', 'development'].map((e) => <option key={e} value={e}>{e}</option>)}</Select></Field>}
        {creating && f.scope === 'server' && <Field label="Server"><Select className="input" value={String(f.scope_value)} onChange={(e) => setF({ ...f, scope_value: e.target.value })} aria-label="Server">
          <option value="">Choose…</option>{servers.rows.map((s) => <option key={String(s.id)} value={String(s.id)}>{String(s.name)}</option>)}</Select></Field>}
        <Field label="Access levels"><div className="flex flex-col gap-1">{Object.entries(LEVELS).map(([k, v]) => <label key={k} className="flex gap-2 items-center"><input type="checkbox" checked={(f.access_levels as string[]).includes(k)} onChange={() => toggle('access_levels', k)} />{v}</label>)}</div></Field>
        <Field label="Connection methods"><div className="flex flex-col gap-1">{Object.entries(METHOD_LABEL).map(([k, v]) => <label key={k} className="flex gap-2 items-center"><input type="checkbox" checked={(f.connection_methods as string[]).includes(k)} onChange={() => toggle('connection_methods', k)} />{v}</label>)}</div></Field>
        <Field label="Longest access"><Select className="input" value={String(f.max_duration_minutes)} onChange={(e) => setF({ ...f, max_duration_minutes: Number(e.target.value) })} aria-label="Longest access">
          {[15, 30, 60, 120, 240, 480, 1440].map((m) => <option key={m} value={m}>{durationLabel(m)}</option>)}</Select></Field>
        <Field label="Second-person approval"><Select className="input" value={String(f.approval)} onChange={(e) => setF({ ...f, approval: e.target.value })} aria-label="Approval">
          {Object.entries(APPROVAL).map(([k, v]) => <option key={k} value={k}>{v}</option>)}</Select></Field>
        <Field label="Extensions allowed"><input type="number" min={0} max={10} className="input" value={Number(f.max_extensions)} onChange={(e) => setF({ ...f, max_extensions: Number(e.target.value) })} aria-label="Extensions" /></Field>
        <Field label="Concurrent sessions"><input type="number" min={1} max={20} className="input" value={Number(f.max_concurrent_sessions)} onChange={(e) => setF({ ...f, max_concurrent_sessions: Number(e.target.value) })} aria-label="Concurrent sessions" /></Field>
        <Field label="Source addresses (empty = any)" hint="One IP or CIDR per line. Written into each certificate (source-address) when SSH enforcement is on."><textarea className="input font-mono text-xs min-h-[70px]" value={String(f.allowed_cidrs)} onChange={(e) => setF({ ...f, allowed_cidrs: e.target.value })} aria-label="Source addresses" /></Field>
        <div className="flex flex-col gap-2">
          <Toggle checked={!!f.allow_sudo} onChange={(v) => setF({ ...f, allow_sudo: v })} label="Allow sudo (administrator and custom levels)" />
          <Toggle checked={!!f.require_mfa} onChange={(v) => setF({ ...f, require_mfa: v })} label="Require MFA for production and privileged access" />
          {!policy.is_default && <Toggle checked={!!f.enabled} onChange={(v) => setF({ ...f, enabled: v })} label="Enabled (disabled refuses new access)" />}
        </div>
      </div>
    </Modal>
  )
}

const MATRIX: [string, string, string, string][] = [
  ['View SSH tab and own access', 'Yes', 'Yes', 'Yes'],
  ['Create / request access for yourself', 'Yes', 'Yes', 'Yes (needs approval)'],
  ['Give access to someone else', 'Yes', 'Yes', 'No'],
  ['Approve or reject requests', 'Yes', 'Yes', 'No'],
  ['Extend access', 'Yes', 'Yes', 'Ask an approver'],
  ['Revoke access', 'Anyone', 'Anyone', 'Own'],
  ['See everyone’s access and logs', 'Yes', 'Yes', 'No (own only)'],
  ['Configure policies', 'Yes', 'Yes', 'No'],
  ['Emergency revoke of every access', 'Yes', 'No', 'No'],
  ['Manage user permissions', 'Yes (Users & Teams)', 'No', 'No'],
]

function Permissions() {
  return (
    <Card title="Who may do what" subtitle="Built-in roles. Super administrators can give any of the ssh.* permissions to a custom role in the role editor.">
      <div className="overflow-x-auto">
        <table className="w-full text-sm border-collapse">
          <thead><tr className="text-left text-muted"><th className="py-2 pr-3 font-medium">Permission</th><th className="py-2 pr-3 font-medium">Super Admin</th><th className="py-2 pr-3 font-medium">Server Admin (Infrastructure Admin, DevOps)</th><th className="py-2 font-medium">Staff (Support Engineer)</th></tr></thead>
          <tbody>{MATRIX.map(([p, a, b, c]) => <tr key={p} className="border-t border-line"><td className="py-2 pr-3">{p}</td><td className="py-2 pr-3">{a}</td><td className="py-2 pr-3">{b}</td><td className="py-2">{c}</td></tr>)}</tbody>
        </table>
      </div>
      <p className="m-0 mt-3 text-sm"><Link className="link-action" to="/admin/users">Users &amp; Teams › Roles</Link></p>
    </Card>
  )
}

function Settings({ canEmergency }: { canEmergency: boolean }) {
  const [open, setOpen] = useState(false)
  const [reason, setReason] = useState('')
  const { run, busy } = useAction()
  return (
    <div className="flex flex-col gap-4">
      <Card title="Expiry" subtitle="Checked every minute. An access past its end is treated as expired at once, even before the check runs.">
        <p className="m-0 text-sm text-muted">Requests nobody decides within 24 hours expire. Durations: {[15, 30, 60, 120, 240, 480, 1440].map(durationLabel).join(', ')}.</p>
      </Card>
      <Card title="Emergency revocation" subtitle="Revokes every open access and request in this organisation, on every server.">
        <button type="button" className="btn btn-danger" disabled={!canEmergency} title={canEmergency ? undefined : 'Super administrators only'} onClick={() => setOpen(true)}>Revoke all SSH access</button>
      </Card>
      <ConfirmDialog open={open} onClose={() => setOpen(false)} danger busy={busy} title="Revoke every SSH access?" confirmLabel="Revoke all" confirmText="REVOKE ALL"
        onConfirm={() => run({ path: '/ssh/access/revoke-all', body: { reason, confirm: 'REVOKE ALL' }, label: 'Revoke all SSH access', success: 'Every open access was revoked' }).then(() => setOpen(false)).catch(() => {})}>
        <Field label="Reason" required><textarea className="input min-h-[70px]" value={reason} onChange={(e) => setReason(e.target.value)} aria-label="Reason" /></Field>
      </ConfirmDialog>
    </div>
  )
}

/** Servers: one server's SSH tab, for Server Managers (who have no Servers menu) and everyone else; the list is scoped by the API. */
function ServerPicker() {
  const q = useList<{ id: string; name: string; environment: string; ssh_enforcement: string | null }>('/ssh/servers')
  const [id, setId] = useState('')
  const current = id || q.rows[0]?.id || ''
  if (!q.isLoading && !q.rows.length) return <Card><Empty icon="server">No server is assigned to you.</Empty></Card>
  return (
    <div className="flex flex-col gap-4">
      <Field label="Server">
        <Select className="input !w-auto" value={current} onChange={(e) => setId(e.target.value)} aria-label="Server">
          {q.rows.map((r) => <option key={r.id} value={r.id}>{r.name} · {r.environment}</option>)}
        </Select>
      </Field>
      {current && <ServerSshPanel key={current} serverId={current} />}
    </div>
  )
}
