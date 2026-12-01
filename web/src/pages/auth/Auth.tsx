import { useDocumentTitle } from '../../lib/useDocumentTitle'
import { useEffect, useRef, useState, type FormEvent, type ReactNode } from 'react'
import { Link, Navigate, useLocation, useNavigate, useParams, useSearchParams } from 'react-router'
import { api, isApiError } from '../../api/client'
import { homeFor, useAuth } from '../../lib/auth'
import { passkeyAssertion, passkeyError } from '../../lib/passkeys'
import { claimSilentAttempt, rememberNext, safeNext, takeLauncherNext, takeNext, WSC_NOTICES } from '../../lib/wscAuto'
import { useTheme } from '../../lib/theme'
import { Alert, AuthBrandPanel, AuthCard as KitCard, Button, DEFAULT_LEGAL, AuthFooter, Divider, Field, PasswordField, Small, WorkSuiteLogo, linkCls, type BrandPanelCopy } from '../../auth-kit'
import { SecondFactorInput, secondFactorReady } from '../../components/TwoFactorSetup'
import { Captcha, type CaptchaConfig, type CaptchaHandle } from '../../components/Captcha'

type Side = 'login' | 'signup' | 'forgot' | 'reset' | 'invite' | 'verify'
const SIDES: Record<Side, [string, string, string, [string, string][]]> = {
  login: ['Welcome back', 'Your apps, sites and servers in one place', 'Deploy from Git, manage domains and email, and watch every site from one dashboard.', [['24/7', 'monitoring'], ['Free', 'SSL on every site'], ['2FA', 'and passkeys']]],
  signup: ['Get started', 'Host your apps in minutes', 'Free HTTPS, backups and a WordPress toolkit on every plan.', [['2 min', 'to first deploy'], ['Free', 'SSL'], ['0', 'setup fees']]],
  forgot: ['Account recovery', 'We’ll get you back in', 'Reset links expire after 60 minutes and can be used once.', [['60 min', 'link expiry'], ['1', 'use per link'], ['24/7', 'support']]],
  reset: ['Account recovery', 'Choose a new password', 'Every device is signed out once you change it, so only you get back in.', [['10+', 'characters'], ['All', 'devices signed out'], ['1', 'use per link']]],
  invite: ['Invitation', 'Join your team', 'Accept the invitation to start working with your organisation.', [['14 d', 'link valid'], ['2FA', 'recommended'], ['1', 'use per link']]],
  verify: ['Almost there', 'Confirm your email', 'We use it for sign-in, alerts and invoices.', [['1', 'click'], ['Secure', 'link'], ['24/7', 'support']]],
}

/** The brand panel's copy for each screen: eyebrow, headline, body, and short live facts. */
function panelFor(side: Side, host?: string): BrandPanelCopy {
  const [eyebrow, headline, body, stats] = SIDES[side]
  return { eyebrow, headline, body, points: stats.map(([v, k]) => `${v} ${k}`), host }
}

/**
 * The unified WorkSuite auth frame (F3, worksuite-cloud docs/UNIFIED-AUTH-AUDIT.md), drawn with the vendored auth kit
 * (src/auth-kit) so CloudPanel's sign-in looks like the WorkSuite ID pages: the navy brand panel from lg up,
 * the kit card, and the legal footer. The theme is the panel's own (`dmp.theme`, the header's toggle); `data-theme`
 * mirrors it for the kit's tokens and is removed when the page closes.
 */
function AuthCard({ title, subtitle, children, footer, side = 'login' }: { title: string; subtitle: string; children: ReactNode; footer?: ReactNode; side?: Side }) {
  useDocumentTitle(title)
  const { theme, toggle } = useTheme()
  const [host, setHost] = useState<string | undefined>(undefined)
  useEffect(() => setHost(window.location.host), [])
  useEffect(() => { document.documentElement.setAttribute('data-theme', theme) }, [theme])
  useEffect(() => () => document.documentElement.removeAttribute('data-theme'), [])
  const dark = theme === 'dark'
  return (
    <div className="ws-auth flex min-h-[100dvh] flex-col">
      <div className="flex flex-1">
        <div className="hidden w-[46%] max-w-[700px] shrink-0 lg:flex">
          <AuthBrandPanel copy={panelFor(side, host)} homeHref="https://worksuitecloud.com/" />
        </div>
        <div className="flex min-w-0 flex-1 flex-col px-4 py-4 sm:px-8 sm:py-6">
          <header className="flex h-10 shrink-0 items-center justify-between gap-3">
            <a href="https://worksuitecloud.com/" aria-label="WorkSuite home" className="rounded-md lg:invisible"><WorkSuiteLogo /></a>
            <button
              type="button"
              onClick={toggle}
              aria-label={dark ? 'Switch to light mode' : 'Switch to dark mode'}
              title={dark ? 'Light mode' : 'Dark mode'}
              className="grid size-9 place-items-center rounded-[10px] border border-[var(--p-line)] bg-[var(--p-surface)] text-[var(--p-text)] transition-colors hover:bg-[var(--p-raised)]"
            >
              <svg viewBox="0 0 24 24" className="size-[18px]" fill="none" stroke="currentColor" strokeWidth="1.9" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                {dark ? <><circle cx="12" cy="12" r="4" /><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4" /></> : <path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8Z" />}
              </svg>
            </button>
          </header>
          <main className="mx-auto flex w-full max-w-[468px] flex-1 flex-col">
            <div className="flex flex-1 flex-col pb-8 pt-6 sm:pb-[8vh] sm:pt-[5vh]">
              <div className="my-auto w-full">
                <KitCard>
                  <div className="flex flex-col gap-4">
                    <div className="mb-1">
                      <h1 className="m-0 text-[26px] font-bold leading-[1.2] tracking-[-0.025em] sm:text-[28px]">{title}</h1>
                      {subtitle && <p className="m-0 mt-2 text-[14px] leading-relaxed text-[var(--p-muted)]">{subtitle}</p>}
                    </div>
                    {children}
                    {footer && <p className="m-0 mt-1 text-center text-sm text-[var(--p-muted)]">{footer}</p>}
                  </div>
                </KitCard>
              </div>
            </div>
            <AuthFooter links={DEFAULT_LEGAL} />
          </main>
        </div>
      </div>
    </div>
  )
}

/** Sign in with WorkSuite (OneAuth, docs/oneauth.md): offered, and the policy the page follows. */
export type OneAuthConfig = { enabled: boolean; policy: string; label?: string }
type AuthConfig = { captcha: CaptchaConfig; sso: { key: string; label: string }[]; wsc_policy?: string; oneauth?: OneAuthConfig }
function useAuthConfig(): AuthConfig {
  const [c, setC] = useState<AuthConfig>({ captcha: null, sso: [] })
  useEffect(() => {
    api.get<{ data: AuthConfig }>('/auth/config').then((r) => r?.data && setC({
      captcha: r.data.captcha ?? null, sso: Array.isArray(r.data.sso) ? r.data.sso : [], wsc_policy: typeof r.data.wsc_policy === 'string' ? r.data.wsc_policy : undefined,
      oneauth: r.data.oneauth && typeof r.data.oneauth === 'object' && r.data.oneauth.enabled === true ? { enabled: true, policy: String(r.data.oneauth.policy ?? 'oneauth_optional') } : undefined,
    })).catch(() => {})
  }, [])
  return c
}

/** Sign in with WorkSuite: under oneauth_preferred / oneauth_required the page leads with it (not with ?local=1). */
export function leadsWithOneAuth(cfg: Pick<AuthConfig, 'oneauth'>, params: URLSearchParams): boolean {
  return !!cfg.oneauth?.enabled && (cfg.oneauth.policy === 'oneauth_preferred' || cfg.oneauth.policy === 'oneauth_required') && params.get('local') !== '1'
}

/** Sign-in page notices after Sign in with WorkSuite (`?oneauth=`). */
export const ONEAUTH_NOTICES: Record<string, string> = {
  no_access: "You don't have access to CloudPanel with this WorkSuite account. Ask your organisation's owner for an invitation, or sign in with your password.",
  denied: 'Sign in with WorkSuite was cancelled.',
  unavailable: 'WorkSuite sign-in is not available right now. Try again, or sign in with your password.',
}

/** The "Sign in with WorkSuite" button: asks the API for OneAuth's address (which binds the flow to this browser) and goes there. */
export function OneAuthButton({ busy, primary, next }: { busy?: boolean; primary?: boolean; next?: string | null }) {
  const [params] = useSearchParams()
  const [err, setErr] = useState<string | null>(ONEAUTH_NOTICES[params.get('oneauth') ?? ''] ?? null)
  const [going, setGoing] = useState(false)
  const go = async () => {
    setErr(null); setGoing(true)
    rememberNext(next ?? null)
    try { const r = await api.get<{ data: { url: string } }>('/auth/oneauth/start'); window.location.assign(r.data.url) }
    catch (e) { setGoing(false); setErr(isApiError(e) ? e.message : ONEAUTH_NOTICES.unavailable) }
  }
  return (
    <div className="flex flex-col gap-2">
      <button type="button" className={ssoBtn(primary)} disabled={busy || going} onClick={go}><WorkSuiteMark />Sign in with WorkSuite</button>
      {err && <Alert tone="error">{err}</Alert>}
    </div>
  )
}

/** SSO Phase B: under oneauth_preferred / oneauth_required the page leads with WorkSuite Cloud and the password form waits behind a link. */
export function leadsWithWsc(cfg: Pick<AuthConfig, 'sso' | 'wsc_policy'>, params: URLSearchParams): boolean {
  return (cfg.wsc_policy === 'oneauth_preferred' || cfg.wsc_policy === 'oneauth_required') && cfg.sso.some((s) => s.key === 'wsc') && params.get('local') !== '1'
}

/** One wording for the WorkSuite ID button on every WorkSuite sign-in page (owner, 2026-11-29). */
const SSO_LABEL: Record<string, string> = { wsc: 'Continue with WorkSuite ID' }
const SSO_LOGO: Record<string, [string, string]> = { google_login: ['google', '4285F4'], github_login: ['github', '181717'], microsoft_login: ['', ''], oidc: ['openid', 'F78C40'] }

/** SVC-7: "Continue with …" buttons for the sign-in apps staff set up. */
function SsoButtons({ sso, busy, next, primary, oneauth }: { sso: AuthConfig['sso']; busy: boolean; next?: string | null; primary?: boolean; oneauth?: boolean }) {
  const [params] = useSearchParams()
  const notice = WSC_NOTICES[params.get('wsc') ?? ''] ?? null
  const [err, setErr] = useState<string | null>(notice)
  const go = async (key: string, silent = false) => {
    setErr(null)
    if (key === 'wsc') rememberNext(next ?? null)
    try { const r = await api.get<{ data: { url: string } }>(`/auth/sso/${key}${silent ? '?prompt=none' : ''}`); window.location.assign(r.data.url) } catch (e) { setErr(isApiError(e) ? e.message : 'That sign-in option is not available.') }
  }
  // Staff SSO auto sign-in: with WorkSuite Cloud set up, the page tries a silent sign-in once per tab
  // (the launcher's ?sso=1 included), never after an explicit sign-out or with ?local=1.
  const tried = useRef(false)
  const wsc = sso.some((s) => s.key === 'wsc')
  useEffect(() => {
    if (tried.current || !wsc || notice) return
    tried.current = true
    if (claimSilentAttempt(params)) go('wsc', true)
  }, [wsc]) // eslint-disable-line react-hooks/exhaustive-deps
  if (!sso.length) return null
  return (
    <div className="flex flex-col gap-2">
      <div className="grid gap-2.5">
        {sso.map((s) => {
          const l = SSO_LOGO[s.key]
          return (
            <button key={s.key} type="button" className={ssoBtn(s.key === 'wsc' && primary)} disabled={busy} onClick={() => go(s.key)}>
              {l?.[0] ? <span aria-hidden="true" className="w-4 h-4" style={{ background: `#${l[1]}`, WebkitMask: `url(/service-icons/${l[0]}.svg) center/contain no-repeat`, mask: `url(/service-icons/${l[0]}.svg) center/contain no-repeat` }} />
                : s.key === 'wsc' ? <WorkSuiteMark />
                : <span aria-hidden="true" className="grid grid-cols-2 gap-px w-4 h-4"><i className="bg-[#F25022]" /><i className="bg-[#7FBA00]" /><i className="bg-[#00A4EF]" /><i className="bg-[#FFB900]" /></span>}
              {s.key === 'wsc' && oneauth ? 'WorkSuite Cloud staff sign-in' : SSO_LABEL[s.key] ?? s.label}
            </button>
          )
        })}
      </div>
      {err && <Alert tone="error">{err}</Alert>}
    </div>
  )
}

/** The kit's button look for provider buttons: outline, or primary for WorkSuite ID when the page leads with it. */
const ssoBtn = (primary?: boolean) =>
  `inline-flex h-12 w-full items-center justify-center gap-2 rounded-[10px] px-4 text-[15px] font-semibold transition-colors disabled:cursor-not-allowed disabled:opacity-60 ${primary
    ? 'bg-[var(--p-primary)] text-white hover:bg-[var(--p-primary-hover)]'
    : 'border border-[var(--ws-auth-input-line)] bg-[var(--p-surface)] text-[var(--p-text)] hover:bg-[var(--p-raised)]'}`

/** The WorkSuite mark's blocks, small, for the WorkSuite ID button. */
function WorkSuiteMark() {
  return (
    <svg viewBox="0 0 30 30" className="h-4 w-4 shrink-0" aria-hidden="true">
      <rect x="10" y="0" width="10" height="10" fill="#0a6cff" />
      <rect x="20" y="0" width="10" height="10" fill="#00daf2" />
      <rect x="0" y="10" width="10" height="10" fill="#0a6cff" />
      <rect x="10" y="10" width="10" height="10" fill="#001842" />
      <rect x="20" y="10" width="10" height="10" fill="#0a6cff" />
      <rect x="0" y="20" width="10" height="10" fill="#00daf2" />
      <rect x="10" y="20" width="10" height="10" fill="#0a6cff" />
    </svg>
  )
}

/** SVC-7: the provider sends the browser back here with ?code&state. */
export function SsoCallback() {
  const { acceptToken } = useAuth()
  const nav = useNavigate()
  const [params] = useSearchParams()
  const [err, setErr] = useState<string | null>(null)
  const [ticket, setTicket] = useState<string | null>(null)
  const [otp, setOtp] = useState('')
  const once = useRef(false)
  const finish = async (body: Record<string, string>) => {
    setErr(null)
    try { const m = await acceptToken(await api.post('/auth/sso/callback', body, { retries: 0 })); nav(takeLauncherNext() ?? takeNext() ?? homeFor(m), { replace: true }) }
    catch (e) {
      if (isApiError(e) && e.extra.ticket) { setTicket(String(e.extra.ticket)); if (body.otp) setErr(e.message) }
      else setErr(isApiError(e) ? e.message : 'The sign-in did not complete.')
    }
  }
  useEffect(() => {
    if (once.current) return
    once.current = true
    const code = params.get('code'), state = params.get('state'), denied = params.get('error')
    // Staff SSO: a silent WorkSuite Cloud attempt with no session falls back to the sign-in page.
    if (denied === 'login_required' || denied === 'interaction_required' || denied === 'consent_required') { nav('/login', { replace: true }); return }
    // No grant for CloudPanel in Cloud Admin: back to the normal sign-in page with a short message.
    if (denied === 'access_denied') { nav('/login?wsc=denied', { replace: true }); return }
    if (denied || !code || !state) { setErr(denied === 'access_denied' ? 'Sign-in was cancelled.' : 'The sign-in link is incomplete.'); return }
    finish({ code, state })
  }, []) // eslint-disable-line react-hooks/exhaustive-deps
  return (
    <AuthCard title={ticket ? 'Two-step verification' : err ? 'Sign-in did not complete' : 'Signing you in…'} subtitle={ticket ? 'Enter the 6-digit code from your authenticator app.' : ''} footer={<Link to="/login" className={linkCls}>Back to sign in</Link>}>
      {err && <Alert tone="error">{err}</Alert>}
      {ticket && (
        <form className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); finish({ ticket, otp }) }}>
          <SecondFactorInput value={otp} onChange={setOtp} onComplete={(v) => finish({ ticket, otp: v })} />
          <Button disabled={!secondFactorReady(otp)}>Verify and sign in</Button>
        </form>
      )}
      {!err && !ticket && <p className="m-0 text-sm text-[var(--p-muted)]">One moment while we finish signing you in.</p>}
    </AuthCard>
  )
}

type OneAuthStep = { kind: 'busy' } | { kind: 'error'; message: string } | { kind: 'mfa'; ticket: string; passkey: boolean }
  | { kind: 'link'; pending: string; email: string; mfa: boolean; passkey: boolean }

/**
 * Sign in with WorkSuite: OneAuth sends the browser back here with ?code&state(&iss). The API signs in, asks for the
 * panel's own second step, asks for the current password or a passkey once to link an existing account, or (for a
 * link started on the account page) links and sends the person back there.
 */
export function OneAuthCallback() {
  const { acceptToken } = useAuth()
  const nav = useNavigate()
  const [params] = useSearchParams()
  const [step, setStep] = useState<OneAuthStep>({ kind: 'busy' })
  const [otp, setOtp] = useState('')
  const [password, setPassword] = useState('')
  const [err, setErr] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const once = useRef(false)
  const signedIn = async (res: unknown) => { const m = await acceptToken(res); nav(takeNext() ?? homeFor(m), { replace: true }) }
  const failed = (e: unknown, fallback: string) => {
    if (isApiError(e) && String(e.code) === 'oneauth_no_access') { nav('/login?oneauth=no_access', { replace: true }); return true }
    if (isApiError(e) && e.extra.link_required) {
      setStep({ kind: 'link', pending: String(e.extra.pending), email: String(e.extra.email ?? ''), mfa: !!e.extra.mfa_required, passkey: !!e.extra.passkey_available }); return true
    }
    if (isApiError(e) && e.extra.ticket) { setStep({ kind: 'mfa', ticket: String(e.extra.ticket), passkey: !!e.extra.passkey_available }); return true }
    setStep({ kind: 'error', message: isApiError(e) ? e.message : fallback }); return false
  }
  useEffect(() => {
    if (once.current) return
    once.current = true
    const code = params.get('code'), state = params.get('state'), denied = params.get('error'), iss = params.get('iss')
    if (denied === 'access_denied') { nav('/login?oneauth=denied', { replace: true }); return }
    if (denied === 'login_required' || denied === 'interaction_required' || denied === 'consent_required') { nav('/login', { replace: true }); return }
    if (denied || !code || !state) { setStep({ kind: 'error', message: 'The sign-in link is incomplete.' }); return }
    api.post<{ data: { token?: string; linked?: unknown; return_to?: string | null } }>('/auth/oneauth/callback', { code, state, ...(iss ? { iss } : {}) }, { retries: 0 })
      .then((r) => {
        if (r?.data?.linked) { nav(`${r.data.return_to || '/'}?oneauth=linked`, { replace: true }); return }
        return signedIn(r)
      })
      .catch((e) => failed(e, 'The sign-in did not complete.'))
  }, []) // eslint-disable-line react-hooks/exhaustive-deps
  const send = async (path: string, body: Record<string, unknown>, wrongCode: string) => {
    setBusy(true); setErr(null)
    try { await signedIn(await api.post(path, body, { retries: 0 })) }
    catch (e) {
      if (isApiError(e) && (e.status === 401 || e.status === 422)) setErr(e.fields.password ? e.message : e.extra.mfa_required && !otp ? 'Enter the 6-digit code from your authenticator app.' : e.fields.otp ? wrongCode : e.message)
      else failed(e, 'The sign-in did not complete.')
    } finally { setBusy(false) }
  }
  const withPasskey = async (path: string, body: Record<string, unknown>) => {
    setErr(null)
    try { const passkey = await passkeyAssertion(); await send(path, { ...body, passkey }, '') } catch (e) { setErr(isApiError(e) ? e.message : passkeyError(e)) }
  }
  const back = <Link to="/login" className={linkCls}>Back to sign in</Link>
  if (step.kind === 'mfa') {
    return (
      <AuthCard title="Two-step verification" subtitle="Enter the 6-digit code from your authenticator app, or a recovery code." footer={back}>
        {err && <Alert tone="error">{err}</Alert>}
        <form className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); send('/auth/oneauth/second-factor', { ticket: step.ticket, otp }, 'The two-factor code is incorrect.') }}>
          <SecondFactorInput value={otp} onChange={setOtp} />
          <Button busy={busy} disabled={!secondFactorReady(otp)}>Verify and sign in</Button>
          {step.passkey && <Button type="button" tone="outline" disabled={busy} onClick={() => withPasskey('/auth/oneauth/second-factor', { ticket: step.ticket })}>Use a passkey instead</Button>}
        </form>
      </AuthCard>
    )
  }
  if (step.kind === 'link') {
    const body = { pending: step.pending }
    return (
      <AuthCard title="Link your WorkSuite account" subtitle={`Confirm it is you once: enter the current password of the CloudPanel account for ${step.email}. From then on, Sign in with WorkSuite opens it.`} footer={back}>
        {err && <Alert tone="error">{err}</Alert>}
        <form className="flex flex-col gap-4" noValidate onSubmit={(e) => { e.preventDefault(); send('/auth/oneauth/confirm-link', { ...body, password, ...(otp ? { otp } : {}) }, 'The two-factor code is incorrect.') }}>
          <input type="email" className="sr-only" tabIndex={-1} aria-hidden="true" autoComplete="username" value={step.email} readOnly />
          <PasswordField id="oneauth-link-pw" label="Current CloudPanel password" autoComplete="current-password" value={password} onChange={setPassword} />
          {step.mfa && (
            <div className="flex flex-col gap-2">
              <span className="text-[13.5px] font-semibold">Two-step verification</span>
              <SecondFactorInput value={otp} onChange={setOtp} />
            </div>
          )}
          <Button busy={busy} disabled={!password || (step.mfa && !secondFactorReady(otp))}>Link and sign in</Button>
        </form>
        {step.passkey && <><Divider /><button type="button" className={ssoBtn()} disabled={busy} onClick={() => withPasskey('/auth/oneauth/confirm-link', body)}>Confirm with a passkey</button></>}
      </AuthCard>
    )
  }
  return (
    <AuthCard title={step.kind === 'error' ? 'Sign-in did not complete' : 'Signing you in…'} subtitle="" footer={back}>
      {step.kind === 'error' ? <Alert tone="error">{step.message}</Alert> : <p className="m-0 text-sm text-[var(--p-muted)]">One moment while we finish signing you in with WorkSuite.</p>}
    </AuthCard>
  )
}

export function Login() {
  const { login, loginPasskey, me } = useAuth()
  const nav = useNavigate()
  const loc = useLocation() as { state?: { from?: string; reset?: boolean } }
  const [email, setEmail] = useState('')
  const [password, setPassword] = useState('')
  const [otp, setOtp] = useState('')
  const [needOtp, setNeedOtp] = useState(false)
  const [err, setErr] = useState<string | null>(null)
  const [fields, setFields] = useState<Record<string, string>>({})
  const [busy, setBusy] = useState(false)
  const cfg = useAuthConfig()
  const captcha = useRef<CaptchaHandle>(null)
  const [query] = useSearchParams()
  const [usePassword, setUsePassword] = useState(false)
  const next = safeNext(loc.state?.from) ?? safeNext(query.get('next'))
  if (me) return <Navigate to={next ?? homeFor(me)} replace />
  const submit = async (e: FormEvent) => {
    e.preventDefault(); setBusy(true); setErr(null); setFields({})
    try {
      const m = await login(email, password, otp || undefined, otp ? null : await captcha.current?.token())
      nav(next ?? homeFor(m), { replace: true })
    } catch (ex) {
      if (isApiError(ex)) {
        if (ex.fields.otp || /otp|two-factor|mfa/i.test(ex.message)) setNeedOtp(true)
        setFields(Object.fromEntries(Object.entries(ex.fields).map(([k, v]) => [k, v[0]])))
        setErr(ex.status === 401 || ex.status === 422 ? (ex.fields.otp ? (otp ? 'That code did not work. Try the current code, or a recovery code you have not used.' : 'Enter the 6-digit code from your authenticator app.') : ex.message) : ex.message)
      } else setErr('Could not sign in. Try again.')
      captcha.current?.reset()
    } finally { setBusy(false) }
  }
  const withPasskey = async (secondFactor: boolean) => {
    setBusy(true); setErr(null)
    try {
      const m = secondFactor ? await loginPasskey(email, password) : await loginPasskey()
      nav(next ?? homeFor(m), { replace: true })
    } catch (ex) {
      setErr(isApiError(ex) ? ex.message : passkeyError(ex))
    } finally { setBusy(false) }
  }
  // F3: under oneauth_required only the break-glass sign-in is local, so Register and Forgot are not offered here
  // (the routes and the API are unchanged; the policy is enforced server-side as before).
  const oneauth = !!cfg.oneauth?.enabled
  const required = (cfg.wsc_policy === 'oneauth_required' && cfg.sso.some((s) => s.key === 'wsc')) || (oneauth && cfg.oneauth?.policy === 'oneauth_required')
  const footer = required ? undefined : <>New here? <Link to="/register" className={linkCls}>Create an account</Link></>
  const leadOneAuth = leadsWithOneAuth(cfg, query)
  if ((leadsWithWsc(cfg, query) || leadOneAuth) && !usePassword) {
    return (
      <AuthCard title="Sign in to WorkSuite Cloud" subtitle="Manage your apps, domains, email and servers." footer={footer}>
        {oneauth && <OneAuthButton busy={busy} next={next} primary={leadOneAuth} />}
        <SsoButtons sso={cfg.sso} busy={busy} next={next} primary={!leadOneAuth} oneauth={oneauth} />
        <button type="button" className={`min-h-11 text-center text-sm ${linkCls}`} onClick={() => setUsePassword(true)}>{required ? 'Administrator sign-in' : 'Use a password instead'}</button>
        <Small><span className="block text-center">Protected by rate limiting. Sign-ins are logged.</span></Small>
      </AuthCard>
    )
  }
  return (
    <AuthCard title="Sign in to WorkSuite Cloud" subtitle="Manage your apps, domains, email and servers." footer={footer}>
      {loc.state?.reset && <Alert tone="ok">Your password is changed. Sign in with the new one.</Alert>}
      <form onSubmit={submit} className="flex flex-col gap-4" noValidate>
        {err && <Alert tone="error">{err}</Alert>}
        <Field id="login-email" label="Email" error={fields.email} type="email" autoComplete="email" required value={email} onChange={(e) => setEmail(e.target.value)} />
        <PasswordField
          id="login-pw"
          label="Password"
          autoComplete="current-password"
          value={password}
          onChange={setPassword}
          error={fields.password}
          aside={required ? undefined : <Link to="/forgot-password" className={linkCls}>Forgot password?</Link>}
        />
        {needOtp && (
          <div className="flex flex-col gap-2">
            <span className="text-[13.5px] font-semibold">Two-step verification</span>
            <span className="-mt-1 text-[13px] text-[var(--p-muted)]">Enter the 6-digit code from your authenticator app.</span>
            <SecondFactorInput value={otp} onChange={setOtp} invalid={!!fields.otp} />
          </div>
        )}
        {!needOtp && <Captcha ref={captcha} config={cfg.captcha} action="login" />}
        {fields.captcha && <span className="-mt-2 text-xs text-[var(--p-danger)]">{fields.captcha}</span>}
        <Button busy={busy} disabled={needOtp && !secondFactorReady(otp)}>{busy ? 'Signing in…' : needOtp ? 'Verify and sign in' : 'Sign in'}</Button>
        {needOtp && <Button type="button" tone="outline" disabled={busy} onClick={() => withPasskey(true)}>Use a passkey instead of a code</Button>}
      </form>
      <Divider />
      {oneauth && <OneAuthButton busy={busy} next={next} />}
      <SsoButtons sso={cfg.sso} busy={busy} next={next} oneauth={oneauth} />
      <button type="button" className={ssoBtn()} disabled={busy} onClick={() => withPasskey(false)}>Sign in with a passkey</button>
      <Small><span className="block text-center">Protected by rate limiting. Sign-ins are logged.</span></Small>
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
  const regCfg = useAuthConfig()
  const regCaptcha = useRef<CaptchaHandle>(null)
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
      const m = await register({ ...f, captcha: await regCaptcha.current?.token() })
      nav(homeFor(m), { replace: true })
    } catch (ex) {
      if (isApiError(ex)) { setFields(Object.fromEntries(Object.entries(ex.fields).map(([k, v]) => [k, v[0]]))); setErr(ex.message) } else setErr('Could not create the account.')
    } finally { setBusy(false) }
  }
  return (
    <AuthCard side="signup" title="Create your account" subtitle="Start hosting in a few minutes." footer={<>Already have an account? <Link to="/login" className={linkCls}>Sign in</Link></>}>
      <form onSubmit={submit} className="flex flex-col gap-4" noValidate>
        <Field id="reg-name" label="Full name" error={fields.name} autoComplete="name" value={f.name} onChange={set('name')} />
        <Field id="reg-email" label="Email" error={fields.email} type="email" autoComplete="email" value={f.email} onChange={set('email')} />
        <PasswordField id="reg-password" label="Password" error={fields.password} hint="At least 8 characters" meter autoComplete="new-password" value={f.password} onChange={(v) => setF({ ...f, password: v })} />
        <Field id="reg-org" label="Organisation" error={fields.organization} autoComplete="organization" value={f.organization} onChange={set('organization')} />
        {err && <Alert tone="error">{err}</Alert>}
        <Captcha ref={regCaptcha} config={regCfg.captcha} action="signup" />
        {fields.captcha && <span className="-mt-2 text-xs text-[var(--p-danger)]">{fields.captcha}</span>}
        <Button busy={busy}>{busy ? 'Creating…' : 'Create account'}</Button>
      </form>
    </AuthCard>
  )
}

export function ForgotPassword() {
  const [email, setEmail] = useState('')
  const [sent, setSent] = useState(false)
  const [err, setErr] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const fgCfg = useAuthConfig()
  const fgCaptcha = useRef<CaptchaHandle>(null)
  const submit = async (e: FormEvent) => {
    e.preventDefault(); setBusy(true); setErr(null)
    try { await api.post('/auth/forgot-password', { email: email.trim(), captcha: await fgCaptcha.current?.token() }); setSent(true) } catch (ex) { setErr(isApiError(ex) ? ex.message : 'Could not send the link. Try again.') } finally { setBusy(false) }
  }
  return (
    <AuthCard side="forgot" title="Forgot your password?" subtitle="We'll email you a link to choose a new one." footer={<>Remembered it? <Link to="/login" className={linkCls}>Sign in</Link></>}>
      {sent
        ? <Alert tone="ok">If an account uses <strong>{email}</strong>, a reset link is on its way. It works for an hour.</Alert>
        : <form onSubmit={submit} className="flex flex-col gap-4" noValidate>
          <Field id="forgot-email" label="Email" type="email" autoComplete="email" required value={email} onChange={(e) => setEmail(e.target.value)} />
          <Captcha ref={fgCaptcha} config={fgCfg.captcha} action="forgot" />
          {err && <Alert tone="error">{err}</Alert>}
          <Button busy={busy} disabled={!/^\S+@\S+\.\S+$/.test(email)}>{busy ? 'Sending…' : 'Send reset link'}</Button>
        </form>}
    </AuthCard>
  )
}

export function ResetPassword() {
  const [params] = useSearchParams()
  const nav = useNavigate()
  const [password, setPassword] = useState('')
  const [confirm, setConfirm] = useState('')
  const [err, setErr] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const email = params.get('email') ?? ''
  const token = params.get('token') ?? ''
  const mismatch = confirm.length > 0 && confirm !== password
  const submit = async (e: FormEvent) => {
    e.preventDefault(); setBusy(true); setErr(null)
    try {
      await api.post('/auth/reset-password', { email, token, password })
      nav('/login', { replace: true, state: { reset: true } })
    } catch (ex) { setErr(isApiError(ex) ? (ex.field('token') ?? ex.field('password') ?? ex.message) : 'Could not reset the password.') } finally { setBusy(false) }
  }
  return (
    <AuthCard side="reset" title="Choose a new password" subtitle={email ? `For ${email}. Every device is signed out afterwards.` : 'This link is missing its details.'} footer={<><Link to="/forgot-password" className={linkCls}>Send a new link</Link></>}>
      <form onSubmit={submit} className="flex flex-col gap-4" noValidate>
        <PasswordField id="reset-password" label="New password" hint="At least 8 characters" meter autoComplete="new-password" value={password} onChange={setPassword} />
        <PasswordField id="reset-confirm" label="Repeat it" error={mismatch ? 'The passwords do not match.' : undefined} autoComplete="new-password" value={confirm} onChange={setConfirm} />
        {err && <Alert tone="error">{err}</Alert>}
        <Button busy={busy} disabled={!email || !token || password.length < 8 || confirm !== password}>{busy ? 'Saving…' : 'Set new password'}</Button>
      </form>
    </AuthCard>
  )
}

/** The link in an invitation email: set a name and password (new people), or just join (existing accounts). */
export function InviteAccept() {
  const { token = '' } = useParams()
  const nav = useNavigate()
  const [info, setInfo] = useState<{ email: string; name: string; organization: string; role: string; has_account: boolean } | null>(null)
  const [bad, setBad] = useState<string | null>(null)
  const [name, setName] = useState('')
  const [password, setPassword] = useState('')
  const [confirm, setConfirm] = useState('')
  const [err, setErr] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  useEffect(() => {
    api.get<{ data: { email: string; name: string; organization: string; role: string; has_account: boolean } }>(`/auth/invite/${encodeURIComponent(token)}`)
      .then((r) => { setInfo(r.data); setName(r.data.name ?? '') })
      .catch((ex) => setBad(isApiError(ex) ? (ex.field('token') ?? ex.message) : 'This invitation could not be opened.'))
  }, [token])
  const mismatch = confirm.length > 0 && confirm !== password
  const submit = async (e: FormEvent) => {
    e.preventDefault(); setBusy(true); setErr(null)
    try {
      await api.post(`/auth/invite/${encodeURIComponent(token)}`, info?.has_account ? {} : { name, password, password_confirmation: confirm })
      nav('/login', { replace: true, state: { email: info?.email } })
    } catch (ex) { setErr(isApiError(ex) ? (ex.field('password') ?? ex.field('name') ?? ex.field('token') ?? ex.message) : 'Could not accept the invitation.') } finally { setBusy(false) }
  }
  if (bad) return <AuthCard side="invite" title="Invitation" subtitle={bad} footer={<Link to="/login" className={linkCls}>Go to sign in</Link>}>{null}</AuthCard>
  if (!info) return <AuthCard side="invite" title="Invitation" subtitle="Opening your invitation…">{null}</AuthCard>
  return (
    <AuthCard side="invite" title={`Join ${info.organization}`} subtitle={`You were invited as ${info.role.replace(/_/g, ' ')} with ${info.email}.`}>
      <form onSubmit={submit} className="flex flex-col gap-4" noValidate>
        {info.has_account ? <p className="m-0 text-sm">You already have an account. Accept, then sign in with your usual password.</p> : <>
          <Field id="invite-name" label="Your name" autoComplete="name" value={name} onChange={(e) => setName(e.target.value)} />
          <input type="email" className="sr-only" tabIndex={-1} aria-hidden="true" autoComplete="username" value={info.email} readOnly />
          <PasswordField id="invite-password" label="Choose a password" hint="At least 10 characters" meter autoComplete="new-password" value={password} onChange={setPassword} />
          <PasswordField id="invite-confirm" label="Repeat it" error={mismatch ? 'The passwords do not match.' : undefined} autoComplete="new-password" value={confirm} onChange={setConfirm} />
        </>}
        {err && <Alert tone="error">{err}</Alert>}
        <Button busy={busy} disabled={!info.has_account && (!name.trim() || password.length < 10 || confirm !== password)}>{busy ? 'Saving…' : 'Accept invitation'}</Button>
      </form>
    </AuthCard>
  )
}

export function VerifyEmail() {
  const [params] = useSearchParams()
  const [state, setState] = useState<{ ok: boolean | null; message: string }>({ ok: null, message: 'Confirming…' })
  const once = useRef(false)
  useEffect(() => {
    if (once.current) return
    once.current = true
    api.post<{ data: { email: string } }>('/auth/verify-email', { id: params.get('id') ?? '', token: params.get('token') ?? '' })
      .then((r) => setState({ ok: true, message: `${r.data.email} is confirmed. Thank you.` }))
      .catch((ex) => setState({ ok: false, message: isApiError(ex) ? (ex.field('token') ?? ex.message) : 'Could not confirm the address.' }))
  }, [params])
  return (
    <AuthCard side="verify" title="Confirm your email" subtitle="" footer={<Link to="/login" className={linkCls}>Continue to sign in</Link>}>
      <Alert tone={state.ok === false ? 'error' : state.ok ? 'ok' : 'info'}>{state.message}</Alert>
    </AuthCard>
  )
}
