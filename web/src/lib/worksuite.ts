import {
  createHttp,
  createMockWorkSuiteClient,
  createRegistryClient,
  type AuthClient,
  type NotificationsClient,
  type SearchResult,
  type Session,
  type WorkSuiteClient,
  type WorkSuiteLinks,
  type WorkSuiteNotification,
} from '@worksuite/react'
import type { Me } from '../api/types'

/**
 * The WorkSuite UI client for CloudPanel.
 *
 * CloudPanel still runs its own sign-in (password, OTP, passkey, register) against its own API, so this is not
 * `createWorkSuiteClient` (OneAuth). It adapts the panel's session to the WorkSuite client interface, so the shared
 * header, user menu, launcher, search and notifications read the real panel session:
 *
 * - auth: the session comes from `GET /me` (pushed in by `setMe`); sign-out calls the panel's own logout.
 * - registry: the WorkSuite launcher feed (`VITE_WORKSUITE_LAUNCHER_URL`, default the Account feed), with the
 *   browser's WorkSuite cookies. Nothing about the other apps is listed here.
 * - search and notifications: the panel's own `/search` and active `/alerts`.
 * - preferences (theme, language) are local until the panel signs in with OneAuth.
 */
export interface LocalSessionClient extends WorkSuiteClient {
  setMe(me: Me | null): void
}

export interface LocalSessionOptions {
  appId: string
  signOut: () => Promise<void>
  /** Move the session to another organisation the person belongs to. */
  switchOrganization?: (id: string) => Promise<void>
  search?: (query: string, signal?: AbortSignal) => Promise<SearchResult[]>
  notifications?: () => Promise<WorkSuiteNotification[]>
  links?: WorkSuiteLinks
  launcherFeed?: string
  /**
   * Customer sessions: the panel's own route that reads WorkSuite Account me/apps server-side (the OneAuth token stays
   * on the server), with the headers the panel API needs. Customers never read the anonymous staff feed.
   */
  customerFeed?: { url: string; headers: () => Record<string, string>; isCustomer: () => boolean }
}

export const DEFAULT_LAUNCHER_FEED = 'https://account.worksuitecloud.com/launcher/v1/apps'

const title = (s: string) => s.replace(/_/g, ' ').replace(/\b\w/g, (c) => c.toUpperCase())

export function sessionFromMe(me: Me): Session {
  const org = { id: String(me.organization?.id ?? ''), name: String(me.organization?.name ?? ''), role: me.role ? title(String(me.role)) : undefined }
  const others = (me.organizations ?? []).map((o) => ({ id: String(o.id), name: o.name ?? 'Organisation', role: o.role ? title(String(o.role)) : undefined }))
  return {
    user: { id: String(me.user.id), name: me.user.name, email: String(me.user.email) },
    organization: org,
    organizations: others.some((o) => o.id === org.id) ? others : org.id ? [org, ...others] : others,
    accounts: [],
    permissions: me.permissions ?? [],
    roles: me.role ? [String(me.role)] : [],
    expiresAt: Number.MAX_SAFE_INTEGER,
  }
}

export function createLocalSessionClient(opts: LocalSessionOptions): LocalSessionClient {
  const base = createMockWorkSuiteClient({ appId: opts.appId, session: null, apps: [], notifications: [] })
  let session: Session | null = null
  const listeners = new Set<(s: Session | null) => void>()
  const set = (s: Session | null) => { session = s; listeners.forEach((l) => l(s)) }

  const auth: AuthClient = {
    ...base.auth,
    getSession: async () => session,
    // The panel's own sign-in page; OneAuth replaces it later.
    async signIn() { location.assign('/login') },
    getAccessToken: async () => null,
    async signOut() { await opts.signOut(); set(null) },
    async switchAccount() { /* one account per panel session */ },
    async switchOrganization(id) { if (id !== session?.organization.id) await opts.switchOrganization?.(id) },
    listDeviceSessions: async () => [],
    async revokeDeviceSession() { /* not offered by the panel API */ },
    launchUrl: (app) => app.home ?? app.url,
    onChange(fn) { listeners.add(fn); return () => listeners.delete(fn) },
  }

  const feed = opts.launcherFeed ?? DEFAULT_LAUNCHER_FEED
  // The launcher feed is public and answers `Access-Control-Allow-Origin: *`; browsers refuse a
  // credentialed request against `*`, so it is fetched without cookies ("Applications could not be loaded").
  const http = createHttp({ fetcher: (input, init) => fetch(input, { ...init, credentials: 'omit' }) })
  const onLaunch = (id: string) => void base.preferences.touchRecentApp(id)
  const staffRegistry = createRegistryClient(async () => feed, http, { cacheKey: 'ws.registry.v1-feed', onLaunch })
  const cf = opts.customerFeed
  const customerHttp = createHttp({ fetcher: (input, init) => fetch(input, { ...init, headers: { ...(init?.headers as Record<string, string> | undefined), ...cf?.headers() } }) })
  // no_token / refused / 401 / 502 / nothing → the registry throws and the launcher shows "Applications could not be
  // loaded"; never the staff feed, never hard-coded tiles.
  const customerRegistry = cf ? createRegistryClient(async () => cf.url, customerHttp, { cacheKey: 'ws.registry.me-apps', onLaunch }) : staffRegistry
  const pick = () => (cf?.isCustomer() ? customerRegistry : staffRegistry)
  const registry: typeof staffRegistry = {
    list: (o) => pick().list(o),
    cached: () => pick().cached(),
    setVisibility: (id, hidden) => pick().setVisibility(id, hidden),
    recordLaunch: (id) => pick().recordLaunch(id),
  }

  let read = new Set<string>()
  const list = async () => ((await opts.notifications?.()) ?? []).map((n) => (read.has(n.id) ? { ...n, read: true } : n))
  const notifications: NotificationsClient = {
    list: async ({ unreadOnly } = {}) => (await list()).filter((n) => !unreadOnly || !n.read),
    async markRead(ids) { read = new Set([...read, ...ids]) },
    async markAllRead() { read = new Set([...read, ...(await list()).map((n) => n.id)]) },
    onNotification: () => () => {},
  }

  return {
    ...base,
    auth,
    registry,
    notifications,
    search: async (query, { signal } = {}) => (query.trim() && opts.search ? opts.search(query, signal) : []),
    links: async () => opts.links ?? {},
    setMe: (me) => set(me ? sessionFromMe(me) : null),
  }
}
