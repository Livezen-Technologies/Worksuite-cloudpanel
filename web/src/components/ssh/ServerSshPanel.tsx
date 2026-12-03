import { useState } from 'react'
import { useAction, useList, useOne } from '../../api/hooks'
import { Card, Empty, Field, StatTile, Toggle } from '../Card'
import { Badge } from '../Badge'
import { DataTable, type Column } from '../DataTable'
import { Modal } from '../Overlay'
import { Tabs } from '../Tabs'
import { Icon } from '../Icon'
import Select from '../Select'
import type { R } from '../../lib/util'
import {
  ActivityLog, CreateSshAccessWizard, EnforcementNotice, PROFILE_LABEL, durationLabel, grantColumns, METHOD_LABEL, useGrantActions,
  type SshGrant, type SshOptions, type SshStats,
} from './sshShared'

const SUB = ['Access', 'Requests', 'Activity', 'Policy'] as const
type Sub = (typeof SUB)[number]

export interface SshScope { role: string | null; kind: 'super_admin' | 'server_manager' | 'approver' | 'user'; manager: boolean; max_profile: string; may_revoke: boolean; policies: boolean; emergency: boolean }
interface Coverage { state: 'on' | 'off' | 'unsupported'; text: string; path?: string }
interface Listing {
  stats?: SshStats; policy?: R | null; policy_error?: string; enforcement?: NodeEnforcement; scope?: SshScope
  coverage?: Record<string, Coverage>; limits?: { max_profile: string; may_revoke: boolean; allow_emergency: boolean }
}

const KIND_LABEL: Record<SshScope['kind'], string> = { super_admin: 'Super Admin', server_manager: 'Server Manager for this server', approver: 'Approver (all servers)', user: 'Platform user' }

/**
 * Servers › <server> › SSH (docs/ssh-access/PLAN.md §11, spec v2): Access, Requests, Activity and Policy, with counts
 * that only call an access active when the server's agent confirmed it. Every action is checked again by the API,
 * including the server scope of a Server Manager.
 */
export function ServerSshPanel({ serverId }: { serverId: string }) {
  const [sub, setSub] = useState<Sub>('Access')
  const [wizard, setWizard] = useState(false)
  const [emergency, setEmergency] = useState(false)
  const list = useList<SshGrant>(`/servers/${serverId}/ssh/access`, { per_page: 200 }, { refetchInterval: 30000 })
  const extra = list.data as unknown as Listing | undefined
  const stats = extra?.stats
  const scope = extra?.scope
  const opts = useOne<SshOptions>('/ssh/options')
  const { actions, dialogs } = useGrantActions({ maxProfile: scope?.max_profile })
  const can = opts.item?.can
  const access = list.rows.filter((g) => g.status !== 'pending')
  const requests = list.rows.filter((g) => g.status === 'pending')
  const showRequests = !scope || scope.max_profile !== 'none' || requests.length > 0
  const tabs = SUB.filter((s) => (s === 'Requests' ? showRequests : s === 'Policy' ? !!scope?.policies : true))
  const current: Sub = tabs.includes(sub) ? sub : 'Access'
  const unprovisioned = stats ? Math.max(0, stats.active - (stats.provisioned ?? 0) - (stats.provisioning ?? 0) - (stats.failed ?? 0)) : null

  if (list.error) {
    return <Card title="SSH access"><p role="alert" className="m-0 text-sm text-danger">{list.error instanceof Error ? list.error.message : 'You cannot see SSH access on this server.'}</p></Card>
  }

  return (
    <div className="flex flex-col gap-4">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="min-w-0">
          <h2 className="m-0 text-lg font-semibold">SSH access</h2>
          <p className="m-0 text-sm text-muted">Who may reach this server, with which Linux privileges, approved by whom, and what is recorded.{scope && <> You are: <span className="font-medium">{KIND_LABEL[scope.kind]}</span>.</>}</p>
        </div>
        <div className="flex flex-wrap gap-2">
          {scope?.emergency && extra?.limits?.allow_emergency && <button type="button" className="btn" onClick={() => setEmergency(true)}><Icon name="shield" size={16} /> Emergency root</button>}
          {(can?.request || can?.assign) && <button type="button" className="btn btn-primary" onClick={() => setWizard(true)}><Icon name="plus" size={16} /> {can?.assign ? 'Create SSH access' : 'Request access'}</button>}
        </div>
      </div>
      <EnforcementNotice />
      {extra?.enforcement?.enabled && <NodeEnforcementCard serverId={serverId} e={extra.enforcement} canConfigure={!!scope?.policies} />}
      <div className="grid gap-3" style={{ gridTemplateColumns: 'repeat(auto-fit, minmax(170px, 1fr))' }}>
        <StatTile label="Active users" value={stats?.provisioned ?? '—'} delta={stats?.provisioning ? `${stats.provisioning} provisioning` : 'Confirmed by the server'} icon={<Icon name="users" size={16} />} iconTone="g" />
        <StatTile label="Pending requests" value={stats?.pending ?? '—'} delta="Waiting for an approver" icon={<Icon name="clock" size={16} />} iconTone="y" />
        <StatTile label="Active sessions" value="Not tracked" delta="Sessions connect to the server directly" icon={<Icon name="pulse" size={16} />} iconTone="n" />
        <StatTile label="Approved, not provisioned" value={unprovisioned ?? '—'} delta={stats?.failed ? `${stats.failed} failed` : 'No account on the server'} icon={<Icon name="archive" size={16} />} iconTone="b" />
      </div>
      <Tabs tabs={tabs.map((s) => ({ id: s, label: s === 'Requests' && requests.length ? <>Requests <Badge tone="y">{requests.length}</Badge></> : s }))} value={current} onChange={setSub} label="SSH sections" />

      {current === 'Access' && <DataTable label="SSH access on this server" tableId="server-ssh-access-v2" rows={access} columns={grantColumns()} rowKey={(g) => g.id}
        loading={list.isLoading} actions={actions} searchKeys={(g) => `${g.user?.email ?? ''} ${g.linux_account?.name ?? ''} ${g.purpose} ${g.ticket_ref ?? ''}`}
        empty={<Empty icon="shield">Nobody has SSH access to this server. Request access to get a personal account for a limited time.</Empty>} />}
      {current === 'Requests' && <>
        {scope?.kind === 'server_manager' && <p className="m-0 text-sm text-muted">As Server Manager you may decide requests up to <span className="font-medium">{PROFILE_LABEL[scope.max_profile] ?? scope.max_profile}</span> on this server, and never your own. Anything above goes to a Super Admin.</p>}
        <DataTable label="SSH access requests" tableId="server-ssh-requests-v2" rows={requests} columns={grantColumns()} rowKey={(g) => g.id}
          loading={list.isLoading} actions={actions} empty={<Empty icon="inbox">No request is waiting.</Empty>} />
      </>}
      {current === 'Activity' && <>
        <CoverageCard coverage={extra?.coverage} />
        <ActivityLog path={`/servers/${serverId}/ssh/activity`} label="SSH activity on this server" server />
      </>}
      {current === 'Policy' && <PolicyTab key={String(extra?.policy?.id ?? 'none')} serverId={serverId} policy={extra?.policy ?? null} error={extra?.policy_error} />}
      <CreateSshAccessWizard open={wizard} onClose={() => setWizard(false)} serverId={serverId} />
      {emergency && <EmergencyDialog serverId={serverId} onClose={() => setEmergency(false)} />}
      {dialogs}
    </div>
  )
}

const COVERAGE_LABEL: Record<string, string> = {
  access_events: 'Access events in the panel', server_log: 'Date-named log on the server', sign_ins: 'SSH sign-ins and sign-outs',
  terminal_recording: 'Terminal session recording', command_capture: 'Command capture',
}
const COVERAGE_STATE: Record<Coverage['state'], [string, 'g' | 'n' | 'r']> = { on: ['Recorded', 'g'], off: ['Not recorded', 'n'], unsupported: ['Not available', 'r'] }

/** Spec v2: access-event logging is not terminal recording; show what is actually covered. */
export function CoverageCard({ coverage }: { coverage?: Record<string, Coverage> }) {
  if (!coverage) return null
  return (
    <Card title="What is recorded" subtitle="Access events are not terminal recordings. This is the actual coverage for this server.">
      <ul className="m-0 flex list-none flex-col gap-2 p-0 text-sm">
        {Object.entries(coverage).map(([k, c]) => (
          <li key={k} className="flex flex-col gap-0.5 sm:flex-row sm:items-start sm:gap-3">
            <span className="flex min-w-[15rem] items-center gap-2"><Badge tone={COVERAGE_STATE[c.state]?.[1] ?? 'n'}>{COVERAGE_STATE[c.state]?.[0] ?? c.state}</Badge><span className="font-medium">{COVERAGE_LABEL[k] ?? k}</span></span>
            <span className="text-muted">{c.text}{c.path && <> <span className="font-mono text-xs">{c.path}</span></>}</span>
          </li>
        ))}
      </ul>
    </Card>
  )
}

const APPROVAL: Record<string, string> = { always: 'Always', production_or_privileged: 'Production servers and sudo access', never: 'Never (approvers only)' }
const DURATIONS = [15, 30, 60, 120, 240, 480, 1440]

/** Super Admins only (the API refuses Server Managers): profiles, durations and Server Manager limits for this server. */
function PolicyTab({ serverId, policy, error }: { serverId: string; policy: R | null; error?: string }) {
  const { run, busy } = useAction()
  const levels = (policy?.access_levels as string[] | undefined) ?? []
  const own = policy?.scope === 'server'
  const [f, setF] = useState(() => ({
    standard: levels.includes('standard') || levels.includes('monitoring'), sudo: levels.includes('admin') && !!policy?.allow_sudo,
    max: Number(policy?.max_duration_minutes ?? 1440), approval: String(policy?.approval ?? 'production_or_privileged'),
    manager: String(policy?.manager_max_profile ?? 'standard'), revoke: policy?.manager_may_revoke !== false, emergency: policy?.allow_emergency !== false,
  }))
  const set = (p: Partial<typeof f>) => setF((x) => ({ ...x, ...p }))
  if (!policy) return <><Card title="Policy"><p role="alert" className="m-0 text-sm text-danger">{error ?? 'No policy applies, so SSH access to this server is refused.'}</p></Card><ManagersCard serverId={serverId} /></>
  const save = () => {
    const access_levels = [...(f.standard ? ['monitoring', 'standard'] : []), ...(f.sudo ? ['admin'] : [])]
    const body = { access_levels, allow_sudo: f.sudo, max_duration_minutes: f.max, approval: f.approval, manager_max_profile: f.manager, manager_may_revoke: f.revoke, allow_emergency: f.emergency }
    run(own
      ? { path: `/ssh/policies/${String(policy.id)}`, method: 'PATCH', body, label: 'Save SSH policy', success: 'Policy saved' }
      : { path: '/ssh/policies', body: { ...body, name: `Server ${serverId.slice(0, 8)}`, scope: 'server', scope_value: serverId, connection_methods: policy.connection_methods }, label: 'Save SSH policy', success: 'Server policy created' }).catch(() => {})
  }
  return (
    <div className="flex flex-col gap-4">
      <Card title="Access profiles and limits" subtitle={own ? `This server has its own policy (${String(policy.name)}).` : `This server follows "${String(policy.name)}". Saving creates a policy for this server only.`}
        actions={<button type="button" className="btn btn-primary btn-sm" disabled={busy || (!f.standard && !f.sudo)} onClick={save}>Save</button>}>
        <div className="grid gap-4 sm:grid-cols-2">
          <Field label="Allowed profiles" hint="Emergency root is separate (below) and is never requested.">
            <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={f.standard} onChange={(e) => set({ standard: e.target.checked })} /> Standard shell (no sudo)</label>
            <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={f.sudo} onChange={(e) => set({ sudo: e.target.checked, manager: !e.target.checked && f.manager === 'sudo' ? 'standard' : f.manager })} /> Sudo</label>
          </Field>
          <Field label="Longest access">
            <Select className="input" value={String(f.max)} onChange={(e) => set({ max: Number(e.target.value) })} aria-label="Longest access">
              {DURATIONS.map((m) => <option key={m} value={m}>{durationLabel(m)}</option>)}
            </Select>
          </Field>
          <Field label="Second-person approval">
            <Select className="input" value={f.approval} onChange={(e) => set({ approval: e.target.value })} aria-label="Second-person approval">
              {Object.entries(APPROVAL).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
            </Select>
          </Field>
          <Field label="Server Managers may approve up to" hint="A Server Manager never approves their own request or anything above this.">
            <Select className="input" value={f.manager} onChange={(e) => set({ manager: e.target.value })} aria-label="Server Manager approval limit">
              <option value="none">Nothing (Super Admins decide)</option>
              <option value="standard">Standard shell</option>
              <option value="sudo" disabled={!f.sudo}>Sudo</option>
            </Select>
          </Field>
          <Toggle label="Server Managers may revoke access on this server" checked={f.revoke} onChange={(v) => set({ revoke: v })} />
          <Toggle label="Allow emergency root (Super Admins, two-factor code, at most 1 hour)" checked={f.emergency} onChange={(v) => set({ emergency: v })} />
        </div>
        <p className="mb-0 mt-3 text-xs text-muted">Methods: {((policy.connection_methods as string[] | undefined) ?? []).map((m) => METHOD_LABEL[m] ?? m).join(', ')} · Source addresses: {(policy.allowed_cidrs as string[] | undefined)?.length ? (policy.allowed_cidrs as string[]).join(', ') : 'any'} · Other settings under Security › SSH Access Management › Access policies.</p>
      </Card>
      <ManagersCard serverId={serverId} />
    </div>
  )
}

interface Manager { id: string; user: { id: string; name: string; email: string } | null; role: string | null; assigned_by: string | null; created_at: string }

function ManagersCard({ serverId }: { serverId: string }) {
  const q = useList<Manager>(`/servers/${serverId}/ssh/managers`)
  const people = useList<R>('/users', { per_page: 200 })
  const { run, busy } = useAction()
  const [pick, setPick] = useState('')
  const candidates = people.rows.filter((p) => String(p.role ?? '') === 'server_manager' && p.status === 'active' && !q.rows.some((m) => m.user?.id === String(p.id)))
  const cols: Column<Manager>[] = [
    { key: 'user', header: 'Server Manager', value: (m) => m.user?.email ?? '', render: (m) => <span className="flex flex-col"><span className="font-medium">{m.user?.name}</span><span className="text-xs text-muted">{m.user?.email}</span></span> },
    { key: 'assigned_by', header: 'Assigned by', value: (m) => m.assigned_by ?? '' },
    { key: 'created_at', header: 'Since', kind: 'date', value: (m) => m.created_at, render: (m) => new Date(m.created_at).toLocaleDateString() },
  ]
  return (
    <Card title="Server Managers" subtitle="They manage SSH access on this server only, within the limits above. Being a Server Manager gives no sudo or root: their own shell is a grant like anyone else's." pad={false}>
      <div className="flex flex-wrap items-end gap-2 p-3">
        <Select className="input !w-auto" value={pick} onChange={(e) => setPick(e.target.value)} aria-label="Person to assign">
          <option value="">Choose a member with the Server Manager role…</option>
          {candidates.map((p) => <option key={String(p.id)} value={String(p.id)}>{String(p.name ?? p.email)} · {String(p.email)}</option>)}
        </Select>
        <button type="button" className="btn btn-sm" disabled={!pick || busy} onClick={() => run({ path: `/servers/${serverId}/ssh/managers`, body: { user_id: pick }, label: 'Assign Server Manager', success: 'Assigned' }).then(() => setPick('')).catch(() => {})}>Assign</button>
      </div>
      <DataTable label="Server Managers" rows={q.rows} columns={cols} rowKey={(m) => m.id} loading={q.isLoading} layouts={false} exportable={false} savedViews={false}
        actions={(m) => [{ label: 'Remove', icon: 'close', danger: true, onClick: () => { run({ path: `/servers/${serverId}/ssh/managers/${m.user?.id ?? ''}`, method: 'DELETE', label: 'Remove Server Manager', success: 'Removed' }).catch(() => {}) } }]}
        empty={<Empty compact icon="users">No Server Manager is assigned to this server.</Empty>} />
    </Card>
  )
}

/** Emergency root (D24): Super Admin only, own key, a current two-factor code, at most an hour, never a root login. */
function EmergencyDialog({ serverId, onClose }: { serverId: string; onClose: () => void }) {
  const opts = useOne<SshOptions>('/ssh/options')
  const { run, busy } = useAction()
  const [f, setF] = useState({ minutes: 30, purpose: '', ticket: '', key: '', otp: '' })
  const set = (p: Partial<typeof f>) => setF((x) => ({ ...x, ...p }))
  const ok = f.purpose.trim().length >= 10 && !!f.key && f.otp.length >= 6
  const submit = () => {
    run({ path: `/servers/${serverId}/ssh/emergency`, label: 'Emergency root', success: 'Emergency root started',
      body: { duration_minutes: f.minutes, purpose: f.purpose.trim(), ticket_ref: f.ticket.trim() || undefined, user_ssh_key_id: f.key, otp: f.otp } }).then(onClose).catch(() => {})
  }
  return (
    <Modal open onClose={onClose} title="Emergency root" subtitle="Break-glass access for you, logged and alerted"
      footer={<><button type="button" className="btn" onClick={onClose}>Cancel</button><button type="button" className="btn btn-primary" disabled={!ok || busy} onClick={submit}>{busy ? 'Working…' : 'Start emergency root'}</button></>}>
      <div className="flex flex-col gap-3 text-sm">
        <p className="m-0">You get a personal account with full sudo for a short time, signed in with your own key. It is not a direct root login. A critical alert is raised, every step is logged, and the account is locked at the end even if the panel is unreachable.</p>
        <Field label="Duration"><Select className="input" value={String(f.minutes)} onChange={(e) => set({ minutes: Number(e.target.value) })} aria-label="Duration">
          {[15, 30, 60].map((m) => <option key={m} value={m}>{durationLabel(m)}</option>)}</Select></Field>
        <Field label="Your SSH key"><Select className="input" value={f.key} onChange={(e) => set({ key: e.target.value })} aria-label="Your SSH key">
          <option value="">Choose one of your keys…</option>{(opts.item?.keys ?? []).map((k) => <option key={k.id} value={k.id}>{k.name} · {k.fingerprint}</option>)}</Select></Field>
        <Field label="Reason" required><textarea className="input min-h-[72px]" value={f.purpose} onChange={(e) => set({ purpose: e.target.value })} aria-label="Reason" /></Field>
        <Field label="Ticket reference (optional)"><input className="input" value={f.ticket} onChange={(e) => set({ ticket: e.target.value })} aria-label="Ticket reference" /></Field>
        <Field label="Two-factor code" required><input className="input font-mono tracking-widest" inputMode="numeric" autoComplete="one-time-code" maxLength={12} value={f.otp} onChange={(e) => set({ otp: e.target.value.replace(/\s/g, '') })} aria-label="Two-factor code" /></Field>
      </div>
    </Modal>
  )
}

export function PolicyCard({ policy, error }: { policy: R | null; error?: string }) {
  if (!policy) return <Card title="SSH policy"><p role="alert" className="m-0 text-sm text-danger">{error ?? 'No policy applies, so SSH access to this server is refused.'}</p></Card>
  const rows: [string, string][] = [
    ['Policy', String(policy.name)],
    ['Access levels', (policy.access_levels as string[]).join(', ')],
    ['Connection methods', (policy.connection_methods as string[]).map((m) => METHOD_LABEL[m] ?? m).join(', ')],
    ['Longest access', durationLabel(Number(policy.max_duration_minutes))],
    ['Second-person approval', APPROVAL[String(policy.approval)] ?? String(policy.approval)],
    ['Sudo', policy.allow_sudo ? 'Allowed' : 'Not allowed'],
  ]
  return (
    <Card title="SSH policy for this server">
      <dl className="m-0 grid gap-x-4 gap-y-2 text-sm sm:grid-cols-[220px_1fr]">
        {rows.map(([k, v]) => <div key={k} className="contents"><dt className="text-muted">{k}</dt><dd className="m-0">{v}</dd></div>)}
      </dl>
    </Card>
  )
}

export interface NodeEnforcement { enabled: boolean; ca_configured: boolean; ca_fingerprint: string | null; state: 'pending' | 'ready' | 'failed' | null; at: string | null; message: string | null }
const NODE_STATE: Record<string, [string, 'g' | 'y' | 'r' | 'n']> = { ready: ['Enforceable', 'g'], pending: ['Waiting for the agent', 'y'], failed: ['Not enforceable', 'r'] }

/**
 * Whether this server enforces SSH access. Until the agent confirms ssh.configure (CA trust, revocation list, the
 * ws-access sshd drop-in), external SSH and SFTP accesses are refused here.
 */
export function NodeEnforcementCard({ serverId, e, canConfigure }: { serverId: string; e: NodeEnforcement; canConfigure: boolean }) {
  const { run, busy } = useAction()
  const [label, tone]: [string, 'g' | 'y' | 'r' | 'n'] = e.state ? NODE_STATE[e.state] ?? [e.state, 'n'] : ['Not configured', 'n']
  return (
    <Card title="SSH enforcement on this server" actions={canConfigure && e.ca_configured
      ? <button type="button" className="btn btn-sm" disabled={busy || e.state === 'pending'} onClick={() => run({ path: `/servers/${serverId}/ssh/enforcement`, label: 'Configure SSH enforcement', success: 'Sent to the agent' }).catch(() => {})}>
          {e.state === 'ready' || e.state === 'failed' ? 'Apply again' : 'Enable SSH enforcement'}</button>
      : undefined}>
      <div className="flex flex-col gap-2 text-sm">
        <div className="flex flex-wrap items-center gap-2"><Badge tone={tone}>{label}</Badge>{e.at && <span className="text-xs text-muted">since {new Date(e.at).toLocaleString()}</span>}</div>
        {e.message && <p role="alert" className="m-0 text-danger">{e.message}</p>}
        {!e.ca_configured && <p role="alert" className="m-0 text-danger">The SSH certificate authority is not configured on this panel (SSH_CA_KEK), so external SSH and SFTP are refused.</p>}
        <p className="m-0 text-muted">{e.state === 'ready'
          ? 'Approved external SSH and SFTP accesses get a personal account here. It is locked, and its sessions ended, when the access ends; its home directory is kept.'
          : 'External SSH and SFTP accesses are refused on this server until its agent confirms the SSH configuration. Root login and existing keys are not touched.'}</p>
        {e.ca_fingerprint && <p className="m-0 text-xs text-muted">User CA <span className="font-mono">{e.ca_fingerprint}</span></p>}
      </div>
    </Card>
  )
}
