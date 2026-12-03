import { useEffect, useMemo, useState, type ReactNode } from 'react'
import { useAction } from '../api/hooks'
import { Card, Field, FormActions, Meter, Toggle } from './Card'
import { num, type R } from '../lib/util'

const n = (v: string) => (v === '' ? null : Number(v))
const opt = (v: unknown) => (v == null ? '' : String(v))

const initial = (server: R): Record<string, string> => ({
  max_containers: opt(server.max_containers),
  scheduling_weight: String(server.scheduling_weight ?? 100),
  reserved_cpu: String(server.reserved_cpu ?? 0), cpu_overcommit: String(server.cpu_overcommit ?? 1),
  reserved_ram_mb: String(server.reserved_ram_mb ?? 0), reserved_disk_gb: String(server.reserved_disk_gb ?? 0),
  max_cpu_pct: opt(server.max_cpu_pct), max_ram_pct: opt(server.max_ram_pct), max_disk_pct: opt(server.max_disk_pct),
})

/** A number input with its unit inside the box, so labels stay short and the grid stays even. */
function UnitInput({ unit, ...props }: React.InputHTMLAttributes<HTMLInputElement> & { unit?: string }) {
  return (
    <span className="relative block">
      <input className={`input w-full tabular-nums ${unit ? 'pr-12' : ''}`} type="number" {...props} />
      {unit && <span aria-hidden="true" className="pointer-events-none absolute inset-y-0 right-8 flex items-center text-xs text-muted">{unit}</span>}
    </span>
  )
}

/** One figure of how full the node is by reservation. */
function Usage({ label, value, pct, children }: { label: string; value: ReactNode; pct?: number; children?: ReactNode }) {
  return (
    <div className="rounded-lg border border-line px-3.5 py-3 min-w-0">
      <div className="flex items-baseline justify-between gap-2 text-[13px]">
        <span className="text-muted">{label}</span>
        <span className="font-semibold tabular-nums whitespace-nowrap">{value}</span>
      </div>
      {pct !== undefined && <div className="mt-2"><Meter value={pct} label={label} /></div>}
      {children && <div className="mt-2 text-xs text-muted">{children}</div>}
    </div>
  )
}

function Group({ title, hint, cols, children }: { title: string; hint: string; cols: string; children: ReactNode }) {
  return (
    <fieldset className="m-0 p-0 border-0 min-w-0">
      <legend className="p-0 text-sm font-semibold">{title}</legend>
      <p className="m-0 mt-0.5 mb-3 text-xs text-muted">{hint}</p>
      <div className={`grid gap-4 grid-cols-1 sm:grid-cols-2 ${cols}`}>{children}</div>
    </fieldset>
  )
}

/** Server → Settings: what automatic placement may use on this node, and how full it is by reservation. */
export function ServerCapacityCard({ server }: { server: R }) {
  const { run, busy } = useAction()
  const c = (server.capacity ?? {}) as R
  const start = useMemo(() => initial(server), [server]) // eslint-disable-line react-hooks/exhaustive-deps
  const [f, setF] = useState<Record<string, string>>(start)
  useEffect(() => { setF(initial(server)) }, [server.id]) // eslint-disable-line react-hooks/exhaustive-deps
  const dirty = Object.keys(start).some((k) => (f[k] ?? '') !== start[k])
  const set = (k: string) => (e: React.ChangeEvent<HTMLInputElement>) => setF({ ...f, [k]: e.target.value })
  const save = (e: React.FormEvent) => {
    e.preventDefault()
    run({ method: 'PATCH', path: `/servers/${server.id}`, label: 'Save capacity', success: 'Capacity settings saved', body: {
      max_containers: n(f.max_containers), scheduling_weight: Number(f.scheduling_weight) || 0,
      reserved_cpu: Number(f.reserved_cpu) || 0, cpu_overcommit: Number(f.cpu_overcommit) || 1,
      reserved_ram_mb: Number(f.reserved_ram_mb) || 0, reserved_disk_gb: Number(f.reserved_disk_gb) || 0,
      max_cpu_pct: n(f.max_cpu_pct), max_ram_pct: n(f.max_ram_pct), max_disk_pct: n(f.max_disk_pct),
    } }).catch(() => {})
  }
  const ramUsed = Math.round(num(c.allocatable_ram_mb) - num(c.free_ram_mb))
  const ramPct = num(c.allocatable_ram_mb) ? Math.min(100, ramUsed / num(c.allocatable_ram_mb) * 100) : 0
  const cpuPct = num(c.allocatable_cpu) ? Math.min(100, num(c.reserved_by_apps_cpu) / num(c.allocatable_cpu) * 100) : 0
  const ctrPct = c.max_containers ? Math.min(100, num(c.containers) / num(c.max_containers) * 100) : undefined

  return (
    <Card title="Capacity & placement" subtitle="What automatic placement may use on this node, and how full it is by reservation.">
      <div className="flex flex-col gap-6">
        <div className="grid gap-3 md:grid-cols-2">
          <label className="flex items-start gap-3 rounded-lg border border-line px-3.5 py-3 text-sm cursor-pointer">
            <Toggle checked={server.auto_deploy !== false} label="Eligible for automatic placement"
              onChange={(v) => run({ method: 'PATCH', path: `/servers/${server.id}`, body: { auto_deploy: v }, label: 'Save placement', success: v ? 'Automatic placement on' : 'Automatic placement off' }).catch(() => {})} />
            <span className="min-w-0"><span className="block font-semibold">Automatic placement</span><span className="block text-xs text-muted mt-0.5">New apps may land on this node.</span></span>
          </label>
          <label className={`flex items-start gap-3 rounded-lg border px-3.5 py-3 text-sm cursor-pointer ${server.deploy_lock ? 'border-r-fg bg-r-bg' : 'border-line'}`}>
            <Toggle checked={!!server.deploy_lock} label="Lock deployments"
              onChange={(v) => run({ method: 'PATCH', path: `/servers/${server.id}`, body: { deploy_lock: v }, label: 'Save lock', success: v ? 'Deployments locked' : 'Deployments unlocked' }).catch(() => {})} />
            <span className="min-w-0"><span className="block font-semibold">Deployment lock</span><span className="block text-xs text-muted mt-0.5">Refuse every deploy, even pinned apps.</span></span>
          </label>
        </div>

        {c.allocatable_ram_mb != null && (
          <div className="grid gap-3 grid-cols-1 sm:grid-cols-2 xl:grid-cols-4">
            <Usage label="RAM reserved" value={`${ramUsed.toLocaleString()} / ${num(c.allocatable_ram_mb).toLocaleString()} MB`} pct={ramPct} />
            <Usage label="CPU reserved" value={`${c.reserved_by_apps_cpu} / ${c.allocatable_cpu} cores`} pct={cpuPct} />
            <Usage label="Containers" value={c.max_containers ? `${c.containers} / ${c.max_containers}` : String(c.containers ?? 0)} pct={ctrPct}>
              {!c.max_containers && 'No limit set'}
            </Usage>
            {c.free_disk_gb != null && <Usage label="Disk free" value={`${c.free_disk_gb} GB`}>After the reserved disk</Usage>}
          </div>
        )}

        <form className="flex flex-col gap-6" onSubmit={save}>
          <Group title="Placement" hint="How many apps this node takes and how early it is picked." cols="lg:grid-cols-4">
            <Field label="Max containers" hint="Leave empty for no limit">
              <UnitInput min={1} placeholder="No limit" value={f.max_containers ?? ''} onChange={set('max_containers')} />
            </Field>
            <Field label="Priority" hint="Higher weight gets new apps first">
              <UnitInput min={0} max={1000} unit="weight" value={f.scheduling_weight ?? ''} onChange={set('scheduling_weight')} />
            </Field>
            <Field label="CPU overcommit" hint="1× = none, 2× = double">
              <UnitInput min={0.1} max={10} step="0.1" unit="×" value={f.cpu_overcommit ?? ''} onChange={set('cpu_overcommit')} />
            </Field>
          </Group>

          <Group title="Kept for the system" hint="Taken off the top before any app is placed." cols="lg:grid-cols-4">
            <Field label="Reserved CPU"><UnitInput min={0} step="0.5" unit="cores" value={f.reserved_cpu ?? ''} onChange={set('reserved_cpu')} /></Field>
            <Field label="Reserved RAM"><UnitInput min={0} unit="MB" value={f.reserved_ram_mb ?? ''} onChange={set('reserved_ram_mb')} /></Field>
            <Field label="Reserved disk"><UnitInput min={0} unit="GB" value={f.reserved_disk_gb ?? ''} onChange={set('reserved_disk_gb')} /></Field>
          </Group>

          <Group title="Stop placing new apps above" hint="Leave empty to use the default shown." cols="lg:grid-cols-4">
            <Field label="CPU"><UnitInput min={10} max={100} unit="%" placeholder="90" aria-label="Stop placing above CPU %" value={f.max_cpu_pct ?? ''} onChange={set('max_cpu_pct')} /></Field>
            <Field label="RAM"><UnitInput min={10} max={100} unit="%" placeholder="90" aria-label="Stop placing above RAM %" value={f.max_ram_pct ?? ''} onChange={set('max_ram_pct')} /></Field>
            <Field label="Disk"><UnitInput min={10} max={100} unit="%" placeholder="85" aria-label="Stop placing above disk %" value={f.max_disk_pct ?? ''} onChange={set('max_disk_pct')} /></Field>
          </Group>

          <FormActions className="justify-between">
            <p className="m-0 mr-auto max-w-2xl text-xs text-muted">Placement subtracts the CPU and RAM of every app already on this node, so it fills by reservation, not by how idle the node looks right now. Docker enforces each container’s limits at runtime.</p>
            {dirty && <button type="button" className="btn" disabled={busy} onClick={() => setF(start)}>Reset</button>}
            <button className="btn btn-primary" disabled={busy || !dirty}>Save capacity</button>
          </FormActions>
        </form>
      </div>
    </Card>
  )
}
