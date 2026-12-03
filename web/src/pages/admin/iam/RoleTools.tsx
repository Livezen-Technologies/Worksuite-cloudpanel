import { useMemo, useState } from 'react'
import { useNavigate } from 'react-router'
import { api, isApiError } from '../../../api/client'
import { useAction, useOne } from '../../../api/hooks'
import { Card, Empty, Field } from '../../../components/Card'
import { Badge } from '../../../components/Badge'
import { Modal } from '../../../components/Overlay'
import Select from '../../../components/Select'
import { useToast } from '../../../components/Toasts'
import { ago } from '../../../lib/format'
import type { R } from '../../../lib/util'
import { REACH, pretty, type Catalog, type Grants, type RoleSummary } from './shared'

/** Role revision history, export / import and compare (docs/iam/PLAN.md §10). */

export const ROLE_FORMAT = 'worksuite-cloudpanel-role'
interface Revision { revision: number; action: string; label: string; actor: string; created_at: string; permission_count: number; added: string[]; removed: string[]; changed: string[] }
const ACTION: Record<string, string> = { create: 'Created', import: 'Imported', update: 'Changed', archive: 'Archived', restore: 'Restored', delete: 'Deleted' }

export function RevisionHistory({ role, labelOf }: { role: string; labelOf: (p: string) => string }) {
  const revs = useOne<Revision[]>(`/roles/${encodeURIComponent(role)}/revisions`)
  const rows = Array.isArray(revs.data?.data) ? revs.data.data : []
  return (
    <Card title="Revision history" subtitle="Every change to this role, newest first, with who made it">
      {revs.isLoading ? <p className="m-0 text-sm text-muted">Loading…</p> : rows.length === 0 ? (
        <p className="m-0 text-sm text-muted">No changes recorded. System roles and templates don’t change; custom roles keep a revision for every save from now on.</p>
      ) : (
        <ol className="m-0 p-0 list-none flex flex-col" aria-label="Revisions">
          {rows.map((r) => (
            <li key={r.revision} className="py-3 border-t border-line first:border-t-0 first:pt-0 flex flex-col gap-1 text-sm">
              <div className="flex flex-wrap items-center gap-2">
                <Badge tone="n">v{r.revision}</Badge>
                <span className="font-semibold">{ACTION[r.action] ?? pretty(r.action)}</span>
                <span className="text-muted">by {r.actor} · {ago(r.created_at)}</span>
                <span className="ml-auto text-xs text-muted tabular-nums">{r.permission_count} permissions</span>
              </div>
              {(r.added.length > 0 || r.removed.length > 0 || r.changed.length > 0) && (
                <ul className="m-0 p-0 list-none flex flex-wrap gap-1.5 text-xs">
                  {r.added.map((p) => <li key={`a${p}`}><Badge tone="g">+ {labelOf(p)}</Badge></li>)}
                  {r.removed.map((p) => <li key={`r${p}`}><Badge tone="r">− {labelOf(p)}</Badge></li>)}
                  {r.changed.map((p) => <li key={`c${p}`}><Badge tone="y">~ {labelOf(p)}</Badge></li>)}
                </ul>
              )}
            </li>
          ))}
        </ol>
      )}
    </Card>
  )
}

/** Downloads the role as JSON (no ids or members) for import into another panel. */
export async function exportRole(name: string): Promise<void> {
  const res = await api.get<{ data: R }>(`/roles/${encodeURIComponent(name)}/export`)
  const blob = new Blob([JSON.stringify(res.data, null, 2)], { type: 'application/json' })
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = `role-${name}.json`
  document.body.appendChild(a)
  a.click()
  a.remove()
  setTimeout(() => URL.revokeObjectURL(url), 1000)
}

/** Import a role exported from this or another panel: it becomes a new custom role, through the same checks. */
export function ImportRole({ open, onClose }: { open: boolean; onClose: () => void }) {
  const nav = useNavigate()
  const { run, busy } = useAction()
  const [doc, setDoc] = useState<R | null>(null)
  const [label, setLabel] = useState('')
  const [error, setError] = useState<string | null>(null)
  const close = () => { setDoc(null); setLabel(''); setError(null); onClose() }
  const read = async (f: File | undefined) => {
    setError(null); setDoc(null)
    if (!f) return
    try {
      const d = JSON.parse(await f.text()) as R
      if (d.format !== ROLE_FORMAT || !d.role || !Array.isArray((d.role as R).permissions)) throw new Error('bad')
      setDoc(d); setLabel(String((d.role as R).label ?? ''))
    } catch { setError('This is not a role exported from WorkSuite Panel.') }
  }
  const role = doc?.role as R | undefined
  const submit = () => {
    if (!doc || !role) return
    setError(null)
    run<{ data: R }>({ path: '/roles/import', body: { ...doc, role: { ...role, label } }, label: 'Import role', success: `${label} imported` })
      .then((r) => { close(); nav(`/admin/roles/${r?.data?.name}`) })
      .catch((e: unknown) => setError(isApiError(e) ? Object.values(e.fields)[0]?.[0] ?? e.message : 'The role could not be imported.'))
  }
  return (
    <Modal open={open} onClose={close} width={560} title="Import role"
      footer={<><button type="button" className="btn" onClick={close}>Cancel</button>
        <button type="button" className="btn btn-primary" disabled={busy || !doc || label.trim().length < 2} onClick={submit}>Import as new role</button></>}>
      <div className="flex flex-col gap-4 text-sm">
        <Field label="Role file" hint="A .json file from Export on a role’s page.">
          <input className="input" type="file" accept="application/json,.json" aria-label="Role file" onChange={(e) => { void read(e.target.files?.[0]) }} />
        </Field>
        {role && (
          <>
            <Field label="Name" required><input className="input" minLength={2} maxLength={60} value={label} onChange={(e) => setLabel(e.target.value)} /></Field>
            <p className="m-0 text-muted">{(role.permissions as R[]).length} permissions, for {String(role.scope ?? 'platform')}. It is created as a custom role; you can only bring in permissions you hold yourself.</p>
          </>
        )}
        {error && <p role="alert" className="m-0 font-semibold text-danger">{error}</p>}
      </div>
    </Modal>
  )
}

function grantsOf(role: R | undefined): Grants {
  const out: Grants = {}
  for (const p of (role?.permissions ?? []) as R[]) if (p.granted) out[String(p.name)] = { constraint: String(p.constraint ?? 'all'), requires_approval: !!p.requires_approval }
  return out
}
const grantText = (g?: { constraint: string; requires_approval: boolean }) => (g ? `${REACH[g.constraint] ?? g.constraint}${g.requires_approval ? ', approval' : ''}` : '—')

/** Side-by-side differences between this role and another. */
export function CompareRoles({ open, onClose, role, roles, catalog }: { open: boolean; onClose: () => void; role: R; roles: RoleSummary[]; catalog: Catalog }) {
  const [other, setOther] = useState('')
  const them = useOne<R>(open && other ? `/roles/${encodeURIComponent(other)}` : null)
  const labels = useMemo(() => new Map(catalog.modules.flatMap((m) => m.permissions.map((p) => [p.name, `${m.label}: ${p.cell}`] as const))), [catalog])
  const a = grantsOf(role)
  const b = grantsOf(them.data?.data)
  const names = [...new Set([...Object.keys(a), ...Object.keys(b)])].filter((n) => JSON.stringify(a[n]) !== JSON.stringify(b[n])).sort((x, y) => (labels.get(x) ?? x).localeCompare(labels.get(y) ?? y))
  const otherLabel = roles.find((r) => r.name === other)?.label ?? other
  return (
    <Modal open={open} onClose={() => { setOther(''); onClose() }} width={760} title={`Compare ${String(role.label)}`}>
      <div className="flex flex-col gap-4 text-sm">
        <Select className="input" aria-label="Compare with" value={other} onChange={(e) => setOther(e.target.value)}>
          <option value="">Compare with…</option>
          {roles.filter((r) => r.name !== role.name).map((r) => <option key={r.name} value={r.name}>{r.label}</option>)}
        </Select>
        {!other ? null : them.isLoading ? <p className="m-0 text-muted">Loading…</p> : names.length === 0 ? <Empty>The two roles grant exactly the same.</Empty> : (
          <div className="overflow-x-auto">
            <table className="w-full text-sm" aria-label="Differences">
              <thead><tr className="text-left text-muted"><th className="py-2 pr-3 font-medium">Permission</th><th className="py-2 pr-3 font-medium">{String(role.label)}</th><th className="py-2 font-medium">{otherLabel}</th></tr></thead>
              <tbody>
                {names.map((n) => (
                  <tr key={n} className="border-t border-line">
                    <td className="py-2 pr-3">{labels.get(n) ?? n}</td>
                    <td className={`py-2 pr-3 ${a[n] ? '' : 'text-muted'}`}>{grantText(a[n])}</td>
                    <td className={`py-2 ${b[n] ? '' : 'text-muted'}`}>{grantText(b[n])}</td>
                  </tr>
                ))}
              </tbody>
            </table>
            <p className="m-0 mt-2 text-xs text-muted">{names.length} difference{names.length === 1 ? '' : 's'}; permissions both roles grant the same way are not listed.</p>
          </div>
        )}
      </div>
    </Modal>
  )
}

export function useExportRole() {
  const toast = useToast()
  return (name: string) => { exportRole(name).catch((e) => toast.error(e, 'Export failed')) }
}
