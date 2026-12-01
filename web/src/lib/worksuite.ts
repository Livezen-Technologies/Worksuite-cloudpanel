/**
 * WorkSuite UI integration. index.html loads the standalone bundle (public/worksuite-ui), which
 * registers <ws-app-header>, <ws-app-sidebar> and <ws-app-launcher> and exposes the shared
 * client on window.WorkSuiteUI. Sign-in goes through OneAuth: authorization code + PKCE (S256),
 * redirect URI /auth/callback, client id from <meta name="worksuite-config">.
 *
 * Everything here is optional at runtime: without the bundle (tests, a blocked script) the panel
 * falls back to its local break-glass sign-in.
 */

export interface WorkSuiteAuth {
  signIn(opts?: { returnTo?: string; register?: boolean; prompt?: 'none' | 'login' | 'consent' | 'select_account' | 'create' }): Promise<void>
  signOut(opts?: { global?: boolean; returnTo?: string }): Promise<void>
  handleRedirectCallback(url?: string): Promise<{ returnTo: string }>
  isCallback(url?: string): boolean
  getAccessToken(): Promise<string | null>
}

declare global {
  interface Window {
    WorkSuiteUI?: { client?: { appId: string; auth: WorkSuiteAuth } }
  }
}

/** The OneAuth client, or null when WorkSuite UI is not loaded. */
export function oneAuth(): WorkSuiteAuth | null {
  if (typeof window === 'undefined') return null
  return window.WorkSuiteUI?.client?.auth ?? null
}

/** The current OneAuth access token (refreshed when needed), or null. */
export async function oneAuthToken(): Promise<string | null> {
  const a = oneAuth()
  if (!a) return null
  try { return await a.getAccessToken() } catch { return null }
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

/** One sidebar entry in WorkSuite UI's JSON format; `icon` is a navIcons name or a registry app id. */
export interface WsNavItem { id: string; label: string; href: string; icon?: string; badge?: string | number }
export interface WsNavSection { id: string; label?: string; items: WsNavItem[] }
