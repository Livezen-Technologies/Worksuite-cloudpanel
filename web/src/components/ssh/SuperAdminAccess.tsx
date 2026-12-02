import { useState } from 'react'
import { useAction, useOne } from '../../api/hooks'
import { Card, Field } from '../Card'
import { Badge } from '../Badge'
import { CopyButton } from '../CopyButton'
import { Icon } from '../Icon'
import Select from '../Select'
import type { SshGrant } from './sshShared'

interface SuperAccess {
  available: boolean
  grant: SshGrant | null
  linux_users: string[]
  linux_user: string
  keys: { id: string; name: string; fingerprint: string }[]
  key: { id: string; name: string; fingerprint: string } | null
  commands: { id: string; label: string; command: string; note?: string }[]
  recording: boolean
  connect: { enabled: boolean; message: string }
}

/**
 * Server › SSH for a super administrator (docs/attention-approvals/PLAN.md §3): open-ended access with no approval,
 * task or time limit, still one recorded and revocable grant tied to the person's own key. Commands never carry a
 * password or key material. Connect waits for the SSH gateway.
 */
export function SuperAdminAccess({ serverId }: { serverId: string }) {
  const [linux, setLinux] = useState<string | null>(null)
  const [other, setOther] = useState('')
  const [keyId, setKeyId] = useState<string | null>(null)
  const q = useOne<SuperAccess>(`/servers/${serverId}/ssh/super-access`, { linux_user: linux === 'other' ? other || undefined : linux ?? undefined, user_ssh_key_id: keyId ?? undefined })
  const { run, busy } = useAction()
  const s = q.item
  if (!s?.available) return null
  const chosen = linux ?? s.linux_user
  const user = chosen === 'other' ? other.trim() : chosen
  const g = s.grant
  return (
    <Card title={<span className="flex flex-wrap items-center gap-2"><Icon name="shield" size={18} /> Super Administrator Access</span>}
      subtitle="No approval, task description or access time limit required."
      actions={<span className="flex flex-wrap gap-1"><Badge tone="g">Session recording enabled</Badge><Badge tone="b">No time limit</Badge></span>}>
      <div className="grid gap-4 lg:grid-cols-[minmax(0,1fr)_minmax(0,2fr)]">
        <div className="flex min-w-0 flex-col gap-3">
          <Field label="Linux user">
            <Select aria-label="Linux user" value={s.linux_users.includes(chosen) ? chosen : 'other'} onChange={(e) => setLinux(e.target.value)}>
              {s.linux_users.map((u) => <option key={u} value={u}>{u === 'root' ? 'Root' : u === 'admin' ? 'Admin' : u === 'ubuntu' ? 'Ubuntu' : u}</option>)}
              <option value="other">Another account…</option>
            </Select>
          </Field>
          {chosen === 'other' && <Field label="Account name"><input className="input" value={other} placeholder="deploy" onChange={(e) => setOther(e.target.value.toLowerCase())} /></Field>}
          <Field label="Your SSH key" hint={s.keys.length ? 'Access is tied to your own key, never a shared credential.' : 'Add a key under Account › SSH keys to use external SSH.'}>
            <Select aria-label="Your SSH key" value={s.key?.id ?? ''} onChange={(e) => setKeyId(e.target.value)} disabled={!s.keys.length}>
              {!s.keys.length && <option value="">No key registered</option>}
              {s.keys.map((k) => <option key={k.id} value={k.id}>{k.name} ({k.fingerprint.slice(0, 20)}…)</option>)}
            </Select>
          </Field>
          <div className="flex flex-wrap gap-2">
            <button type="button" className="btn btn-primary" disabled={busy || !user || (g?.linux_user === user && (!keyId || g?.key?.id === keyId))}
              onClick={() => void run({ path: `/servers/${serverId}/ssh/super-access`, body: { linux_user: user, user_ssh_key_id: s.key?.id ?? null }, label: 'Super administrator access', success: g ? 'Access updated' : 'Access recorded' })}>
              {g ? 'Update access' : 'Open access'}
            </button>
            <button type="button" className="btn" disabled title={s.connect.message} aria-describedby="super-connect-note"><Icon name="play" size={16} /> Connect</button>
          </div>
          <p id="super-connect-note" className="m-0 text-xs text-muted">{s.connect.message}</p>
          {g && <p className="m-0 text-sm"><Badge tone="g">active</Badge> since {g.activated_at ? new Date(g.activated_at).toLocaleString() : '—'} as <code>{g.linux_user}</code>. Recorded in the activity log; revoke it from the list below.</p>}
        </div>
        <div className="min-w-0">
          <div className="mb-2 text-sm font-medium">External SSH</div>
          <ul className="m-0 flex list-none flex-col gap-2 p-0">
            {s.commands.map((c) => (
              <li key={c.id} className="rounded-lg border border-line p-2">
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <span className="text-xs text-muted">{c.label}</span>
                  <CopyButton value={c.command} label="Copy" />
                </div>
                <code className="mt-1 block overflow-x-auto whitespace-pre text-xs">{c.command}</code>
                {c.note && <p className="m-0 mt-1 text-xs text-muted">{c.note}</p>}
              </li>
            ))}
            {!s.commands.length && <li className="text-sm text-muted">This server has no address yet.</li>}
          </ul>
          <p className="mb-0 mt-2 text-xs text-muted">These commands work where your key is already authorised on the server. Issuing short-lived certificates for your key arrives with the SSH gateway.</p>
        </div>
      </div>
    </Card>
  )
}
