import { useEffect, useState } from 'react'
import { AppLauncher as ShellAppLauncher } from '@worksuite/admin-shell'
import type { Me } from '../api/types'

/** Staff SSO: the shared WorkSuite Cloud launcher feed; editable data, cached 5 minutes by the server. */
export const LAUNCHER_FEED = 'https://account.worksuitecloud.com/launcher/v1/apps'

export interface LauncherApp { id: string; name: string; url: string; icon?: string }

/** Built-in fallback, used when the feed cannot be reached. */
export const FALLBACK_APPS: LauncherApp[] = [
  { id: 'admin', name: 'Cloud Admin', url: 'https://account.worksuitecloud.com/admin/' },
  { id: 'panel', name: 'CloudPanel', url: 'https://panel.livezentech.com/admin' },
  { id: 'iot', name: 'IoT', url: 'https://iot.worksuitecloud.com/' },
  { id: 'desk', name: 'Desk', url: 'https://desk.worksuitecloud.com/' },
  { id: 'aistudio', name: 'AI Studio', url: 'https://aistudio.worksuitecloud.com/' },
  { id: 'updates', name: 'Update Center', url: 'https://download.worksuitecloud.com/admin/' },
]

const CURRENT = 'panel'

/** Platform staff only: the launcher is for WorkSuite Cloud admins, not customers or org members. */
export const STAFF_ROLES = ['super_admin', 'infra_admin', 'devops']
export const isStaff = (me: Me | null) => !!me && (STAFF_ROLES.includes(String(me.role)) || (me.organizations ?? []).some((o) => STAFF_ROLES.includes(o.role)))

const valid = (a: unknown): a is LauncherApp => {
  const x = a as LauncherApp
  return !!x && typeof x.id === 'string' && typeof x.name === 'string' && typeof x.url === 'string' && /^https:\/\//.test(x.url)
}

let cache: LauncherApp[] | null = null
async function loadApps(): Promise<LauncherApp[]> {
  if (cache) return cache
  try {
    const r = await fetch(LAUNCHER_FEED, { credentials: 'omit' })
    const j = r.ok ? await r.json() : null
    const apps = Array.isArray(j?.apps) ? j.apps.filter(valid) : []
    cache = apps.length ? apps : FALLBACK_APPS
  } catch { cache = FALLBACK_APPS }
  return cache ?? FALLBACK_APPS
}
/** Tests only. */
export const resetLauncherCache = () => { cache = null }

/** The 9-dot launcher on the admin bar: the shared layout's tile grid (@worksuite/admin-shell) over this feed. */
export function AppLauncher({ closeKey }: { closeKey?: string } = {}) {
  const [apps, setApps] = useState<LauncherApp[]>(FALLBACK_APPS)
  useEffect(() => { let live = true; loadApps().then((a) => live && setApps(a)); return () => { live = false } }, [])
  return <ShellAppLauncher apps={apps.map((a) => ({ ...a, icon: a.icon && /^https:\/\//.test(a.icon) ? a.icon : undefined }))} selfId={CURRENT} closeKey={closeKey} />
}
