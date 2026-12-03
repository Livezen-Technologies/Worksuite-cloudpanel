import { useEffect, useMemo, useState, type FormEvent } from 'react'
import { Link, useNavigate, useParams } from 'react-router'
import { useAction, useList, useOne } from '../../../api/hooks'
import { Card, Empty, Field, Loading, PageHeader, StatTile } from '../../../components/Card'
import { Badge } from '../../../components/Badge'
import { DataTable } from '../../../components/DataTable'
import { ConfirmDialog, Modal } from '../../../components/Overlay'
import Select from '../../../components/Select'
import { Tabs } from '../../../components/Tabs'
import { useAuth } from '../../../lib/auth'
import type { R } from '../../../lib/util'
import { GrantDetails, PermissionMatrix } from './PermissionMatrix'
import { CompareRoles, ImportRole, RevisionHistory, useExportRole } from './RoleTools'
import { KindBadge, SCOPES, toRole, type Catalog, type Grants, type RoleSummary } from './shared'

type Tab = 'all' | 'system' | 'template' | 'custom' | 'archived'
const SCOPE_LABEL: Record<string, string> = { platform: 'Staff', customer: 'Customers', both: 'Staff and customers' }

/** What the signed-in person may hand out: the server checks reach and approval too. */
function useGrantable() {
  const { me } = useAuth()
  const mine = useMemo(() => new Set(me?.permissions ?? []), [me])
  return (name: string) => me?.role === 'super_admin' || mine.has(name)
}

function grantsOf(role: R | undefined): Grants {
  const out: Grants = {}
  for (const p of (role?.permissions ?? []) as R[]) if (p.granted) out[String(p.name)] = { constraint: String(p.constraint ?? 'all'), requires_approval: !!p.requires_approval }
  return out
}
const toBody = (g: Grants) => Object.entries(g).map(([name, v]) => ({ name, constraint: v.constraint, requires_approval: v.requires_approval }))

/** Settings › Role Manager: every role with its type and people; opens a role's page with the permission matrix. */
export function RoleManager() {
  const roles = useList<R>('/roles')
  const nav = useNavigate()
  const { run, busy } = useAction()
  const [tab, setTab] = useState<Tab>('all')
  const [form, setForm] = useState<{ mode: 'new' | 'copy'; from: string | null } | null>(null)
  const [del, setDel] = useState<RoleSummary | null>(null)
  const [importing, setImporting] = useState(false)
  const exportRole = useExportRole()
  const all = roles.rows.map(toRole)
  const rows = all.filter((r) => tab === 'archived' ? r.archived : !r.archived && (tab === 'all' || r.kind === tab))
  const count = (k: Tab) => all.filter((r) => k === 'archived' ? r.archived : !r.archived && (k === 'all' || r.kind === k)).length
  return (
    <>
      <PageHeader title="Role Manager" subtitle="System roles are fixed, templates can be copied, custom roles are yours to shape"
        back={<Link to="/admin/users" className="text-muted">← Users & Teams</Link>}
        actions={<>
          <button type="button" className="btn" onClick={() => setImporting(true)}>Import</button>
          <button type="button" className="btn btn-primary" onClick={() => setForm({ mode: 'new', from: null })}>New role</button>
        </>} />
      <div className="grid gap-4 grid-cols-2 lg:grid-cols-4">
        <StatTile label="System roles" value={count('system')} icon={undefined} iconTone="y" />
        <StatTile label="Role templates" value={count('template')} iconTone="n" />
        <StatTile label="Custom roles" value={count('custom')} iconTone="b" />
        <StatTile label="Assignments (all organisations)" value={all.reduce((n, r) => n + r.members, 0)} />
      </div>
      <Tabs label="Role types" value={tab} onChange={setTab} tabs={[
        { id: 'all', label: `All roles (${count('all')})` }, { id: 'system', label: `System (${count('system')})` }, { id: 'template', label: `Templates (${count('template')})` },
        { id: 'custom', label: `Custom (${count('custom')})` }, { id: 'archived', label: `Archived (${count('archived')})` },
      ]} />
      <DataTable label="Roles" tableId="iam-roles" rows={rows} loading={roles.isLoading} rowKey={(r) => r.name} onRowClick={(r) => nav(`/admin/roles/${r.name}`)} minWidth={640}
        empty={tab === 'archived' ? 'No archived roles.' : tab === 'custom' ? 'No custom roles yet. Create one, or duplicate a template and change it.' : 'No roles.'}
        actions={(r) => [
          { label: `Open ${r.label}`, icon: 'eye', onClick: () => nav(`/admin/roles/${r.name}`) },
          { label: `Duplicate ${r.label}`, icon: 'duplicate', onClick: () => setForm({ mode: 'copy', from: r.name }) },
          { label: `Export ${r.label}`, icon: 'download', menuOnly: true, onClick: () => exportRole(r.name) },
          ...(r.kind === 'custom' ? [
            { label: r.archived ? `Restore ${r.label}` : `Archive ${r.label}`, icon: 'archive', menuOnly: true,
              onClick: () => { run({ path: `/roles/${r.name}/archive`, body: { archived: !r.archived }, label: r.archived ? 'Restore role' : 'Archive role', success: `${r.label} ${r.archived ? 'restored' : 'archived'}` }).catch(() => {}) } },
            { label: `Delete ${r.label}`, icon: 'trash', danger: true, menuOnly: true, confirm: false, disabled: r.members > 0, onClick: () => setDel(r) },
          ] : []),
        ]}
        columns={[
          { key: 'label', header: 'Role', render: (r) => <div className="min-w-0"><div className="font-semibold">{r.label}</div>{r.description && <div className="text-xs text-muted truncate max-w-[420px]">{r.description}</div>}</div> },
          { key: 'kind', header: 'Type', value: (r) => r.kind, render: (r) => <span className="flex flex-wrap gap-1"><KindBadge kind={r.kind} />{r.service && <Badge tone="n">Service</Badge>}{r.archived && <Badge tone="n">Archived</Badge>}</span> },
          { key: 'scope', header: 'For', value: (r) => SCOPE_LABEL[r.scope] ?? r.scope },
          { key: 'permission_count', header: 'Permissions', align: 'right', value: (r) => r.permission_count ?? 0 },
          { key: 'members', header: 'People', align: 'right', value: (r) => r.members, render: (r) => <span className="tabular-nums">{r.members}</span> },
        ]} />
      <ImportRole open={importing} onClose={() => setImporting(false)} />
      <RoleForm open={!!form} mode={form?.mode ?? 'new'} from={form?.from ?? null} roles={all} onClose={() => setForm(null)} onSaved={(n) => nav(`/admin/roles/${n}`)} />
      <ConfirmDialog open={!!del} onClose={() => setDel(null)} danger title={`Delete ${del?.label ?? ''}?`} confirmLabel="Delete role" busy={busy}
        onConfirm={() => run({ method: 'DELETE', path: `/roles/${del!.name}`, label: 'Delete role', success: 'Role deleted' }).then(() => setDel(null)).catch(() => {})}>
        <p className="m-0">The role is removed for good. Archive it instead to keep it for the record.</p>
      </ConfirmDialog>
    </>
  )
}

/** New role (blank or starting from another role), or a duplicate. Permissions are then set on the role's page. */
function RoleForm({ open, mode, from, roles, onClose, onSaved }: { open: boolean; mode: 'new' | 'copy'; from: string | null; roles: RoleSummary[]; onClose: () => void; onSaved: (name: string) => void }) {
  const [label, setLabel] = useState('')
  const [description, setDescription] = useState('')
  const [scope, setScope] = useState('platform')
  const [start, setStart] = useState<string>('')
  const src = useOne<R>(open && (from || start) ? `/roles/${encodeURIComponent(from ?? start)}` : null)
  const { run, busy } = useAction()
  useEffect(() => {
    if (!open) return
    setStart('')
    if (mode === 'new') { setLabel(''); setDescription(''); setScope('platform') }
  }, [open, mode])
  useEffect(() => {
    if (open && mode === 'copy' && src.item) { setLabel(`${src.item.label} (copy)`); setDescription(String(src.item.description ?? '')); setScope(String(src.item.scope ?? 'platform')) }
  }, [open, mode, src.item])
  const submit = (e: FormEvent) => {
    e.preventDefault()
    const permissions = (from || start) && src.item ? toBody(grantsOf(src.item)) : []
    run<{ data: R }>({ path: '/roles', body: { label, description: description || null, scope, permissions }, label: mode === 'copy' ? 'Duplicate role' : 'Create role', success: `${label} created` })
      .then((r) => { onClose(); onSaved(String(r?.data?.name)) }).catch(() => {})
  }
  return (
    <Modal open={open} onClose={onClose} width={620} title={mode === 'copy' ? 'Duplicate role' : 'New role'}
      footer={<><button type="button" className="btn" onClick={onClose}>Cancel</button>
        <button type="submit" form="role-form" className="btn btn-primary" disabled={busy || label.trim().length < 2 || (mode === 'copy' && !src.item)}>{mode === 'copy' ? 'Duplicate' : 'Create role'}</button></>}>
      <form id="role-form" className="flex flex-col gap-4" onSubmit={submit}>
        <div className="grid gap-4 sm:grid-cols-2">
          <Field label="Name" required><input className="input" required minLength={2} maxLength={60} value={label} onChange={(e) => setLabel(e.target.value)} placeholder="Release manager" /></Field>
          <Field label="Description"><input className="input" maxLength={300} value={description} onChange={(e) => setDescription(e.target.value)} placeholder="What this role is for" /></Field>
        </div>
        {mode === 'new' && (
          <Field label="Start from" hint="Copies that role’s permissions; you change them on the next page.">
            <Select className="input" value={start} onChange={(e) => setStart(e.target.value)}>
              <option value="">Nothing (an empty role)</option>
              {roles.filter((r) => !r.archived).map((r) => <option key={r.name} value={r.name}>{r.label}</option>)}
            </Select>
          </Field>
        )}
        <fieldset className="border-0 p-0 m-0"><legend className="text-[15px] font-semibold mb-2">Who it’s for</legend>
          <div className="grid gap-2 sm:grid-cols-3">
            {SCOPES.map(([v, t, h]) => (
              <label key={v} className="choice"><input type="radio" name="scope" checked={scope === v} onChange={() => setScope(v)} /><span><span className="choice-title">{t}</span><span className="choice-hint">{h}</span></span></label>
            ))}
          </div>
        </fieldset>
        <p className="m-0 text-xs text-muted">You can only give permissions you hold yourself, as far as yours reach.</p>
      </form>
    </Modal>
  )
}

/** One role: what it is, who has it, and its permission matrix (editable for custom roles). */
export function RolePage() {
  const { name = '' } = useParams()
  const nav = useNavigate()
  const role = useOne<R>(`/roles/${encodeURIComponent(name)}`)
  const cat = useOne<Catalog>('/permissions')
  const roles = useList<R>('/roles')
  const { run, busy } = useAction()
  const grantable = useGrantable()
  const saved = useMemo(() => grantsOf(role.item), [role.item])
  const [grants, setGrants] = useState<Grants>({})
  const [details, setDetails] = useState(false)
  const [form, setForm] = useState(false)
  const [del, setDel] = useState(false)
  const [compare, setCompare] = useState(false)
  const exportRole = useExportRole()
  const labelOf = useMemo(() => {
    const m = new Map((cat.item?.modules ?? []).flatMap((x) => x.permissions.map((p) => [p.name, `${x.label}: ${p.cell}`] as const)))
    return (p: string) => m.get(p) ?? p
  }, [cat.item])
  useEffect(() => { setGrants(saved) }, [saved])
  if (role.isLoading || cat.isLoading) return <Loading label="Loading role…" />
  if (!role.item || !cat.item) return <Empty action={<Link className="btn" to="/admin/roles">Back to Role Manager</Link>}>Role not found.</Empty>
  const r = toRole(role.item)
  const editable = r.kind === 'custom' && !r.archived
  const dirty = JSON.stringify(Object.entries(grants).sort()) !== JSON.stringify(Object.entries(saved).sort())
  const save = () => run({ method: 'PATCH', path: `/roles/${r.name}`, body: { label: r.label, description: r.description, scope: r.scope, permissions: toBody(grants) }, label: 'Save permissions', success: `${r.label} saved` }).catch(() => {})
  return (
    <>
      <PageHeader title={r.label} badge={<span className="flex gap-1"><KindBadge kind={r.kind} />{r.service && <Badge tone="n">Service</Badge>}{r.archived && <Badge tone="n">Archived</Badge>}</span>}
        subtitle={r.description ?? undefined} back={<Link to="/admin/roles" className="text-muted">← Role Manager</Link>}
        actions={<>
          <button type="button" className="btn" onClick={() => setCompare(true)}>Compare</button>
          <button type="button" className="btn" onClick={() => exportRole(r.name)}>Export</button>
          <button type="button" className="btn" onClick={() => setForm(true)}>Duplicate</button>
          {r.kind === 'custom' && <button type="button" className="btn" disabled={busy}
            onClick={() => run({ path: `/roles/${r.name}/archive`, body: { archived: !r.archived }, label: r.archived ? 'Restore role' : 'Archive role', success: `${r.label} ${r.archived ? 'restored' : 'archived'}` }).catch(() => {})}>{r.archived ? 'Restore' : 'Archive'}</button>}
          {r.kind === 'custom' && <button type="button" className="btn btn-danger" disabled={r.members > 0} title={r.members > 0 ? 'Give its people another role first' : undefined} onClick={() => setDel(true)}>Delete</button>}
        </>} />
      <div className="grid gap-4 grid-cols-2 lg:grid-cols-4">
        <StatTile label="People" value={<Link to={`/admin/users?role=${r.name}`} className="text-inherit">{r.members}</Link>} />
        <StatTile label="Permissions" value={Object.keys(saved).length} delta={`of ${cat.item.total}`} />
        <StatTile label="For" value={<span className="text-lg">{SCOPE_LABEL[r.scope] ?? r.scope}</span>} iconTone="n" />
        <StatTile label="Type" value={<span className="text-lg">{r.kind === 'system' ? 'System' : r.kind === 'custom' ? 'Custom' : 'Template'}</span>} iconTone={r.kind === 'system' ? 'y' : 'n'} />
      </div>
      {!editable && (
        <p className="m-0 rounded-xl border border-line bg-head px-4 py-3 text-sm">
          {r.archived ? 'This role is archived: the people who have it keep it, but nobody else can be given it. Restore it to change it.'
            : r.kind === 'system' ? 'A system role: it can’t be changed, archived or deleted. Duplicate it to make your own version.'
              : 'A role template: it can’t be changed here. Duplicate it to make your own version.'}
        </p>
      )}
      <Card title="Permission matrix" subtitle={editable ? 'Tick what this role may do. Only the actions a module supports have a box.' : 'What this role may do'}
        actions={editable ? <button type="button" className="btn btn-sm btn-ghost" onClick={() => setDetails((v) => !v)}>{details ? 'Hide reach & approval' : 'Reach & approval'}</button> : undefined}>
        <PermissionMatrix catalog={cat.item} value={grants} onChange={editable ? setGrants : undefined} readOnly={!editable} grantable={grantable} />
        {(details || !editable) && <div className="mt-4"><h3 className="m-0 mb-2 text-sm font-semibold">Reach and approval</h3><GrantDetails catalog={cat.item} value={grants} onChange={setGrants} readOnly={!editable} /></div>}
      </Card>
      {editable && dirty && (
        <div className="sticky bottom-3 z-10 flex flex-wrap items-center gap-3 rounded-xl border border-line bg-card px-4 py-3 shadow-lg">
          <span className="text-sm mr-auto">Unsaved changes to {r.label}.</span>
          <button type="button" className="btn" onClick={() => setGrants(saved)}>Discard</button>
          <button type="button" className="btn btn-primary" disabled={busy} onClick={save}>Save permissions</button>
        </div>
      )}
      {r.kind === 'custom' && <RevisionHistory role={r.name} labelOf={labelOf} />}
      <CompareRoles open={compare} onClose={() => setCompare(false)} role={role.item} roles={roles.rows.map(toRole)} catalog={cat.item} />
      <RoleForm open={form} mode="copy" from={r.name} roles={roles.rows.map(toRole)} onClose={() => setForm(false)} onSaved={(n) => nav(`/admin/roles/${n}`)} />
      <ConfirmDialog open={del} onClose={() => setDel(false)} danger title={`Delete ${r.label}?`} confirmLabel="Delete role" busy={busy}
        onConfirm={() => run({ method: 'DELETE', path: `/roles/${r.name}`, label: 'Delete role', success: 'Role deleted' }).then(() => nav('/admin/roles')).catch(() => {})}>
        <p className="m-0">The role is removed for good. Archive it instead to keep it for the record.</p>
      </ConfirmDialog>
    </>
  )
}
