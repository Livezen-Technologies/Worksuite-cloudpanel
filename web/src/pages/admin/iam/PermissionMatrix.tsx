import { useMemo, useState } from 'react'
import Select from '../../../components/Select'
import { REACH, type Catalog, type CatalogModule, type CatalogPermission, type Grants } from './shared'

/**
 * Modules x actions (docs/iam/PLAN.md §6): one row per module, one column per action; a module shows a box only
 * for the actions it supports, and its own extra actions under "Other". Read-only for System and Template roles.
 * `grantable` greys out what the signed-in person can't hand out themselves (the server refuses it either way).
 */
export function PermissionMatrix({ catalog, value, onChange, readOnly, grantable }: {
  catalog: Catalog; value: Grants; onChange?: (next: Grants) => void; readOnly?: boolean; grantable?: (name: string) => boolean
}) {
  const [q, setQ] = useState('')
  const all = useMemo(() => catalog.modules.flatMap((m) => m.permissions), [catalog])
  const columns = useMemo(() => catalog.actions.filter((a) => catalog.modules.some((m) => m.permissions.some((p) => p.action === a.key))), [catalog])
  const hasOther = catalog.modules.some((m) => m.permissions.some((p) => !p.standard))
  const needle = q.trim().toLowerCase()
  const modules = needle ? catalog.modules.filter((m) => m.label.toLowerCase().includes(needle) || m.permissions.some((p) => `${p.name} ${p.label}`.toLowerCase().includes(needle))) : catalog.modules
  const enabled = all.filter((p) => value[p.name]).length
  const can = (p: CatalogPermission) => !readOnly && (grantable ? grantable(p.name) : true)
  const set = (perms: CatalogPermission[], on: boolean) => {
    if (!onChange) return
    const next = { ...value }
    for (const p of perms) {
      if (!can(p)) continue
      if (on) next[p.name] ??= { constraint: 'all', requires_approval: false }
      else delete next[p.name]
    }
    onChange(next)
  }
  const box = (m: CatalogModule, p: CatalogPermission, showLabel: boolean) => (
    <label key={p.name} title={`${p.label} (${p.name})`} className={`inline-flex items-center gap-1.5 text-xs ${can(p) ? 'cursor-pointer' : 'cursor-not-allowed'} ${!can(p) && !readOnly ? 'opacity-50' : ''}`}>
      <input type="checkbox" checked={!!value[p.name]} disabled={!can(p)} aria-label={`${m.label}: ${p.cell}`} onChange={(e) => set([p], e.target.checked)} />
      {showLabel && <span className="whitespace-nowrap">{p.cell}</span>}
    </label>
  )
  return (
    <div className="flex flex-col gap-3">
      <div className="flex flex-wrap items-center gap-3">
        <span className="text-sm font-semibold tabular-nums" aria-live="polite">{enabled} of {all.length} permissions enabled</span>
        <input className="input !w-56 !min-h-8 text-sm" type="search" placeholder="Find a module or permission" aria-label="Find a module or permission" value={q} onChange={(e) => setQ(e.target.value)} />
        {!readOnly && <span className="flex gap-1.5 ml-auto">
          <button type="button" className="btn btn-sm" onClick={() => set(all, true)}>Select all</button>
          <button type="button" className="btn btn-sm btn-ghost" onClick={() => set(all, false)}>Clear</button>
        </span>}
      </div>
      <div className="overflow-x-auto rounded-xl border border-line">
        <table className="w-full text-sm border-collapse min-w-[720px]" aria-label="Permission matrix">
          <thead>
            <tr className="bg-head text-left">
              <th scope="col" className="sticky left-0 z-[1] bg-head px-3 py-2.5 font-semibold min-w-[180px]">Module</th>
              {columns.map((c) => <th key={c.key} scope="col" className="px-1.5 py-2.5 font-semibold text-center whitespace-nowrap">{c.label}</th>)}
              {hasOther && <th scope="col" className="px-3 py-2.5 font-semibold min-w-[260px]">Other actions</th>}
            </tr>
          </thead>
          <tbody>
            {modules.map((m) => {
              const on = m.permissions.filter((p) => value[p.name]).length
              const full = on === m.permissions.length
              return (
                <tr key={m.key} className="border-t border-line align-middle">
                  <th scope="row" className="sticky left-0 z-[1] bg-card px-3 py-2 text-left font-normal">
                    <div className="flex items-center gap-2">
                      {!readOnly && <input type="checkbox" aria-label={`All of ${m.label}`} checked={full} ref={(el) => { if (el) el.indeterminate = on > 0 && !full }}
                        onChange={() => set(m.permissions, !full)} />}
                      <span className="min-w-0"><span className="font-medium">{m.label}</span><span className="block text-[11px] text-muted tabular-nums">{on} of {m.permissions.length}</span></span>
                    </div>
                  </th>
                  {columns.map((c) => {
                    const p = m.permissions.find((x) => x.action === c.key)
                    return <td key={c.key} className="px-1.5 py-2 text-center">{p ? <span className="inline-flex flex-col items-center gap-0.5">{box(m, p, false)}{p.cell !== c.label && <span className="text-[11px] text-muted whitespace-nowrap">{p.cell}</span>}</span> : <span className="text-muted" aria-label="Not supported">·</span>}</td>
                  })}
                  {hasOther && <td className="px-3 py-2"><div className="flex flex-wrap gap-x-4 gap-y-1.5">{m.permissions.filter((p) => !p.standard).map((p) => box(m, p, true))}</div></td>}
                </tr>
              )
            })}
            {modules.length === 0 && <tr><td colSpan={columns.length + 2} className="px-3 py-6 text-center text-muted">No module or permission matches “{q}”.</td></tr>}
          </tbody>
        </table>
      </div>
    </div>
  )
}

/** Reach and approval of each enabled permission (the matrix only says on/off). */
export function GrantDetails({ catalog, value, onChange, readOnly }: { catalog: Catalog; value: Grants; onChange?: (next: Grants) => void; readOnly?: boolean }) {
  const rows = catalog.modules.flatMap((m) => m.permissions.filter((p) => value[p.name]).map((p) => ({ m, p, g: value[p.name] })))
  if (!rows.length) return <p className="m-0 text-sm text-muted">Nothing is enabled yet.</p>
  const patch = (name: string, g: Partial<Grants[string]>) => onChange?.({ ...value, [name]: { ...value[name], ...g } })
  return (
    <ul className="m-0 p-0 list-none divide-y divide-[var(--line)] rounded-xl border border-line">
      {rows.map(({ m, p, g }) => (
        <li key={p.name} className="flex flex-wrap items-center gap-3 px-3 py-2">
          <span className="flex-1 min-w-[220px] text-sm"><span className="font-medium">{m.label}: {p.cell}</span> <span className="font-mono text-[11px] text-muted">{p.name}</span></span>
          {readOnly
            ? <span className="text-xs text-muted">{REACH[g.constraint] ?? g.constraint}{g.requires_approval ? ' · needs approval' : ''}</span>
            : <>
              <Select className="input !w-auto !min-h-8 text-xs" aria-label={`Reach of ${p.label}`} value={g.constraint} onChange={(e) => patch(p.name, { constraint: e.target.value })}>
                {Object.entries(REACH).map(([k, l]) => <option key={k} value={k}>{l}</option>)}
              </Select>
              <label className="flex items-center gap-2 text-xs text-muted cursor-pointer"><input type="checkbox" checked={g.requires_approval} onChange={(e) => patch(p.name, { requires_approval: e.target.checked })} />Needs approval</label>
            </>}
        </li>
      ))}
    </ul>
  )
}
