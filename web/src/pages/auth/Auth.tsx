import { useEffect, useRef, useState, type FormEvent, type ReactNode } from 'react'
import { Link, Navigate, useLocation, useNavigate } from 'react-router'
import { api, isApiError } from '../../api/client'
import { homeFor, useAuth } from '../../lib/auth'
import { passkeyError } from '../../lib/passkeys'
import { configureOneAuth, localPath, oneAuth, oneAuthToken, type OneAuthConfig } from '../../lib/worksuite'
import { unwrap } from '../../lib/format'
import { Field } from '../../components/Card'

const NO_ACCESS = 'Your WorkSuite account is signed in but has no access to CloudPanel in this organisation. Ask an administrator to add you.'

/** Which sign-in methods the API offers (GET /auth/methods). Local sign-in is the break-glass path. */
function useSignInMethods() {
  const [m, setM] = useState<{ oneauth: boolean; local_login: boolean; oneauth_client?: OneAuthConfig | null } | null>(null)
  useEffect(() => {
    let live = true
    api.get('/auth/methods').then((r) => {
      const v = unwrap<{ oneauth: boolean; local_login: boolean; oneauth_client?: OneAuthConfig | null }>(r)
      // The issuer, client and audience the browser signs in with come from the API's configuration.
      configureOneAuth(v.oneauth ? v.oneauth_client : null)
      if (live) setM(v)
    }).catch(() => { if (live) setM({ oneauth: false, local_login: true }) })
    return () => { live = false }
  }, [])
  // Offer WorkSuite sign-in only when the API accepts OneAuth tokens (ONEAUTH_ENABLED) and names its client.
  return { ready: m !== null, oneauth: !!(m?.oneauth && m.oneauth_client), local: m?.local_login ?? true }
}

function WorkSuiteButton({ label, onClick, disabled }: { label: string; onClick: () => void; disabled?: boolean }) {
  return (
    <button type="button" className="btn btn-primary min-h-11 !rounded-full shadow-md inline-flex items-center justify-center gap-2" disabled={disabled} onClick={onClick}>
      <img src="/favicon.svg" alt="" aria-hidden="true" className="h-5 w-5" />{label}
    </button>
  )
}

function AuthCard({ title, subtitle, children, footer }: { title: string; subtitle: string; children: ReactNode; footer?: ReactNode }) {
  return (
    <main className="relative min-h-screen overflow-hidden bg-bg">
      {/* Ambient gradient wash */}
      <div aria-hidden="true" className="pointer-events-none absolute inset-0">
        <div className="absolute -top-44 -right-28 h-60 w-[36rem] -rotate-[10deg] rounded-full blur-3xl opacity-70 dark:opacity-30 bg-[linear-gradient(115deg,#fff1be_28%,#ee87cb_70%,#b060ff)]" />
        <div className="absolute -bottom-52 -left-40 h-60 w-[32rem] rotate-[8deg] rounded-full blur-3xl opacity-50 dark:opacity-20 bg-[linear-gradient(115deg,#b060ff,#ee87cb_40%,#fff1be)]" />
      </div>

      <div className="relative isolate flex min-h-screen items-center justify-center p-6 lg:p-8">
        <div className="w-full max-w-md rounded-2xl bg-card shadow-xl ring-1 ring-black/5 dark:ring-white/10">
          <div className="flex flex-col gap-6 p-7 sm:p-10">
            <div className="flex items-center gap-2.5">
              <img src="/worksuite-logo-light.png" alt="WorkSuite" className="h-7 w-auto dark:hidden" />
              <img src="/worksuite-logo-dark.png" alt="WorkSuite" className="hidden h-7 w-auto dark:block" />
              <span className="rounded-md bg-n-bg px-1.5 py-0.5 text-[11px] font-bold uppercase tracking-wide text-n-fg">CloudPanel</span>
            </div>
            <div>
              <h1 className="m-0 text-xl font-semibold tracking-tight">{title}</h1>
              <p className="m-0 mt-1.5 text-sm/5 text-muted">{subtitle}</p>
            </div>
            {children}
          </div>
          {footer && (
            <div className="m-1.5 rounded-xl bg-bg py-4 text-center text-sm/5 ring-1 ring-black/5 dark:ring-white/10">
              {footer}
            </div>
          )}
        </div>
      </div>
    </main>
  )
}

export function Login() {
  const { login, loginPasskey, me } = useAuth()
  const nav = useNavigate()
  const loc = useLocation() as { state?: { from?: string } }
  const [email, setEmail] = useState('')
  const [password, setPassword] = useState('')
  const [otp, setOtp] = useState('')
  const [needOtp, setNeedOtp] = useState(false)
  const [err, setErr] = useState<string | null>(null)
  const [fields, setFields] = useState<Record<string, string>>({})
  const [busy, setBusy] = useState(false)
  const methods = useSignInMethods()
  const { signInWithWorkSuite } = useAuth()
  const auto = useRef(false)
  // With local sign-in switched off, go straight to OneAuth: apps do not show their own login page.
  useEffect(() => {
    if (!me && methods.ready && methods.oneauth && !methods.local && !auto.current) {
      auto.current = true
      // A token that the API still refused means no access here; redirecting again would loop.
      void oneAuthToken().then((t) => {
        if (t) setErr(NO_ACCESS)
        else void signInWithWorkSuite({ returnTo: loc.state?.from })
      })
    }
  }, [me, methods.ready, methods.oneauth, methods.local, signInWithWorkSuite, loc.state?.from])
  if (me) return <Navigate to={loc.state?.from ?? homeFor(me)} replace />
  const withWorkSuite = async () => {
    setBusy(true); setErr(null)
    try { await signInWithWorkSuite({ returnTo: loc.state?.from }) } catch { setErr('Could not reach WorkSuite sign-in. Try again.'); setBusy(false) }
  }
  const submit = async (e: FormEvent) => {
    e.preventDefault(); setBusy(true); setErr(null); setFields({})
    try {
      const m = await login(email, password, otp || undefined)
      nav(loc.state?.from ?? homeFor(m), { replace: true })
    } catch (ex) {
      if (isApiError(ex)) {
        if (ex.fields.otp || /otp|two-factor|mfa/i.test(ex.message)) setNeedOtp(true)
        setFields(Object.fromEntries(Object.entries(ex.fields).map(([k, v]) => [k, v[0]])))
        setErr(ex.status === 401 || ex.status === 422 ? (ex.fields.otp ? 'Enter the 6-digit code from your authenticator app.' : ex.message) : ex.message)
      } else setErr('Could not sign in. Try again.')
    } finally { setBusy(false) }
  }
  const withPasskey = async (secondFactor: boolean) => {
    setBusy(true); setErr(null)
    try {
      const m = secondFactor ? await loginPasskey(email, password) : await loginPasskey()
      nav(loc.state?.from ?? homeFor(m), { replace: true })
    } catch (ex) {
      setErr(isApiError(ex) ? ex.message : passkeyError(ex))
    } finally { setBusy(false) }
  }
  return (
    <AuthCard title="Welcome back" subtitle="Sign in with your WorkSuite account to continue." footer={<>Not a member? <Link to="/register" className="font-medium">Create an account</Link></>}>
      {methods.oneauth && <WorkSuiteButton label="Sign in with WorkSuite" disabled={busy} onClick={withWorkSuite} />}
      {methods.oneauth && methods.local && (
        <div className="flex items-center gap-3 text-xs text-muted"><span className="flex-1 border-t border-line" />or use a local break-glass account<span className="flex-1 border-t border-line" /></div>
      )}
      {!methods.local && err && <div role="alert" className="text-sm font-semibold text-danger">{err}</div>}
      {methods.local && <>
      <form onSubmit={submit} className="flex flex-col gap-4" noValidate>
        <Field label="Email" error={fields.email}><input className="input" type="email" autoComplete="email" required value={email} onChange={(e) => setEmail(e.target.value)} /></Field>
        <Field label="Password" error={fields.password}><input className="input" type="password" autoComplete="current-password" required value={password} onChange={(e) => setPassword(e.target.value)} /></Field>
        <Field label={needOtp ? 'Authentication code' : 'Authentication code (if two-factor is on)'} error={fields.otp}>
          <input className="input font-mono tracking-widest" inputMode="numeric" autoComplete="one-time-code" pattern="\d{6}" maxLength={6} value={otp} onChange={(e) => setOtp(e.target.value.replace(/\D/g, ''))} placeholder="123456" />
        </Field>
        {err && <div role="alert" className="text-sm font-semibold text-danger">{err}</div>}
        <button className="btn btn-primary min-h-11 !rounded-full shadow-md" disabled={busy}>{busy ? 'Signing in…' : 'Sign in'}</button>
        {needOtp && <button type="button" className="btn min-h-11 !rounded-full" disabled={busy} onClick={() => withPasskey(true)}>Use a passkey instead of a code</button>}
      </form>
      <div className="flex items-center gap-3 text-xs text-muted" aria-hidden="true"><span className="flex-1 border-t border-line" />or<span className="flex-1 border-t border-line" /></div>
      <button type="button" className="btn min-h-11 !rounded-full" disabled={busy} onClick={() => withPasskey(false)}>Sign in with a passkey</button>
      </>}
    </AuthCard>
  )
}

export function Register() {
  const { register, me } = useAuth()
  const nav = useNavigate()
  const [f, setF] = useState({ name: '', email: '', password: '', organization: '' })
  const [fields, setFields] = useState<Record<string, string>>({})
  const [err, setErr] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const methods = useSignInMethods()
  const { signInWithWorkSuite } = useAuth()
  if (me) return <Navigate to={homeFor(me)} replace />
  const set = (k: keyof typeof f) => (e: React.ChangeEvent<HTMLInputElement>) => setF({ ...f, [k]: e.target.value })
  const submit = async (e: FormEvent) => {
    e.preventDefault(); setBusy(true); setErr(null)
    const local: Record<string, string> = {}
    if (!f.name.trim()) local.name = 'Enter your name.'
    if (!/^\S+@\S+\.\S+$/.test(f.email)) local.email = 'Enter a valid email address.'
    if (f.password.length < 8) local.password = 'Use at least 8 characters.'
    if (!f.organization.trim()) local.organization = 'Enter your organisation or company name.'
    setFields(local)
    if (Object.keys(local).length) { setBusy(false); return }
    try {
      const m = await register(f)
      nav(homeFor(m), { replace: true })
    } catch (ex) {
      if (isApiError(ex)) { setFields(Object.fromEntries(Object.entries(ex.fields).map(([k, v]) => [k, v[0]]))); setErr(ex.message) } else setErr('Could not create the account.')
    } finally { setBusy(false) }
  }
  return (
    <AuthCard title="Create your account" subtitle="Start hosting in a few minutes." footer={<>Already have an account? <Link to="/login" className="font-medium">Sign in</Link></>}>
      {/* One WorkSuite account for every app: registration happens at OneAuth. */}
      {methods.oneauth && <WorkSuiteButton label="Create a WorkSuite account" disabled={busy} onClick={() => { setBusy(true); void signInWithWorkSuite({ register: true }).catch(() => setBusy(false)) }} />}
      {methods.oneauth && methods.local && (
        <div className="flex items-center gap-3 text-xs text-muted"><span className="flex-1 border-t border-line" />or create a local account<span className="flex-1 border-t border-line" /></div>
      )}
      {methods.local && (
      <form onSubmit={submit} className="flex flex-col gap-4" noValidate>
        <Field label="Full name" error={fields.name}><input className="input" autoComplete="name" value={f.name} onChange={set('name')} /></Field>
        <Field label="Email" error={fields.email}><input className="input" type="email" autoComplete="email" value={f.email} onChange={set('email')} /></Field>
        <Field label="Password" error={fields.password} hint="At least 8 characters"><input className="input" type="password" autoComplete="new-password" value={f.password} onChange={set('password')} /></Field>
        <Field label="Organisation" error={fields.organization}><input className="input" autoComplete="organization" value={f.organization} onChange={set('organization')} /></Field>
        {err && <div role="alert" className="text-sm font-semibold text-danger">{err}</div>}
        <button className="btn btn-primary min-h-11 !rounded-full shadow-md" disabled={busy}>{busy ? 'Creating…' : 'Create account'}</button>
      </form>
      )}
    </AuthCard>
  )
}

/** OneAuth redirect URI (/auth/callback): completes the code + PKCE exchange, then continues where the user was going. */
export function AuthCallback() {
  const { refresh } = useAuth()
  const nav = useNavigate()
  const [err, setErr] = useState<string | null>(null)
  const ran = useRef(false)
  useEffect(() => {
    if (ran.current) return
    ran.current = true
    const a = oneAuth()
    if (!a) { setErr('WorkSuite sign-in is not available on this page.'); return }
    a.handleRedirectCallback()
      .then(async ({ returnTo }) => {
        const m = await refresh()
        if (!m) { setErr(NO_ACCESS); return }
        nav(localPath(returnTo, homeFor(m)), { replace: true })
      })
      .catch((e: Error) => setErr(e.message || 'Sign-in did not complete.'))
  }, [refresh, nav])
  return (
    <AuthCard title={err ? 'Sign-in did not complete' : 'Signing you in…'} subtitle={err ?? 'Finishing WorkSuite sign-in.'}>
      {err && <Link to="/login" className="btn btn-primary min-h-11 !rounded-full justify-center">Back to sign in</Link>}
    </AuthCard>
  )
}
