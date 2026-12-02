import { useState, type ReactNode } from 'react'
import { Link, useNavigate, useParams } from 'react-router'
import { useAction, useList, useOne } from '../../../api/hooks'
import { Card, Empty, Loading, PageHeader } from '../../../components/Card'
import { Badge, StatusBadge } from '../../../components/Badge'
import { ConfirmDialog } from '../../../components/Overlay'
import Select from '../../../components/Select'
import { Tabs } from '../../../components/Tabs'
import { ago } from '../../../lib/format'
import type { R } from '../../../lib/util'
import { ManageMember } from './UsersTeams'
import { Avatar, KindBadge, REACH, memberStatus, signIn, toRole, type RoleKind } from './shared'

type Tab = 'overview' | 'roles' | 'permissions' | 'apps' | 'security' | 'activity'
const when = (v: unknown) => (v ? ago(String(v)) : 'never')

function Facts({ rows }: { rows: [string, ReactNode][] }) {
  return (
    <dl className="m-0 grid grid-cols-1 sm:grid-cols-[minmax(140px,max-content)_1fr] gap-x-6 gap-y-2 text-sm">
      {rows.map(([k, v]) => <div key={k} className="contents"><dt className="text-muted">{k}</dt><dd className="m-0 min-w-0 break-words">{v}</dd></div>)}
    </dl>
  )
}

/** Settings › Users & Teams › a member (docs/iam/PLAN.md §9), from what the panel already records. */
export function UserDetails() {
  const { id = '' } = useParams()
  const nav = useNavigate()
  const u = useOne<R>(`/users/${encodeURIComponent(id)}`)
  const roles = useList<R>('/roles')
  const { run, busy } = useAction()
  const [tab, setTab] = useState<Tab>('overview')
  const [manage, setManage] = useState(false)
  const [remove, setRemove] = useState(false)
  if (u.isLoading) return <Loading label="Loading member…" />
  const d = u.item
  if (!d) return <Empty action={<Link className="btn" to="/admin/users">Back to Users & Teams</Link>}>Member not found in this organisation.</Empty>
  const all = roles.rows.map(toRole)
  const roleLabel = (n: string) => all.find((x) => x.name === n)?.label ?? n
  const perms = (d.permissions ?? []) as R[]
  const modules = perms.reduce<Record<string, R[]>>((a, p) => ((a[String(p.module_label)] ??= []).push(p), a), {})
  const sec = (d.security ?? {}) as R
  const sessions = (sec.sessions ?? []) as R[]
  const ssh = (sec.ssh_access ?? {}) as Record<string, number>
  const projects = (d.projects ?? []) as R[]
  const apps = (d.applications ?? []) as R[]
  const activity = (d.activity ?? []) as R[]
  const provider = d.wsc_linked || d.managed_by_wsc ? 'WorkSuite OneAuth (auth.worksuitecloud.com)' : d.service_account ? 'Service account (API token)' : 'Local CloudPanel account'
  const act = (r: R, path: string, label: string, success: string, body?: R) => run({ path: `/users/${r.id}/${path}`, body: body ?? {}, label, success }).then(() => setManage(false)).catch(() => {})
  return (
    <>
      <PageHeader title={String(d.name)} icon={<Avatar name={d.name} size={44} />}
        badge={<span className="flex gap-1"><StatusBadge status={memberStatus(d)} />{d.service_account && <Badge tone="n">Service account</Badge>}</span>}
        subtitle={<span className="inline-flex flex-wrap gap-x-2">{d.email}<span aria-hidden="true">·</span>{String(d.role_label)}<span aria-hidden="true">·</span>{signIn(d)}</span>}
        back={<Link to="/admin/users" className="text-muted">← Users & Teams</Link>}
        actions={d.can_manage ? <button type="button" className="btn" onClick={() => setManage(true)}>Manage…</button> : undefined} />
      <Tabs label="Member sections" value={tab} onChange={setTab} tabs={[
        { id: 'overview', label: 'Overview' }, { id: 'roles', label: 'Roles' }, { id: 'permissions', label: `Permissions (${perms.length})` },
        { id: 'apps', label: 'Apps' }, { id: 'security', label: 'Security' }, { id: 'activity', label: 'Activity' },
      ]} />
      {tab === 'overview' && (
        <div className="grid gap-4 lg:grid-cols-2">
          <Card title="Account">
            <Facts rows={[
              ['Account provider', provider], ['E-mail', <span key="e">{String(d.email)} {sec.email_verified ? <Badge tone="g">verified</Badge> : <Badge tone="n">not verified</Badge>}</span>],
              ['Organisation', String((d.organization as R | null)?.name ?? '—')], ['Status', <StatusBadge key="s" status={memberStatus(d)} />],
              ['Member since', when(d.created_at)], ['Last sign-in', when(d.last_login_at)], ['Last active', when(d.last_activity_at)],
            ]} />
          </Card>
          <Card title="Access">
            <Facts rows={[
              ['Role', <span key="r" className="inline-flex flex-wrap items-center gap-1.5"><Link to={`/admin/roles/${d.role}`}>{String(d.role_label)}</Link><KindBadge kind={d.role_kind as RoleKind} /></span>],
              ['Authentication', `${signIn(d)}${Number(sec.passkeys) ? ` · ${sec.passkeys} passkey${Number(sec.passkeys) === 1 ? '' : 's'}` : ''}`],
              ['Permissions', `${perms.length} from the role`], ['Projects', projects.length ? `${projects.length} project${projects.length === 1 ? '' : 's'}` : 'none assigned'],
              ['Managed in', d.managed_by_wsc ? 'WorkSuite Cloud (role and status are set there)' : 'This panel'],
            ]} />
          </Card>
        </div>
      )}
      {tab === 'roles' && (
        <Card title="Roles" subtitle="Each member has one role per organisation today. Several roles per person come with the central registry (docs/iam/PLAN.md, phase 3).">
          <div className="flex flex-wrap items-center gap-3 rounded-xl border border-line px-4 py-3">
            <div className="flex-1 min-w-[200px]"><div className="font-semibold flex items-center gap-2"><Link to={`/admin/roles/${d.role}`}>{String(d.role_label)}</Link><KindBadge kind={d.role_kind as RoleKind} />{d.role_archived && <Badge tone="n">Archived</Badge>}</div>
              <div className="text-xs text-muted">{d.role_scope === 'platform' ? 'Staff role' : d.role_scope === 'customer' ? 'Customer role' : 'Staff and customer role'} · {perms.length} permissions</div></div>
            {d.can_manage && !d.service_account
              ? <Select className="input !w-auto" aria-label={`Role for ${d.name}`} value={String(d.role)}
                onChange={(e) => run({ method: 'PATCH', path: `/users/${d.id}`, body: { role: e.target.value }, label: 'Change role', success: `${d.name} is now ${roleLabel(e.target.value)}` }).catch(() => {})}>
                {[...new Set([String(d.role), ...all.filter((r) => !r.archived).map((r) => r.name)])].map((x) => <option key={x} value={x}>{roleLabel(x)}</option>)}
              </Select>
              : <span className="text-xs text-muted">{d.managed_by_wsc ? 'Change it in WorkSuite Cloud under the admin’s App access.' : 'You can’t change this member’s role.'}</span>}
          </div>
        </Card>
      )}
      {tab === 'permissions' && (
        <Card title="Effective permissions" subtitle={`Everything ${d.name} can do here comes from the ${d.role_label} role. Per-person Allow / Deny overrides are a later phase.`}>
          {perms.length === 0 ? <Empty compact>This role has no permissions.</Empty> : (
            <div className="flex flex-col gap-3">
              {Object.entries(modules).map(([m, list]) => (
                <section key={m} className="rounded-xl border border-line">
                  <header className="px-4 py-2 bg-head rounded-t-xl text-sm font-semibold">{m} <span className="text-muted font-normal">· {list.length}</span></header>
                  <ul className="m-0 p-0 list-none">
                    {list.map((p) => (
                      <li key={String(p.name)} className="flex flex-wrap items-center gap-2 px-4 py-2 border-t border-line text-sm">
                        <span className="flex-1 min-w-[200px]">{String(p.label)} <span className="font-mono text-[11px] text-muted">{String(p.name)}</span></span>
                        <Badge tone={p.constraint === 'read' ? 'n' : 'g'}>{REACH[String(p.constraint)] ?? String(p.constraint)}</Badge>
                        {p.requires_approval && <Badge tone="y">needs approval</Badge>}
                        <span className="text-xs text-muted">via role</span>
                      </li>
                    ))}
                  </ul>
                </section>
              ))}
            </div>
          )}
        </Card>
      )}
      {tab === 'apps' && (
        <div className="grid gap-4 lg:grid-cols-2">
          <Card title="WorkSuite applications" subtitle="Access to other WorkSuite apps is granted in WorkSuite Cloud.">
            {d.wsc_linked || d.managed_by_wsc
              ? <Facts rows={[['CloudPanel', <span key="c">{String(d.role_label)} <Badge tone="g">Granted</Badge></span>], ['Other apps', 'Listed in WorkSuite Cloud › Admins › App access']]} />
              : <Empty compact>This account isn’t linked to WorkSuite OneAuth, so the panel has no app list for it.</Empty>}
          </Card>
          <Card title="Projects and apps here" subtitle="Where this member is assigned in the panel">
            {projects.length === 0 && apps.length === 0 ? <Empty compact>Not assigned to any project or app.</Empty> : (
              <ul className="m-0 p-0 list-none text-sm">
                {projects.map((p) => <li key={String(p.id)} className="flex justify-between gap-2 py-2 border-t border-line first:border-t-0"><span>{String(p.name)}</span><Badge tone="n">{String(p.role)}</Badge></li>)}
                {apps.map((a) => <li key={String(a.id)} className="flex justify-between gap-2 py-2 border-t border-line first:border-t-0"><span>{String(a.name)}</span><Badge tone="n">assigned app</Badge></li>)}
              </ul>
            )}
          </Card>
        </div>
      )}
      {tab === 'security' && (
        <div className="grid gap-4 lg:grid-cols-2">
          <Card title="Sign-in">
            <Facts rows={[
              ['Method', signIn(d)], ['Two-factor', sec.mfa_enabled ? <Badge key="m" tone="g">On</Badge> : <Badge key="m" tone="y">Off</Badge>],
              ['Passkeys', String(sec.passkeys ?? 0)], ['E-mail verified', sec.email_verified ? 'Yes' : 'No'],
              ['SSH access', Object.keys(ssh).length ? Object.entries(ssh).map(([k, v]) => `${v} ${k}`).join(' · ') : 'none'],
            ]} />
          </Card>
          <Card title="Sessions and API tokens" subtitle="In this organisation" pad={sessions.length === 0}>
            {sessions.length === 0 ? <Empty compact>No open sessions or tokens.</Empty> : (
              <ul className="m-0 p-0 list-none text-sm">
                {sessions.map((t) => (
                  <li key={String(t.id)} className="flex flex-wrap justify-between gap-2 px-4 py-2.5 border-t border-line first:border-t-0">
                    <span className="flex items-center gap-2">{String(t.name)}{t.kind === 'api_token' && <Badge tone="n">API token</Badge>}</span>
                    <span className="text-xs text-muted">used {when(t.last_used_at)}{t.expires_at ? ` · expires ${ago(String(t.expires_at))}` : ''}</span>
                  </li>
                ))}
              </ul>
            )}
          </Card>
        </div>
      )}
      {tab === 'activity' && (
        <Card title="Activity" subtitle="The latest 50 audit entries by or about this member" pad={activity.length === 0}>
          {activity.length === 0 ? <Empty compact>No recorded activity yet.</Empty> : (
            <ul className="m-0 p-0 list-none text-sm">
              {activity.map((a) => (
                <li key={String(a.id)} className="flex flex-wrap items-center gap-2 px-4 py-2.5 border-t border-line first:border-t-0">
                  <span className="font-mono text-xs flex-1 min-w-[180px]">{String(a.action)}</span>
                  <Badge tone={a.by_them ? 'b' : 'n'}>{a.by_them ? 'by them' : 'about them'}</Badge>
                  <span className="text-xs text-muted">{a.ip ? `${a.ip} · ` : ''}{when(a.created_at)}</span>
                </li>
              ))}
            </ul>
          )}
        </Card>
      )}
      <ManageMember member={manage ? d : null} busy={busy} roleLabel={roleLabel} onClose={() => setManage(false)} act={act} onRemove={() => { setManage(false); setRemove(true) }} />
      <ConfirmDialog open={remove} onClose={() => setRemove(false)} danger confirmText={String(d.email)} title={`Remove ${d.name}?`} confirmLabel="Remove member" busy={busy}
        onConfirm={() => run({ method: 'DELETE', path: `/users/${d.id}`, label: 'Remove member', success: 'Member removed' }).then(() => nav('/admin/users')).catch(() => {})}>
        <p className="m-0">They lose access to this organisation immediately. Their audit history is kept.</p>
      </ConfirmDialog>
    </>
  )
}
