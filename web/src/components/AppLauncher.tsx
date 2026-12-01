import { useEffect, useState } from 'react'
import { AppLauncher as ShellAppLauncher, LAUNCHER_FEED as SHARED_FEED, RECOMMENDED_GROUPS, RECOMMENDED_GROUP_ORDER, fetchLauncherApps, parseLauncherFeed, type ShellApp } from '@worksuite/admin-shell'
import type { Me } from '../api/types'

/**
 * Staff SSO: the shared WorkSuite Cloud launcher feed, read with @worksuite/admin-shell's reader (feed URL, parser
 * and the built-in fallback, 13 tiles with Meet as of 0.1.11, are shared by every WorkSuite admin). Sections as decided on 2026-12-01 (D2: Staff tools /
 * Products); a `group` sent by the feed wins.
 */
export const LAUNCHER_FEED = SHARED_FEED
const OPTIONS = { selfId: 'panel', groups: RECOMMENDED_GROUPS }
/** Built-in fallback (the shell's 13 tiles), grouped: used before and without the feed. */
export const FALLBACK_APPS: ShellApp[] = parseLauncherFeed(null, OPTIONS)

const CURRENT = 'panel'

/** Platform staff only: the launcher is for WorkSuite Cloud admins, not customers or org members. */
export const STAFF_ROLES = ['super_admin', 'infra_admin', 'devops']
export const isStaff = (me: Me | null) => !!me && (STAFF_ROLES.includes(String(me.role)) || (me.organizations ?? []).some((o) => STAFF_ROLES.includes(o.role)))

let cache: Promise<ShellApp[]> | null = null
function loadApps(): Promise<ShellApp[]> {
  cache ??= fetchLauncherApps(OPTIONS)
  return cache
}
/** Tests only. */
export const resetLauncherCache = () => { cache = null }

/** The 9-dot launcher on the admin bar: the shared layout's tile grid (@worksuite/admin-shell) over this feed. */
export function AppLauncher({ closeKey }: { closeKey?: string } = {}) {
  const [apps, setApps] = useState<ShellApp[]>(FALLBACK_APPS)
  useEffect(() => { let live = true; loadApps().then((a) => live && setApps(a)); return () => { live = false } }, [])
  return <ShellAppLauncher apps={apps} selfId={CURRENT} closeKey={closeKey} groups={RECOMMENDED_GROUP_ORDER} />
}
