import { useState } from 'react'
import { useAction, useList, useOne } from '../../api/hooks'
import { Card, Empty, StatTile } from '../Card'
import { Badge } from '../Badge'
import { DataTable } from '../DataTable'
import { Tabs } from '../Tabs'
import { Icon } from '../Icon'
import type { R } from '../../lib/util'
import { SuperAdminAccess } from './SuperAdminAccess'
import { ActivityLog, CreateSshAccessWizard, EnforcementNotice, durationLabel, grantColumns, METHOD_LABEL, useGrantActions, type SshGrant, type SshOptions, type SshStats } from './sshShared'

const SUB = ['Access keys', 'Live sessions', 'Requests', 'Activity logs', 'Settings'] as const
type Sub = (typeof SUB)[number]

/** Servers › <server> › SSH: temporary access to this server (docs/ssh-access/PLAN.md). */
export function ServerSshPanel({ serverId }: { serverId: string }) {
  const [sub, setSub] = useState<Sub>('Access keys')
  const [wizard, setWizard] = useState(false)
  const list = useList<SshGrant>(`/servers/${serverId}/ssh/access`, { per_page: 200 }, { refetchInterval: 30000 })
  const extra = list.data as unknown as { stats?: SshStats; policy?: R | null; policy_error?: string; enforcement?: NodeEnforcement } | undefined
  const stats = extra?.stats
  const opts = useOne<SshOptions>('/ssh/options')
  const { actions, dialogs } = useGrantActions()
  const can = opts.item?.can
  const open = list.rows.filter((g) => g.status !== 'pending')
  const requests = list.rows.filter((g) => g.status === 'pending')

  return (
    <div className="flex flex-col gap-4">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="min-w-0">
          <h2 className="m-0 text-lg font-semibold">SSH Access Management</h2>
          <p className="m-0 text-sm text-muted">Manage temporary server access and sessions</p>
        </div>
        {(can?.request || can?.assign) && <button type="button" className="btn btn-primary" onClick={() => setWizard(true)}><Icon name="plus" size={16} /> Create SSH access</button>}
      </div>
      <EnforcementNotice />
      {extra?.enforcement?.enabled && <NodeEnforcementCard serverId={serverId} e={extra.enforcement} canConfigure={!!can?.policies} />}
      <SuperAdminAccess serverId={serverId} />
      <div className="grid gap-3" style={{ gridTemplateColumns: 'repeat(auto-fit, minmax(170px, 1fr))' }}>
        <StatTile label="Active access" value={stats?.active ?? '—'} delta={stats?.scheduled ? `${stats.scheduled} scheduled` : 'Open right now'} icon={<Icon name="users" size={16} />} iconTone="g" />
        <StatTile label="Live sessions" value={stats ? stats.live_sessions : '—'} delta="With the gateway, next phase" icon={<Icon name="pulse" size={16} />} iconTone="b" />
        <StatTile label="Pending approval" value={stats?.pending ?? '—'} delta="Waiting for a second person" icon={<Icon name="clock" size={16} />} iconTone="y" />
        <StatTile label="Expired access" value={stats?.expired ?? '—'} delta="Ended by time" icon={<Icon name="archive" size={16} />} iconTone="n" />
      </div>
      <Tabs tabs={SUB.map((s) => ({ id: s, label: s === 'Requests' && requests.length ? <>Requests <Badge tone="y">{requests.length}</Badge></> : s }))} value={sub} onChange={setSub} label="SSH sections" />

      {sub === 'Access keys' && <DataTable label="SSH access on this server" tableId="server-ssh-access" rows={open} columns={grantColumns()} rowKey={(g) => g.id}
        loading={list.isLoading} actions={actions} searchKeys={(g) => `${g.user?.email} ${g.purpose} ${g.ticket_ref ?? ''}`}
        empty={<Empty icon="shield">No SSH access on this server yet.</Empty>} />}
      {sub === 'Requests' && <DataTable label="SSH access requests" tableId="server-ssh-requests" rows={requests} columns={grantColumns()} rowKey={(g) => g.id}
        loading={list.isLoading} actions={actions} empty={<Empty icon="inbox">No request is waiting.</Empty>} />}
      {sub === 'Live sessions' && <Card><Empty icon="pulse">No live sessions. Sessions appear here once the SSH gateway and the web terminal are enabled (next phase); today no access opens a shell.</Empty></Card>}
      {sub === 'Activity logs' && <ActivityLog path={`/servers/${serverId}/ssh/activity`} label="SSH activity on this server" server />}
      {sub === 'Settings' && <PolicyCard policy={extra?.policy ?? null} error={extra?.policy_error} />}
      <CreateSshAccessWizard open={wizard} onClose={() => setWizard(false)} serverId={serverId} />
      {dialogs}
    </div>
  )
}

const APPROVAL: Record<string, string> = { always: 'Always', production_or_privileged: 'Production servers and sudo access', never: 'Never (approvers only)' }

export function PolicyCard({ policy, error }: { policy: R | null; error?: string }) {
  if (!policy) return <Card title="SSH policy"><p role="alert" className="m-0 text-sm text-danger">{error ?? 'No policy applies, so SSH access to this server is refused.'}</p></Card>
  const rows: [string, string][] = [
    ['Policy', String(policy.name)],
    ['Access levels', (policy.access_levels as string[]).join(', ')],
    ['Connection methods', (policy.connection_methods as string[]).map((m) => METHOD_LABEL[m] ?? m).join(', ')],
    ['Longest access', durationLabel(Number(policy.max_duration_minutes))],
    ['Extensions', String(policy.max_extensions)],
    ['Second-person approval', APPROVAL[String(policy.approval)] ?? String(policy.approval)],
    ['MFA for certificates', policy.require_mfa ? 'Required (a current code when the certificate is downloaded)' : 'Production and sudo access only'],
    ['Sudo', policy.allow_sudo ? 'Allowed' : 'Not allowed'],
    ['Source addresses', (policy.allowed_cidrs as string[] | undefined)?.length ? (policy.allowed_cidrs as string[]).join(', ') : 'Any'],
    ['Concurrent sessions', String(policy.max_concurrent_sessions)],
  ]
  return (
    <Card title="SSH policy for this server" subtitle="Edit policies under Security › SSH Access Management › Access policies.">
      <dl className="m-0 grid gap-x-4 gap-y-2 text-sm sm:grid-cols-[220px_1fr]">
        {rows.map(([k, v]) => <div key={k} className="contents"><dt className="text-muted">{k}</dt><dd className="m-0">{v}</dd></div>)}
      </dl>
    </Card>
  )
}

export interface NodeEnforcement { enabled: boolean; ca_configured: boolean; ca_fingerprint: string | null; state: 'pending' | 'ready' | 'failed' | null; at: string | null; message: string | null }
const NODE_STATE: Record<string, [string, 'g' | 'y' | 'r' | 'n']> = { ready: ['Enforceable', 'g'], pending: ['Waiting for the agent', 'y'], failed: ['Not enforceable', 'r'] }

/**
 * Phase 2 (docs/ssh-access/PLAN.md §10): whether this server enforces SSH access. Until the agent confirms
 * ssh.configure (CA trust, revocation list, the ws-access sshd drop-in), external SSH and SFTP accesses are refused here.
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
          ? 'External SSH and SFTP accesses get their own account here, removed with its sessions when the access ends.'
          : 'External SSH and SFTP accesses are refused on this server until its agent confirms the SSH configuration. Root and existing keys are not touched.'}</p>
        {e.ca_fingerprint && <p className="m-0 text-xs text-muted">User CA <span className="font-mono">{e.ca_fingerprint}</span></p>}
      </div>
    </Card>
  )
}
