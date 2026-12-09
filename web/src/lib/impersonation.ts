import { api, tokenStore } from '../api/client'

/**
 * CUS-3: signing in as a customer.
 * Cookie mode (API PANEL_SESSION_COOKIE=on): the API keeps the admin's own session in an httpOnly cookie and puts it
 * back on sign-out; no token ever reaches this page. Only the page to return to is remembered here (not a secret).
 * Bearer mode (off, the default before SSO-ONEAUTH): the admin's token waits in sessionStorage, as before.
 */
const STAFF_KEY = 'dmp.staff-token'
const RETURN_KEY = 'dmp.staff-return'

export async function startImpersonation(customerId: string, reason: string) {
  const res = await api.post<{ data: { token?: string; session?: 'cookie' } }>(`/customers/${customerId}/impersonate`, { reason })
  const staff = tokenStore.get()
  try {
    if (res.data.token && staff) sessionStorage.setItem(STAFF_KEY, staff)
    sessionStorage.setItem(RETURN_KEY, `/admin/customers/${customerId}`)
  } catch { /* storage unavailable: ending the session signs out instead */ }
  if (res.data.token) tokenStore.set(res.data.token); else tokenStore.clear()
  window.location.assign('/app')
}

export async function endImpersonation() {
  let restored = false
  try { restored = !!(await api.post<{ data?: { restored?: boolean } } | undefined>('/auth/logout'))?.data?.restored } catch { /* the token may already have expired */ }
  let staff: string | null = null, back = '/admin'
  try { staff = sessionStorage.getItem(STAFF_KEY); back = sessionStorage.getItem(RETURN_KEY) ?? back; sessionStorage.removeItem(STAFF_KEY); sessionStorage.removeItem(RETURN_KEY) } catch { /* ignore */ }
  if (staff) tokenStore.set(staff); else tokenStore.clear()
  window.location.assign(staff || restored ? back : '/login')
}
