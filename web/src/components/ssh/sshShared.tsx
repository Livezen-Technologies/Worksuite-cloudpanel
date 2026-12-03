import { useEffect, useMemo, useState } from 'react'
import { useAction, useList, useOne } from '../../api/hooks'
import { Badge, type Tone } from '../Badge'
import { Field } from '../Card'
import { CopyButton } from '../CopyButton'
import { DataTable, type Column, type RowAction } from '../DataTable'
import { Drawer, Modal } from '../Overlay'
import { WizardChoice, WizardSection, WizardShell, type ShellStep } from '../WizardShell'
import { Icon } from '../Icon'
import Select from '../Select'
import { ago } from '../../lib/format'
import type { R } from '../../lib/util'

/**
 * SSH Access Management (docs/ssh-access/PLAN.md): shared pieces for the server SSH tab and Security › SSH Access
 * Management. Phase 1 records, approves and expires access. Phase 2 (§10), when the panel has SSH_ACCESS_ENFORCE on,
 * gives external SSH / SFTP accesses their own account on the server and a short-lived certificate.
 */

export interface SshPerson { id: string; name: string; email: string }
export interface SshGrant {
  id: string
  server: { id: string; name?: string; environment?: string; status?: string }
  user: SshPerson | null
  requested_by: SshPerson | null
  access_level: string
  access_level_label: string
  connection_methods: string[]
  purpose: string
  ticket_ref: string | null
  duration_minutes: number
  status: 'pending' | 'approved' | 'active' | 'expired' | 'revoked' | 'rejected'
  expiring_soon: boolean
  starts_at: string | null
  activated_at: string | null
  expires_at: string | null
  expires_in_seconds: number | null
  extensions: number
  decided_by: SshPerson | null
  decided_at: string | null
  decision_notes: string | null
  revoked_by: SshPerson | null
  revoked_at: string | null
  revoke_reason: string | null
  key: { id: string; name: string; fingerprint: string } | null
  policy: { id: string | null; name: string | null }
  requires_approval: boolean
  created_at: string
  can: { approve: boolean; reject: boolean; extend: boolean; revoke: boolean; certificate?: boolean } | null
  /** Phase 2: the node side of the access. */
  enforcement?: Enforcement
  enforcement_message?: string | null
  unix_account?: string | null
  certificate?: { serial: number; valid_before: string; key_fingerprint: string; issued_at: string } | null
  events?: SshEvent[]
  /** Super-administrator access: no expiry, still one recorded and revocable grant. */
  open_ended?: boolean
  linux_user?: string | null
  /** Spec v2 (docs/ssh-access/PLAN.md §11): the truthful status and what the server confirmed. */
  display_status?: DisplayStatus
  provisioned?: boolean
  provision_note?: string | null
  profile?: 'standard' | 'sudo' | 'emergency_root'
  profile_label?: string
  emergency?: boolean
  linux_account?: { name: string; state: 'planned' | 'provisioning' | 'provisioned' | 'failed' | 'locked' | 'kill_pending' | 'unconfirmed' } | null
  user_role?: string | null
  user_is_manager?: boolean
  connect?: SshConnect
}
export type DisplayStatus = 'requested' | 'approved' | 'provisioning' | 'active' | 'failed' | 'expired' | 'revoked' | 'rejected'
export interface SshConnect {
  terminal: { available: boolean; reason: string | null }
  external: { available: boolean; reason: string | null; host?: string; account?: string | null; methods?: string[]; key_file?: string; key_fingerprint?: string | null; certificate_file?: string; expires_at?: string | null }
}
export type Enforcement = 'not_enforced' | 'pending' | 'enforced' | 'failed' | 'kill_pending' | 'revoked' | 'unconfirmed'
export const ENFORCEMENT: Record<Enforcement, [string, Tone]> = {
  not_enforced: ['Record only', 'n'], pending: ['Creating account', 'y'], enforced: ['Account on server', 'g'], failed: ['Account failed', 'r'],
  kill_pending: ['Removing account', 'y'], revoked: ['Account removed', 'n'], unconfirmed: ['Removal unconfirmed', 'r'],
}
export interface SshEvent { id: number; grant_id: string; server_id: string; user_id: string; actor: string; event: string; from_status: string | null; to_status: string | null; notes: string | null; meta: R | null; ip: string | null; purpose: string | null; source?: 'panel' | 'agent'; created_at: string }
export interface SshStats { active: number; live_sessions: number | null; pending: number; expired: number; scheduled: number; provisioned?: number; provisioning?: number; failed?: number }
export interface SshOptions {
  levels: { id: string; label: string; description: string; privileged: boolean; profile?: string }[]
  profiles?: { id: string; label: string; description: string }[]
  durations: number[]
  methods: { id: string; label: string; allowed: boolean }[]
  people: (SshPerson & { role: string; methods: string[] })[]
  keys: { id: string; name: string; fingerprint: string }[]
  me: SshPerson
  can: { request: boolean; assign: boolean; approve: boolean; extend: boolean; revoke: boolean; policies: boolean; emergency: boolean; view_all: boolean }
  enforcement?: { enabled: boolean; ca_configured?: boolean }
}

export const METHOD_LABEL: Record<string, string> = { web: 'Web terminal', ssh: 'External SSH', sftp: 'SFTP' }

export function durationLabel(min: number): string {
  return min < 60 ? `${min} min` : min % 60 === 0 ? `${min / 60} h` : `${Math.floor(min / 60)} h ${min % 60} min`
}

/** "44:58" under an hour, "3 h 12 min" above, "—" when there is nothing to count. */
export function remaining(seconds: number | null | undefined): string {
  if (seconds == null) return '—'
  const s = Math.max(0, Math.floor(seconds))
  if (s < 3600) return `${String(Math.floor(s / 60)).padStart(2, '0')}:${String(s % 60).padStart(2, '0')}`
  const h = Math.floor(s / 3600)
  return `${h} h ${Math.floor((s % 3600) / 60)} min`
}

const STATUS: Record<string, [string, Tone]> = {
  pending: ['Pending approval', 'y'], approved: ['Scheduled', 'b'], active: ['Active', 'g'],
  expired: ['Expired', 'n'], revoked: ['Revoked', 'r'], rejected: ['Rejected', 'r'],
}

/** Spec v2 statuses. "Active" only when the server's agent confirmed the account. */
export const DISPLAY: Record<DisplayStatus, [string, Tone]> = {
  requested: ['Requested', 'y'], approved: ['Approved', 'b'], provisioning: ['Provisioning', 'y'], active: ['Active', 'g'],
  failed: ['Failed', 'r'], expired: ['Expired', 'n'], revoked: ['Revoked', 'r'], rejected: ['Rejected', 'r'],
}

export function SshStatusBadge({ grant }: { grant: Pick<SshGrant, 'status' | 'expiring_soon'> & { display_status?: DisplayStatus; provision_note?: string | null } }) {
  if (grant.display_status) {
    const soon = grant.display_status === 'active' && grant.expiring_soon
    const [label, tone] = DISPLAY[grant.display_status] ?? [grant.display_status, 'n']
    return <span title={grant.provision_note ?? undefined}><Badge tone={soon ? 'y' : tone}>{soon ? 'Active · expiring soon' : label}</Badge></span>
  }
  if (grant.status === 'active' && grant.expiring_soon) return <Badge tone="y">Expiring soon</Badge>
  const [label, tone] = STATUS[grant.status] ?? [grant.status, 'n']
  return <Badge tone={tone}>{label}</Badge>
}

/** Counts down from the server's expires_in_seconds; the server stays the truth on the next refetch. */
export function Countdown({ grant }: { grant: Pick<SshGrant, 'status' | 'expires_in_seconds' | 'starts_at'> }) {
  const [t0] = useState(() => Date.now())
  const [, tick] = useState(0)
  useEffect(() => {
    if (grant.status !== 'active') return
    const h = setInterval(() => tick((n) => n + 1), 1000)
    return () => clearInterval(h)
  }, [grant.status])
  if (grant.status === 'approved' && grant.starts_at) return <span className="text-muted">starts {new Date(grant.starts_at).toLocaleString()}</span>
  if (grant.status !== 'active') return <span className="text-muted">{'—'}</span>
  const left = (grant.expires_in_seconds ?? 0) - (Date.now() - t0) / 1000
  return <span className="font-mono tabular-nums">{remaining(left)}</span>
}

/**
 * Every SSH screen says what an access does on the server. Spec v2: never mix "records only" with active accounts or
 * connection instructions: with enforcement off nothing shows as Active and no instructions are shown at all.
 */
export function EnforcementNotice() {
  const opts = useOne<SshOptions>('/ssh/options')
  const on = !!opts.item?.enforcement?.enabled
  return (
    <div role="note" className="card p-3 text-sm flex gap-2 items-start" style={{ background: 'var(--b-bg)', color: 'var(--b-fg)' }}>
      <span className="font-semibold whitespace-nowrap">{on ? 'Provisioning on.' : 'Not provisioned.'}</span>
      {on
        ? <span>Approved external SSH and SFTP accesses get a personal Linux account on the server once its agent confirms it, and a short-lived certificate for the person’s own key. When access ends or is revoked the account is locked and its sessions ended; its home directory and the history are kept. The in-app host terminal is not available yet.{opts.item?.enforcement?.ca_configured === false && ' The SSH certificate authority is not configured, so external SSH is refused.'}</span>
        : <span>SSH enforcement is switched off on this panel. Accesses are requested, approved, logged and expired here, but nothing is provisioned on any server: no account, certificate, shell or SSH login. No access shows as Active and no connection instructions are shown.</span>}
    </div>
  )
}

export const PROFILE_LABEL: Record<string, string> = { standard: 'Standard shell', sudo: 'Sudo', emergency_root: 'Emergency root', none: 'Nothing' }
const ROLE_LABEL: Record<string, string> = { super_admin: 'Super Admin', server_manager: 'Server Manager', infra_admin: 'Infrastructure Admin', devops: 'DevOps', support: 'Support', viewer: 'Viewer' }
const ACCOUNT_STATE: Record<string, string> = { planned: 'not created', provisioning: 'creating', provisioned: 'on server', failed: 'failed', locked: 'locked, home kept', kill_pending: 'locking', unconfirmed: 'lock unconfirmed' }

export function grantColumns(opts: { server?: boolean } = {}): Column<SshGrant>[] {
  const cols: Column<SshGrant>[] = [
    { key: 'user', header: 'User', value: (r) => r.user?.email ?? '', render: (r) => <span className="flex flex-col"><span className="font-medium">{r.user?.name ?? '—'}</span><span className="text-xs text-muted">{r.user?.email}</span>
      {(r.user_role || r.user_is_manager) && <span className="text-xs text-muted">{ROLE_LABEL[r.user_role ?? ''] ?? r.user_role}{r.user_is_manager ? ' · manages this server' : ''}</span>}</span> },
    { key: 'linux_account', header: 'Linux account', value: (r) => r.linux_account?.name ?? '', render: (r) => r.linux_account
      ? <span className="flex flex-col"><span className="font-mono text-xs">{r.linux_account.name}</span><span className="text-xs text-muted">{ACCOUNT_STATE[r.linux_account.state] ?? r.linux_account.state}</span></span>
      : <span className="text-xs text-muted">{r.open_ended ? 'record only' : 'none'}</span> },
    { key: 'profile', header: 'Profile', value: (r) => r.profile_label ?? r.access_level_label, render: (r) => <span className="flex flex-col"><span>{r.profile_label ?? r.access_level_label}</span>{r.profile && <span className="text-xs text-muted">{r.access_level_label}</span>}</span> },
    { key: 'access_level', header: 'Access level', value: (r) => r.access_level_label, hidden: true, options: ['Restricted monitoring access', 'Standard Linux user', 'Administrator / sudo', 'Custom permission policy'] },
    { key: 'methods', header: 'Methods', value: (r) => r.connection_methods.map((m) => METHOD_LABEL[m] ?? m).join(', '), hidden: true },
    { key: 'status', header: 'Status', value: (r) => r.display_status ?? r.status, options: ['requested', 'approved', 'provisioning', 'active', 'failed', 'expired', 'revoked', 'rejected'], render: (r) => <SshStatusBadge grant={r} /> },
    { key: 'approver', header: 'Approver', value: (r) => r.decided_by?.email ?? '', render: (r) => <span className="text-xs">{r.decided_by?.email ?? '—'}</span> },
    { key: 'starts', header: 'Start', value: (r) => r.activated_at ?? r.starts_at ?? '', kind: 'date', render: (r) => <span className="text-xs">{r.activated_at || r.starts_at ? new Date((r.activated_at ?? r.starts_at)!).toLocaleString() : '—'}</span> },
    { key: 'expires', header: 'Expires', value: (r) => r.expires_in_seconds ?? -1, render: (r) => r.open_ended && r.status === 'active' ? <span>No time limit</span> : <span className="flex flex-col"><Countdown grant={r} />{r.expires_at && <span className="text-xs text-muted">{new Date(r.expires_at).toLocaleString()}</span>}</span> },
    { key: 'purpose', header: 'Purpose', className: 'whitespace-normal min-w-[12rem] max-w-[18rem]', value: (r) => `${r.purpose}${r.ticket_ref ? ` (${r.ticket_ref})` : ''}`, render: (r) => <span className="line-clamp-2">{r.purpose}{r.ticket_ref && <span className="text-muted"> · {r.ticket_ref}</span>}</span> },
    { key: 'created_at', header: 'Created', value: (r) => r.created_at, kind: 'date', render: (r) => ago(r.created_at), hidden: true },
  ]
  if (opts.server) cols.splice(1, 0, { key: 'server', header: 'Server', value: (r) => r.server?.name ?? '', render: (r) => <span>{r.server?.name}{r.server?.environment === 'production' && <Badge tone="r" className="ml-1.5">prod</Badge>}</span> })
  return cols
}

type Act = 'approve' | 'reject' | 'extend' | 'revoke'

/** Row actions + their dialogs, shared by every list. Every action is re-checked by the API. */
export function useGrantActions(opts: { maxProfile?: string } = {}) {
  const [open, setOpen] = useState<{ act: Act; grant: SshGrant } | null>(null)
  const [detail, setDetail] = useState<string | null>(null)
  const [connect, setConnect] = useState<SshGrant | null>(null)
  const actions = (g: SshGrant): RowAction[] => [
    { label: 'Details', icon: 'eye', onClick: () => setDetail(g.id) },
    // Spec v2: a connection action only when the server confirmed the access.
    ...(g.display_status === 'active' && g.connect && (g.connect.external.available || g.connect.terminal.available) ? [{ label: 'Connect', icon: 'play', onClick: () => setConnect(g) }] : []),
    ...(g.can?.approve ? [{ label: 'Approve', icon: 'check', onClick: () => setOpen({ act: 'approve' as Act, grant: g }) }] : []),
    ...(g.can?.reject ? [{ label: 'Reject', icon: 'close', onClick: () => setOpen({ act: 'reject' as Act, grant: g }), menuOnly: true }] : []),
    ...(g.can?.extend ? [{ label: 'Extend', icon: 'clock', onClick: () => setOpen({ act: 'extend' as Act, grant: g }), menuOnly: true }] : []),
    ...(g.can?.revoke ? [{ label: 'Revoke', icon: 'stop', danger: true, confirm: false, onClick: () => setOpen({ act: 'revoke' as Act, grant: g }), menuOnly: true }] : []),
  ]
  const dialogs = <>
    {open && <GrantActionDialog act={open.act} grant={open.grant} maxProfile={opts.maxProfile} onClose={() => setOpen(null)} />}
    <GrantDrawer id={detail} onClose={() => setDetail(null)} onAct={(act, grant) => setOpen({ act, grant })} onConnect={setConnect} />
    {connect && <ConnectDialog grant={connect} onClose={() => setConnect(null)} />}
  </>
  return { actions, dialogs, showDetail: setDetail }
}

const ACT: Record<Act, { title: string; label: string; field?: 'notes' | 'reason'; required?: boolean; hint: string }> = {
  approve: { title: 'Approve SSH access', label: 'Approve', field: 'notes', hint: 'Notes (optional) are kept with the approval.' },
  reject: { title: 'Reject SSH access request', label: 'Reject', field: 'notes', required: true, hint: 'Say why; the requester sees it.' },
  extend: { title: 'Extend SSH access', label: 'Extend', field: 'notes', hint: 'The old and new expiry are logged.' },
  revoke: { title: 'Revoke SSH access', label: 'Revoke', field: 'reason', required: true, hint: 'The reason is kept in the activity log.' },
}

export function GrantActionDialog({ act, grant, maxProfile, onClose }: { act: Act; grant: SshGrant; maxProfile?: string; onClose: () => void }) {
  const { run, busy } = useAction()
  const [text, setText] = useState('')
  const [minutes, setMinutes] = useState(30)
  const a = ACT[act]
  const missing = a.required && text.trim().length < 3
  const submit = () => run({
    path: `/ssh/access/${grant.id}/${act}`, label: a.title, success: `${a.label}d`,
    // Approve repeats the requested level: the API refuses any other, so an approver can never raise it silently.
    body: act === 'extend' ? { minutes, notes: text || undefined } : act === 'approve' ? { notes: text || undefined, access_level: grant.access_level } : { [a.field!]: text || undefined },
  }).then(onClose).catch(() => {})
  return (
    <Modal open onClose={onClose} title={a.title} subtitle={`${grant.user?.email ?? ''} on ${grant.server?.name ?? 'the server'}`}
      footer={<><button type="button" className="btn" onClick={onClose}>Cancel</button>
        <button type="button" className={`btn btn-primary ${act === 'revoke' || act === 'reject' ? '!bg-danger !border-danger' : ''}`} disabled={busy || missing} onClick={submit}>{busy ? 'Working…' : a.label}</button></>}>
      <div className="flex flex-col gap-3 text-sm">
        {(act === 'approve' || act === 'reject') ? (
          <dl className="m-0 grid grid-cols-[150px_1fr] gap-x-3 gap-y-1.5">
            <dt className="text-muted">Requester</dt><dd className="m-0">{grant.requested_by?.email ?? grant.user?.email}{grant.requested_by && grant.user && grant.requested_by.id !== grant.user.id ? ` for ${grant.user.email}` : ''}</dd>
            <dt className="text-muted">Requested profile</dt><dd className="m-0">{grant.profile_label ?? grant.access_level_label} <span className="text-muted">({grant.access_level_label})</span></dd>
            <dt className="text-muted">Duration</dt><dd className="m-0">{durationLabel(grant.duration_minutes)}{grant.starts_at ? `, from ${new Date(grant.starts_at).toLocaleString()}` : ', from approval'}</dd>
            <dt className="text-muted">Methods</dt><dd className="m-0">{grant.connection_methods.map((m) => METHOD_LABEL[m]).join(', ')}</dd>
            <dt className="text-muted">Reason</dt><dd className="m-0 whitespace-pre-wrap">{grant.purpose}{grant.ticket_ref ? ` · ${grant.ticket_ref}` : ''}</dd>
            {maxProfile && <><dt className="text-muted">You may approve up to</dt><dd className="m-0">{PROFILE_LABEL[maxProfile] ?? maxProfile}</dd></>}
          </dl>
        ) : <>
          <p className="m-0"><span className="text-muted">Purpose:</span> {grant.purpose}</p>
          <p className="m-0"><span className="text-muted">Access:</span> {grant.access_level_label} · {grant.connection_methods.map((m) => METHOD_LABEL[m]).join(', ')} · {durationLabel(grant.duration_minutes)}</p>
        </>}
        {act === 'approve' && <p className="m-0 text-xs text-muted">You approve exactly what was asked for; the profile cannot be changed here. Reject and ask for a new request if it should differ.</p>}
        {act === 'extend' && (
          <Field label="Extend by">
            <Select className="input" value={String(minutes)} onChange={(e) => setMinutes(Number(e.target.value))} aria-label="Extend by">
              {[15, 30, 60, 120, 240, 480].map((m) => <option key={m} value={m}>{durationLabel(m)}</option>)}
            </Select>
          </Field>
        )}
        <Field label={a.field === 'reason' ? 'Reason' : 'Notes'} required={a.required} hint={a.hint}>
          <textarea className="input min-h-[80px]" value={text} onChange={(e) => setText(e.target.value)} aria-label={a.field === 'reason' ? 'Reason' : 'Notes'} />
        </Field>
      </div>
    </Modal>
  )
}

const EVENT_LABEL: Record<string, string> = {
  created: 'Created', approved: 'Approved', auto_approved: 'Approved (no second person required)', activated: 'Activated', rejected: 'Rejected',
  extended: 'Extended', revoked: 'Revoked', withdrawn: 'Withdrawn by the requester', expired: 'Expired',
  node_account_created: 'Account created on the server', node_account_failed: 'The server could not create the account',
  node_access_removed: 'Account and sessions removed from the server', revocation_unconfirmed: 'Removal not confirmed by the server',
  certificate_issued: 'Certificate downloaded', denied: 'Action refused', emergency_opened: 'Emergency root started',
  super_access_opened: 'Open-ended access recorded', super_access_changed: 'Open-ended access changed',
  node_configured: 'Server: SSH configuration confirmed', node_configure_failed: 'Server: SSH configuration failed', node_configure_rolled_back: 'Server: SSH configuration rolled back',
  node_account_provisioned: 'Server: account provisioned', node_account_updated: 'Server: account updated', node_provision_failed: 'Server: provisioning failed',
  node_account_locked: 'Server: account locked (home kept)', node_sessions_terminated: 'Server: sessions ended', node_revoke_failed: 'Server: revocation failed',
  node_expired_locally: 'Server: expired by its own timer', ssh_login_accepted: 'SSH sign-in', ssh_login_failed: 'SSH sign-in refused', ssh_session_closed: 'SSH sign-out',
}
export const eventLabel = (e: string) => EVENT_LABEL[e] ?? e

export function GrantDrawer({ id, onClose, onAct, onConnect }: { id: string | null; onClose: () => void; onAct: (a: Act, g: SshGrant) => void; onConnect?: (g: SshGrant) => void }) {
  const { item: g } = useOne<SshGrant>(id ? `/ssh/access/${id}` : null)
  const config = g ? accessConfig(g) : ''
  const [cert, setCert] = useState(false)
  return (
    <>
    <Drawer open={!!id} onClose={onClose} title="SSH access" width={480}
      footer={g?.can && <div className="flex flex-wrap gap-2">
        {g.can.approve && <button type="button" className="btn btn-primary" onClick={() => onAct('approve', g)}>Approve</button>}
        {g.can.reject && <button type="button" className="btn" onClick={() => onAct('reject', g)}>Reject</button>}
        {g.can.extend && <button type="button" className="btn" onClick={() => onAct('extend', g)}>Extend</button>}
        {g.display_status === 'active' && g.connect?.external.available && onConnect && <button type="button" className="btn btn-primary" onClick={() => onConnect(g)}>Connect</button>}
        {g.can.certificate && <button type="button" className="btn" onClick={() => setCert(true)}>Get certificate</button>}
        {g.can.revoke && <button type="button" className="btn btn-ghost text-danger" onClick={() => onAct('revoke', g)}>Revoke</button>}
      </div>}>
      {!g ? <p className="text-sm text-muted">Loading…</p> : (
        <div className="flex flex-col gap-4 text-sm">
          <div className="flex items-center gap-2"><SshStatusBadge grant={g} /><Countdown grant={g} /></div>
          {g.provision_note && <p role="note" className="m-0 text-sm text-muted">{g.provision_note}</p>}
          <dl className="m-0 grid grid-cols-[120px_1fr] gap-x-3 gap-y-1.5">
            <dt className="text-muted">User</dt><dd className="m-0">{g.user?.name} <span className="text-muted">{g.user?.email}</span></dd>
            <dt className="text-muted">Server</dt><dd className="m-0">{g.server?.name} <span className="text-muted">{g.server?.environment}</span></dd>
            <dt className="text-muted">Profile</dt><dd className="m-0">{g.profile_label ?? g.access_level_label} <span className="text-muted">({g.access_level_label})</span></dd>
            {g.linux_account && <><dt className="text-muted">Linux account</dt><dd className="m-0"><span className="font-mono text-xs">{g.linux_account.name}</span> <span className="text-muted">{ACCOUNT_STATE[g.linux_account.state] ?? g.linux_account.state}</span></dd></>}
            <dt className="text-muted">Methods</dt><dd className="m-0">{g.connection_methods.map((m) => METHOD_LABEL[m]).join(', ')}</dd>
            <dt className="text-muted">Duration</dt><dd className="m-0">{durationLabel(g.duration_minutes)}{g.extensions ? ` + ${g.extensions} extension(s)` : ''}</dd>
            <dt className="text-muted">Purpose</dt><dd className="m-0 whitespace-pre-wrap">{g.purpose}</dd>
            {g.ticket_ref && <><dt className="text-muted">Ticket</dt><dd className="m-0">{g.ticket_ref}</dd></>}
            {g.key && <><dt className="text-muted">Public key</dt><dd className="m-0">{g.key.name} <span className="font-mono text-xs break-all">{g.key.fingerprint}</span></dd></>}
            <dt className="text-muted">Requested by</dt><dd className="m-0">{g.requested_by?.email} · {ago(g.created_at)}</dd>
            {g.decided_by && <><dt className="text-muted">Decided by</dt><dd className="m-0">{g.decided_by.email}{g.decision_notes ? ` · ${g.decision_notes}` : ''}</dd></>}
            {g.revoked_by && <><dt className="text-muted">Revoked by</dt><dd className="m-0">{g.revoked_by.email} · {g.revoke_reason}</dd></>}
            <dt className="text-muted">Policy</dt><dd className="m-0">{g.policy?.name ?? '—'}{g.requires_approval ? ' · second person required' : ''}</dd>
            {g.enforcement && g.enforcement !== 'not_enforced' && <><dt className="text-muted">On the server</dt><dd className="m-0 flex flex-wrap items-center gap-1.5">
              <Badge tone={ENFORCEMENT[g.enforcement]?.[1] ?? 'n'}>{ENFORCEMENT[g.enforcement]?.[0] ?? g.enforcement}</Badge>
              {g.unix_account && <span className="font-mono text-xs">{g.unix_account}</span>}
              {g.enforcement_message && <span className="text-xs text-danger">{g.enforcement_message}</span>}
            </dd></>}
            {g.certificate && <><dt className="text-muted">Certificate</dt><dd className="m-0">serial {g.certificate.serial} · valid until {new Date(g.certificate.valid_before).toLocaleString()}</dd></>}
          </dl>
          <div className="flex flex-col gap-1.5">
            <div className="flex items-center justify-between"><span className="font-semibold">Access configuration</span><CopyButton value={config} label="Copy access configuration" /></div>
            <pre className="m-0 p-3 rounded-lg bg-sel text-xs font-mono overflow-auto">{config}</pre>
          </div>
          <div>
            <div className="font-semibold mb-1.5">Activity</div>
            <ol className="list-none m-0 p-0 flex flex-col gap-2">
              {(g.events ?? []).map((e) => (
                <li key={e.id} className="flex flex-col border-l-2 border-line pl-3">
                  <span className="font-medium">{eventLabel(e.event)}</span>
                  <span className="text-xs text-muted">{e.actor} · {new Date(e.created_at).toLocaleString()}{e.notes ? ` · ${e.notes}` : ''}</span>
                </li>
              ))}
            </ol>
          </div>
        </div>
      )}
    </Drawer>
    {cert && g && <CertificateDialog grant={g} onClose={() => setCert(false)} />}
    </>
  )
}

interface IssuedCertificate { certificate: string; serial: number; principal: string; key_fingerprint: string; valid_before: string; ca_fingerprint: string; file_name: string; ssh_config: string }

/**
 * Phase 2: the holder downloads the OpenSSH certificate for their access. The server asks for a current two-factor
 * code for production, sudo or MFA-policy access (step-up); the certificate is public, the private key never leaves
 * the person's machine.
 */
export function CertificateDialog({ grant, onClose }: { grant: SshGrant; onClose: () => void }) {
  const { run, busy } = useAction()
  const [otp, setOtp] = useState('')
  const [issued, setIssued] = useState<IssuedCertificate | null>(null)
  const submit = () => run<{ data: IssuedCertificate }>({ path: `/ssh/access/${grant.id}/certificate`, body: otp ? { otp } : {}, label: 'Get certificate', success: 'Certificate issued' })
    .then((r) => setIssued(r.data)).catch(() => {})
  return (
    <Modal open onClose={onClose} title="SSH certificate" subtitle={`${grant.unix_account ?? ''} on ${grant.server?.name ?? 'the server'}`}
      footer={issued ? <button type="button" className="btn" onClick={onClose}>Done</button> : <><button type="button" className="btn" onClick={onClose}>Cancel</button>
        <button type="button" className="btn btn-primary" disabled={busy} onClick={submit}>{busy ? 'Working…' : 'Get certificate'}</button></>}>
      {!issued ? (
        <form className="flex flex-col gap-3 text-sm" onSubmit={(e) => { e.preventDefault(); submit() }}>
          <p className="m-0">The certificate lets your registered key <span className="font-mono text-xs break-all">{grant.key?.fingerprint}</span> sign in as <span className="font-mono">{grant.unix_account}</span> until the access ends. Getting a new one replaces the previous one.</p>
          <Field label="Two-factor code" hint="The current code from your authenticator app. Needed for production, sudo and MFA-policy access.">
            <input className="input font-mono tracking-widest" inputMode="numeric" autoComplete="one-time-code" maxLength={12} value={otp} onChange={(e) => setOtp(e.target.value.replace(/\s/g, ''))} aria-label="Two-factor code" />
          </Field>
        </form>
      ) : (
        <div className="flex flex-col gap-3 text-sm">
          <p className="m-0">Valid until {new Date(issued.valid_before).toLocaleString()} · serial {issued.serial} · CA <span className="font-mono text-xs">{issued.ca_fingerprint}</span></p>
          <div className="flex flex-col gap-1.5">
            <div className="flex items-center justify-between gap-2"><span className="font-semibold">Save as <span className="font-mono">~/.ssh/{issued.file_name}</span></span><CopyButton value={issued.certificate} label="Copy certificate" /></div>
            <pre className="m-0 p-3 rounded-lg bg-sel text-xs font-mono whitespace-pre-wrap break-all max-h-40 overflow-auto">{issued.certificate}</pre>
          </div>
          <div className="flex flex-col gap-1.5">
            <div className="flex items-center justify-between gap-2"><span className="font-semibold">Add to ~/.ssh/config</span><CopyButton value={issued.ssh_config} label="Copy SSH config" /></div>
            <pre className="m-0 p-3 rounded-lg bg-sel text-xs font-mono overflow-auto">{issued.ssh_config}</pre>
          </div>
        </div>
      )}
    </Modal>
  )
}

/** The text "Copy access configuration" puts on the clipboard: what was granted, never a secret. */
export function accessConfig(g: SshGrant): string {
  return [
    `# WorkSuite SSH access ${g.id}`,
    `# Server:   ${g.server?.name ?? g.server?.id} (${g.server?.environment ?? ''})`,
    `# User:     ${g.user?.email ?? ''}`,
    `# Level:    ${g.access_level_label}`,
    `# Methods:  ${g.connection_methods.map((m) => METHOD_LABEL[m]).join(', ')}`,
    `# Window:   ${g.activated_at ?? g.starts_at ?? 'on approval'} -> ${g.expires_at ?? `${durationLabel(g.duration_minutes)} after approval`}`,
    `# Purpose:  ${g.purpose.replace(/\s+/g, ' ')}`,
    ...(g.ticket_ref ? [`# Ticket:   ${g.ticket_ref}`] : []),
    `# Status:   ${g.status}`,
    ...(g.enforcement && g.enforcement !== 'not_enforced'
      ? [`# Account:  ${g.unix_account ?? 'not created yet'} (${ENFORCEMENT[g.enforcement]?.[0] ?? g.enforcement})`, '# Get the certificate from this access (Get certificate); it ends with the access.']
      : ['# Not yet enforced: no certificate or login is issued for this access.']),
  ].join('\n')
}

const STEPS: readonly ShellStep[] = [
  { id: 'who', label: 'Server and person', hint: 'Where, and for whom' },
  { id: 'access', label: 'Access', hint: 'Level and connection method' },
  { id: 'time', label: 'Time', hint: 'Duration and start' },
  { id: 'purpose', label: 'Purpose', hint: 'Task, ticket and review' },
]

/** "Create temporary SSH access": one wizard for the server tab (server fixed) and the central page. */
export function CreateSshAccessWizard({ open, onClose, serverId }: { open: boolean; onClose: () => void; serverId?: string }) {
  const [step, setStep] = useState(0)
  const [reach, setReach] = useState(0)
  const [err, setErr] = useState<string | null>(null)
  const [f, setF] = useState({ server_id: serverId ?? '', user_id: '', access_level: 'monitoring', methods: ['web'] as string[], duration: 60, start: '', purpose: '', ticket: '', key: '' })
  const set = (p: Partial<typeof f>) => setF((x) => ({ ...x, ...p }))
  const forOther = !!f.user_id
  const opts = useOne<SshOptions>(open ? '/ssh/options' : null, forOther ? { user_id: f.user_id } : undefined)
  const o = opts.item
  const servers = useList<R>(open && !serverId ? '/ssh/servers' : null)
  const access = useList<SshGrant>(open && f.server_id ? `/servers/${f.server_id}/ssh/access` : null, { per_page: 1 })
  const policy = (access.data as unknown as { policy?: R | null; policy_error?: string; server?: R } | undefined)
  const server = { item: policy?.server }
  const { run, busy } = useAction()
  useEffect(() => { if (open) { setStep(0); setReach(0); setErr(null) } }, [open])
  useEffect(() => { if (serverId) set({ server_id: serverId }) }, [serverId])

  const person = forOther ? o?.people.find((p) => p.id === f.user_id) : o?.me
  const allowedMethods = forOther ? (person as { methods?: string[] } | undefined)?.methods ?? [] : (o?.methods ?? []).filter((m) => m.allowed).map((m) => m.id)
  const policyLevels: string[] = policy?.policy?.access_levels ?? []
  const policyMethods: string[] = policy?.policy?.connection_methods ?? []
  const maxMin: number = policy?.policy?.max_duration_minutes ?? 1440
  const needsKey = f.methods.some((m) => m !== 'web')
  const level = o?.levels.find((l) => l.id === f.access_level)
  const env = String(server.item?.environment ?? '')
  const needsApproval = !o?.can.approve || policy?.policy?.approval === 'always'
    || (policy?.policy?.approval === 'production_or_privileged' && (env === 'production' || !!level?.privileged))

  const check = (i: number): string | null => {
    if (i === 0 && !f.server_id) return 'Choose a server.'
    if (i === 0 && policy?.policy_error) return policy.policy_error
    if (i === 1 && !policyLevels.includes(f.access_level)) return 'The server’s policy does not allow this access level.'
    if (i === 1 && !f.methods.length) return 'Choose at least one connection method.'
    if (i === 1 && f.methods.some((m) => !allowedMethods.includes(m) || !policyMethods.includes(m))) return 'A chosen method is not allowed for this person or on this server.'
    if (i === 1 && needsKey && !f.key) return 'External SSH and SFTP need a registered public key.'
    if (i === 2 && f.duration > maxMin) return `The server’s policy allows at most ${durationLabel(maxMin)}.`
    if (i === 3 && f.purpose.trim().length < 10) return 'Describe the task (at least 10 characters). Every access is tied to a purpose.'
    return null
  }
  const go = (i: number) => {
    if (i > step) { const e = check(step); setErr(e); if (e) return }
    setErr(null); setStep(i); setReach((r) => Math.max(r, i))
  }
  const finish = () => {
    for (let i = 0; i < STEPS.length; i++) { const e = check(i); if (e) { setErr(e); setStep(i); return } }
    run({
      path: `/servers/${f.server_id}/ssh/access`, label: 'Create SSH access',
      success: needsApproval ? 'Request sent for approval' : 'SSH access created',
      body: {
        user_id: f.user_id || undefined, access_level: f.access_level, connection_methods: f.methods, duration_minutes: f.duration,
        purpose: f.purpose.trim(), ticket_ref: f.ticket.trim() || undefined, user_ssh_key_id: f.key || undefined,
        starts_at: f.start ? new Date(f.start).toISOString() : undefined,
      },
    }).then(onClose).catch((e) => setErr(e instanceof Error ? e.message : 'Could not create the access.'))
  }

  const summary: [string, string][] = useMemo(() => [
    ['Server', String(server.item?.name ?? '—')],
    ['User', person?.email ?? '—'],
    ['Level', level?.label ?? '—'],
    ['Methods', f.methods.map((m) => METHOD_LABEL[m]).join(', ') || '—'],
    ['Duration', durationLabel(f.duration)],
    ['Start', f.start ? new Date(f.start).toLocaleString() : 'On approval'],
    ['Approval', needsApproval ? 'Second person' : 'Not required'],
  ], [server.item, person, level, f.methods, f.duration, f.start, needsApproval])

  return (
    <WizardShell open={open} onClose={onClose} title="Create temporary SSH access" subtitle="Access expires by itself. Every step is logged."
      steps={STEPS} step={step} reach={reach} onStep={go} summary={summary} error={err} busy={busy}
      next={step < STEPS.length - 1 ? { label: 'Continue', onClick: () => go(step + 1) } : { label: needsApproval ? 'Send for approval' : 'Create access', onClick: finish }}>
      {step === 0 && <>
        <WizardSection title="Server" hint="Access is per server; its policy decides what may be granted.">
          {serverId ? <p className="m-0 text-sm"><span className="font-semibold">{String(server.item?.name ?? '…')}</span> <span className="text-muted">{env} · {String(server.item?.status ?? '')}</span></p> : (
            <Select className="input" value={f.server_id} onChange={(e) => set({ server_id: e.target.value })} aria-label="Server">
              <option value="">Choose a server…</option>
              {servers.rows.map((s) => <option key={String(s.id)} value={String(s.id)}>{String(s.name)} · {String(s.environment)}</option>)}
            </Select>
          )}
          {policy?.policy && <p className="m-0 text-xs text-muted">Policy: {String(policy.policy.name)} · up to {durationLabel(maxMin)}</p>}
          {policy?.policy_error && <p role="alert" className="m-0 text-sm text-danger">{policy.policy_error}</p>}
        </WizardSection>
        <WizardSection title="Person" hint={o?.can.assign ? 'Give access to yourself or to a member of the team.' : 'You can request access for yourself.'}>
          {o?.can.assign ? (
            <Select className="input" value={f.user_id} onChange={(e) => set({ user_id: e.target.value, key: '' })} aria-label="Person">
              <option value="">Myself ({o.me.email})</option>
              {o.people.filter((p) => p.id !== o.me.id).map((p) => <option key={p.id} value={p.id}>{p.name} · {p.email}</option>)}
            </Select>
          ) : <p className="m-0 text-sm">{o?.me.name} <span className="text-muted">{o?.me.email}</span></p>}
        </WizardSection>
      </>}
      {step === 1 && <>
        <WizardSection title="Access level">
          <div className="grid gap-3 sm:grid-cols-2">
            {(o?.levels ?? []).map((l) => <WizardChoice key={l.id} on={f.access_level === l.id} onClick={() => set({ access_level: l.id })} title={l.label} text={l.description}
              icon={l.privileged ? 'shield' : 'user'} disabled={!policyLevels.includes(l.id)} />)}
          </div>
        </WizardSection>
        <WizardSection title="Connection method" hint="The web terminal needs no key; external SSH and SFTP use one of the person’s registered public keys.">
          <div className="flex flex-wrap gap-4">
            {(o?.methods ?? []).map((m) => {
              const ok = allowedMethods.includes(m.id) && policyMethods.includes(m.id)
              return <label key={m.id} className={`flex items-center gap-2 text-sm ${ok ? '' : 'opacity-50'}`}>
                <input type="checkbox" disabled={!ok} checked={f.methods.includes(m.id)} onChange={(e) => set({ methods: e.target.checked ? [...f.methods, m.id] : f.methods.filter((x) => x !== m.id) })} />{m.label}
              </label>
            })}
          </div>
          {needsKey && (o?.keys.length ? (
            <Select className="input" value={f.key} onChange={(e) => set({ key: e.target.value })} aria-label="Public key">
              <option value="">Choose a public key…</option>
              {o.keys.map((k) => <option key={k.id} value={k.id}>{k.name} · {k.fingerprint}</option>)}
            </Select>
          ) : <p className="m-0 text-sm text-danger">{forOther ? 'This person has no registered SSH key.' : 'You have no registered SSH key. Add one under Account › SSH keys.'}</p>)}
        </WizardSection>
      </>}
      {step === 2 && <>
        <WizardSection title="Duration" hint="Access ends by itself at the end of the window.">
          <div className="flex flex-wrap gap-2" role="radiogroup" aria-label="Duration">
            {(o?.durations ?? [15, 30, 60, 120, 240, 480, 1440]).map((m) => (
              <button key={m} type="button" role="radio" aria-checked={f.duration === m} disabled={m > maxMin} onClick={() => set({ duration: m })}
                className={`btn btn-sm ${f.duration === m ? 'btn-primary' : ''}`}>{durationLabel(m)}</button>
            ))}
          </div>
        </WizardSection>
        <WizardSection title="Start" hint="Leave empty to start as soon as it is approved. Up to 7 days ahead.">
          <input type="datetime-local" className="input max-w-xs" value={f.start} onChange={(e) => set({ start: e.target.value })} aria-label="Scheduled start" />
        </WizardSection>
      </>}
      {step === 3 && <>
        <WizardSection title="Task description / access purpose" hint="Required. It is shown to the approver and kept with every log entry.">
          <textarea className="input min-h-[96px]" value={f.purpose} onChange={(e) => set({ purpose: e.target.value })} aria-label="Purpose" placeholder="What needs doing on the server, and why" />
          <Field label="Ticket reference (optional)"><input className="input max-w-xs" value={f.ticket} onChange={(e) => set({ ticket: e.target.value })} aria-label="Ticket reference" placeholder="TCK-1234" /></Field>
        </WizardSection>
        <p className="m-0 text-sm">{needsApproval ? 'A second person with approval rights must approve this before it starts.' : 'This access starts without a second approval (policy allows it).'}</p>
        <EnforcementNotice />
      </>}
    </WizardShell>
  )
}

/** The event log, used by the server tab and the central page. */
export function ActivityLog({ path, label = 'SSH activity log', server = false }: { path: string; label?: string; server?: boolean }) {
  const [event, setEvent] = useState('')
  const [source, setSource] = useState('')
  const q = useList<SshEvent>(path, { per_page: 200, event: event || undefined, source: source || undefined })
  const cols: Column<SshEvent>[] = [
    { key: 'created_at', header: 'Time', kind: 'date', value: (e) => e.created_at, render: (e) => <span title={e.created_at}>{new Date(e.created_at).toLocaleString()}</span> },
    { key: 'event', header: 'Event', value: (e) => eventLabel(e.event) },
    { key: 'actor', header: 'By', value: (e) => e.actor },
    { key: 'source', header: 'Source', value: (e) => (e.source === 'agent' ? 'Server (agent)' : 'Panel') },
    { key: 'purpose', header: 'Purpose', value: (e) => e.purpose ?? '' },
    { key: 'notes', header: 'Notes', value: (e) => e.notes ?? '' },
    { key: 'ip', header: 'IP', value: (e) => e.ip ?? '', hidden: true },
    ...(server ? [] : [{ key: 'server_id', header: 'Server', value: (e: SshEvent) => e.server_id, hidden: true }]),
  ]
  return <DataTable label={label} rows={q.rows} columns={cols} rowKey={(e) => String(e.id)} loading={q.isLoading} exportable
    searchKeys={(e) => `${e.actor} ${eventLabel(e.event)} ${e.purpose ?? ''} ${e.notes ?? ''} ${e.ip ?? ''}`}
    toolbar={<span className="flex flex-wrap gap-2">
      <Select className="input !w-auto" value={event} onChange={(e) => setEvent(e.target.value)} aria-label="Event">
        <option value="">All events</option>{Object.keys(EVENT_LABEL).map((k) => <option key={k} value={k}>{EVENT_LABEL[k]}</option>)}
      </Select>
      <Select className="input !w-auto" value={source} onChange={(e) => setSource(e.target.value)} aria-label="Source">
        <option value="">Panel and server</option><option value="panel">Panel</option><option value="agent">Server (agent)</option>
      </Select>
    </span>} />
}

/**
 * Spec v2 "Connect": shown only for an access the server confirmed. The in-app host terminal is not built yet and says
 * so. External SSH uses the person's own key (which never leaves their device) plus a short-lived certificate fetched
 * from the panel: nothing here is a password, a shared credential or a placeholder private key.
 */
export function ConnectDialog({ grant, onClose }: { grant: SshGrant; onClose: () => void }) {
  const [cert, setCert] = useState(false)
  const ext = grant.connect?.external
  const term = grant.connect?.terminal
  const host = ext?.host ?? ''
  const acct = ext?.account ?? ''
  const keyFile = ext?.key_file ?? 'id_ed25519'
  const certFile = ext?.certificate_file ?? `${acct}-cert.pub`
  const unix = `ssh -i ~/.ssh/${keyFile} -o CertificateFile=~/.ssh/${certFile} -o IdentitiesOnly=yes ${acct}@${host}`
  const win = `ssh -i $env:USERPROFILE\\.ssh\\${keyFile} -o CertificateFile=$env:USERPROFILE\\.ssh\\${certFile} -o IdentitiesOnly=yes ${acct}@${host}`
  const sftp = `sftp -i ~/.ssh/${keyFile} -o CertificateFile=~/.ssh/${certFile} ${acct}@${host}`
  const cmds: [string, string][] = [['macOS / Linux', unix], ['Windows (PowerShell, OpenSSH)', win], ...(ext?.methods?.includes('sftp') ? [['SFTP', sftp] as [string, string]] : [])]
  return <>
    <Modal open onClose={onClose} title="Connect" subtitle={`${acct || grant.user?.email || ''} on ${grant.server?.name ?? 'the server'}`} footer={<button type="button" className="btn" onClick={onClose}>Close</button>}>
      <div className="flex flex-col gap-4 text-sm">
        <section className="flex flex-col gap-1.5">
          <div className="font-semibold">In-app terminal</div>
          <button type="button" className="btn self-start" disabled aria-describedby="ssh-terminal-note"><Icon name="play" size={16} /> Open terminal</button>
          <p id="ssh-terminal-note" className="m-0 text-xs text-muted">{term?.reason ?? 'Not available.'}</p>
        </section>
        <section className="flex flex-col gap-2">
          <div className="font-semibold">External terminal</div>
          {!ext?.available ? <p className="m-0 text-muted">{ext?.reason ?? 'External SSH is not ready for this access.'}</p> : <>
            <ol className="m-0 flex flex-col gap-2 pl-5">
              <li>Get the certificate for your key <span className="font-mono text-xs break-all">{ext.key_fingerprint}</span> and save it as <span className="font-mono">~/.ssh/{certFile}</span>.
                <div className="mt-1"><button type="button" className="btn btn-sm btn-primary" onClick={() => setCert(true)}>Get certificate</button></div></li>
              <li>Connect with the private key you already have on this device. <span className="font-mono">~/.ssh/{keyFile}</span> is named after the key you registered; use the path where you keep that key. Your private key never leaves your device and the panel never sees it.</li>
            </ol>
            {cmds.map(([label, c]) => (
              <div key={label} className="rounded-lg border border-line p-2">
                <div className="flex items-center justify-between gap-2"><span className="text-xs text-muted">{label}</span><CopyButton value={c} label="Copy" /></div>
                <code className="mt-1 block overflow-x-auto whitespace-pre text-xs">{c}</code>
              </div>
            ))}
            <p className="m-0 text-xs text-muted">The certificate and the account end at {ext.expires_at ? new Date(ext.expires_at).toLocaleString() : 'the end of the access'}. Revoking the access puts the certificate on the server’s revocation list, locks the account and ends its open sessions; the server also locks it by itself at expiry. Your home directory and the activity history are kept.</p>
          </>}
        </section>
      </div>
    </Modal>
    {cert && <CertificateDialog grant={grant} onClose={() => setCert(false)} />}
  </>
}
