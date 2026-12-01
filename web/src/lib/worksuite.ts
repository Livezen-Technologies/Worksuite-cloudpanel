/**
 * WorkSuite OneAuth sign-in for the browser (worksuite_auth docs/api-contract.md §1–2): authorization code with PKCE
 * (S256), per-tenant issuer (`https://auth.worksuitecloud.com/t/{tenant}`, discovered through
 * `<issuer>/.well-known/openid-configuration`), the API's `audience` on the authorize request so the access token's
 * `aud` is CloudPanel's, redirect URI `/auth/callback`, refresh tokens, and RP-initiated logout.
 *
 * The API says whether OneAuth is on and which issuer, client and audience to use (GET /auth/methods →
 * `oneauth_client`); `configureOneAuth` stores that so the callback and later page loads can use it.
 */

export interface OneAuthConfig { issuer: string; client_id: string; audience?: string | null; scopes?: string[] }

interface Discovery { authorization_endpoint: string; token_endpoint: string; end_session_endpoint?: string }

interface Session {
  issuer: string; clientId: string; tokenEndpoint: string; endSession?: string
  accessToken: string; expiresAt: number; refreshToken?: string; idToken?: string
}

interface Pending { state: string; verifier: string; nonce: string; returnTo: string; issuer: string; clientId: string; tokenEndpoint: string; endSession?: string }

export interface WorkSuiteAuth {
  signIn(opts?: { returnTo?: string; register?: boolean; prompt?: 'none' | 'login' | 'consent' | 'create' }): Promise<void>
  signOut(opts?: { returnTo?: string }): Promise<void>
  handleRedirectCallback(url?: string): Promise<{ returnTo: string }>
  isCallback(url?: string): boolean
  getAccessToken(): Promise<string | null>
}

const CONFIG_KEY = 'cloudpanel.oneauth.config'
const SESSION_KEY = 'cloudpanel.oneauth.session'
const PENDING_KEY = 'cloudpanel.oneauth.pending'
export const CALLBACK_PATH = '/auth/callback'
const DEFAULT_SCOPES = ['openid', 'profile', 'email', 'offline_access']

function load<T>(store: Storage | undefined, key: string): T | null {
  try { const v = store?.getItem(key); return v ? (JSON.parse(v) as T) : null } catch { return null }
}
function save(store: Storage | undefined, key: string, v: unknown) {
  try { if (v === null) store?.removeItem(key); else store?.setItem(key, JSON.stringify(v)) } catch { /* private mode */ }
}
const local = () => (typeof window === 'undefined' ? undefined : window.localStorage)
const session = () => (typeof window === 'undefined' ? undefined : window.sessionStorage)

/** base64url without padding. */
export function b64url(bytes: Uint8Array): string {
  let s = ''
  for (const b of bytes) s += String.fromCharCode(b)
  return btoa(s).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '')
}
function random(n = 32): string {
  const a = new Uint8Array(n)
  crypto.getRandomValues(a)
  return b64url(a)
}
/** PKCE S256 code challenge for a verifier (RFC 7636 §4.2). */
export async function codeChallenge(verifier: string): Promise<string> {
  const digest = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(verifier))
  return b64url(new Uint8Array(digest))
}

const discoveries = new Map<string, Promise<Discovery>>()
function discover(issuer: string): Promise<Discovery> {
  let d = discoveries.get(issuer)
  if (!d) {
    d = fetch(`${issuer}/.well-known/openid-configuration`, { headers: { Accept: 'application/json' }, credentials: 'omit' })
      .then((r) => { if (!r.ok) throw new Error('WorkSuite sign-in is unavailable.'); return r.json() as Promise<Discovery> })
    d.catch(() => discoveries.delete(issuer))
    discoveries.set(issuer, d)
  }
  return d
}

/** Store the OneAuth client settings the API reported, or forget them (OneAuth off). */
export function configureOneAuth(cfg: OneAuthConfig | null | undefined) {
  if (cfg && cfg.issuer && cfg.client_id) save(local(), CONFIG_KEY, { ...cfg, issuer: cfg.issuer.replace(/\/+$/, '') })
  else save(local(), CONFIG_KEY, null)
}

function redirectUri() { return window.location.origin + CALLBACK_PATH }

let refreshing: Promise<string | null> | null = null

async function tokenRequest(endpoint: string, body: Record<string, string>): Promise<Record<string, unknown>> {
  const r = await fetch(endpoint, {
    method: 'POST', credentials: 'omit',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded', Accept: 'application/json' },
    body: new URLSearchParams(body).toString(),
  })
  const j = (await r.json().catch(() => ({}))) as Record<string, unknown>
  if (!r.ok || typeof j.access_token !== 'string') throw new Error(String(j.error_description ?? j.error ?? 'Sign-in did not complete.'))
  return j
}

function storeTokens(base: Omit<Session, 'accessToken' | 'expiresAt'>, j: Record<string, unknown>, prev?: Session) {
  const s: Session = {
    ...base,
    accessToken: String(j.access_token),
    expiresAt: Date.now() + (Number(j.expires_in) || 300) * 1000,
    refreshToken: typeof j.refresh_token === 'string' ? j.refresh_token : prev?.refreshToken,
    idToken: typeof j.id_token === 'string' ? j.id_token : prev?.idToken,
  }
  save(local(), SESSION_KEY, s)
  return s
}

export const client: WorkSuiteAuth = {
  async signIn(opts = {}) {
    const cfg = load<OneAuthConfig>(local(), CONFIG_KEY)
    if (!cfg) throw new Error('WorkSuite sign-in is not configured.')
    const d = await discover(cfg.issuer)
    const p: Pending = {
      state: random(16), verifier: random(32), nonce: random(16), returnTo: opts.returnTo ?? window.location.href,
      issuer: cfg.issuer, clientId: cfg.client_id, tokenEndpoint: d.token_endpoint, endSession: d.end_session_endpoint,
    }
    save(session(), PENDING_KEY, p)
    const u = new URL(d.authorization_endpoint)
    const q = u.searchParams
    q.set('response_type', 'code')
    q.set('client_id', cfg.client_id)
    q.set('redirect_uri', redirectUri())
    q.set('scope', (cfg.scopes?.length ? cfg.scopes : DEFAULT_SCOPES).join(' '))
    q.set('state', p.state)
    q.set('nonce', p.nonce)
    q.set('code_challenge', await codeChallenge(p.verifier))
    q.set('code_challenge_method', 'S256')
    if (cfg.audience) q.set('audience', cfg.audience)
    const prompt = opts.register ? 'create' : opts.prompt
    if (prompt) q.set('prompt', prompt)
    window.location.assign(u.toString())
  },

  isCallback(url = window.location.href) {
    const u = new URL(url)
    return u.pathname === CALLBACK_PATH && (u.searchParams.has('code') || u.searchParams.has('error'))
  },

  async handleRedirectCallback(url = window.location.href) {
    const u = new URL(url)
    const p = load<Pending>(session(), PENDING_KEY)
    save(session(), PENDING_KEY, null)
    const err = u.searchParams.get('error')
    if (err) throw new Error(u.searchParams.get('error_description') ?? err)
    if (!p || u.searchParams.get('state') !== p.state) throw new Error('This sign-in link has expired. Start again.')
    // RFC 9207: the issuer that answered must be the one we sent the person to.
    const iss = u.searchParams.get('iss')
    if (iss && iss.replace(/\/+$/, '') !== p.issuer) throw new Error('Sign-in answered from an unexpected issuer.')
    const j = await tokenRequest(p.tokenEndpoint, {
      grant_type: 'authorization_code', code: u.searchParams.get('code') ?? '', redirect_uri: redirectUri(),
      client_id: p.clientId, code_verifier: p.verifier,
    })
    storeTokens({ issuer: p.issuer, clientId: p.clientId, tokenEndpoint: p.tokenEndpoint, endSession: p.endSession }, j)
    window.history.replaceState(null, '', CALLBACK_PATH)
    return { returnTo: p.returnTo }
  },

  async getAccessToken() {
    const s = load<Session>(local(), SESSION_KEY)
    if (!s) return null
    if (s.expiresAt - 30_000 > Date.now()) return s.accessToken
    if (!s.refreshToken) { save(local(), SESSION_KEY, null); return null }
    refreshing ??= tokenRequest(s.tokenEndpoint, { grant_type: 'refresh_token', refresh_token: s.refreshToken, client_id: s.clientId })
      .then((j) => storeTokens(s, j, s).accessToken)
      .catch(() => { save(local(), SESSION_KEY, null); return null })
      .finally(() => { refreshing = null })
    return refreshing
  },

  async signOut(opts = {}) {
    const s = load<Session>(local(), SESSION_KEY)
    save(local(), SESSION_KEY, null)
    if (!s?.endSession) return
    const u = new URL(s.endSession)
    if (s.idToken) u.searchParams.set('id_token_hint', s.idToken)
    u.searchParams.set('client_id', s.clientId)
    if (opts.returnTo) u.searchParams.set('post_logout_redirect_uri', opts.returnTo)
    window.location.assign(u.toString())
  },
}

/** The OneAuth client when the API has OneAuth on (or a OneAuth session exists), else null. */
export function oneAuth(): WorkSuiteAuth | null {
  if (typeof window === 'undefined') return null
  return load(local(), CONFIG_KEY) || load(local(), SESSION_KEY) ? client : null
}

/** Whether a OneAuth session is stored (it may need a refresh). */
export function hasOneAuthSession(): boolean {
  return typeof window !== 'undefined' && !!load(local(), SESSION_KEY)
}

/** The current OneAuth access token (refreshed when needed), or null. */
export async function oneAuthToken(): Promise<string | null> {
  if (!hasOneAuthSession()) return null
  try { return await client.getAccessToken() } catch { return null }
}

/** A same-origin path from an absolute or relative return URL; anything else goes home. */
export function localPath(returnTo: string | undefined, fallback = '/'): string {
  if (!returnTo) return fallback
  try {
    const u = new URL(returnTo, window.location.origin)
    if (u.origin !== window.location.origin || u.pathname.startsWith('/auth/') || u.pathname === '/login') return fallback
    return u.pathname + u.search + u.hash
  } catch { return fallback }
}
