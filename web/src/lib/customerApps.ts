import { applyAppCatalog, type AppDefinition, type RegistryClient, type RegistryResponse } from '@worksuite/react'

/**
 * The customer launcher's fallback: the customer apps from the WorkSuite app catalog (SMTP, Domain, Mail). Used
 * whenever the per-person feed (WorkSuite Account me/apps through this app's server) answers no_token, refused, an
 * error or nothing, so a customer never sees an empty launcher and never the staff feed.
 * Kit gap (WorkSuite UI 0.3.1): appCatalog has icons and sections but no audience or URLs, so this list is local.
 */
// ws-standards-ignore-start
export const CUSTOMER_FALLBACK_APPS: AppDefinition[] = [
  { id: 'smtp', name: 'SMTP', url: 'https://smtp.worksuitecloud.com/console', category: 'communication', access: 'open' },
  { id: 'domain', name: 'Domain', url: 'https://domain.worksuitecloud.com/', category: 'cloud', access: 'open' },
  { id: 'mail', name: 'Mail', url: 'https://mail.worksuitecloud.com/', category: 'communication', access: 'open' },
]
// ws-standards-ignore-end

const FALLBACK: RegistryResponse = applyAppCatalog({ apps: CUSTOMER_FALLBACK_APPS })

/** Wraps the customer registry: an empty, refused or failed feed becomes the customer fallback apps. */
export function withCustomerFallback(inner: RegistryClient): RegistryClient {
  return {
    async list(o) {
      try {
        const r = await inner.list(o)
        return r.apps.length ? r : FALLBACK
      } catch {
        return FALLBACK
      }
    },
    cached: () => inner.cached() ?? FALLBACK,
    setVisibility: (id, hidden) => inner.setVisibility(id, hidden),
    recordLaunch: (id) => inner.recordLaunch(id),
  }
}
