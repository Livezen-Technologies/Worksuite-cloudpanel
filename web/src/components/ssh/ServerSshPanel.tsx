import { useState } from 'react'
import { useList, useOne } from '../../api/hooks'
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
  const extra = list.data as unknown as { stats?: SshStats; policy?: R | null; policy_error?: string } | undefined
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
    ['MFA for production / privileged', policy.require_mfa ? 'Required (enforced from the next phase)' : 'Not required'],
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
