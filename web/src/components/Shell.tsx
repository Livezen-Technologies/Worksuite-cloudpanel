import { useState } from 'react'
import { Outlet, useLocation } from 'react-router'
import { Icon } from './Icon'
import { MfaRequired, PageErrorBoundary } from './ErrorStates'
import { endImpersonation } from '../lib/impersonation'
import { useAuth } from '../lib/auth'
import { api, errorMessage } from '../api/client'

/**
 * What the two frames share. The frames themselves are the shared WorkSuite layout (@worksuite/admin-shell ShellFrame):
 * AdminShell for /admin, PortalShell for the customer portal (/app).
 */

export interface NavItem { label: string; to: string; end?: boolean; icon?: string; group?: string; badge?: string | number }

/**
 * What every signed-in page shows above or instead of itself: the unverified-email banner, the support-session
 * notice, the "set up two-step sign-in first" gate, and the page in its error boundary. Shared by PortalShell (the
 * customer portal) and the admin's AdminShell.
 */
export function PageBody() {
  const { me } = useAuth()
  const loc = useLocation()
  return (<>
    {me && !me.user.email_verified_at && <VerifyBanner email={String(me.user.email)} />}
    {(me as { impersonated_by?: { name?: string; email: string; expires_at?: string } | null } | null)?.impersonated_by && (
      <div role="status" className="flex flex-wrap items-center gap-3 px-4 py-3 rounded-xl border border-[var(--b-line,var(--line))] bg-b-bg text-b-fg text-sm">
        <Icon name="eye" size={18} />
        <span className="flex-1 min-w-[220px]"><b>Support session.</b> You’re signed in as {String(me!.user.email)} ({String(me!.organization?.name ?? '')}). Sign-in settings are locked; it ends on its own after an hour.</span>
        <button type="button" className="btn btn-sm" onClick={() => endImpersonation()}>End session</button>
      </div>
    )}
    {(me as { mfa_setup_required?: boolean } | null)?.mfa_setup_required && !loc.pathname.endsWith('/account')
      ? <MfaRequired accountPath={loc.pathname.startsWith('/app') ? '/app/account' : '/admin/account#security'} />
      : <PageErrorBoundary key={loc.pathname}><Outlet /></PageErrorBoundary>}
  </>)
}

/** Shown until the account's email address is confirmed; "Resend" mails a new link. */
function VerifyBanner({ email }: { email: string }) {
  const [state, setState] = useState<'idle' | 'sending' | 'sent' | string>('idle')
  const resend = async () => {
    setState('sending')
    try { await api.post('/me/verify-email'); setState('sent') } catch (e) { setState(errorMessage(e)) }
  }
  return (
    <div role="status" className="flex flex-wrap items-center gap-3 px-4 py-3 rounded-xl border border-line bg-[var(--y-bg)] text-[var(--y-fg)] text-sm">
      <span className="flex-1 min-w-[200px]">Confirm your email address, <strong>{email}</strong>, with the link we sent you.</span>
      {state === 'sent' ? <span>A new link is on its way.</span>
        : <button type="button" className="btn btn-sm" disabled={state === 'sending'} onClick={resend}>{state === 'sending' ? 'Sending…' : 'Resend link'}</button>}
      {state !== 'idle' && state !== 'sending' && state !== 'sent' ? <span className="w-full text-xs">{state}</span> : null}
    </div>
  )
}
