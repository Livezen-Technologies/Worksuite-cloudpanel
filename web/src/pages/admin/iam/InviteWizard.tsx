import { useEffect, useState } from 'react'
import { api, isApiError } from '../../../api/client'
import { useAction, useOne } from '../../../api/hooks'
import { Field } from '../../../components/Card'
import { Badge } from '../../../components/Badge'
import { Icon } from '../../../components/Icon'
import { WizardChoice, WizardSection, WizardShell, type ShellStep } from '../../../components/WizardShell'
import type { R } from '../../../lib/util'
import type { RoleSummary } from './shared'

const STEPS: readonly ShellStep[] = [
  { id: 'identity', label: 'Identity', hint: 'Who you are inviting' },
  { id: 'access', label: 'Access', hint: 'The role they get here' },
  { id: 'review', label: 'Review', hint: 'Check and send the invitation' },
]
/** Days an invitation link stays valid (D9; the API's UserController::INVITE_DAYS). */
export const INVITE_DAYS = 7
const EMAIL = /^[^\s@]+@[^\s@]+\.[^\s@]+$/

/** GET/POST /users/directory-lookup (D17/D25): whether the look-up can run, and one look-up's answer. */
export interface DirectoryLookup {
  available: boolean
  reason?: string
  message?: string
  match?: boolean
  user?: { name: string } | null
  existing?: 'member' | 'invited' | null
}
export const NO_ACCOUNT = 'No WorkSuite account found; they’ll register through the invitation.'

/**
 * Invite user (docs/iam/PLAN.md §10): Identity → Access → Review. Invites by e-mail: the person signs in with their
 * WorkSuite account (OneAuth) or a password when they accept. When the panel can (D17/D25: the admin signed in with
 * their WorkSuite account and this organisation is linked to its WorkSuite organisation), the Identity step looks the
 * exact address up in the organisation's WorkSuite directory first; otherwise it says why and invites by e-mail.
 */
export function InviteWizard({ open, onClose, roles }: { open: boolean; onClose: () => void; roles: RoleSummary[] }) {
  const { run, busy } = useAction()
  const [step, setStep] = useState(0)
  const [reach, setReach] = useState(0)
  const [email, setEmail] = useState('')
  const [name, setName] = useState('')
  const [role, setRole] = useState('')
  const [error, setError] = useState<string | null>(null)
  const [done, setDone] = useState<R | null>(null)
  const [copied, setCopied] = useState(false)
  const [found, setFound] = useState<{ email: string; r: DirectoryLookup } | null>(null)
  const [looking, setLooking] = useState(false)
  const [lookupError, setLookupError] = useState<string | null>(null)
  const status = useOne<DirectoryLookup>(open ? '/users/directory-lookup' : null, undefined, { retry: false, staleTime: 0 })
  const lookupOn = status.item?.available === true
  const assignable = roles.filter((r) => !r.archived && !r.service)
  useEffect(() => {
    if (!open) return
    setStep(0); setReach(0); setEmail(''); setName(''); setError(null); setDone(null); setCopied(false); setFound(null); setLookupError(null)
    setRole(assignable.some((r) => r.name === 'developer') ? 'developer' : assignable[0]?.name ?? '')
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [open])
  const picked = assignable.find((r) => r.name === role)
  const emailOk = EMAIL.test(email.trim())
  const key = email.trim().toLowerCase()
  const result = found && found.email === key ? found.r : null
  const blocked = !!result?.existing
  const lookup = () => {
    setLookupError(null); setLooking(true)
    api.post<{ data: DirectoryLookup }>('/users/directory-lookup', { email: email.trim() })
      .then((r) => {
        setFound({ email: key, r: r.data })
        if (r.data.match && r.data.user?.name && !name.trim()) setName(r.data.user.name)
      })
      .catch((e: unknown) => setLookupError(isApiError(e) ? e.message : 'The look-up failed. You can still invite by e-mail.'))
      .finally(() => setLooking(false))
  }
  const go = (i: number) => { setError(null); setStep(i); setReach((r) => Math.max(r, i)) }
  const send = () => {
    setError(null)
    run<{ data: R }>({ path: '/users/invite', body: { email: email.trim(), name: name.trim() || null, role }, label: 'Invite', silent: true })
      .then((r) => setDone(r?.data ?? {}))
      .catch((e: unknown) => setError(isApiError(e) ? Object.values(e.fields)[0]?.[0] ?? e.message : 'The invitation could not be sent.'))
  }
  const account = result?.available && !result.existing ? (result.match ? 'Found' : 'New, registers on accepting') : '—'
  const summary: [string, string][] = [['E-mail', email.trim() || '—'], ['Name', name.trim() || '—'], ['WorkSuite account', account], ['Role', picked?.label ?? '—'], ['Link valid', `${INVITE_DAYS} days`]]

  if (done) {
    const failed = done.invite_status === 'failed'
    return (
      <WizardShell open={open} onClose={onClose} title="Invite user" steps={STEPS} step={2} reach={2} onStep={() => {}} back={false} cancelLabel="Close" summary={summary}
        next={{ label: 'Invite someone else', onClick: () => { setDone(null); setEmail(''); setName(''); setFound(null); setLookupError(null); go(0); setReach(0) } }}>
        <div role="status" className="flex flex-col gap-3 text-sm">
          <p className="m-0 flex items-center gap-2 font-semibold"><Icon name={failed ? 'warn' : 'check'} size={16} />
            {failed ? `The invitation is saved, but the e-mail to ${done.email} did not go out.` : `Invitation sent to ${done.email}.`}</p>
          <p className="m-0 text-muted">The link works for {INVITE_DAYS} days. You can resend or revoke it from the Invitations tab.</p>
          {typeof done.invite_url === 'string' && (
            <Field label="Invitation link" hint="Share it yourself if the e-mail does not arrive. It is shown only now.">
              <span className="flex gap-2">
                <input className="input font-mono text-xs" readOnly value={done.invite_url} aria-label="Invitation link" onFocus={(e) => e.currentTarget.select()} />
                <button type="button" className="btn" onClick={() => { void navigator.clipboard?.writeText(String(done.invite_url)).then(() => setCopied(true)) }}>{copied ? 'Copied' : 'Copy'}</button>
              </span>
            </Field>
          )}
        </div>
      </WizardShell>
    )
  }

  return (
    <WizardShell open={open} onClose={onClose} title="Invite user" subtitle="They get an e-mail with a link to join this organisation" steps={STEPS} step={step} reach={reach} onStep={go}
      summary={summary} summaryTitle="Invitation" error={error} busy={busy}
      next={step === 0 ? { label: 'Continue', disabled: !emailOk || blocked, onClick: () => go(1) }
        : step === 1 ? { label: 'Continue', disabled: !picked, onClick: () => go(2) }
          : { label: busy ? 'Sending…' : 'Send invitation', onClick: send }}>
      {step === 0 && (
        <WizardSection title="Who are you inviting?" hint="Use the address they sign in to WorkSuite with, so single sign-on finds their account.">
          <div className="grid gap-4 sm:grid-cols-2">
            <Field label="E-mail" required error={email && !emailOk ? 'Enter a whole e-mail address.' : undefined}>
              <input className="input" type="email" autoFocus required value={email} onChange={(e) => setEmail(e.target.value)} placeholder="name@company.com" />
            </Field>
            <Field label="Name" hint="Optional; they can change it later."><input className="input" maxLength={120} value={name} onChange={(e) => setName(e.target.value)} /></Field>
          </div>
          {lookupOn ? (
            <div className="flex flex-col gap-2">
              <span><button type="button" className="btn" disabled={!emailOk || looking} onClick={lookup}>
                <Icon name="search" size={14} /> {looking ? 'Looking up…' : 'Look up in WorkSuite'}</button></span>
              <p className="m-0 text-xs text-muted">Checks this exact address in your organisation’s WorkSuite directory. Optional: you can invite without it.</p>
            </div>
          ) : status.isFetched && (
            <p className="m-0 text-xs text-muted" data-testid="lookup-unavailable">
              WorkSuite look-up unavailable: {status.item?.message ?? 'You can still invite by e-mail.'}</p>
          )}
          {lookupError && <p role="alert" className="m-0 text-sm text-danger">{lookupError}</p>}
          {result && (
            <div role="status" data-testid="lookup-result" className="flex items-start gap-2 rounded-md border border-line p-3 text-sm">
              <Icon name={result.existing ? 'warn' : result.match ? 'check' : 'user'} size={16} />
              <span>
                {result.existing === 'member' ? `${email.trim()} is already a member of this organisation.`
                  : result.existing === 'invited' ? `${email.trim()} already has an open invitation. Resend or revoke it from the Invitations tab.`
                    : !result.available ? `WorkSuite look-up unavailable: ${result.message ?? 'You can still invite by e-mail.'}`
                      : result.match ? <>WorkSuite account found: <strong>{result.user?.name || email.trim()}</strong>. They join with it when they accept.</>
                        : NO_ACCOUNT}
              </span>
            </div>
          )}
          <p className="m-0 text-xs text-muted">Someone already in this organisation, or with an open invitation, can’t be invited twice: resend or revoke their invitation instead.</p>
        </WizardSection>
      )}
      {step === 1 && (
        <WizardSection title="What may they do here?" hint="You can only give a role whose access you hold yourself. Fine-tune one person later with Allow / Deny overrides.">
          <div role="radiogroup" aria-label="Role" className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
            {assignable.map((r) => (
              <WizardChoice key={r.name} on={role === r.name} onClick={() => setRole(r.name)} title={r.label}
                text={r.description ?? `${r.permission_count ?? 0} permission${r.permission_count === 1 ? '' : 's'}${r.kind === 'custom' ? ' · custom role' : ''}`} />
            ))}
          </div>
        </WizardSection>
      )}
      {step === 2 && (
        <WizardSection title="Review">
          <dl className="m-0 grid grid-cols-[max-content_1fr] gap-x-6 gap-y-2 text-sm">
            <dt className="text-muted">E-mail</dt><dd className="m-0 font-medium">{email.trim()}</dd>
            <dt className="text-muted">Name</dt><dd className="m-0">{name.trim() || <span className="text-muted">From their account</span>}</dd>
            {account !== '—' && <><dt className="text-muted">WorkSuite account</dt><dd className="m-0">{result?.match ? `Found: ${result.user?.name ?? ''}` : 'None yet; they register through the invitation'}</dd></>}
            <dt className="text-muted">Role</dt><dd className="m-0 flex items-center gap-2">{picked?.label}{picked?.kind === 'custom' && <Badge tone="b">Custom</Badge>}</dd>
            <dt className="text-muted">Link valid for</dt><dd className="m-0">{INVITE_DAYS} days, then it expires and can be resent</dd>
          </dl>
          <p className="m-0 text-xs text-muted">Until they accept, the invitation shows under Invitations, where you can change the role, resend or revoke it.</p>
        </WizardSection>
      )}
    </WizardShell>
  )
}
