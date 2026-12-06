import type { ShellPlan } from '@worksuite/admin-shell'
import { num, type R } from './util'

const BILLING = '/app/billing'

function usage(b: R, key: 'apps' | 'ram_mb') {
  const used = num(b?.usage?.[key])
  const limit = num(b?.limits?.[key] ?? b?.limits?.[key.replace(/_mb$/, '')])
  return { used, limit }
}

/**
 * The plan card at the foot of the console's section menu (admin-shell 0.1.12), from GET /app/billing: the plan
 * name, its app and RAM allowance, renewal date and how many of the plan's apps are in use.
 */
export function panelPlan(b: R | undefined): ShellPlan | undefined {
  if (!b) return undefined
  const name = typeof b.plan === 'string' ? b.plan : b.plan?.name
  if (!name) return undefined
  const apps = usage(b, 'apps'), ram = usage(b, 'ram_mb')
  const parts = [
    apps.limit ? `${apps.limit} apps` : '',
    ram.limit ? `${Math.round((ram.limit / 1024) * 10) / 10} GB RAM` : '',
    b.renews_at ? `renews ${new Date(b.renews_at).toLocaleDateString('en-GB', { day: 'numeric', month: 'short' })}` : '',
  ].filter(Boolean)
  return {
    name,
    badge: b.subscription_status === 'past_due' ? 'Payment due' : undefined,
    detail: parts.length ? parts.join(' · ') : undefined,
    usage: apps.limit > 0 ? { used: Math.min(apps.used, apps.limit), total: apps.limit, text: `${apps.used} of ${apps.limit} apps in use` } : undefined,
    href: BILLING,
    cta: 'Upgrade plan',
  }
}
