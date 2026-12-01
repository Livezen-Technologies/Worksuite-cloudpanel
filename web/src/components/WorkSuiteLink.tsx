import { useEffect, useState } from 'react'
import { useLocation, useSearchParams } from 'react-router'
import { api } from '../api/client'
import { Badge } from './Badge'
import { Card } from './Card'
import { ConfirmDialog } from './Overlay'
import { useToast } from './Toasts'
import { ago, unwrap } from '../lib/format'

export type OneAuthLink = { issuer: string; email: string | null; linked_at: string | null; last_login_at: string | null; linked_via: string }
export type OneAuthState = { offered: boolean; policy: string; label: string; link: OneAuthLink | null; can_unlink: boolean }

/**
 * Sign in with WorkSuite (docs/oneauth.md) on the account security page, for staff and customers: link this account to
 * the person's WorkSuite account (a trip to OneAuth that must come back with this account's own verified email), or
 * remove the link. Hidden while Sign in with WorkSuite is off and the account has no link.
 */
export function WorkSuiteLink() {
  const toast = useToast()
  const loc = useLocation()
  const [params] = useSearchParams()
  const [st, setSt] = useState<OneAuthState | null>(null)
  const [busy, setBusy] = useState(false)
  const [confirm, setConfirm] = useState(false)
  const justLinked = params.get('oneauth') === 'linked'
  useEffect(() => { api.get('/me/oneauth').then((r) => setSt(unwrap<OneAuthState>(r))).catch(() => setSt(null)) }, [])
  if (!st || (!st.offered && !st.link)) return null
  const link = async () => {
    setBusy(true)
    try {
      const r = unwrap<{ url: string }>(await api.post('/me/oneauth/link', { return_to: loc.pathname }, { retries: 0 }))
      window.location.assign(r.url)
    } catch (e) { toast.error(e, 'Could not start linking'); setBusy(false) }
  }
  const unlink = async () => {
    setBusy(true)
    try { setSt(unwrap<OneAuthState>(await api.del('/me/oneauth'))); setConfirm(false); toast.success('Your WorkSuite account is no longer linked') }
    catch (e) { toast.error(e, 'Could not remove the link') } finally { setBusy(false) }
  }
  const l = st.link
  return (
    <Card title="WorkSuite account" subtitle="Sign in with WorkSuite instead of your password. Your two-step verification still applies."
      actions={l
        ? (st.can_unlink && <button type="button" className="btn btn-sm" disabled={busy} onClick={() => setConfirm(true)}>Unlink</button>)
        : <button type="button" className="btn btn-primary btn-sm" disabled={busy || !st.offered} onClick={link}>{busy ? 'Opening WorkSuite…' : 'Link WorkSuite account'}</button>}>
      {justLinked && l && <p className="mt-0 text-sm text-success" role="status">Your WorkSuite account is linked.</p>}
      {l ? (
        <div className="flex items-center gap-3">
          <div className="flex-1 min-w-0">
            <div className="flex items-center gap-2 text-sm font-semibold">{l.email ?? 'WorkSuite account'} <Badge tone="g">linked</Badge></div>
            <div className="text-xs text-muted truncate">
              {l.linked_at ? `Linked ${ago(l.linked_at)}` : 'Linked'} · {l.last_login_at ? `last used ${ago(l.last_login_at)}` : 'not used to sign in yet'}
            </div>
            {!st.can_unlink && <div className="text-xs text-muted mt-1">Sign in with WorkSuite is required here, so the link stays. Ask an administrator to change it.</div>}
          </div>
        </div>
      ) : (
        <p className="m-0 text-sm text-muted">Not linked. You will sign in to WorkSuite, which must use this account&apos;s email address. Nothing is linked unless you do this.</p>
      )}
      <ConfirmDialog open={confirm} title="Unlink your WorkSuite account?" confirmLabel="Unlink" danger busy={busy} onClose={() => setConfirm(false)} onConfirm={unlink}>
        Sign in with WorkSuite stops opening this account, and other sessions opened with it are signed out. You can link again later.
      </ConfirmDialog>
    </Card>
  )
}
