import { useEffect, type ReactNode } from 'react'
import { Link } from 'react-router'
import type { LinkComponent, SearchResult, WorkSuiteNotification } from '@worksuite/react'
import { api, apiBase, authHeaders } from '../api/client'
import type { Me } from '../api/types'
import { CUSTOMER_ROLES, useAuth } from './auth'
import { createLocalSessionClient, DEFAULT_LAUNCHER_FEED } from './worksuite'
import type { R } from './util'

/** Where a `/search` hit opens (moved here from the old command palette). */
export function hitPath(h: Record<string, unknown>): string {
  const type = String(h.type ?? '')
  const id = String(h.id ?? '')
  if (typeof h.url === 'string' && h.url.startsWith('/')) return h.url
  const map: Record<string, string> = {
    server: `/admin/servers/${id}`, container: `/admin/containers?id=${id}`, application: `/admin/applications?id=${id}`,
    app: `/app/apps/${id}`, domain: '/admin/domains', compose_project: '/admin/compose', database: '/admin/databases',
    user: '/admin/users', volume: '/admin/volumes', network: '/admin/networks', image: '/admin/images',
  }
  return map[type] ?? '/admin'
}

let currentMe: Me | null = null
let logout: () => Promise<void> = async () => {}
let switchOrg: (id: string) => Promise<unknown> = async () => {}
const isStaff = () => !!currentMe && !CUSTOMER_ROLES.includes(String(currentMe.role).toLowerCase())

async function search(q: string, signal?: AbortSignal): Promise<SearchResult[]> {
  if (!isStaff() || q.trim().length < 2) return []
  const res = await api.get<{ data: R[] | Record<string, R[]> }>('/search', { q }, signal)
  const raw = res?.data ?? []
  const list: R[] = Array.isArray(raw) ? raw : Object.entries(raw).flatMap(([type, xs]) => (xs ?? []).map((x) => ({ type: type.replace(/s$/, ''), ...x })))
  return list.slice(0, 12).map((h, i) => ({
    id: `${h.type ?? 'result'}:${h.id ?? i}`, type: 'record', title: String(h.title ?? h.name ?? h.id),
    subtitle: [String(h.type ?? 'result'), h.subtitle ?? h.detail].filter(Boolean).join(' · '), appId: 'cloudpanel', url: hitPath(h),
  }))
}

const LEVEL: Record<string, WorkSuiteNotification['level']> = { critical: 'critical', emergency: 'critical', error: 'critical', warning: 'warning', info: 'info' }

/** Active, unacknowledged alerts become the header's notifications (staff only; customers have no fleet alerts). */
async function alerts(): Promise<WorkSuiteNotification[]> {
  if (!isStaff()) return []
  // status=active = open + acknowledged (AlertController); alerts are stored as "open", never "active".
  const res = await api.get<{ data: R[] }>('/alerts', { status: 'active' })
  return alertNotifications(res?.data ?? [])
}

/** Map GET /alerts rows to header notifications: every unresolved alert, unread until acknowledged. */
export function alertNotifications(rows: R[]): WorkSuiteNotification[] {
  return rows.filter((a) => a.status !== 'resolved').map((a) => ({
    id: String(a.id), appId: 'cloudpanel', title: String(a.title ?? a.message ?? 'Alert'),
    body: [a.resource_type, a.severity].filter(Boolean).join(' · ') || undefined,
    level: LEVEL[String(a.severity).toLowerCase()] ?? 'warning', createdAt: String(a.created_at ?? new Date().toISOString()),
    read: !!a.acknowledged_at, url: '/admin/monitoring',
  }))
}

const env = import.meta.env
export const panelClient = createLocalSessionClient({
  appId: 'cloudpanel',
  signOut: () => logout(),
  switchOrganization: async (id) => { await switchOrg(id) },
  search,
  notifications: alerts,
  launcherFeed: (env?.VITE_WORKSUITE_LAUNCHER_URL as string | undefined) ?? DEFAULT_LAUNCHER_FEED,
  // Customers: their own apps from WorkSuite Account me/apps, through the panel API (the OneAuth token stays server-side).
  customerFeed: {
    url: `${apiBase()}/app/worksuite/apps`,
    headers: (): Record<string, string> => ({ ...authHeaders(), Accept: 'application/json' }),
    isCustomer: () => !!currentMe && !isStaff(),
  },
  links: {},
})

/** Keeps the WorkSuite client's session in step with the panel's own sign-in. */
export function SessionBridge({ children }: { children: ReactNode }) {
  const { me, logout: out, switchOrg: sw } = useAuth()
  useEffect(() => { logout = out; switchOrg = sw }, [out, sw])
  useEffect(() => { currentMe = me; panelClient.setMe(me) }, [me])
  return <>{children}</>
}

/** react-router links for the shared sidebar. */
export const RouterLink: LinkComponent = ({ href, children, ...rest }) => <Link to={href} {...rest}>{children}</Link>
